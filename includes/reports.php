<?php
/**
 * Display "Last Analysed" container with timestamp and URL count
 */
function nslc_display_last_analysed_container() {
    global $wpdb;
    $timestamp = nslc_get_cache_timestamp();
    
    if ( ! $timestamp ) {
        return; // Don't show if no cache timestamp
    }
    
    $time_str = wp_date( 'M d, Y @ H:i:s', strtotime( $timestamp ) );
    
    // Get URL count and list (no filter - show all crawled links)
    $table = NSLC_TABLE;
    $urls = $wpdb->get_results(
        "SELECT DISTINCT link_url FROM {$table} ORDER BY id DESC LIMIT 50"
    );
    
    $url_count = count($urls);
    error_log('NSLC: Last analysed container showing ' . $url_count . ' URLs');
    ?>
    <table class="form-table" style="margin-top: 0;">
        <tr>
            <th scope="row" style="padding: 15px;">
                <h3 style="margin: 0; color: #0073aa; transition: margin-left 0.3s ease;">Last Analysed</h3>
            </th>
            <td style="background: #e7f3ff; border-left: 4px solid #0073aa; padding: 15px;">
                <p style="margin: 5px 0; font-size: 13px; color: #555;">
                    <strong>Analysis run:</strong> <em><?php echo esc_html( $time_str ); ?></em> | 
                    <strong><?php echo esc_html( $url_count ); ?> URL<?php echo $url_count !== 1 ? 's' : ''; ?> analysed</strong>
                </p>
                <?php if ( ! empty($urls) ) : ?>
                    <details style="margin-top: 10px; cursor: pointer;">
                        <summary style="color: #0073aa; font-weight: bold;">View URLs</summary>
                        <ul style="margin: 10px 0 0 20px; font-size: 12px; max-height: 200px; overflow-y: auto;">
                            <?php foreach ( $urls as $url_item ) : ?>
                                <li style="margin-bottom: 5px;">
                                    <a href="<?php echo esc_url( $url_item->link_url ); ?>" target="_blank" style="color: #0073aa;">
                                        <?php echo esc_html( mb_strimwidth( $url_item->link_url, 0, 80, '...' ) ); ?>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                <?php endif; ?>
            </td>
        </tr>
    </table>
    <?php
}

/**
 * Explain where a link's analysis stopped.
 * Returns ['stage' => 'Crawl'|'OpenAI'|'Not scored', 'message' => string],
 * or null when the link was scored.
 */
function nslc_link_failure_reason( array $row ) {
    if ( isset($row['openai_relevance_score']) && $row['openai_relevance_score'] !== null && $row['openai_relevance_score'] !== '' ) {
        return null;
    }

    $status  = isset($row['crawl_status']) ? (string) $row['crawl_status'] : '';
    $message = isset($row['crawl_message']) ? trim( (string) $row['crawl_message'] ) : '';

    // While an analysis job is running, unfinished links are queued, not failed.
    static $running = null;
    if ( $running === null ) {
        $running = function_exists('nslc_job_is_running') && nslc_job_is_running();
    }
    if ( $running ) {
        if ( $status === '' ) {
            return ['stage' => 'Queued', 'message' => 'Waiting to be crawled', 'queued' => true];
        }
        if ( $status === 'success' && empty($row['openai_error']) ) {
            return ['stage' => 'Queued', 'message' => 'Waiting for OpenAI', 'queued' => true];
        }
    }

    // 1) Crawl stage
    if ( $status !== '' && $status !== 'success' ) {
        switch ( $status ) {
            case 'no_content':
                $text = $message !== '' ? $message : 'Too little text on the page';
                break;
            case 'non_html_content':
                $text = 'Not an HTML page (PDF, image, file…)';
                break;
            case 'social_or_excluded':
                $text = 'Excluded platform (social / code host)';
                break;
            default:
                // "HTTP 404", or a connection error such as "cURL error 28: timed out"
                $text = ( $message !== '' && $message !== $status && strpos( $status, 'HTTP' ) !== 0 )
                    ? $status . ' — ' . $message
                    : $status;
        }
        return ['stage' => 'Crawl', 'message' => $text];
    }
    if ( $status === '' && ( ! isset($row['target_title']) || $row['target_title'] === null ) ) {
        return ['stage' => 'Crawl', 'message' => 'No crawl result recorded (analysis may have stopped before this URL)'];
    }

    // 2) OpenAI stage
    if ( ! empty($row['openai_error']) ) {
        $msg = (string) $row['openai_error'];
        if ( strpos( $msg, 'Not sent:' ) === 0 ) {
            return ['stage' => 'Not scored', 'message' => trim( substr( $msg, 9 ) )];
        }
        return ['stage' => 'OpenAI', 'message' => $msg];
    }

    return ['stage' => 'Not scored', 'message' => 'Analysis stopped before this link was scored'];
}

