<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * OpenAI API client for relevance scoring
 */

define('NSLC_OPENAI_ENDPOINT', 'https://api.openai.com/v1/chat/completions');
define('NSLC_OPENAI_MODEL', 'gpt-4o-mini');
define('NSLC_OPENAI_CACHE_TTL', 30 * DAY_IN_SECONDS);

/**
 * Build everything needed to score one link (prompt, headers, body, cache key).
 * Returns ['ok'=>true, 'headers'=>[], 'body'=>string, 'cache_key'=>string]
 *      or ['ok'=>false, 'error'=>string].
 */
function nslc_openai_prepare( $link_id ) {
    $api_key = get_option('nslc_openai_api_key', '');
    if ( empty($api_key) ) {
        return ['ok' => false, 'error' => 'No OpenAI API key configured'];
    }

    $prompt = nslc_build_relevance_prompt( $link_id );
    if ( ! $prompt ) {
        return ['ok' => false, 'error' => 'Failed to build prompt'];
    }

    $system = nslc_load_system_instructions();
    if ( ! $system ) {
        $system = 'You are a semantic relevance evaluator. Respond with ONLY a valid JSON object containing relevance_score and rationale fields. Do not include any text before or after the JSON.';
    }

    $payload = [
        'model'       => NSLC_OPENAI_MODEL,
        'messages'    => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user',   'content' => $prompt],
        ],
        'temperature' => 0.3,
        'max_tokens'  => 100,
    ];

    return [
        'ok'        => true,
        'headers'   => [
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type'  => 'application/json',
        ],
        'body'      => wp_json_encode( $payload ),
        // Same model + system + prompt => same answer; reuse it.
        'cache_key' => 'nslc_ai_' . md5( NSLC_OPENAI_MODEL . "\n" . $system . "\n" . $prompt ),
    ];
}

/**
 * Interpret an OpenAI HTTP response for one link: parse, store, cache.
 * Returns ['success'=>bool, 'score'=>int, 'rationale'=>string, 'error'=>string].
 */
function nslc_openai_handle_response( $link_id, $code, $body, $cache_key = '' ) {
    $code = (int) $code;
    $is_html = ( stripos( (string) $body, '<html' ) !== false );

    if ( $code !== 200 ) {
        if ( $is_html ) {
            $error_msg = 'OpenAI API returned HTML error';
            if ( preg_match('/<title>([^<]+)<\/title>/i', $body, $matches) ) {
                $error_msg = $matches[1];
            }
            return ['success' => false, 'error' => $error_msg . ' (HTTP ' . $code . ')'];
        }
        $data = json_decode( (string) $body, true );
        $detail = isset($data['error']['message']) ? ': ' . mb_strimwidth( $data['error']['message'], 0, 120, '…' ) : '';
        return ['success' => false, 'error' => 'OpenAI API error: HTTP ' . $code . $detail];
    }

    if ( $is_html ) {
        return ['success' => false, 'error' => 'OpenAI returned HTML instead of JSON'];
    }

    $data = json_decode( (string) $body, true );
    if ( ! $data || empty($data['choices']) ) {
        if ( isset($data['error']) ) {
            return ['success' => false, 'error' => 'OpenAI error: ' . ($data['error']['message'] ?? 'Unknown error')];
        }
        return ['success' => false, 'error' => 'Invalid OpenAI response: ' . substr( (string) $body, 0, 100 )];
    }

    $message = $data['choices'][0]['message']['content'] ?? '';
    if ( empty($message) ) {
        return ['success' => false, 'error' => 'Empty response from OpenAI'];
    }

    // Store raw response for debugging
    global $wpdb;
    $url = $wpdb->get_var( $wpdb->prepare( "SELECT link_url FROM " . $wpdb->prefix . "nslc_links WHERE id = %d", $link_id ) );
    nslc_store_openai_response( $link_id, $url ? $url : 'Unknown', $message );

    // Parse "Score: N Rationale: …" or JSON {"relevance_score": N, "rationale": "…"}.
    $parsed = nslc_parse_relevance_reply( $message );
    if ( $parsed['score'] === null ) {
        return [
            'success' => false,
            'error'   => 'Reply not in expected format: "' . mb_strimwidth( preg_replace('/\s+/', ' ', $message), 0, 80, '…' ) . '"',
        ];
    }

    // Store the extracted score (also clears any earlier openai_error)
    nslc_store_relevance_score( $link_id, $parsed['score'], $parsed['rationale'] );
    if ( $cache_key ) {
        set_transient( $cache_key, ['score' => $parsed['score'], 'rationale' => $parsed['rationale']], NSLC_OPENAI_CACHE_TTL );
    }

    return ['success' => true, 'score' => $parsed['score'], 'rationale' => $parsed['rationale']];
}

/**
 * Score one link (sequential). Returns ['success'=>bool,'score'=>int,'rationale'=>string,'error'=>string].
 */
function nslc_call_openai_for_relevance( $link_id ) {
    $prep = nslc_openai_prepare( $link_id );
    if ( ! $prep['ok'] ) {
        return ['success' => false, 'error' => $prep['error']];
    }

    $response = wp_remote_post( NSLC_OPENAI_ENDPOINT, [
        'timeout' => 30,
        'headers' => $prep['headers'],
        'body'    => $prep['body'],
    ] );

    if ( is_wp_error($response) ) {
        return ['success' => false, 'error' => $response->get_error_message()];
    }

    return nslc_openai_handle_response(
        $link_id,
        wp_remote_retrieve_response_code( $response ),
        wp_remote_retrieve_body( $response ),
        $prep['cache_key']
    );
}

