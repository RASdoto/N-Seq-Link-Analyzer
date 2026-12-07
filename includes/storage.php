<?php
global $wpdb;
define('NSLC_TABLE', $wpdb->prefix . 'nslc_links');

// Bump when the table definitions change; nslc_maybe_upgrade_db() then re-runs
// dbDelta so new columns appear without deactivating/reactivating the plugin.
define('NSLC_DB_VERSION', '2');

add_action('admin_init', 'nslc_maybe_upgrade_db');
function nslc_maybe_upgrade_db() {
    if ( get_option('nslc_db_version') === NSLC_DB_VERSION ) {
        return;
    }
    nslc_create_table();
    nslc_create_cache_table();
    nslc_create_openai_responses_table();
    update_option('nslc_db_version', NSLC_DB_VERSION);
}

/**
 * Record why OpenAI scoring failed or was skipped for a link (NULL clears it).
 */
function nslc_store_openai_error( $link_id, $error ) {
    global $wpdb;
    $wpdb->update( NSLC_TABLE, ['openai_error' => $error], ['id' => (int) $link_id], ['%s'], ['%d'] );
}

/**
 * Record why Moz lookup failed for a set of links (NULL clears it).
 */
function nslc_store_moz_error( array $link_ids, $error ) {
    global $wpdb;
    foreach ( $link_ids as $id ) {
        $wpdb->update( NSLC_TABLE, ['moz_error' => $error], ['id' => (int) $id], ['%s'], ['%d'] );
    }
}

function nslc_store_link_context( $link_item ) {
    global $wpdb;
    // Ensure table exists (activation should create it; here we fall back to postmeta)
    if ( nslc_table_exists() ) {
        $wpdb->insert(
            NSLC_TABLE,
            [
                'post_id' => $link_item['post_id'],
                'link_url' => $link_item['link_url'],
                'anchor_text' => $link_item['anchor_text'],
                'context_before' => $link_item['context_before'],
                'context_sentence' => $link_item['context_sentence'],
                'context_after' => $link_item['context_after'],
                'raw_paragraph' => $link_item['raw_paragraph'],
                'source_url' => isset($link_item['source_url']) ? $link_item['source_url'] : null,
                'created_at' => current_time('mysql'),
            ],
            [
                '%d','%s','%s','%s','%s','%s','%s','%s'
            ]
        );
        return $wpdb->insert_id;
    } else {
        // fallback: store as post meta array
        $meta = get_post_meta( $link_item['post_id'], '_nslc_outbound_links', true );
        if ( ! is_array( $meta ) ) $meta = [];
        $meta[] = $link_item;
        update_post_meta( $link_item['post_id'], '_nslc_outbound_links', $meta );
        return true;
    }
}

function nslc_table_exists() {
    global $wpdb;
    return ( $wpdb->get_var( $wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like( NSLC_TABLE ) ) ) === NSLC_TABLE );
}

// Optional helper to create the table (call on plugin activation)
function nslc_create_table() {
    global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $table = NSLC_TABLE;

        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            post_id bigint(20) NOT NULL,
            link_url text NOT NULL,
            anchor_text text,
            context_before text,
            context_sentence text,
            context_after text,
            raw_paragraph longtext,
            source_url text NULL,
            moz_enqueued tinyint(1) DEFAULT 0,
            openai_enqueued tinyint(1) DEFAULT 0,
            target_title text NULL,
            target_snippet longtext NULL,
            crawled_at datetime NULL,
            crawl_status varchar(50) NULL,
            crawl_message text NULL,
            http_status int(11) DEFAULT 0,
            source_topic text NULL,
            source_intent text NULL,
            source_key_concepts text NULL,
            target_intent text NULL,
            openai_relevance_score int(11) NULL,
            openai_rationale text NULL,
            openai_response_at datetime NULL,
            moz_da int(11) NULL,
            moz_spam_score int(11) NULL,
            moz_da_delta decimal(5,2) NULL,
            moz_spam_score_delta decimal(5,2) NULL,
            openai_error text NULL,
            moz_error text NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id)
        ) {$charset_collate};";

        require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
        dbDelta( $sql );
}

/**
 * Reset analysis table for fresh analysis (truncate all data)
 */
function nslc_reset_analysis_table() {
    global $wpdb;
    if ( nslc_table_exists() ) {
        $wpdb->query( $wpdb->prepare( "TRUNCATE TABLE " . NSLC_TABLE ) );
    }
    // Also clear the cache
    if ( function_exists('nslc_clear_cache') ) {
        nslc_clear_cache();
    }
}

