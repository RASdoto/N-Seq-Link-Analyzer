<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Phase D: Build source context and prepare for AI enrichment
 */

/**
 * Get or build source post context
 * Returns: ['topic' => string, 'intent' => string, 'key_concepts' => string]
 */
function nslc_build_source_context( $post_id ) {
    $post = get_post( $post_id );
    if ( ! $post ) {
        return ['topic' => '', 'intent' => '', 'key_concepts' => ''];
    }

    // Topic: meta description or excerpt
    $topic = '';
    $meta_desc = get_post_meta( $post_id, '_yoast_wpseo_metadesc', true );
    if ( ! $meta_desc ) {
        $meta_desc = get_post_meta( $post_id, '_meta_description', true );
    }
    if ( $meta_desc ) {
        $topic = substr( $meta_desc, 0, 200 ); // truncate to 200 chars
    } elseif ( $post->post_excerpt ) {
        $topic = substr( $post->post_excerpt, 0, 200 );
    } else {
        // Build from first 200 chars of content
        $content = wp_strip_all_tags( $post->post_content );
        $topic = substr( $content, 0, 200 );
    }

    // Intent: inferred from post type, category, or keywords
    $intent = nslc_infer_post_intent( $post_id );

    // Key concepts: extracted from title and tags
    $key_concepts = nslc_extract_key_concepts( $post_id );

    return [
        'topic' => trim( $topic ),
        'intent' => trim( $intent ),
        'key_concepts' => trim( $key_concepts ),
    ];
}

/**
 * Infer post intent (educational, promotional, transactional, informational)
 */
function nslc_infer_post_intent( $post_id ) {
    $post = get_post( $post_id );
    if ( ! $post ) {
        return 'informational';
    }

    $content_lower = strtolower( $post->post_content );
    $title_lower = strtolower( $post->post_title );

    // Transactional keywords
    if ( preg_match('/(buy|purchase|order|pricing|plans|get started|sign up|register)/i', $title_lower . ' ' . $content_lower) ) {
        return 'transactional';
    }

    // Educational keywords
    if ( preg_match('/(tutorial|guide|how to|learn|course|training|beginner|advanced)/i', $title_lower . ' ' . $content_lower) ) {
        return 'educational';
    }

    // Promotional keywords
    if ( preg_match('/(review|comparison|best|recommend|promotion|discount|offer)/i', $title_lower . ' ' . $content_lower) ) {
        return 'promotional';
    }

    // Default: informational
    return 'informational';
}

/**
 * Extract key concepts from post title and tags
 */
function nslc_extract_key_concepts( $post_id ) {
    $post = get_post( $post_id );
    $concepts = [];

    // Add title words (length > 3)
    if ( $post->post_title ) {
        $words = preg_split('/\s+/', $post->post_title);
        foreach ( $words as $word ) {
            if ( strlen($word) > 3 ) {
                $concepts[] = strtolower(trim($word, ',.!?;:'));
            }
        }
    }

    // Add tags
    $tags = wp_get_post_tags( $post_id, ['fields' => 'names'] );
    if ( ! is_wp_error($tags) && is_array($tags) ) {
        $concepts = array_merge($concepts, $tags);
    }

    // Deduplicate and limit to 10
    $concepts = array_unique( array_slice($concepts, 0, 10) );
    return implode( ', ', $concepts );
}

/**
 * Infer target page intent from title and snippet
 */
function nslc_infer_target_intent( $title, $snippet ) {
    $combined = strtolower( $title . ' ' . substr($snippet, 0, 300) );

    if ( preg_match('/(buy|purchase|order|pricing|plans|get started|sign up|register)/i', $combined) ) {
        return 'transactional';
    }
    if ( preg_match('/(tutorial|guide|how to|learn|course|training|documentation)/i', $combined) ) {
        return 'educational';
    }
    if ( preg_match('/(review|comparison|best|recommend|vs\.)/i', $combined) ) {
        return 'promotional';
    }
    return 'informational';
}

/**
 * Build prompt for OpenAI relevance scoring
 */
