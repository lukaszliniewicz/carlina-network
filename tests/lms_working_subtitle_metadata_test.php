<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');

$GLOBALS['lms_metadata_feature_enabled'] = true;

function get_option($key, $default = false) {
    return match ($key) {
        'iarf_lms_localization_migration_pending' => '0',
        'iarf_lms_db_version' => '1.11.1',
        'iarf_lms_localization_editor_enabled' => $GLOBALS['lms_metadata_feature_enabled'] ? '1' : '0',
        default => $default,
    };
}

final class WP_Error {
    public function __construct(public string $code, public string $message, public array $data = []) {}
}

function is_wp_error($value): bool { return $value instanceof WP_Error; }

function absint($value): int { return abs((int) $value); }

function sanitize_key($value): string {
    return strtolower((string) preg_replace('/[^a-z0-9_-]/i', '', (string) $value));
}

function sanitize_text_field($value): string {
    return trim(strip_tags((string) $value));
}

function wp_basename($path): string {
    return basename(str_replace('\\', '/', (string) $path));
}

function is_user_logged_in(): bool {
    return true;
}

function wp_create_nonce($action): string {
    return 'nonce-' . (string) $action;
}

function rest_url($path = ''): string {
    return 'https://network.example.test/wp-json/' . ltrim((string) $path, '/');
}

function add_query_arg($args, $url): string {
    return (string) $url . (false === strpos((string) $url, '?') ? '?' : '&') . http_build_query((array) $args);
}

function esc_url_raw($url): string {
    return (string) $url;
}

function rest_ensure_response($value) {
    return $value;
}

function get_current_user_id(): int {
    return 7;
}

function current_user_can($capability): bool {
    unset($capability);
    return false;
}

final class IARF_LMS_Access_Policy {
    public static bool $manager = true;
    public static array $calls = [];

    public static function can_manage($course, $user_id): bool {
        self::$calls[] = [(int) $course->id, (int) $user_id];
        return self::$manager;
    }
}

final class Free_Library_Database {
    public static ?self $instance = null;
    public static string $requested_table = '';

    public static function instance(): self {
        return self::$instance ?? (self::$instance = new self());
    }

    public function get_table_name($name): string {
        self::$requested_table = (string) $name;
        return 'wp_free_library_' . (string) $name;
    }
}

final class LMS_Working_Subtitle_Metadata_DB {
    public string $prefix = 'wp_';
    public array $prepare_arguments = [];
    public array $queries = [];
    public int $metadata_selects = 0;

    public function prepare(string $query, ...$arguments): string {
        $values = 1 === count($arguments) && is_array($arguments[0]) ? $arguments[0] : $arguments;
        $this->prepare_arguments[] = $values;
        $index = 0;
        return (string) preg_replace_callback('/%[dsi]/', static function (array $match) use ($values, &$index): string {
            $value = $values[$index++] ?? null;
            if ('%i' === $match[0]) return '`' . str_replace('`', '``', (string) $value) . '`';
            return '%d' === $match[0]
                ? (string) (int) $value
                : "'" . str_replace("'", "''", (string) $value) . "'";
        }, $query);
    }

    public function get_results(string $query, $output = null): array {
        unset($output);
        $this->queries[] = $query;
        if (false === strpos($query, 'SELECT id, original_filename FROM `wp_free_library_item_versions`')) {
            throw new RuntimeException('Unexpected database read in subtitle metadata test.');
        }
        $this->metadata_selects++;
        return [
            [ 'id' => 101, 'original_filename' => '/private/current/subtitles/source.vtt' ],
            [ 'id' => 102, 'original_filename' => 'translated\\alternate.vtt' ],
            [ 'id' => 104, 'original_filename' => '' ],
        ];
    }
}

final class LMS_Working_Subtitle_Metadata_Localization {
    public array $tracks = [];
    public array $calls = [];
    public array $writes = [];
    public $write_result = ['success' => true, 'content_revision' => 18];

    public function get_media_tracks($course_id, $include_working): array {
        $this->calls[] = [ (int) $course_id, (bool) $include_working ];
        return $this->tracks;
    }

    public function save_media_track($course_id, $track_id, $params) {
        $this->writes[] = ['save', $course_id, $track_id, $params];
        return $this->write_result;
    }

    public function delete_media_track($course_id, $track_id, $expected_revision) {
        $this->writes[] = ['delete', $course_id, $track_id, $expected_revision];
        return $this->write_result;
    }
}

final class LMS_Working_Subtitle_Metadata_Course {
    public array $calls = [];

    public function get_course_record($course_id): object {
        $this->calls[] = (int) $course_id;
        return (object) [ 'id' => (int) $course_id, 'content_revision' => 17 ];
    }
}

final class LMS_Working_Subtitle_Metadata_Publication {
    public array $snapshot = [];

    public function get_published_snapshot($course_id): array {
        unset($course_id);
        return $this->snapshot;
    }
}

