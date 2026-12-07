<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Fetch URL HTML using WP HTTP API.
 * Returns array: ['success'=>bool,'body'=>string,'status'=>int,'error'=>string|null]
 */
function nslc_fetch_url( $url, $timeout = 15 ) {
    $args = [
        'timeout'     => $timeout,
        'redirection' => 5,
        'headers'     => [
            'User-Agent' => 'NSLC-Crawler/1.0 (+'. home_url() .')',
            'Accept'     => 'text/html,application/xhtml+xml',
        ],
    ];

    $resp = wp_remote_get( $url, $args );

    if ( is_wp_error( $resp ) ) {
        return ['success' => false, 'body' => '', 'status' => 0, 'error' => $resp->get_error_message()];
    }

    $code = wp_remote_retrieve_response_code( $resp );
    $body = wp_remote_retrieve_body( $resp );
    $headers = wp_remote_retrieve_headers( $resp );

    if ( $code < 200 || $code >= 400 ) {
        return ['success' => false, 'body' => $body, 'status' => $code, 'error' => 'HTTP ' . $code, 'headers' => $headers];
    }

    // Check Content-Type for HTML-like responses
    $content_type = '';
    if ( is_array( $headers ) ) {
        if ( isset( $headers['content-type'] ) ) {
            $content_type = is_array($headers['content-type']) ? $headers['content-type'][0] : $headers['content-type'];
        } elseif ( isset( $headers['Content-Type'] ) ) {
            $content_type = is_array($headers['Content-Type']) ? $headers['Content-Type'][0] : $headers['Content-Type'];
        }
    }

    if ( $content_type && stripos( $content_type, 'html' ) === false ) {
        return ['success' => false, 'body' => $body, 'status' => $code, 'error' => 'non_html_content', 'headers' => $headers];
    }

    return ['success' => true, 'body' => $body, 'status' => $code, 'error' => null, 'headers' => $headers];
}

/**
 * Extract page title and the first N words of meaningful text.
 * Returns ['title'=>string,'snippet'=>string]
 */
function nslc_extract_title_and_snippet( $html, $word_limit = 200 ) {
    if ( empty( $html ) ) {
        return ['title' => '', 'snippet' => ''];
    }

    libxml_use_internal_errors( true );
    $dom = new DOMDocument();
    // Ensure encoding
    $dom->loadHTML( mb_convert_encoding( $html, 'HTML-ENTITIES', 'UTF-8' ) );

    // Title
    $title = '';
    $titles = $dom->getElementsByTagName('title');
    if ( $titles->length ) {
        $title = trim( $titles->item(0)->textContent );
    }
    // Fallback: first H1 if title missing
    if ( empty( $title ) ) {
        $h1s = $dom->getElementsByTagName('h1');
        if ( $h1s->length ) {
            $title = trim( $h1s->item(0)->textContent );
        }
    }

    // Remove script/style elements
    $xpath = new DOMXPath( $dom );
    foreach ( $xpath->query('//script|//style|//noscript') as $n ) {
        $n->parentNode->removeChild($n);
    }

    // Meta description (meta name=description, then og:/twitter:description).
    // JS-rendered sites (Next.js, React…) often ship little body HTML but
    // always ship these, and they summarise the page well.
    $meta_desc = '';
    foreach ( ['//meta[@name="description"]/@content', '//meta[@property="og:description"]/@content', '//meta[@name="twitter:description"]/@content'] as $q ) {
        $m = $xpath->query( $q );
        if ( $m && $m->length ) {
            $meta_desc = trim( preg_replace( '/\s+/', ' ', $m->item(0)->nodeValue ) );
            if ( $meta_desc !== '' ) break;
        }
    }

    // Collect text from <p> elements preferentially — join first paragraphs until limit
    $paragraphs = $dom->getElementsByTagName('p');
    $collected = [];
    $total_words = 0;
    foreach ( $paragraphs as $p ) {
        $t = trim( $p->textContent );
        if ( mb_strlen( $t ) < 20 ) continue; // skip very short paras
        $words = preg_split('/\s+/', $t);
        $wcount = is_array($words) ? count($words) : 0;
        $collected[] = $t;
        $total_words += $wcount;
        if ( $total_words >= $word_limit ) break;
    }

    // Fallback when <p> text is too thin to judge the page (previously only
    // when there were zero <p>, so one short <p> like a byline blocked it):
    // meta description + visible body text without nav/header/footer/aside.
    if ( $total_words < 30 ) {
        foreach ( $xpath->query('//nav|//header|//footer|//aside|//form') as $n ) {
            if ( $n->parentNode ) {
                $n->parentNode->removeChild($n);
            }
        }
        $fallback = [];
        if ( $meta_desc !== '' ) {
            $fallback[] = $meta_desc;
        }
        $body = $dom->getElementsByTagName('body');
        if ( $body->length ) {
            $body_text = trim( preg_replace('/\s+/', ' ', $body->item(0)->textContent) );
            if ( $body_text !== '' ) {
                $fallback[] = $body_text;
            }
        }
        if ( $fallback ) {
            $collected = $fallback;
        }
    }

    $full_text = trim( implode( "\n\n", $collected ) );
    if ( $full_text === '' ) {
        return ['title' => $title, 'snippet' => '', 'word_count' => 0];
    }

    // Extract first N words from the collected text
    $words = preg_split('/\s+/', $full_text);
    if ( ! is_array($words) ) $words = [];
    if ( count($words) <= $word_limit ) {
        $snippet = $full_text;
    } else {
        $slice = array_slice($words, 0, $word_limit);
        $snippet = implode(' ', $slice);
    }

    // Clean up snippet a bit
    $snippet = trim( preg_replace('/\s+/', ' ', $snippet) );

    // return word count for heuristics
    $word_count = count( preg_split('/\s+/', trim($snippet)) );
    return ['title' => $title, 'snippet' => $snippet, 'word_count' => $word_count];
}

