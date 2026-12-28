<?php
/** Behaviour contract for meeting types: failed writes are reported, types stay within their group, and a partial update keeps what it does not send. */
declare( strict_types=1 );

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function absint( mixed $value ): int { return abs( (int) $value ); }
function sanitize_key( mixed $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_title( mixed $value ): string { return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $value ) ), '-' ); }
function sanitize_hex_color( mixed $value ): string { return preg_match( '/^#[0-9a-fA-F]{6}$/', (string) $value ) ? (string) $value : ''; }
function iarf_meetings_sanitize_audience( mixed $value ): string { return in_array( (string) $value, [ 'network_members', 'group_members' ], true ) ? (string) $value : 'network_members'; }
function iarf_meetings_sanitize_artifact_kind( mixed $value ): string { return sanitize_key( $value ); }
function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
function current_time( string $type ): string { unset( $type ); return '2026-12-25 10:00:00'; }
function get_current_user_id(): int { return 77; }
function iarf_meetings_user_can_manage_group( int $user_id, int $group_id ): bool { unset( $user_id, $group_id ); return true; }
function iarf_default_iana_timezone(): string { return 'UTC'; }
function groups_get_group( mixed $args = [] ): object { unset( $args ); return (object) [ 'id' => 42, 'slug' => 'trustees', 'name' => 'Trustees', 'status' => 'public' ]; }
function groups_get_groupmeta( int $group_id, string $key, bool $single = true ): string { unset( $group_id, $key, $single ); return '1'; }
function iarf_is_valid_iana_timezone( string $timezone ): bool { return in_array( $timezone, [ 'UTC', 'Europe/Warsaw' ], true ); }

/** Keeps meeting type rows and reports writes the way the database does: false, with the duplicate key named. */
final class Meeting_Type_Save_Test_WPDB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public bool $fail_next_write = false;
    public array $types = [];
    public array $meetings = [];
    public int $meeting_writes = 0;
    private int $next_id = 1;

    public function prepare( string $query, mixed ...$args ): array { return [ 'query' => $query, 'args' => $args ]; }
    public function get_var( mixed $prepared ): int { unset( $prepared ); return 0; }
    public function get_results( mixed $prepared ): array { unset( $prepared ); return []; }
    public function get_row( mixed $prepared ): ?object {
        $args = $prepared['args'];
        if ( str_contains( $prepared['query'], 'iarf_group_meetings m' ) ) {
            foreach ( $this->meetings as $row ) {
                if ( (int) $row['id'] === (int) $args[0] && (int) $row['group_id'] === (int) $args[1] ) return (object) $row;
            }
            return null;
        }
        foreach ( $this->types as $row ) {
            if ( (int) $row['id'] !== (int) $args[0] ) continue;
            if ( str_contains( $prepared['query'], 'group_id = %d' ) && (int) $row['group_id'] !== (int) $args[1] ) continue;
            return (object) $row;
        }
        return null;
    }
    public function insert( string $table, array $data ): int|false {
        unset( $table );
        $this->last_error = '';
        if ( $this->write_fails() ) return false;
        if ( $this->slug_taken( (int) $data['group_id'], (string) $data['slug'], 0 ) ) return $this->duplicate( $data['slug'] );
        $this->insert_id = $this->next_id++;
        $this->types[ $this->insert_id ] = array_merge( [ 'id' => $this->insert_id ], $data );
        return 1;
    }
    public function update( string $table, array $data, array $where ): int|false {
        $this->last_error = '';
        if ( str_contains( $table, 'group_meetings' ) ) {
            $this->meeting_writes++;
            return 1;
        }
        if ( $this->write_fails() ) return false;
        $id = (int) $where['id'];
        $group_id = (int) $where['group_id'];
        if ( ! isset( $this->types[ $id ] ) || (int) $this->types[ $id ]['group_id'] !== $group_id ) return 0;
        if ( $this->slug_taken( $group_id, (string) $data['slug'], $id ) ) return $this->duplicate( $data['slug'] );
        $this->types[ $id ] = array_merge( $this->types[ $id ], $data );
        return 1;
    }
    private function write_fails(): bool {
        if ( ! $this->fail_next_write ) return false;
        $this->fail_next_write = false;
        $this->last_error = 'Lost connection to MySQL server during query';
        return true;
    }
    private function duplicate( string $slug ): false {
        $this->last_error = "Duplicate entry '{$slug}' for key 'group_slug'";
        return false;
    }
    private function slug_taken( int $group_id, string $slug, int $except_id ): bool {
        foreach ( $this->types as $row ) {
            if ( (int) $row['group_id'] === $group_id && $row['slug'] === $slug && (int) $row['id'] !== $except_id ) return true;
        }
        return false;
    }
}

$GLOBALS['wpdb'] = new Meeting_Type_Save_Test_WPDB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meetings-service.php';

function meeting_type_save_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Meeting type save test failed: {$message}\n" );
        exit( 1 );
    }
}

$service = new IARF_Meetings_Service();
$full = [
    'name'                       => 'Board',
    'color'                      => '#112233',
    'description'                => 'Monthly trustees',
    'default_export_to_calendar' => true,
    'default_calendar_audience'  => 'group_members',
    'default_share_zoom'         => true,
    'default_shared_artifacts'   => [ 'docs' ],
    'sort_order'                 => 4,
];

$board = $service->save_type( 42, $full );
meeting_type_save_assert( is_array( $board ) && 'Board' === $board['name'] && 42 === $board['group_id'], 'a new type is returned as saved' );
$board_id = $board['id'];

$duplicate = $service->save_type( 42, [ 'name' => 'Board' ] );
meeting_type_save_assert( is_wp_error( $duplicate ) && 'meeting_type_name_used' === $duplicate->get_error_code(), 'a name already used in the group is refused with its own error, not answered as saved' );
meeting_type_save_assert( is_array( $service->save_type( 43, [ 'name' => 'Board' ] ) ), 'the same name is still free in another group' );

