<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
    private string $code;
    private string $message;
    private $data;

    public function __construct( string $code = '', string $message = '', $data = null ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_current_user_id(): int { return (int) ( $GLOBALS['poll_test_user_id'] ?? 0 ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_kses_post( $value ): string { return preg_replace( '#<script\b[^>]*>.*?</script>#is', '', (string) $value ) ?? ''; }
function remove_accents( string $text ): string { return $text; }
function sanitize_title( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_-]+/i', '-', trim( (string) $value ) ) ?? '' ); }
function current_time( string $type ): string { return '2026-10-30 12:00:00'; }
function home_url( string $path = '' ): string { return 'https://example.test' . $path; }
function wp_json_encode( $value ): string { return (string) json_encode( $value ); }
function bp_core_get_user_displayname( int $user_id ): string { return 'User ' . $user_id; }
function iarf_default_iana_timezone(): string { return 'UTC'; }
function iarf_is_valid_iana_timezone( $timezone ): bool {
    return is_string( $timezone ) && in_array( $timezone, DateTimeZone::listIdentifiers(), true );
}
function groups_get_group( array $args ): object {
    return (object) [ 'id' => (int) ( $args['group_id'] ?? 0 ), 'status' => (string) ( $GLOBALS['poll_test_group_status'] ?? 'public' ) ];
}
function groups_is_user_member( int $user_id, int $group_id ): bool { return 24 === $user_id && 5 === $group_id; }
function groups_is_user_admin( int $user_id, int $group_id ): bool { return false; }
function groups_is_user_mod( int $user_id, int $group_id ): bool { return false; }
function is_super_admin( int $user_id = 0 ): bool { return false; }
function iarf_meetings_user_is_participant( int $user_id, int $meeting_id, int $group_id ): bool {
    return 41 === $meeting_id && 5 === $group_id && in_array( $user_id, [ 22, 23 ], true );
}

final class IARF_Meetings_Service {
    public function can_view_meeting( $group_id, $meeting_id, $user_id = null ): bool { return true; }
    public function get_meeting( $group_id, $meeting_id ) { return [ 'scheduling_poll_id' => 7 ]; }
}

final class IARF_Scheduling_Poll_Notification_Service {
    public static array $events = [];

    public static function record_response_event( $poll, $response_id, $event_type, $actor_user_id, $participant_user_id, $participant_name, $response_count ) {
        $db = $GLOBALS['wpdb'];
        self::$events[] = [
            'poll_id' => (int) $poll->poll_id,
            'response_id' => (int) $response_id,
            'event_type' => $event_type,
            'actor_user_id' => (int) $actor_user_id,
            'participant_user_id' => (int) $participant_user_id,
            'participant_name' => $participant_name,
            'response_count' => (int) $response_count,
            'in_transaction' => $db->in_transaction,
        ];
        return true;
    }
}

final class Scheduling_Poll_Response_Test_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public array $polls = [];
    public array $responses = [];
    public array $queries = [];
    public array $locked_statuses = [];
    public array $lock_reads_in_transaction = [];
    public bool $in_transaction = false;
    public bool $fail_begin = false;
    public bool $fail_commit = false;
    public bool $fail_response_insert = false;
    public bool $fail_response_update = false;
    public bool $fail_cleanup_update = false;
    public bool $fail_cleanup_delete = false;
    public bool $fail_poll_update = false;
    public bool $throw_response_insert = false;
    private ?array $snapshot = null;
    private int $next_response_id = 1;

    public function __construct( array $poll = [] ) {
        $this->polls[7] = (object) array_merge( $this->default_poll(), $poll );
    }

    public function default_poll(): array {
        return [
            'poll_id' => 7,
            'title' => 'Choose a time',
            'description' => '',
            'poll_options' => json_encode( $this->default_options() ),
            'settings' => json_encode( [
                'require_login' => true,
                'allow_vote_editing' => true,
                'timezone' => 'UTC',
                'duration_minutes' => 60,
            ] ),
            'bp_group_id' => 0,
            'meeting_id' => 0,
            'timezone' => 'UTC',
            'slug' => 'choose-a-time',
            'token' => 'public-token',
            'status' => 'open',
            'selected_option' => '',
            'selected_start_at' => null,
            'created_by' => 11,
            'created_at' => '2026-10-30 10:00:00',
            'updated_at' => '2026-10-30 10:00:00',
        ];
    }

    public function default_options(): array {
        return [
            [ 'value' => '2026-08-20 10:00', 'label' => '2026-08-20 10:00', 'start_at' => '2026-08-20T10:00:00+00:00', 'timezone' => 'UTC', 'date_only' => false ],
            [ 'value' => '2026-08-21 14:00', 'label' => '2026-08-21 14:00', 'start_at' => '2026-08-21T14:00:00+00:00', 'timezone' => 'UTC', 'date_only' => false ],
        ];
    }

    public function prepare( string $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $query = (string) preg_replace_callback(
                '/%[dfs]/',
                static function( array $match ) use ( $arg ): string {
                    if ( '%d' === $match[0] ) return (string) (int) $arg;
                    if ( '%f' === $match[0] ) return (string) (float) $arg;
                    return "'" . str_replace( "'", "''", (string) $arg ) . "'";
                },
                $query,
                1
            );
        }
        return $query;
    }

    public function query( string $query ) {
        $this->queries[] = $query;
        if ( 'START TRANSACTION' === $query ) {
            if ( $this->fail_begin ) return false;
            $this->snapshot = [
                'polls' => $this->clone_rows( $this->polls ),
                'responses' => $this->clone_rows( $this->responses ),
                'next_response_id' => $this->next_response_id,
            ];
            $this->in_transaction = true;
            return 1;
        }
        if ( 'COMMIT' === $query ) {
            if ( $this->fail_commit ) return false;
            $this->snapshot = null;
            $this->in_transaction = false;
            return 1;
        }
        if ( 'ROLLBACK' === $query ) {
            if ( null !== $this->snapshot ) {
                $this->polls = $this->clone_rows( $this->snapshot['polls'] );
                $this->responses = $this->clone_rows( $this->snapshot['responses'] );
                $this->next_response_id = $this->snapshot['next_response_id'];
            }
            $this->snapshot = null;
            $this->in_transaction = false;
            return 1;
        }
        return 1;
    }

    public function get_var( string $query ) {
        if ( false !== strpos( $query, 'SHOW TABLES LIKE' ) ) return $this->prefix . 'iarf_polls';
        if ( false !== strpos( $query, 'COUNT(*)' ) && preg_match( '/poll_id = (\d+)/', $query, $match ) ) {
            $poll_id = (int) $match[1];
            return count( array_filter( $this->responses, static fn( object $row ): bool => (int) $row->poll_id === $poll_id ) );
        }
        return null;
    }

    public function get_results( string $query ) {
        if ( false !== strpos( $query, 'FROM wp_iarf_poll_responses' ) ) {
            $poll_id = preg_match( '/poll_id = (\d+)/', $query, $match ) ? (int) $match[1] : 0;
            return array_map(
                static fn( object $response ): object => clone $response,
                array_values( array_filter( $this->responses, static fn( object $row ): bool => (int) $row->poll_id === $poll_id ) )
            );
        }
        if ( false !== strpos( $query, 'FROM wp_iarf_polls' ) ) {
            return array_map( static fn( object $poll ): object => clone $poll, array_values( $this->polls ) );
        }
        return [];
    }

    public function get_row( string $query ) {
        if ( false !== strpos( $query, 'FROM wp_iarf_poll_responses' ) && preg_match( "/participant_key = '((?:[^']|'')*)'/", $query, $match ) ) {
            $key = str_replace( "''", "'", $match[1] );
            $poll_id = preg_match( '/poll_id = (\d+)/', $query, $poll_match ) ? (int) $poll_match[1] : 0;
            foreach ( $this->responses as $response ) {
                if ( (int) $response->poll_id === $poll_id && $response->participant_key === $key ) return clone $response;
            }
            return null;
        }
        if ( false !== strpos( $query, 'FROM wp_iarf_polls' ) && preg_match( '/poll_id = (\d+)/', $query, $match ) ) {
            $poll_id = (int) $match[1];
            if ( false !== strpos( $query, 'FOR UPDATE' ) ) {
                $this->locked_statuses[] = isset( $this->polls[ $poll_id ] ) ? (string) $this->polls[ $poll_id ]->status : null;
                $this->lock_reads_in_transaction[] = $this->in_transaction;
            }
            return isset( $this->polls[ $poll_id ] ) ? clone $this->polls[ $poll_id ] : null;
        }
        if ( false !== strpos( $query, 'FROM wp_iarf_polls' ) && false !== strpos( $query, 'WHERE token =' ) ) {
            if ( preg_match( "/token = '([^']*)'/", $query, $token_match ) ) {
                $poll = $this->polls[7] ?? null;
                if ( $poll && $poll->token === $token_match[1] ) return clone $poll;
            }
        }
        return null;
    }

    public function insert( string $table, array $data ) {
        if ( $this->prefix . 'iarf_poll_responses' !== $table ) return false;
        if ( $this->throw_response_insert ) throw new RuntimeException( 'injected response insert exception' );
        if ( $this->fail_response_insert ) return false;
        $data['response_id'] = $this->next_response_id++;
        $this->insert_id = $data['response_id'];
        $this->responses[] = (object) $data;
        return 1;
    }

    public function update( string $table, array $data, array $where ) {
        if ( $this->prefix . 'iarf_poll_responses' === $table ) {
            $is_submission = array_key_exists( 'participant_key', $data );
            if ( $is_submission && $this->fail_response_update ) return false;
            if ( ! $is_submission && array_key_exists( 'selected_options', $data ) && $this->fail_cleanup_update ) return false;
            foreach ( $this->responses as $response ) {
                if ( (int) $response->response_id !== (int) ( $where['response_id'] ?? 0 ) ) continue;
                foreach ( $data as $key => $value ) $response->{$key} = $value;
                return 1;
            }
            return 0;
        }

        if ( $this->prefix . 'iarf_polls' !== $table ) return false;
        if ( $this->fail_poll_update ) return false;
        $poll_id = (int) ( $where['poll_id'] ?? 0 );
        if ( ! isset( $this->polls[ $poll_id ] ) ) return 0;
        foreach ( $data as $key => $value ) $this->polls[ $poll_id ]->{$key} = $value;
        return 1;
    }

    public function delete( string $table, array $where ) {
        if ( $this->prefix . 'iarf_poll_responses' !== $table ) return false;
        if ( isset( $where['poll_id'] ) ) {
            $before = count( $this->responses );
            $this->responses = array_values( array_filter(
                $this->responses,
                static fn( object $response ): bool => (int) $response->poll_id !== (int) $where['poll_id']
            ) );
            return $before - count( $this->responses );
        }
        if ( $this->fail_cleanup_delete ) return false;
        foreach ( $this->responses as $index => $response ) {
            if ( (int) $response->response_id !== (int) ( $where['response_id'] ?? 0 ) ) continue;
            array_splice( $this->responses, $index, 1 );
            return 1;
        }
        return 0;
    }

    public function add_response( int $id, string $participant_key, array $selected, int $user_id = 22, string $name = 'Existing User' ): void {
        $this->responses[] = (object) [
            'response_id' => $id,
            'poll_id' => 7,
            'user_id' => $user_id,
            'participant_key' => $participant_key,
            'participant_name' => $name,
            'selected_options' => json_encode( $selected ),
            'created_at' => '2026-10-30 11:00:00',
            'updated_at' => '2026-10-30 11:00:00',
        ];
        $this->next_response_id = max( $this->next_response_id, $id + 1 );
    }

    public function response_by_key( string $key ): ?object {
        foreach ( $this->responses as $response ) if ( $response->participant_key === $key ) return $response;
        return null;
    }

    private function clone_rows( array $rows ): array {
        return array_map( static fn( object $row ): object => clone $row, $rows );
    }
}

function poll_test_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Scheduling poll response logic test failed: {$message}\n" );
        exit( 1 );
    }
}

