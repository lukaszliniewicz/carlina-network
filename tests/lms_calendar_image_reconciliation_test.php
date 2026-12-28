<?php
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'WP_CLI' ) ) define( 'WP_CLI', true );

function calendar_image_reconciliation_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Calendar image reconciliation test failed: {$message}\n" );
        exit( 1 );
    }
}

function calendar_image_reconciliation_assert_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        fwrite( STDERR, "Calendar image reconciliation test failed: {$message}\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) . "\n" );
        exit( 1 );
    }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function wp_json_encode( $value, $flags = 0, $depth = 512 ) {
    return json_encode( $value, $flags, $depth );
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
    $GLOBALS['calendar_image_reconciliation_hooks'][] = [ $hook, $callback, $priority, $accepted_args ];
}

function update_option( $key, $value, $autoload = null ): bool {
    $GLOBALS['calendar_image_reconciliation_options'][ (string) $key ] = [ 'value' => $value, 'autoload' => $autoload ];
    return true;
}

function current_user_can( $capability ): bool {
    return 'manage_options' === $capability && ! empty( $GLOBALS['calendar_image_reconciliation_can_manage'] );
}

function iarf_cal_bump_public_cache_version() {
    $GLOBALS['calendar_image_reconciliation_cache_bumps']++;
}

final class WP_Error {
    private $code;
    private $message;

    public function __construct( $code = '', $message = '' ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
    }

    public function get_error_code(): string {
        return $this->code;
    }

    public function get_error_message(): string {
        return $this->message;
    }
}

final class WP_CLI {
    public static $commands = [];
    public static $lines = [];

    public static function add_command( $name, $callable ): void {
        self::$commands[ (string) $name ] = $callable;
    }

    public static function line( $line ): void {
        self::$lines[] = (string) $line;
    }

    public static function error( $message ): void {
        throw new RuntimeException( (string) $message );
    }
}

/** Small protocol fake for the exact prepared SQL used by the service. */
final class Calendar_Image_Reconciliation_Test_Wpdb {
    public $prefix = 'wp_';
    public $last_error = '';
    public $course = [];
    public $revision = [];
    public $events = [];
    public $prepared = [];
    public $queries = [];
    public $update_count = 0;
    public $fail_update = false;
    public $fail_update_at = 0;
    public $before_update = null;
    private $sequence = 0;

    public function prepare( $query, ...$arguments ): string {
        if ( 1 === count( $arguments ) && is_array( $arguments[0] ) ) $arguments = $arguments[0];
        $token = 'calendar_image_statement_' . ++$this->sequence;
        $this->prepared[ $token ] = [ 'query' => (string) $query, 'arguments' => $arguments ];
        return $token;
    }

    public function get_row( $statement, $output = null ) {
        $this->last_error = '';
        $prepared = $this->statement( $statement );
        $this->queries[] = [ 'method' => 'get_row', 'query' => $prepared['query'], 'arguments' => $prepared['arguments'] ];
        if ( false !== strpos( $prepared['query'], 'r.payload' ) ) {
            $arguments = $prepared['arguments'];
            $course_id = (int) ( $arguments[2] ?? 0 );
            $revision_id = (int) ( $arguments[3] ?? 0 );
            if ( $course_id !== (int) ( $this->course['id'] ?? 0 )
                || 'published' !== (string) ( $this->course['status'] ?? '' )
                || $revision_id !== (int) ( $this->course['published_revision_id'] ?? 0 )
                || $revision_id !== (int) ( $this->revision['id'] ?? 0 )
                || $course_id !== (int) ( $this->revision['course_id'] ?? 0 )
                || 'published' !== (string) ( $this->revision['revision_state'] ?? '' )
            ) {
                return null;
            }
            return [
                'course_id' => $this->course['id'],
                'status' => $this->course['status'],
                'published_revision_id' => $this->course['published_revision_id'],
                'revision_id' => $this->revision['id'],
                'revision_course_id' => $this->revision['course_id'],
                'revision_state' => $this->revision['revision_state'],
                'payload' => $this->revision['payload'],
                'checksum' => $this->revision['checksum'],
            ];
        }
        if ( false !== strpos( $prepared['query'], 'SELECT c.status' ) ) {
            $course_id = (int) ( $prepared['arguments'][2] ?? 0 );
            if ( $course_id !== (int) ( $this->course['id'] ?? 0 ) ) return null;
            return [
                'status' => $this->course['status'] ?? '',
                'published_revision_id' => $this->course['published_revision_id'] ?? 0,
                'revision_state' => $this->revision['revision_state'] ?? null,
            ];
        }
        return null;
    }

