<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handle admin POST to run analysis.
 * Expects a nonce 'nslc_analyze_nonce' and a submit named 'nslc_run_analysis'.
 * Builds $post_ids from selection inputs and calls nslc_process_posts_for_links().
 */
add_action('admin_post_nslc_run_analysis', 'nslc_handle_analyze_request');
add_action('wp_ajax_nslc_run_analysis', 'nslc_handle_analyze_request');
add_action('wp_ajax_nslc_get_progress', 'nslc_get_progress_handler');
add_action('wp_ajax_nslc_preview_link_count', 'nslc_preview_link_count');
add_action('nslc_run_scheduler', 'nslc_run_scheduled_analysis');

/**
 * Run scheduled analysis on all published posts
 */
function nslc_run_scheduled_analysis() {
    // Get all published posts
    $posts = get_posts([
        'post_type' => 'post',
        'post_status' => 'publish',
        'posts_per_page' => -1,
    ]);

    if (empty($posts)) {
        return;
    }

    $post_ids = array_map(function($post) {
        return $post->ID;
    }, $posts);

    // Log the scheduled run
    update_option('nslc_scheduler_last_run', current_time('mysql'));
    
    // Process all posts
    nslc_process_posts_for_links($post_ids);
}

function nslc_collect_post_ids_from_params( $params ) {
    $post_ids = [];

    // Priority 1: Manual selection - if user provided specific post checkboxes, use those
    if (! empty($params['nslc_manual_posts']) && is_array($params['nslc_manual_posts'])) {
        $post_ids = array_map('intval', $params['nslc_manual_posts']);
        if (! empty($post_ids)) {
            // Return with empty mode since we're not using modes anymore
            return [$post_ids, ''];
        }
    }

    // Priority 2: Filter-based query - apply all provided filters (author + date)
    $query = [
        'post_type'      => 'post',
        'post_status'    => 'publish',
        'fields'         => 'ids',
        'posts_per_page' => -1,
    ];

    // Apply author filter if provided
    if (! empty($params['nslc_author_id'])) {
        $author_id = intval($params['nslc_author_id']);
        if ($author_id) {
            $query['author'] = $author_id;
        }
    }

    // Apply date filter if provided
    $date_from = ! empty($params['nslc_date_from']) ? sanitize_text_field($params['nslc_date_from']) : '';
    $date_to   = ! empty($params['nslc_date_to']) ? sanitize_text_field($params['nslc_date_to']) : '';

    if ($date_from || $date_to) {
        $query['date_query'] = [];
        if ($date_from) {
            $query['date_query'][] = ['after' => $date_from, 'inclusive' => true];
        }
        if ($date_to) {
            $query['date_query'][] = ['before' => $date_to, 'inclusive' => true];
        }
    }

    // Execute query with all active filters
    $posts = get_posts($query);
    $post_ids = $posts ?: [];

    // Return post IDs and empty mode (mode field no longer used)
    return [$post_ids, ''];
}