function poll_test_error( $result, string $code, string $message ): void {
    poll_test_assert( is_wp_error( $result ), $message . ' (expected WP_Error)' );
    poll_test_assert( $code === $result->get_error_code(), $message . ' (wrong error code: ' . $result->get_error_code() . ')' );
}

function poll_test_new_db( array $poll = [] ): Scheduling_Poll_Response_Test_DB {
    $db = new Scheduling_Poll_Response_Test_DB( $poll );
    $GLOBALS['wpdb'] = $db;
    IARF_Scheduling_Poll_Notification_Service::$events = [];
    return $db;
}

function poll_test_option_values(): array {
    return [ '2026-08-20 10:00', '2026-08-21 14:00' ];
}

function poll_test_revision( $service, int $user_id = 22 ): string {
    $poll = $service->get_scheduler_poll( 7, $user_id );
    poll_test_assert( ! is_wp_error( $poll ), 'could not read a poll revision for a request fixture' );
    poll_test_assert( is_string( $poll->options_revision ?? null ), 'hydrated poll omitted options_revision' );
    return $poll->options_revision;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-polls-service.php';

$service = new IARF_Polls_Service();
$GLOBALS['poll_test_user_id'] = 22;
$GLOBALS['poll_test_group_status'] = 'public';

// None is stored in the existing response row, counted once, and projected as a derived flag.
$db = poll_test_new_db();
$first = $service->submit_scheduler_response( 7, [ 'selected_options' => [ '2026-08-20 10:00' ] ], 22 );
poll_test_assert( ! is_wp_error( $first ), 'a valid date response was rejected' );
poll_test_assert( is_string( $first->options_revision ?? null ), 'hydrated poll omitted options_revision' );
poll_test_assert( 1 === $first->response_count && 1 === count( $first->responses ), 'a date response was not counted as one row' );
poll_test_assert( false === $first->responses[0]['none_available'], 'a nonempty response projected none_available=true' );
poll_test_assert( false === $first->current_user_response['none_available'], 'current_user_response is missing the derived none_available field for a date response' );
poll_test_assert( false === IARF_Scheduling_Poll_Notification_Service::$events[0]['in_transaction'], 'response notification ran before commit' );
poll_test_assert( 'created' === IARF_Scheduling_Poll_Notification_Service::$events[0]['event_type'] && 22 === IARF_Scheduling_Poll_Notification_Service::$events[0]['actor_user_id'] && 'User 22' === IARF_Scheduling_Poll_Notification_Service::$events[0]['participant_name'], 'created notification signature fields changed' );
poll_test_assert( 1 === IARF_Scheduling_Poll_Notification_Service::$events[0]['response_count'], 'notification response_count did not count the new response row' );
poll_test_assert( true === $db->lock_reads_in_transaction[0], 'submission did not SELECT the poll FOR UPDATE inside its transaction' );

$response_id = (int) $db->response_by_key( 'user:22' )->response_id;
$none = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true, 'expected_options_revision' => $first->options_revision ], 22 );
poll_test_assert( ! is_wp_error( $none ), 'explicit none response was rejected' );
poll_test_assert( '[]' === $db->response_by_key( 'user:22' )->selected_options, 'explicit none was not persisted as JSON []' );
poll_test_assert( $response_id === (int) $db->response_by_key( 'user:22' )->response_id, 'changing date response to none created a second row' );
poll_test_assert( 1 === $none->response_count && true === $none->current_user_response['none_available'] && true === $none->responses[0]['none_available'], 'none response count or hydrated response projection is wrong' );
poll_test_assert( 2 === count( IARF_Scheduling_Poll_Notification_Service::$events ), 'date-to-none did not emit exactly one update event' );
poll_test_assert( 'updated' === IARF_Scheduling_Poll_Notification_Service::$events[1]['event_type'], 'date-to-none notification did not retain the existing updated event type' );

