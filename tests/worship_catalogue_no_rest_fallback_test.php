<?php
/**
 * The worship directory has no REST fallback. When the worship source answers the
 * audience check but has no catalogue to give, the directory reports 503 and
 * sends no request.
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
        public function get_error_data() { return $this->data; }
    }
}
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing) { return $thing instanceof WP_Error; }
}
if (!function_exists('__')) {
    function __($text, $domain = null) { return $text; }
}
if (!function_exists('add_action')) {
    function add_action(...$args) { return null; }
}
if (!function_exists('apply_filters')) {
    function apply_filters($hook, $value, ...$args) { return 'iarf_cal_worship_source' === $hook ? ($GLOBALS['worship_source'] ?? $value) : $value; }
}
if (!function_exists('get_current_user_id')) {
    function get_current_user_id() { return 0; }
}
if (!function_exists('rest_authorization_required_code')) {
    function rest_authorization_required_code() { return 401; }
}

// Any request the directory sends would reach these stubs and be recorded.
$GLOBALS['worship_rest_requests'] = array();
function rest_url($path = '') { return 'https://example.test/wp-json/' . ltrim((string) $path, '/'); }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
function wp_remote_get($url, $args = array()) {
    $GLOBALS['worship_rest_requests'][] = (string) $url;
    return array('response' => array('code' => 200), 'body' => '{"groups":[],"total_pages":1}');
}
function wp_remote_retrieve_response_code($response) { return $response['response']['code']; }
function wp_remote_retrieve_body($response) { return $response['body']; }

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-catalogue.php';
require_once __DIR__ . '/fixtures/worship_source_stand_in.php';

// The source lets the viewer in, and its catalogue is an error. Its address is known, so a request could be sent.
$GLOBALS['worship_source'] = new Worship_Source_Stand_In(array(
    'catalogue'     => new WP_Error('stand_in_unavailable', 'The catalogue is unavailable.'),
    'catalogue_url' => 'https://example.test/wp-json/stand-in/v1/worship',
));

function worship_no_fallback_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Worship catalogue fallback contract failed: {$message}\n");
        exit(1);
    }
}

IARF_Cal_Worship_Catalogue::reset_request_cache();
$result = IARF_Cal_Worship_Catalogue::fetch();

worship_no_fallback_assert(is_wp_error($result), 'the directory must report an error when the catalogue function is absent');
worship_no_fallback_assert(503 === ($result->get_error_data()['status'] ?? null), 'the error must be a 503');
worship_no_fallback_assert(array() === $GLOBALS['worship_rest_requests'], 'the directory must not request the REST API for its catalogue');

echo "Worship catalogue has no REST fallback.\n";