function nslc_handle_analyze_request() {
    if (! current_user_can('manage_options')) {
        wp_die(__('Unauthorized', 'nslc'));
    }

    if (empty($_REQUEST['nslc_analyze_nonce']) || ! wp_verify_nonce($_REQUEST['nslc_analyze_nonce'], 'nslc_run_analysis')) {
        wp_die(__('Invalid request', 'nslc'));
    }

    list($post_ids, $mode) = nslc_collect_post_ids_from_params($_REQUEST);
    
    // Validate we have post IDs (mode is no longer used in composable filter system)
    if (empty($post_ids)) {
        if (defined('DOING_AJAX') && DOING_AJAX) {
            wp_send_json(['success' => false, 'message' => 'No posts selected. Please select posts using the filters above.', 'count' => 0]);
        }
        $redirect = add_query_arg('nslc_results', '0', admin_url('admin.php?page=nslc-link-checker'));
        wp_redirect($redirect);
        exit;
    }

    // Clear previous analysis results (reset table for fresh analysis)
    if ( function_exists('nslc_reset_analysis_table') ) {
        nslc_reset_analysis_table();
    }

    // Collect progress lines
    $progress_lines = [];

    // 1) Run Phase B extraction (must be available via include)
    $progress_lines[] = "[STEP 1] Extracting outbound links from " . count($post_ids) . " post(s)...";
    
    $processed_links = nslc_process_posts_for_links($post_ids);
    $count = is_array($processed_links) ? count($processed_links) : 0;
    
    $progress_lines[] = "✓ Found " . $count . " outbound link(s) to crawl.";

    // 2) Prepare deduped list of target URLs for crawler (re-uses Moz-normalization helper)
    if (! empty($processed_links) && function_exists('nslc_prepare_moz_batch_from_links')) {
        $urls = nslc_prepare_moz_batch_from_links($processed_links);
        // The crawler works on normalized URLs, but rows store the raw href.
        // Map back so every row gets its crawl result (#fragment / upper-case host).
        $raw_urls_by_crawl_url = [];
        foreach ($processed_links as $l) {
            $raw_urls_by_crawl_url[ nslc_normalize_url_for_moz($l['link_url']) ][ $l['link_url'] ] = true;
        }
    } else {
        $urls = [];
    }

    // 3) Crawl targets and persist results (calls functions from crawler.php and storage.php)
    if (! empty($urls) && function_exists('nslc_crawl_urls') && function_exists('nslc_update_crawl_result')) {
        $progress_lines[] = "";
        $progress_lines[] = "[STEP 2] Crawling " . count($urls) . " unique URL(s) (" . count($processed_links) . " total link instances)...";
        
        // Crawl in reasonably sized chunks to avoid timeouts
        $chunk_size = 20;
        $chunks = array_chunk($urls, $chunk_size);
        $batch_num = 0;
        $processed = 0;
        
        foreach ($chunks as $chunk) {
            $batch_num++;
            $progress_lines[] = "";
            $progress_lines[] = "  [Batch $batch_num/" . count($chunks) . "] Processing " . count($chunk) . " URLs...";
            
            $crawl_results = nslc_crawl_urls($chunk, 200);
            
            foreach ($crawl_results as $url => $res) {
                $processed++;
                
                // Always store the numeric HTTP status code
                $http_status = isset($res['status']) ? (int)$res['status'] : 0;
                
                // Determine the crawl status (for database column)
                if ($res['success']) {
                    $status = 'success';
                    $status_symbol = '✓';
                } else {
                    $status = isset($res['error']) ? $res['error'] : 'unknown_error';
                    $status_symbol = '✗';
                }
                
                // Build the message (for database column)
                $message = isset($res['message']) ? $res['message'] : '';
                if ($http_status > 0 && empty($message)) {
                    $message = 'HTTP ' . $http_status;
                }
                
                // Progress display
                $url_display = strlen($url) > 50 ? substr($url, 0, 47) . '...' : $url;
                // Show the failure reason too: "HTTP 200" alone hides why a page was rejected.
                $detail = $http_status ? "HTTP $http_status" : '';
                if ( ! $res['success'] && $status !== "HTTP $http_status" ) {
                    $reason = $status;
                    if ( $message !== '' && $message !== "HTTP $http_status" ) {
                        $reason .= ': ' . $message;
                    }
                    $detail = $detail !== '' ? "$detail · $reason" : $reason;
                }
                $progress_lines[] = "    $status_symbol [$processed/" . count($urls) . "] " . $url_display . " [" . $detail . "]";
                
                // Always persist results, even if not successful
                $row_urls = isset($raw_urls_by_crawl_url[$url]) ? array_keys($raw_urls_by_crawl_url[$url]) : [$url];
                foreach ($row_urls as $row_url) {
                    nslc_update_crawl_result(
                        $row_url, 
                        isset($res['title']) ? $res['title'] : '', 
                        isset($res['snippet']) ? $res['snippet'] : '', 
                        $status,
                        $message,
                        $http_status
                    );
                }
            }
            // polite pause between chunks
            sleep(1);
        }
        $progress_lines[] = "";
        $progress_lines[] = "✓ Crawl complete!";
    }

    // Phase D: OpenAI enrichment for relevance scoring
    $progress_lines[] = "";
    $progress_lines[] = "[STEP 3] Running OpenAI relevance analysis...";
    
    if ( function_exists('nslc_get_links_for_openai_enrichment') && function_exists('nslc_call_openai_for_relevance') ) {
        $links_to_enrich = nslc_get_links_for_openai_enrichment();
        $enriched = 0;
        $enrichment_errors = 0;
        
        if ( ! empty($links_to_enrich) ) {
            $total_to_enrich = count($links_to_enrich);
            $progress_lines[] = "  Found " . $total_to_enrich . " link(s) to enrich...";
            
            foreach ( $links_to_enrich as $link ) {
                $result = nslc_call_openai_for_relevance( $link->id );
                
                if ( $result['success'] ) {
                    $enriched++;
                    $progress_lines[] = "    ✓ [" . $enriched . "/" . $total_to_enrich . "] Score: " . $result['score'] . "/100";
                } else {
                    $enrichment_errors++;
                    nslc_store_openai_error( $link->id, $result['error'] );
                    $progress_lines[] = "    ✗ [" . ($enriched + $enrichment_errors) . "/" . $total_to_enrich . "] Error: " . $result['error'];
                }
                
                // Rate limiting for OpenAI
                sleep(1);
            }
            
            $progress_lines[] = "";
            $progress_lines[] = "✓ Relevance analysis complete! (" . $enriched . " scored, " . $enrichment_errors . " failed)";

            // Links still eligible but never sent: the per-run cap was reached.
            global $wpdb;
            $capped = $wpdb->query(
                "UPDATE " . NSLC_TABLE . "
                 SET openai_error = 'Not sent: 100-link limit per run reached'
                 WHERE (crawl_status = 'success' OR crawl_status IS NULL OR crawl_status = '')
                   AND (openai_relevance_score IS NULL)
                   AND target_title IS NOT NULL AND target_snippet IS NOT NULL
                   AND openai_error IS NULL"
            );
            if ( $capped ) {
                $progress_lines[] = "  ⚠ " . $capped . " link(s) not sent: 100-link limit per run.";
            }
        } else {
            $progress_lines[] = "  No links to enrich.";
        }
    }

    // Phase E: Moz API enrichment for domain metrics
    $progress_lines[] = "";
    $progress_lines[] = "[STEP 4] Retrieving domain metrics (DA, Spam Score)...";
    
    if ( function_exists('nslc_get_links_for_moz_enrichment') && function_exists('nslc_call_moz_domain') ) {
        $links_for_moz = nslc_get_links_for_moz_enrichment();
        $moz_enriched = 0;
        $moz_errors = 0;

        if ( ! empty($links_for_moz) ) {
            // DA / Spam Score are per domain: group link rows by domain so each
            // domain is requested once.
            $ids_by_domain = [];
            foreach ( $links_for_moz as $link ) {
                $domain = nslc_extract_domain( $link->link_url );
                if ( ! $domain ) {
                    $moz_errors++;
                    nslc_store_moz_error( [ (int) $link->id ], 'Invalid URL: no domain' );
                    continue;
                }
                $ids_by_domain[ $domain ][] = (int) $link->id;
            }

            $total_links   = count($links_for_moz);
            $total_domains = count($ids_by_domain);
            $progress_lines[] = "  Found " . $total_links . " link(s) across " . $total_domains . " domain(s)...";

            // One signed url-metrics request per domain, NSLC_MOZ_DELAY seconds apart
            // (same pattern as moz support/MozAPISAMPLE setup.py).
            $domains = array_keys($ids_by_domain);
            foreach ( $domains as $i => $domain ) {
                $ids = $ids_by_domain[ $domain ];
                $res = nslc_call_moz_domain( $domain );

                if ( $res['success'] ) {
                    foreach ( $ids as $id ) {
                        nslc_store_moz_metrics( $id, $res['da'], $res['spam_score'], $res['da_delta'], $res['spam_score_delta'] );
                    }
                    $moz_enriched += count($ids);
                    $progress_lines[] = "    ✓ [" . ($i + 1) . "/" . $total_domains . "] " . $domain
                        . " DA: " . ( $res['da'] ?? '—' )
                        . ", Spam: " . ( $res['spam_score'] ?? '—' )
                        . " (" . count($ids) . " link" . ( count($ids) === 1 ? '' : 's' ) . ")";
                } else {
                    $moz_errors += count($ids);
                    nslc_store_moz_error( $ids, $res['error'] );
                    $progress_lines[] = "    ✗ [" . ($i + 1) . "/" . $total_domains . "] " . $domain . " Error: " . $res['error'];

                    // Bad credentials fail every domain the same way: stop.
                    if ( ! empty($res['fatal']) ) {
                        $remaining = array_slice( $domains, $i + 1 );
                        foreach ( $remaining as $d ) {
                            $moz_errors += count( $ids_by_domain[ $d ] );
                            nslc_store_moz_error( $ids_by_domain[ $d ], 'Skipped: Moz stopped after a credential error' );
                        }
                        if ( $remaining ) {
                            $progress_lines[] = "    ✗ Skipped " . count($remaining) . " remaining domain(s) after credential error.";
                        }
                        break;
                    }
                }

                if ( $i < count($domains) - 1 ) {
                    sleep( NSLC_MOZ_DELAY );
                }
            }

            $progress_lines[] = "";
            $progress_lines[] = "✓ Domain metrics complete! (" . $moz_enriched . " link(s) enriched, " . $moz_errors . " failed)";
        } else {
            $progress_lines[] = "  No links to enrich.";
        }
    }

    $progress_lines[] = "";
    $progress_lines[] = "[COMPLETE] Full analysis finished.";

    // Store progress in transient for display on admin page
    set_transient('nslc_analysis_progress', $progress_lines, 5 * MINUTE_IN_SECONDS);
    set_transient('nslc_analysis_complete', true, 5 * MINUTE_IN_SECONDS);

    // Save results to session cache for persistence across page reloads
    if ( function_exists('nslc_get_all_links') && function_exists('nslc_save_cache') ) {
        $all_links = nslc_get_all_links();
        if ( $all_links ) {
            nslc_save_cache( $all_links );
        }
    }

    // Return JSON for AJAX or redirect for regular POST
    if (defined('DOING_AJAX') && DOING_AJAX) {
        wp_send_json(['success' => true, 'message' => 'Analysis complete', 'count' => $count]);
    } else {
        $redirect = add_query_arg('nslc_results', $count, admin_url('admin.php?page=nslc-link-checker'));
        wp_redirect($redirect);
        exit;
    }
}