$event_count = count( IARF_Scheduling_Poll_Notification_Service::$events );
$quiet_none = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true, 'expected_options_revision' => $none->options_revision ], 22 );
poll_test_assert( ! is_wp_error( $quiet_none ), 'same-none resubmission failed' );
poll_test_assert( $event_count === count( IARF_Scheduling_Poll_Notification_Service::$events ), 'same-none resubmission emitted a duplicate notification' );

$back_to_date = $service->submit_scheduler_response( 7, [ 'selected_options' => [ '2026-08-21 14:00' ] ], 22 );
poll_test_assert( ! is_wp_error( $back_to_date ), 'none-to-date resubmission failed' );
poll_test_assert( $response_id === (int) $db->response_by_key( 'user:22' )->response_id, 'none-to-date created a second participant row' );
poll_test_assert( false === $back_to_date->current_user_response['none_available'], 'date response projected none_available=true' );
poll_test_assert( 3 === count( IARF_Scheduling_Poll_Notification_Service::$events ), 'none-to-date did not emit exactly one update event' );

$no_flag = $service->submit_scheduler_response( 7, [ 'selected_options' => [] ], 24 );
poll_test_error( $no_flag, 'no_selection', 'an empty response without the explicit flag was accepted' );
poll_test_assert( 'Choose at least one date or explicitly select that none of the dates work.' === $no_flag->get_error_message(), 'no_selection message differs from the supplied API contract' );
$false_flag = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => false ], 24 );
poll_test_error( $false_flag, 'no_selection', 'false plus empty selection was accepted' );
$invalid_flag = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => 1 ], 24 );
poll_test_error( $invalid_flag, 'invalid_availability', 'a nonboolean none_available flag was accepted' );
poll_test_assert( 'Choose dates or explicitly select that none of the dates work.' === $invalid_flag->get_error_message(), 'invalid_availability message differs from the supplied API contract' );
$conflict = $service->submit_scheduler_response( 7, [ 'selected_options' => [ '2026-08-20 10:00' ], 'none_available' => true ], 24 );
poll_test_error( $conflict, 'conflicting_availability', 'none plus a selected date was accepted' );
poll_test_assert( 'A none-of-the-dates response cannot include selected dates.' === $conflict->get_error_message(), 'conflicting_availability message differs from the supplied API contract' );
$invalid_option = $service->submit_scheduler_response( 7, [ 'selected_options' => [ 'not-an-option' ] ], 24 );
poll_test_error( $invalid_option, 'invalid_option', 'an unknown date option was accepted' );
$missing_none_revision = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true ], 24 );
poll_test_error( $missing_none_revision, 'poll_options_changed', 'none response without an expected options revision was accepted' );
$malformed_revision = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true, 'expected_options_revision' => 123 ], 24 );
poll_test_error( $malformed_revision, 'poll_options_changed', 'none response with a nonstring revision was accepted' );
$wrong_revision = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true, 'expected_options_revision' => 'not-a-revision' ], 24 );
poll_test_error( $wrong_revision, 'poll_options_changed', 'none response with a wrong revision was accepted' );
poll_test_assert( 'The offered dates have changed. Review the latest dates before responding.' === $wrong_revision->get_error_message(), 'poll_options_changed message differs from the supplied API contract' );

