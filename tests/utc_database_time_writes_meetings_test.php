<?php

declare(strict_types=1);

// Meetings, scheduling polls and their artefacts: every write that the database would
// otherwise fill, or that is stamped with the site clock, must carry the UTC time.
// The site zone is Warsaw here, so a local value is one or two hours away from UTC.
date_default_timezone_set( 'Europe/Warsaw' );

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
function iarf_network_short_name(): string { return 'IARF'; }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/meetings-core.php';

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';

/** Stands in for the Zoom provider: the reconcile path only needs a meeting the provider reports as created. */
final class IARF_LMS_Zoom_Service {
    /** @return array<string, mixed> */
    private function provider_meeting( string $key ): array {
        return [ 'meeting' => [ 'id' => 81234567890, 'join_url' => 'https://zoom.example.test/j/81234567890', 'start_url' => 'https://zoom.example.test/s/81234567890', 'password' => 'pass1234', 'agenda' => $key ], 'created' => true ];
    }
    public function create_meeting_with_outcome( $title, $start_at, $duration, $timezone, $key = '' ): array { return $this->provider_meeting( (string) $key ); }
    public function create_meeting( $title, $start_at, $duration, $timezone, $key = '' ): array { return $this->provider_meeting( (string) $key )['meeting']; }
}

/** Stands in for the Google Drive service: the agenda path only needs the file it creates. */
final class IARF_GDrive_Service {
    public function create_google_file( $name, $mime, $folder = null, $access = null ): object {
        return (object) [ 'id' => 'drive-file-1', 'name' => (string) $name, 'mimeType' => (string) $mime, 'webViewLink' => 'https://docs.example.test/d/drive-file-1' ];
    }
}

final class Meetings_UTC_Test_Wpdb {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public string $last_error = '';
    /** @var array<int, array<string, mixed>> */
    public array $writes = [];
    /** @var array<string, object> Rows returned by get_row() when the SQL names the table suffix. */
    public array $rows = [];
    /** @var array<string, array<int, object>> Rows returned by get_results() when the SQL names the table suffix. */
    public array $resultRows = [];
    /** Whether SHOW TABLES finds the table it names. */
    public bool $tablesExist = false;

    public function insert( $table, $data, $format = null ) {
        $this->writes[] = [ 'op' => 'insert', 'table' => (string) $table, 'data' => $data ];
        $this->insert_id = 9;
        return 1;
    }

    public function update( $table, $data, $where, $format = null, $where_format = null ) {
        $this->writes[] = [ 'op' => 'update', 'table' => (string) $table, 'data' => $data, 'where' => $where ];
        return 1;
    }

    public function delete( $table, $where, $format = null ) {
        $this->writes[] = [ 'op' => 'delete', 'table' => (string) $table, 'where' => $where ];
        return 1;
    }

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $index = 0;
        return preg_replace_callback(
            '/%(%|s|d|f|i)/',
            function ( array $m ) use ( &$index, $args ): string {
                if ( '%' === $m[1] ) return '%';
                $value = $args[ $index++ ] ?? null;
                if ( 'i' === $m[1] ) return '`' . (string) $value . '`';
                if ( 'd' === $m[1] ) return (string) (int) $value;
                if ( 'f' === $m[1] ) return (string) (float) $value;
                return "'" . addslashes( (string) $value ) . "'";
            },
            (string) $query
        );
    }

    public function query( $sql ) {
        $this->writes[] = [ 'op' => 'query', 'sql' => (string) $sql ];
        return 1;
    }

    public function get_row( $query = null, $output = null, $y = 0 ) {
        foreach ( $this->rows as $suffix => $row ) {
            if ( ! str_contains( (string) $query, $suffix ) ) continue;
            // A list is a sequence of reads: the first read sees the state before a write, the last the state after it.
            $item = is_array( $row ) ? ( count( $row ) > 1 ? array_shift( $this->rows[ $suffix ] ) : $row[0] ) : $row;
            // A closure builds the row when it is read, from whatever has been written by then.
            return $item instanceof Closure ? $item( (string) $query ) : $item;
        }
        return null;
    }
    public function get_results( $query = null, $output = null ) {
        foreach ( $this->resultRows as $suffix => $rows ) {
            if ( str_contains( (string) $query, $suffix ) ) return $rows;
        }
        return [];
    }
    public function get_var( $query = null, $x = 0, $y = 0 ) {
        $sql = (string) $query;
        if ( $this->tablesExist && preg_match( "/SHOW TABLES LIKE '([^']+)'/", $sql, $m ) ) return $m[1];
        return str_contains( $sql, 'GET_LOCK' ) || str_contains( $sql, 'RELEASE_LOCK' ) ? 1 : 0;
    }
    public function get_col( $query = null, $x = 0 ) { return []; }
    public function suppress_errors( $suppress = true ) { return false; }
}

$GLOBALS['wpdb'] = new Meetings_UTC_Test_Wpdb();