    public function query( $statement ) {
        $this->last_error = '';
        $prepared = $this->statement( $statement );
        $this->queries[] = [ 'method' => 'query', 'query' => $prepared['query'], 'arguments' => $prepared['arguments'] ];
        if ( ! preg_match( '/^UPDATE %i AS e\s+INNER JOIN %i AS root_guard/i', $prepared['query'] ) ) {
            $this->last_error = 'unexpected SQL statement';
            return false;
        }
        $this->update_count++;
        $this->assert_update_contract( $prepared );
        if ( is_callable( $this->before_update ) ) {
            $callback = $this->before_update;
            $this->before_update = null;
            $callback( $this );
        }
        if ( $this->fail_update || $this->fail_update_at === $this->update_count ) {
            $this->last_error = 'private simulated SQL diagnostic';
            return false;
        }

        $arguments = $prepared['arguments'];
        $root_id = (int) $arguments[2];
        $course_id = (int) $arguments[4];
        $image_id = (int) $arguments[6];
        $image_url = (string) $arguments[7];
        $revision_id = (int) $arguments[8];
        $source_type = (string) $arguments[9];
        $source_id = (int) $arguments[10];
        $source_sub_id = (int) $arguments[11];
        $source_revision = (string) $arguments[12];
        $root_recurrence_id = (string) $arguments[13];
        $old_image_id_is_null = false !== strpos( $prepared['query'], 'root_guard.image_id IS NULL' );
        $old_image_id = $old_image_id_is_null ? null : (int) $arguments[14];
        $old_image_url_index = $old_image_id_is_null ? 14 : 15;
        $event_tuple_index = $old_image_url_index + 1;
        $old_image_url = (string) $arguments[ $old_image_url_index ];
        $event_source_type = (string) $arguments[ $event_tuple_index ];
        $event_source_id = (int) $arguments[ $event_tuple_index + 1 ];
        $event_source_sub_id = (int) $arguments[ $event_tuple_index + 2 ];
        $event_source_revision = (string) $arguments[ $event_tuple_index + 3 ];
        $recurrence_child_scope = isset( $arguments[ $event_tuple_index + 4 ] ) ? (string) $arguments[ $event_tuple_index + 4 ] : '';
        $recurrence_series_scope = isset( $arguments[ $event_tuple_index + 5 ] ) ? (string) $arguments[ $event_tuple_index + 5 ] : '';

        $root_image_id_matches = $old_image_id_is_null
            ? array_key_exists( 'image_id', (array) ( $this->events[ (int) $arguments[2] ] ?? [] ) ) && null === ( $this->events[ (int) $arguments[2] ]['image_id'] ?? null )
            : (int) ( $this->events[ (int) $arguments[2] ]['image_id'] ?? 0 ) === $old_image_id;
        $root_image_url_matches = null === ( $this->events[ (int) $arguments[2] ]['image_url'] ?? null )
            ? '' === $old_image_url
            : (string) ( $this->events[ (int) $arguments[2] ]['image_url'] ?? '' ) === $old_image_url;

        $root = $this->events[ $root_id ] ?? null;
        if ( 'published' !== (string) ( $this->course['status'] ?? '' )
            || (int) ( $this->course['id'] ?? 0 ) !== $course_id
            || (int) ( $this->course['published_revision_id'] ?? 0 ) !== $revision_id
            || (int) ( $this->revision['id'] ?? 0 ) !== $revision_id
            || 'published' !== (string) ( $this->revision['revision_state'] ?? '' )
            || ! is_array( $root )
            || (string) ( $root['source_type'] ?? '' ) !== $source_type
            || (int) ( $root['source_id'] ?? 0 ) !== $source_id
            || (int) ( $root['source_sub_id'] ?? 0 ) !== $source_sub_id
            || (string) ( $root['source_revision'] ?? '' ) !== $source_revision
            || (string) ( $root['recurrence_id'] ?? '' ) !== $root_recurrence_id
            || ! $root_image_id_matches
            || ! $root_image_url_matches
            || $source_type !== $event_source_type
            || $source_id !== $event_source_id
            || $source_sub_id !== $event_source_sub_id
            || $source_revision !== $event_source_revision
            || $recurrence_child_scope !== $root_recurrence_id
            || $recurrence_series_scope !== $root_recurrence_id
            || ! preg_match( '/e\.source_type = %s AND e\.source_id = %d AND e\.source_sub_id = %d\s+AND e\.source_revision = %s/i', $prepared['query'] )
            || ( ! preg_match( '/root_guard\.image_id = %d AND root_guard\.image_url = %s/i', $prepared['query'] )
                && ! preg_match( '/root_guard\.image_id IS NULL AND root_guard\.image_url = %s/i', $prepared['query'] ) )
            || ! preg_match( '/root_guard\.recurrence_id = %s/i', $prepared['query'] )
            || ! preg_match( '/e\.recurrence_id = %s/i', $prepared['query'] )
        ) {
            return 0;
        }

        $changed = 0;
        foreach ( $this->events as $id => &$event ) {
            $in_scope = ( (int) $id === $root_id )
                || ( (int) ( $event['parent_id'] ?? 0 ) === $root_id && '' !== $recurrence_child_scope && (string) ( $event['recurrence_id'] ?? '' ) === $recurrence_child_scope )
                || ( '' !== $recurrence_series_scope && (string) ( $event['recurrence_id'] ?? '' ) === $recurrence_series_scope );
            if ( ! $in_scope
                || (string) ( $event['source_type'] ?? '' ) !== $source_type
                || (int) ( $event['source_id'] ?? 0 ) !== $source_id
                || (int) ( $event['source_sub_id'] ?? 0 ) !== $source_sub_id
                || (string) ( $event['source_revision'] ?? '' ) !== $source_revision
            ) {
                continue;
            }
            $event_image_id_differs = null === ( $event['image_id'] ?? null )
                ? array_key_exists( 'image_id', $event )
                : (int) ( $event['image_id'] ?? 0 ) !== $image_id;
            $event_image_url_differs = null === ( $event['image_url'] ?? null )
                ? array_key_exists( 'image_url', $event ) && '' !== $image_url
                : (string) ( $event['image_url'] ?? '' ) !== $image_url;
            if ( $event_image_id_differs || $event_image_url_differs ) {
                $event['image_id'] = $image_id;
                $event['image_url'] = $image_url;
                $changed++;
            }
        }
        unset( $event );
        return $changed;
    }

