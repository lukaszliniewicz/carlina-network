<?php
/** Behaviour contract for the notices a private meeting sends when it moves, is cancelled or loses a person. */
declare( strict_types=1 );

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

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
function sanitize_key( mixed $value ): string { return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function esc_url_raw( mixed $value ): string { return trim( (string) $value ); }
function wp_kses_post( mixed $value ): string { return (string) $value; }
function wp_parse_url( string $url, int $component = -1 ): mixed { return parse_url( $url, $component ); }
function current_time( string $type, bool $gmt = false ): string { unset( $type, $gmt ); return gmdate( 'Y-m-d H:i:s' ); }
function bp_core_current_time(): string { return gmdate( 'Y-m-d H:i:s' ); }
function get_userdata( int $user_id ): ?object { return $user_id > 0 ? (object) [ 'display_name' => 'Member ' . $user_id ] : null; }
function iarf_is_valid_iana_timezone( string $zone ): bool { return in_array( $zone, timezone_identifiers_list(), true ); }
/** Reader 2 keeps a Warsaw calendar; every other reader falls back to UTC. */
function iarf_digest_user_timezone( int $user_id ): DateTimeZone { return new DateTimeZone( 2 === $user_id ? 'Europe/Warsaw' : 'UTC' ); }
function wp_date( string $format, ?int $timestamp = null, ?DateTimeZone $timezone = null ): string {
    return ( new DateTimeImmutable( '@' . ( $timestamp ?? time() ) ) )->setTimezone( $timezone ?? new DateTimeZone( 'UTC' ) )->format( $format );
}

$GLOBALS['test_actions'] = [];
function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    unset( $priority, $accepted_args );
    $GLOBALS['test_actions'][ $hook ][] = $callback;
    return true;
}
function do_action( string $hook, mixed ...$args ): void {
    foreach ( $GLOBALS['test_actions'][ $hook ] ?? [] as $callback ) {
        $callback( ...$args );
    }
}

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
final class IARF_Personal_Data_Register { public const PAGE_SIZE = 50; }
final class IARF_Personal_Data_Support {
    public static function erase_result( $removed, $retained, array $messages, $done ): array {
        return [ 'removed' => (bool) $removed, 'retained' => (bool) $retained, 'messages' => $messages, 'done' => (bool) $done ];
    }
    public static function export_result( array $data, $done ): array { return [ 'data' => $data, 'done' => (bool) $done ]; }
    public static function append_export_rows( array &$items, &$done, array $rows, $group_id, $group_label, $item_prefix, $id_column = 'id' ): void {
        unset( $group_label );
        foreach ( $rows as $row ) {
            $items[] = [ 'group' => $group_id, 'name' => $item_prefix . $row[ $id_column ], 'data' => $row ];
        }
    }
}

/** BuddyPress notifications, as far as the notices use them. Deleting by id runs the before-delete hook, as BuddyPress does. */
final class BP_Notifications_Notification {
    public static function get( array $args ): array {
        $found = [];
        foreach ( $GLOBALS['notices'] as $notice ) {
            if ( self::matches( $notice, $args ) ) $found[] = (object) $notice;
        }
        return $found;
    }
    private static function matches( array $notice, array $args ): bool {
        foreach ( $args as $field => $value ) {
            $ok = match ( $field ) {
                'id'               => in_array( (int) $notice['id'], array_map( 'intval', (array) $value ), true ),
                'component_action' => in_array( $notice['component_action'], (array) $value, true ),
                'is_new'           => (int) $notice['is_new'] === (int) $value,
                default            => (string) $notice[ $field ] === (string) $value,
            };
            if ( ! $ok ) return false;
        }
        return true;
    }
}
function bp_notifications_add_notification( array $args ): int|false {
    $id = ++$GLOBALS['notice_seq'];
    $GLOBALS['notices'][ $id ] = [
        'id'                => $id,
        'user_id'           => (int) $args['user_id'],
        'item_id'           => (int) $args['item_id'],
        'secondary_item_id' => (int) $args['secondary_item_id'],
        'component_name'    => (string) $args['component_name'],
        'component_action'  => (string) $args['component_action'],
        'is_new'            => (int) $args['is_new'],
    ];
    return $id;
}
function bp_notifications_delete_notifications_by_ids( array $ids ): int {
    $ids = array_map( 'intval', $ids );
    do_action( 'bp_notification_before_delete', [ 'id' => $ids ] );
    foreach ( $ids as $id ) unset( $GLOBALS['notices'][ $id ] );
    return count( $ids );
}
function bp_notifications_add_meta( int $notification_id, string $key, mixed $value, bool $unique = false ): bool {
    unset( $unique );
    $GLOBALS['notice_meta'][ $notification_id ][ $key ] = (string) $value;
    return true;
}
function bp_notifications_get_meta( int $notification_id, string $key = '', bool $single = true ): mixed {
    unset( $single );
    return $GLOBALS['notice_meta'][ $notification_id ][ $key ] ?? '';
}
function bp_notifications_delete_meta( int $notification_id, string $key = '' ): bool {
    if ( '' === $key ) unset( $GLOBALS['notice_meta'][ $notification_id ] );
    else unset( $GLOBALS['notice_meta'][ $notification_id ][ $key ] );
    return true;
}