/**
 * Display relevance scores and link analysis results
 */
function nslc_display_relevance_scores_table() {
    global $wpdb;

    // Get links with relevance scores
    $limit = 200;
    $table = NSLC_TABLE;

    if ( ! nslc_table_exists() ) {
        echo '<p style="margin-top: 20px; padding: 10px; background: #f0f0f0; border-left: 4px solid #0073aa;"><strong>No data yet.</strong> Run analysis to populate.</p>';
        return;
    }

    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT 
                id, post_id, link_url, anchor_text, source_url,
                target_title, http_status, crawl_status, crawl_message,
                openai_relevance_score, openai_rationale, openai_error,
                moz_da, moz_spam_score, moz_error
            FROM {$table}
            ORDER BY 
                CASE WHEN openai_relevance_score IS NOT NULL THEN 0 ELSE 1 END,
                openai_relevance_score ASC,
                id DESC 
            LIMIT %d",
            $limit
        ),
        ARRAY_A
    );

    $query_error = $wpdb->last_error;
    $row_count = count($rows ?? []);
    error_log('NSLC: DB query returned ' . $row_count . ' rows' . ($query_error ? ' | Error: ' . $query_error : ''));

    // If no DB results, try to load from cache
    if ( empty($rows) && function_exists('nslc_get_cache') ) {
        error_log('NSLC: DB query empty, falling back to cache');
        $cached = nslc_get_cache();
        if ( $cached ) {
            // Filter cached results similar to DB query
            $rows = array_filter($cached, function($row) {
                return ! empty($row['target_title']);
            });
            $rows = array_values($rows); // Re-index array
            
            // Usort by score
            usort($rows, function($a, $b) {
                $score_a = $a['openai_relevance_score'] ?? PHP_INT_MAX;
                $score_b = $b['openai_relevance_score'] ?? PHP_INT_MAX;
                return $score_a <=> $score_b;
            });
            
            $rows = array_slice($rows, 0, $limit);
            error_log('NSLC: Cache fallback returned ' . count($rows) . ' rows');
        }
    }

    if ( empty($rows) ) {
        echo '<p style="margin-top: 20px; padding: 10px; background: #f0f0f0; border-left: 4px solid #0073aa;"><strong>No analyzed links yet.</strong> Run analysis to populate.</p>';
        return;
    }

    // Categorize by score bucket (granular scoring)
    $buckets = [
        'identical' => [],      // 0-10: Identical/Foundational
        'directly_related' => [], // 11-40: Directly related with deviations
        'tangentially' => [],   // 41-60: Tangentially related
        'weakly_related' => [],  // 61-90: Weakly related or barely related
        'non_sequitur' => [],   // 91-100: Non-sequitur
        'unscored' => [],       // NULL: Not yet scored
    ];

    foreach ( $rows as $row ) {
        if ( $row['openai_relevance_score'] === null ) {
            $buckets['unscored'][] = $row;
        } elseif ( $row['openai_relevance_score'] <= 10 ) {
            $buckets['identical'][] = $row;
        } elseif ( $row['openai_relevance_score'] <= 40 ) {
            $buckets['directly_related'][] = $row;
        } elseif ( $row['openai_relevance_score'] <= 60 ) {
            $buckets['tangentially'][] = $row;
        } elseif ( $row['openai_relevance_score'] <= 90 ) {
            $buckets['weakly_related'][] = $row;
        } else {
            $buckets['non_sequitur'][] = $row;
        }
    }

    ?>
    <table class="form-table" style="margin-top: 30px; margin-bottom: 0; background: #f1f1f1;">
        <tr>
            <td style="background: #f1f1f1;">
                <h3 style="margin: 0 0 10px 0;">Link Relevance Analysis Results</h3>
                <p style="font-size: 12px; color: #666; margin: 0 0 20px 0;">Analyzed <?php echo count($rows); ?> outbound links. Sorted by relevance score.</p>

        <?php
        // Display each bucket
        $bucket_labels = [
            'identical' => ['label' => '★ Identical/Foundational', 'color' => '#155724', 'range' => '0-10'],
            'directly_related' => ['label' => '✓ Directly Related', 'color' => '#28a745', 'range' => '11-40'],
            'tangentially' => ['label' => '◆ Tangentially Related', 'color' => '#ffc107', 'range' => '41-60'],
            'weakly_related' => ['label' => '◇ Weakly Related', 'color' => '#fd7e14', 'range' => '61-90'],
            'non_sequitur' => ['label' => '✗ Non-Sequitur', 'color' => '#dc3545', 'range' => '91-100'],
            'unscored' => ['label' => '⊘ Not Scored / In Progress — see reason', 'color' => '#6c757d', 'range' => 'N/A'],
        ];

        foreach ( ['identical', 'directly_related', 'tangentially', 'weakly_related', 'non_sequitur', 'unscored'] as $bucket_key ) {
            $bucket_items = $buckets[$bucket_key];
            if ( empty($bucket_items) ) continue;

            $label_info = $bucket_labels[$bucket_key];
            ?>
            <div style="margin-top: 20px; padding: 15px; background: #f1f1f1; border-left: 4px solid <?php echo esc_attr($label_info['color']); ?>; border-radius: 3px;">
                <h4 style="margin-top: 0; color: <?php echo esc_attr($label_info['color']); ?>;">
                    <?php echo esc_html($label_info['label']); ?> 
                    <span style="font-size: 12px; color: #666;">(<?php echo count($bucket_items); ?>)</span>
                </h4>
                <table style="width: 100%; border-collapse: collapse; font-size: 13px;">
                    <thead>
                        <tr style="background: #f1f1f1; border-bottom: 2px solid #ddd;">
                            <th style="padding: 8px; text-align: left; width: 15%;">Source Page</th>
                            <th style="padding: 8px; text-align: left; width: 15%;">Outbound Link</th>
                            <th style="padding: 8px; text-align: left; width: 18%;">Target Title</th>
                            <th style="padding: 8px; text-align: center; width: 8%;">Score</th>
                            <th style="padding: 8px; text-align: left; width: 30%;">Rationale</th>
                            <th style="padding: 8px; text-align: center; width: 7%;">DA</th>
                            <th style="padding: 8px; text-align: center; width: 7%;">Spam</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        foreach ( $bucket_items as $row ) {
                            $post_id = $row['post_id'];
                            $source_url = $row['source_url'];
                            
                            // Get the actual post link from post_id
                            $post_link = '';
                            if ( ! empty($post_id) ) {
                                $post_link = get_permalink($post_id);
                            }
                            
                            // Use post link if available, otherwise fall back to source_url
                            $display_link = ! empty($post_link) ? $post_link : $source_url;
                            $source_display = ! empty($display_link) ? wp_parse_url($display_link, PHP_URL_PATH) : 'Unknown';
                            
                            // Get post title for better display
                            $post_title = '';
                            if ( ! empty($post_id) ) {
                                $post_title = get_the_title($post_id);
                            }
                            
                            // Use post title if available, otherwise use parsed URL
                            if ( ! empty($post_title) ) {
                                $source_display = $post_title;
                                if ( strlen($source_display) > 30 ) {
                                    $source_display = substr($source_display, 0, 27) . '...';
                                }
                            } else {
                                if ( strlen($source_display) > 30 ) {
                                    $source_display = substr($source_display, 0, 27) . '...';
                                }
                            }
                            
                            $url_display = strlen($row['link_url']) > 40 ? substr($row['link_url'], 0, 37) . '...' : $row['link_url'];
                            $title_display = ! empty($row['target_title']) ? $row['target_title'] : '(no title)';
                            if ( strlen($title_display) > 25 ) {
                                $title_display = substr($title_display, 0, 22) . '...';
                            }
                            $score_badge = $row['openai_relevance_score'] !== null ? $row['openai_relevance_score'] : '—';
                            $failure = nslc_link_failure_reason( $row );
                            if ( $failure ) {
                                $rationale = $failure['stage'] . ' · ' . $failure['message'];
                            } else {
                                $rationale = ! empty($row['openai_rationale']) ? $row['openai_rationale'] : '(no rationale in OpenAI reply)';
                            }
                            
                            // Moz metrics with fallback to dashes
                            $da = $row['moz_da'] !== null ? $row['moz_da'] : '—';
                            $spam = $row['moz_spam_score'] !== null ? $row['moz_spam_score'] : '—';
                            $moz_error = ! empty($row['moz_error']) ? 'Moz ✗ ' . $row['moz_error'] : '';
                            if ( $row['moz_da'] === null && ! $moz_error && function_exists('nslc_job_is_running') && nslc_job_is_running() ) {
                                $da = '⏳';
                            }
                            ?>
                            <tr style="border-bottom: 1px solid #eee; background: #f1f1f1;">
                                <td style="padding: 10px; word-break: break-word; font-size: 12px;">
                                    <a href="<?php echo esc_url($display_link); ?>" target="_blank" style="color: #0073aa; text-decoration: none;" title="<?php echo esc_attr($display_link); ?>">
                                        <?php echo esc_html($source_display); ?>
                                    </a>
                                </td>
                                <td style="padding: 10px; word-break: break-word;">
                                    <a href="<?php echo esc_url($row['link_url']); ?>" target="_blank" style="color: #0073aa; text-decoration: none;">
                                        <?php echo esc_html($url_display); ?>
                                    </a>
                                </td>
                                <td style="padding: 10px; font-size: 12px;"><?php echo esc_html($title_display); ?></td>
                                <td style="padding: 10px; text-align: center; font-weight: bold; color: <?php echo esc_attr($label_info['color']); ?>;">
                                    <?php echo esc_html($score_badge); ?>
                                </td>
                                <td style="padding: 10px; font-size: 11px; color: #555; word-break: break-word; cursor: help;">
                                    <?php if ( $failure && ! empty($failure['queued']) ) : ?>
                                        <span style="color: #6c757d; font-style: italic;">⏳ <?php echo esc_html($failure['message']); ?>…</span>
                                    <?php elseif ( $failure ) : ?>
                                        <span title="<?php echo esc_attr($rationale); ?>" style="color: #b32d2e;">
                                            <strong><?php echo esc_html($failure['stage']); ?> ✗</strong>
                                            <?php echo esc_html(mb_strimwidth($failure['message'], 0, 90, '...')); ?>
                                        </span>
                                    <?php else : ?>
                                        <span title="<?php echo esc_attr($rationale); ?>" style="border-bottom: 1px dotted #0073aa;">
                                            <?php echo esc_html(mb_strimwidth($rationale, 0, 80, '...')); ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td style="padding: 10px; text-align: center; font-size: 12px;">
                                    <?php if ( $moz_error && $row['moz_da'] === null ) : ?>
                                        <span title="<?php echo esc_attr($moz_error); ?>" style="color: #b32d2e; cursor: help; font-size: 11px;">Moz ✗</span>
                                    <?php else : ?>
                                        <?php echo esc_html($da); ?>
                                    <?php endif; ?>
                                </td>
                                <td style="padding: 10px; text-align: center; font-size: 12px;"<?php echo $moz_error ? ' title="' . esc_attr($moz_error) . '"' : ''; ?>>
                                    <?php echo esc_html($spam); ?>
                                </td>
                            </tr>
                            <?php
                        }
                        ?>
                    </tbody>
                </table>
            </div>
            <?php
        }
        ?>
            </td>
        </tr>
    </table>
    <?php
}

