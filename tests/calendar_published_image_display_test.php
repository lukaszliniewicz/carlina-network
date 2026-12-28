<?php
/** Exercise the actual Calendar display projection with bounded service doubles. */
define('ABSPATH', __DIR__ . '/');
function current_user_can($capability) { return false; }
function sanitize_key($value) { return strtolower(preg_replace('/[^a-zA-Z0-9_\-]/', '', $value)); }
function get_option($name, $default = false) { return $default; }
// The site's own Calendar default cover (the IARF value; a site without one has none).
function iarf_network_default_event_image_id(): int { return 12272; }
function is_user_logged_in() { return false; }
// Tried in tests/gravatar_privacy_test.php and tests/profile_public_biography_test.php.
function iarf_without_gravatar_addresses($value) { return $value; }
function wp_get_attachment_image_src($id, $size) {
    $GLOBALS['native_image_reads'][] = (int) $id;
    return array('https://example.test/native-' . (int) $id . '.jpg', 1024, 683);
}
class IARF_LMS_Published_Calendar_Image_Service {
    public static $projections = array();
    public static $bindings = array();
    public static function resolve_bound_event($event) {
        self::$bindings[] = (int) $event->id;
        return self::$projections[(int) $event->id] ?? null;
    }
}
class IARF_Cal_Protected_Media {
    public static function apply_to_event($event) { return $event; }
}
class IARF_Cal_Database {
    public static function current_user_has_member_access() { return false; }
    public static function get_event_organisers($event) { return array(); }
    public static $tag_reads = array();
    public static $tags = array();
    public static function get_event_tags($id) {
        self::$tag_reads[] = (int) $id;
        return self::$tags[(int) $id] ?? array();
    }
}
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/traits/trait-iarf-cal-display-projection.php';
class Calendar_Display_Fixture {
    use IARF_Cal_Display_Projection_Trait;
    private static function normalize_image_position($position) { return $position; }
    private static function resolve_attachment_id_from_image_url($url) { return 0; }
    private static function get_event_image_variants($id) { return array('hero' => array('url' => 'native-' . (int) $id, 'width' => 1024, 'height' => 683)); }
    private static function get_event_image_variants_from_local_url($url) { return array(); }
    private static function apply_public_event_image_delivery($event, $id) { return $event; }
    private static function get_event_url($event) { return '/event/' . $event->id; }
    private static function get_google_calendar_url($event) { return '/google/' . $event->id; }
    private static function get_ics_url($event) { return '/ics/' . $event->id; }
}
function display_event($extra = array()) {
    return (object) array_merge(array(
        'id' => 10, 'parent_id' => 0, 'event_type' => 'single', 'status' => 'approved',
        'title' => 'Published session', 'description' => '', 'source_type' => 'iarf_lms',
        'source_id' => 8, 'source_sub_id' => 9, 'image_id' => 77, 'image_url' => 'https://example.test/old.jpg',
        'image_width' => 100, 'image_height' => 100, 'image_position' => '50% 50%',
        'video_id' => 0, 'contact_user_id' => 0, 'event_timezone' => '', 'start_date' => '2026-10-20 10:00:00', 'end_date' => null,
    ), $extra);
}
function display_assert($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
    ++$GLOBALS['display_checks'];
}
$display_checks = 0;
$native_image_reads = array();
$native = array('image_id' => 900, 'image_url' => 'https://example.test/native-900.jpg', 'image_identity' => 'native:900:hash', 'width' => 1024, 'height' => 683, 'profiles' => array());
IARF_LMS_Published_Calendar_Image_Service::$projections[10] = $native;
$event = Calendar_Display_Fixture::prepare_event_for_display(display_event());
display_assert($event->image_id === 900 && $event->image_url === $native['image_url'], 'Published native cover did not replace stale stored fields.');
display_assert($event->image_sizes['hero']['url'] === 'native-900', 'Native variants did not use the published cover ID.');
$managed = array('image_id' => 0, 'image_url' => 'https://example.test/wp-json/iarf/v1/assets/uuid/large?policy=3&v=7', 'image_identity' => 'network:uuid:7:3', 'width' => 1600, 'height' => 1067, 'profiles' => array('hero' => array('url' => 'https://example.test/managed.webp?policy=3&v=7', 'width' => 1600, 'height' => 1067)));
IARF_LMS_Published_Calendar_Image_Service::$projections[10] = $managed;
$native_image_reads = array();
$event = Calendar_Display_Fixture::prepare_event_for_display(display_event());
display_assert($event->image_id === 0 && $event->image_url === $managed['image_url'], 'Managed cover retained a stale native ID.');
display_assert($native_image_reads === array(), 'Managed media fell through to native WordPress lookup.');
display_assert($event->image_sizes['hero']['width'] === 1600 && $event->image_height === 1067, 'Authorized managed dimensions/variants were lost.');
$child = Calendar_Display_Fixture::prepare_event_for_display(display_event(array('id' => 11, 'parent_id' => 10, 'event_type' => 'session')), $event);
display_assert($child->image_url === $managed['image_url'] && end(IARF_LMS_Published_Calendar_Image_Service::$bindings) === 10, 'Child occurrence did not use the valid bound parent.');
IARF_LMS_Published_Calendar_Image_Service::$projections[10] = array('image_id' => 0, 'image_url' => '', 'image_identity' => 'none', 'width' => 0, 'height' => 0, 'profiles' => array());
$event = Calendar_Display_Fixture::prepare_event_for_display(display_event());
display_assert($event->image_url === 'https://example.test/native-12272.jpg', 'Missing cover did not use the Calendar default.');
IARF_LMS_Published_Calendar_Image_Service::$projections[10]['review_required'] = true;
$event = Calendar_Display_Fixture::prepare_event_for_display(display_event());
display_assert($event->image_id === 77 && $event->image_url === 'https://example.test/old.jpg', 'An unresolved legacy source replaced existing Calendar artwork.');
$event = Calendar_Display_Fixture::prepare_event_for_display(display_event(array('image_id' => 0)));
display_assert($event->image_id === 0 && $event->image_url === 'https://example.test/old.jpg', 'An unresolved URL-only legacy source was cleared.');
IARF_LMS_Published_Calendar_Image_Service::$projections = array();
$event = Calendar_Display_Fixture::prepare_event_for_display(display_event(array('id' => 12, 'image_id' => 700)));
display_assert($event->image_id === 700 && $event->image_url === 'https://example.test/old.jpg', 'An unbound historical event was rewritten.');
// Collection maps must avoid per-event lookups, including empty tags and
// recursively prepared sessions. A separate single-event read stays fresh.
IARF_Cal_Database::$tag_reads = array();
$tags_by_event = array(10 => array('Parent tag'), 11 => array(), 12 => array('Session tag'));
$parent = display_event(array('event_type' => 'parent', 'sessions' => array(
    display_event(array('id' => 11, 'parent_id' => 10, 'event_type' => 'session')),
    display_event(array('id' => 12, 'parent_id' => 10, 'event_type' => 'session')),
)));
$projected = Calendar_Display_Fixture::prepare_event_for_display($parent, null, $tags_by_event);
display_assert(array('Parent tag') === $projected->tags, 'Collection parent tags were lost.');
display_assert(array() === $projected->sessions[0]->tags && array('Session tag') === $projected->sessions[1]->tags, 'Collection child-session tags were lost.');
display_assert(array() === IARF_Cal_Database::$tag_reads, 'Collection display still queried tags per event/session.');
IARF_Cal_Database::$tags[20] = array('Fresh single-event tag');
$single = Calendar_Display_Fixture::prepare_event_for_display(display_event(array('id' => 20)));
display_assert(array(20) === IARF_Cal_Database::$tag_reads && array('Fresh single-event tag') === $single->tags, 'Single-event tag lookup did not retain its behavior.');
echo 'Calendar published-image display passed (' . $display_checks . " checks).\n";