    private function statement( $statement ): array {
        if ( ! is_string( $statement ) || ! isset( $this->prepared[ $statement ] ) ) {
            throw new RuntimeException( 'Unknown prepared statement.' );
        }
        return $this->prepared[ $statement ];
    }

    private function assert_update_contract( array $prepared ): void {
        $query = $prepared['query'];
        calendar_image_reconciliation_assert(
            1 === preg_match( '/SET\s+e\.image_id = %d,\s*e\.image_url = %s/i', $query ),
            'The update must set only image_id and image_url.'
        );
        calendar_image_reconciliation_assert(
            false !== strpos( $query, "c.status = 'published' AND c.published_revision_id = %d AND r.revision_state = 'published'" ),
            'The SQL update lacks the current published revision fence.'
        );
        calendar_image_reconciliation_assert( false !== strpos( $query, 'root_guard.source_type = %s AND root_guard.source_id = %d AND root_guard.source_sub_id = %d' ), 'The root update guard lacks the bound source tuple.' );
        calendar_image_reconciliation_assert( false !== strpos( $query, 'root_guard.source_revision = %s' ), 'The root update guard lacks the captured source revision.' );
        calendar_image_reconciliation_assert( false !== strpos( $query, 'root_guard.image_id = %d AND root_guard.image_url = %s' ) || false !== strpos( $query, 'root_guard.image_id IS NULL AND root_guard.image_url = %s' ), 'The root update guard lacks its prior image values.' );
        calendar_image_reconciliation_assert( false !== strpos( $query, 'e.source_type = %s AND e.source_id = %d AND e.source_sub_id = %d' ), 'Target rows lack the exact bound source tuple.' );
        calendar_image_reconciliation_assert( false !== strpos( $query, 'e.source_revision = %s' ), 'Target rows lack the captured source revision.' );
        calendar_image_reconciliation_assert( false !== strpos( $query, 'e.id = root_guard.id OR (e.parent_id = root_guard.id AND e.recurrence_id = %s) OR e.recurrence_id = %s' ), 'Target scope does not cover only the root, matching children, and exact recurrence.' );
        calendar_image_reconciliation_assert_same( 'wp_iarf_cal_events', $prepared['arguments'][0], 'The event table identifier was not prepared.' );
        calendar_image_reconciliation_assert_same( 'wp_iarf_cal_events', $prepared['arguments'][1], 'The root guard table identifier was not prepared.' );
        calendar_image_reconciliation_assert_same( 'wp_iarf_lms_courses', $prepared['arguments'][3], 'The LMS course table identifier was not prepared.' );
        calendar_image_reconciliation_assert_same( 'wp_iarf_lms_course_revisions', $prepared['arguments'][5], 'The revision table identifier was not prepared.' );
    }
}

final class IARF_Cal_Database {
    public static $reads = [];
    public static $generic_updates = 0;

    public static function get_event( $event_id ) {
        $event_id = (int) $event_id;
        self::$reads[] = $event_id;
        $row = $GLOBALS['wpdb']->events[ $event_id ] ?? null;
        return is_array( $row ) ? (object) $row : null;
    }

    public static function update_event( $event_id, $data ) {
        self::$generic_updates++;
        return true;
    }
}

final class IARF_LMS_Published_Calendar_Image_Service {
    public static $projections = [];
    public static $calls = [];

    public static function resolve_bound_event( $event ) {
        $event_id = (int) ( $event->id ?? 0 );
        self::$calls[] = $event_id;
        return self::$projections[ $event_id ] ?? null;
    }
}

