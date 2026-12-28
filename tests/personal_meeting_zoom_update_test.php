<?php
/** Behaviour contract for the Zoom fields of a private meeting update. */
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
function get_current_user_id(): int { return 0; }
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function esc_url_raw( mixed $value ): string { return trim( (string) $value ); }
function wp_parse_url( string $url, int $component = -1 ): mixed { return parse_url( $url, $component ); }
function current_time( string $type, bool $gmt = false ): string { unset( $type, $gmt ); return gmdate( 'Y-m-d H:i:s' ); }
function do_action( mixed ...$args ): void {}
function get_userdata( int $user_id ): ?object { return $user_id > 0 ? (object) [ 'display_name' => 'Member ' . $user_id ] : null; }

final class IARF_Personal_Meetings_Migration {
    public static function schema_ready(): bool { return true; }
    public static function tables(): array {
        return [
            'meetings'     => 'wp_iarf_personal_meetings',
            'participants' => 'wp_iarf_personal_meeting_participants',
            'artifacts'    => 'wp_iarf_personal_meeting_artifacts',
            'zoom_cleanup' => 'wp_iarf_personal_meeting_zoom_cleanup',
        ];
    }
}

/** Stores the meeting rows the service reads and writes, keyed by id. */
final class Personal_Update_Test_WPDB {
    public string $prefix = 'wp_';
    public array $meetings = [];
    public array $participants = [];

    public function prepare( string $query, mixed ...$args ): array { return [ 'query' => $query, 'args' => $args ]; }
    public function get_row( mixed $prepared ): ?object {
        $id = (int) $prepared['args'][0];
        return isset( $this->meetings[ $id ] ) ? (object) $this->meetings[ $id ] : null;
    }
    public function get_results( mixed $prepared ): array {
        // Only the participant list is read as rows here: current participants of one meeting.
        if ( ! str_contains( (string) $prepared['query'], 'personal_meeting_participants' ) ) return [];
        $id = (int) $prepared['args'][0];
        $rows = array_filter( $this->participants, static fn( array $row ): bool => (int) $row['meeting_id'] === $id && in_array( $row['status'], [ 'invited', 'accepted', 'active' ], true ) );
        return array_map( static fn( array $row ): object => (object) $row, array_values( $rows ) );
    }
    public function get_var( mixed $prepared ): int {
        // Membership check for a viewer: a current participant of the meeting, by meeting id and user id.
        if ( ! str_contains( (string) $prepared['query'], 'personal_meeting_participants' ) ) return 0;
        [ $meeting_id, $user_id ] = [ (int) $prepared['args'][0], (int) $prepared['args'][1] ];
        foreach ( $this->participants as $row ) {
            if ( (int) $row['meeting_id'] === $meeting_id && (int) $row['user_id'] === $user_id && in_array( $row['status'], [ 'invited', 'accepted', 'active' ], true ) ) return 1;
        }
        return 0;
    }
    public function update( string $table, array $data, array $where, array $format = [], array $where_format = [] ): int|false {
        unset( $table, $format, $where_format );
        $id = (int) $where['id'];
        if ( ! isset( $this->meetings[ $id ] ) ) return 0;
        $this->meetings[ $id ] = array_merge( $this->meetings[ $id ], $data );
        return 1;
    }
}

/** The provider call is the only effect a manual-link change may have; the test records it. */
class IARF_LMS_Zoom_Service {
    public static array $deleted = [];
    public function delete_meeting( string $meeting_id ): bool {
        self::$deleted[] = $meeting_id;
        return true;
    }
}

$GLOBALS['wpdb'] = new Personal_Update_Test_WPDB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-meetings-service.php';

function personal_update_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Private meeting Zoom update test failed: {$message}\n" );
        exit( 1 );
    }
}

function personal_meeting_row( array $overrides ): array {
    $now = gmdate( 'Y-m-d H:i:s', time() - 3600 );
    return array_merge( [
        'id'               => 7,
        'owner_user_id'    => 42,
        'title'            => 'Board preparation',
        'description'      => '',
        'agenda'           => '',
        'status'           => 'scheduled',
        'start_at'         => gmdate( 'Y-m-d H:i:s', time() + 86400 ),
        'timezone'         => 'UTC',
        'duration_minutes' => 60,
        'zoom_meeting_id'  => '',
        'zoom_join_url'    => 'https://example.test/join/manual',
        'zoom_start_url'   => '',
        'zoom_passcode'    => 'old-passcode',
        'zoom_created'     => 0,
        'zoom_effect_key'  => null,
        'created_at'       => $now,
        'updated_at'       => $now,
    ], $overrides );
}

$service = new IARF_Personal_Meetings_Service();
$owner = 42;

// A meeting with a manual link: a passcode sent alone keeps the stored link.
$GLOBALS['wpdb']->meetings[7] = personal_meeting_row( [] );
$passcode_only = $service->update( 7, [ 'zoom_passcode' => 'new-passcode' ], $owner );
personal_update_assert( ! is_wp_error( $passcode_only ), 'a passcode-only update succeeds' );
personal_update_assert( 'https://example.test/join/manual' === $GLOBALS['wpdb']->meetings[7]['zoom_join_url'], 'a passcode-only update keeps the stored join link' );
personal_update_assert( 'new-passcode' === $GLOBALS['wpdb']->meetings[7]['zoom_passcode'], 'the passcode that was sent is stored' );