final class LMS_Working_Subtitle_Metadata_Request implements ArrayAccess {
    private array $params;

    public function __construct(array $params) {
        $this->params = $params;
    }

    public function get_param($key) {
        return $this->params[$key] ?? null;
    }

    public function get_json_params(): array { return $this->params['json'] ?? []; }

    public function offsetExists($offset): bool {
        return array_key_exists($offset, $this->params);
    }

    #[\ReturnTypeWillChange]
    public function offsetGet($offset) {
        return $this->params[$offset] ?? null;
    }

    public function offsetSet($offset, $value): void {
        $this->params[$offset] = $value;
    }

    public function offsetUnset($offset): void {
        unset($this->params[$offset]);
    }
}

function lms_working_subtitle_metadata_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "LMS working subtitle metadata test failed: {$message}\n");
        exit(1);
    }
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

$db = new LMS_Working_Subtitle_Metadata_DB();
$GLOBALS['wpdb'] = $db;
$localization = new LMS_Working_Subtitle_Metadata_Localization();
$localization->tracks = [
    [
        'id' => 51,
        'course_id' => 73,
        'entity_type' => 'course',
        'entity_id' => 73,
        'role' => 'subtitle',
        'label' => 'Old subtitle label',
        'language_code' => 'es',
        'timeline_group' => 'original',
        'readiness_status' => 'ready',
        'is_default' => true,
        'sort_order' => 4,
        'announce_on_publish' => false,
        'sources' => [
            [ 'id' => 501, 'track_id' => 51, 'library_version_id' => '101', 'provider' => 'library', 'readiness_status' => 'ready', 'is_default' => true, 'provider_managed' => true ],
            [ 'id' => 502, 'track_id' => 51, 'library_version_id' => 101, 'provider' => 'library', 'readiness_status' => 'ready', 'is_default' => false, 'provider_managed' => false ],
            [ 'id' => 503, 'track_id' => 51, 'library_version_id' => 102, 'provider' => 'library', 'readiness_status' => 'ready', 'is_default' => false, 'provider_managed' => false ],
            [ 'id' => 504, 'track_id' => 51, 'library_version_id' => 103, 'provider' => 'library', 'readiness_status' => 'ready', 'is_default' => false, 'provider_managed' => false ],
            [ 'id' => 505, 'track_id' => 51, 'library_version_id' => 104, 'provider' => 'library', 'readiness_status' => 'ready', 'is_default' => false, 'provider_managed' => false ],
            [ 'id' => 506, 'track_id' => 51, 'library_version_id' => 0, 'provider' => 'library', 'readiness_status' => 'processing', 'is_default' => false, 'provider_managed' => false ],
        ],
    ],
    [
        'id' => 52,
        'course_id' => 73,
        'entity_type' => 'course',
        'entity_id' => 73,
        'role' => 'main',
        'label' => 'Main recording',
        'language_code' => 'en',
        'timeline_group' => 'original',
        'readiness_status' => 'ready',
        'is_default' => true,
        'sources' => [
            [ 'id' => 507, 'track_id' => 52, 'library_version_id' => 999, 'provider' => 'library', 'readiness_status' => 'ready', 'is_default' => true, 'provider_managed' => false ],
        ],
    ],
];

$reflection = new ReflectionClass(IARF_LMS_API_Controller::class);
$controller = $reflection->newInstanceWithoutConstructor();
$course = new LMS_Working_Subtitle_Metadata_Course();
$reflection->getProperty('course_service')->setValue($controller, $course);
$reflection->getProperty('localization_service')->setValue($controller, $localization);
$publication = new LMS_Working_Subtitle_Metadata_Publication();
$reflection->getProperty('publication_service')->setValue($controller, $publication);

$manager_response = $controller->get_media_tracks(new LMS_Working_Subtitle_Metadata_Request([ 'id' => 73 ]));
$manager_tracks = $manager_response['media_tracks'] ?? [];
$subtitle = $manager_tracks[0] ?? [];
$sources = $subtitle['sources'] ?? [];
lms_working_subtitle_metadata_assert([['wp_free_library_item_versions', 101, 102, 103, 104]] === $db->prepare_arguments, 'table and distinct positive subtitle IDs should be bound in one prepared query');
lms_working_subtitle_metadata_assert([73, 73] === $course->calls && [[73, 7]] === IARF_LMS_Access_Policy::$calls, 'manager reads should use one fresh access decision and one response revision read');
$manager_read_work = ['course_record_reads' => count($course->calls), 'permission_decisions' => count(IARF_LMS_Access_Policy::$calls)];
lms_working_subtitle_metadata_assert(1 === $db->metadata_selects && 1 === count($db->queries), 'working subtitle metadata should use exactly one SELECT');
lms_working_subtitle_metadata_assert('item_versions' === Free_Library_Database::$requested_table, 'the Library database table resolver was not used');
lms_working_subtitle_metadata_assert(false === strpos($db->queries[0], '999'), 'non-subtitle source IDs must not enter the metadata query');
lms_working_subtitle_metadata_assert('Old subtitle label' === ($subtitle['label'] ?? ''), 'working track label must remain unchanged');
lms_working_subtitle_metadata_assert(true === ($subtitle['is_default'] ?? false), 'working track default must remain unchanged');
lms_working_subtitle_metadata_assert(17 === ($manager_response['content_revision'] ?? 0), 'content_revision must remain unchanged');
lms_working_subtitle_metadata_assert('source.vtt' === ($sources[0]['name'] ?? ''), 'metadata name should be the current basename, not the stale track label');
lms_working_subtitle_metadata_assert('source.vtt' === ($sources[1]['name'] ?? ''), 'aliases of one version should share its exact current name');
lms_working_subtitle_metadata_assert('alternate.vtt' === ($sources[2]['name'] ?? ''), 'each alias should use its own version metadata');
lms_working_subtitle_metadata_assert(!isset($sources[3]['name']) && !isset($sources[4]['name']), 'missing and empty filenames must not invent metadata');
lms_working_subtitle_metadata_assert(!isset($sources[5]['name']), 'a non-positive version must not receive metadata');