final class IARF_LMS_Zoom_Service {
    public static $calls = 0;
}

final class IARF_Events_Service {
    public static $dispatch_calls = 0;
}

function calendar_image_reconciliation_event( array $overrides = [] ): array {
    return array_merge(
        [
            'id' => 2001,
            'parent_id' => 0,
            'event_type' => 'parent',
            'title' => 'Published LMS session',
            'status' => 'approved',
            'start_date' => '2026-10-20 09:00:00',
            'source_type' => 'iarf_lms',
            'source_id' => 501,
            'source_sub_id' => 1001,
            'source_revision' => 'calendar-source-revision-1',
            'recurrence_id' => 'rec-series-1',
            'image_id' => 41,
            'image_url' => 'https://example.test/old-calendar-cover.jpg',
            'registration_link' => 'https://example.test/register',
            'online_link' => 'https://example.test/meeting',
            'zoom_meeting_id' => 'zoom-private-id',
            'occurrence_id' => 'occurrence-root',
            'occurrence_ids' => [ 2001, 2002, 2003 ],
            'rsvps' => [ 11, 12 ],
            'notifications' => [ 'already-sent' ],
        ],
        $overrides
    );
}

function calendar_image_reconciliation_fixture( array $projection, array $options = [] ): Calendar_Image_Reconciliation_Test_Wpdb {
    $syllabus = [
        [ 'id' => 1001, 'parent_id' => 0, 'publish_to_calendar' => true, 'calendar_event_id' => 2001, 'image_attachment_id' => 9001 ],
        [ 'id' => 1002, 'parent_id' => 1001, 'publish_to_calendar' => true, 'calendar_event_id' => 2002, 'image_attachment_id' => 9002 ],
        [ 'id' => 1003, 'parent_id' => 0, 'publish_to_calendar' => false, 'calendar_event_id' => 2007, 'image_attachment_id' => 9003 ],
    ];
    if ( isset( $options['syllabus'] ) && is_array( $options['syllabus'] ) ) $syllabus = $options['syllabus'];
    $snapshot = [ 'course' => [ 'id' => 501, 'title' => 'Course title' ], 'syllabus' => $syllabus ];
    $payload = (string) json_encode( $snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

    $wpdb = new Calendar_Image_Reconciliation_Test_Wpdb();
    $wpdb->course = [ 'id' => 501, 'status' => 'published', 'published_revision_id' => 7001 ];
    $wpdb->revision = [
        'id' => 7001,
        'course_id' => 501,
        'revision_state' => 'published',
        'payload' => $payload,
        'checksum' => hash( 'sha256', $payload ),
    ];
    $wpdb->events = [
        2001 => calendar_image_reconciliation_event(),
        2002 => calendar_image_reconciliation_event( [ 'id' => 2002, 'parent_id' => 2001, 'event_type' => 'session', 'occurrence_id' => 'occurrence-child' ] ),
        2003 => calendar_image_reconciliation_event( [ 'id' => 2003, 'parent_id' => 0, 'event_type' => 'single', 'occurrence_id' => 'occurrence-recurring-sibling' ] ),
        2004 => calendar_image_reconciliation_event( [ 'id' => 2004, 'parent_id' => 2001, 'source_revision' => 'old-source-revision', 'occurrence_id' => 'old-child' ] ),
        2005 => calendar_image_reconciliation_event( [ 'id' => 2005, 'parent_id' => 0, 'source_sub_id' => 1999, 'occurrence_id' => 'different-source-item' ] ),
        2006 => calendar_image_reconciliation_event( [ 'id' => 2006, 'parent_id' => 0, 'recurrence_id' => 'other-recurrence', 'occurrence_id' => 'different-recurrence' ] ),
        2007 => calendar_image_reconciliation_event( [ 'id' => 2007, 'parent_id' => 0, 'source_sub_id' => 1003, 'occurrence_id' => 'unpublished-item' ] ),
    ];

    $GLOBALS['wpdb'] = $wpdb;
    $GLOBALS['calendar_image_reconciliation_hooks'] = [];
    $GLOBALS['calendar_image_reconciliation_options'] = [];
    $GLOBALS['calendar_image_reconciliation_cache_bumps'] = 0;
    $GLOBALS['calendar_image_reconciliation_can_manage'] = false;
    IARF_Cal_Database::$reads = [];
    IARF_Cal_Database::$generic_updates = 0;
    IARF_LMS_Published_Calendar_Image_Service::$calls = [];
    IARF_LMS_Published_Calendar_Image_Service::$projections = [ 2001 => $projection ];
    WP_CLI::$commands = [];
    WP_CLI::$lines = [];
    return $wpdb;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-calendar-image-reconciliation-service.php';

// Boot is idempotent and registers the exact post-publication hook and scoped CLI command.
IARF_LMS_Calendar_Image_Reconciliation_Service::boot();
IARF_LMS_Calendar_Image_Reconciliation_Service::boot();
calendar_image_reconciliation_assert_same( 1, count( $GLOBALS['calendar_image_reconciliation_hooks'] ), 'boot registered the publication hook more than once.' );
calendar_image_reconciliation_assert_same( [ 'iarf_lms_course_revision_published', [ 'IARF_LMS_Calendar_Image_Reconciliation_Service', 'handle_published' ], 20, 2 ], $GLOBALS['calendar_image_reconciliation_hooks'][0], 'The publication hook contract changed.' );
calendar_image_reconciliation_assert( isset( WP_CLI::$commands['iarf-lms calendar-images'] ), 'boot did not register the scoped CLI command.' );

// Native attachments propagate by ID and clear a stale Calendar URL across the exact bound series.
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 901, 'image_url' => 'https://example.test/native.jpg' ] );
$before_events = $wpdb->events;
$result = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
calendar_image_reconciliation_assert( is_array( $result ), 'native image reconciliation returned an error.' );
calendar_image_reconciliation_assert_same( [ 1, 1, 0 ], [ $result['planned'], $result['updated'], $result['skipped'] ], 'native image receipt counts are incorrect.' );
calendar_image_reconciliation_assert_same( 3, $result['items'][0]['rows_updated'], 'the root, child session, and same-recurrence occurrence should be updated.' );
foreach ( [ 2001, 2002, 2003 ] as $event_id ) {
    calendar_image_reconciliation_assert_same( 901, $wpdb->events[ $event_id ]['image_id'], 'native attachment ID did not propagate to the series.' );
    calendar_image_reconciliation_assert_same( '', $wpdb->events[ $event_id ]['image_url'], 'native attachment URL was not cleared.' );
}
foreach ( [ 2004, 2005, 2006, 2007 ] as $event_id ) {
    calendar_image_reconciliation_assert_same( $before_events[ $event_id ], $wpdb->events[ $event_id ], 'an unrelated, historical, or differently-revisioned Calendar row changed.' );
}
foreach ( [ 2001, 2002, 2003 ] as $event_id ) {
    $after = $wpdb->events[ $event_id ];
    unset( $after['image_id'], $after['image_url'] );
    $before = $before_events[ $event_id ];
    unset( $before['image_id'], $before['image_url'] );
    calendar_image_reconciliation_assert_same( $before, $after, 'a non-image event field, occurrence ID, RSVP, or notification changed.' );
}
calendar_image_reconciliation_assert_same( 1, $wpdb->update_count, 'the bound series used more than one SQL update.' );
calendar_image_reconciliation_assert_same( 1, $GLOBALS['calendar_image_reconciliation_cache_bumps'], 'an actual image update did not bump public Calendar cache once.' );
calendar_image_reconciliation_assert_same( 0, IARF_Cal_Database::$generic_updates, 'the generic Calendar update path was invoked.' );
calendar_image_reconciliation_assert_same( 0, IARF_Events_Service::$dispatch_calls, 'Calendar REST/provider dispatch was invoked.' );
calendar_image_reconciliation_assert_same( 0, IARF_LMS_Zoom_Service::$calls, 'Zoom was invoked.' );
calendar_image_reconciliation_assert_same( [ 2001 ], IARF_LMS_Published_Calendar_Image_Service::$calls, 'the resolver received something other than the one bound root event.' );

