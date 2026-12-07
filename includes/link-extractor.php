<?php
// Functions to extract outbound links and return structured data for each link.

/**
 * Check if a URL is a social media or other non-crawlable platform
 */
function nslc_is_social_or_excluded_url( $url ) {
    $excluded_hosts = [
        'youtube.com', 'youtu.be',
        'twitter.com', 'x.com',
        'facebook.com', 'fb.com',
        'instagram.com', 'linkedin.com',
        'tiktok.com', 'reddit.com',
        'pinterest.com', 'snapchat.com',
        'telegram.org', 'whatsapp.com',
        'discord.com', 'slack.com',
        'github.com', 'bitbucket.org',
        'mailto:', 'tel:', 'ftp://',
    ];

    $parsed = parse_url( $url );
    $host = isset($parsed['host']) ? strtolower($parsed['host']) : '';
    $scheme = isset($parsed['scheme']) ? strtolower($parsed['scheme']) : '';

    // Check for mailto, tel, ftp
    if ( in_array($scheme . ':', $excluded_hosts, true) ) {
        return true;
    }

    // Check for fragment-only URLs (anchors to same page)
    if ( ! $host || ! $scheme ) {
        return true; // Don't crawl fragment-only or relative URLs
    }

    // Check host against excluded list (including subdomains)
    foreach ( $excluded_hosts as $excluded ) {
        if ( $host === $excluded || preg_match('/\.' . preg_quote($excluded, '/') . '$/', $host) ) {
            return true;
        }
    }

    return false;
}

/**
 * Sanitize URL for crawling (remove fragments, normalize)
 */
function nslc_sanitize_url_for_crawl( $url ) {
    // Remove fragment identifier
    if ( strpos($url, '#') !== false ) {
        $url = substr($url, 0, strpos($url, '#'));
    }

    // Ensure proper trailing slash handling
    $url = rtrim($url, '/');
    if ( preg_match('/\.\w{2,4}$/', $url) === 0 ) {
        $url .= '/'; // Add trailing slash if no file extension detected
    }

    return $url;
}

function nslc_extract_links_from_post( $post_id ) {
    $post = get_post( $post_id );
    if ( ! $post ) {
        return [];
    }
    $content = $post->post_content;

    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->loadHTML( mb_convert_encoding( $content, 'HTML-ENTITIES', 'UTF-8' ) );
    $anchors = $dom->getElementsByTagName('a');

    $site_host = parse_url( home_url(), PHP_URL_HOST );
    $results = [];

    foreach ( $anchors as $a ) {
        $href = $a->getAttribute('href');
        if ( empty( $href ) ) {
            continue;
        }
        $href = trim( $href );
        $parsed = parse_url( $href );
        if ( isset( $parsed['host'] ) && $parsed['host'] === $site_host ) {
            continue; // skip internal links
        }

        // Skip social media and non-crawlable URLs
        if ( nslc_is_social_or_excluded_url( $href ) ) {
            continue;
        }

        // Resolve relative URLs to absolute
        $href = nslc_make_absolute_url( $href, get_permalink( $post_id ) );

        $anchor_text = trim( $a->textContent );

        // Find paragraph/closest block text
        $paragraph_text = nslc_find_closest_paragraph_text( $a );
        $sentences = nslc_split_sentences( $paragraph_text );

        // Find sentence index containing the link (by href or anchor text)
        $idx = nslc_find_sentence_index_for_link( $sentences, $href, $anchor_text );

        $context = nslc_build_three_sentence_context( $sentences, $idx );

        $results[] = [
            'post_id' => $post_id,
            'link_url' => $href,
            'anchor_text' => $anchor_text,
            'context_before' => $context['before'],
            'context_sentence' => $context['sentence'],
            'context_after' => $context['after'],
            'raw_paragraph' => $paragraph_text,
        ];
    }

    return $results;
}

function nslc_make_absolute_url( $href, $base_url ) {
    // If already absolute, return as-is
    if ( parse_url( $href, PHP_URL_SCHEME ) ) {
        return $href;
    }

    // Parse the base URL
    $base_parts = parse_url( $base_url );
    if ( ! $base_parts ) {
        return $href; // fallback
    }

    $scheme = $base_parts['scheme'] ?? 'http';
    $host   = $base_parts['host'] ?? '';
    $base_path = $base_parts['path'] ?? '/';

    // Remove filename from base path if present
    if ( basename( $base_path ) && strpos( basename( $base_path ), '.' ) ) {
        $base_path = dirname( $base_path );
    }
    $base_path = rtrim( $base_path, '/' ) . '/';

    // Handle fragment-only or query-only URLs
    if ( $href[0] === '#' ) {
        $query = $base_parts['query'] ?? '';
        $full_path = $base_path;
    } else {
        // Relative path
        if ( $href[0] === '/' ) {
            $full_path = '/' . ltrim( $href, '/' );
        } else {
            $full_path = $base_path . $href;
        }

        // Resolve . and ..
        $parts = explode( '/', $full_path );
        $resolved = [];
        foreach ( $parts as $part ) {
            if ( $part === '..' ) {
                array_pop( $resolved );
            } elseif ( $part !== '.' && $part !== '' ) {
                $resolved[] = $part;
            } elseif ( $part === '' && count( $resolved ) === 0 ) {
                $resolved[] = ''; // preserve leading slash
            }
        }
        $full_path = '/' . ltrim( implode( '/', $resolved ), '/' );
    }

    $port = ! empty( $base_parts['port'] ) ? ':' . $base_parts['port'] : '';
    return $scheme . '://' . $host . $port . $full_path;
}

// Process an array of post IDs (from Phase A) and persist each link/context.
function nslc_process_posts_for_links( array $post_ids ) {
    $all = [];
    foreach ( $post_ids as $pid ) {
        $links = nslc_extract_links_from_post( $pid );
        foreach ( $links as $l ) {
            nslc_store_link_context( $l );
            $all[] = $l;
        }
    }
    return $all;
}

// Count outbound links for the provided posts without persisting them
function nslc_count_links_for_posts( array $post_ids ) {
    $count = 0;
    foreach ( $post_ids as $pid ) {
        $links = nslc_extract_links_from_post( $pid );
        $count += is_array( $links ) ? count( $links ) : 0;
    }
    return $count;
}

// Prepare Moz batch payload (returns array of normalized URLs)
function nslc_prepare_moz_batch_from_links( $link_items ) {
    $urls = [];
    foreach ( $link_items as $i ) {
        $urls[] = nslc_normalize_url_for_moz( $i['link_url'] );
    }
    // dedupe
    return array_values( array_unique( $urls ) );
}

function nslc_normalize_url_for_moz( $url ) {
    // minimal normalization: remove fragments, trim, lowercase host
    $parts = wp_parse_url( $url );
    if ( ! $parts || empty($parts['host']) ) return $url;
    $scheme = isset($parts['scheme']) ? $parts['scheme'] : 'http';
    $host = strtolower($parts['host']);
    $path = isset($parts['path']) ? $parts['path'] : '/';
    $query = isset($parts['query']) ? '?' . $parts['query'] : '';
    return $scheme . '://' . $host . $path . $query;
}