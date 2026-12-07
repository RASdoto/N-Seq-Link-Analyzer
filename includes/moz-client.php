<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Moz client: Mozscape (Linkscape) v1 url-metrics, configured to match
 * moz support/MozAPISAMPLE setup.py.
 *
 *   GET http://lsapi.seomoz.com/linkscape/url-metrics/<domain>
 *       ?Cols=<bit flags>&AccessID=<id>&Expires=<now+300>&Signature=<sig>
 *
 *   Signature = base64( HMAC-SHA1( secret_key, access_id . "\n" . expires ) )
 *
 * Response codes used: 'pda' = Domain Authority, 'uu' = canonical URL,
 * 'fspsc' = subdomain Spam Score (paid column; requested opportunistically).
 * v1 has no 30-day history, so DA/Spam deltas are always NULL.
 * One request per domain, 10 s apart (the sample's rate).
 */

define('NSLC_MOZ_BASE', 'http://lsapi.seomoz.com/linkscape/%s?%s');
define('NSLC_MOZ_DELAY', 10);           // seconds between Moz requests
define('NSLC_MOZ_BATCH', 10);           // domains per request (v1 batch limit)
define('NSLC_MOZ_CACHE_TTL', 30 * DAY_IN_SECONDS);

/**
 * UrlMetrics column flags (same values as Mozscape.UMCols in the sample).
 */
function nslc_moz_cols( $with_spam = true ) {
    $title              = 1;
    $url                = 4;
    $equity_ext_links   = 32;
    $links              = 2048;
    $moz_rank           = 16384;
    $subdomain_moz_rank = 32768;
    $subdomain_spam     = 67108864;          // fspsc etc. (not free)
    $http_status        = 536870912;
    $page_authority     = 34359738368;
    $domain_authority   = 68719476736;       // pda
    $time_last_crawled  = 144115188075855872;

    // Sample default: UMCols.freeCols
    $cols = $title | $url | $equity_ext_links | $links | $moz_rank | $subdomain_moz_rank
          | $http_status | $page_authority | $domain_authority | $time_last_crawled;

    if ( $with_spam ) {
        $cols |= $subdomain_spam;
    }
    return $cols;
}

/**
 * Mozscape request signature (sample: Mozscape.signature).
 */
function nslc_moz_signature( $access_id, $secret_key, $expires ) {
    return base64_encode( hash_hmac( 'sha1', $access_id . "\n" . $expires, $secret_key, true ) );
}

/**
 * Low-level signed request (sample: Mozscape.query). GET, or POST when
 * $post_body is given (the sample's batch form: JSON list of URLs).
 *
 * @return array ['success'=>bool,'data'=>mixed,'code'=>int,'error'=>string|null]
 */
function nslc_moz_query( $method, array $params, $post_body = null ) {
    $access_id  = trim( get_option('nslc_moz_api_key', '') );
    $secret_key = trim( get_option('nslc_moz_secret_key', '') );
    if ( $access_id === '' || $secret_key === '' ) {
        return ['success' => false, 'data' => null, 'code' => 0, 'error' => 'No Moz API credentials configured'];
    }

    $expires = time() + 300;
    $params['AccessID']  = $access_id;
    $params['Expires']   = $expires;
    $params['Signature'] = nslc_moz_signature( $access_id, $secret_key, $expires );

    // http_build_query encodes like Python's urlencode (spaces as '+', '/' '+' '=' escaped).
    $request_url = sprintf( NSLC_MOZ_BASE, $method, http_build_query( $params ) );

    $response = ( $post_body === null )
        ? wp_remote_get( $request_url, ['timeout' => 30] )
        : wp_remote_post( $request_url, ['timeout' => 30, 'body' => $post_body] );

    if ( is_wp_error( $response ) ) {
        $msg = 'Moz request failed: ' . $response->get_error_message();
        error_log( 'NSLC: ' . $msg );
        return ['success' => false, 'data' => null, 'code' => 0, 'error' => $msg];
    }

    $code = (int) wp_remote_retrieve_response_code( $response );
    $body = wp_remote_retrieve_body( $response );

    if ( $code !== 200 ) {
        error_log( 'NSLC: Moz v1 error (HTTP ' . $code . '): ' . substr( $body, 0, 500 ) );
        return ['success' => false, 'data' => null, 'code' => $code, 'error' => nslc_moz_describe_error( $code, $body )];
    }

    $data = json_decode( $body, true );
    if ( $data === null ) {
        error_log( 'NSLC: Moz v1 non-JSON response: ' . substr( $body, 0, 500 ) );
        return ['success' => false, 'data' => null, 'code' => $code, 'error' => 'Unexpected Moz response: ' . substr( wp_strip_all_tags( $body ), 0, 150 )];
    }

    return ['success' => true, 'data' => $data, 'code' => $code, 'error' => null];
}

/**
 * Run a url-metrics query, asking for Spam Score unless this account is known
 * not to have it. On 401/403 with the paid column, retry with free columns.
 */
function nslc_moz_query_with_spam_fallback( $method, $post_body = null ) {
    $with_spam = ! get_transient( 'nslc_moz_no_spam_col' );
    $res = nslc_moz_query( $method, ['Cols' => nslc_moz_cols( $with_spam )], $post_body );

    if ( ! $res['success'] && $with_spam && in_array( $res['code'], [401, 403], true ) ) {
        $retry = nslc_moz_query( $method, ['Cols' => nslc_moz_cols( false )], $post_body );
        if ( $retry['success'] ) {
            set_transient( 'nslc_moz_no_spam_col', 1, DAY_IN_SECONDS );
        }
        $res = $retry;
    }
    return $res;
}

/**
 * Convert one url-metrics row into the plugin's result shape.
 */
function nslc_moz_row_to_result( $row ) {
    if ( ! is_array( $row ) ) {
        return ['success' => false, 'error' => 'Empty Moz result', 'fatal' => false];
    }
    $da   = isset( $row['pda'] ) ? (int) round( (float) $row['pda'] ) : null;
    $spam = isset( $row['fspsc'] ) && is_numeric( $row['fspsc'] ) ? (int) $row['fspsc'] : null;
    if ( $spam !== null && $spam < 0 ) {
        $spam = null;
    }
    return [
        'success'          => true,
        'da'               => $da,
        'spam_score'       => $spam,
        'da_delta'         => null, // not available in v1
        'spam_score_delta' => null, // not available in v1
        'error'            => null,
        'fatal'            => false,
    ];
}

function nslc_moz_is_fatal( array $res ) {
    return in_array( $res['code'], [401, 403], true )
        || ( $res['code'] === 0 && strpos( (string) $res['error'], 'credentials' ) !== false );
}

/**
 * Domain metrics for one domain (sample: client.urlMetrics(domain)).
 *
 * @return array ['success'=>bool,'da'=>int|null,'spam_score'=>int|null,
 *                'da_delta'=>null,'spam_score_delta'=>null,'error'=>string|null,'fatal'=>bool]
 *         'fatal' = true when retrying other domains is pointless (bad credentials).
 */
function nslc_call_moz_domain( $domain ) {
    $res = nslc_moz_query_with_spam_fallback( 'url-metrics/' . rawurlencode( $domain ) );

    if ( ! $res['success'] ) {
        return ['success' => false, 'error' => $res['error'], 'fatal' => nslc_moz_is_fatal( $res )];
    }

    // The sample reads y[0]['pda'], i.e. a list; accept a single object too.
    $row = $res['data'];
    if ( is_array( $row ) && isset( $row[0] ) && is_array( $row[0] ) ) {
        $row = $row[0];
    }
    $result = nslc_moz_row_to_result( $row );
    if ( $result['success'] ) {
        error_log( 'NSLC: Moz v1 ' . $domain . ' → DA ' . ( $result['da'] ?? 'n/a' ) . ', Spam ' . ( $result['spam_score'] ?? 'n/a' ) );
    }
    return $result;
}

/**
 * Metrics for up to NSLC_MOZ_BATCH domains in ONE request (sample:
 * client.urlMetrics([...]) → POST url-metrics with a JSON list).
 * If the batch form is rejected (non-credential error or unexpected shape),
 * batching is disabled for a day and every domain is returned as
 * 'retry' (looked up one by one in later requests).
 *
 * @return array [domain => result] where result may be ['retry' => true]
 */
function nslc_call_moz_domains( array $domains ) {
    $domains = array_values( array_unique( array_filter( $domains ) ) );
    if ( ! $domains ) {
        return [];
    }
    if ( count( $domains ) === 1 || get_transient( 'nslc_moz_no_batch' ) ) {
        $first = array_shift( $domains );
        $out = [ $first => nslc_call_moz_domain( $first ) ];
        foreach ( $domains as $d ) {
            $out[ $d ] = ['retry' => true];
        }
        return $out;
    }

    $res = nslc_moz_query_with_spam_fallback( 'url-metrics', wp_json_encode( $domains ) );

    if ( ! $res['success'] && nslc_moz_is_fatal( $res ) ) {
        $fail = ['success' => false, 'error' => $res['error'], 'fatal' => true];
        return array_fill_keys( $domains, $fail );
    }

    if ( ! $res['success'] || ! is_array( $res['data'] ) || ! isset( $res['data'][0] ) || count( $res['data'] ) !== count( $domains ) ) {
        error_log( 'NSLC: Moz batch request not usable (' . ( $res['error'] ?? 'unexpected shape' ) . '); falling back to single requests.' );
        set_transient( 'nslc_moz_no_batch', 1, DAY_IN_SECONDS );
        // Don't fire a second request now (keep the 10 s spacing): requeue all.
        return array_fill_keys( $domains, ['retry' => true] );
    }

    $out = [];
    foreach ( $domains as $i => $d ) {
        $out[ $d ] = nslc_moz_row_to_result( $res['data'][ $i ] );
    }
    return $out;
}

/**
 * Per-domain cache of Moz results (DA changes slowly).
 */
function nslc_moz_cache_get( $domain ) {
    $hit = get_transient( 'nslc_moz_' . md5( $domain ) );
    return is_array( $hit ) ? $hit : null;
}
function nslc_moz_cache_set( $domain, array $result ) {
    set_transient( 'nslc_moz_' . md5( $domain ), $result, NSLC_MOZ_CACHE_TTL );
}

/**
 * Single-URL convenience wrapper (kept for backwards compatibility).
 */
function nslc_call_moz_api( $url ) {
    $domain = nslc_extract_domain( $url );
    if ( ! $domain ) {
        return ['success' => false, 'error' => 'Invalid URL'];
    }
    return nslc_call_moz_domain( $domain );
}

/**
 * Turn an HTTP error from Moz into a message a user can act on.
 */
function nslc_moz_describe_error( $code, $body ) {
    $detail = '';
    $json = json_decode( $body, true );
    if ( is_array( $json ) ) {
        foreach ( ['error_message', 'message', 'error', 'status'] as $k ) {
            if ( ! empty( $json[ $k ] ) && is_string( $json[ $k ] ) ) {
                $detail = $json[ $k ];
                break;
            }
        }
    }
    if ( $detail === '' ) {
        $detail = substr( trim( wp_strip_all_tags( $body ) ), 0, 150 );
    }

    switch ( $code ) {
        case 401:
        case 403:
            $hint = 'Moz rejected the request (check Access ID / Secret Key, or the server clock for the signature expiry).';
            break;
        case 429:
            $hint = 'Moz rate limit reached.';
            break;
        default:
            $hint = 'Moz API error.';
    }

    return $hint . ' (HTTP ' . $code . ( $detail !== '' ? ': ' . $detail : '' ) . ')';
}

/**
 * Extract domain from URL (lowercased, "www." removed), like the sample's
 * tldextract registered_domain for ordinary hosts.
 */
function nslc_extract_domain( $url ) {
    $parsed = wp_parse_url( $url );
    $host = isset( $parsed['host'] ) ? strtolower( $parsed['host'] ) : '';

    if ( $host === '' ) {
        return null;
    }
    if ( strpos( $host, 'www.' ) === 0 ) {
        $host = substr( $host, 4 );
    }
    return $host;
}

/**
 * Store Moz metrics in database. NULLs are written as SQL NULL.
 */
function nslc_store_moz_metrics( $link_id, $da, $spam_score, $da_delta, $spam_score_delta ) {
    global $wpdb;
    $table = $wpdb->prefix . 'nslc_links';

    $wpdb->update(
        $table,
        [
            'moz_da'               => $da,
            'moz_spam_score'       => $spam_score,
            'moz_da_delta'         => $da_delta,
            'moz_spam_score_delta' => $spam_score_delta,
            'moz_error'            => null,
        ],
        ['id' => $link_id],
        ['%d', '%d', '%f', '%f', '%s'],
        ['%d']
    );
}