// A second-series SQL failure still invalidates the cache after the first committed image change.
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 901, 'image_url' => 'https://example.test/native.jpg' ] );
$snapshot = json_decode( $wpdb->revision['payload'], true );
$snapshot['syllabus'][] = [ 'id' => 1101, 'parent_id' => 0, 'publish_to_calendar' => true, 'calendar_event_id' => 2011, 'image_attachment_id' => 9011 ];
$wpdb->revision['payload'] = (string) json_encode( $snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
$wpdb->revision['checksum'] = hash( 'sha256', $wpdb->revision['payload'] );
$wpdb->events[2011] = calendar_image_reconciliation_event( [ 'id' => 2011, 'source_sub_id' => 1101, 'recurrence_id' => 'rec-series-2', 'image_id' => 51 ] );
IARF_LMS_Published_Calendar_Image_Service::$projections[2011] = [ 'image_id' => 902, 'image_url' => 'https://example.test/second-native.jpg' ];
$wpdb->fail_update_at = 2;
$partial_failure = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
calendar_image_reconciliation_assert( is_wp_error( $partial_failure ), 'a later series SQL failure was not returned.' );
calendar_image_reconciliation_assert_same( 901, $wpdb->events[2001]['image_id'], 'the first series image change did not commit before the later failure.' );
calendar_image_reconciliation_assert_same( 51, $wpdb->events[2011]['image_id'], 'the failing second series was changed.' );
calendar_image_reconciliation_assert_same( 1, $GLOBALS['calendar_image_reconciliation_cache_bumps'], 'a partial successful write failed to bump public cache.' );

// Managed projections keep only their canonical anonymous URL and clear a stale attachment ID.
$public_managed_url = 'https://example.test/wp-json/iarf/v1/assets/ab12/large?policy=3&v=7&hash=' . str_repeat( 'a', 64 );
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 0, 'image_url' => $public_managed_url ] );
$wpdb->events[2001]['image_id'] = 77;
$managed = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
calendar_image_reconciliation_assert( is_array( $managed ) && $managed['success'], 'managed image reconciliation did not succeed.' );
calendar_image_reconciliation_assert_same( 0, $wpdb->events[2001]['image_id'], 'managed media retained an obsolete attachment ID.' );
calendar_image_reconciliation_assert_same( $public_managed_url, $wpdb->events[2001]['image_url'], 'managed canonical anonymous URL was not persisted.' );

