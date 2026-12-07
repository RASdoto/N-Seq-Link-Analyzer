<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Step-by-step analysis runner.
 *
 * The browser starts a job (links are extracted and the table appears with
 * every link queued), then calls "step" repeatedly. Each step does a small,
 * time-boxed slice of work and returns progress + the refreshed table:
 *
 *   - crawl up to NSLC_JOB_CRAWL_BATCH URLs in parallel
 *   - score up to NSLC_JOB_AI_BATCH crawled links with OpenAI in parallel
 *   - one Moz request (up to NSLC_MOZ_BATCH domains) when NSLC_MOZ_DELAY has passed
 *
 * Crawling and scoring are interleaved, so rows complete from the first steps.
 * Results are cached (crawl 7 days, OpenAI 30 days by prompt, Moz 30 days by
 * domain) and reused unless "Ignore cached results" is ticked.
 *
 * Job state lives in the non-autoloaded option `nslc_job`, so a page refresh
 * resumes the job. A short lock stops two tabs from stepping it at once.
 */

define('NSLC_JOB_OPTION', 'nslc_job');
define('NSLC_JOB_LOCK', 'nslc_job_lock');
define('NSLC_JOB_CRAWL_BATCH', 8);
define('NSLC_JOB_AI_BATCH', 5);
define('NSLC_JOB_STEP_BUDGET', 25);      // seconds of work per step before returning
define('NSLC_JOB_LOG_MAX', 500);         // log lines kept in the job
define('NSLC_CRAWL_CACHE_TTL', 7 * DAY_IN_SECONDS);

add_action('wp_ajax_nslc_job_start',  'nslc_job_start_handler');
add_action('wp_ajax_nslc_job_step',   'nslc_job_step_handler');
add_action('wp_ajax_nslc_job_status', 'nslc_job_status_handler');
add_action('wp_ajax_nslc_job_cancel', 'nslc_job_cancel_handler');

/* ------------------------------------------------------------------ */
/* Job state                                                          */
/* ------------------------------------------------------------------ */

function nslc_job_get() {
    $job = get_option( NSLC_JOB_OPTION );
    return is_array( $job ) ? $job : null;
}

function nslc_job_save( array $job ) {
    $job['updated_at'] = time();
    update_option( NSLC_JOB_OPTION, $job, false );
}

function nslc_job_is_running() {
    $job = nslc_job_get();
    return $job && $job['status'] === 'running';
}

function nslc_job_log( array &$job, $line ) {
    $job['log'][] = $line;
    $over = count( $job['log'] ) - NSLC_JOB_LOG_MAX;
    if ( $over > 0 ) {
        $job['log'] = array_slice( $job['log'], $over );
        $job['log_base'] += $over; // index of the first kept line
    }
}

/* ------------------------------------------------------------------ */
/* Link extraction (shared with the confirm-dialog preview)           */
/* ------------------------------------------------------------------ */

function nslc_extraction_cache_key( array $post_ids ) {
    $ids = array_map( 'intval', $post_ids );
    sort( $ids );
    return 'nslc_extract_' . get_current_user_id() . '_' . md5( implode( ',', $ids ) );
}

/**
 * Extract outbound links for posts without storing them. The result is kept
 * for 15 minutes so the run doesn't repeat the preview's extraction.
 */
function nslc_extract_links_for_posts_cached( array $post_ids ) {
    $key = nslc_extraction_cache_key( $post_ids );
    $links = get_transient( $key );
    if ( is_array( $links ) ) {
        return $links;
    }
    $links = [];
    foreach ( $post_ids as $pid ) {
        foreach ( nslc_extract_links_from_post( $pid ) as $l ) {
            $links[] = $l;
        }
    }
    set_transient( $key, $links, 15 * MINUTE_IN_SECONDS );
    return $links;
}

/* ------------------------------------------------------------------ */
/* AJAX: start                                                        */
/* ------------------------------------------------------------------ */

