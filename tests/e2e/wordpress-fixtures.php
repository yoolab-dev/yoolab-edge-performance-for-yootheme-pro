<?php

// wp eval-file /e2e/wordpress-fixtures.php: the test page; prints its path.
$layout = require __DIR__ . '/layout.php';
$id = wp_insert_post(wp_slash(['ID' => get_page_by_path('edgeperf')->ID ?? 0, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'edgeperf', 'post_title' => 'edgeperf', 'post_content' => $layout('wp-content/uploads/edgeperf-e2e')]), true);
echo is_wp_error($id) ? $id->get_error_message() : '/edgeperf/', "\n";