$GLOBALS['wpdb']->fail_next_write = true;
$failed = $service->save_type( 42, [ 'name' => 'Choir' ] );
meeting_type_save_assert( is_wp_error( $failed ) && 'meeting_type_save_failed' === $failed->get_error_code(), 'a write the database refuses is reported as a failure' );

$other_group_type = $service->save_type( 43, [ 'name' => 'Other group' ] );
$other_group_id = $other_group_type['id'];
$cross_group_read = $service->save_type( 42, [], $other_group_id );
meeting_type_save_assert( is_wp_error( $cross_group_read ) && 'meeting_type_not_found' === $cross_group_read->get_error_code(), 'a type of another group is answered as not found' );
$cross_group_write = $service->save_type( 42, [ 'name' => 'Taken over' ], $other_group_id );
meeting_type_save_assert( is_wp_error( $cross_group_write ) && 'meeting_type_not_found' === $cross_group_write->get_error_code(), 'a type of another group cannot be changed through this group' );
meeting_type_save_assert( 'Other group' === $GLOBALS['wpdb']->types[ $other_group_id ]['name'], 'the other group keeps its type unchanged' );

$missing = $service->save_type( 42, [ 'name' => 'Gone' ], 9999 );
meeting_type_save_assert( is_wp_error( $missing ) && 'meeting_type_not_found' === $missing->get_error_code(), 'an unknown type id is answered as not found' );

// A partial update changes what was sent and nothing else.
$renamed = $service->save_type( 42, [ 'name' => 'Trustees' ], $board_id );
meeting_type_save_assert( ! is_wp_error( $renamed ) && 'Trustees' === $renamed['name'], 'a request with only a name renames the type' );
meeting_type_save_assert( 'trustees' === $renamed['slug'] && '#112233' === $renamed['color'] && 'Monthly trustees' === $renamed['description'], 'renaming follows the name into the slug and keeps colour and description' );
meeting_type_save_assert( true === $renamed['default_export_to_calendar'] && 'group_members' === $renamed['default_calendar_audience'] && true === $renamed['default_share_zoom'], 'renaming keeps the calendar, Zoom and audience defaults' );
meeting_type_save_assert( [ 'docs' ] === $renamed['default_shared_artifacts'] && 4 === $renamed['sort_order'], 'renaming keeps the shared artefacts and sort order' );

$recoloured = $service->save_type( 42, [ 'color' => '#445566' ], $board_id );
meeting_type_save_assert( ! is_wp_error( $recoloured ) && '#445566' === $recoloured['color'] && 'Trustees' === $recoloured['name'], 'a request without a name is not refused and keeps the stored name' );
meeting_type_save_assert( 'Monthly trustees' === $recoloured['description'] && 4 === $recoloured['sort_order'], 'recolouring keeps every setting that was not sent' );

$blank_name = $service->save_type( 42, [ 'name' => '' ], $board_id );
meeting_type_save_assert( is_wp_error( $blank_name ) && 'missing_name' === $blank_name->get_error_code(), 'a name sent as blank is still refused' );
$create_without_name = $service->save_type( 42, [ 'color' => '#445566' ] );
meeting_type_save_assert( is_wp_error( $create_without_name ) && 'missing_name' === $create_without_name->get_error_code(), 'a new type still needs a name' );

$service->save_type( 42, [ 'name' => 'Choir' ] );
$clash = $service->save_type( 42, [ 'name' => 'Choir' ], $board_id );
meeting_type_save_assert( is_wp_error( $clash ) && 'meeting_type_name_used' === $clash->get_error_code(), 'renaming onto a name in use is refused' );
meeting_type_save_assert( 'Trustees' === $GLOBALS['wpdb']->types[ $board_id ]['name'], 'a refused rename leaves the stored name in place' );

// A meeting uses only a type of its own group, when it is created or changed.
$GLOBALS['wpdb']->meetings[5] = [
    'id' => 5, 'group_id' => 42, 'type_id' => 0, 'title' => 'Board', 'description' => '', 'announcement' => '',
    'status' => 'scheduled', 'start_at' => '2099-01-01 10:00:00', 'timezone' => 'UTC', 'duration_minutes' => 60,
    'scheduling_poll_id' => 0, 'scheduled_poll_option' => '', 'zoom_meeting_id' => '', 'zoom_join_url' => '',
    'zoom_passcode' => '', 'zoom_created' => 0, 'storage_provider' => '', 'gdrive_parent_id' => '', 'gdrive_folder_id' => '', 'gdrive_folder_name' => '',
];
$foreign_type = $service->save_type( 43, [ 'name' => 'Foreign' ] );
$writes_before = $GLOBALS['wpdb']->meeting_writes;
$foreign_update = $service->update_meeting( 42, 5, [ 'type_id' => $foreign_type['id'] ] );
meeting_type_save_assert( is_wp_error( $foreign_update ) && 'invalid_meeting_type' === $foreign_update->get_error_code(), 'a meeting cannot be moved to a type of another group' );
meeting_type_save_assert( $writes_before === $GLOBALS['wpdb']->meeting_writes, 'a refused type change writes nothing to the meeting' );
$foreign_create = $service->create_meeting( 42, [ 'title' => 'New meeting', 'start_at' => '2099-02-01T10:00:00Z', 'timezone' => 'UTC', 'type_id' => $foreign_type['id'] ] );
meeting_type_save_assert( is_wp_error( $foreign_create ) && 'invalid_meeting_type' === $foreign_create->get_error_code(), 'a new meeting cannot use a type of another group' );

echo "Meeting type tests passed.\n";
