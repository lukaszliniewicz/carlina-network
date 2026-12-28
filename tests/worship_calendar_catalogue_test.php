<?php
/**
 * Focused catalogue-shape regression for the worship adapter.
 *
 * A worship source gives a list of member/community items, and each community
 * contains a list of offerings. The Network adapter must flatten those offerings
 * into one row per tuple; a nested list silently breaks same-link validation.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

if (!class_exists('WP_Error')) {
    class WP_Error {
        public $code;
        public $message;
        public $data;
        public function __construct($code = '', $message = '', $data = array()) {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
        public function get_error_data() { return $this->data; }
    }
}
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing) { return $thing instanceof WP_Error; }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($value) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value)); }
}
if (!function_exists('remove_accents')) {
    function remove_accents($value) { return (string) $value; }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($value) { return json_encode($value); }
}
if (!function_exists('apply_filters')) {
    function apply_filters($hook, $value, ...$args) { return 'iarf_cal_worship_source' === $hook ? ($GLOBALS['worship_source'] ?? $value) : $value; }
}

if (!function_exists('add_action')) {
    function add_action(...$args) { return null; }
}
if (!function_exists('__')) {
    function __($text, $domain = null) { return $text; }
}
if (!function_exists('get_current_user_id')) {
    function get_current_user_id() { return 0; }
}
if (!function_exists('rest_authorization_required_code')) {
    function rest_authorization_required_code() { return 401; }
}
if (!function_exists('esc_url_raw')) {
    function esc_url_raw($value) { return (string) $value; }
}
if (!function_exists('home_url')) {
    function home_url($path = '/') { return 'https://example.test' . $path; }
}
if (!function_exists('add_query_arg')) {
    function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
}
if (!function_exists('get_option')) {
    function get_option($key, $default = false) { return $default; }
}

class IARF_Cal_Worship_Relation {
    const MAX_LANGUAGES = 10;
    const MAX_LINKS = 20;
    public static function is_available() { return true; }
    public static function links_for_events($ids) { return $GLOBALS['relation_rows'] ?? array(); }
    public static function event_exists_sql($filter) { return '1 = 1'; }
    public static function replace_event_links($id, $links) { return true; }
    public static function delete_for_events($ids) { return null; }
}

set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-catalogue.php';
require_once __DIR__ . '/fixtures/worship_source_stand_in.php';
$GLOBALS['worship_source'] = new Worship_Source_Stand_In(array(
    'current_user_can_view' => static fn() => !empty($GLOBALS['source_allowed']),
    'cache_version' => static fn() => (string) ($GLOBALS['source_version'] ?? '1'),
    'catalogue' => static fn() => $GLOBALS['source_catalogue'] ?? array(),
));

function worship_catalogue_assert($condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Worship catalogue contract failed: {$message}\n");
        exit(1);
    }
}

$catalogue = array(
    array(
        'member' => array('id' => 10, 'name' => 'Member A', 'profile_url' => 'https://example.test/member/10'),
        'community' => array(
            'id' => 100,
            'name' => 'Community A',
            'country' => 'DE',
            'region' => 'europe',
            'profile_url' => 'https://example.test/community/100',
            'entries' => array(
                array('id' => 'live-en', 'type' => 'live_meeting', 'title' => 'Sunday live', 'url' => 'https://example.test/a', 'languages' => array('en')),
                array('id' => 'rec-pl', 'type' => 'recording', 'title' => 'Polish recording', 'url' => 'https://example.test/b', 'languages' => array('pl')),
            ),
        ),
    ),
    array(
        'member' => array('id' => 20, 'name' => 'Member B', 'profile_url' => 'https://example.test/member/20'),
        'community' => array(
            'id' => 200,
            'name' => 'Community B',
            'country' => 'FR',
            'region' => 'europe',
            'profile_url' => 'https://example.test/community/200',
            'entries' => array(
                array('id' => 'live-fr', 'type' => 'live_meeting', 'title' => 'Dimanche', 'url' => 'https://example.test/c', 'languages' => array('fr')),
            ),
        ),
    ),
);

$flat = IARF_Cal_Worship_Catalogue::normalize_catalogue($catalogue);
worship_catalogue_assert(3 === count($flat), 'catalogue must flatten to one row per offering');
worship_catalogue_assert(isset($flat[0]['entity_id'], $flat[0]['offering_id']), 'flattened row must expose tuple keys');
worship_catalogue_assert(100 === (int) $flat[0]['entity_id'] && 'live-en' === $flat[0]['offering_id'], 'first tuple identity is wrong');
worship_catalogue_assert(array('en') === $flat[0]['languages'], 'inherited languages are wrong');

$extended_languages = IARF_Cal_Worship_Catalogue::normalize_languages(array('EN', 'kha', 'pbv', 'und', 'engl', 'kha'));
worship_catalogue_assert(array('en', 'kha', 'pbv') === $extended_languages, 'reviewed three-letter languages must survive normalization while und and four-letter codes are dropped');

$rest_groups = array('groups' => array(array('id' => 10, 'name' => 'Member A', 'communities' => array($catalogue[0]['community']))));
$flat_groups = IARF_Cal_Worship_Catalogue::normalize_catalogue($rest_groups);
worship_catalogue_assert(2 === count($flat_groups), 'REST groups shape must flatten too');

$german = IARF_Cal_Worship_Catalogue::filter($flat, array('country' => 'DE', 'type' => 'live_meeting'));
worship_catalogue_assert(1 === count($german) && 'live-en' === $german[0]['offering_id'], 'country/type filter did not isolate the tuple');

$french_search = IARF_Cal_Worship_Catalogue::filter($flat, array('search' => 'dimanche'));
worship_catalogue_assert(1 === count($french_search) && 'live-fr' === $french_search[0]['offering_id'], 'search did not match offering text');

$unknown_language = IARF_Cal_Worship_Catalogue::filter($flat, array('language' => 'en'));
worship_catalogue_assert(3 === count($unknown_language), 'catalogue filter must not apply relation language overrides');

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-query.php';
$groups_shape = IARF_Cal_Worship_Catalogue::normalize_catalogue(array(
    'groups' => array(
        array(
            'id' => 10,
            'name' => 'Member A',
            'communities' => array(
                array(
                    'id' => 100,
                    'name' => 'Community A',
                    'country' => 'DE',
                    'region' => 'europe',
                    'entries' => array(
                        array('id' => 'live-en', 'type' => 'live_meeting', 'title' => 'Sunday live', 'languages' => array('en')),
                    ),
                ),
            ),
        ),
    ),
    'total_pages' => 1,
));
worship_catalogue_assert(1 === count($groups_shape) && 100 === (int) $groups_shape[0]['entity_id'], 'REST groups shape did not flatten correctly');

$language_filter = IARF_Cal_Worship_Query::link_filter($flat, 'en');
worship_catalogue_assert(count($language_filter['inherit']) === 1, 'inherited English tuples are wrong');
worship_catalogue_assert(count($language_filter['override_only']) === 2, 'override-only tuples are wrong');
$unknown_filter = IARF_Cal_Worship_Query::link_filter($flat, 'und');
worship_catalogue_assert(count($unknown_filter['inherit']) === 0, 'unknown language should not inherit known codes');

$GLOBALS['source_allowed'] = true;
$GLOBALS['source_version'] = 'v1';
$GLOBALS['source_catalogue'] = $catalogue;
IARF_Cal_Worship_Catalogue::reset_request_cache();
$allowed_fetch = IARF_Cal_Worship_Catalogue::fetch();
worship_catalogue_assert(is_array($allowed_fetch) && 3 === count($allowed_fetch), 'allowed catalogue fetch failed');

$GLOBALS['source_allowed'] = false;
$denied_fetch = IARF_Cal_Worship_Catalogue::fetch();
worship_catalogue_assert(is_wp_error($denied_fetch), 'audience denial reused a previously allowed catalogue');

$GLOBALS['source_allowed'] = true;
$restored_fetch = IARF_Cal_Worship_Catalogue::fetch();
worship_catalogue_assert(is_array($restored_fetch) && 3 === count($restored_fetch), 'catalogue did not recover after audience reopened');

$GLOBALS['relation_rows'] = array(55 => array(array('entity_id' => 100, 'offering_id' => 'live-en', 'languages' => null)));
IARF_Cal_Worship_Query::reset_request_cache();
IARF_Cal_Worship_Query::preload_links(array(55));
$projected = IARF_Cal_Worship_Query::links_for_event(55);
worship_catalogue_assert(1 === count($projected), 'allowed link projection failed');

$GLOBALS['source_allowed'] = false;
$denied_projection = IARF_Cal_Worship_Query::links_for_event(55);
worship_catalogue_assert(array() === $denied_projection, 'link projection leaked after audience closed');

echo "Worship catalogue flatten contract passed.\n";
