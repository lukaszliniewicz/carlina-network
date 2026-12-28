<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) define( 'MINUTE_IN_SECONDS', 60 );
if ( ! defined( 'HOUR_IN_SECONDS' ) ) define( 'HOUR_IN_SECONDS', 3600 );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );
if ( ! defined( 'WEEK_IN_SECONDS' ) ) define( 'WEEK_IN_SECONDS', 604800 );

class WP_Error {
    private $data;
    public function __construct( $code = '', $message = '', $data = null ) { $this->data = $data; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function absint( $value ): int { return abs( (int) $value ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function esc_html( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_url( $value ): string { return filter_var( (string) $value, FILTER_SANITIZE_URL ); }
function home_url( $path = '/' ): string { return 'https://example.test/' . ltrim( (string) $path, '/' ); }
function get_option( $key, $default = false ) { return 'date_format' === $key ? 'Y-m-d' : $default; }
function get_user_meta( $user_id, $key, $single = false ) { return ''; }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function wp_date( $format, $timestamp, $timezone = null ): string { return gmdate( (string) $format, (int) $timestamp ); }
function wp_unslash( $value ) { return $value; }
function strip_shortcodes( $value ) { return preg_replace( '/\[[^\]]*\]/', '', (string) $value ); }
function wp_strip_all_tags( $value, $remove_breaks = false ) { return strip_tags( (string) $value ); }
function add_action( ...$args ) {}
function __( $text, $domain = '' ) { return $text; }
function _n( $single, $plural, $count, $domain = '' ) { return 1 === (int) $count ? $single : $plural; }
function bp_activity_get( $args ) { return $GLOBALS['snapshot_card_activities']; }

$root = dirname( __DIR__ );
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/notifications/digests.php';

function assert_snapshot_card( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS digest snapshot-card test failed: {$message}\n" );
        exit( 1 );
    }
}

if ( ! class_exists( 'IARF_LMS_Access_Policy' ) ) {
    class IARF_LMS_Access_Policy {
        public static function can_view_overview( $course, $user_id ): bool { return true; }
    }
}
if ( ! class_exists( 'IARF_LMS_Publication_Service' ) ) {
    class IARF_LMS_Publication_Service {
        public function get_published_snapshot( $course_id ) {
            return $GLOBALS['snapshot_card_snapshots'][(int) $course_id] ?? [];
        }
    }
}
if ( ! class_exists( 'LMS_Snapshot_Card_WPDB' ) ) {
    class LMS_Snapshot_Card_WPDB {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public function prepare( $sql, ...$arguments ): string { return (string) $sql; }
        public function get_results( $sql ) { return $GLOBALS['snapshot_card_courses']; }
    }
}

$activity = static function( int $course_id ): object {
    return (object) [
        'id' => 1000 + $course_id,
        'secondary_item_id' => $course_id,
        'type' => 'new_course',
        'date_recorded' => '2026-09-20 10:00:00',
    ];
};
$GLOBALS['snapshot_card_activities'] = [
    'activities' => [ $activity( 101 ), $activity( 102 ) ],
    'total' => 2,
];
// Working drafts: course 101 carries a draft-only catalogue swap; course
// 102 has no published revision at all.
$GLOBALS['snapshot_card_courses'] = [
    (object) [
        'id' => 101,
        'slug' => 'course-101',
        'title' => 'Draft title',
        'description' => 'Draft description',
        'status' => 'published',
        'image_url' => 'https://draft.test/cover.jpg',
        'image_attachment_id' => 91,
        'catalogue_image_url' => 'https://draft.test/card.jpg',
        'catalogue_image_attachment_id' => 95,
        'published_revision_id' => 5001,
    ],
    (object) [
        'id' => 102,
        'slug' => 'course-102',
        'title' => 'Unpublished draft',
        'description' => 'Never published',
        'status' => 'published',
        'image_url' => 'https://draft.test/other.jpg',
        'image_attachment_id' => 92,
        'published_revision_id' => 0,
    ],
];
$GLOBALS['wpdb'] = new LMS_Snapshot_Card_WPDB();
$window = [ 'start_sql' => '2026-09-19 00:00:00', 'end_sql' => '2026-09-21 00:00:00', 'end_exclusive_sql' => '2026-09-21 00:00:01' ];

// Current snapshot with an independent published catalogue image.
$GLOBALS['snapshot_card_snapshots'] = [
    101 => [
        'course' => [
            'id' => 101,
            'slug' => 'course-101',
            'title' => 'Published title',
            'description' => 'Published description',
            'image_url' => 'https://cdn.test/pub-cover.jpg',
            'image_attachment_id' => 61,
            'image_thumbnail_path' => '',
            'image_position_x' => 10,
            'image_position_y' => 90,
            'catalogue_image_url' => 'https://cdn.test/pub-card.jpg',
            'catalogue_image_attachment_id' => 62,
            'catalogue_image_thumbnail_path' => '',
            'catalogue_image_position_x' => 25,
            'catalogue_image_position_y' => 75,
        ],
    ],
];
$html = iarf_render_digest_new_courses( 7, $window );
assert_snapshot_card( is_string( $html ), 'published new-course section did not render' );
assert_snapshot_card( str_contains( $html, 'Published title' ), 'card did not use the published title' );
assert_snapshot_card( ! str_contains( $html, 'Draft title' ), 'card leaked the working draft title' );
assert_snapshot_card( str_contains( $html, 'Published description' ), 'card did not use the published description' );
assert_snapshot_card( str_contains( $html, 'https://cdn.test/pub-card.jpg' ), 'card did not use the published catalogue image' );
assert_snapshot_card( ! str_contains( $html, 'draft.test' ), 'card leaked a working draft image URL' );
assert_snapshot_card( str_contains( $html, "data-iarf-attachment-id='62'" ), 'card did not use the published catalogue attachment' );
assert_snapshot_card( str_contains( $html, 'object-position:25% 75%' ), 'card did not use the published catalogue crop' );
assert_snapshot_card( ! str_contains( $html, 'Unpublished draft' ), 'course without a published revision was announced' );

// Legacy snapshot without catalogue keys falls back to its own cover fields.
$GLOBALS['snapshot_card_snapshots'] = [
    101 => [
        'course' => [
            'id' => 101,
            'slug' => 'course-101',
            'title' => 'Published title',
            'description' => 'Published description',
            'image_url' => 'https://cdn.test/pub-cover.jpg',
            'image_attachment_id' => 61,
            'image_position_x' => 10,
            'image_position_y' => 90,
        ],
    ],
];
$legacy_html = iarf_render_digest_new_courses( 7, $window );
assert_snapshot_card( is_string( $legacy_html ), 'legacy snapshot section did not render' );
assert_snapshot_card( str_contains( $legacy_html, 'https://cdn.test/pub-cover.jpg' ), 'legacy snapshot did not fall back to its own cover image' );
assert_snapshot_card( ! str_contains( $legacy_html, 'draft.test' ), 'legacy snapshot leaked a working draft image URL' );
assert_snapshot_card( str_contains( $legacy_html, "data-iarf-attachment-id='61'" ), 'legacy snapshot did not fall back to its own cover attachment' );
assert_snapshot_card( str_contains( $legacy_html, 'object-position:10% 90%' ), 'legacy snapshot did not default the card crop from its own cover crop' );

echo "LMS digest snapshot-card test passed.\n";