foreach ( [ '&viewer=12&signature=private', '&token=secret', '&expires=123', '&v[]=7' ] as $private_query ) {
    $wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 0, 'image_url' => $public_managed_url . $private_query ] );
    $private = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
    calendar_image_reconciliation_assert( is_array( $private ) && ! $private['success'], 'A viewer-bound or malformed public URL was accepted.' );
    calendar_image_reconciliation_assert_same( 0, $wpdb->update_count, 'A rejected URL caused a Calendar write.' );
}

// A snapshot with no usable cover clears both Calendar image fields.
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 0, 'image_url' => '' ] );
$default = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
calendar_image_reconciliation_assert( is_array( $default ) && $default['success'], 'missing-cover reconciliation did not succeed.' );
calendar_image_reconciliation_assert_same( [ 0, '' ], [ $wpdb->events[2001]['image_id'], $wpdb->events[2001]['image_url'] ], 'missing cover did not clear both Calendar image fields.' );

// Nullable legacy image IDs are guarded as NULL and normalized to zero.
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 0, 'image_url' => '' ] );
$wpdb->events[2001]['image_id'] = null;
$nullable_image_id = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
calendar_image_reconciliation_assert( is_array( $nullable_image_id ) && $nullable_image_id['success'], 'nullable Calendar image_id was not reconciled: ' . var_export( $nullable_image_id, true ) );
calendar_image_reconciliation_assert_same( 0, $wpdb->events[2001]['image_id'], 'nullable Calendar image_id was not normalized to zero.' );

// Dry run produces a plan without issuing any update statement.
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 901, 'image_url' => 'https://example.test/native.jpg' ] );
$dry_run = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001 );
calendar_image_reconciliation_assert( is_array( $dry_run ) && $dry_run['dry_run'], 'default reconciliation was not marked dry-run.' );
calendar_image_reconciliation_assert_same( 1, $dry_run['planned'], 'dry-run did not report its one bound image operation.' );
calendar_image_reconciliation_assert_same( 0, $wpdb->update_count, 'dry-run issued an update.' );
calendar_image_reconciliation_assert_same( 0, $GLOBALS['calendar_image_reconciliation_cache_bumps'], 'dry-run bumped the public cache.' );

// A missing or wrong-tuple historical binding is skipped; the service never searches for a replacement event.
$historic_syllabus = [
    [ 'id' => 1001, 'parent_id' => 0, 'publish_to_calendar' => true, 'calendar_event_id' => 2999, 'image_attachment_id' => 9001 ],
    [ 'id' => 1002, 'parent_id' => 0, 'publish_to_calendar' => true, 'calendar_event_id' => 2001, 'image_attachment_id' => 9002 ],
    [ 'id' => 1003, 'parent_id' => 0, 'publish_to_calendar' => true, 'calendar_event_id' => 0, 'image_attachment_id' => 9003 ],
];
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 901, 'image_url' => 'https://example.test/native.jpg' ], [ 'syllabus' => $historic_syllabus ] );
$wpdb->events[2001]['source_sub_id'] = 1777;
$historical_before = $wpdb->events;
$historical = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
calendar_image_reconciliation_assert_same( [ 2999, 2001 ], IARF_Cal_Database::$reads, 'event lookup did not follow only explicit snapshot event IDs.' );
calendar_image_reconciliation_assert_same( 0, $wpdb->update_count, 'an unbound historical row was reconciled.' );
calendar_image_reconciliation_assert_same( [ $historical_before[2001], $historical_before[2004] ], [ $wpdb->events[2001], $wpdb->events[2004] ], 'a mismatched or historical Calendar row changed.' );
calendar_image_reconciliation_assert_same( [ 0, 2 ], [ $historical['planned'], $historical['skipped'] ], 'unbound rows did not produce an observable skip.' );

