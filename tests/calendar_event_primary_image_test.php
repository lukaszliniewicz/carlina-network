<?php
/** An event's page names its own picture as the primary image, never the theme's site card. */
define( 'ABSPATH', __DIR__ . '/' );
function add_filter( ...$args ) {}
function add_action( ...$args ) {}
function apply_filters( $tag, $value, ...$args ) { return $value; }
function wp_get_attachment_url( $id ) { return false; }
function attachment_url_to_postid( $url ) { return 0; }
function get_bloginfo( $show = '' ) { return 'IARF Network'; }
function get_option( $name, $default = false ) { return $default; }
function get_permalink( $id = 0 ) { return 'https://example.test/events/'; }
function home_url( $path = '/' ) { return 'https://example.test' . $path; }
function __( $text, $domain = '' ) { return $text; }
function esc_url_raw( $url ) { return (string) $url; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function untrailingslashit( $value ) { return rtrim( (string) $value, '/' ); }
function trailingslashit( $value ) { return rtrim( (string) $value, '/' ) . '/'; }
function sanitize_text_field( $value ) { return trim( (string) $value ); }
function wp_strip_all_tags( $text, $remove_breaks = false ) { return strip_tags( (string) $text ); }
function wp_html_excerpt( $text, $length, $more = '' ) { return strlen( $text ) > $length ? substr( $text, 0, $length ) . $more : $text; }
function strip_shortcodes( $text ) { return (string) $text; }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $url ) { return (string) $url; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function get_site_icon_url( $size = 512 ) { return ''; }
function is_user_logged_in() { return false; }
function get_current_user_id() { return 0; }
function current_user_can( $capability ) { return false; }

$includes = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/';
function iarf_network_name(): string { return 'Example Network'; }
function iarf_network_short_name(): string { return 'Example'; }
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/site-values.php';
require_once $includes . 'class-iarf-cal-helpers.php';
require_once $includes . 'class-iarf-cal-event-language.php';
require_once $includes . 'class-iarf-cal-seo.php';

if ( ! class_exists( 'IARF_Cal_Database' ) ) {
    final class IARF_Cal_Database {
        public static function get_event_organisers( $event ) { return array(); }
    }
}
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name() { return 'IARF'; } }

// Stand-ins for the calendar helpers that other files define; the file's own definitions win.
if ( ! function_exists( 'iarf_cal_event_canonical_url' ) ) { function iarf_cal_event_canonical_url( $event ) { return 'https://example.test/events/spring-retreat/'; } }
if ( ! function_exists( 'iarf_cal_event_bare_url' ) ) { function iarf_cal_event_bare_url( $event ) { return 'https://example.test/events/spring-retreat/'; } }
if ( ! function_exists( 'iarf_cal_event_seo_description' ) ) { function iarf_cal_event_seo_description( $event ) { return 'A weekend retreat.'; } }
if ( ! function_exists( 'iarf_cal_event_is_publicly_indexable' ) ) { function iarf_cal_event_is_publicly_indexable( $event ) { return true; } }
if ( ! function_exists( 'iarf_cal_event_text_language' ) ) { function iarf_cal_event_text_language( $event ) { return 'en'; } }
if ( ! function_exists( 'iarf_cal_event_source_language' ) ) { function iarf_cal_event_source_language( $event ) { return 'en'; } }
if ( ! function_exists( 'iarf_cal_event_equivalents' ) ) { function iarf_cal_event_equivalents( $event ) { return array(); } }
if ( ! function_exists( 'iarf_cal_build_event_schema' ) ) { function iarf_cal_build_event_schema( $event ) { return array( '@type' => 'Event', '@id' => 'https://example.test/events/spring-retreat/#event', 'name' => $event->title ); } }

function event_primary_image_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$event = (object) array(
    'id'               => 1,
    'title'            => 'Spring retreat',
    'description'      => 'A weekend retreat.',
    'status'           => 'approved',
    'working_group_id' => 0,
    'allowed_users'    => '',
    'image_url'        => 'https://example.test/uploads/retreat.jpg',
    'starts_at'        => '2027-03-01 09:00:00',
    'ends_at'          => '2027-03-01 17:00:00',
    'timezone'         => 'UTC',
);
$site_card = array(
    'robots'  => array(),
    'schema'  => array( array( '@type' => 'ImageObject', '@id' => 'https://example.test/#primaryimage', 'url' => 'https://example.test/social-card.jpg' ) ),
);
$document = iarf_cal_build_event_seo_document( $site_card, $event );
$primary  = array_values( array_filter( $document['schema'], static fn( $node ) => str_ends_with( (string) ( $node['@id'] ?? '' ), '#primaryimage' ) ) );
event_primary_image_check( 1 === count( $primary ), 'an event with its own picture has exactly one primary image' );
event_primary_image_check( 'https://example.test/uploads/retreat.jpg' === $primary[0]['url'], 'the primary image is the event\'s own picture, not the site card' );
$webpage = array_values( array_filter( $document['schema'], static fn( $node ) => 'WebPage' === ( $node['@type'] ?? '' ) ) )[0];
event_primary_image_check( ( $webpage['primaryImageOfPage']['@id'] ?? null ) === $primary[0]['@id'], 'the event page points at its own primary image' );

$bare_event = clone $event;
$bare_event->image_url = '';
$bare = iarf_cal_build_event_seo_document( $site_card, $bare_event );
event_primary_image_check(
    array() === array_values( array_filter( $bare['schema'], static fn( $node ) => str_ends_with( (string) ( $node['@id'] ?? '' ), '#primaryimage' ) ) ),
    'an event without its own picture does not name the site card as its primary image'
);

echo "Calendar event primary image tests passed.\n";