function nslc_job_start_handler() {
    if ( ! current_user_can('manage_options') ) {
        wp_send_json_error( ['message' => 'Unauthorized'] );
    }
    if ( empty($_POST['nslc_analyze_nonce']) || ! wp_verify_nonce( $_POST['nslc_analyze_nonce'], 'nslc_run_analysis' ) ) {
        wp_send_json_error( ['message' => 'Invalid request'] );
    }

    list( $post_ids ) = nslc_collect_post_ids_from_params( $_POST );
    if ( empty($post_ids) ) {
        wp_send_json_error( ['message' => 'No posts selected. Please select posts using the filters above.'] );
    }

    $force = ! empty( $_POST['nslc_force_refresh'] );
    $links = nslc_extract_links_for_posts_cached( $post_ids );
    delete_transient( nslc_extraction_cache_key( $post_ids ) );

    if ( empty($links) ) {
        wp_send_json_error( ['message' => 'No outbound links found for the selected posts.'] );
    }

    // Fresh table for this run, then store every link (queued).
    nslc_reset_analysis_table();
    foreach ( $links as $l ) {
        nslc_store_link_context( $l );
    }

    // Crawl queue: normalized URL => raw link_urls that map to it.
    $crawl_queue = [];
    foreach ( $links as $l ) {
        $crawl_queue[ nslc_normalize_url_for_moz( $l['link_url'] ) ][ $l['link_url'] ] = true;
    }
    foreach ( $crawl_queue as $u => $raws ) {
        $crawl_queue[ $u ] = array_keys( $raws );
    }

    // Moz queue: domain => link ids.
    global $wpdb;
    $rows = $wpdb->get_results( "SELECT id, link_url FROM " . NSLC_TABLE );
    $moz_ids = [];
    foreach ( $rows as $r ) {
        $d = nslc_extract_domain( $r->link_url );
        if ( $d ) {
            $moz_ids[ $d ][] = (int) $r->id;
        } else {
            nslc_store_moz_error( [ (int) $r->id ], 'Invalid URL: no domain' );
        }
    }

    $job = [
        'id'          => wp_generate_password( 8, false ),
        'status'      => 'running',
        'force'       => $force,
        'started_at'  => time(),
        'updated_at'  => time(),
        'post_count'  => count( $post_ids ),
        'link_count'  => count( $links ),
        'crawl_queue' => $crawl_queue,
        'crawl_total' => count( $crawl_queue ),
        'moz_ids'     => $moz_ids,
        'moz_queue'   => array_keys( $moz_ids ),
        'moz_total'   => count( $moz_ids ),
        'moz_done'    => 0,
        'moz_last_at' => 0,
        'moz_stopped' => false,
        'ai_stopped'  => false,
        'log'         => [],
        'log_base'    => 0,
    ];

    nslc_job_log( $job, '[START] ' . count( $links ) . ' outbound link(s) in ' . count( $post_ids ) . ' post(s): '
        . $job['crawl_total'] . ' unique URL(s), ' . $job['moz_total'] . ' domain(s).'
        . ( $force ? ' Ignoring cached results.' : '' ) );

    // Moz cache hits are applied immediately (no request needed).
    if ( ! $force ) {
        $hits = 0;
        foreach ( $job['moz_queue'] as $i => $domain ) {
            $cached = nslc_moz_cache_get( $domain );
            if ( $cached ) {
                nslc_job_apply_moz_result( $job, $domain, $cached );
                unset( $job['moz_queue'][ $i ] );
                $hits++;
            }
        }
        $job['moz_queue'] = array_values( $job['moz_queue'] );
        if ( $hits ) {
            nslc_job_log( $job, "  Moz: {$hits} domain(s) reused from cache (≤30 days old)." );
        }
    }

    nslc_job_save( $job );
    wp_send_json_success( nslc_job_payload( $job, 0 ) );
}

/* ------------------------------------------------------------------ */
/* AJAX: step                                                         */
/* ------------------------------------------------------------------ */