class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function absint( mixed $value ): int { return abs( (int) $value ); }
function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $value, $flags, $depth ); }
function wp_generate_uuid4(): string { return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( random_bytes( 16 ) ), 4 ) ); }
function wp_generate_password( int $length = 12, bool $special = true, bool $extra = false ): string { return str_repeat( 'a', $length ); }
function wp_slash( mixed $value ): mixed { return is_string( $value ) ? addslashes( $value ) : $value; }
function wp_cache_delete( mixed $key, string $group = '' ): bool { return true; }
function wp_cache_get( mixed $key, string $group = '', bool $force = false, ?bool &$found = null ): mixed { $found = false; return false; }
function wp_cache_set( mixed $key, mixed $data, string $group = '', int $expire = 0 ): bool { return true; }
function get_current_user_id(): int { return 3; }
function user_can( int $userId, string $capability ): bool { return true; }
function sanitize_key( mixed $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ?? ''; }
function sanitize_title( mixed $value ): string { return strtolower( trim( preg_replace( '/[^a-zA-Z0-9]+/', '-', (string) $value ) ?? '', '-' ) ); }
function sanitize_text_field( mixed $value ): string { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ?? '' ); }
function sanitize_textarea_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_hex_color( mixed $value ): string { return preg_match( '/^#[0-9a-fA-F]{6}$/', (string) $value ) ? (string) $value : ''; }
function sanitize_file_name( mixed $value ): string { return basename( (string) $value ); }
function wp_kses_post( mixed $value ): string { return (string) $value; }
function esc_url_raw( mixed $value ): string { return (string) $value; }
function esc_url( mixed $value ): string { return (string) $value; }
function esc_html( mixed $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function wp_strip_all_tags( mixed $value ): string { return strip_tags( (string) $value ); }
function trailingslashit( string $value ): string { return rtrim( $value, '/\\' ) . '/'; }
function __( string $text, string $domain = 'default' ): string { return $text; }
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed { return $value; }
function do_action( string $hook, mixed ...$args ): void {}
function add_action( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): bool { return true; }
function add_filter( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): bool { return true; }
function current_time( string $type, bool $gmt = false ): string {
    if ( $gmt ) return gmdate( 'Y-m-d H:i:s' );
    return ( new DateTimeImmutable( 'now', new DateTimeZone( 'Europe/Warsaw' ) ) )->format( 'Y-m-d H:i:s' );
}
function groups_is_user_admin( int $userId, int $groupId ): bool { return true; }
function groups_is_user_member( int $userId, int $groupId ): bool { return true; }
function is_super_admin( int $userId ): bool { return false; }
function groups_get_groupmeta( int $groupId, string $key, bool $single = true ): mixed { return ''; }
function remove_accents( string $text ): string { return $text; }
function home_url( string $path = '' ): string { return 'https://network.example.test' . $path; }
function get_option( string $option, mixed $default = false ): mixed { return $default; }
function add_option( string $option, mixed $value = '', string $deprecated = '', bool|string $autoload = true ): bool { return true; }
function update_option( string $option, mixed $value, bool|string|null $autoload = null ): bool { return true; }
function groups_get_group( array $args = [] ): object { return (object) [ 'id' => 4, 'name' => 'Board group', 'slug' => 'board', 'status' => 'public' ]; }
function bp_get_group_url( object $group ): string { return '/groups/' . (int) $group->id . '/'; }
function buddypress(): object { return (object) [ 'activity' => (object) [ 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ], 'groups' => (object) [ 'table_name' => 'wp_bp_groups', 'table_name_groupmeta' => 'wp_bp_groups_groupmeta' ] ]; }
function iarf_default_iana_timezone(): string { return 'UTC'; }
function iarf_is_valid_iana_timezone( mixed $timezone ): bool { return is_string( $timezone ) && in_array( $timezone, timezone_identifiers_list(), true ); }

/** @return array<int, array<string, mixed>> */
function meetings_utc_writes(): array { return $GLOBALS['wpdb']->writes; }

function meetings_utc_reset(): void { $GLOBALS['wpdb']->writes = []; }

/** The most recent write of the given kind on a table whose name ends with the suffix. */
function meetings_utc_write( string $tableSuffix, string $op ): ?array {
    $found = null;
    foreach ( meetings_utc_writes() as $write ) {
        if ( $write['op'] !== $op ) continue;
        $subject = 'query' === $op ? (string) ( $write['sql'] ?? '' ) : (string) ( $write['table'] ?? '' );
        if ( str_contains( $subject, $tableSuffix ) ) $found = $write;
    }
    return $found;
}

function meetings_utc_is_now( mixed $value ): bool {
    return is_string( $value )
        && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) === 1
        && abs( strtotime( $value . ' UTC' ) - time() ) <= 5;
}

/** A stamp inside the statement text, as the prepared SQL carries it. */
function meetings_utc_sql_stamp( string $sql, string $column ): ?string {
    return preg_match( '/\b' . preg_quote( $column, '/' ) . " = '([^']*)'/", $sql, $m ) === 1 ? $m[1] : null;
}

$failures = [];
$assertions = 0;

function meetings_utc_expect( string $name, bool $ok ): void {
    global $failures, $assertions;
    $assertions++;
    if ( ! $ok ) $failures[] = $name;
}