function nslc_build_relevance_prompt( $link_id ) {
    global $wpdb;
    $table = $wpdb->prefix . 'nslc_links';

    $link = $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$table} WHERE id = %d",
        $link_id
    ) );

    if ( ! $link ) {
        return false;
    }

    // If source context not yet built, build it
    if ( empty($link->source_topic) ) {
        $source_context = nslc_build_source_context( $link->post_id );
        $wpdb->update(
            $table,
            [
                'source_topic' => $source_context['topic'],
                'source_intent' => $source_context['intent'],
                'source_key_concepts' => $source_context['key_concepts'],
            ],
            ['id' => $link_id],
            ['%s', '%s', '%s'],
            ['%d']
        );
    } else {
        $source_context = [
            'topic' => $link->source_topic,
            'intent' => $link->source_intent,
            'key_concepts' => $link->source_key_concepts,
        ];
    }

    // Infer target intent if not present
    if ( empty($link->target_intent) ) {
        $target_intent = nslc_infer_target_intent( $link->target_title, $link->target_snippet );
        $wpdb->update(
            $table,
            ['target_intent' => $target_intent],
            ['id' => $link_id],
            ['%s'],
            ['%d']
        );
    } else {
        $target_intent = $link->target_intent;
    }

    // Load prompt template from prompt.yaml
    $prompt_template = nslc_load_prompt_template();
    if ( ! $prompt_template ) {
        return false;
    }

    // Sanitize snippet: strip HTML tags and limit length
    $snippet_text = wp_strip_all_tags( $link->target_snippet );
    $snippet_text = preg_replace('/\s+/', ' ', $snippet_text);
    $snippet_text = substr($snippet_text, 0, 500); // Limit to 500 chars

    // Replace placeholders
    $prompt = str_replace(
        [
            '{{SOURCE_TOPIC}}',
            '{{SOURCE_INTENT}}',
            '{{SOURCE_KEY_CONCEPTS}}',
            '{{TARGET_TITLE}}',
            '{{TARGET_SUMMARY}}',
            '{{TARGET_INTENT}}',
        ],
        [
            $source_context['topic'],
            $source_context['intent'],
            $source_context['key_concepts'],
            wp_strip_all_tags( $link->target_title ),
            $snippet_text,
            $target_intent,
        ],
        $prompt_template
    );

    return $prompt;
}

/**
 * Load prompt template from prompt.yaml
 */
function nslc_load_prompt_template() {
    // File is in plugin includes: /Non-Seq Link Analyzer/plugin/includes/prompt.yaml
    $prompt_file = dirname(__FILE__) . '/prompt.yaml';
    
    // Debug: Log the path being checked
    error_log('NSLC: Looking for prompt at: ' . $prompt_file . ' - Exists: ' . (file_exists($prompt_file) ? 'yes' : 'no'));
    
    if ( ! file_exists($prompt_file) ) {
        error_log('NSLC: Prompt file not found at: ' . $prompt_file);
        return false;
    }

    $content = file_get_contents($prompt_file);
    if ( ! $content ) {
        error_log('NSLC: Could not read prompt file: ' . $prompt_file);
        return false;
    }
    
    // Extract only the template part (before "Output format requirements")
    if ( preg_match('/^(.*?)Output format requirements:/s', $content, $matches) ) {
        return trim($matches[1]);
    }

    return trim($content);
}

/**
 * Load system instructions from system.pgsql
 */
function nslc_load_system_instructions() {
    // File is in plugin includes: /Non-Seq Link Analyzer/plugin/includes/system.pgsql
    $system_file = dirname(__FILE__) . '/system.pgsql';
    
    // Debug: Log the path being checked
    error_log('NSLC: Looking for system instructions at: ' . $system_file . ' - Exists: ' . (file_exists($system_file) ? 'yes' : 'no'));
    
    if ( ! file_exists($system_file) ) {
        error_log('NSLC: System file not found at: ' . $system_file);
        return false;
    }

    $content = file_get_contents($system_file);
    if ( ! $content ) {
        error_log('NSLC: Could not read system file: ' . $system_file);
        return false;
    }
    
    return trim($content);
}

/**
 * Store relevance score and rationale in DB
 */
function nslc_store_relevance_score( $link_id, $score, $rationale ) {
    global $wpdb;
    $table = $wpdb->prefix . 'nslc_links';

    $wpdb->update(
        $table,
        [
            'openai_relevance_score' => (int)$score,
            'openai_rationale' => $rationale,
            'openai_response_at' => current_time('mysql'),
            'openai_error' => null,
        ],
        ['id' => $link_id],
        ['%d', '%s', '%s', '%s'],
        ['%d']
    );

    return true;
}

/**
 * Get all links awaiting OpenAI enrichment
 */
function nslc_get_links_for_openai_enrichment() {
    global $wpdb;
    $table = $wpdb->prefix . 'nslc_links';

    return $wpdb->get_results(
        "SELECT id FROM {$table} 
        WHERE (crawl_status = 'success' OR crawl_status IS NULL OR crawl_status = '')
        AND (openai_relevance_score IS NULL OR openai_relevance_score = 0)
        AND target_title IS NOT NULL
        AND target_snippet IS NOT NULL
        ORDER BY created_at DESC
        LIMIT 100"
    );
}