/**
 * Score several links at once: cached answers are reused, the rest are sent
 * to OpenAI in parallel. Returns [link_id => result (+ 'cached' => bool)].
 */
function nslc_openai_score_links_parallel( array $link_ids, $use_cache = true ) {
    $results  = [];
    $requests = [];
    $keys     = [];

    foreach ( $link_ids as $id ) {
        $id = (int) $id;
        $prep = nslc_openai_prepare( $id );
        if ( ! $prep['ok'] ) {
            $results[$id] = ['success' => false, 'error' => $prep['error'], 'cached' => false];
            continue;
        }
        if ( $use_cache ) {
            $hit = get_transient( $prep['cache_key'] );
            if ( is_array($hit) && isset($hit['score']) ) {
                nslc_store_relevance_score( $id, (int) $hit['score'], (string) $hit['rationale'] );
                $results[$id] = ['success' => true, 'score' => (int) $hit['score'], 'rationale' => (string) $hit['rationale'], 'cached' => true];
                continue;
            }
        }
        $requests[$id] = [
            'url'     => NSLC_OPENAI_ENDPOINT,
            'type'    => 'POST',
            'headers' => $prep['headers'],
            'data'    => $prep['body'],
        ];
        $keys[$id] = $prep['cache_key'];
    }

    if ( ! $requests ) {
        return $results;
    }

    if ( ! class_exists('\WpOrg\Requests\Requests') ) {
        foreach ( array_keys($requests) as $id ) {
            $results[$id] = nslc_call_openai_for_relevance( $id ) + ['cached' => false];
        }
        return $results;
    }

    $responses = \WpOrg\Requests\Requests::request_multiple( $requests, [
        'timeout'         => 30,
        'connect_timeout' => 10,
        'verify'          => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
    ] );

    foreach ( $requests as $id => $req ) {
        $resp = isset($responses[$id]) ? $responses[$id] : null;
        if ( $resp instanceof \WpOrg\Requests\Response ) {
            $results[$id] = nslc_openai_handle_response( $id, $resp->status_code, $resp->body, $keys[$id] ) + ['cached' => false];
        } else {
            $msg = ( $resp instanceof \Exception ) ? $resp->getMessage() : 'OpenAI request failed';
            $results[$id] = ['success' => false, 'error' => $msg, 'cached' => false];
        }
    }
    return $results;
}

/**
 * Parse a relevance reply. Accepts:
 *   Score: 35  Rationale: …            (format the parser always used)
 *   {"relevance_score": 35, "rationale": "…"}   (format prompt.yaml describes),
 *   optionally wrapped in ```json fences.
 * Returns ['score' => int|null, 'rationale' => string]; score null = unparseable.
 */
function nslc_parse_relevance_reply( $message ) {
    $text = trim( (string) $message );
    $text = preg_replace( '/^```(?:json)?\s*|\s*```$/i', '', $text );

    $score = null;
    $rationale = '';

    $json = json_decode( $text, true );
    if ( ! is_array( $json ) && preg_match( '/\{.*\}/s', $text, $m ) ) {
        $json = json_decode( $m[0], true );
    }
    if ( is_array( $json ) ) {
        foreach ( ['relevance_score', 'score'] as $k ) {
            if ( isset( $json[ $k ] ) && is_numeric( $json[ $k ] ) ) {
                $score = (int) round( $json[ $k ] );
                break;
            }
        }
        if ( isset( $json['rationale'] ) && is_string( $json['rationale'] ) ) {
            $rationale = trim( $json['rationale'] );
        }
    }

    if ( $score === null && preg_match( '/Score:\s*(\d+)/i', $text, $m ) ) {
        $score = (int) $m[1];
    }
    if ( $rationale === '' && preg_match( '/Rationale:\s*(.*?)$/is', $text, $m ) ) {
        $rationale = trim( $m[1] );
    }

    if ( $score !== null && ( $score < 0 || $score > 100 ) ) {
        $score = null;
    }

    return ['score' => $score, 'rationale' => $rationale];
}

/**
 * AJAX handler to enqueue links for OpenAI enrichment
 */
add_action('wp_ajax_nslc_enqueue_openai', 'nslc_enqueue_openai_handler');

function nslc_enqueue_openai_handler() {
    if ( ! current_user_can('manage_options') ) {
        wp_send_json(['error' => 'Unauthorized']);
    }

    if ( empty($_REQUEST['nonce']) || ! wp_verify_nonce($_REQUEST['nonce'], 'nslc_enqueue_openai') ) {
        wp_send_json(['error' => 'Invalid nonce']);
    }

    // Get links awaiting enrichment
    $links = nslc_get_links_for_openai_enrichment();
    if ( empty($links) ) {
        wp_send_json(['success' => false, 'message' => 'No links to enrich']);
    }

    $processed = 0;
    $failed = 0;
    $progress = [];

    foreach ( $links as $link ) {
        $result = nslc_call_openai_for_relevance( $link->id );
        
        if ( $result['success'] ) {
            $processed++;
            $progress[] = "✓ Link #" . $link->id . ": Score " . $result['score'];
        } else {
            $failed++;
            $progress[] = "✗ Link #" . $link->id . ": " . $result['error'];
        }

        // Rate limiting
        sleep(1);
    }

    wp_send_json([
        'success' => true,
        'processed' => $processed,
        'failed' => $failed,
        'progress' => $progress,
    ]);
}