$stale_none_db = poll_test_new_db();
$stale_none_revision = poll_test_revision( $service );
$stale_none_update = $service->update_scheduler_poll( 7, [ 'poll_options' => [ '2026-08-20 10:00', '2026-08-21 14:00', '2026-08-22 09:00' ] ], 11 );
poll_test_assert( ! is_wp_error( $stale_none_update ), 'new offering could not be saved for the stale-revision check' );
$stale_none = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true, 'expected_options_revision' => $stale_none_revision ], 24 );
poll_test_error( $stale_none, 'poll_options_changed', 'none response with stale revision after a new offering was accepted' );
poll_test_assert( [] === $stale_none_db->responses && [] === IARF_Scheduling_Poll_Notification_Service::$events, 'stale none response wrote a row or emitted a notification' );
$fresh_none = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true, 'expected_options_revision' => poll_test_revision( $service ) ], 24 );
poll_test_assert( ! is_wp_error( $fresh_none ) && 1 === $fresh_none->response_count, 'fresh revision did not authorize an explicit-none response' );

$stale_timezone_db = poll_test_new_db();
$stale_timezone_revision = poll_test_revision( $service );
$stale_timezone_update = $service->update_scheduler_poll( 7, [ 'settings' => [ 'timezone' => 'America/New_York' ] ], 11 );
poll_test_assert( ! is_wp_error( $stale_timezone_update ), 'timezone update failed for the stale-revision check' );
$stale_timezone_none = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true, 'expected_options_revision' => $stale_timezone_revision ], 24 );
poll_test_error( $stale_timezone_none, 'poll_options_changed', 'none response with stale revision after timezone change was accepted' );
poll_test_assert( [] === $stale_timezone_db->responses && [] === IARF_Scheduling_Poll_Notification_Service::$events, 'timezone-stale none response wrote a row or emitted a notification' );

$stale_date_db = poll_test_new_db();
$stale_date_revision = poll_test_revision( $service );
$service->update_scheduler_poll( 7, [ 'poll_options' => [ '2026-08-20 10:00', '2026-08-21 14:00', '2026-08-22 09:00' ] ], 11 );
$stale_date = $service->submit_scheduler_response( 7, [ 'selected_options' => [ '2026-08-20 10:00' ], 'expected_options_revision' => $stale_date_revision ], 24 );
poll_test_error( $stale_date, 'poll_options_changed', 'date response with a supplied stale revision was accepted' );
poll_test_assert( [] === $stale_date_db->responses && [] === IARF_Scheduling_Poll_Notification_Service::$events, 'stale date response wrote a row or emitted a notification' );

