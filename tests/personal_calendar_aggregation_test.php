<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

function pca_reset( array $overrides = array() ): void {
    $GLOBALS['pca_fixture'] = array_merge( array(
        'group_ids' => array( 42 ),
        'groups' => array( 42 => array( 'id' => 42, 'name' => 'Study Group', 'slug' => 'study-group' ) ),
        'courses' => array( 900 => array( 'id' => 900 ) ),
        'saved_ids' => array(),
        'event_rows' => array(),
        'meetings' => array(),
        'course_rows' => array(),
        'personal_events' => array(),
        'personal_meetings' => array(),
        'tasks' => array(),
        'denied_event_ids' => array(),
        'preferences' => array( 'timezone' => 'Europe/Warsaw', 'revision' => 1 ),
        'calls' => array(),
    ), $overrides );
}

function pca_record( string $name, array $arguments ): void {
    $GLOBALS['pca_fixture']['calls'][ $name ][] = $arguments;
}

function pca_call( string $name ) {
    return $GLOBALS['pca_fixture']['calls'][ $name ][0] ?? null;
}

function pca_event( array $overrides = array() ): object {
    return (object) array_replace( array(
        'id' => 101,
        'title' => 'Shared event',
        'description' => '<p>Shared event description</p>',
        'start_date' => '2026-10-05 10:00:00',
        'end_date' => '2026-10-05 10:30:00',
        'all_day' => 0,
        'event_timezone' => 'UTC',
        'working_group_id' => 0,
        'source_type' => '',
        'source_id' => 0,
        'source_sub_id' => 0,
        'location_detail' => 'Room 1',
        'category_name' => 'Gathering',
        'event_type' => 'single',
    ), $overrides );
}

function pca_meeting( array $overrides = array() ): object {
    return (object) array_replace( array(
        'id' => 501,
        'title' => 'Study group meeting',
        'description' => 'Meeting description',
        'start_at' => '2026-10-06 10:00:00',
        'timezone' => 'Europe/Paris',
        'duration_minutes' => 60,
        'group_id' => 42,
        'calendar_event_id' => 104,
    ), $overrides );
}

function pca_course_session( array $overrides = array() ): object {
    return (object) array_replace( array(
        'id' => 1,
        'course_id' => 900,
        'calendar_event_id' => 105,
        'title' => 'Session one',
        'description' => 'Course session description',
        'start_date' => '2026-10-07 10:00:00',
        'duration_minutes' => 45,
        'course_title' => 'Faith 101',
        'course_timezone' => 'Europe/Paris',
        'course_slug' => 'faith-101',
        'slug' => 'session-one',
        'reminder_sent' => 1,
    ), $overrides );
}

function absint( $value ): int {
    return abs( (int) $value );
}

function sanitize_key( $value ): string {
    return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) );
}

function sanitize_text_field( $value ): string {
    return trim( strip_tags( (string) $value ) );
}

function wp_strip_all_tags( $value ): string {
    return strip_tags( (string) $value );
}

function wp_trim_words( $value, $number = 55 ): string {
    $words = preg_split( '/\s+/', trim( (string) $value ), -1, PREG_SPLIT_NO_EMPTY );
    return implode( ' ', array_slice( $words ?: array(), 0, (int) $number ) );
}

function esc_url_raw( $url ): string {
    return (string) $url;
}

function home_url( $path = '/' ): string {
    $path = (string) $path;
    return 'https://network.test' . ( str_starts_with( $path, '/' ) ? $path : '/' . $path );
}

function wp_parse_url( $url, $component = -1 ) {
    return parse_url( (string) $url, $component );
}

function wp_timezone_string(): string {
    return 'UTC';
}

function get_user_meta( $user_id, $key, $single = false ) {
    pca_record( 'saved_meta', array( (int) $user_id, (string) $key, (bool) $single ) );
    return IARF_Personal_Calendar_Service::SAVED_META_KEY === $key
        ? $GLOBALS['pca_fixture']['saved_ids']
        : '';
}