/**
 * Decide whether a URL is crawled at all. Returns ['skip' => result] for
 * excluded URLs, otherwise ['crawl_url' => sanitized URL].
 */
function nslc_crawl_prepare( $url ) {
    if ( function_exists('nslc_is_social_or_excluded_url') && nslc_is_social_or_excluded_url( $url ) ) {
        return ['skip' => [
            'success' => false,
            'status'  => 0,
            'title'   => '',
            'snippet' => '',
            'error'   => 'social_or_excluded',
            'message' => 'Social media or excluded platform - not crawled',
        ]];
    }
    $crawl_url = function_exists('nslc_sanitize_url_for_crawl') ? nslc_sanitize_url_for_crawl( $url ) : $url;
    return ['crawl_url' => $crawl_url];
}

/**
 * Same checks as nslc_fetch_url(), for a response obtained another way.
 * Returns the nslc_fetch_url() shape.
 */
function nslc_fetch_result_from_response( $code, $body, $content_type ) {
    $code = (int) $code;
    if ( $code < 200 || $code >= 400 ) {
        return ['success' => false, 'body' => $body, 'status' => $code, 'error' => 'HTTP ' . $code];
    }
    if ( $content_type && stripos( $content_type, 'html' ) === false ) {
        return ['success' => false, 'body' => $body, 'status' => $code, 'error' => 'non_html_content'];
    }
    return ['success' => true, 'body' => $body, 'status' => $code, 'error' => null];
}

/**
 * Turn a fetch result into the crawl result stored per link.
 */
function nslc_crawl_result_from_fetch( array $fetch, $word_limit = 200 ) {
    $http_status = isset($fetch['status']) ? (int) $fetch['status'] : 0;

    if ( empty($fetch['success']) ) {
        $error_reason = ! empty($fetch['error']) ? $fetch['error'] : 'fetch_failed';
        $error_msg = $http_status > 0 ? 'HTTP ' . $http_status : $error_reason;

        // Still try to extract title/snippet from error responses (404, 500, etc.)
        $ex = ! empty($fetch['body']) ? nslc_extract_title_and_snippet( $fetch['body'], $word_limit ) : [];

        return [
            'success' => false,
            'status'  => $http_status,
            'title'   => isset($ex['title']) ? $ex['title'] : '',
            'snippet' => isset($ex['snippet']) ? $ex['snippet'] : '',
            'error'   => $error_reason,
            'message' => $error_msg,
        ];
    }

    $ex = nslc_extract_title_and_snippet( $fetch['body'], $word_limit );
    $word_count = isset($ex['word_count']) ? (int) $ex['word_count'] : 0;

    // Too little text to judge the page (0 words included)
    if ( $word_count < 30 ) {
        return [
            'success' => false,
            'status'  => $http_status,
            'title'   => isset($ex['title']) ? $ex['title'] : '',
            'snippet' => isset($ex['snippet']) ? $ex['snippet'] : '',
            'error'   => 'no_content',
            'message' => 'Insufficient content (' . $word_count . ' words)',
        ];
    }

    return [
        'success' => true,
        'status'  => $http_status,
        'title'   => $ex['title'],
        'snippet' => $ex['snippet'],
        'error'   => null,
        'message' => null,
    ];
}

/**
 * Crawl a list of URLs one at a time and return an associative map:
 * [ url => ['success'=>bool,'status'=>int,'title'=>..., 'snippet'=>..., 'error'=>..., 'message'=>...] ]
 */
function nslc_crawl_urls( array $urls, $word_limit = 200 ) {
    $results = [];
    foreach ( $urls as $url ) {
        $url = trim( $url );
        if ( ! $url ) continue;

        $prep = nslc_crawl_prepare( $url );
        if ( isset($prep['skip']) ) {
            $results[$url] = $prep['skip'];
            continue;
        }
        $results[$url] = nslc_crawl_result_from_fetch( nslc_fetch_url( $prep['crawl_url'] ), $word_limit );
    }
    return $results;
}