function nslc_job_step_handler() {
    if ( ! current_user_can('manage_options') ) {
        wp_send_json_error( ['message' => 'Unauthorized'] );
    }
    if ( empty($_POST['nonce']) || ! wp_verify_nonce( $_POST['nonce'], 'nslc_job' ) ) {
        wp_send_json_error( ['message' => 'Invalid request'] );
    }
    $log_offset = isset($_POST['log_offset']) ? (int) $_POST['log_offset'] : 0;

    $job = nslc_job_get();
    if ( ! $job ) {
        wp_send_json_error( ['message' => 'No analysis job found.'] );
    }
    if ( $job['status'] !== 'running' ) {
        wp_send_json_success( nslc_job_payload( $job, $log_offset ) );
    }

    // One step at a time (another tab may be stepping the same job).
    if ( get_transient( NSLC_JOB_LOCK ) ) {
        wp_send_json_success( ['busy' => true] + nslc_job_payload( $job, $log_offset, false ) );
    }
    set_transient( NSLC_JOB_LOCK, 1, 120 );
    if ( function_exists('set_time_limit') ) {
        @set_time_limit( 180 );
    }

    $t0 = microtime( true );
    $elapsed = function () use ( $t0 ) { return microtime( true ) - $t0; };

    nslc_job_step_crawl( $job );

    if ( $elapsed() < NSLC_JOB_STEP_BUDGET ) {
        nslc_job_step_openai( $job );
    }

    // Moz: one request when the 10 s spacing allows. If nothing else is left
    // to do, wait for the spacing (within the step budget) instead of idling.
    if ( ! empty($job['moz_queue']) && ! $job['moz_stopped'] ) {
        $wait = ( $job['moz_last_at'] + NSLC_MOZ_DELAY ) - time();
        $other_work_left = ! empty($job['crawl_queue']) || nslc_job_ai_remaining( $job ) > 0;
        if ( $wait > 0 && ! $other_work_left && $elapsed() + $wait < NSLC_JOB_STEP_BUDGET ) {
            sleep( $wait );
            $wait = 0;
        }
        if ( $wait <= 0 && $elapsed() < NSLC_JOB_STEP_BUDGET ) {
            nslc_job_step_moz( $job );
        }
    }

    // Finished?
    if ( empty($job['crawl_queue']) && nslc_job_ai_remaining( $job ) === 0
        && ( empty($job['moz_queue']) || $job['moz_stopped'] ) ) {
        $job['status'] = 'done';
        $secs = time() - $job['started_at'];
        nslc_job_log( $job, '' );
        nslc_job_log( $job, sprintf( '[COMPLETE] Finished in %dm %02ds.', floor( $secs / 60 ), $secs % 60 ) );
        update_option( 'nslc_last_analysis_completed', current_time('mysql'), false );
        if ( function_exists('nslc_save_cache') ) {
            nslc_save_cache( nslc_get_all_links() );
        }
    }

    nslc_job_save( $job );
    delete_transient( NSLC_JOB_LOCK );
    wp_send_json_success( nslc_job_payload( $job, $log_offset ) );
}

/* ------------------------------------------------------------------ */
/* Step parts                                                         */
/* ------------------------------------------------------------------ */

function nslc_job_step_crawl( array &$job ) {
    if ( empty($job['crawl_queue']) ) {
        return;
    }
    $batch = array_slice( $job['crawl_queue'], 0, NSLC_JOB_CRAWL_BATCH, true );
    foreach ( array_keys($batch) as $u ) {
        unset( $job['crawl_queue'][ $u ] );
    }

    $results = [];
    $to_fetch = [];
    foreach ( $batch as $url => $raws ) {
        $hit = $job['force'] ? false : get_transient( 'nslc_crawl_' . md5( $url ) );
        if ( is_array($hit) ) {
            $results[ $url ] = $hit + ['cached' => true];
        } else {
            $to_fetch[] = $url;
        }
    }
    if ( $to_fetch ) {
        foreach ( nslc_crawl_urls_parallel( $to_fetch, 200 ) as $url => $res ) {
            $results[ $url ] = $res;
            // Cache definitive outcomes only (not timeouts / 5xx / rate limits).
            $code = (int) $res['status'];
            $definitive = $res['success']
                || in_array( $res['error'], ['no_content', 'non_html_content'], true )
                || ( $code >= 400 && $code < 500 && ! in_array( $code, [408, 429], true ) );
            if ( $definitive ) {
                set_transient( 'nslc_crawl_' . md5( $url ), $res, NSLC_CRAWL_CACHE_TTL );
            }
        }
    }

    $done_before = $job['crawl_total'] - count( $job['crawl_queue'] ) - count( $batch );
    $n = 0;
    foreach ( $batch as $url => $raws ) {
        $n++;
        $res = isset($results[ $url ]) ? $results[ $url ] : ['success' => false, 'status' => 0, 'title' => '', 'snippet' => '', 'error' => 'fetch_failed', 'message' => ''];
        $http_status = (int) $res['status'];
        $status  = $res['success'] ? 'success' : ( $res['error'] ? $res['error'] : 'unknown_error' );
        $message = isset($res['message']) && $res['message'] ? $res['message'] : ( $http_status ? 'HTTP ' . $http_status : '' );

        foreach ( $raws as $raw ) {
            nslc_update_crawl_result( $raw, $res['title'], $res['snippet'], $status, $message, $http_status );
        }

        $detail = $http_status ? "HTTP $http_status" : '';
        if ( ! $res['success'] && $status !== "HTTP $http_status" ) {
            $reason = $status . ( $message !== '' && $message !== "HTTP $http_status" ? ': ' . $message : '' );
            $detail = $detail !== '' ? "$detail · $reason" : $reason;
        }
        if ( ! empty($res['cached']) ) {
            $detail .= ' · cached';
        }
        $short = strlen( $url ) > 60 ? substr( $url, 0, 57 ) . '...' : $url;
        nslc_job_log( $job, '  Crawl ' . ( $res['success'] ? '✓' : '✗' ) . ' [' . ( $done_before + $n ) . '/' . $job['crawl_total'] . "] $short [$detail]" );
    }
}