$delivery_url = $sources[0]['source_url'] ?? '';
$delivery_parts = parse_url($delivery_url);
$delivery_query = [];
parse_str((string) ($delivery_parts['query'] ?? ''), $delivery_query);
lms_working_subtitle_metadata_assert(73 === (int) ($delivery_query['lms_course_id'] ?? 0), 'working delivery URL must stay scoped to its LMS course');
lms_working_subtitle_metadata_assert('nonce-wp_rest' === ($delivery_query['_wpnonce'] ?? ''), 'working delivery URL should retain the current REST nonce behavior');
lms_working_subtitle_metadata_assert(51 === (int) ($sources[0]['track_id'] ?? 0) && true === ($sources[0]['provider_managed'] ?? false), 'existing source fields must be preserved');

IARF_LMS_Access_Policy::$manager = false;
$publication->snapshot = [
    'course' => [ 'content_revision' => 19 ],
    'media_tracks' => [
        [
            'role' => 'subtitle',
            'label' => 'Published subtitle',
            'sources' => [
                [ 'provider' => 'library', 'library_version_id' => 101, 'readiness_status' => 'ready', 'is_default' => true, 'name' => 'working-name-must-not-leak' ],
            ],
        ],
    ],
];
$public_response = $controller->get_media_tracks(new LMS_Working_Subtitle_Metadata_Request([ 'id' => 73 ]));
$public_source = $public_response['media_tracks'][0]['sources'][0] ?? [];
lms_working_subtitle_metadata_assert(1 === $db->metadata_selects, 'public reads must not perform the working metadata SELECT');
lms_working_subtitle_metadata_assert(!isset($public_source['name']), 'public reads must not expose current working subtitle names');
lms_working_subtitle_metadata_assert(19 === ($public_response['content_revision'] ?? 0), 'public content_revision should come from the published snapshot');

// The REST facade forwards the complete payload/revision and preserves service errors.
// Permission is the canonical route callback, tested by the route/policy suites.
$payload = ['expected_revision' => 17, 'role' => 'subtitle', 'sources' => [['library_version_id' => 101]], 'announce_on_publish' => false];
$write_request = new LMS_Working_Subtitle_Metadata_Request(['id' => '73', 'track_id' => '51', 'expected_revision' => '17', 'json' => $payload]);
lms_working_subtitle_metadata_assert($localization->write_result === $controller->save_media_track($write_request), 'save acknowledgement changed');
lms_working_subtitle_metadata_assert($localization->write_result === $controller->delete_media_track($write_request), 'delete acknowledgement changed');
lms_working_subtitle_metadata_assert([
    ['save', 73, 51, $payload],
    ['delete', 73, 51, '17'],
] === $localization->writes, 'write identity, payload or expected revision changed');
$conflict = new WP_Error('revision_conflict', 'Draft changed.', ['status' => 409, 'current_revision' => 20]);
$localization->write_result = $conflict;
lms_working_subtitle_metadata_assert($conflict === $controller->save_media_track($write_request), 'save conflict must propagate unchanged');
lms_working_subtitle_metadata_assert($conflict === $controller->delete_media_track($write_request), 'delete conflict must propagate unchanged');
$writes_before_disabled = $localization->writes;
$GLOBALS['lms_metadata_feature_enabled'] = false;
foreach (['save_media_track', 'delete_media_track'] as $method) {
    $disabled = $controller->$method($write_request);
    lms_working_subtitle_metadata_assert(is_wp_error($disabled) && 'lms_feature_disabled' === $disabled->code && 503 === $disabled->data['status'], 'disabled write must retain its feature error');
}
lms_working_subtitle_metadata_assert($writes_before_disabled === $localization->writes, 'disabled writes reached persistence');

echo "LMS working subtitle metadata test passed.\n";