// Pointer movement between snapshot read and update fails the SQL fence and reports a conflict.
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 901, 'image_url' => 'https://example.test/native.jpg' ] );
$wpdb->before_update = static function ( $database ): void { $database->course['published_revision_id'] = 7002; };
$pointer_race = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
calendar_image_reconciliation_assert_same( 'published_revision_changed', $pointer_race['items'][0]['reason'], 'a published pointer race was reported as success.' );
calendar_image_reconciliation_assert_same( [ 41, 'https://example.test/old-calendar-cover.jpg' ], [ $wpdb->events[2001]['image_id'], $wpdb->events[2001]['image_url'] ], 'a stale publication image update escaped its pointer fence.' );

// A Calendar source-revision race fails both the root and per-row source fences.
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 901, 'image_url' => 'https://example.test/native.jpg' ] );
$wpdb->before_update = static function ( $database ): void { $database->events[2001]['source_revision'] = 'calendar-source-revision-2'; };
$source_race = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
calendar_image_reconciliation_assert_same( 'source_revision_changed', $source_race['items'][0]['reason'], 'a Calendar source-revision race was reported as success.' );
calendar_image_reconciliation_assert_same( 41, $wpdb->events[2001]['image_id'], 'a source-revision race overwrote the Calendar image.' );

// A concurrent Calendar image edit is guarded by the root's pre-read image values.
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 901, 'image_url' => 'https://example.test/native.jpg' ] );
$wpdb->before_update = static function ( $database ): void {
    $database->events[2001]['image_id'] = 88;
    $database->events[2001]['image_url'] = 'https://example.test/concurrent-cover.jpg';
};
$image_race = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
calendar_image_reconciliation_assert_same( 'root_image_changed', $image_race['items'][0]['reason'], 'a concurrent Calendar image edit was reported as success.' );
calendar_image_reconciliation_assert_same( [ 88, 'https://example.test/concurrent-cover.jpg' ], [ $wpdb->events[2001]['image_id'], $wpdb->events[2001]['image_url'] ], 'the reconciliation overwrote a concurrent Calendar image edit.' );

// A concurrent write that already reached the desired image is classified as idempotently current.
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 901, 'image_url' => 'https://example.test/native.jpg' ] );
$wpdb->before_update = static function ( $database ): void {
    $database->events[2001]['image_id'] = 901;
    $database->events[2001]['image_url'] = '';
};
$already_current = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
calendar_image_reconciliation_assert_same( 'already_current', $already_current['items'][0]['reason'], 'a zero-row idempotent update was not classified by readback.' );
calendar_image_reconciliation_assert_same( 0, $GLOBALS['calendar_image_reconciliation_cache_bumps'], 'an unchanged image bumped the public cache.' );

// Signed/token URLs are rejected and never written.
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 0, 'image_url' => 'https://example.test/media/large?viewer=secret-token' ] );
$unsafe_url = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
calendar_image_reconciliation_assert_same( 'published_image_invalid', $unsafe_url['items'][0]['reason'], 'a signed image URL was accepted.' );
calendar_image_reconciliation_assert_same( 'https://example.test/old-calendar-cover.jpg', $wpdb->events[2001]['image_url'], 'a signed image URL was persisted.' );
calendar_image_reconciliation_assert_same( 0, $wpdb->update_count, 'an unsafe URL caused a write.' );

// A resolver failure is observable and leaves the event untouched.
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 901, 'image_url' => 'https://example.test/native.jpg' ] );
IARF_LMS_Published_Calendar_Image_Service::$projections[2001] = null;
$unresolved = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
calendar_image_reconciliation_assert_same( 'published_image_unresolved', $unresolved['items'][0]['reason'], 'a null resolver result was hidden.' );
calendar_image_reconciliation_assert_same( 0, $wpdb->update_count, 'a null resolver result caused a write.' );

// An unmappable legacy image requires review and preserves every event column.
$review_projection = [
    'image_id' => 0,
    'image_url' => '',
    'review_required' => true,
    'review_reason' => 'legacy_image_unresolved',
];
$wpdb = calendar_image_reconciliation_fixture( $review_projection );
$review_before = $wpdb->events;
$review_required = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
calendar_image_reconciliation_assert( is_array( $review_required ), 'legacy-image review returned a reconciliation error.' );
calendar_image_reconciliation_assert_same( [ 0, 0, 1 ], [ $review_required['planned'], $review_required['updated'], $review_required['skipped'] ], 'legacy-image review receipt counts are incorrect.' );
calendar_image_reconciliation_assert_same( 'legacy_image_unresolved', $review_required['items'][0]['reason'], 'legacy-image review was not observable in the item receipt.' );
calendar_image_reconciliation_assert_same( $review_before, $wpdb->events, 'legacy-image review changed Calendar event fields.' );
calendar_image_reconciliation_assert_same( 0, $wpdb->update_count, 'legacy-image review issued an image update.' );
calendar_image_reconciliation_assert_same( 0, $GLOBALS['calendar_image_reconciliation_cache_bumps'], 'legacy-image review bumped the public cache.' );
calendar_image_reconciliation_assert_same( 0, IARF_Cal_Database::$generic_updates, 'legacy-image review used the generic Calendar update path.' );

