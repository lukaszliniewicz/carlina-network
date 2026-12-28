<?php
/** Mail dates, labels and footers are readable, and the digest introductions say what they mean. */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function apply_filters( $tag, $value, ...$args ) { return $value; }
function __( $text, $domain = '' ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
function wp_kses_post( $value ) { return $value; }
function wp_parse_args( $args, $defaults = array() ) { return array_merge( $defaults, (array) $args ); }
function home_url( $path = '/' ) { return 'https://iarf.test' . $path; }
function get_bloginfo( $show = '' ) { return 'IARF Network'; }
function get_option( $name, $default = false ) { return 'j F Y' === $name || 'date_format' === $name ? 'j F Y' : $default; }
function wp_date( $format, $timestamp = null, $timezone = null ) { return gmdate( $format, (int) $timestamp ); }
function get_avatar_url( $id, $args = array() ) { return 'https://iarf.test/avatar.png'; }
function is_wp_error( $value ) { return false; }
function wpautop( $text ) { return '<p>' . $text . '</p>'; }
function wp_strip_all_tags( $text, $remove_breaks = false ) { return strip_tags( (string) $text ); }
function wp_trim_words( $text, $num = 55, $more = '...' ) { return (string) $text; }
function date_i18n( $format, $timestamp = null ) { return gmdate( $format, (int) $timestamp ); }
function current_time( $type, $gmt = 0 ) { return 'timestamp' === $type ? time() : gmdate( 'Y-m-d H:i:s' ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function esc_textarea( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function get_permalink( $post = null ) { return 'https://iarf.test/post/' . (int) $post; }
function admin_url( $path = '' ) { return 'https://iarf.test/wp-admin/' . $path; }
function rest_url( $path = '' ) { return 'https://iarf.test/wp-json/' . $path; }
function get_site_url( $blog_id = null, $path = '' ) { return 'https://iarf.test' . $path; }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function iarf_get_activity_attachments( $activity_id ) { return array(); }
function get_theme_mod( $name, $default = false ) { return $default; }
function get_site_icon_url( $size = 512 ) { return ''; }
function wp_upload_dir() { return array( 'baseurl' => 'https://iarf.test/uploads' ); }

/** One row for the new-members query; any other query finds nothing. */
final class Stub_Digest_WPDB {
    public $last_error = '';
    public $users = 'wp_users';
    public $usermeta = 'wp_usermeta';
    public $posts = 'wp_posts';
    public $prefix = 'wp_';
    public function prepare( $query, ...$args ) { return $query; }
    public function get_results( $query ) {
        return array( (object) array(
            'ID' => 9, 'display_name' => 'Ada Example', 'user_login' => 'ada', 'user_nicename' => 'ada-example',
            'member_since' => '2026-12-01 10:00:00', 'approved_at' => '2026-12-02 10:00:00',
        ) );
    }
}
$GLOBALS['wpdb'] = new Stub_Digest_WPDB();

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/digests.php';

function readability_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$history = iarf_build_conversation_history_html( array(
    array( 'id' => 1, 'is_root' => true, 'is_new' => false, 'name' => 'Ada Example', 'date' => '1 January 2027', 'content' => '<p>Hello</p>', 'url' => 'https://iarf.test/post/1' ),
) );
readability_check( ! str_contains( $history, '#9CA3AF' ) && str_contains( $history, '#4B5563' ), 'the date of a message is in a colour that passes contrast' );
readability_check( ! str_contains( $history, 'font-size: 11px' ), 'no mail text is smaller than 12px' );

$template = iarf_get_email_template( array( 'title' => 'Activity', 'content' => '<p>Body</p>' ) );
readability_check( ! str_contains( $template, '#9CA3AF' ), 'the footer and the category label are not in the pale grey' );

$introduction = iarf_render_digest_new_users( 7, array( 'start_sql' => '2026-12-01 00:00:00', 'end_sql' => '2026-12-08 00:00:00' ) );
readability_check( is_string( $introduction ) && str_contains( $introduction, 'New members since your last summary email.' ), 'the new-members digest says when they joined, in plain words' );
readability_check( ! str_contains( $introduction, 'processed digest' ), 'the new-members digest does not use the internal word' );

echo "Email readability tests passed.\n";