function groups_get_user_groups( $user_id ): array {
    pca_record( 'group_user', array( (int) $user_id ) );
    return array( 'groups' => $GLOBALS['pca_fixture']['group_ids'] );
}

function groups_get_group( array $arguments ) {
    pca_record( 'group_lookup', array( $arguments ) );
    $group_id = (int) ( $arguments['group_id'] ?? 0 );
    $group = $GLOBALS['pca_fixture']['groups'][ $group_id ] ?? null;
    return $group ? (object) $group : null;
}

function add_query_arg( array $arguments, $url ): string {
    $parts = parse_url( (string) $url );
    $query = array();
    parse_str( (string) ( $parts['query'] ?? '' ), $query );
    $query = array_merge( $query, $arguments );
    $result = (string) ( $parts['scheme'] ?? 'https' ) . '://' . (string) ( $parts['host'] ?? '' );
    if ( isset( $parts['port'] ) ) $result .= ':' . (int) $parts['port'];
    $result .= (string) ( $parts['path'] ?? '' );
    if ( $query ) $result .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
    if ( isset( $parts['fragment'] ) ) $result .= '#' . $parts['fragment'];
    return $result;
}

final class WP_Error {
    private $code;
    private $message;
    private $data;

    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = $data;
    }

    public function get_error_code(): string {
        return $this->code;
    }

    public function get_error_message(): string {
        return $this->message;
    }

    public function get_error_data() {
        return $this->data;
    }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

final class IARF_Cal_Database {
    public static function user_can_view_event( $event, $user_id ): bool {
        pca_record( 'visibility', array( (int) $event->id, (int) $user_id ) );
        return ! in_array( (int) $event->id, $GLOBALS['pca_fixture']['denied_event_ids'], true );
    }
}

final class IARF_Cal_Helpers {
    public static function get_event_url( $event ): string {
        return home_url( '/network/events/' . (int) $event->id );
    }
}

final class IARF_LMS_Access_Policy {
    public static function calendar_courses_for_user( $user_id ): array {
        pca_record( 'courses_for_user', array( (int) $user_id ) );
        return $GLOBALS['pca_fixture']['courses'];
    }
}

final class IARF_Meetings_Service {
    public static function calendar_rows_for_user( $user_id, array $group_ids, $from, $to ): array {
        pca_record( 'meeting_rows', array( (int) $user_id, $group_ids, (string) $from, (string) $to ) );
        return $GLOBALS['pca_fixture']['meetings'];
    }
}

final class IARF_Personal_Meetings_Service {
    public static function calendar_rows_for_user( $user_id, $from, $to ): array {
        pca_record( 'personal_meeting_rows', array( (int) $user_id, (string) $from, (string) $to ) );
        return $GLOBALS['pca_fixture']['personal_meetings'];
    }
}

final class IARF_Course_Service {
    public static function calendar_rows_for_courses( array $course_ids, $from, $to ): array {
        pca_record( 'course_rows', array( $course_ids, (string) $from, (string) $to ) );
        return $GLOBALS['pca_fixture']['course_rows'];
    }
}

final class IARF_Events_Repository {
    public static function personal_event_rows(
        array $group_ids,
        array $saved_ids,
        array $course_ids,
        array $linked_event_ids,
        $from,
        $to
    ): array {
        pca_record( 'event_rows', array(
            $group_ids,
            $saved_ids,
            $course_ids,
            $linked_event_ids,
            (string) $from,
            (string) $to,
        ) );
        return $GLOBALS['pca_fixture']['event_rows'];
    }
}

final class IARF_Personal_Calendar_Event_Service {
    public function list_for_range( $user_id, $from, $to ): array {
        pca_record( 'personal_event_rows', array( (int) $user_id, (string) $from, (string) $to ) );
        return $GLOBALS['pca_fixture']['personal_events'];
    }
}

final class IARF_Personal_Calendar_Task_Provider_Registry {
    public static function list_for_range( $user_id, $from, $to ): array {
        pca_record( 'task_rows', array( (int) $user_id, (string) $from, (string) $to ) );
        return $GLOBALS['pca_fixture']['tasks'];
    }