// The insert stamps created_at and updated_at in UTC for a caller that leaves them out.
function meetings_utc_case_meeting_create(): void {
    global $root;
    require_once $root . '/services/class-meeting-command-store.php';
    meetings_utc_reset();
    $store = new IARF_Meeting_Command_Store();
    $store->create( [ 'group_id' => 4, 'title' => 'Board', 'status' => 'scheduled', 'start_at' => '2027-01-10 10:00:00', 'timezone' => 'UTC', 'duration_minutes' => 60, 'created_by' => 3, 'updated_by' => 3 ] );
    $write = meetings_utc_write( 'iarf_group_meetings', 'insert' );
    meetings_utc_expect( 'meeting insert carries created_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['created_at'] ?? null ) );
    meetings_utc_expect( 'meeting insert carries updated_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

// A save leaves updated_at to the store, which stamps it in UTC.
function meetings_utc_case_meeting_save(): void {
    global $root;
    require_once $root . '/services/class-meeting-command-store.php';
    meetings_utc_reset();
    $meeting = (object) [ 'id' => 9, 'group_id' => 4, 'title' => 'Board', 'status' => 'scheduled', 'start_at' => '2027-01-10 10:00:00', 'scheduling_poll_id' => 0 ];
    ( new IARF_Meeting_Command_Store() )->save( $meeting, [ 'title' => 'Board, revised' ] );
    $write = meetings_utc_write( 'iarf_group_meetings', 'query' );
    $stamp = $write === null ? null : meetings_utc_sql_stamp( (string) $write['sql'], 'updated_at' );
    meetings_utc_expect( 'meeting save sets updated_at in UTC', $stamp !== null && meetings_utc_is_now( $stamp ) );
}

function meetings_utc_case_artifact_create(): void {
    global $root;
    require_once $root . '/services/class-meeting-artifact-command-store.php';
    meetings_utc_reset();
    ( new IARF_Meeting_Artifact_Command_Store() )->create( [ 'meeting_id' => 9, 'group_id' => 4, 'kind' => 'agenda', 'title' => 'Agenda', 'provider' => 'external', 'origin' => 'zoom_webhook' ] );
    $write = meetings_utc_write( 'iarf_group_meeting_artifacts', 'insert' );
    meetings_utc_expect( 'artefact insert carries created_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['created_at'] ?? null ) );
    meetings_utc_expect( 'artefact insert carries updated_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

function meetings_utc_case_artifact_save(): void {
    global $root;
    require_once $root . '/services/class-meeting-artifact-command-store.php';
    meetings_utc_reset();
    $expected = (object) [ 'id' => 7, 'meeting_id' => 9, 'group_id' => 4, 'title' => 'Agenda', 'provider' => 'external', 'origin' => 'zoom_webhook', 'file_id' => null, 'path' => null, 'media_object_uuid' => null, 'updated_at' => '2027-01-01 00:00:00' ];
    ( new IARF_Meeting_Artifact_Command_Store() )->save( $expected, [ 'title' => 'Agenda, revised' ] );
    $write = meetings_utc_write( 'iarf_group_meeting_artifacts', 'query' );
    $stamp = $write === null ? null : meetings_utc_sql_stamp( (string) $write['sql'], 'updated_at' );
    meetings_utc_expect( 'artefact save sets updated_at in UTC', $stamp !== null && meetings_utc_is_now( $stamp ) );
}

function meetings_utc_case_participants_initial(): void {
    global $root;
    require_once $root . '/services/class-meeting-participant-store.php';
    meetings_utc_reset();
    ( new IARF_Meeting_Participant_Store() )->insert_initial( 4, 9, [ 11, 12 ], 3 );
    $write = meetings_utc_write( 'iarf_group_meeting_participants', 'insert' );
    meetings_utc_expect( 'initial participant insert carries created_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['created_at'] ?? null ) );
    meetings_utc_expect( 'initial participant insert carries updated_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

function meetings_utc_case_calendar_preferences(): void {
    global $root;
    require_once $root . '/services/class-meeting-calendar-service.php';
    meetings_utc_reset();
    $service = ( new ReflectionClass( IARF_Meeting_Calendar_Service::class ) )->newInstanceWithoutConstructor();
    ( new ReflectionMethod( IARF_Meeting_Calendar_Service::class, 'save_preferences' ) )->invoke( $service, (object) [ 'id' => 9, 'group_id' => 4 ], [ 'export_to_calendar' => 1 ] );
    $write = meetings_utc_write( 'iarf_group_meetings', 'update' );
    meetings_utc_expect( 'calendar preferences save sets updated_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

function meetings_utc_case_activity_forget(): void {
    global $root;
    require_once $root . '/services/class-meeting-activity-service.php';
    meetings_utc_reset();
    IARF_Meeting_Activity_Service::forget_deleted_activities( [ (object) [ 'id' => 55, 'type' => 'new_group_meeting' ] ] );
    $write = meetings_utc_write( 'iarf_group_meetings', 'update' );
    meetings_utc_expect( 'forgotten activity clears the meeting with updated_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

function meetings_utc_case_type_create(): void {
    global $root;
    require_once $root . '/services/class-meetings-service.php';
    meetings_utc_reset();
    ( new IARF_Meetings_Service() )->save_type( 4, [ 'name' => 'Board' ] );
    $write = meetings_utc_write( 'iarf_group_meeting_types', 'insert' );
    meetings_utc_expect( 'meeting type insert carries created_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['created_at'] ?? null ) );
    meetings_utc_expect( 'meeting type insert carries updated_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

function meetings_utc_case_type_update(): void {
    global $root;
    require_once $root . '/services/class-meetings-service.php';
    meetings_utc_reset();
    ( new IARF_Meetings_Service() )->save_type( 4, [ 'name' => 'Board' ], 7 );
    $write = meetings_utc_write( 'iarf_group_meeting_types', 'update' );
    meetings_utc_expect( 'meeting type update carries updated_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

function meetings_utc_case_type_delete(): void {
    global $root;
    require_once $root . '/services/class-meetings-service.php';
    meetings_utc_reset();
    ( new IARF_Meetings_Service() )->delete_type( 4, 7 );
    $write = meetings_utc_write( 'iarf_group_meetings', 'update' );
    meetings_utc_expect( 'deleting a meeting type stamps the meetings it clears in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

function meetings_utc_case_poll_insert(): void {
    global $root;
    require_once $root . '/services/class-polls-service.php';
    meetings_utc_reset();
    ( new IARF_Polls_Service() )->insert_prepared_scheduler_poll( 4, 9, [ 'title' => 'Dates', 'description' => '', 'poll_options' => [ '2027-01-10 10:00:00' ], 'settings' => [], 'timezone' => 'UTC', 'slug' => 'dates' ], 3 );
    $write = meetings_utc_write( 'iarf_polls', 'insert' );
    meetings_utc_expect( 'scheduling poll insert carries created_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['created_at'] ?? null ) );
    meetings_utc_expect( 'scheduling poll insert carries updated_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

function meetings_utc_case_outbox_finish(): void {
    global $root;
    require_once $root . '/services/class-poll-completion-outbox.php';
    meetings_utc_reset();
    ( new ReflectionMethod( IARF_Poll_Completion_Outbox::class, 'finish' ) )->invoke( null, 5, 'lease-token', [ 'state' => 'done' ] );
    $write = meetings_utc_write( 'iarf_poll_completion_outbox', 'update' );
    meetings_utc_expect( 'outbox completion sets updated_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

function meetings_utc_case_outbox_heartbeat(): void {
    global $root;
    require_once $root . '/services/class-poll-completion-outbox.php';
    meetings_utc_reset();
    ( new ReflectionMethod( IARF_Poll_Completion_Outbox::class, 'heartbeat' ) )->invoke( null, 5, 'lease-token' );
    $sql = preg_replace( '/\s+/', ' ', (string) ( meetings_utc_write( 'iarf_poll_completion_outbox', 'query' )['sql'] ?? '' ) );
    meetings_utc_expect( 'outbox heartbeat stamps updated_at in UTC and keeps its lease condition', str_contains( $sql, "SET locked_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = 5 AND state = 'running' AND lease_token = 'lease-token'" ) );
}

function meetings_utc_case_artifact_job_state(): void {
    global $root;
    require_once $root . '/services/class-meeting-artifact-media-service.php';
    meetings_utc_reset();
    IARF_Meeting_Artifact_Media_Service::set_artifact_job_state( 5, 2, 'retry' );
    $write = meetings_utc_write( 'iarf_group_meeting_artifacts', 'update' );
    meetings_utc_expect( 'artefact job state carries updated_at in UTC', 2 === ( $write['data']['media_job_attempt'] ?? null ) && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
    meetings_utc_reset();
    ( new ReflectionMethod( IARF_Meeting_Artifact_Media_Service::class, 'update_artifact_derivative_fields' ) )->invoke( null, 5, [ 'derivative_status' => 'ready' ] );
    $write = meetings_utc_write( 'iarf_group_meeting_artifacts', 'update' );
    meetings_utc_expect( 'artefact derivative state carries updated_at in UTC', 'ready' === ( $write['data']['derivative_status'] ?? null ) && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

function meetings_utc_case_poll_links(): void {
    meetings_utc_reset();
    $GLOBALS['wpdb']->tablesExist = true;
    iarf_group_meetings_backfill_poll_links();
    $GLOBALS['wpdb']->tablesExist = false;
    $sql = (string) ( meetings_utc_write( 'iarf_group_meetings', 'query' )['sql'] ?? '' );
    meetings_utc_expect( 'linking a meeting to its poll stamps updated_at in UTC', str_contains( $sql, 'SET m.scheduling_poll_id = p.poll_id, m.updated_at = UTC_TIMESTAMP()' ) );
}

function meetings_utc_case_type_update_existing(): void {
    global $root;
    require_once $root . '/services/class-meetings-service.php';
    meetings_utc_reset();
    $GLOBALS['wpdb']->rows = [ 'iarf_group_meeting_types' => (object) [ 'id' => 7, 'group_id' => 4, 'name' => 'Board', 'slug' => 'board', 'color' => '#246FBD', 'description' => '', 'default_export_to_calendar' => 0, 'default_calendar_audience' => 'network_members', 'default_calendar_category_id' => 0, 'default_share_zoom' => 0, 'default_shared_artifacts' => '[]', 'sort_order' => 0 ] ];
    ( new IARF_Meetings_Service() )->save_type( 4, [ 'name' => 'Board' ], 7 );
    $GLOBALS['wpdb']->rows = [];
    $write = meetings_utc_write( 'iarf_group_meeting_types', 'update' );
    meetings_utc_expect( 'meeting type update carries updated_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

/** The meeting row a Group meeting read returns for group 4 and meeting 9, with optional overrides. */
function meetings_utc_meeting_row( array $overrides = [] ): object {
    $row = (object) [ 'id' => 9, 'group_id' => 4, 'type_id' => 0, 'title' => 'Board', 'description' => '', 'announcement' => '', 'status' => 'polling', 'start_at' => null, 'timezone' => 'UTC', 'duration_minutes' => 60, 'zoom_meeting_id' => '', 'zoom_join_url' => '', 'zoom_start_url' => '', 'zoom_passcode' => '', 'zoom_created' => 0, 'export_to_calendar' => 0, 'calendar_audience' => 'network_members', 'share_zoom_with_calendar' => 0, 'calendar_category_id' => 0, 'notify_all' => 0, 'notification_audience' => 'group', 'reminders_json' => '[]', 'publish_activity' => 0, 'created_by' => 3, 'updated_by' => 3, 'created_at' => '2027-01-01 00:00:00', 'updated_at' => '2027-01-01 00:00:00', 'activity_id' => 0, 'calendar_event_id' => 0, 'scheduled_poll_option' => '', 'scheduling_poll_id' => 0, 'storage_provider' => '', 'gdrive_parent_id' => '', 'gdrive_folder_id' => '', 'gdrive_folder_name' => '' ];
    foreach ( $overrides as $field => $value ) $row->{$field} = $value;
    return $row;
}

function meetings_utc_case_participants_replace(): void {
    global $root;
    require_once $root . '/services/class-meeting-participant-store.php';
    meetings_utc_reset();
    // The read after the audience write sees the new audience, as it would in the database.
    $GLOBALS['wpdb']->rows = [ 'iarf_group_meetings' => meetings_utc_meeting_row( [ 'notification_audience' => 'selected' ] ) ];
    ( new IARF_Meeting_Participant_Store() )->replace( 4, 9, [ 11 ], 3, 'selected' );
    $GLOBALS['wpdb']->rows = [];
    $audience = meetings_utc_write( 'iarf_group_meetings', 'update' );
    meetings_utc_expect( 'participant audience change stamps the meeting in UTC', $audience !== null && meetings_utc_is_now( $audience['data']['updated_at'] ?? null ) );
    $insert = meetings_utc_write( 'iarf_group_meeting_participants', 'query' );
    preg_match_all( "/'(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})'/", (string) ( $insert['sql'] ?? '' ), $stamps );
    $values = $stamps[1] ?? [];
    $allUtc = $values !== [] && array_reduce( $values, fn ( bool $ok, string $value ): bool => $ok && meetings_utc_is_now( $value ), true );
    meetings_utc_expect( 'participant replace writes created_at and updated_at in UTC', $insert !== null && count( $values ) >= 2 && $allUtc );
}

function meetings_utc_case_calendar_reference(): void {
    global $root;
    require_once $root . '/services/class-meeting-calendar-service.php';
    meetings_utc_reset();
    $service = ( new ReflectionClass( IARF_Meeting_Calendar_Service::class ) )->newInstanceWithoutConstructor();
    ( new ReflectionMethod( IARF_Meeting_Calendar_Service::class, 'write_reference' ) )->invoke( $service, (object) [ 'id' => 9, 'group_id' => 4 ], 0, 21, 1, 'stage', 0 );
    $write = meetings_utc_write( 'iarf_group_meetings', 'update' );
    meetings_utc_expect( 'calendar reference write sets updated_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

/**
 * The row as it stands after the last UPDATE of the table: its SET columns are applied to the base row,
 * as the database would hold them when the read happens.
 */
function meetings_utc_row_after_update( object $base, string $table ): object {
    $row = clone $base;
    foreach ( array_reverse( meetings_utc_writes() ) as $write ) {
        if ( 'query' !== $write['op'] || ! str_starts_with( (string) $write['sql'], 'UPDATE ' . $table . ' SET ' ) ) continue;
        $set = (string) preg_replace( '/^UPDATE \S+ SET | WHERE .*$/s', '', (string) $write['sql'] );
        preg_match_all( "/(\w+) = (?:'((?:[^'\\\\]|\\\\.)*)'|(\d+)|(NULL))/", $set, $pairs, PREG_SET_ORDER );
        foreach ( $pairs as $pair ) {
            if ( isset( $pair[4] ) && 'NULL' === $pair[4] ) {
                $value = null;
            } elseif ( isset( $pair[3] ) && '' !== $pair[3] ) {
                $value = (int) $pair[3];
            } else {
                $value = stripslashes( $pair[2] ?? '' );
            }
            $row->{$pair[1]} = $value;
        }
        break;
    }
    return $row;
}

/** A scheduling poll row with one option at 10:00 on 10 January 2027, UTC. */
function meetings_utc_poll_row( array $overrides = [] ): object {
    $options = [ [ 'value' => 'opt-1', 'start_at' => '2027-01-10 10:00:00', 'label' => 'Sunday 10:00' ] ];
    $row = (object) [ 'poll_id' => 3, 'meeting_id' => 9, 'bp_group_id' => 4, 'title' => 'Dates', 'description' => '', 'poll_options' => wp_json_encode( $options ), 'settings' => '{}', 'timezone' => 'UTC', 'slug' => 'dates', 'token' => 'token', 'status' => 'open', 'selected_option' => '', 'selected_start_at' => null, 'created_by' => 3, 'created_at' => '2027-01-01 00:00:00', 'updated_at' => '2027-01-01 00:00:00' ];
    foreach ( $overrides as $field => $value ) $row->{$field} = $value;
    return $row;
}

function meetings_utc_case_poll_call(): void {
    global $root;
    require_once $root . '/services/class-meetings-service.php';
    require_once $root . '/services/class-polls-service.php';
    meetings_utc_reset();
    $GLOBALS['wpdb']->rows = [
        'iarf_polls' => meetings_utc_poll_row(),
        'iarf_group_meetings' => [ meetings_utc_meeting_row( [ 'scheduling_poll_id' => 3 ] ), static fn ( string $query ): object => meetings_utc_row_after_update( meetings_utc_meeting_row( [ 'scheduling_poll_id' => 3 ] ), 'wp_iarf_group_meetings' ) ],
    ];
    ( new IARF_Polls_Service() )->call_scheduler_poll_date( 3, 'opt-1' );
    $GLOBALS['wpdb']->rows = [];
    $poll = meetings_utc_write( 'iarf_polls', 'update' );
    meetings_utc_expect( 'called poll stamps updated_at in UTC', $poll !== null && meetings_utc_is_now( $poll['data']['updated_at'] ?? null ) );
    $meeting = meetings_utc_write( 'iarf_group_meetings', 'query' );
    $stamp = $meeting === null ? null : meetings_utc_sql_stamp( (string) $meeting['sql'], 'updated_at' );
    meetings_utc_expect( 'calling a poll stamps the linked meeting updated_at in UTC', $stamp !== null && meetings_utc_is_now( $stamp ) );
}

function meetings_utc_case_poll_create(): void {
    global $root;
    require_once $root . '/services/class-meetings-service.php';
    require_once $root . '/services/class-polls-service.php';
    meetings_utc_reset();
    $GLOBALS['wpdb']->rows = [ 'iarf_group_meetings' => meetings_utc_meeting_row() ];
    ( new IARF_Polls_Service() )->create_scheduler_poll( [ 'bp_group_id' => 4, 'meeting_id' => 9, 'title' => 'Dates', 'description' => '', 'settings' => [ 'timezone' => 'UTC' ], 'poll_options' => [ '2027-01-10 10:00' ] ], 3, true );
    $GLOBALS['wpdb']->rows = [];
    $write = meetings_utc_write( 'iarf_polls', 'insert' );
    meetings_utc_expect( 'scheduling poll create carries created_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['created_at'] ?? null ) );
}

function meetings_utc_case_artifact_update_service(): void {
    global $root;
    require_once $root . '/services/class-meeting-artifact-command-service.php';
    meetings_utc_reset();
    $expected = (object) [ 'id' => 7, 'meeting_id' => 9, 'group_id' => 4, 'title' => 'Agenda', 'provider' => 'external', 'origin' => 'zoom_webhook', 'file_id' => null, 'path' => null, 'media_object_uuid' => null, 'updated_at' => '2027-01-01 00:00:00' ];
    ( new IARF_Meeting_Artifact_Command_Service() )->update( $expected, [ 'title' => 'Agenda, revised' ] );
    $write = meetings_utc_write( 'iarf_group_meeting_artifacts', 'query' );
    $stamp = $write === null ? null : meetings_utc_sql_stamp( (string) $write['sql'], 'updated_at' );
    meetings_utc_expect( 'artefact update through the service sets updated_at in UTC', $stamp !== null && meetings_utc_is_now( $stamp ) );
}

function meetings_utc_case_artifact_persist_service(): void {
    global $root;
    require_once $root . '/services/class-meeting-artifact-command-service.php';
    meetings_utc_reset();
    $meeting = (object) [ 'id' => 9, 'group_id' => 4 ];
    ( new ReflectionMethod( IARF_Meeting_Artifact_Command_Service::class, 'persist_new_artifact' ) )->invoke( ( new ReflectionClass( IARF_Meeting_Artifact_Command_Service::class ) )->newInstanceWithoutConstructor(), $meeting, [ 'kind' => 'agenda', 'title' => 'Agenda', 'provider' => 'external', 'origin' => 'zoom_webhook' ] );
    $write = meetings_utc_write( 'iarf_group_meeting_artifacts', 'insert' );
    meetings_utc_expect( 'artefact created by the service carries created_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['created_at'] ?? null ) );
}

function meetings_utc_case_recording(): void {
    global $root;
    require_once $root . '/meetings-core.php';
    meetings_utc_reset();
    $GLOBALS['wpdb']->rows = [ 'iarf_group_meetings' => (object) [ 'id' => 9, 'group_id' => 4 ] ];
    iarf_meetings_handle_zoom_recording_completed( 9, 'https://recordings.example.test/a' );
    $GLOBALS['wpdb']->rows = [];
    $write = meetings_utc_write( 'iarf_group_meeting_artifacts', 'insert' );
    meetings_utc_expect( 'zoom recording artefact carries created_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['created_at'] ?? null ) );
    meetings_utc_expect( 'zoom recording artefact carries updated_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

function meetings_utc_case_meeting_update(): void {
    global $root;
    require_once $root . '/services/class-meetings-service.php';
    meetings_utc_reset();
    $GLOBALS['wpdb']->rows = [ 'iarf_group_meetings' => [ meetings_utc_meeting_row(), static fn ( string $query ): object => meetings_utc_row_after_update( meetings_utc_meeting_row(), 'wp_iarf_group_meetings' ) ] ];
    ( new IARF_Meetings_Service() )->update_meeting( 4, 9, [ 'title' => 'Board, revised' ] );
    $GLOBALS['wpdb']->rows = [];
    $write = meetings_utc_write( 'iarf_group_meetings', 'query' );
    $stamp = $write === null ? null : meetings_utc_sql_stamp( (string) $write['sql'], 'updated_at' );
    meetings_utc_expect( 'meeting update stamps updated_at in UTC', $stamp !== null && meetings_utc_is_now( $stamp ) );
}

function meetings_utc_case_poll_reschedule(): void {
    global $root;
    require_once $root . '/services/class-meetings-service.php';
    require_once $root . '/services/class-polls-service.php';
    meetings_utc_reset();
    $called = [ 'status' => 'called', 'selected_option' => 'opt-1', 'selected_start_at' => '2027-01-10 09:00:00' ];
    $linked = [ 'status' => 'scheduled', 'start_at' => '2027-01-10 09:00:00', 'scheduled_poll_option' => 'opt-1', 'scheduling_poll_id' => 3 ];
    $GLOBALS['wpdb']->rows = [
        'iarf_polls' => [ meetings_utc_poll_row( $called ), static fn ( string $query ): object => meetings_utc_row_after_update( meetings_utc_poll_row( $called ), 'wp_iarf_polls' ) ],
        'iarf_group_meetings' => [ meetings_utc_meeting_row( $linked + [ 'scheduling_poll_id' => 3 ] ), static fn ( string $query ): object => meetings_utc_row_after_update( meetings_utc_meeting_row( $linked ), 'wp_iarf_group_meetings' ) ],
    ];
    ( new IARF_Polls_Service() )->reschedule_scheduler_poll( 3, [ 'poll_options' => [ '2027-01-17 10:00' ] ], 3 );
    $GLOBALS['wpdb']->rows = [];
    $poll = meetings_utc_write( 'iarf_polls', 'update' );
    meetings_utc_expect( 'rescheduled poll stamps updated_at in UTC', $poll !== null && meetings_utc_is_now( $poll['data']['updated_at'] ?? null ) );
    $meeting = meetings_utc_write( 'iarf_group_meetings', 'update' );
    meetings_utc_expect( 'rescheduling stamps the linked meeting updated_at in UTC', $meeting !== null && meetings_utc_is_now( $meeting['data']['updated_at'] ?? null ) );
}

function meetings_utc_case_activity_reference(): void {
    global $root;
    require_once $root . '/services/class-meeting-activity-service.php';
    meetings_utc_reset();
    // A linked activity: the reference (activity id and who and when) is written to the meeting row.
    $before = meetings_utc_meeting_row( [ 'activity_id' => 0 ] );
    $GLOBALS['wpdb']->rows = [ 'iarf_group_meetings' => static fn ( string $query ): object => meetings_utc_row_after_update( $before, 'wp_iarf_group_meetings' ) ];
    $service = ( new ReflectionClass( IARF_Meeting_Activity_Service::class ) )->newInstanceWithoutConstructor();
    $known = null;
    $args = [
        $before, 'wp_bp_activity', 4, 9, 0, 55, static fn (): int => 55, static fn ( array $prepared ): bool => true,
        [ 'updated_by' => 3, 'updated_at' => current_time( 'mysql', true ) ], false, &$known,
    ];
    ( new ReflectionMethod( IARF_Meeting_Activity_Service::class, 'prepare_admitted' ) )->invokeArgs( $service, $args );
    $GLOBALS['wpdb']->rows = [];
    $write = meetings_utc_write( 'iarf_group_meetings', 'query' );
    $stamp = $write === null ? null : meetings_utc_sql_stamp( (string) $write['sql'], 'updated_at' );
    meetings_utc_expect( 'activity reference stamps the meeting updated_at in UTC', $stamp !== null && meetings_utc_is_now( $stamp ) );
}

function meetings_utc_case_zoom_reconcile(): void {
    global $root;
    require_once $root . '/services/class-meeting-zoom-service.php';
    meetings_utc_reset();
    $before = meetings_utc_meeting_row( [ 'start_at' => '2099-01-10 10:00:00', 'status' => 'scheduled' ] );
    $GLOBALS['wpdb']->rows = [ 'iarf_group_meetings' => [ $before, static fn ( string $query ): object => meetings_utc_row_after_update( $before, 'wp_iarf_group_meetings' ) ] ];
    ( new IARF_Meeting_Zoom_Service() )->reconcile( $before, 'a1b2c3d4e5f6', null );
    $GLOBALS['wpdb']->rows = [];
    $write = meetings_utc_write( 'iarf_group_meetings', 'update' );
    meetings_utc_expect( 'zoom reconciliation sets updated_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

function meetings_utc_poll_response_row(): object {
    return (object) [ 'response_id' => 31, 'poll_id' => 3, 'participant_key' => 'guest:ann', 'participant_name' => 'Ann', 'selected_options' => wp_json_encode( [ '2027-01-10 10:00', '2027-01-17 10:00' ] ), 'none_available' => 0, 'created_at' => '2027-01-02 00:00:00', 'updated_at' => '2027-01-02 00:00:00' ];
}

function meetings_utc_case_poll_response(): void {
    global $root;
    require_once $root . '/services/class-polls-service.php';
    meetings_utc_reset();
    $GLOBALS['wpdb']->rows = [ 'iarf_polls' => meetings_utc_poll_row() ];
    // A guest response (user 0), so the participant key is the one the test sends.
    ( new IARF_Polls_Service() )->submit_scheduler_response( 3, [ 'participant_key' => 'ann', 'participant_name' => 'Ann', 'selected_options' => [ 'opt-1' ] ], 0, '' );
    $GLOBALS['wpdb']->rows = [];
    $write = meetings_utc_write( 'iarf_poll_responses', 'insert' );
    meetings_utc_expect( 'poll response insert carries created_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['created_at'] ?? null ) );
    meetings_utc_expect( 'poll response insert carries updated_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

function meetings_utc_case_poll_update(): void {
    global $root;
    require_once $root . '/services/class-polls-service.php';
    meetings_utc_reset();
    // Options in the shape the normaliser stores, so a kept date keeps its signature.
    $dates = [ '2027-01-10 10:00', '2027-01-17 10:00' ];
    $twoDates = [ 'poll_options' => wp_json_encode( array_map( static fn ( string $date ): array => [ 'value' => $date, 'label' => $date, 'start_at' => str_replace( ' ', 'T', $date ) . ':00+00:00', 'timezone' => 'UTC', 'date_only' => false ], $dates ) ) ];
    $GLOBALS['wpdb']->rows = [ 'iarf_polls' => [ meetings_utc_poll_row( $twoDates ), static fn ( string $query ): object => meetings_utc_row_after_update( meetings_utc_poll_row( $twoDates ), 'wp_iarf_polls' ) ] ];
    $GLOBALS['wpdb']->resultRows = [ 'iarf_poll_responses' => [ meetings_utc_poll_response_row() ] ];
    // The response chose two dates; dropping one of them rewrites the response with the date that remains.
    ( new IARF_Polls_Service() )->update_scheduler_poll( 3, [ 'poll_options' => [ '2027-01-10 10:00' ] ], 3 );
    $GLOBALS['wpdb']->rows = [];
    $GLOBALS['wpdb']->resultRows = [];
    $poll = meetings_utc_write( 'iarf_polls', 'update' );
    meetings_utc_expect( 'edited poll stamps updated_at in UTC', $poll !== null && meetings_utc_is_now( $poll['data']['updated_at'] ?? null ) );
    $response = meetings_utc_write( 'iarf_poll_responses', 'update' );
    meetings_utc_expect( 'edited poll response stamps updated_at in UTC', $response !== null && meetings_utc_is_now( $response['data']['updated_at'] ?? null ) );
}

function meetings_utc_case_agenda(): void {
    global $root;
    require_once $root . '/services/class-meeting-artifact-command-service.php';
    meetings_utc_reset();
    $service = ( new ReflectionClass( IARF_Meeting_Artifact_Command_Service::class ) )->newInstanceWithoutConstructor();
    $meeting = meetings_utc_meeting_row( [ 'description' => 'Agenda item one' ] );
    $result = ( new ReflectionMethod( IARF_Meeting_Artifact_Command_Service::class, 'create_agenda_locked' ) )->invoke( $service, $meeting, 0, [] );
    $write = meetings_utc_write( 'iarf_group_meeting_artifacts', 'insert' );
    meetings_utc_expect( 'agenda artefact carries created_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['created_at'] ?? null ) );
    meetings_utc_expect( 'agenda artefact carries updated_at in UTC', $write !== null && meetings_utc_is_now( $write['data']['updated_at'] ?? null ) );
}

$cases = [
    'meeting create' => 'meetings_utc_case_meeting_create',
    'meeting save' => 'meetings_utc_case_meeting_save',
    'artefact create' => 'meetings_utc_case_artifact_create',
    'artefact save' => 'meetings_utc_case_artifact_save',
    'initial participants' => 'meetings_utc_case_participants_initial',
    'calendar preferences' => 'meetings_utc_case_calendar_preferences',
    'forgotten activity' => 'meetings_utc_case_activity_forget',
    'meeting type create' => 'meetings_utc_case_type_create',
    'meeting type delete' => 'meetings_utc_case_type_delete',
    'scheduling poll insert' => 'meetings_utc_case_poll_insert',
    'outbox completion' => 'meetings_utc_case_outbox_finish',
    'outbox heartbeat' => 'meetings_utc_case_outbox_heartbeat',
    'artefact job state' => 'meetings_utc_case_artifact_job_state',
    'poll links' => 'meetings_utc_case_poll_links',
    'meeting type update (existing)' => 'meetings_utc_case_type_update_existing',
    'participant replace' => 'meetings_utc_case_participants_replace',
    'calendar reference' => 'meetings_utc_case_calendar_reference',
    'scheduling poll create' => 'meetings_utc_case_poll_create',
    'artefact update via service' => 'meetings_utc_case_artifact_update_service',
    'artefact persisted by service' => 'meetings_utc_case_artifact_persist_service',
    'zoom recording artefact' => 'meetings_utc_case_recording',
    'poll called' => 'meetings_utc_case_poll_call',
    'meeting update' => 'meetings_utc_case_meeting_update',
    'poll rescheduled' => 'meetings_utc_case_poll_reschedule',
    'activity reference' => 'meetings_utc_case_activity_reference',
    'zoom reconcile' => 'meetings_utc_case_zoom_reconcile',
    'poll response' => 'meetings_utc_case_poll_response',
    'poll update' => 'meetings_utc_case_poll_update',
    'agenda artefact' => 'meetings_utc_case_agenda',
];

foreach ( $cases as $label => $function ) {
    try {
        $function();
    } catch ( Throwable $throwable ) {
        $failures[] = $label . ' threw: ' . $throwable->getMessage();
    }
}

if ( $failures !== [] ) {
    fwrite( STDERR, "Meetings UTC writes failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Meetings UTC writes passed (' . $assertions . " checks).\n";
