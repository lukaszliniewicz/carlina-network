<?php
/**
 * Isolated behavior fixture for the real meeting service and participant store.
 * Run with: php tests/meeting_participant_transaction_test.php
 */

if ( PHP_SAPI !== 'cli' ) exit( 1 );

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    private $code;
    private $message;
    private $data;

    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function get_current_user_id() { return 88; }
function current_time( $type ) { return 'mysql' === $type ? '2026-10-03 12:34:56' : time(); }
function do_action( $hook, ...$args ) { $GLOBALS['meeting_participant_fixture']['actions'][] = [ $hook, $args ]; }
function groups_get_groupmeta( $group_id, $key, $single = true ) { return '1'; }
function iarf_meetings_user_can_manage_group( $user_id, $group_id ) {
    $GLOBALS['meeting_participant_fixture']['manage_checks']++;
    return $GLOBALS['meeting_participant_fixture']['settings']['can_manage'];
}
function iarf_meetings_user_can_view_group( $user_id, $group_id ) {
    $GLOBALS['meeting_participant_fixture']['view_checks']++;
    return $GLOBALS['meeting_participant_fixture']['settings']['can_view'];
}
function get_userdata( $user_id ) {
    $GLOBALS['meeting_participant_fixture']['profile_lookups'][] = (int) $user_id;
    return in_array( (int) $user_id, $GLOBALS['meeting_participant_fixture']['settings']['users'], true )
        ? (object) [ 'ID' => (int) $user_id ]
        : false;
}
function bp_core_get_user_displayname( $user_id ) {
    $GLOBALS['meeting_participant_fixture']['profile_calls'][] = [ 'display', (int) $user_id ];
    return 'Person ' . (int) $user_id;
}
function bp_activity_get_user_mentionname( $user_id ) {
    $GLOBALS['meeting_participant_fixture']['profile_calls'][] = [ 'mention', (int) $user_id ];
    return 'person-' . (int) $user_id;
}
function get_avatar_url( $user_id, $args ) {
    $size = (int) ( $args['size'] ?? 0 );
    $GLOBALS['meeting_participant_fixture']['profile_calls'][] = [ 'avatar', (int) $user_id, $size ];
    return 'avatar:' . (int) $user_id . ':' . $size;
}
function bp_activity_get_meta( $activity_id, $key, $single = true ) {
    return $GLOBALS['meeting_participant_fixture']['subscribers'];
}
function bp_activity_update_meta( $activity_id, $key, $value ) {
    $GLOBALS['meeting_participant_fixture']['subscribers'] = $value;
    meeting_participant_fixture_effect( 'subscriber_meta', [ (int) $activity_id, $value ] );
}
function iarf_topic_access_subscribe_user_to_root( $root_id, $user_id ) {
    meeting_participant_fixture_effect( 'subscribe', [ (int) $root_id, (int) $user_id ] );
}
function iarf_meeting_invitation_delivery_identity( $meeting_id, $participant_record_id ) {
    return 'meeting:' . (int) $meeting_id . ':participant:' . (int) $participant_record_id;
}
$GLOBALS['meeting_participant_invite_titles'] = [];
function iarf_notify_cohort( $user_ids, $actor_id, $activity, $subject, $message, $kind, $url, $identity ) {
    foreach ( $user_ids as $user_id ) {
        $GLOBALS['meeting_participant_invite_titles'][ (int) $user_id ] = (string) $subject;
    }
    meeting_participant_fixture_effect( 'notify', [
        array_map( 'intval', $user_ids ),
        (int) $actor_id,
        $kind,
        $url,
        $identity,
    ] );
}
function groups_get_group( $args ) { return (object) [ 'slug' => 'test-group' ]; }
function home_url( $path ) { return 'https://example.invalid' . $path; }
// The reader's language: the mail locale the invitation is built in, resolved as the real translator does.
function __( $text, $domain = 'default' ) {
    return 'pl_PL' === IARF_Mail_Locale::active_locale() ? '[pl]' . $text : (string) $text;
}
function get_user_meta( $user_id, $key, $single = false ) {
    return 'locale' === $key && 3 === (int) $user_id ? 'pl_PL' : '';
}

function meeting_participant_fixture_effect( $kind, $details ) {
    $db = $GLOBALS['wpdb'];
    $trace = [
        'kind' => $kind,
        'details' => $details,
        'transaction_active' => $db->transaction_active,
        'active_ids' => $db->active_user_ids( 500, 42 ),
    ];
    $GLOBALS['meeting_participant_fixture']['effects'][] = $trace;
}

final class BP_Activity_Activity {
    public $id;
    public function __construct( $id ) { $this->id = (int) $id; }
}

final class Meeting_Participant_Transaction_Wpdb {
    public $prefix = 'wp_';
    public $last_error = '';
    public $participants = [];
    public $commands = [];
    public $transaction_active = false;
    public $dml_attempts = 0;
    public $insert_attempts = 0;
    public $participant_read_attempts = 0;
    public $rollback_attempts = 0;
    public $transaction_transitions = [];
    public $delete_affected = null;
    public $next_id = 106;
    public $meeting;
    public $faults;
    private $settings;
    private $transaction_snapshot = null;

    public function __construct( array $settings = [] ) {
        $this->settings = $settings;
        $this->faults = (array) ( $settings['faults'] ?? [] );
        $this->meeting = (object) [
            'id' => 500,
            'group_id' => 42,
            'type_id' => 7,
            'activity_id' => (int) ( $settings['activity_id'] ?? 61 ),
            'status' => 'polling',
            'scheduling_poll_id' => 701,
        ];
        $initial = $settings['participants'] ?? self::default_participants();
        foreach ( $initial as $row ) $this->participants[ (int) $row->id ] = clone $row;
        if ( ! empty( $settings['zero_upsert_fixture'] ) ) {
            $this->participants[102]->invited_by = 88;
            $this->participants[102]->updated_at = '2026-10-03 12:34:56';
        }
    }