/** Links crawled OK that still need an OpenAI answer. */
function nslc_job_ai_remaining( array $job ) {
    if ( $job['ai_stopped'] ) {
        return 0;
    }
    global $wpdb;
    return (int) $wpdb->get_var(
        "SELECT COUNT(*) FROM " . NSLC_TABLE . "
         WHERE crawl_status = 'success' AND openai_relevance_score IS NULL
           AND openai_error IS NULL AND target_title IS NOT NULL AND target_snippet IS NOT NULL"
    );
}

function nslc_job_step_openai( array &$job ) {
    if ( $job['ai_stopped'] ) {
        return;
    }
    global $wpdb;
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, link_url FROM " . NSLC_TABLE . "
         WHERE crawl_status = 'success' AND openai_relevance_score IS NULL
           AND openai_error IS NULL AND target_title IS NOT NULL AND target_snippet IS NOT NULL
         ORDER BY id ASC LIMIT %d",
        NSLC_JOB_AI_BATCH
    ) );
    if ( ! $rows ) {
        return;
    }

    $urls = [];
    foreach ( $rows as $r ) {
        $urls[ (int) $r->id ] = $r->link_url;
    }
    $results = nslc_openai_score_links_parallel( array_keys( $urls ), ! $job['force'] );

    foreach ( $results as $id => $res ) {
        $short = strlen( $urls[ $id ] ) > 50 ? substr( $urls[ $id ], 0, 47 ) . '...' : $urls[ $id ];
        if ( $res['success'] ) {
            nslc_job_log( $job, "  OpenAI ✓ $short → score {$res['score']}" . ( ! empty($res['cached']) ? ' · cached' : '' ) );
            continue;
        }
        nslc_store_openai_error( $id, $res['error'] );
        nslc_job_log( $job, "  OpenAI ✗ $short → {$res['error']}" );

        // Errors that will hit every link: stop scoring and say so on all rows.
        $fatal = strpos( $res['error'], 'No OpenAI API key' ) === 0
            || strpos( $res['error'], 'HTTP 401' ) !== false
            || stripos( $res['error'], 'insufficient_quota' ) !== false
            || stripos( $res['error'], 'exceeded your current quota' ) !== false;
        if ( $fatal && ! $job['ai_stopped'] ) {
            $job['ai_stopped'] = true;
            $wpdb->query( $wpdb->prepare(
                "UPDATE " . NSLC_TABLE . " SET openai_error = %s
                 WHERE openai_relevance_score IS NULL AND openai_error IS NULL
                   AND (crawl_status = 'success' OR crawl_status IS NULL)",
                $res['error']
            ) );
            nslc_job_log( $job, '  OpenAI stopped: ' . $res['error'] );
        }
    }
}

function nslc_job_apply_moz_result( array &$job, $domain, array $res ) {
    $ids = isset($job['moz_ids'][ $domain ]) ? $job['moz_ids'][ $domain ] : [];
    if ( $res['success'] ) {
        foreach ( $ids as $id ) {
            nslc_store_moz_metrics( $id, $res['da'], $res['spam_score'], $res['da_delta'], $res['spam_score_delta'] );
        }
    } else {
        nslc_store_moz_error( $ids, $res['error'] );
    }
    $job['moz_done']++;
}