/**
 * Display extracted links and 3-sentence context for debugging/verification.
 * Drop this function into admin-page.php or reports.php and call it after analysis.
 */
function nslc_display_extracted_links_debug_table() {
    global $wpdb;

    // Show last N crawled links
    $limit = 200;

    $rows = [];
    if ( nslc_table_exists() ) {
        $table = NSLC_TABLE;
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, link_url, target_title, target_snippet, crawled_at, crawl_status, crawl_message FROM {$table} ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );
    } else {
        // Fallback: scan postmeta for stored links
        $post_ids = get_posts(['post_type' => 'post', 'fields' => 'ids', 'posts_per_page' => -1]);
        foreach ($post_ids as $pid) {
            $meta = get_post_meta($pid, '_nslc_outbound_links', true);
            if (is_array($meta)) {
                foreach ($meta as $item) {
                    $rows[] = [
                        'post_id' => $pid,
                        'link_url' => isset($item['link_url']) ? $item['link_url'] : '',
                        'target_title' => isset($item['target_title']) ? $item['target_title'] : '',
                        'target_snippet' => isset($item['target_snippet']) ? $item['target_snippet'] : '',
                        'crawled_at' => isset($item['crawled_at']) ? $item['crawled_at'] : null,
                    ];
                }
            }
        }
        // newest first
        $rows = array_reverse($rows);
        $rows = array_slice($rows, 0, $limit);
    }

    // Clean empty
    $rows = array_filter($rows, function($r){ return ! empty($r['link_url']); });

    if (empty($rows)) {
        echo '<p style="margin-top: 20px; padding: 10px; background: #f0f0f0; border-left: 4px solid #0073aa;"><strong>No crawled targets yet.</strong> Run analysis to populate.</p>';
        return;
    }

    ?>
    <div style="margin-top: 30px; padding: 20px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
        <h3>Crawler Output: Target Title & Snippet</h3>
        <p style="font-size: 12px; color: #666;">Showing last <?php echo count($rows); ?> crawled targets.</p>

        <table style="width: 100%; border-collapse: collapse; font-size: 13px;">
            <thead>
                <tr style="background: #f1f1f1; border-bottom: 2px solid #0073aa;">
                    <th style="padding: 8px; text-align: left; border: 1px solid #ddd; font-weight: bold;">Post Title</th>
                    <th style="padding: 8px; text-align: left; border: 1px solid #ddd; font-weight: bold;">Outbound Link</th>
                    <th style="padding: 8px; text-align: left; border: 1px solid #ddd; font-weight: bold;">Target Title</th>
                    <th style="padding: 8px; text-align: left; border: 1px solid #ddd; font-weight: bold;">Target Snippet (200 words)</th>
                    <th style="padding: 8px; text-align: left; border: 1px solid #ddd; font-weight: bold;">HTTP Status</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $alt = false;
                foreach ($rows as $row) {
                    $post_id = isset($row['post_id']) ? intval($row['post_id']) : 0;
                    $post_title = $post_id ? get_the_title($post_id) : '(No title)';
                    $link_url = isset($row['link_url']) ? $row['link_url'] : '';
                    $target_title = isset($row['target_title']) ? $row['target_title'] : '';
                    $target_snippet = isset($row['target_snippet']) ? $row['target_snippet'] : '';
                    $crawl_status = isset($row['crawl_status']) ? $row['crawl_status'] : '';
                    $crawl_message = isset($row['crawl_message']) ? $row['crawl_message'] : '';

                    $bg = $alt ? '#fafafa' : '#fff';
                    $alt = !$alt;
                    ?>
                    <tr style="background: <?php echo $bg; ?>; border-bottom: 1px solid #ddd;">
                        <td style="padding: 8px; border: 1px solid #ddd; max-width: 150px; word-break: break-word;">
                            <?php if ($post_id): ?>
                                <a href="<?php echo esc_url(get_edit_post_link($post_id)); ?>" target="_blank"><?php echo esc_html($post_title); ?></a>
                            <?php else: ?>
                                <?php echo esc_html($post_title); ?>
                            <?php endif; ?>
                        </td>
                        <td style="padding: 8px; border: 1px solid #ddd; max-width: 240px; word-break: break-all;">
                            <a href="<?php echo esc_url($link_url); ?>" target="_blank" style="color: #0073aa; text-decoration: none;">
                                <?php echo esc_html(mb_strimwidth($link_url, 0, 80, '...')); ?>
                            </a>
                        </td>
                        <td style="padding: 8px; border: 1px solid #ddd; max-width: 240px; word-break: break-word; font-weight: 600;">
                            <?php echo esc_html(mb_strimwidth($target_title, 0, 120, '...')); ?>
                        </td>
                        <td style="padding: 8px; border: 1px solid #ddd; word-break: break-word; font-size: 12px; color: #333;">
                            <?php echo esc_html(mb_strimwidth($target_snippet, 0, 2000, '...')); ?>
                        </td>
                        <td style="padding: 8px; border: 1px solid #ddd; max-width: 200px; word-break: break-word; font-size: 12px; color: #555;">
                            <?php if ($crawl_status): ?>
                                <strong><?php echo esc_html($crawl_status); ?></strong>
                                <?php if ($crawl_message): ?>
                                    <div style="font-size:11px;color:#777;margin-top:4px;"><?php echo esc_html(mb_strimwidth($crawl_message,0,200,'...')); ?></div>
                                <?php endif; ?>
                            <?php else: ?>
                                —
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php
                }
                ?>
            </tbody>
        </table>
    </div>
    <?php
}