    public static function default_participants() {
        return [
            (object) [ 'id' => 101, 'meeting_id' => 500, 'group_id' => 42, 'user_id' => 1, 'role' => 'host', 'status' => 'accepted', 'invited_by' => 70, 'created_at' => '2026-09-01 10:00:00', 'updated_at' => '2026-09-01 10:00:00' ],
            (object) [ 'id' => 102, 'meeting_id' => 500, 'group_id' => 42, 'user_id' => 2, 'role' => 'invitee', 'status' => 'invited', 'invited_by' => 70, 'created_at' => '2026-09-02 10:00:00', 'updated_at' => '2026-09-02 10:00:00' ],
            (object) [ 'id' => 103, 'meeting_id' => 500, 'group_id' => 42, 'user_id' => 3, 'role' => 'observer', 'status' => 'declined', 'invited_by' => 70, 'created_at' => '2026-09-03 10:00:00', 'updated_at' => '2026-09-03 10:00:00' ],
            (object) [ 'id' => 105, 'meeting_id' => 500, 'group_id' => 42, 'user_id' => 5, 'role' => 'invitee', 'status' => 'declined', 'invited_by' => 70, 'created_at' => '2026-09-05 10:00:00', 'updated_at' => '2026-09-05 10:00:00' ],
            (object) [ 'id' => 299, 'meeting_id' => 900, 'group_id' => 42, 'user_id' => 1, 'role' => 'host', 'status' => 'accepted', 'invited_by' => 70, 'created_at' => '2026-09-01 10:00:00', 'updated_at' => '2026-09-01 10:00:00' ],
            (object) [ 'id' => 399, 'meeting_id' => 900, 'group_id' => 99, 'user_id' => 6, 'role' => 'invitee', 'status' => 'accepted', 'invited_by' => 70, 'created_at' => '2026-09-04 10:00:00', 'updated_at' => '2026-09-04 10:00:00' ],
        ];
    }

    public function prepare( $sql, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $position = 0;
        return preg_replace_callback( '/(?<!%)%([dfs])/', function( $matches ) use ( $args, &$position ) {
            $value = $args[ $position ] ?? null;
            $position++;
            if ( $matches[1] === 'd' ) return (string) (int) $value;
            if ( $matches[1] === 'f' ) return (string) (float) $value;
            return "'" . str_replace( "'", "''", (string) $value ) . "'";
        }, (string) $sql );
    }

    public function get_row( $sql ) {
        $sql = (string) $sql;
        $this->commands[] = [ 'get_row', $sql, $this->transaction_active ];
        $this->last_error = '';
        if ( stripos( $sql, 'FOR UPDATE' ) !== false ) {
            $fault = $this->take_fault( 'lock' );
            if ( null !== $fault ) {
                if ( ( $fault['result'] ?? null ) === 'meeting' ) {
                    $this->last_error = (string) ( $fault['error'] ?? '' );
                    return clone $this->meeting;
                }
                return $this->fault_result( $fault );
            }
            if ( ! empty( $this->settings['lock_missing'] ) ) return null;
            $meeting = clone $this->meeting;
            if ( ! empty( $this->settings['lock_wrong_group'] ) ) $meeting->group_id = 99;
            return $meeting;
        }
        if ( preg_match( '/FROM wp_iarf_group_meetings m.*?m\.id\s*=\s*(\d+).*?m\.group_id\s*=\s*(\d+)/si', $sql, $matches ) ) {
            return ( (int) $matches[1] === (int) $this->meeting->id && (int) $matches[2] === (int) $this->meeting->group_id )
                ? clone $this->meeting
                : null;
        }
        return null;
    }

    public function get_results( $sql ) {
        $sql = (string) $sql;
        $this->commands[] = [ 'get_results', $sql, $this->transaction_active ];
        $this->last_error = '';
        if ( strpos( $sql, 'FROM wp_iarf_group_meeting_participants' ) === false ) return [];

        if ( ! $this->transaction_active ) {
            $fault = $this->take_fault( 'rows_list' );
            if ( null !== $fault ) return $this->fault_result( $fault );
        } else {
            $this->participant_read_attempts++;
            $fault_key = 1 === $this->participant_read_attempts ? 'rows_old' : 'rows_readback';
            $fault = $this->take_fault( $fault_key );
            if ( null !== $fault ) return $this->fault_result( $fault );
        }

        preg_match( '/meeting_id\s*=\s*(\d+)/', $sql, $meeting_match );
        preg_match( '/group_id\s*=\s*(\d+)/', $sql, $group_match );
        $meeting_id = (int) ( $meeting_match[1] ?? 0 );
        $group_id = (int) ( $group_match[1] ?? 0 );
        $rows = array_values( array_map( static function( $row ) { return clone $row; }, array_filter( $this->participants, static function( $row ) use ( $meeting_id, $group_id ) {
            return (int) $row->meeting_id === $meeting_id && (int) $row->group_id === $group_id;
        } ) ) );

        if ( $this->transaction_active && ! empty( $this->settings['readback_missing_user'] ) && 2 === $this->participant_read_attempts ) {
            $missing_user_id = (int) $this->settings['readback_missing_user'];
            $rows = array_values( array_filter( $rows, static function( $row ) use ( $missing_user_id ) { return (int) $row->user_id !== $missing_user_id; } ) );
        }
        if ( $this->transaction_active && ! empty( $this->settings['readback_invalid_id_user'] ) && 2 === $this->participant_read_attempts ) {
            foreach ( $rows as $row ) if ( (int) $row->user_id === (int) $this->settings['readback_invalid_id_user'] ) $row->id = 0;
        }
        return $rows;
    }