/**
 * Create session cache table (for last analysis results)
 */
function nslc_create_cache_table() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    $table = $wpdb->prefix . 'nslc_cache';

    $sql = "CREATE TABLE IF NOT EXISTS {$table} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        session_id varchar(255) NOT NULL UNIQUE,
        links_json longtext NOT NULL,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id)
    ) {$charset_collate};";

    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
    dbDelta( $sql );
}

/**
 * Save last analysis results to session cache
 */
function nslc_save_cache( $links_data ) {
    global $wpdb;
    $session_id = 'nslc_last_analysis_' . md5( wp_get_current_user()->ID );
    $cache_table = $wpdb->prefix . 'nslc_cache';
    
    // Ensure cache table exists
    if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->esc_like( $cache_table ) ) ) ) {
        nslc_create_cache_table();
    }
    
    $wpdb->replace(
        $cache_table,
        [
            'session_id' => $session_id,
            'links_json' => wp_json_encode( $links_data ),
            'created_at' => current_time('mysql'),
        ],
        ['%s', '%s', '%s']
    );
}

/**
 * Retrieve last analysis results from cache
 */
function nslc_get_cache() {
    global $wpdb;
    $session_id = 'nslc_last_analysis_' . md5( wp_get_current_user()->ID );
    $cache_table = $wpdb->prefix . 'nslc_cache';
    
    $cached = $wpdb->get_row(
        $wpdb->prepare( "SELECT links_json, created_at FROM {$cache_table} WHERE session_id = %s", $session_id )
    );
    
    if ( $cached && $cached->links_json ) {
        return json_decode( $cached->links_json, true );
    }
    
    return null;
}

/**
 * Clear cache for current user
 */
function nslc_clear_cache() {
    global $wpdb;
    $session_id = 'nslc_last_analysis_' . md5( wp_get_current_user()->ID );
    $cache_table = $wpdb->prefix . 'nslc_cache';
    
    $wpdb->delete(
        $cache_table,
        ['session_id' => $session_id],
        ['%s']
    );
}

/**
 * Get cache creation timestamp for display
 */
function nslc_get_cache_timestamp() {
    global $wpdb;
    $session_id = 'nslc_last_analysis_' . md5( wp_get_current_user()->ID );
    $cache_table = $wpdb->prefix . 'nslc_cache';
    
    $cached = $wpdb->get_row(
        $wpdb->prepare( "SELECT created_at FROM {$cache_table} WHERE session_id = %s", $session_id )
    );
    
    if ( $cached && $cached->created_at ) {
        return $cached->created_at;
    }
    
    return null;
}

// Raw OpenAI Responses Debug Table
function nslc_create_openai_responses_table() {
    global $wpdb;
    $table = $wpdb->prefix . 'nslc_openai_responses';
    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE IF NOT EXISTS {$table} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        link_id bigint(20),
        url text,
        response longtext,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
    ) {$charset_collate};";

    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
    dbDelta( $sql );
}

function nslc_store_openai_response( $link_id, $url, $response ) {
    global $wpdb;
    $table = $wpdb->prefix . 'nslc_openai_responses';
    
    $wpdb->insert(
        $table,
        [
            'link_id' => $link_id,
            'url' => $url,
            'response' => $response,
        ],
        ['%d', '%s', '%s']
    );
}

function nslc_get_openai_responses() {
    global $wpdb;
    $table = $wpdb->prefix . 'nslc_openai_responses';
    
    return $wpdb->get_results(
        "SELECT id, url, response, created_at FROM {$table} ORDER BY created_at DESC LIMIT 100"
    );
}

function nslc_clear_openai_responses() {
    global $wpdb;
    $table = $wpdb->prefix . 'nslc_openai_responses';
    $wpdb->query( "TRUNCATE TABLE {$table}" );
}

// Get links ready for Moz API enrichment.
// DA / Spam Score are domain-level, so this does not depend on whether the
// target page itself crawled successfully. Requests are batched by domain.
function nslc_get_links_for_moz_enrichment() {
    global $wpdb;
    $table = NSLC_TABLE;

    return $wpdb->get_results(
        "SELECT id, link_url FROM {$table}
         WHERE moz_da IS NULL
         LIMIT 1000"
    );
}