// A link sent alone keeps the passcode stored with it.
$link_only = $service->update( 7, [ 'zoom_join_url' => 'https://example.test/join/next' ], $owner );
personal_update_assert( ! is_wp_error( $link_only ), 'a join-link-only update succeeds' );
personal_update_assert( 'https://example.test/join/next' === $GLOBALS['wpdb']->meetings[7]['zoom_join_url'], 'the join link that was sent is stored' );
personal_update_assert( 'new-passcode' === $GLOBALS['wpdb']->meetings[7]['zoom_passcode'], 'a join-link-only update keeps the stored passcode' );

// A generated Zoom meeting: values that are the same as stored change nothing at Zoom.
$GLOBALS['wpdb']->meetings[8] = personal_meeting_row( [
    'id'              => 8,
    'zoom_meeting_id' => '985001',
    'zoom_join_url'   => 'https://us02web.zoom.us/j/985001',
    'zoom_passcode'   => '',
    'zoom_created'    => 1,
    'zoom_effect_key' => 'effect-8',
] );
$unchanged = $service->update( 8, [ 'zoom_join_url' => 'https://us02web.zoom.us/j/985001', 'zoom_passcode' => '' ], $owner );
personal_update_assert( ! is_wp_error( $unchanged ), 'resending the stored values of a generated meeting succeeds' );
personal_update_assert( [] === IARF_LMS_Zoom_Service::$deleted, 'resending the stored values does not delete the Zoom meeting' );
personal_update_assert( 1 === $GLOBALS['wpdb']->meetings[8]['zoom_created'], 'the generated meeting is still generated after resending its values' );

// Changing a generated meeting's Zoom details needs the explicit flag.
$passcode_without_flag = $service->update( 8, [ 'zoom_passcode' => 'typed-by-client' ], $owner );
personal_update_assert( is_wp_error( $passcode_without_flag ) && 'generated_zoom_replacement_required' === $passcode_without_flag->get_error_code(), 'a passcode change to a generated meeting is refused without the flag' );
$link_without_flag = $service->update( 8, [ 'zoom_join_url' => 'https://example.test/join/other' ], $owner );
personal_update_assert( is_wp_error( $link_without_flag ) && 'generated_zoom_replacement_required' === $link_without_flag->get_error_code(), 'a link change to a generated meeting is refused without the flag' );
personal_update_assert( [] === IARF_LMS_Zoom_Service::$deleted && 1 === $GLOBALS['wpdb']->meetings[8]['zoom_created'], 'a refused replacement neither deletes the Zoom meeting nor changes the row' );

$flag_without_link = $service->update( 8, [ 'zoom_passcode' => 'typed-by-client', 'replace_generated_zoom' => true ], $owner );
personal_update_assert( is_wp_error( $flag_without_link ) && 'generated_zoom_replacement_link_required' === $flag_without_link->get_error_code(),'replacing a generated meeting requires the link that replaces it' );
personal_update_assert( [] === IARF_LMS_Zoom_Service::$deleted, 'a replacement without a link does not delete the Zoom meeting' );

$replaced = $service->update( 8, [ 'zoom_join_url' => 'https://example.test/join/other', 'zoom_passcode' => 'replacement', 'replace_generated_zoom' => true ], $owner );
personal_update_assert( ! is_wp_error( $replaced ), 'an explicit replacement succeeds' );
personal_update_assert( [ '985001' ] === IARF_LMS_Zoom_Service::$deleted, 'an explicit replacement deletes the generated Zoom meeting once' );
personal_update_assert( 0 === $GLOBALS['wpdb']->meetings[8]['zoom_created'] && '' === $GLOBALS['wpdb']->meetings[8]['zoom_meeting_id'], 'the meeting no longer refers to the deleted Zoom meeting' );
personal_update_assert( 'https://example.test/join/other' === $GLOBALS['wpdb']->meetings[8]['zoom_join_url'] && 'replacement' === $GLOBALS['wpdb']->meetings[8]['zoom_passcode'], 'the replacement link and passcode are stored' );

// The owner of a private meeting sees its current participants, by name and status only; a viewer who is not the owner does not.
$GLOBALS['wpdb']->meetings[8]['status'] = 'scheduled';
$GLOBALS['wpdb']->participants = [
    [ 'meeting_id' => 8, 'user_id' => 14, 'role' => 'participant', 'status' => 'accepted', 'invited_by' => $owner ],
    [ 'meeting_id' => 8, 'user_id' => 15, 'role' => 'participant', 'status' => 'removed', 'invited_by' => $owner ],
];
$owned = $service->get( 8, $owner );
personal_update_assert( is_array( $owned ) && [ [ 'user_id' => 14, 'name' => 'Member 14', 'status' => 'accepted' ] ] === $owned['participants'], 'the owner sees each current participant with its name and status only' );
$viewed = $service->get( 8, 14 );
personal_update_assert( is_array( $viewed ) && ! array_key_exists( 'participants', $viewed ), 'a viewer who is not the owner does not get the participant list' );

echo "Private meeting Zoom update tests passed.\n";
