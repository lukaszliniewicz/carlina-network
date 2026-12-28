<?php
/**
 * Must-use plugin for the fresh-site check: no mail leaves the test site.
 * Outgoing HTTP is blocked by WP_HTTP_BLOCK_EXTERNAL in wp-config.php, and the
 * container has no route outside its network.
 */

add_filter( 'pre_wp_mail', '__return_true' );