/**
 * Crawl URLs in parallel (WordPress Requests library, curl multi).
 * Same result shape as nslc_crawl_urls(). Falls back to sequential crawling
 * if parallel requests are unavailable.
 */
function nslc_crawl_urls_parallel( array $urls, $word_limit = 200, $timeout = 8 ) {
    if ( ! class_exists('\WpOrg\Requests\Requests') ) {
        return nslc_crawl_urls( $urls, $word_limit );
    }

    $results  = [];
    $requests = [];
    foreach ( $urls as $url ) {
        $url = trim( $url );
        if ( ! $url ) continue;
        $prep = nslc_crawl_prepare( $url );
        if ( isset($prep['skip']) ) {
            $results[$url] = $prep['skip'];
            continue;
        }
        $requests[$url] = [
            'url'     => $prep['crawl_url'],
            'type'    => 'GET',
            'headers' => ['Accept' => 'text/html,application/xhtml+xml'],
        ];
    }
    if ( ! $requests ) {
        return $results;
    }

    $responses = \WpOrg\Requests\Requests::request_multiple( $requests, [
        'timeout'          => $timeout,
        'connect_timeout'  => min( 5, $timeout ),
        'follow_redirects' => true,
        'redirects'        => 5,
        'useragent'        => 'NSLC-Crawler/1.0 (+' . home_url() . ')',
        'verify'           => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
    ] );

    foreach ( $requests as $url => $req ) {
        $resp = isset($responses[$url]) ? $responses[$url] : null;
        if ( $resp instanceof \WpOrg\Requests\Response ) {
            $ctype = isset($resp->headers['content-type']) ? (string) $resp->headers['content-type'] : '';
            $fetch = nslc_fetch_result_from_response( $resp->status_code, $resp->body, $ctype );
        } else {
            $msg = ( $resp instanceof \Exception ) ? $resp->getMessage() : 'fetch_failed';
            $fetch = ['success' => false, 'body' => '', 'status' => 0, 'error' => $msg];
        }
        $results[$url] = nslc_crawl_result_from_fetch( $fetch, $word_limit );
    }
    return $results;
}

/**
 * Persist crawl result into storage table or postmeta fallback.
 * If your storage table has columns `target_title`, `target_snippet`, `crawled_at`, this updates them.
 * New parameter $http_status stores the numeric HTTP status code.
 */
function nslc_update_crawl_result( $link_url, $title, $snippet, $status = 'ok', $message = '', $http_status = 0 ) {
    global $wpdb;
    $table = $wpdb->prefix . 'nslc_links';

    // Try to update table row(s) matching link_url
    // Table/column lookups are cached per request (this runs once per link).
    static $table_ok = null, $col_names = null;
    if ( $table_ok === null ) {
        $table_ok = ( $wpdb->get_var( $wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like( $table ) ) ) === $table );
        $col_names = $table_ok ? wp_list_pluck( $wpdb->get_results( "DESCRIBE {$table}", ARRAY_A ), 'Field' ) : [];
    }
    if ( $table_ok ) {
        $data = [
            'target_title' => $title,
            'target_snippet' => $snippet,
            'crawled_at' => current_time('mysql'),
        ];
        $formats = ['%s', '%s', '%s'];
        
        if ( in_array('crawl_status', $col_names, true) ) {
            $data['crawl_status'] = $status;
            $formats[] = '%s';
        }
        if ( in_array('crawl_message', $col_names, true) ) {
            $data['crawl_message'] = $message;
            $formats[] = '%s';
        }
        if ( in_array('http_status', $col_names, true) ) {
            $data['http_status'] = $http_status;
            $formats[] = '%d';
        }

        $wpdb->update(
            $table,
            $data,
            ['link_url' => $link_url],
            $formats,
            ['%s']
        );
        return true;
    }

    // Fallback: store in postmeta on any posts that reference this link in _nslc_outbound_links
    $posts = get_posts(['post_type'=>'post','numberposts'=>-1,'fields'=>'ids']);
    foreach ( $posts as $pid ) {
        $meta = get_post_meta( $pid, '_nslc_outbound_links', true );
        if ( ! is_array( $meta ) ) continue;
        $changed = false;
        foreach ( $meta as &$item ) {
            if ( isset($item['link_url']) && $item['link_url'] === $link_url ) {
                $item['target_title'] = $title;
                $item['target_snippet'] = $snippet;
                $item['crawled_at'] = current_time('mysql');
                $item['crawl_status'] = $status;
                $item['crawl_message'] = $message;
                $item['http_status'] = $http_status;
                $changed = true;
            }
        }
        if ( $changed ) {
            update_post_meta( $pid, '_nslc_outbound_links', $meta );
        }
    }
    return true;
}