<?php
/**
 * NSLC Database Reset Script
 *
 * Intended to be run via WP-CLI:
 *
 *   wp eval-file plugin/tools/nslc-db-reset.php
 *
 * This will truncate the plugin table (if present) and remove any
 * `_nslc_outbound_links` postmeta entries. It asks for confirmation.
 */

if ( ! defined( 'WP_CLI' ) ) {
    fwrite( STDOUT, "This script is intended to be run with WP-CLI:\n  wp eval-file plugin/tools/nslc-db-reset.php\n" );
    exit;
}

global $wpdb;
$table = $wpdb->prefix . 'nslc_links';

WP_CLI::warning( 'This will remove N-seq Link Analysis plugin data from the database.' );
if ( ! WP_CLI::confirm( 'Are you sure you want to continue? This cannot be undone.' ) ) {
    WP_CLI::log( 'Aborted.' );
    exit;
}

// 1) Truncate plugin table if exists
$exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->esc_like( $table ) ) );
if ( $exists === $table ) {
    $res = $wpdb->query( "TRUNCATE TABLE `{$table}`" );
    if ( $res !== false ) {
        WP_CLI::success( "Truncated table {$table}." );
    } else {
        WP_CLI::error( "Failed to truncate table {$table}." );
    }
} else {
    WP_CLI::warning( "Table {$table} does not exist. Skipping truncate." );
}

// 2) Remove postmeta fallback entries
$meta_key = '_nslc_outbound_links';
$deleted = $wpdb->query( $wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", $meta_key) );
if ( $deleted === false ) {
    WP_CLI::warning( "Failed to delete postmeta with key {$meta_key}." );
} else {
    WP_CLI::success( "Deleted {$deleted} postmeta rows with key {$meta_key}." );
}

// 3) Optionally reset any plugin options (uncomment to enable)
// $options_cleared = update_option('nslc_openai_api_key', '');
// WP_CLI::log('Cleared OpenAI API key option.');

WP_CLI::success( 'NSLC database reset complete.' );