// Login, guest identity, authenticated canonical identity, edit policy, and invite privacy stay intact.
$login_db = poll_test_new_db();
$guest_login = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true ], 0 );
poll_test_error( $guest_login, 'login_required', 'a guest bypassed require_login' );
$login_db->polls[7]->settings = json_encode( [ 'require_login' => false, 'allow_vote_editing' => true, 'timezone' => 'UTC', 'duration_minutes' => 60 ] );
$public_projection = $service->get_public_scheduler_poll( 'choose-a-time', 'public-token' );
poll_test_assert( ! is_wp_error( $public_projection ) && is_string( $public_projection->options_revision ?? null ), 'public poll read omitted options_revision' );
$missing_guest_key = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true ], 0 );
poll_test_error( $missing_guest_key, 'missing_participant', 'a guest without a participant key was accepted' );
$missing_guest_name = $service->submit_scheduler_response( 7, [ 'participant_key' => 'guest-a', 'selected_options' => [], 'none_available' => true ], 0 );
poll_test_error( $missing_guest_name, 'missing_name', 'a guest without a name was accepted' );
$guest_saved = $service->submit_scheduler_response( 7, [ 'participant_key' => 'guest-a', 'participant_name' => 'Guest A', 'selected_options' => [], 'none_available' => true, 'expected_options_revision' => poll_test_revision( $service, 0 ) ], 0 );
poll_test_assert( ! is_wp_error( $guest_saved ) && null !== $login_db->response_by_key( 'guest:guest-a' ), 'valid named guest response was not saved' );

$canonical = $service->submit_scheduler_response( 7, [ 'participant_key' => 'somebody-else', 'participant_name' => 'Spoofed', 'selected_options' => [], 'none_available' => true, 'expected_options_revision' => poll_test_revision( $service, 22 ) ], 22 );
poll_test_assert( ! is_wp_error( $canonical ), 'authenticated none response was rejected' );
poll_test_assert( null !== $login_db->response_by_key( 'user:22' ) && 'User 22' === $login_db->response_by_key( 'user:22' )->participant_name, 'authenticated response did not use canonical user identity' );
$canonical_notifications = count( IARF_Scheduling_Poll_Notification_Service::$events );
$login_db->polls[7]->settings = json_encode( [ 'require_login' => false, 'allow_vote_editing' => false, 'timezone' => 'UTC', 'duration_minutes' => 60 ] );
$edit_disabled = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true, 'expected_options_revision' => poll_test_revision( $service, 22 ) ], 22 );
poll_test_error( $edit_disabled, 'already_voted', 'allow_vote_editing=false was bypassed by an identical none response' );
poll_test_assert( $canonical_notifications === count( IARF_Scheduling_Poll_Notification_Service::$events ), 'rejected repeat emitted a notification' );

$privacy_db = poll_test_new_db( [ 'bp_group_id' => 5, 'meeting_id' => 41 ] );
$privacy_db->polls[7]->settings = json_encode( [ 'require_login' => true, 'allow_vote_editing' => true, 'timezone' => 'UTC', 'duration_minutes' => 60 ] );
$privacy_db->add_response( 1, 'user:22', [], 22, 'User 22' );
$privacy_db->add_response( 2, 'user:23', [ '2026-08-21 14:00' ], 23, 'User 23' );
$GLOBALS['poll_test_group_status'] = 'private';
$invite_projection = $service->get_scheduler_poll( 7, 22 );
poll_test_assert( ! is_wp_error( $invite_projection ) && 1 === count( $invite_projection->responses ), 'meeting invitee response privacy widened' );
poll_test_assert( 1 === (int) $invite_projection->responses[0]['response_id'] && true === $invite_projection->responses[0]['none_available'], 'invitee projection lost the private explicit-none response' );
poll_test_assert( is_string( $invite_projection->options_revision ?? null ), 'invite-only poll projection omitted options_revision before its early return' );
poll_test_assert( ! property_exists( $invite_projection, 'response_count' ), 'invitee projection disclosed an aggregate response count' );
$GLOBALS['poll_test_group_status'] = 'public';

// Slot cleanup respects signatures, ordering, removals, additions, and timezone re-normalization.
$empty_cleanup_db = poll_test_new_db();
$empty_cleanup = $service->update_scheduler_poll( 7, [ 'poll_options' => [ '2026-08-20 11:00' ] ], 11 );
poll_test_assert( ! is_wp_error( $empty_cleanup ) && [] === $empty_cleanup_db->responses, 'an empty response result set blocked option cleanup' );

$cleanup_db = poll_test_new_db();
$cleanup_db->add_response( 1, 'user:22', [ '2026-08-20 10:00', '2026-08-21 14:00' ] );
$cleanup_db->add_response( 2, 'user:23', [ '2026-08-21 14:00' ], 23 );
$cleanup_db->add_response( 3, 'user:24', [], 24, 'None' );
$unchanged_revision = poll_test_revision( $service );
$original_option_bytes = $cleanup_db->polls[7]->poll_options;
$original_row_bytes = array_map( static fn( object $row ): string => $row->selected_options, $cleanup_db->responses );
$unchanged = $service->update_scheduler_poll( 7, [ 'poll_options' => $cleanup_db->default_options() ], 11 );
poll_test_assert( ! is_wp_error( $unchanged ), 'unchanged open option payload was rejected' );
poll_test_assert( $unchanged_revision === poll_test_revision( $service ), 'unchanged option payload changed options_revision' );
poll_test_assert( $original_option_bytes === $cleanup_db->polls[7]->poll_options, 'unchanged option payload rewrote historical poll_options bytes' );
poll_test_assert( $original_row_bytes === array_map( static fn( object $row ): string => $row->selected_options, $cleanup_db->responses ), 'unchanged option payload rewrote response bytes' );

$reordered_options = array_reverse( $cleanup_db->default_options() );
$reordered = $service->update_scheduler_poll( 7, [ 'poll_options' => $reordered_options ], 11 );
poll_test_assert( ! is_wp_error( $reordered ), 'reordering open options failed' );
poll_test_assert( 3 === count( $cleanup_db->responses ), 'reorder incorrectly deleted a response, including explicit none' );
poll_test_assert( $original_row_bytes === array_map( static fn( object $row ): string => $row->selected_options, $cleanup_db->responses ), 'reorder needlessly rewrote response bytes' );

