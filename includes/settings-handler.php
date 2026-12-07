<?php

if (!defined('ABSPATH')) {
    exit;
}

add_action('admin_init', function () {
    if (!isset($_POST['nslc_save_settings'])) {
        return;
    }

    if (!isset($_POST['nslc_nonce']) || !wp_verify_nonce($_POST['nslc_nonce'], 'nslc_save_settings')) {
        return;
    }

    if (!current_user_can('manage_options')) {
        return;
    }

    if (isset($_POST['nslc_openai_api_key'])) {
        update_option(
            'nslc_openai_api_key',
            sanitize_text_field($_POST['nslc_openai_api_key']),
            false
        );
    }

    if (isset($_POST['nslc_moz_api_key'])) {
        update_option(
            'nslc_moz_api_key',
            sanitize_text_field($_POST['nslc_moz_api_key']),
            false
        );
    }

    if (isset($_POST['nslc_moz_secret_key'])) {
        update_option(
            'nslc_moz_secret_key',
            sanitize_text_field($_POST['nslc_moz_secret_key']),
            false
        );
    }
});

// AJAX handler for settings drawer
add_action('wp_ajax_nslc_save_settings_ajax', function() {
    if (!current_user_can('manage_options')) {
        wp_send_json(['success' => false, 'message' => 'Unauthorized']);
    }

    if (!isset($_POST['nslc_nonce']) || !wp_verify_nonce($_POST['nslc_nonce'], 'nslc_save_settings')) {
        wp_send_json(['success' => false, 'message' => 'Nonce verification failed']);
    }

    if (isset($_POST['nslc_openai_api_key'])) {
        update_option('nslc_openai_api_key', sanitize_text_field($_POST['nslc_openai_api_key']), false);
    }

    if (isset($_POST['nslc_moz_api_key'])) {
        update_option('nslc_moz_api_key', sanitize_text_field($_POST['nslc_moz_api_key']), false);
    }

    if (isset($_POST['nslc_moz_secret_key'])) {
        update_option('nslc_moz_secret_key', sanitize_text_field($_POST['nslc_moz_secret_key']), false);
    }

    wp_send_json(['success' => true, 'message' => 'Settings saved']);
});

// AJAX handler for scheduler settings
add_action('wp_ajax_nslc_save_scheduler', function() {
    if (!current_user_can('manage_options')) {
        wp_send_json(['success' => false]);
    }

    if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'nslc_save_scheduler')) {
        wp_send_json(['success' => false]);
    }

    $frequency = isset($_POST['frequency']) ? sanitize_text_field($_POST['frequency']) : 'none';
    
    // Schedule WordPress cron event
    if ($frequency === 'none') {
        // Unschedule if exists
        wp_clear_scheduled_hook('nslc_run_scheduler');
        delete_option('nslc_schedule_frequency');
        delete_option('nslc_schedule_custom_days');
    } else {
        // Map frequency to seconds
        $intervals = [
            'weekly' => 7 * 24 * 60 * 60,
            'biweekly' => 15 * 24 * 60 * 60,
            'monthly' => 30 * 24 * 60 * 60,
            'quarterly' => 90 * 24 * 60 * 60,
        ];
        
        // Handle custom frequency
        if ($frequency === 'custom') {
            $custom_days = isset($_POST['custom_days']) ? intval($_POST['custom_days']) : 7;
            $custom_days = max(1, min(365, $custom_days)); // Clamp between 1 and 365
            $intervals['custom'] = $custom_days * 24 * 60 * 60;
            update_option('nslc_schedule_custom_days', $custom_days);
        }
        
        if (isset($intervals[$frequency])) {
            // Clear existing hook
            wp_clear_scheduled_hook('nslc_run_scheduler');
            
            // Schedule new event
            wp_schedule_event(time(), 'nslc_custom_interval', 'nslc_run_scheduler');
            
            // Add custom interval
            add_filter('cron_schedules', function($schedules) use ($frequency, $intervals) {
                $schedules['nslc_custom_interval'] = [
                    'interval' => $intervals[$frequency],
                    'display' => 'NSLC Analysis Schedule'
                ];
                return $schedules;
            });
            
            update_option('nslc_schedule_frequency', $frequency);
            update_option('nslc_scheduler_last_run', current_time('mysql'));
        }
    }

    wp_send_json(['success' => true]);
});

