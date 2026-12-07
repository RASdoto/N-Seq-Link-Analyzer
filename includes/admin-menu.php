<?php

if (!defined('ABSPATH')) {
    exit;
}

add_action('admin_menu', function () {
    add_menu_page(
        'N-seq Link Analysis',
        'Link Checker',
        'manage_options',
        'nslc-link-checker',
        'nslc_render_admin_page',
        'dashicons-admin-links',
        56
    );
});