$removed = $service->update_scheduler_poll( 7, [ 'poll_options' => [ $cleanup_db->default_options()[1] ] ], 11 );
poll_test_assert( ! is_wp_error( $removed ), 'removing an open option failed' );
poll_test_assert( '["2026-08-21 14:00"]' === $cleanup_db->response_by_key( 'user:22' )->selected_options, 'removed slot was not filtered from a multi-date response' );
poll_test_assert( '["2026-08-21 14:00"]' === $cleanup_db->response_by_key( 'user:23' )->selected_options, 'surviving slot response was rewritten or removed' );
poll_test_assert( null !== $cleanup_db->response_by_key( 'user:24' ), 'removal-only update deleted an explicit-none response' );

$added_options = [ $cleanup_db->default_options()[1], '2026-08-22 09:00' ];
$added = $service->update_scheduler_poll( 7, [ 'poll_options' => $added_options ], 11 );
poll_test_assert( ! is_wp_error( $added ), 'adding an open option failed' );
poll_test_assert( null === $cleanup_db->response_by_key( 'user:24' ), 'explicit-none response survived an added offering' );

$timezone_db = poll_test_new_db();
$timezone_db->add_response( 1, 'user:22', [ '2026-08-20 10:00' ] );
$timezone_db->add_response( 2, 'user:23', [], 23, 'None' );
$timezone_result = $service->update_scheduler_poll( 7, [ 'settings' => [ 'timezone' => 'America/New_York' ] ], 11 );
poll_test_assert( ! is_wp_error( $timezone_result ), 'open timezone change without explicit options failed' );
$timezone_options = json_decode( $timezone_db->polls[7]->poll_options, true );
poll_test_assert( 'America/New_York' === $timezone_options[0]['timezone'], 'timezone change left existing options in the old timezone' );
poll_test_assert( '2026-08-20T14:00:00+00:00' === $timezone_options[0]['start_at'], 'timezone change did not re-normalize the option start_at' );
poll_test_assert( null === $timezone_db->response_by_key( 'user:22' ), 'changed slot retained an ordinary response by raw value alone' );
poll_test_assert( null === $timezone_db->response_by_key( 'user:23' ), 'changed offered slots retained an explicit-none response' );

$equivalent_db = poll_test_new_db();
$legacy_options = $equivalent_db->default_options();
$legacy_options[0]['start_at'] = '2026-08-20T10:00:00Z';
$equivalent_db->polls[7]->poll_options = json_encode( $legacy_options );
$equivalent_db->add_response( 1, 'user:22', [ '2026-08-20 10:00' ] );
$equivalent_revision = poll_test_revision( $service );
$equivalent_bytes = $equivalent_db->polls[7]->poll_options;
$equivalent = $service->update_scheduler_poll( 7, [ 'poll_options' => $equivalent_db->default_options() ], 11 );
poll_test_assert( ! is_wp_error( $equivalent ), 'equivalent UTC timestamp spelling was treated as an invalid option change' );
poll_test_assert( $equivalent_revision === poll_test_revision( $service ), 'equivalent UTC timestamp spelling changed options_revision' );
poll_test_assert( $equivalent_bytes === $equivalent_db->polls[7]->poll_options, 'equivalent UTC timestamp spelling rewrote historical option bytes' );
poll_test_assert( null !== $equivalent_db->response_by_key( 'user:22' ), 'equivalent UTC timestamp spelling erased a response' );

$changed_slot_db = poll_test_new_db();
$changed_slot_db->add_response( 1, 'user:22', [ '2026-08-20 10:00' ] );
$changed_slot_db->add_response( 2, 'user:23', [], 23, 'None' );
$changed_slot = $service->update_scheduler_poll( 7, [ 'poll_options' => [ '2026-08-20 11:00', '2026-08-21 14:00' ] ], 11 );
poll_test_assert( ! is_wp_error( $changed_slot ), 'changing an open slot definition failed' );
poll_test_assert( null === $changed_slot_db->response_by_key( 'user:22' ), 'changed slot retained a response through a raw-value comparison' );
poll_test_assert( null === $changed_slot_db->response_by_key( 'user:23' ), 'changed slot set retained an explicit-none response' );

$duration_db = poll_test_new_db();
$duration_db->add_response( 1, 'user:22', [ '2026-08-20 10:00' ] );
$duration_db->add_response( 2, 'user:23', [], 23, 'None' );
$duration_revision = poll_test_revision( $service );
$duration_bytes = array_map( static fn( object $row ): string => $row->selected_options, $duration_db->responses );
$duration_update = $service->update_scheduler_poll( 7, [ 'title' => 'Duration metadata title', 'description' => 'Duration metadata description', 'settings' => [ 'duration_minutes' => 90 ] ], 11 );
poll_test_assert( ! is_wp_error( $duration_update ), 'open duration-only setting change failed' );
poll_test_assert( $duration_revision === poll_test_revision( $service ), 'title, description, or duration changed options_revision' );
poll_test_assert( $duration_bytes === array_map( static fn( object $row ): string => $row->selected_options, $duration_db->responses ), 'duration-only setting change cleared or rewrote responses' );