/**
 * Get all links from analysis table
 */
function nslc_get_all_links() {
    global $wpdb;
    if ( ! function_exists('nslc_table_exists') || ! nslc_table_exists() ) {
        return [];
    }
    
    return $wpdb->get_results(
        "SELECT * FROM " . $wpdb->prefix . "nslc_links ORDER BY id DESC",
        ARRAY_A
    );
}

/**
 * AJAX handler to retrieve progress updates
 */
function nslc_get_progress_handler() {
    if (! current_user_can('manage_options')) {
        wp_send_json(['error' => 'Unauthorized']);
    }

    if (empty($_REQUEST['nonce']) || ! wp_verify_nonce($_REQUEST['nonce'], 'nslc_get_progress')) {
        wp_send_json(['error' => 'Invalid nonce']);
    }

    $progress_lines = get_transient('nslc_analysis_progress');
    $is_complete = get_transient('nslc_analysis_complete');

    if (!$progress_lines) {
        $progress_lines = [];
    }

    wp_send_json([
        'lines' => $progress_lines,
        'has_progress' => !empty($progress_lines),
        'complete' => $is_complete ? true : false
    ]);
}

function nslc_preview_link_count() {
    if (! current_user_can('manage_options')) {
        wp_send_json_error(['message' => 'Unauthorized']);
    }

    if (empty($_POST['nonce']) || ! wp_verify_nonce($_POST['nonce'], 'nslc_preview_link_count')) {
        wp_send_json_error(['message' => 'Invalid request']);
    }

    list($post_ids, $mode) = nslc_collect_post_ids_from_params($_POST);

    // Mode is no longer used in composable filter system - validate post IDs instead
    if (empty($post_ids)) {
        wp_send_json_error(['message' => 'No posts selected. Please select posts using the filters.']);
    }

    if (! function_exists('nslc_count_links_for_posts')) {
        wp_send_json_error(['message' => 'Link counter unavailable.']);
    }

    // Extract once and keep the result for the run that follows (job-runner.php).
    $link_count = function_exists('nslc_extract_links_for_posts_cached')
        ? count( nslc_extract_links_for_posts_cached($post_ids) )
        : nslc_count_links_for_posts($post_ids);

    wp_send_json_success([
        'link_count' => $link_count,
        'post_count' => count($post_ids),
    ]);
}