    public function query( $sql ) {
        $sql = (string) $sql;
        $this->commands[] = [ 'query', $sql, $this->transaction_active ];
        $this->last_error = '';

        if ( strtoupper( trim( $sql ) ) === 'START TRANSACTION' ) {
            $fault = $this->take_fault( 'start' );
            if ( null !== $fault ) {
                $result = $this->fault_result( $fault );
                if ( false === $result || ! empty( $this->last_error ) ) return $result;
                $this->transaction_active = true;
                $this->participant_read_attempts = 0;
                $this->transaction_snapshot = $this->copy_participants();
                $this->transaction_transitions[] = [ 'start', false, true, $result ];
                return $result;
            }
            $this->transaction_active = true;
            $this->participant_read_attempts = 0;
            $this->transaction_snapshot = $this->copy_participants();
            $this->transaction_transitions[] = [ 'start', false, true, 1 ];
            return 1;
        }
        if ( strtoupper( trim( $sql ) ) === 'COMMIT' ) {
            $fault = $this->take_fault( 'commit' );
            if ( null !== $fault ) {
                $result = $this->fault_result( $fault );
                if ( false === $result || ! empty( $this->last_error ) ) return $result;
                $this->transaction_active = false;
                $this->transaction_snapshot = null;
                $this->transaction_transitions[] = [ 'commit', true, false, $result ];
                return $result;
            }
            $this->transaction_active = false;
            $this->transaction_snapshot = null;
            $this->transaction_transitions[] = [ 'commit', true, false, 1 ];
            return 1;
        }
        if ( strtoupper( trim( $sql ) ) === 'ROLLBACK' ) {
            $this->rollback_attempts++;
            $fault = $this->take_fault( 'rollback' );
            if ( null !== $fault ) return $this->fault_result( $fault );
            $this->participants = $this->copy_rows( (array) $this->transaction_snapshot );
            $this->transaction_active = false;
            $this->transaction_snapshot = null;
            $this->transaction_transitions[] = [ 'rollback', true, false, 0 ];
            return 0;
        }

        if ( stripos( $sql, 'INSERT INTO wp_iarf_group_meeting_participants' ) !== false ) {
            $this->dml_attempts++;
            $this->insert_attempts++;
            $fault = $this->take_fault( 'insert:' . $this->insert_attempts );
            if ( null !== $fault ) {
                $this->fault_result( $fault );
                if ( empty( $fault['apply'] ) ) return $fault['result'] ?? false;
                $override = $fault['result'] ?? false;
            } else {
                $override = null;
            }
            if ( ! preg_match( '/VALUES\s*\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*,\s*\'([^\']*)\'\s*,\s*\'([^\']*)\'\s*,\s*(\d+)\s*,\s*\'([^\']*)\'\s*,\s*\'([^\']*)\'/i', $sql, $matches ) ) {
                $this->last_error = 'fixture could not parse participant INSERT';
                return false;
            }
            [ , $meeting_id, $group_id, $user_id, $role, $status, $actor_id, $created_at, $updated_at ] = $matches;
            foreach ( $this->participants as $row ) {
                // The production unique key is (meeting_id, user_id); group_id
                // is a consistency predicate, not part of that key.
                if ( (int) $row->meeting_id !== (int) $meeting_id || (int) $row->user_id !== (int) $user_id ) continue;
                if ( null !== $override && empty( $fault['apply'] ) ) return $override;
                $row->status = 'invited';
                $row->invited_by = (int) $actor_id;
                $row->updated_at = (string) $updated_at;
                return null === $override ? 1 : $override;
            }
            if ( null !== $override && empty( $fault['apply'] ) ) return $override;
            $id = $this->next_id++;
            $this->participants[ $id ] = (object) [
                'id' => $id,
                'meeting_id' => (int) $meeting_id,
                'group_id' => (int) $group_id,
                'user_id' => (int) $user_id,
                'role' => (string) $role,
                'status' => (string) $status,
                'invited_by' => (int) $actor_id,
                'created_at' => (string) $created_at,
                'updated_at' => (string) $updated_at,
            ];
            return null === $override ? 1 : $override;
        }

        if ( stripos( $sql, 'DELETE FROM wp_iarf_group_meeting_participants' ) !== false ) {
            $this->dml_attempts++;
            if ( ! empty( $this->settings['delete_zero_remove_user'] ) ) {
                foreach ( $this->participants as $id => $row ) {
                    if ( (int) $row->meeting_id === 500 && (int) $row->group_id === 42 && (int) $row->user_id === (int) $this->settings['delete_zero_remove_user'] ) unset( $this->participants[ $id ] );
                }
            }
            $fault = $this->take_fault( 'delete' );
            if ( null !== $fault ) return $this->fault_result( $fault );
            if ( ! preg_match( '/WHERE meeting_id\s*=\s*(\d+) AND group_id\s*=\s*(\d+) AND user_id IN\s*\(([^)]*)\)/i', $sql, $matches ) ) {
                $this->last_error = 'fixture could not parse participant DELETE';
                return false;
            }
            $meeting_id = (int) $matches[1];
            $group_id = (int) $matches[2];
            $user_ids = array_map( 'intval', explode( ',', $matches[3] ) );
            $affected = 0;
            foreach ( $this->participants as $id => $row ) {
                if ( (int) $row->meeting_id === $meeting_id && (int) $row->group_id === $group_id && in_array( (int) $row->user_id, $user_ids, true ) ) {
                    unset( $this->participants[ $id ] );
                    $affected++;
                }
            }
            $this->delete_affected = $affected;
            return $affected;
        }

        return 1;
    }

    public function active_user_ids( $meeting_id, $group_id ) {
        $ids = [];
        foreach ( $this->participants as $row ) {
            if ( (int) $row->meeting_id === (int) $meeting_id && (int) $row->group_id === (int) $group_id && in_array( strtolower( (string) $row->status ), [ 'invited', 'accepted', 'active' ], true ) ) $ids[] = (int) $row->user_id;
        }
        sort( $ids, SORT_NUMERIC );
        return array_values( array_unique( $ids ) );
    }

    public function normalized_participants() {
        $rows = array_values( array_map( static function( $row ) { return get_object_vars( $row ); }, $this->participants ) );
        usort( $rows, static function( $left, $right ) { return (int) $left['id'] <=> (int) $right['id']; } );
        return $rows;
    }

    private function take_fault( $key ) {
        if ( ! array_key_exists( $key, $this->faults ) ) return null;
        $fault = $this->faults[ $key ];
        unset( $this->faults[ $key ] );
        return $fault;
    }

    private function fault_result( array $fault ) {
        if ( isset( $fault['throw'] ) ) throw new RuntimeException( (string) $fault['throw'] );
        $this->last_error = (string) ( $fault['error'] ?? '' );
        return array_key_exists( 'result', $fault ) ? $fault['result'] : false;
    }