/**
 * Display OpenAI raw responses debug table
 */
function nslc_display_openai_responses_debug_table() {
    global $wpdb;
    
    $responses = nslc_get_openai_responses();
    
    if ( empty($responses) ) {
        echo '<p style="padding: 10px; background: #f9f9f9;">No OpenAI responses recorded yet.</p>';
        return;
    }
    
    ?>
    <div style="background: #fff; border: 1px solid #ddd; padding: 20px; border-radius: 4px;">
        <h3>🔍 OpenAI Responses</h3>
        <table style="width: 100%; border-collapse: collapse;">
            <thead>
                <tr style="background: #f5f5f5; border-bottom: 2px solid #ddd;">
                    <th style="padding: 10px; text-align: left; border: 1px solid #ddd; width: 35%;">URL</th>
                    <th style="padding: 10px; text-align: center; border: 1px solid #ddd; width: 80px;">Score</th>
                    <th style="padding: 10px; text-align: left; border: 1px solid #ddd;">Rationale</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($responses as $row): ?>
                    <?php
                    // Extract score from response
                    $score = '—';
                    if ( preg_match('/Score:\s*(\d+)/i', $row->response, $matches) ) {
                        $score = (int)$matches[1];
                    }
                    
                    // Extract rationale from response
                    $rationale = '';
                    if ( preg_match('/Rationale:\s*(.*?)$/is', $row->response, $matches) ) {
                        $rationale = trim($matches[1]);
                    }
                    ?>
                    <tr style="border-bottom: 1px solid #eee;">
                        <td style="padding: 10px; border: 1px solid #ddd; word-break: break-all;">
                            <a href="<?php echo esc_url($row->url); ?>" target="_blank" style="color: #0073aa;">
                                <?php echo esc_html(mb_strimwidth($row->url, 0, 60, '...')); ?>
                            </a>
                        </td>
                        <td style="padding: 10px; border: 1px solid #ddd; text-align: center; font-weight: bold; color: #0073aa;">
                            <?php echo esc_html($score); ?>
                        </td>
                        <td style="padding: 10px; border: 1px solid #ddd; font-size: 12px;">
                            <?php echo esc_html(mb_strimwidth($rationale, 0, 200, '...')); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}