    public static function capabilities(): array {
        return array(
            'available' => true,
            'providers' => array( 'fixture' ),
            'labels' => array( 'fixture' => 'Fixture' ),
            'source' => 'registered_provider',
            'reason' => '',
        );
    }
}

final class IARF_Personal_Calendar_Preferences_Service {
    public function get_preferences( $user_id ): array {
        pca_record( 'preferences', array( (int) $user_id ) );
        return $GLOBALS['pca_fixture']['preferences'];
    }
}

final class IARF_Personal_Calendar_Reminder_Service {
    public function decorate_items( $user_id, array $items ): array {
        pca_record( 'reminders', array( (int) $user_id, array_column( $items, 'id' ) ) );
        return $items;
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-service.php';

const PCA_ACTOR = 77;
const PCA_FROM = '2026-10-01T00:00:00Z';
const PCA_TO = '2026-11-01T00:00:00Z';
const PCA_FROM_MYSQL = '2026-10-01 00:00:00';
const PCA_TO_MYSQL = '2026-11-01 00:00:00';

$checks = 0;
$failures = array();
$assert = static function ( bool $condition, string $message ) use ( &$checks, &$failures ): void {
    $checks++;
    if ( $condition ) {
        echo "PASS {$message}\n";
        return;
    }
    $failures[] = $message;
    fwrite( STDERR, "FAIL {$message}\n" );
};
$same = static function ( $expected, $actual, string $message ) use ( $assert ): void {
    $matches = $expected === $actual;
    $assert(
        $matches,
        $message . ( $matches ? '' : ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')' )
    );
};
$calendar = static function () {
    return ( new IARF_Personal_Calendar_Service() )->get_calendar( PCA_ACTOR, PCA_FROM, PCA_TO );
};
$by_id = static function ( array $projection ): array {
    $items = array();
    foreach ( $projection['items'] as $item ) $items[ $item['id'] ] = $item;
    return $items;
};
$assert_integrity = static function ( array $projection, string $label ) use ( $assert, $same ): void {
    $items = $projection['items'];
    $ids = array_column( $items, 'id' );
    $assert( count( $ids ) === count( array_unique( $ids ) ), $label . ': stable item IDs are unique' );
    $starts = array_column( $items, 'start' );
    $sorted_starts = $starts;
    sort( $sorted_starts, SORT_STRING );
    $same( $sorted_starts, $starts, $label . ': items are sorted by start' );
    $same( count( $items ), $projection['meta']['counts']['total'], $label . ': total count matches emitted items' );
    foreach ( array( 'group_event', 'meeting', 'course', 'personal', 'task' ) as $source ) {
        $source_count = count( array_filter( $items, static function ( $item ) use ( $source ) {
            return in_array( $source, (array) ( $item['sources'] ?? array() ), true );
        } ) );
        $same( $source_count, $projection['meta']['counts'][ $source ], $label . ': ' . $source . ' count matches item sources' );
    }
    $saved_count = count( array_filter( $items, static function ( $item ) {
        return ! empty( $item['saved'] );
    } ) );
    $same( $saved_count, $projection['meta']['counts']['saved'], $label . ': saved count matches item flags' );
};
$assert_provider_trace = static function ( array $saved_ids, array $linked_ids, string $label ) use ( $same ): void {
    $same( array( PCA_ACTOR ), pca_call( 'group_user' ), $label . ': group membership is actor-scoped' );
    $same(
        array( PCA_ACTOR, IARF_Personal_Calendar_Service::SAVED_META_KEY, true ),
        pca_call( 'saved_meta' ),
        $label . ': saved IDs are read for the actor'
    );
    $same( array( PCA_ACTOR ), pca_call( 'courses_for_user' ), $label . ': course access is actor-scoped' );
    $same(
        array( PCA_ACTOR, array( 42 ), PCA_FROM_MYSQL, PCA_TO_MYSQL ),
        pca_call( 'meeting_rows' ),
        $label . ': meeting provider receives actor, groups, and normalized range'
    );
    $same(
        array( PCA_ACTOR, PCA_FROM_MYSQL, PCA_TO_MYSQL ),
        pca_call( 'personal_meeting_rows' ),
        $label . ': private meeting provider receives actor and normalized range'
    );
    $same(
        array( array( 900 ), PCA_FROM_MYSQL, PCA_TO_MYSQL ),
        pca_call( 'course_rows' ),
        $label . ': course provider receives accessible course IDs and normalized range'
    );
    $same(
        array( PCA_ACTOR, PCA_FROM_MYSQL, PCA_TO_MYSQL ),
        pca_call( 'personal_event_rows' ),
        $label . ': private event provider receives actor and normalized range'
    );
    $same(
        array( PCA_ACTOR, PCA_FROM_MYSQL, PCA_TO_MYSQL ),
        pca_call( 'task_rows' ),
        $label . ': task provider receives actor and normalized range'
    );
    $same(
        array( array( 42 ), $saved_ids, array( 900 ), $linked_ids, PCA_FROM_MYSQL, PCA_TO_MYSQL ),
        pca_call( 'event_rows' ),
        $label . ': shared event provider receives actor-derived filters and normalized [from,to) bounds'
    );
};
$assert_id_set = static function ( array $projection, array $expected, string $label ) use ( $same ): void {
    $actual = array_column( $projection['items'], 'id' );
    sort( $actual, SORT_STRING );
    sort( $expected, SORT_STRING );
    $same( $expected, $actual, $label . ': exact emitted item identities' );
};
$google_query = static function ( string $url ): array {
    $parts = parse_url( $url );
    $query = array();
    parse_str( (string) ( $parts['query'] ?? '' ), $query );
    return array( $parts, $query );
};

// Scenario 1: regular, event-zone all-day, and a parent row carrying child session metadata.
pca_reset( array(
    'event_rows' => array(
        pca_event( array( 'id' => 101 ) ),
        pca_event( array(
            'id' => 102,
            'title' => 'Helsinki workshop',
            'start_date' => '2026-10-04 21:00:00',
            'end_date' => '2026-10-06 21:00:00',
            'all_day' => 1,
            'event_timezone' => 'Europe/Helsinki',
        ) ),
        pca_event( array(
            'id' => 103,
            'title' => 'Parent program',
            'start_date' => '2026-10-12 09:00:00',
            'end_date' => '2026-10-14 18:00:00',
            'event_type' => 'parent',
            'sessions' => array(
                array( 'id' => 1301, 'start_date' => '2026-10-12 09:00:00' ),
                array( 'id' => 1302, 'start_date' => '2026-10-13 09:00:00' ),
            ),
        ) ),
    ),
) );
$first = $calendar();
$assert( is_array( $first ), 'scenario 1: get_calendar returns a projection' );
$assert_id_set( $first, array( 'event:101', 'event:102', 'event:103' ), 'scenario 1' );
$first_items = $by_id( $first );
$same( '2026-10-05', $first_items['event:102']['start'], 'scenario 1: all-day start uses event timezone' );
$same( '2026-10-08', $first_items['event:102']['end'], 'scenario 1: all-day inclusive end is exclusive in event timezone' );
$same( 'Europe/Helsinki', $first_items['event:102']['timezone'], 'scenario 1: all-day timezone metadata is preserved' );
$same( '2026-10-12T09:00:00Z', $first_items['event:103']['start'], 'scenario 1: parent keeps its supplied interval start' );
$same( '2026-10-14T18:00:00Z', $first_items['event:103']['end'], 'scenario 1: parent keeps its supplied interval end' );
$same( 3, count( $first['items'] ), 'scenario 1: parent sessions are not expanded into child items' );
$same( 'event-102@network.test', $first_items['event:102']['ics_uid'], 'scenario 1: all-day canonical ICS UID uses stable item ID' );
[ $all_day_google_parts, $all_day_google_query ] = $google_query( $first_items['event:102']['google_calendar_url'] );
$same( 'calendar.google.com', $all_day_google_parts['host'] ?? '', 'scenario 1: Google Calendar URL has canonical host' );
$same( '20261005/20261008', $all_day_google_query['dates'] ?? '', 'scenario 1: Google Calendar dates use projected all-day interval' );
$assert_integrity( $first, 'scenario 1' );
$assert_provider_trace( array(), array(), 'scenario 1' );

// Scenario 2: explicit shared Calendar-event link wins and enriches one canonical item.
pca_reset( array(
    'event_rows' => array( pca_event( array(
        'id' => 104,
        'title' => 'Shared meeting 104',
        'start_date' => '2026-10-06 10:00:00',
        'end_date' => '2026-10-06 11:00:00',
        'event_timezone' => 'Europe/Paris',
        'working_group_id' => 42,
        'source_type' => 'iarf_meeting',
        'source_id' => 501,
        'source_sub_id' => 42,
    ) ) ),
    'meetings' => array( pca_meeting() ),
) );
$explicit_meeting = $calendar();
$assert_id_set( $explicit_meeting, array( 'event:104' ), 'scenario 2' );
$explicit_meeting_items = $by_id( $explicit_meeting );
$meeting_item = $explicit_meeting_items['event:104'];
$same( 501, $meeting_item['meeting_id'], 'scenario 2: merged event carries meeting ID' );
$same( 'https://network.test/network/groups/study-group/meetings/501', $meeting_item['action_url'], 'scenario 2: meeting action URL replaces the event action' );
$same( array( 'calendar_event', 'group_event', 'meeting' ), $meeting_item['sources'], 'scenario 2: merged source metadata is deduplicated' );
$meeting_refs = array_map( static function ( $ref ) {
    return array( 'type' => $ref['type'], 'id' => $ref['id'], 'url' => $ref['url'] );
}, $meeting_item['source_refs'] );
$same( array(
    array( 'type' => 'calendar_event', 'id' => 104, 'url' => 'https://network.test/network/events/104' ),
    array( 'type' => 'group_event', 'id' => 42, 'url' => 'https://network.test/network/events/104' ),
    array( 'type' => 'meeting', 'id' => 501, 'url' => 'https://network.test/network/groups/study-group/meetings/501' ),
), $meeting_refs, 'scenario 2: merged event has one reference for each source' );
$same( 'event-104@network.test', $meeting_item['ics_uid'], 'scenario 2: canonical ICS UID retains shared event identity' );
[ $meeting_google_parts, $meeting_google_query ] = $google_query( $meeting_item['google_calendar_url'] );
$same( 'calendar.google.com', $meeting_google_parts['host'] ?? '', 'scenario 2: Google Calendar URL has canonical host' );
$same( '20261006T100000Z/20261006T110000Z', $meeting_google_query['dates'] ?? '', 'scenario 2: Google Calendar dates use actual UTC projection' );
$same( 'Europe/Paris', $meeting_google_query['ctz'] ?? '', 'scenario 2: Google Calendar URL retains timed event timezone' );
$assert( str_contains( (string) ( $meeting_google_query['details'] ?? '' ), $meeting_item['action_url'] ), 'scenario 2: Google Calendar details use enriched action URL' );
$assert_integrity( $explicit_meeting, 'scenario 2' );
$assert_provider_trace( array(), array( 104 ), 'scenario 2' );

// Scenario 3: source tuple provides the same canonical merge when calendar_event_id is zero.
pca_reset( array(
    'event_rows' => array( pca_event( array(
        'id' => 104,
        'title' => 'Shared meeting 104',
        'start_date' => '2026-10-06 10:00:00',
        'end_date' => '2026-10-06 11:00:00',
        'event_timezone' => 'Europe/Paris',
        'working_group_id' => 42,
        'source_type' => 'iarf_meeting',
        'source_id' => 501,
        'source_sub_id' => 42,
    ) ) ),
    'meetings' => array( pca_meeting( array( 'calendar_event_id' => 0 ) ) ),
) );
$fallback_meeting = $calendar();
$assert_id_set( $fallback_meeting, array( 'event:104' ), 'scenario 3' );
$same( 501, $by_id( $fallback_meeting )['event:104']['meeting_id'], 'scenario 3: tuple fallback enriches the same event identity' );
$same( 'https://network.test/network/groups/study-group/meetings/501', $by_id( $fallback_meeting )['event:104']['action_url'], 'scenario 3: tuple fallback keeps meeting action URL' );
$assert_integrity( $fallback_meeting, 'scenario 3' );
$assert_provider_trace( array(), array(), 'scenario 3' );

// Scenario 4: explicit course link merges the syllabus session into one event item.
pca_reset( array(
    'event_rows' => array( pca_event( array(
        'id' => 105,
        'title' => 'Shared course session 105',
        'start_date' => '2026-10-07 10:00:00',
        'end_date' => '2026-10-07 10:45:00',
        'event_timezone' => 'Europe/Paris',
        'source_type' => 'iarf_lms',
        'source_id' => 900,
        'source_sub_id' => 1,
    ) ) ),
    'course_rows' => array( pca_course_session() ),
) );
$explicit_course = $calendar();
$assert_id_set( $explicit_course, array( 'event:105' ), 'scenario 4' );
$course_item = $by_id( $explicit_course )['event:105'];
$same( 900, $course_item['course_id'], 'scenario 4: merged event carries course ID' );
$same( 1, $course_item['syllabus_id'], 'scenario 4: merged event carries syllabus ID' );
$same( true, $course_item['course_reminder_sent'], 'scenario 4: merged event carries course reminder state' );
$same( 'https://network.test/network/courses/faith-101/content/session-one', $course_item['action_url'], 'scenario 4: course action URL is applied' );
$course_refs = array_map( static function ( $ref ) {
    return array( 'type' => $ref['type'], 'id' => $ref['id'], 'url' => $ref['url'] );
}, $course_item['source_refs'] );
$assert( in_array( array( 'type' => 'course', 'id' => 1, 'url' => $course_item['action_url'] ), $course_refs, true ), 'scenario 4: course source reference is present' );
$same( 'event-105@network.test', $course_item['ics_uid'], 'scenario 4: canonical ICS UID retains shared event identity' );
$assert_integrity( $explicit_course, 'scenario 4' );
$assert_provider_trace( array(), array( 105 ), 'scenario 4' );

// Scenario 5: course source tuple is the fallback when calendar_event_id is zero.
pca_reset( array(
    'event_rows' => array( pca_event( array(
        'id' => 105,
        'title' => 'Shared course session 105',
        'start_date' => '2026-10-07 10:00:00',
        'end_date' => '2026-10-07 10:45:00',
        'event_timezone' => 'Europe/Paris',
        'source_type' => 'iarf_lms',
        'source_id' => 900,
        'source_sub_id' => 1,
    ) ) ),
    'course_rows' => array( pca_course_session( array( 'calendar_event_id' => 0 ) ) ),
) );
$fallback_course = $calendar();
$assert_id_set( $fallback_course, array( 'event:105' ), 'scenario 5' );
$same( 1, $by_id( $fallback_course )['event:105']['syllabus_id'], 'scenario 5: tuple fallback enriches the same event identity' );
$same( 'https://network.test/network/courses/faith-101/content/session-one', $by_id( $fallback_course )['event:105']['action_url'], 'scenario 5: tuple fallback keeps course action URL' );
$assert_integrity( $fallback_course, 'scenario 5' );
$assert_provider_trace( array(), array(), 'scenario 5' );

// Scenario 6: no corresponding source row exists, so independent items stay independent.
pca_reset( array(
    'event_rows' => array( pca_event( array(
        'id' => 103,
        'title' => 'Unrelated shared event',
        'start_date' => '2026-10-05 10:00:00',
        'end_date' => '2026-10-05 10:30:00',
    ) ) ),
    'meetings' => array( pca_meeting( array( 'calendar_event_id' => 0 ) ) ),
    'course_rows' => array( pca_course_session( array( 'calendar_event_id' => 0 ) ) ),
) );
$unlinked = $calendar();
$assert_id_set( $unlinked, array( 'event:103', 'meeting:501', 'course:1' ), 'scenario 6' );
$unlinked_items = $by_id( $unlinked );
$same( array( 'calendar_event' ), $unlinked_items['event:103']['sources'], 'scenario 6: unrelated event keeps only its source' );
$same( array( 'meeting' ), $unlinked_items['meeting:501']['sources'], 'scenario 6: meeting remains independent without a matching tuple' );
$same( array( 'course' ), $unlinked_items['course:1']['sources'], 'scenario 6: course session remains independent without a matching tuple' );
$same( 0, $unlinked_items['event:103']['meeting_id'] ?? 0, 'scenario 6: unrelated event is not assigned the meeting' );
$same( 0, $unlinked_items['event:103']['syllabus_id'] ?? 0, 'scenario 6: unrelated event is not assigned the course session' );
$assert_integrity( $unlinked, 'scenario 6' );
$assert_provider_trace( array(), array(), 'scenario 6' );

// Scenario 7: actor-scoped private and task rows coexist with a saved visible event; denied shared rows are omitted.
pca_reset( array(
    'saved_ids' => array( 101 ),
    'denied_event_ids' => array( 106 ),
    'event_rows' => array(
        pca_event( array(
            'id' => 101,
            'title' => 'Saved shared event',
            'start_date' => '2026-10-07 09:00:00',
            'end_date' => '2026-10-07 10:00:00',
        ) ),
        pca_event( array(
            'id' => 106,
            'title' => 'Denied event',
            'start_date' => '2026-10-07 09:00:00',
            'end_date' => '2026-10-07 10:00:00',
        ) ),
    ),
    'personal_events' => array( array(
        'id' => 201,
        'revision' => 3,
        'title' => 'Private event 201',
        'description' => 'Actor private event',
        'starts_at' => '2026-10-07 09:30:00',
        'ends_at' => '2026-10-07 10:30:00',
        'all_day' => 0,
        'timezone' => 'UTC',
        'location' => 'Private room',
    ) ),
    'tasks' => array( array(
        'id' => 'task:fixture:T1',
        'provider' => 'fixture',
        'external_id' => 'T1',
        'title' => 'Fixture task T1',
        'description' => 'Actor task deadline',
        'due_at' => '2026-10-07T09:45:00Z',
        'all_day' => false,
        'timezone' => 'UTC',
        'status' => 'open',
        'action_url' => 'https://network.test/tasks/T1',
    ) ),
) );
$scoped = $calendar();
$assert_id_set( $scoped, array( 'event:101', 'personal:201', 'task:fixture:T1' ), 'scenario 7' );
$scoped_items = $by_id( $scoped );
$same( true, $scoped_items['event:101']['saved'], 'scenario 7: saved shared event flag remains true' );
$same( array( 101 ), $scoped['meta']['saved_event_ids'], 'scenario 7: actor saved IDs remain in metadata' );
$same( array( 'calendar_event' ), $scoped_items['event:101']['sources'], 'scenario 7: shared event source metadata is stable' );
$same( array( 'personal' ), $scoped_items['personal:201']['sources'], 'scenario 7: private event remains a personal source' );
$same( 3, $scoped_items['personal:201']['revision'], 'scenario 7: private event revision is preserved' );
$same( array( 'can_edit' => true, 'can_delete' => true, 'revision' => 3 ), $scoped_items['personal:201']['owner_actions'], 'scenario 7: private owner actions retain actor row metadata' );
$private_refs = array_map( static function ( $ref ) {
    return array( 'type' => $ref['type'], 'id' => $ref['id'], 'url' => $ref['url'] );
}, $scoped_items['personal:201']['source_refs'] );
$same( array( array( 'type' => 'personal', 'id' => 201, 'url' => '' ) ), $private_refs, 'scenario 7: private source reference remains stable' );
$same( 'fixture', $scoped_items['task:fixture:T1']['task_provider'], 'scenario 7: task provider metadata is projected' );
$same( 'T1', $scoped_items['task:fixture:T1']['task_external_id'], 'scenario 7: task external ID is projected' );
$same( array( 'task' ), $scoped_items['task:fixture:T1']['sources'], 'scenario 7: task remains a task source' );
$task_refs = array_map( static function ( $ref ) {
    return array( 'type' => $ref['type'], 'id' => $ref['id'], 'url' => $ref['url'] );
}, $scoped_items['task:fixture:T1']['source_refs'] );
$same( array( array( 'type' => 'task', 'id' => 'T1', 'url' => 'https://network.test/tasks/T1' ) ), $task_refs, 'scenario 7: task source reference remains stable' );
$assert( ! isset( $scoped_items['event:106'] ), 'scenario 7: visibility-denied shared event is omitted' );
$same( array( array( 101, PCA_ACTOR ), array( 106, PCA_ACTOR ) ), $GLOBALS['pca_fixture']['calls']['visibility'], 'scenario 7: visibility checks receive the actor for each shared row' );
$same( array( 3, 1, 1, 1, 2, 1, 1 ), array(
    $scoped['meta']['counts']['total'],
    $scoped['meta']['counts']['personal'],
    $scoped['meta']['counts']['task'],
    $scoped['meta']['counts']['saved'],
    $scoped['meta']['conflicts']['items'],
    $scoped['meta']['conflicts']['pairs'],
    (int) $scoped['meta']['conflicts']['all_day_excluded'],
), 'scenario 7: total, source, saved, and real conflict counts are truthful' );
$same( array( 'event:101', 'personal:201', 'task:fixture:T1' ), $GLOBALS['pca_fixture']['calls']['reminders'][0][1], 'scenario 7: reminder decorator receives sorted actual projection IDs' );
$same( array( 'personal:201' ), $scoped_items['event:101']['conflict_ids'], 'scenario 7: conflict references come from actual overlapping appointments' );
$same( array( 'event:101' ), $scoped_items['personal:201']['conflict_ids'], 'scenario 7: private event conflict references are reciprocal' );
$same( array(), $scoped_items['task:fixture:T1']['conflict_ids'], 'scenario 7: a task deadline takes no part in the overlap warning' );
$same( 0, $scoped_items['task:fixture:T1']['conflict_count'], 'scenario 7: a task deadline is never counted as a conflict' );
$assert_integrity( $scoped, 'scenario 7' );
$assert_provider_trace( array( 101 ), array(), 'scenario 7' );

// Scenario 8: authentication and range validation reject before touching row providers.
foreach ( array(
    'unauthenticated' => array( 0, PCA_FROM, PCA_TO, 'calendar_auth_required' ),
    'invalid range' => array( PCA_ACTOR, 'not-a-calendar-date', PCA_TO, 'calendar_range_invalid' ),
    'reversed range' => array( PCA_ACTOR, '2026-10-10T00:00:00Z', '2026-10-09T00:00:00Z', 'calendar_range_invalid' ),
) as $case => $arguments ) {
    pca_reset();
    $result = ( new IARF_Personal_Calendar_Service() )->get_calendar( $arguments[0], $arguments[1], $arguments[2] );
    $assert( is_wp_error( $result ), 'scenario 8: ' . $case . ' returns WP_Error' );
    if ( is_wp_error( $result ) ) $same( $arguments[3], $result->get_error_code(), 'scenario 8: ' . $case . ' error code is stable' );
    $same( array(), $GLOBALS['pca_fixture']['calls'], 'scenario 8: ' . $case . ' rejects before provider calls' );
}

if ( $failures ) {
    fwrite( STDERR, 'Personal calendar aggregation failed (' . count( $failures ) . '/' . $checks . " checks).\n" );
    exit( 1 );
}

echo 'Personal calendar aggregation passed (' . $checks . " checks across 8 scenarios).\n";
