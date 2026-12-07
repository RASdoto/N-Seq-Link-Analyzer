<?php
/**
 * NSLC WP-CLI helper commands
 *
 * Usage:
 *   wp nslc-reset [--yes] [--dry-run]
 *
 * Examples:
 *   # interactive (prompts for confirmation)
 *   wp nslc-reset
 *
 *   # non-interactive
 *   wp nslc-reset --yes
 *
 *   # show what would be deleted without performing it
 *   wp nslc-reset --dry-run
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    return;
}

/**
 * Reset NSLC plugin data (truncate table + remove postmeta)
 *
 * @param array $args Positional args (unused)
 * @param array $assoc_args Associative args: --yes, --dry-run
 */
function nslc_cli_db_reset( $args, $assoc_args ) {
    global $wpdb;

    $table = $wpdb->prefix . 'nslc_links';
    $meta_key = '_nslc_outbound_links';

    $dry_run = isset( $assoc_args['dry-run'] );
    $force = isset( $assoc_args['yes'] ) || isset( $assoc_args['y'] );

    WP_CLI::log( "NSLC DB Reset Utility" );
    WP_CLI::log( "Target table: {$table}" );
    WP_CLI::log( "Postmeta key: {$meta_key}" );

    if ( $dry_run ) {
        WP_CLI::warning( 'Dry-run mode: no changes will be made.' );
    }

    if ( ! $force && ! $dry_run ) {
        if ( ! WP_CLI::confirm( 'Are you sure you want to remove NSLC data? This cannot be undone.' ) ) {
            WP_CLI::log( 'Aborted.' );
            return;
        }
    }

    // 1) Drop and recreate table if exists
    $exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->esc_like( $table ) ) );
    if ( $exists === $table ) {
        if ( $dry_run ) {
            WP_CLI::log( "Would drop table: {$table}" );
        } else {
            // Drop the table completely
            $res = $wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
            if ( $res !== false ) {
                WP_CLI::success( "Dropped table {$table}." );
                
                // Recreate the table
                if ( function_exists('nslc_create_table') ) {
                    nslc_create_table();
                    WP_CLI::success( "Recreated table {$table}." );
                } else {
                    WP_CLI::warning( "Could not recreate table - nslc_create_table function not found." );
                }
            } else {
                WP_CLI::warning( "Failed to drop table {$table}." );
            }
        }
    } else {
        WP_CLI::warning( "Table {$table} does not exist. Skipping drop/recreate." );
    }

    // 2) Delete postmeta entries
    $count = 0;
    if ( $dry_run ) {
        // estimate count
        $count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", $meta_key ) );
        WP_CLI::log( "Would delete {$count} postmeta rows with meta_key = {$meta_key}" );
    } else {
        $deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", $meta_key ) );
        if ( $deleted === false ) {
            WP_CLI::warning( "Failed to delete postmeta with key {$meta_key}." );
        } else {
            WP_CLI::success( "Deleted {$deleted} postmeta rows with key {$meta_key}." );
        }
    }

    // 3) Clear cache table entries
    if ( ! $dry_run ) {
        $cache_table = $wpdb->prefix . 'nslc_cache';
        $cache_exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->esc_like( $cache_table ) ) );
        if ( $cache_exists === $cache_table ) {
            $wpdb->query( "TRUNCATE TABLE `{$cache_table}`" );
            WP_CLI::success( "Cleared cache table {$cache_table}." );
        }
    }

    // 4) Clear OpenAI responses debug table
    if ( ! $dry_run ) {
        $openai_table = $wpdb->prefix . 'nslc_openai_responses';
        $openai_exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->esc_like( $openai_table ) ) );
        if ( $openai_exists === $openai_table ) {
            $wpdb->query( "TRUNCATE TABLE `{$openai_table}`" );
            WP_CLI::success( "Cleared OpenAI responses table {$openai_table}." );
        }
    }

    WP_CLI::success( 'NSLC database reset finished.' );
}

WP_CLI::add_command( 'nslc-reset', 'nslc_cli_db_reset' );