    private function copy_participants() { return $this->copy_rows( $this->participants ); }

    private function copy_rows( array $rows ) {
        $copy = [];
        foreach ( $rows as $id => $row ) $copy[ $id ] = clone $row;
        return $copy;
    }
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/class-mail-locale.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-meetings-service.php';

function meeting_participant_assert( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['meeting_participant_assertions']++;
}

function meeting_participant_same( $expected, $actual, $message ) {
    meeting_participant_assert( $expected === $actual, $message . ' expected=' . json_encode( $expected ) . ' actual=' . json_encode( $actual ) );
}

function meeting_participant_world( array $settings = [] ) {
    $settings = array_merge( [
        'can_view' => true,
        'can_manage' => true,
        'activity_id' => 61,
        'users' => [ 1, 2, 3, 4, 5 ],
    ], $settings );
    $GLOBALS['meeting_participant_fixture'] = [
        'settings' => $settings,
        'profile_lookups' => [],
        'profile_calls' => [],
        'effects' => [],
        'subscribers' => [ 1, 2 ],
        'manage_checks' => 0,
        'view_checks' => 0,
    ];
    $GLOBALS['wpdb'] = new Meeting_Participant_Transaction_Wpdb( $settings );
    return [ new IARF_Meetings_Service(), $GLOBALS['wpdb'] ];
}

function meeting_participant_requested() { return [ 2, 3, 3, 0, -1, 999, 4 ]; }

function meeting_participant_select_count( $wpdb ) {
    return count( array_filter( $wpdb->commands, static function( $command ) {
        return ( $command[0] ?? '' ) === 'get_results'
            && strpos( (string) ( $command[1] ?? '' ), 'SELECT * FROM wp_iarf_group_meeting_participants' ) !== false;
    } ) );
}

function meeting_participant_row( $wpdb, $meeting_id, $group_id, $user_id ) {
    foreach ( $wpdb->participants as $row ) {
        if ( (int) $row->meeting_id === (int) $meeting_id && (int) $row->group_id === (int) $group_id && (int) $row->user_id === (int) $user_id ) return $row;
    }
    return null;
}

function meeting_participant_assert_no_raw_error( $error, $message ) {
    $serialized = json_encode( [ $error->get_error_message(), $error->get_error_data() ] );
    meeting_participant_assert( false === strpos( $serialized, 'secret SQL failure' ) && false === strpos( $serialized, 'secret thrown failure' ), $message );
}

function meeting_participant_expect_failure( $name, array $settings, $code, $stage, $rollback_expected = true, $rollback_failed = false ) {
    [ $service, $wpdb ] = meeting_participant_world( $settings );
    $initial_rows = $wpdb->normalized_participants();
    $result = $service->replace_participants( 42, 500, meeting_participant_requested(), true );
    meeting_participant_assert( is_wp_error( $result ), $name . ' returns WP_Error' );
    meeting_participant_same( $code, $result->get_error_code(), $name . ' error code' );
    $data = (array) $result->get_error_data();
    $expected_status = 'meeting_not_found' === $code ? 404 : 503;
    meeting_participant_same( $expected_status, (int) ( $data['status'] ?? 0 ), $name . ' REST status' );
    meeting_participant_same( $stage, $data['stage'] ?? null, $name . ' stage' );
    meeting_participant_same( $rollback_failed, (bool) ( $data['rollback_failed'] ?? false ), $name . ' rollback flag' );
    meeting_participant_assert_no_raw_error( $result, $name . ' does not expose driver text' );
    meeting_participant_same( [], $GLOBALS['meeting_participant_fixture']['effects'], $name . ' has no post-commit effects' );
    meeting_participant_same( $rollback_expected ? 1 : 0, $wpdb->rollback_attempts, $name . ' rollback call count' );
    if ( $rollback_expected && ! $rollback_failed ) meeting_participant_same( $initial_rows, $wpdb->normalized_participants(), $name . ' rollback restores every row and id' );
    meeting_participant_assert( 0 === count( $GLOBALS['meeting_participant_fixture']['profile_calls'] ), $name . ' does not format profiles on failure' );
    if ( ! $rollback_failed ) meeting_participant_assert( ! $wpdb->transaction_active, $name . ' leaves no open transaction' );
    return [ $result, $wpdb ];
}

function meeting_participant_test_success_and_side_effects() {
    [ $service, $wpdb ] = meeting_participant_world();
    $unrelated = array_values( array_filter( $wpdb->normalized_participants(), static function( $row ) { return (int) $row['meeting_id'] !== 500 || (int) $row['group_id'] !== 42; } ) );
    $response = $service->replace_participants( 42, 500, meeting_participant_requested(), true );
    meeting_participant_assert( is_array( $response ), 'successful replacement returns formatted committed rows' );
    meeting_participant_same( [ 2, 3, 5, 4 ], array_column( $response, 'user_id' ), 'committed snapshot is ordered by participant row id' );
    meeting_participant_same( [ 2, 3, 4 ], $wpdb->active_user_ids( 500, 42 ), 'requested active participant set is committed' );

    $dormant_reinvited = meeting_participant_row( $wpdb, 500, 42, 3 );
    meeting_participant_same( 103, (int) $dormant_reinvited->id, 'reinvited declined participant retains its record id' );
    meeting_participant_same( 'observer', $dormant_reinvited->role, 'reinvited declined participant retains its role' );
    meeting_participant_same( '2026-09-03 10:00:00', $dormant_reinvited->created_at, 'reinvited declined participant retains created_at' );
    meeting_participant_same( 'invited', $dormant_reinvited->status, 'reinvited declined participant becomes invited' );
    meeting_participant_same( 88, (int) $dormant_reinvited->invited_by, 'reinvited participant records the acting user' );
    meeting_participant_same( '2026-09-05 10:00:00', meeting_participant_row( $wpdb, 500, 42, 5 )->created_at, 'unrequested inactive participant remains stored' );
    meeting_participant_assert( null === meeting_participant_row( $wpdb, 500, 42, 1 ), 'removed active participant row is deleted' );
    meeting_participant_same( 'invitee', meeting_participant_row( $wpdb, 500, 42, 4 )->role, 'new participant uses legacy invitee role' );
    meeting_participant_same( $unrelated, array_values( array_filter( $wpdb->normalized_participants(), static function( $row ) { return (int) $row['meeting_id'] !== 500 || (int) $row['group_id'] !== 42; } ) ), 'unrelated group and meeting rows remain unchanged' );
    meeting_participant_same( [
        [ 'id' => 102, 'meeting_id' => 500, 'group_id' => 42, 'user_id' => 2, 'role' => 'invitee', 'status' => 'invited', 'invited_by' => 88, 'created_at' => '2026-09-02 10:00:00', 'updated_at' => '2026-10-03 12:34:56' ],
        [ 'id' => 103, 'meeting_id' => 500, 'group_id' => 42, 'user_id' => 3, 'role' => 'observer', 'status' => 'invited', 'invited_by' => 88, 'created_at' => '2026-09-03 10:00:00', 'updated_at' => '2026-10-03 12:34:56' ],
        [ 'id' => 105, 'meeting_id' => 500, 'group_id' => 42, 'user_id' => 5, 'role' => 'invitee', 'status' => 'declined', 'invited_by' => 70, 'created_at' => '2026-09-05 10:00:00', 'updated_at' => '2026-09-05 10:00:00' ],
        [ 'id' => 106, 'meeting_id' => 500, 'group_id' => 42, 'user_id' => 4, 'role' => 'invitee', 'status' => 'invited', 'invited_by' => 88, 'created_at' => '2026-10-03 12:34:56', 'updated_at' => '2026-10-03 12:34:56' ],
        [ 'id' => 299, 'meeting_id' => 900, 'group_id' => 42, 'user_id' => 1, 'role' => 'host', 'status' => 'accepted', 'invited_by' => 70, 'created_at' => '2026-09-01 10:00:00', 'updated_at' => '2026-09-01 10:00:00' ],
        [ 'id' => 399, 'meeting_id' => 900, 'group_id' => 99, 'user_id' => 6, 'role' => 'invitee', 'status' => 'accepted', 'invited_by' => 70, 'created_at' => '2026-09-04 10:00:00', 'updated_at' => '2026-09-04 10:00:00' ],
    ], $wpdb->normalized_participants(), 'healthy stored rows match the pinned baseline fixture' );

    $returned_user3 = array_values( array_filter( $response, static function( $row ) { return 3 === (int) $row['user_id']; } ) )[0];
    meeting_participant_same( 'Person 3', $returned_user3['name'], 'existing display-name projection is retained' );
    meeting_participant_same( 'person-3', $returned_user3['mention_name'], 'existing mention projection is retained' );
    meeting_participant_same( 'avatar:3:48', $returned_user3['avatar_urls']['thumb'], 'existing thumbnail projection is retained' );
    meeting_participant_same( 'avatar:3:150', $returned_user3['avatar_urls']['full'], 'existing full-avatar projection is retained' );
    meeting_participant_same( gmdate( 'c', strtotime( '2026-09-03 10:00:00' ) ), $returned_user3['created_at'], 'existing ISO date projection is retained' );
    $expected_profile_calls = [];
    foreach ( [ 2, 3, 5, 4 ] as $user_id ) {
        $expected_profile_calls[] = [ 'display', $user_id ];
        $expected_profile_calls[] = [ 'mention', $user_id ];
        $expected_profile_calls[] = [ 'avatar', $user_id, 48 ];
        $expected_profile_calls[] = [ 'avatar', $user_id, 150 ];
    }
    meeting_participant_same( $expected_profile_calls, $GLOBALS['meeting_participant_fixture']['profile_calls'], 'healthy profile calls match pinned baseline tuples' );

    $effects = $GLOBALS['meeting_participant_fixture']['effects'];
    meeting_participant_same( [ 2 ], $GLOBALS['meeting_participant_fixture']['subscribers'], 'removed participant is removed from activity subscriber metadata' );
    $removal_calls = array_values( array_filter( $GLOBALS['meeting_participant_fixture']['actions'] ?? [], static function( $call ) { return 'iarf_group_meeting_participants_removed' === $call[0]; } ) );
    meeting_participant_same( [ [ 500, 42, [ 1 ] ] ], array_map( static function( $call ) { return $call[1]; }, $removal_calls ), 'a removal fires the removal action once, with the meeting, the group and the removed IDs' );
    $subscriptions = array_values( array_map( static function( $effect ) { return $effect['details'][1]; }, array_filter( $effects, static function( $effect ) { return $effect['kind'] === 'subscribe'; } ) ) );
    meeting_participant_same( [ 2, 3, 4 ], $subscriptions, 'all requested participants retain subscription behavior' );
    $notifications = array_values( array_filter( $effects, static function( $effect ) { return $effect['kind'] === 'notify'; } ) );
    meeting_participant_same( [ [ 3 ], [ 4 ] ], array_column( array_column( $notifications, 'details' ), 0 ), 'only newly active participants receive invitation calls' );
    meeting_participant_same( [ 'meeting:500:participant:103', 'meeting:500:participant:106' ], array_column( array_column( $notifications, 'details' ), 4 ), 'invitation identity uses each verified participant record id' );
    meeting_participant_same( [
        'https://example.invalid/network/groups/test-group/meetings/500/scheduling',
        'https://example.invalid/network/groups/test-group/meetings/500/scheduling',
    ], array_column( array_column( $notifications, 'details' ), 3 ), 'existing scheduling deep link is retained' );
    meeting_participant_same( [ '[pl]Invited to a meeting', 'Invited to a meeting' ], [ $GLOBALS['meeting_participant_invite_titles'][3] ?? null, $GLOBALS['meeting_participant_invite_titles'][4] ?? null ], 'each invitation title is built in the invitee\'s language' );
    $effect_tuples = array_map( static function( $effect ) { return array_merge( [ $effect['kind'] ], $effect['details'] ); }, $effects );
    meeting_participant_same( [
        [ 'subscriber_meta', 61, [ 2 ] ],
        [ 'subscribe', 61, 2 ],
        [ 'subscribe', 61, 3 ],
        [ 'subscribe', 61, 4 ],
        [ 'notify', [ 3 ], 88, 'meeting_invite', 'https://example.invalid/network/groups/test-group/meetings/500/scheduling', 'meeting:500:participant:103' ],
        [ 'notify', [ 4 ], 88, 'meeting_invite', 'https://example.invalid/network/groups/test-group/meetings/500/scheduling', 'meeting:500:participant:106' ],
    ], $effect_tuples, 'healthy subscription and notification tuples match pinned baseline output' );
    foreach ( $effects as $effect ) {
        meeting_participant_assert( false === $effect['transaction_active'], 'side effect runs after commit' );
        meeting_participant_same( [ 2, 3, 4 ], $effect['active_ids'], 'side effect sees the committed participant set' );
    }
    meeting_participant_same( [ 2, 3, 999, 4 ], $GLOBALS['meeting_participant_fixture']['profile_lookups'], 'user normalization preserves existing lookup behavior' );

    $participant_sql = array_values( array_filter( $wpdb->commands, static function( $command ) { return is_string( $command[1] ?? null ) && strpos( $command[1], 'wp_iarf_group_meeting_participants' ) !== false; } ) );
    meeting_participant_assert( count( $participant_sql ) > 0, 'participant SQL is recorded' );
    foreach ( $participant_sql as $command ) {
        if ( strpos( $command[1], 'SELECT *' ) !== false ) {
            meeting_participant_assert( false !== strpos( $command[1], 'meeting_id = 500 AND group_id = 42' ), 'participant reads include both meeting and group predicates' );
        }
    }
}

function meeting_participant_test_store_result() {
    [ , $wpdb ] = meeting_participant_world();
    $store = new IARF_Meeting_Participant_Store();
    $result = $store->replace( 42, 500, [ 2, 3, 4 ], 88 );
    meeting_participant_assert( is_array( $result ), 'store returns its verified committed snapshot' );
    meeting_participant_same( 500, (int) $result['meeting']->id, 'store returns the fresh locked meeting row' );
    meeting_participant_same( [ 3, 4 ], $result['new_ids'], 'store preserves request ordering for new IDs' );
    meeting_participant_same( [ 1 ], $result['removed_ids'], 'store reports only removed active IDs' );
    meeting_participant_same( [ 3 => 103, 4 => 106 ], $result['new_participant_record_ids'], 'store maps new active users from verified readback' );
}

function meeting_participant_test_permission_and_read_failures() {
    [ $service, $wpdb ] = meeting_participant_world( [ 'can_view' => false ] );
    $result = $service->list_participants( 42, 500 );
    meeting_participant_assert( is_wp_error( $result ) && 'rest_forbidden' === $result->get_error_code(), 'guest cannot list a participant roster' );
    meeting_participant_same( 0, meeting_participant_select_count( $wpdb ), 'denied roster request does not read participant rows' );
    meeting_participant_same( 0, count( $GLOBALS['meeting_participant_fixture']['profile_calls'] ), 'denied roster request does not resolve profile data' );
    meeting_participant_same( 0, $wpdb->dml_attempts, 'denied roster request does not write' );

    [ $service, $wpdb ] = meeting_participant_world( [ 'can_manage' => false ] );
    $result = $service->replace_participants( 42, 500, meeting_participant_requested(), true );
    meeting_participant_assert( is_wp_error( $result ) && 'rest_forbidden' === $result->get_error_code(), 'non-manager cannot replace participants' );
    meeting_participant_same( [], $GLOBALS['meeting_participant_fixture']['profile_lookups'], 'denied replacement does not look up profiles' );
    meeting_participant_same( 0, $wpdb->dml_attempts, 'denied replacement does not write' );

    $foreign_group_rows = Meeting_Participant_Transaction_Wpdb::default_participants();
    $foreign_group_rows[5]->meeting_id = 500;
    [ $service, $wpdb ] = meeting_participant_world( [ 'participants' => $foreign_group_rows ] );
    $listed = $service->list_participants( 42, 500 );
    meeting_participant_assert( is_array( $listed ), 'authorized roster read returns formatted rows' );
    meeting_participant_same( [ 1, 2, 3, 5 ], array_column( $listed, 'user_id' ), 'roster read is scoped to the meeting group' );
    meeting_participant_same( 6, meeting_participant_row( $wpdb, 500, 99, 6 )->user_id, 'foreign-group participant remains outside the roster read' );

    [ $service, $wpdb ] = meeting_participant_world( [ 'faults' => [ 'rows_list' => [ 'result' => null, 'error' => 'secret SQL failure in roster' ] ] ] );
    $result = $service->list_participants( 42, 500 );
    meeting_participant_assert( is_wp_error( $result ), 'roster read error propagates instead of becoming an empty list' );
    meeting_participant_same( 'meeting_participants_read_failed', $result->get_error_code(), 'roster read error has stable code' );
    meeting_participant_same( 'read', $result->get_error_data()['stage'] ?? null, 'roster read error has read stage' );
    meeting_participant_same( 0, count( $GLOBALS['meeting_participant_fixture']['profile_calls'] ), 'failed roster read does not resolve profiles' );
    meeting_participant_same( 0, $wpdb->dml_attempts, 'failed roster read performs no write' );
}

function meeting_participant_test_fault_matrix() {
    foreach ( [
        [ 'start_false', [ 'faults' => [ 'start' => [ 'result' => false ] ] ], 'meeting_participants_write_failed', 'start', false ],
        [ 'start_error', [ 'faults' => [ 'start' => [ 'result' => 0, 'error' => 'secret SQL failure at start' ] ] ], 'meeting_participants_write_failed', 'start', false ],
        [ 'start_throw', [ 'faults' => [ 'start' => [ 'throw' => 'secret thrown failure at start' ] ] ], 'meeting_participants_write_failed', 'start', false ],
        [ 'lock_missing', [ 'lock_missing' => true ], 'meeting_not_found', 'lock', true ],
        [ 'lock_error', [ 'faults' => [ 'lock' => [ 'result' => 'meeting', 'error' => 'secret SQL failure at lock' ] ] ], 'meeting_read_failed', 'lock', true ],
        [ 'lock_wrong_group', [ 'lock_wrong_group' => true ], 'meeting_not_found', 'lock', true ],
        [ 'old_rows_false', [ 'faults' => [ 'rows_old' => [ 'result' => false ] ] ], 'meeting_participants_read_failed', 'read', true ],
        [ 'old_rows_null_error', [ 'faults' => [ 'rows_old' => [ 'result' => null, 'error' => 'secret SQL failure in old rows' ] ] ], 'meeting_participants_read_failed', 'read', true ],
        [ 'old_rows_array_error', [ 'faults' => [ 'rows_old' => [ 'result' => [], 'error' => 'secret SQL failure in old rows' ] ] ], 'meeting_participants_read_failed', 'read', true ],
        [ 'upsert_first_false', [ 'faults' => [ 'insert:1' => [ 'result' => false ] ] ], 'meeting_participants_write_failed', 'write', true ],
        [ 'upsert_first_error', [ 'faults' => [ 'insert:1' => [ 'result' => 1, 'error' => 'secret SQL failure in first insert' ] ] ], 'meeting_participants_write_failed', 'write', true ],
        [ 'upsert_first_throw', [ 'faults' => [ 'insert:1' => [ 'throw' => 'secret thrown failure in first insert' ] ] ], 'meeting_participants_write_failed', 'write', true ],
        [ 'upsert_later_false', [ 'faults' => [ 'insert:2' => [ 'result' => false ] ] ], 'meeting_participants_write_failed', 'write', true ],
        [ 'upsert_later_error', [ 'faults' => [ 'insert:2' => [ 'result' => 1, 'error' => 'secret SQL failure in later insert' ] ] ], 'meeting_participants_write_failed', 'write', true ],
        [ 'upsert_later_throw', [ 'faults' => [ 'insert:2' => [ 'throw' => 'secret thrown failure in later insert' ] ] ], 'meeting_participants_write_failed', 'write', true ],
        [ 'delete_false', [ 'faults' => [ 'delete' => [ 'result' => false ] ] ], 'meeting_participants_write_failed', 'delete', true ],
        [ 'delete_error', [ 'faults' => [ 'delete' => [ 'result' => 0, 'error' => 'secret SQL failure in delete' ] ] ], 'meeting_participants_write_failed', 'delete', true ],
        [ 'delete_throw', [ 'faults' => [ 'delete' => [ 'throw' => 'secret thrown failure in delete' ] ] ], 'meeting_participants_write_failed', 'delete', true ],
        [ 'readback_false', [ 'faults' => [ 'rows_readback' => [ 'result' => false ] ] ], 'meeting_participants_read_failed', 'readback', true ],
        [ 'readback_error', [ 'faults' => [ 'rows_readback' => [ 'result' => [], 'error' => 'secret SQL failure in readback' ] ] ], 'meeting_participants_read_failed', 'readback', true ],
        [ 'readback_missing_user', [ 'readback_missing_user' => 4 ], 'meeting_participants_write_failed', 'readback', true ],
        [ 'readback_invalid_id', [ 'readback_invalid_id_user' => 4 ], 'meeting_participants_write_failed', 'readback', true ],
        [ 'commit_false', [ 'faults' => [ 'commit' => [ 'result' => false ] ] ], 'meeting_participants_write_failed', 'commit', true ],
        [ 'commit_error', [ 'faults' => [ 'commit' => [ 'result' => 0, 'error' => 'secret SQL failure at commit' ] ] ], 'meeting_participants_write_failed', 'commit', true ],
        [ 'commit_throw', [ 'faults' => [ 'commit' => [ 'throw' => 'secret thrown failure at commit' ] ] ], 'meeting_participants_write_failed', 'commit', true ],
    ] as $case ) {
        [ $name, $settings, $code, $stage, $rollback ] = $case;
        $result = meeting_participant_expect_failure( $name, $settings, $code, $stage, $rollback );
        if ( $stage === 'commit' ) {
            meeting_participant_same( true, (bool) ( $result[0]->get_error_data()['reconciliation_required'] ?? false ), $name . ' reports acknowledgement uncertainty' );
        }
    }

    $wrong_group_rows = Meeting_Participant_Transaction_Wpdb::default_participants();
    $wrong_group_rows[] = (object) [ 'id' => 400, 'meeting_id' => 500, 'group_id' => 99, 'user_id' => 4, 'role' => 'observer', 'status' => 'accepted', 'invited_by' => 70, 'created_at' => '2026-09-06 10:00:00', 'updated_at' => '2026-09-06 10:00:00' ];
    meeting_participant_expect_failure(
        'wrong_group_unique_key_row',
        [ 'participants' => $wrong_group_rows ],
        'meeting_participants_write_failed',
        'readback',
        true
    );

    foreach ( [ 'false', 'error', 'throw' ] as $rollback_failure ) {
        $rollback_fault = 'throw' === $rollback_failure
            ? [ 'throw' => 'secret thrown failure during rollback' ]
            : ( 'error' === $rollback_failure
                ? [ 'result' => 0, 'error' => 'secret SQL failure during rollback' ]
                : [ 'result' => false ] );
        $primary_fault = [ 'result' => false, 'error' => 'secret SQL failure in first insert' ];
        meeting_participant_expect_failure(
            'rollback_' . $rollback_failure,
            [ 'faults' => [ 'insert:1' => $primary_fault, 'rollback' => $rollback_fault ] ],
            'meeting_participants_write_failed',
            'write',
            true,
            true
        );
    }
}

function meeting_participant_test_zero_results_and_effect_gates() {
    [ $service, $wpdb ] = meeting_participant_world( [
        'zero_upsert_fixture' => true,
        'delete_zero_remove_user' => 1,
        'faults' => [
            'start' => [ 'result' => 0 ],
            'insert:1' => [ 'result' => 0 ],
            'commit' => [ 'result' => 0 ],
        ],
    ] );
    $result = $service->replace_participants( 42, 500, meeting_participant_requested(), true );
    meeting_participant_assert( is_array( $result ), 'zero START, duplicate upsert, DELETE and COMMIT results are accepted when readback matches' );
    meeting_participant_same( [ 2, 3, 4 ], $wpdb->active_user_ids( 500, 42 ), 'zero-result control reaches requested active set' );
    meeting_participant_same( 0, $wpdb->delete_affected, 'DELETE returns zero because the removed row was already absent' );
    meeting_participant_same( 0, $wpdb->rollback_attempts, 'zero-result successful transaction does not roll back' );
    meeting_participant_same( [ [ 'start', false, true, 0 ], [ 'commit', true, false, 0 ] ], $wpdb->transaction_transitions, 'zero START and COMMIT still open and close a real fake transaction' );
    meeting_participant_assert( ! $wpdb->transaction_active, 'zero COMMIT closes the transaction before callbacks' );
    $insert_commands = array_values( array_filter( $wpdb->commands, static function( $command ) { return strpos( (string) ( $command[1] ?? '' ), 'INSERT INTO wp_iarf_group_meeting_participants' ) !== false; } ) );
    meeting_participant_same( [ true, true, true ], array_column( $insert_commands, 2 ), 'participant writes execute while the zero-result START transaction is active' );
    $commit_command = array_values( array_filter( $wpdb->commands, static function( $command ) { return strtoupper( trim( (string) ( $command[1] ?? '' ) ) ) === 'COMMIT'; } ) )[0];
    meeting_participant_same( true, $commit_command[2], 'zero-result COMMIT executes while the transaction is active' );
    foreach ( array_filter( $GLOBALS['meeting_participant_fixture']['effects'], static function( $effect ) { return $effect['kind'] === 'notify'; } ) as $effect ) {
        meeting_participant_assert( false === $effect['transaction_active'], 'zero-result transaction delivers invitations after commit' );
    }

    [ $service, $wpdb ] = meeting_participant_world();
    $result = $service->replace_participants( 42, 500, meeting_participant_requested(), false );
    meeting_participant_assert( is_array( $result ), 'notify_new false replacement succeeds' );
    meeting_participant_same( 0, count( array_filter( $GLOBALS['meeting_participant_fixture']['effects'], static function( $effect ) { return $effect['kind'] === 'notify'; } ) ), 'notify_new false suppresses invitation delivery' );
    meeting_participant_same( 3, count( array_filter( $GLOBALS['meeting_participant_fixture']['effects'], static function( $effect ) { return $effect['kind'] === 'subscribe'; } ) ), 'notify_new false retains subscriptions' );

    [ $service, $wpdb ] = meeting_participant_world( [ 'activity_id' => 0 ] );
    $result = $service->replace_participants( 42, 500, meeting_participant_requested(), true );
    meeting_participant_assert( is_array( $result ), 'activity-less replacement succeeds' );
    meeting_participant_same( [], $GLOBALS['meeting_participant_fixture']['effects'], 'activity id zero suppresses subscriber, subscription, and invitation hooks' );

    [ $service, $wpdb ] = meeting_participant_world();
    $first = $service->replace_participants( 42, 500, meeting_participant_requested(), true );
    meeting_participant_assert( is_array( $first ), 'first replacement succeeds before repeated-replacement control' );
    $notifications_before = count( array_filter( $GLOBALS['meeting_participant_fixture']['effects'], static function( $effect ) { return $effect['kind'] === 'notify'; } ) );
    $GLOBALS['meeting_participant_fixture']['effects'] = [];
    $second = $service->replace_participants( 42, 500, [ 2, 3, 4 ], true );
    meeting_participant_assert( is_array( $second ), 'repeated replacement succeeds' );
    meeting_participant_same( 0, count( array_filter( $GLOBALS['meeting_participant_fixture']['effects'], static function( $effect ) { return $effect['kind'] === 'notify'; } ) ), 'repeated replacement sends no new invitations' );
    meeting_participant_same( 2, $notifications_before, 'first replacement notified only its new active users' );
    meeting_participant_same( [ 2 ], $GLOBALS['meeting_participant_fixture']['subscribers'], 'repeated replacement preserves subscriber metadata' );
}

function meeting_participant_test_100_target_measurement() {
    $participants = [];
    for ( $user_id = 1; $user_id <= 100; $user_id++ ) {
        $participants[] = (object) [ 'id' => 1000 + $user_id, 'meeting_id' => 500, 'group_id' => 42, 'user_id' => $user_id, 'role' => 'invitee', 'status' => 'invited', 'invited_by' => 70, 'created_at' => '2026-09-01 10:00:00', 'updated_at' => '2026-09-01 10:00:00' ];
    }
    [ $service, $wpdb ] = meeting_participant_world( [ 'participants' => $participants ] );
    $requested = range( 1, 100 );
    $started = hrtime( true );
    $result = ( new IARF_Meeting_Participant_Store() )->replace( 42, 500, $requested, 88 );
    $duration_us = ( hrtime( true ) - $started ) / 1000;
    meeting_participant_assert( is_array( $result ), '100-target store measurement completes' );
    $participant_sql_count = count( array_filter( $wpdb->commands, static function( $command ) { return is_string( $command[1] ?? null ) && strpos( $command[1], 'wp_iarf_group_meeting_participants' ) !== false; } ) );
    $serialized_bytes = strlen( json_encode( $result['rows'] ) );
    $GLOBALS['meeting_participant_fixture']['measurement'] = [
        'targets' => 100,
        'participant_sql_calls' => $participant_sql_count,
        'duration_us_fake_wpdb' => round( $duration_us, 2 ),
        'serialized_rows_bytes' => $serialized_bytes,
    ];
}

$GLOBALS['meeting_participant_assertions'] = 0;
meeting_participant_test_success_and_side_effects();
meeting_participant_test_store_result();
meeting_participant_test_permission_and_read_failures();
meeting_participant_test_fault_matrix();
meeting_participant_test_zero_results_and_effect_gates();
meeting_participant_test_100_target_measurement();

echo 'Meeting participant transaction fixture passed (' . (int) $GLOBALS['meeting_participant_assertions'] . " assertions).\n";
echo '100-target fake-WPDB measurement: ' . json_encode( $GLOBALS['meeting_participant_fixture']['measurement'], JSON_UNESCAPED_SLASHES ) . "\n";