function nslc_job_step_moz( array &$job ) {
    $batch = array_slice( $job['moz_queue'], 0, NSLC_MOZ_BATCH );
    $results = nslc_call_moz_domains( $batch );
    $job['moz_last_at'] = time();

    $retry = [];
    foreach ( $batch as $domain ) {
        $res = isset($results[ $domain ]) ? $results[ $domain ] : ['success' => false, 'error' => 'No Moz result', 'fatal' => false];
        if ( ! empty($res['retry']) ) {
            $retry[] = $domain;
            continue;
        }
        nslc_job_apply_moz_result( $job, $domain, $res );
        if ( $res['success'] ) {
            nslc_moz_cache_set( $domain, $res );
            nslc_job_log( $job, "  Moz ✓ [{$job['moz_done']}/{$job['moz_total']}] $domain DA: " . ( $res['da'] ?? '—' ) . ', Spam: ' . ( $res['spam_score'] ?? '—' ) );
        } else {
            nslc_job_log( $job, "  Moz ✗ [{$job['moz_done']}/{$job['moz_total']}] $domain → {$res['error']}" );
        }
    }
    $job['moz_queue'] = array_merge( $retry, array_slice( $job['moz_queue'], count( $batch ) ) );
    if ( $retry && count( $retry ) === count( $batch ) ) {
        nslc_job_log( $job, '  Moz: multi-domain request not accepted; continuing one domain per request.' );
    }

    // Credential errors fail every domain: stop and record it on the rest.
    foreach ( $results as $res ) {
        if ( ! empty($res['fatal']) ) {
            foreach ( $job['moz_queue'] as $d ) {
                nslc_store_moz_error( $job['moz_ids'][ $d ], 'Skipped: Moz stopped after a credential error' );
            }
            $job['moz_queue']   = [];
            $job['moz_stopped'] = true;
            nslc_job_log( $job, '  Moz stopped: ' . $res['error'] );
            break;
        }
    }
}

/* ------------------------------------------------------------------ */
/* AJAX: status / cancel                                              */
/* ------------------------------------------------------------------ */

function nslc_job_status_handler() {
    if ( ! current_user_can('manage_options') ) {
        wp_send_json_error( ['message' => 'Unauthorized'] );
    }
    if ( empty($_POST['nonce']) || ! wp_verify_nonce( $_POST['nonce'], 'nslc_job' ) ) {
        wp_send_json_error( ['message' => 'Invalid request'] );
    }
    $job = nslc_job_get();
    if ( ! $job ) {
        wp_send_json_success( ['job' => null] + nslc_job_tables_html() );
    }
    wp_send_json_success( nslc_job_payload( $job, isset($_POST['log_offset']) ? (int) $_POST['log_offset'] : 0 ) );
}

function nslc_job_cancel_handler() {
    if ( ! current_user_can('manage_options') ) {
        wp_send_json_error( ['message' => 'Unauthorized'] );
    }
    if ( empty($_POST['nonce']) || ! wp_verify_nonce( $_POST['nonce'], 'nslc_job' ) ) {
        wp_send_json_error( ['message' => 'Invalid request'] );
    }
    $job = nslc_job_get();
    if ( $job && $job['status'] === 'running' ) {
        $job['status'] = 'cancelled';
        nslc_job_log( $job, '[CANCELLED] Stopped by user. Finished rows are kept.' );
        nslc_job_save( $job );
        delete_transient( NSLC_JOB_LOCK );
    }
    wp_send_json_success( $job ? nslc_job_payload( $job, 0 ) : ['job' => null] );
}

/* ------------------------------------------------------------------ */
/* Payload                                                            */
/* ------------------------------------------------------------------ */

function nslc_job_tables_html() {
    ob_start();
    nslc_display_last_analysed_container();
    $last = ob_get_clean();
    ob_start();
    nslc_display_relevance_scores_table();
    $table = ob_get_clean();
    return ['last_analysed' => $last, 'table_html' => $table];
}

function nslc_job_payload( array $job, $log_offset = 0, $with_tables = true ) {
    global $wpdb;
    $t = NSLC_TABLE;
    $ai_total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE crawl_status = 'success'" );
    $ai_done  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE crawl_status = 'success' AND (openai_relevance_score IS NOT NULL OR openai_error IS NOT NULL)" );

    $log_offset = max( $log_offset, $job['log_base'] );
    $new_lines  = array_slice( $job['log'], $log_offset - $job['log_base'] );

    $payload = [
        'job' => [
            'status'      => $job['status'],
            'links'       => $job['link_count'],
            'posts'       => $job['post_count'],
            'crawl_done'  => $job['crawl_total'] - count( $job['crawl_queue'] ),
            'crawl_total' => $job['crawl_total'],
            'ai_done'     => $ai_done,
            'ai_total'    => $ai_total,
            'ai_stopped'  => (bool) $job['ai_stopped'],
            'moz_done'    => $job['moz_done'],
            'moz_total'   => $job['moz_total'],
            'moz_stopped' => (bool) $job['moz_stopped'],
            'elapsed'     => time() - $job['started_at'],
        ],
        'log'        => $new_lines,
        'log_offset' => $job['log_base'] + count( $job['log'] ),
    ];
    if ( $with_tables ) {
        $payload += nslc_job_tables_html();
    }
    return $payload;
}