// Finalized polls permit metadata edits and identical options, while blocking every scheduling change.
$finalized_update_cases = [
    'addition' => [ 'poll_options' => [ '2026-08-20 10:00', '2026-08-21 14:00', '2026-08-22 09:00' ] ],
    'removal' => [ 'poll_options' => [ '2026-08-20 10:00' ] ],
    'reorder' => [ 'poll_options' => array_reverse( ( new Scheduling_Poll_Response_Test_DB() )->default_options() ) ],
    'timezone' => [ 'settings' => [ 'timezone' => 'America/New_York' ] ],
    'duration' => [ 'settings' => [ 'duration_minutes' => 90 ] ],
];
foreach ( [ 'called', 'closed' ] as $finalized_status ) {
    foreach ( $finalized_update_cases as $case_name => $change ) {
        $case_db = poll_test_new_db( [ 'status' => $finalized_status, 'selected_option' => '2026-08-20 10:00', 'selected_start_at' => '2026-08-20T10:00:00+00:00', 'meeting_id' => 41, 'bp_group_id' => 5 ] );
        $case_db->add_response( 1, 'user:22', [ '2026-08-20 10:00' ] );
        $case_db->add_response( 2, 'user:23', [], 23, 'None' );
        $poll_bytes = $case_db->polls[7]->poll_options;
        $response_bytes = array_map( static fn( object $row ): string => $row->selected_options, $case_db->responses );
        $result = $service->update_scheduler_poll( 7, $change, 11 );
        poll_test_error( $result, 'poll_finalized', $finalized_status . ' poll accepted ' . $case_name . ' scheduling change' );
        poll_test_assert( 409 === $result->get_error_data()['status'], 'poll_finalized did not return HTTP 409' );
        poll_test_assert( $poll_bytes === $case_db->polls[7]->poll_options, 'rejected finalized edit changed historical poll_options' );
        poll_test_assert( $response_bytes === array_map( static fn( object $row ): string => $row->selected_options, $case_db->responses ), 'rejected finalized edit changed historical responses' );
        poll_test_assert( '2026-08-20 10:00' === $case_db->polls[7]->selected_option && '2026-08-20T10:00:00+00:00' === $case_db->polls[7]->selected_start_at, 'rejected finalized edit changed the winner fields' );
        poll_test_assert( 41 === (int) $case_db->polls[7]->meeting_id, 'rejected finalized edit changed the linked meeting field' );
    }
}
$finalized_db = poll_test_new_db( [ 'status' => 'called', 'selected_option' => '2026-08-20 10:00', 'selected_start_at' => '2026-08-20T10:00:00+00:00', 'meeting_id' => 41, 'bp_group_id' => 5 ] );
$finalized_db->add_response( 1, 'user:22', [ '2026-08-20 10:00' ] );
$finalized_db->add_response( 2, 'user:23', [], 23, 'None' );
$finalized_revision = poll_test_revision( $service );
$finalized_bytes = $finalized_db->polls[7]->poll_options;
$finalized_rows = array_map( static fn( object $row ): string => $row->selected_options, $finalized_db->responses );
$identical_finalized = $service->update_scheduler_poll( 7, [ 'title' => 'Final title', 'description' => 'Updated description', 'settings' => [ 'require_login' => false ], 'poll_options' => $finalized_db->default_options() ], 11 );
poll_test_assert( ! is_wp_error( $identical_finalized ), 'finalized poll rejected metadata edit with unchanged options' );
poll_test_assert( $finalized_revision === poll_test_revision( $service ), 'finalized metadata edit changed options_revision' );
poll_test_assert( $finalized_bytes === $finalized_db->polls[7]->poll_options, 'identical finalized options rewrote historical poll_options bytes' );
poll_test_assert( $finalized_rows === array_map( static fn( object $row ): string => $row->selected_options, $finalized_db->responses ), 'identical finalized options rewrote historical response bytes' );
poll_test_assert( '2026-08-20 10:00' === $finalized_db->polls[7]->selected_option, 'metadata edit changed the finalized winner' );
poll_test_assert( 41 === (int) $finalized_db->polls[7]->meeting_id, 'metadata edit changed the linked meeting field' );

// Every transactional failure restores the database snapshot and suppresses notifications.
$begin_failure_db = poll_test_new_db();
$begin_failure_db->fail_begin = true;
$begin_failure = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true, 'expected_options_revision' => poll_test_revision( $service ) ], 22 );
poll_test_error( $begin_failure, 'transaction_failed', 'failed transaction begin was not reported' );
poll_test_assert( 'Could not safely save this scheduling poll.' === $begin_failure->get_error_message(), 'transaction_failed message differs from the supplied API contract' );
poll_test_assert( [] === $begin_failure_db->responses && [] === IARF_Scheduling_Poll_Notification_Service::$events, 'failed begin wrote a response or emitted notification' );

$insert_failure_db = poll_test_new_db();
$insert_failure_db->fail_response_insert = true;
$insert_failure = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true, 'expected_options_revision' => poll_test_revision( $service ) ], 22 );
poll_test_error( $insert_failure, 'response_write_failed', 'failed response insert was not reported' );
poll_test_assert( [] === $insert_failure_db->responses && [] === IARF_Scheduling_Poll_Notification_Service::$events, 'failed response insert was not rolled back or emitted notification' );

$throw_failure_db = poll_test_new_db();
$throw_failure_db->throw_response_insert = true;
$throw_failure = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true, 'expected_options_revision' => poll_test_revision( $service ) ], 22 );
poll_test_error( $throw_failure, 'transaction_failed', 'thrown operation exception did not become a static transaction error' );
poll_test_assert( [] === $throw_failure_db->responses && [] === IARF_Scheduling_Poll_Notification_Service::$events, 'thrown operation exception was not rolled back or emitted notification' );

$response_update_failure_db = poll_test_new_db();
$response_update_failure_db->add_response( 1, 'user:22', [ '2026-08-20 10:00' ] );
$response_before_failure = $response_update_failure_db->response_by_key( 'user:22' )->selected_options;
$response_update_failure_db->fail_response_update = true;
$response_update_failure = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true, 'expected_options_revision' => poll_test_revision( $service ) ], 22 );
poll_test_error( $response_update_failure, 'response_write_failed', 'failed response update was not reported' );
poll_test_assert( $response_before_failure === $response_update_failure_db->response_by_key( 'user:22' )->selected_options && [] === IARF_Scheduling_Poll_Notification_Service::$events, 'failed response update changed data or emitted notification' );