/**
 * AJAX handler for refreshing results table
 */
add_action('wp_ajax_nslc_refresh_results', function() {
    if (!current_user_can('manage_options')) {
        wp_send_json(['success' => false, 'error' => 'Unauthorized']);
    }

    // Optional: verify nonce (for security)
    if (!empty($_REQUEST['nonce']) && !wp_verify_nonce($_REQUEST['nonce'], 'nslc_refresh_results')) {
        wp_send_json(['success' => false, 'error' => 'Invalid nonce']);
    }

    // Log results refresh attempt for debugging
    error_log('NSLC: AJAX refresh_results called');

    // Suppress any warnings/notices that could break JSON output
    ob_start();
    if ( function_exists('nslc_display_last_analysed_container') ) {
        nslc_display_last_analysed_container();
    }
    $last_analysed = ob_get_clean();

    ob_start();
    if ( function_exists('nslc_display_relevance_scores_table') ) {
        nslc_display_relevance_scores_table();
    }
    $table_html = ob_get_clean();

    error_log('NSLC: Refresh returning - last_analysed HTML length: ' . strlen($last_analysed) . ', table_html length: ' . strlen($table_html));

    wp_send_json([
        'success' => true,
        'last_analysed' => $last_analysed,
        'table_html' => $table_html
    ]);
});