/** The meeting and participant rows the service reads and writes, plus the BuddyPress meta cleanup the notices run. */
final class Notice_Test_WPDB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $meetings = [];
    public array $participants = [];
    public bool $fail_participant_delete = false;

    /** Like WordPress, the values may come as one array or as separate arguments. */
    public function prepare( string $query, mixed ...$args ): array {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        return [ 'query' => $query, 'args' => $args ];
    }

    public function get_row( mixed $prepared ): ?object {
        $id = (int) $prepared['args'][0];
        return isset( $this->meetings[ $id ] ) ? (object) $this->meetings[ $id ] : null;
    }

    public function get_var( mixed $prepared ): int {
        $query = (string) $prepared['query'];
        if ( str_contains( $query, 'GET_LOCK' ) || str_contains( $query, 'RELEASE_LOCK' ) ) return 1;
        [ $meeting_id, $user_id ] = array_map( 'intval', $prepared['args'] );
        foreach ( $this->participants as $row ) {
            if ( (int) $row['meeting_id'] === $meeting_id && (int) $row['user_id'] === $user_id && $this->is_active( $row ) ) return 1;
        }
        return 0;
    }

    public function get_col( mixed $prepared ): array {
        $meeting_id = (int) $prepared['args'][0];
        $ids = [];
        foreach ( $this->participants as $row ) {
            if ( (int) $row['meeting_id'] === $meeting_id && $this->is_active( $row ) ) $ids[] = (string) $row['user_id'];
        }
        return $ids;
    }

    public function get_results( mixed $prepared, string $output = '' ): array {
        $query = (string) $prepared['query'];
        if ( str_contains( $query, 'personal_meeting_artifacts' ) ) return [];
        if ( str_starts_with( ltrim( $query ), 'SELECT id, component_action' ) ) {
            // The export of meeting notices: the member's notifications of the two notice kinds.
            $user_id = (int) $prepared['args'][1];
            $rows    = [];
            foreach ( $GLOBALS['notices'] as $notice ) {
                if ( $notice['user_id'] === $user_id && in_array( $notice['component_action'], [ IARF_Personal_Meeting_Notices::MOVED, IARF_Personal_Meeting_Notices::CANCELLED ], true ) ) {
                    $rows[] = [ 'id' => $notice['id'], 'component_action' => $notice['component_action'], 'date_notified' => '' ];
                }
            }
            return 'ARRAY_A' === $output ? $rows : array_map( static fn( array $row ): object => (object) $row, $rows );
        }
        $meeting_id = (int) $prepared['args'][0];
        $rows       = [];
        foreach ( $this->participants as $row ) {
            if ( (int) $row['meeting_id'] === $meeting_id && $this->is_active( $row ) ) $rows[] = (object) $row;
        }
        return $rows;
    }

    public function update( string $table, array $data, array $where ): int|false {
        if ( 'wp_iarf_personal_meetings' !== $table ) return 1;
        $id = (int) $where['id'];
        if ( ! isset( $this->meetings[ $id ] ) ) return 0;
        if ( isset( $where['status'] ) && $this->meetings[ $id ]['status'] !== $where['status'] ) return 0;
        $this->meetings[ $id ] = array_merge( $this->meetings[ $id ], $data );
        return 1;
    }

    public function delete( string $table, array $where ): int|false {
        if ( 'wp_iarf_personal_meeting_participants' === $table ) {
            if ( $this->fail_participant_delete ) return false;
            $before             = count( $this->participants );
            $this->participants = array_values( array_filter( $this->participants, static fn( array $row ): bool => (int) $row['meeting_id'] !== (int) $where['meeting_id'] ) );
            return $before - count( $this->participants );
        }
        if ( 'wp_iarf_personal_meetings' === $table ) {
            unset( $this->meetings[ (int) $where['id'] ] );
            return 1;
        }
        return 0;
    }

    public function query( mixed $prepared ): int|false {
        if ( is_string( $prepared ) ) return 1;
        $query = ltrim( (string) $prepared['query'] );
        $args  = $prepared['args'];
        if ( str_starts_with( $query, 'INSERT INTO wp_iarf_personal_meeting_participants' ) ) {
            [ $meeting_id, $user_id, $actor_id ] = array_map( 'intval', array_slice( $args, 0, 3 ) );
            foreach ( array_keys( $this->participants ) as $index ) {
                $row = $this->participants[ $index ];
                if ( (int) $row['meeting_id'] === $meeting_id && (int) $row['user_id'] === $user_id ) {
                    $this->participants[ $index ]['status']     = 'invited';
                    $this->participants[ $index ]['invited_by'] = $actor_id;
                    return 1;
                }
            }
            $this->participants[] = [ 'meeting_id' => $meeting_id, 'user_id' => $user_id, 'role' => 'invitee', 'status' => 'invited', 'invited_by' => $actor_id ];
            return 1;
        }
        if ( str_contains( $query, "SET status='revoked'" ) ) {
            $meeting_id = (int) $args[1];
            $users      = array_map( 'intval', array_slice( $args, 2 ) );
            $changed    = 0;
            foreach ( array_keys( $this->participants ) as $index ) {
                $row = $this->participants[ $index ];
                if ( (int) $row['meeting_id'] === $meeting_id && in_array( (int) $row['user_id'], $users, true ) ) {
                    $this->participants[ $index ]['status'] = 'revoked';
                    $changed++;
                }
            }
            return $changed;
        }
        if ( str_starts_with( $query, 'DELETE FROM' ) ) {
            // Arguments: meta table, the two meta keys, notifications table, the member.
            [ , $title_key, $start_key, , $user_id ] = $args;
            $removed = 0;
            foreach ( $GLOBALS['notices'] as $id => $notice ) {
                if ( (int) $notice['user_id'] !== (int) $user_id ) continue;
                foreach ( [ $title_key, $start_key ] as $key ) {
                    if ( isset( $GLOBALS['notice_meta'][ $id ][ $key ] ) ) {
                        unset( $GLOBALS['notice_meta'][ $id ][ $key ] );
                        $removed++;
                    }
                }
            }
            return $removed;
        }
        return 1;
    }

    private function is_active( array $row ): bool {
        return in_array( $row['status'], [ 'invited', 'accepted', 'active' ], true );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-meeting-notices.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-meetings-service.php';

add_action( 'bp_notification_before_delete', [ 'IARF_Personal_Meeting_Notices', 'forget_meta_before_delete' ] );
$GLOBALS['wpdb']       = new Notice_Test_WPDB();
$GLOBALS['notices']    = [];
$GLOBALS['notice_meta'] = [];
$GLOBALS['notice_seq'] = 0;

function notice_assert( bool $condition, string $message ): void {
    if ( $condition ) return;
    fwrite( STDERR, "Private meeting notice test failed: {$message}\n" );
    exit( 1 );
}
/** @return array<int, array<string, mixed>> */
function notices_of( int $user_id, int $meeting_id, string $action ): array {
    return array_values( array_filter( $GLOBALS['notices'], static fn( array $notice ): bool => $notice['user_id'] === $user_id && $notice['item_id'] === $meeting_id && $notice['component_action'] === $action ) );
}
function notice_meta( int $notification_id, string $key ): string {
    return (string) ( $GLOBALS['notice_meta'][ $notification_id ][ $key ] ?? '' );
}
function notice_meeting_row( array $overrides ): array {
    $now = gmdate( 'Y-m-d H:i:s' );
    return $overrides + [
        'id'               => 7,
        'owner_user_id'    => 1,
        'title'            => 'Board prep',
        'description'      => '',
        'agenda'           => '',
        'status'           => 'scheduled',
        'start_at'         => gmdate( 'Y-m-d H:i:s', time() + 7 * 86400 ),
        'timezone'         => 'Europe/Warsaw',
        'duration_minutes' => 60,
        'zoom_meeting_id'  => '',
        'zoom_join_url'    => '',
        'zoom_passcode'    => '',
        'zoom_start_url'   => '',
        'zoom_created'     => 0,
        'zoom_effect_key'  => null,
        'created_at'       => $now,
        'updated_at'       => $now,
    ];
}

$service = new IARF_Personal_Meetings_Service();
$owner   = 1;
$minute  = intdiv( time(), 60 ) * 60;
$eight   = gmdate( 'c', $minute + 8 * 86400 );
$nine    = gmdate( 'c', $minute + 9 * 86400 );
$ten     = gmdate( 'c', $minute + 10 * 86400 );
$eleven  = gmdate( 'c', $minute + 11 * 86400 );
$moved   = IARF_Personal_Meeting_Notices::MOVED;
$invited = IARF_Personal_Meeting_Notices::INVITED;
$cancel  = IARF_Personal_Meeting_Notices::CANCELLED;

// The invitation, then one move: each person still invited gets one moved notice and keeps the invitation.
$GLOBALS['wpdb']->meetings[7] = notice_meeting_row( [] );
notice_assert( is_array( $service->replace_participants( 7, [ 2, 3, 4 ], $owner, true ) ), 'the first invitations are written' );
foreach ( [ 2, 3, 4 ] as $user ) {
    notice_assert( 1 === count( notices_of( $user, 7, $invited ) ), "user {$user} gets one invitation" );
}
notice_assert( ! is_wp_error( $service->update( 7, [ 'start_at' => $eight ], $owner ) ), 'a move succeeds' );
foreach ( [ 2, 3, 4 ] as $user ) {
    notice_assert( 1 === count( notices_of( $user, 7, $moved ) ), "user {$user} gets one moved notice" );
    notice_assert( 1 === count( notices_of( $user, 7, $invited ) ), "user {$user} keeps the invitation after a move" );
}

// A second move replaces the first notice: one notice remains, and it carries the newest start.
$first_notice = notices_of( 2, 7, $moved )[0]['id'];
notice_assert( ! is_wp_error( $service->update( 7, [ 'start_at' => $nine ], $owner ) ), 'a second move succeeds' );
$second_notice = notices_of( 2, 7, $moved );
notice_assert( 1 === count( $second_notice ) && $second_notice[0]['id'] > $first_notice, 'a second move leaves one moved notice, the newest' );
notice_assert( notice_meta( $second_notice[0]['id'], 'iarf_meeting_start' ) === gmdate( 'Y-m-d H:i:s', $minute + 9 * 86400 ), 'the newest moved notice carries the new start' );

// Title only, and the same time, zone and length: nobody is told again.
$current = notices_of( 2, 7, $moved )[0]['id'];
notice_assert( ! is_wp_error( $service->update( 7, [ 'title' => 'Board prep, room 2' ], $owner ) ), 'a title change succeeds' );
notice_assert( notices_of( 2, 7, $moved )[0]['id'] === $current, 'a title change alone sends no notice' );
notice_assert( ! is_wp_error( $service->update( 7, [ 'start_at' => $nine, 'timezone' => 'Europe/Warsaw', 'duration_minutes' => 60 ], $owner ) ), 'resending the stored schedule succeeds' );
notice_assert( notices_of( 2, 7, $moved )[0]['id'] === $current, 'resending the stored schedule sends no notice' );

// The notice names only the start, so a change of length or zone alone sends none.
$before = notices_of( 2, 7, $moved );
notice_assert( ! is_wp_error( $service->update( 7, [ 'duration_minutes' => 90 ], $owner ) ), 'a duration change succeeds' );
notice_assert( ! is_wp_error( $service->update( 7, [ 'timezone' => 'Europe/London' ], $owner ) ), 'a zone change succeeds' );
notice_assert( $before == notices_of( 2, 7, $moved ), 'a change of length or zone alone sends no notice' );

// Someone added by the same request gets the invitation only; someone removed by it gets no move and loses the unread invitation.
notice_assert( ! is_wp_error( $service->update( 7, [ 'start_at' => $ten, 'participant_user_ids' => [ 2, 3, 4, 5 ] ], $owner ) ), 'a move that adds a person succeeds' );
notice_assert( 1 === count( notices_of( 5, 7, $invited ) ) && [] === notices_of( 5, 7, $moved ), 'an added person gets the invitation and no move notice' );
foreach ( [ 2, 3, 4 ] as $user ) {
    notice_assert( 1 === count( notices_of( $user, 7, $moved ) ), "user {$user} is told of the move" );
}
notice_assert( ! is_wp_error( $service->update( 7, [ 'start_at' => $eleven, 'participant_user_ids' => [ 2, 3, 5 ] ], $owner ) ), 'a move that removes a person succeeds' );
notice_assert( [] === notices_of( 4, 7, $invited ) && [] === notices_of( 4, 7, $moved ), 'a removed person loses the unread invitation and their move notice' );
notice_assert( 1 === count( notices_of( 2, 7, $moved ) ) && 1 === count( notices_of( 5, 7, $moved ) ), 'people still invited are told of the later move' );

// Cancelling: everyone still invited is told once, and the unread invitations and moves go. A read invitation stays.
$read_invitation = notices_of( 2, 7, $invited )[0]['id'];
$GLOBALS['notices'][ $read_invitation ]['is_new'] = 0;
notice_assert( true === ( $service->delete( 7, $owner )['success'] ?? false ), 'the meeting is deleted' );
foreach ( [ 2, 3, 5 ] as $user ) {
    notice_assert( 1 === count( notices_of( $user, 7, $cancel ) ), "user {$user} is told of the cancellation once" );
    notice_assert( [] === notices_of( $user, 7, $moved ), "user {$user} loses the unread move notice" );
}
notice_assert( 1 === count( notices_of( 2, 7, $invited ) ) && 0 === $GLOBALS['notices'][ $read_invitation ]['is_new'], 'a read invitation is kept' );
notice_assert( [] === notices_of( 3, 7, $invited ) && [] === notices_of( 5, 7, $invited ), 'an unread invitation for a cancelled meeting is removed' );
notice_assert( [] === notices_of( 4, 7, $cancel ), 'a person removed earlier is not told of the cancellation' );
$cancelled = notices_of( 3, 7, $cancel )[0]['id'];
notice_assert( 'Board prep, room 2' === notice_meta( $cancelled, 'iarf_meeting_title' ), 'the cancellation keeps the title' );
notice_assert( notice_meta( $cancelled, 'iarf_meeting_start' ) === gmdate( 'Y-m-d H:i:s', $minute + 11 * 86400 ), 'the cancellation keeps the planned start' );

// A repeated deletion tells nobody again.
notice_assert( is_wp_error( $service->delete( 7, $owner ) ), 'a repeated deletion is refused' );
notice_assert( 1 === count( notices_of( 3, 7, $cancel ) ), 'a repeated deletion does not tell people twice' );

// A deletion that fails sends nothing and removes nothing.
$GLOBALS['wpdb']->meetings[8] = notice_meeting_row( [ 'id' => 8 ] );
$service->replace_participants( 8, [ 2, 3 ], $owner, true );
$GLOBALS['wpdb']->fail_participant_delete = true;
notice_assert( is_wp_error( $service->delete( 8, $owner ) ), 'a deletion whose transaction fails is reported' );
$GLOBALS['wpdb']->fail_participant_delete = false;
notice_assert( [] === notices_of( 2, 8, $cancel ) && 1 === count( notices_of( 2, 8, $invited ) ), 'a failed deletion sends no cancellation and keeps the invitation' );

// A meeting that has ended is deleted without a cancellation; one still running is cancelled.
$GLOBALS['wpdb']->meetings[9]  = notice_meeting_row( [ 'id' => 9, 'start_at' => gmdate( 'Y-m-d H:i:s', time() - 3 * 86400 ) ] );
$GLOBALS['wpdb']->meetings[10] = notice_meeting_row( [ 'id' => 10, 'start_at' => gmdate( 'Y-m-d H:i:s', time() - 1800 ) ] );
$service->replace_participants( 9, [ 2, 3 ], $owner, true );
$service->replace_participants( 10, [ 2 ], $owner, true );
notice_assert( true === ( $service->delete( 9, $owner )['success'] ?? false ), 'an ended meeting is deleted' );
notice_assert( [] === notices_of( 2, 9, $cancel ) && [] === notices_of( 2, 9, $invited ), 'an ended meeting sends no cancellation and clears the unread invitation' );
notice_assert( true === ( $service->delete( 10, $owner )['success'] ?? false ) && 1 === count( notices_of( 2, 10, $cancel ) ), 'a meeting in progress is cancelled' );

// A move of a meeting that has already started sends nothing.
$GLOBALS['wpdb']->meetings[11] = notice_meeting_row( [ 'id' => 11, 'start_at' => gmdate( 'Y-m-d H:i:s', time() - 600 ) ] );
$service->replace_participants( 11, [ 2 ], $owner, true );
notice_assert( ! is_wp_error( $service->update( 11, [ 'duration_minutes' => 120 ], $owner ) ), 'a change to a meeting in progress succeeds' );
notice_assert( [] === notices_of( 2, 11, $moved ), 'a meeting that has started sends no move notice' );

// Taking someone off a private meeting tells the other records about them, with the meeting and the people taken off.
$removed_seen = [];
$GLOBALS['test_actions']['iarf_personal_meeting_participants_removed'][] = static function ( ...$args ) use ( &$removed_seen ) {
    $removed_seen[] = $args;
};
$GLOBALS['wpdb']->meetings[12] = notice_meeting_row( [ 'id' => 12 ] );
$service->replace_participants( 12, [ 2, 3 ], $owner, true );
notice_assert( [] === $removed_seen, 'adding people to a private meeting tells no one of a removal' );
$service->replace_participants( 12, [ 2 ], $owner, true );
notice_assert( [ [ 12, [ 3 ] ] ] === $removed_seen, 'taking someone off a private meeting says so, once, with the meeting and the person taken off' );

// Removing the notice from BuddyPress removes its meeting meta with it.
$kept = notices_of( 2, 10, $cancel )[0]['id'];
bp_notifications_delete_notifications_by_ids( [ $kept ] );
notice_assert( '' === notice_meta( $kept, 'iarf_meeting_title' ) && [] === notices_of( 2, 10, $cancel ), 'deleting a cancellation removes its meta' );

// Account erasure and export know the meeting details kept with the notices.
$cancelled_three = notices_of( 3, 7, $cancel )[0]['id'];
$cancelled_two   = notices_of( 2, 7, $cancel )[0]['id'];
$export          = IARF_Personal_Meeting_Notices::export_notification_details( 2, '', 1 );
notice_assert( 1 === count( $export['data'] ) && 'Board prep, room 2' === $export['data'][0]['data']['meeting_title'], 'the export lists the meeting title kept with a cancellation' );
$erased = IARF_Personal_Meeting_Notices::erase_notification_details( 3, '', 1 );
notice_assert( true === $erased['removed'] && '' === notice_meta( $cancelled_three, 'iarf_meeting_title' ), 'erasure removes the meta of the member\'s notices' );
notice_assert( '' !== notice_meta( $cancelled_two, 'iarf_meeting_title' ), 'erasure keeps the meta of other members\' notices' );

// Times are written in the reader's own zone, with the zone named.
notice_assert( 'Thursday 14 January 2027, 18:30 (Europe/Warsaw)' === IARF_Personal_Meeting_Notices::format_start( '2027-01-14 17:30:00', 2 ), 'a Warsaw reader sees the start in Warsaw time with the zone named' );
notice_assert( 'Thursday 14 January 2027, 17:30 (UTC)' === IARF_Personal_Meeting_Notices::format_start( '2027-01-14 17:30:00', 5 ), 'a reader without a zone sees UTC, named' );

echo "Private meeting notice tests passed.\n";