$commit_failure_db = poll_test_new_db();
$commit_failure_db->fail_commit = true;
$commit_failure = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true, 'expected_options_revision' => poll_test_revision( $service ) ], 22 );
poll_test_error( $commit_failure, 'transaction_failed', 'failed transaction commit was not reported' );
poll_test_assert( [] === $commit_failure_db->responses && [] === IARF_Scheduling_Poll_Notification_Service::$events, 'commit failure did not restore rows or suppressed notification incorrectly' );
poll_test_assert( in_array( 'ROLLBACK', $commit_failure_db->queries, true ), 'commit failure did not issue rollback' );

$cleanup_update_failure_db = poll_test_new_db();
$cleanup_update_failure_db->add_response( 1, 'user:22', [ '2026-08-20 10:00', '2026-08-21 14:00' ] );
$cleanup_update_failure_db->fail_cleanup_update = true;
$cleanup_old_options = $cleanup_update_failure_db->polls[7]->poll_options;
$cleanup_old_response = $cleanup_update_failure_db->response_by_key( 'user:22' )->selected_options;
$cleanup_update_failure = $service->update_scheduler_poll( 7, [ 'poll_options' => [ '2026-08-21 14:00' ] ], 11 );
poll_test_error( $cleanup_update_failure, 'response_cleanup_failed', 'failed response cleanup update was not reported' );
poll_test_assert( 'Could not safely update the poll responses.' === $cleanup_update_failure->get_error_message(), 'response_cleanup_failed message differs from the supplied API contract' );
poll_test_assert( $cleanup_old_options === $cleanup_update_failure_db->polls[7]->poll_options && $cleanup_old_response === $cleanup_update_failure_db->response_by_key( 'user:22' )->selected_options, 'failed cleanup update did not roll back poll and response rows' );

$cleanup_delete_failure_db = poll_test_new_db();
$cleanup_delete_failure_db->add_response( 1, 'user:22', [] );
$cleanup_delete_failure_db->fail_cleanup_delete = true;
$cleanup_delete_options = $cleanup_delete_failure_db->polls[7]->poll_options;
$cleanup_delete_failure = $service->update_scheduler_poll( 7, [ 'poll_options' => [ '2026-08-20 10:00', '2026-08-21 14:00', '2026-08-22 09:00' ] ], 11 );
poll_test_error( $cleanup_delete_failure, 'response_cleanup_failed', 'failed response cleanup delete was not reported' );
poll_test_assert( $cleanup_delete_options === $cleanup_delete_failure_db->polls[7]->poll_options && 1 === count( $cleanup_delete_failure_db->responses ), 'failed cleanup delete did not roll back poll and response rows' );

$poll_write_failure_db = poll_test_new_db();
$poll_write_failure_db->add_response( 1, 'user:22', [ '2026-08-20 10:00', '2026-08-21 14:00' ] );
$poll_write_failure_db->fail_poll_update = true;
$poll_write_options = $poll_write_failure_db->polls[7]->poll_options;
$poll_write_response = $poll_write_failure_db->response_by_key( 'user:22' )->selected_options;
$poll_write_failure = $service->update_scheduler_poll( 7, [ 'poll_options' => [ '2026-08-21 14:00' ] ], 11 );
poll_test_error( $poll_write_failure, 'update_failed', 'failed poll metadata write was not reported' );
poll_test_assert( $poll_write_options === $poll_write_failure_db->polls[7]->poll_options && $poll_write_response === $poll_write_failure_db->response_by_key( 'user:22' )->selected_options, 'poll metadata failure did not roll back earlier response cleanup' );

// The status decision is based on the locked poll row; the independent reschedule owner still clears every row.
$locked_status_db = poll_test_new_db( [ 'status' => 'closed' ] );
$locked_status = $service->submit_scheduler_response( 7, [ 'selected_options' => [], 'none_available' => true ], 22 );
poll_test_error( $locked_status, 'poll_closed', 'submission ignored the locked closed status' );
poll_test_assert( 'closed' === end( $locked_status_db->locked_statuses ) && true === end( $locked_status_db->lock_reads_in_transaction ), 'closed status was not observed under SELECT FOR UPDATE' );

$reschedule_db = poll_test_new_db( [ 'status' => 'called', 'selected_option' => '2026-08-20 10:00', 'selected_start_at' => '2026-08-20T10:00:00+00:00' ] );
$reschedule_db->add_response( 1, 'user:22', [] );
$reschedule_db->add_response( 2, 'user:23', [ '2026-08-21 14:00' ], 23 );
$rescheduled = $service->reschedule_scheduler_poll( 7, [ 'poll_options' => [ '2026-08-25 10:00' ] ], 11 );
poll_test_assert( ! is_wp_error( $rescheduled ) && 'open' === $rescheduled->status, 'dedicated called-poll reschedule failed to reopen the poll' );
poll_test_assert( [] === $reschedule_db->responses, 'dedicated reschedule failed to clear explicit none and ordinary responses' );
poll_test_assert( '' === $reschedule_db->polls[7]->selected_option && null === $reschedule_db->polls[7]->selected_start_at, 'dedicated reschedule did not reset winner fields' );

poll_test_assert( count( $db->locked_statuses ) >= 4, 'submission did not consistently use the poll-row lock' );

echo "Scheduling poll response logic test passed.\n";