// Corrupt immutable snapshot bytes are rejected before any Calendar lookup or write.
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 901, 'image_url' => 'https://example.test/native.jpg' ] );
$wpdb->revision['checksum'] = str_repeat( '0', 64 );
$invalid_snapshot = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
calendar_image_reconciliation_assert_same( 'published_snapshot_invalid', $invalid_snapshot['items'][0]['reason'], 'a mismatched immutable payload checksum was accepted.' );
calendar_image_reconciliation_assert_same( [], IARF_Cal_Database::$reads, 'an invalid snapshot reached the Calendar database.' );
calendar_image_reconciliation_assert_same( 0, $wpdb->update_count, 'an invalid snapshot caused a write.' );

// SQL failure is generic to the caller and the post-publication hook stores a safe receipt without throwing.
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 901, 'image_url' => 'https://example.test/native.jpg' ] );
$wpdb->fail_update = true;
$failure = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 501, 7001, true );
calendar_image_reconciliation_assert( is_wp_error( $failure ), 'SQL failure did not return WP_Error.' );
calendar_image_reconciliation_assert_same( 'Calendar image reconciliation could not complete.', $failure->get_error_message(), 'SQL failure leaked a diagnostic or used the wrong generic message.' );
$previous_error_log = ini_get( 'error_log' );
ini_set( 'error_log', '/dev/null' );
IARF_LMS_Calendar_Image_Reconciliation_Service::handle_published( 501, 7001 );
if ( false !== $previous_error_log ) ini_set( 'error_log', (string) $previous_error_log );
$hook_receipt = $GLOBALS['calendar_image_reconciliation_options']['iarf_lms_calendar_image_reconciliation_501']['value'];
calendar_image_reconciliation_assert_same( 7001, $hook_receipt['published_revision_id'], 'the hook receipt lost its revision identity.' );
calendar_image_reconciliation_assert_same( false, $hook_receipt['success'], 'the hook recorded a failed SQL update as successful.' );
calendar_image_reconciliation_assert_same( [ 'calendar_image_reconciliation_failed' ], $hook_receipt['errors'], 'the hook receipt exposed backend details.' );
calendar_image_reconciliation_assert_same( false, $GLOBALS['calendar_image_reconciliation_options']['iarf_lms_calendar_image_reconciliation_501']['autoload'], 'the receipt option was autoloaded.' );

// CLI is dry-run by default, requires exact scope, and guards writes with manage_options.
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 901, 'image_url' => 'https://example.test/native.jpg' ] );
IARF_LMS_Calendar_Image_Reconciliation_Service::cli( [], [ 'course-id' => '501', 'revision-id' => '7001' ] );
calendar_image_reconciliation_assert_same( 0, $wpdb->update_count, 'the default CLI command wrote Calendar images.' );
calendar_image_reconciliation_assert( false !== strpos( WP_CLI::$lines[0], '"dry_run": true' ), 'the CLI dry-run receipt did not report read-only mode.' );
$missing_scope_rejected = false;
try {
    IARF_LMS_Calendar_Image_Reconciliation_Service::cli( [], [] );
} catch ( RuntimeException $error ) {
    $missing_scope_rejected = false !== strpos( $error->getMessage(), '--course-id and --revision-id' );
}
calendar_image_reconciliation_assert( $missing_scope_rejected, 'CLI accepted a missing course or revision ID.' );
$GLOBALS['calendar_image_reconciliation_can_manage'] = false;
$unauthorized_write_rejected = false;
try {
    IARF_LMS_Calendar_Image_Reconciliation_Service::cli( [], [ 'course-id' => '501', 'revision-id' => '7001', 'write' => true ] );
} catch ( RuntimeException $error ) {
    $unauthorized_write_rejected = false !== strpos( $error->getMessage(), 'manage_options' );
}
calendar_image_reconciliation_assert( $unauthorized_write_rejected, 'CLI allowed a write without manage_options.' );
calendar_image_reconciliation_assert_same( 0, $wpdb->update_count, 'an unauthorized CLI write changed Calendar images.' );

// Invalid IDs fail before any database access.
$wpdb = calendar_image_reconciliation_fixture( [ 'image_id' => 901, 'image_url' => 'https://example.test/native.jpg' ] );
$invalid_ids = IARF_LMS_Calendar_Image_Reconciliation_Service::reconcile( 0, 7001, true );
calendar_image_reconciliation_assert( is_wp_error( $invalid_ids ), 'non-positive IDs were accepted.' );
calendar_image_reconciliation_assert_same( [], $wpdb->queries, 'invalid IDs reached the database.' );

fwrite( STDOUT, "Calendar image reconciliation test passed.\n" );
