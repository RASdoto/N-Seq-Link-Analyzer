<?php
/**
 * Plugin Name: N-seq Link Analysis
 * Description: Analyze outbound links for topical relevance and link health with ChatGPT and Moz.
 * Version: 0.8.9
 * Author: Rasel Siddiqe
 */

if (!defined('ABSPATH')) {
    exit;
}

define('NSLC_PLUGIN_PATH', plugin_dir_path(__FILE__));
define('NSLC_PLUGIN_URL', plugin_dir_url(__FILE__));

// Load storage functions globally (needed for CLI and admin contexts)
require_once NSLC_PLUGIN_PATH . 'includes/storage.php';

// Load WP-CLI commands when running under WP-CLI
if ( defined('WP_CLI') && WP_CLI ) {
    require_once NSLC_PLUGIN_PATH . 'tools/nslc-cli.php';
}

// Ensure storage table exists on activation
register_activation_hook( __FILE__, 'nslc_activate' );
function nslc_activate() {
    require_once NSLC_PLUGIN_PATH . 'includes/storage.php';
    if ( function_exists('nslc_create_table') ) {
        nslc_create_table();
    }
    if ( function_exists('nslc_create_cache_table') ) {
        nslc_create_cache_table();
    }
    if ( function_exists('nslc_create_openai_responses_table') ) {
        nslc_create_openai_responses_table();
    }
}

if (is_admin()) {
    require_once NSLC_PLUGIN_PATH . 'includes/admin-menu.php';
    require_once NSLC_PLUGIN_PATH . 'includes/admin-page.php';
    require_once NSLC_PLUGIN_PATH . 'includes/settings-handler.php';
    require_once NSLC_PLUGIN_PATH . 'includes/post-filters.php';

    // Phase B: extraction & mapping
    require_once NSLC_PLUGIN_PATH . 'includes/link-extractor.php';
    require_once NSLC_PLUGIN_PATH . 'includes/paragraph-mapper.php';
    require_once NSLC_PLUGIN_PATH . 'includes/storage.php';

    // Phase C: crawling
    require_once NSLC_PLUGIN_PATH . 'includes/crawler.php';

    // Phase D: AI enrichment
    require_once NSLC_PLUGIN_PATH . 'includes/phase-d-enricher.php';
    require_once NSLC_PLUGIN_PATH . 'includes/openai-client.php';

    // Analysis orchestration and external clients
    require_once NSLC_PLUGIN_PATH . 'includes/analyser.php';
    require_once NSLC_PLUGIN_PATH . 'includes/moz-client.php';
    require_once NSLC_PLUGIN_PATH . 'includes/reports.php';

    // Step-by-step analysis runner (live progress, parallel requests, caching)
    require_once NSLC_PLUGIN_PATH . 'includes/job-runner.php';
}