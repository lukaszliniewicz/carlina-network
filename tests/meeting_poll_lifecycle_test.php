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

$GLOBALS['meeting_poll_test_user_id'] = 11;
$GLOBALS['meeting_poll_test_events'] = [];

function get_current_user_id(): int {
    return (int) $GLOBALS['meeting_poll_test_user_id'];
}

function sanitize_text_field( $value ): string {
    return trim( strip_tags( (string) $value ) );
}

function wp_kses_post( $value ): string {
    return preg_replace( '#<script\b[^>]*>.*?</script>#is', '', (string) $value ) ?? '';
}

function remove_accents( string $text ): string { return $text; }
function sanitize_title( $value ): string {
    return strtolower( preg_replace( '/[^a-z0-9_-]+/i', '-', trim( (string) $value ) ) ?? '' );
}

function current_time( string $type ): string {
    return '2026-08-08 12:00:00';
}

function home_url( string $path = '' ): string {
    return 'https://example.test' . $path;
}

function wp_json_encode( $value ): string {
    return (string) json_encode( $value );
}

function bp_core_get_user_displayname( int $user_id ): string {
    return 'Invitee ' . $user_id;
}

function groups_get_group( array $args ): object {
    return (object) [
        'id' => (int) ( $args['group_id'] ?? 0 ),
        'status' => (string) ( $GLOBALS['meeting_poll_test_group_status'] ?? 'public' ),
    ];
}

function groups_is_user_member( int $user_id, int $group_id ): bool {
    return 24 === $user_id && 5 === $group_id;
}

function groups_is_user_admin( int $user_id, int $group_id ): bool {
    return false;
}

function groups_is_user_mod( int $user_id, int $group_id ): bool {
    return false;
}

function is_super_admin( int $user_id = 0 ): bool {
    return false;
}

function iarf_meetings_user_is_participant( int $user_id, int $meeting_id, int $group_id ): bool {
    return 41 === $meeting_id && 5 === $group_id && in_array( $user_id, [ 22, 23 ], true );
}

final class IARF_Meetings_Service {
    public static int $mark_calls = 0;
    public static int $completion_calls = 0;
    public static array $last_mark_options = [];
    public static bool $fail_mark = false;
    public static bool $fail_completion = false;

    public function can_view_meeting( $group_id, $meeting_id, $user_id = null ): bool {
        return true;
    }

    public function get_meeting( $group_id, $meeting_id ) {
        return [ 'scheduling_poll_id' => 7 ];
    }

    public function mark_scheduled_from_poll( $meeting_id, $start_at, $option_value = '', $options = [] ) {
        self::$mark_calls++;
        self::$last_mark_options = (array) $options;
        $GLOBALS['meeting_poll_test_events'][] = 'meeting_state';
        if ( self::$fail_mark ) return new WP_Error( 'meeting_schedule_failed', 'Could not schedule the linked meeting.' );
        return [ 'meeting_id' => (int) $meeting_id ];
    }

    public function complete_scheduled_from_poll( $meeting_id, $options = [] ) {
        self::$completion_calls++;
        $GLOBALS['meeting_poll_test_events'][] = 'meeting_effects';
        if ( self::$fail_completion ) return new WP_Error( 'zoom_failed', 'The date was saved without a Zoom link.' );
        return [ 'id' => (int) $meeting_id ];
    }
}

/** Minimal outbox double: call-date tests own transaction ordering, while the
 * dedicated outbox test exercises leases/retries with its persistence fake. */
final class IARF_Poll_Completion_Outbox {
    public static int $intent_calls = 0;
    public static int $wake_calls = 0;
    public static array $last_options = [];

    public static function enqueue_call_intents( object $poll, array $options ): array {
        self::$intent_calls++;
        self::$last_options = $options;
        $GLOBALS['meeting_poll_test_events'][] = 'outbox_intent';
        return [ [ 'effect' => 'zoom', 'state' => 'queued' ] ];
    }

    public static function wake_poll( int $poll_id ): void {
        self::$wake_calls++;
        $GLOBALS['meeting_poll_test_events'][] = 'outbox_wake';
    }

    public static function completion_projection( int $poll_id, bool $can_manage ): array {
        return [ 'status' => 'processing', 'effects' => [] ];
    }
}

final class Meeting_Poll_Test_DB {
    public string $prefix = 'wp_';
    public array $polls = [];
    public array $responses = [];
    public array $updates = [];
    public bool $fail_poll_update = false;

    public function __construct() {
        $this->polls[7] = (object) [
            'poll_id' => 7,
            'title' => 'Pick a time',
            'description' => '',
            'poll_options' => json_encode( [
                [
                    'value' => '2026-08-20 10:00',
                    'label' => '2026-08-20 10:00',
                    'start_at' => '2026-08-20T10:00:00+00:00',
                    'timezone' => 'UTC',
                    'date_only' => false,
                ],
                [
                    'value' => '2026-08-21 14:00',
                    'label' => '2026-08-21 14:00',
                    'start_at' => '2026-08-21T14:00:00+00:00',
                    'timezone' => 'UTC',
                    'date_only' => false,
                ],
            ] ),
            'settings' => json_encode( [
                'require_login' => false,
                'allow_vote_editing' => true,
                'timezone' => 'UTC',
                'duration_minutes' => 60,
            ] ),
            'bp_group_id' => 5,
            'meeting_id' => 41,
            'timezone' => 'UTC',
            'slug' => 'pick-a-time',
            'token' => 'public-guest-secret',
            'status' => 'open',
            'selected_option' => '',
            'selected_start_at' => '',
            'created_by' => 11,
            'created_at' => '2026-08-08 10:00:00',
            'updated_at' => '2026-08-08 10:00:00',
        ];
        $this->responses = [
            (object) [
                'response_id' => 1,
                'poll_id' => 7,
                'user_id' => 22,
                'participant_key' => 'user:22',
                'participant_name' => 'Invitee One',
                'selected_options' => json_encode( [ '2026-08-20 10:00' ] ),
                'created_at' => '2026-08-08 10:00:00',
            ],
            (object) [
                'response_id' => 2,
                'poll_id' => 7,
                'user_id' => 23,
                'participant_key' => 'user:23',
                'participant_name' => 'Invitee Two',
                'selected_options' => json_encode( [ '2026-08-21 14:00' ] ),
                'created_at' => '2026-08-08 11:00:00',
            ],
        ];
    }

    public function prepare( string $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $query = (string) preg_replace_callback(
                '/%[dfsi]/',
                static function( array $match ) use ( $arg ): string {
                    if ( '%i' === $match[0] ) return (string) $arg;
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

    public function get_var( string $query ) {
        if ( false !== strpos( $query, 'SHOW TABLES LIKE' ) ) return $this->prefix . 'iarf_polls';
        if ( false !== strpos( $query, 'COUNT(*)' ) ) return count( $this->responses );
        return null;
    }

    public function get_col( string $query ): array { return []; }

    public function get_results( string $query ): array {
        if ( false !== strpos( $query, 'FROM wp_iarf_poll_responses' ) ) {
            return array_map( static fn( object $response ): object => clone $response, $this->responses );
        }
        if ( false !== strpos( $query, 'FROM wp_iarf_polls' ) ) {
            return array_map( static fn( object $poll ): object => clone $poll, array_values( $this->polls ) );
        }
        return [];
    }

    public function get_row( string $query ) {
        if ( false !== strpos( $query, 'FROM wp_iarf_poll_responses' ) && preg_match( "/participant_key = '([^']+)'/", $query, $match ) ) {
            foreach ( $this->responses as $response ) {
                if ( $response->participant_key === $match[1] ) return clone $response;
            }
            return null;
        }
        if ( false !== strpos( $query, 'FROM wp_iarf_polls' ) && preg_match( '/poll_id = (\d+)/', $query, $match ) ) {
            $poll_id = (int) $match[1];
            return isset( $this->polls[ $poll_id ] ) ? clone $this->polls[ $poll_id ] : null;
        }
        if ( false !== strpos( $query, 'FROM wp_iarf_polls' ) && false !== strpos( $query, 'WHERE token =' ) ) {
            return clone $this->polls[7];
        }
        return null;
    }

    public function query( string $query ) {
        $GLOBALS['meeting_poll_test_events'][] = $query;
        return 1;
    }

    public function update( string $table, array $data, array $where ) {
        $this->updates[] = compact( 'table', 'data', 'where' );
        if ( $table === $this->prefix . 'iarf_poll_responses' ) {
            foreach ( $this->responses as $response ) {
                if ( (int) $response->response_id !== (int) ( $where['response_id'] ?? 0 ) ) continue;
                foreach ( $data as $key => $value ) $response->{$key} = $value;
                return 1;
            }
            return 0;
        }
        if ( $table !== $this->prefix . 'iarf_polls' ) return 1;

        $GLOBALS['meeting_poll_test_events'][] = 'poll_state';
        if ( $this->fail_poll_update ) return false;
        $poll_id = (int) ( $where['poll_id'] ?? 0 );
        if ( ! isset( $this->polls[ $poll_id ] ) ) return 0;
        if ( isset( $where['status'] ) && $this->polls[ $poll_id ]->status !== $where['status'] ) return 0;
        foreach ( $data as $key => $value ) {
            $this->polls[ $poll_id ]->{$key} = $value;
        }
        return 1;
    }
}

function meeting_poll_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Meeting poll lifecycle test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-polls-service.php';

$db = new Meeting_Poll_Test_DB();
$GLOBALS['wpdb'] = $db;
$service = new IARF_Polls_Service();

$GLOBALS['meeting_poll_test_user_id'] = 22;
$public_list = $service->get_group_polls( 5, 22 );
meeting_poll_assert( 1 === count( $public_list ), 'the public group poll disappeared from its list projection' );
meeting_poll_assert( ! property_exists( $public_list[0], 'token' ), 'a public list projection exposed the raw guest token' );
meeting_poll_assert( ! property_exists( $public_list[0], 'guest_link' ), 'a public list projection exposed a guest URL containing the token' );
$public_detail = $service->get_scheduler_poll( 7, 22 );
meeting_poll_assert( ! property_exists( $public_detail, 'token' ), 'a numeric poll-detail projection exposed the raw guest token to a non-manager' );
meeting_poll_assert( ! property_exists( $public_detail, 'guest_link' ), 'a numeric poll-detail projection exposed a token-bearing guest URL to a non-manager' );

$GLOBALS['meeting_poll_test_user_id'] = 0;
$token_detail = $service->get_public_scheduler_poll( 'pick-a-time', 'public-guest-secret' );
meeting_poll_assert( ! is_wp_error( $token_detail ), 'the valid public guest capability could not load its poll' );
meeting_poll_assert( ! property_exists( $token_detail, 'token' ) && ! property_exists( $token_detail, 'guest_link' ), 'the public capability endpoint echoed its reusable guest secret' );

$GLOBALS['meeting_poll_test_user_id'] = 11;
$manager_list = $service->get_group_polls( 5, 11 );
meeting_poll_assert( 'public-guest-secret' === $manager_list[0]->token, 'the poll owner lost access to the guest token' );
meeting_poll_assert( false !== strpos( $manager_list[0]->guest_link, 'public-guest-secret' ), 'the poll owner lost the generated guest link' );
$manager_detail = $service->get_scheduler_poll( 7, 11 );
meeting_poll_assert( 'public-guest-secret' === $manager_detail->token, 'the poll owner lost guest-token management access on detail' );

// Invitees to a private linked meeting may submit and revise their own answer,
// but a meeting invitation does not reveal other invitees' names or choices.
$db->polls[7]->settings = json_encode( [
    'require_login' => true,
    'allow_vote_editing' => true,
    'timezone' => 'UTC',
    'duration_minutes' => 60,
] );
$GLOBALS['meeting_poll_test_group_status'] = 'private';
$invitee_one = $service->get_scheduler_poll( 7, 22 );
meeting_poll_assert( ! is_wp_error( $invitee_one ), 'an exact linked-meeting invitee could not load the scheduling poll' );
meeting_poll_assert( 1 === count( $invitee_one->responses ) && 1 === (int) $invitee_one->responses[0]['response_id'], 'an invitee received another participant response' );
meeting_poll_assert( ! property_exists( $invitee_one, 'response_count' ), 'an invitee received a response aggregate' );
meeting_poll_assert( 1 === (int) ( $invitee_one->current_user_response['response_id'] ?? 0 ), 'an invitee lost their own editable response' );
$invitee_two = $service->get_scheduler_poll( 7, 23 );
meeting_poll_assert( ! is_wp_error( $invitee_two ) && 1 === count( $invitee_two->responses ) && 2 === (int) $invitee_two->responses[0]['response_id'], 'a second invitee received another participant response' );
$updated_invitee_one = $service->submit_scheduler_response( 7, [ 'selected_options' => [ '2026-08-21 14:00' ] ], 22 );
meeting_poll_assert(
    ! is_wp_error( $updated_invitee_one )
        && 1 === count( $updated_invitee_one->responses )
        && [ '2026-08-21 14:00' ] === $updated_invitee_one->responses[0]['selected_options']
        && 2 === (int) $db->responses[1]->response_id,
    'an invitee could not update only their own response without exposing another response'
);
$db->polls[7]->settings = json_encode( [
    'require_login' => false,
    'allow_vote_editing' => true,
    'timezone' => 'UTC',
    'duration_minutes' => 60,
] );
$GLOBALS['meeting_poll_test_user_id'] = 22;
$token_invitee = $service->get_public_scheduler_poll( 'pick-a-time', 'public-guest-secret' );
meeting_poll_assert(
    ! is_wp_error( $token_invitee )
        && 2 === count( $token_invitee->responses )
        && property_exists( $token_invitee, 'response_count' ),
    'an accepted public-token capability did not preserve the established full projection for a logged-in invitee'
);
$invalid_token_invitee = $service->get_scheduler_poll( 7, 22, '', 'not-a-valid-token' );
meeting_poll_assert(
    ! is_wp_error( $invalid_token_invitee )
        && 1 === count( $invalid_token_invitee->responses )
        && ! property_exists( $invalid_token_invitee, 'response_count' ),
    'an invalid token widened an invite-only meeting participant projection'
);
$member_detail = $service->get_scheduler_poll( 7, 24 );
meeting_poll_assert( ! is_wp_error( $member_detail ) && 2 === count( $member_detail->responses ), 'ordinary group members lost the existing full response projection' );
$GLOBALS['meeting_poll_test_group_status'] = 'public';
$GLOBALS['meeting_poll_test_user_id'] = 11;
$db->polls[7]->settings = json_encode( [
    'require_login' => false,
    'allow_vote_editing' => true,
    'timezone' => 'UTC',
    'duration_minutes' => 60,
] );
$db->updates = [];

$GLOBALS['meeting_poll_test_events'] = [];
$result = $service->call_scheduler_poll_date( 7, '2026-08-20 10:00', [
    'generate_zoom' => true,
    'send_schedule_notification' => false,
    'announcement' => '<p>The meeting date is confirmed.</p>',
] );
meeting_poll_assert( ! is_wp_error( $result ) && 'called' === $result->status, 'a valid linked poll option was not called' );
meeting_poll_assert( 1 === IARF_Meetings_Service::$mark_calls, 'the meeting state was not updated exactly once' );
meeting_poll_assert( 0 === IARF_Meetings_Service::$completion_calls, 'post-commit provider effects must not run in the call-date request' );
meeting_poll_assert( 1 === IARF_Poll_Completion_Outbox::$intent_calls, 'immutable follow-up intent was not written inside the transaction' );
meeting_poll_assert( ! empty( IARF_Meetings_Service::$last_mark_options['defer_side_effects'] ), 'meeting side effects were not deferred until after commit' );
meeting_poll_assert( 7 === (int) IARF_Meetings_Service::$last_mark_options['scheduling_poll_id'], 'the meeting update was not fenced to its linked poll' );
meeting_poll_assert( '<p>The meeting date is confirmed.</p>' === ( IARF_Meetings_Service::$last_mark_options['announcement'] ?? '' ), 'call-date post text was not sanitized and forwarded into the meeting transaction' );
meeting_poll_assert( false === (bool) ( IARF_Meetings_Service::$last_mark_options['send_schedule_notification'] ?? true ), 'call-date post text depended on enabling the email checkbox' );
meeting_poll_assert(
    [ 'START TRANSACTION', 'meeting_state', 'poll_state', 'outbox_intent', 'COMMIT', 'outbox_wake' ] === $GLOBALS['meeting_poll_test_events'],
    'linked finalization did not preserve state-before-intent-before-commit-before-queue ordering'
);
meeting_poll_assert( 'open' === ( $db->updates[0]['where']['status'] ?? '' ), 'the poll state update was not compare-and-set from open' );

$GLOBALS['meeting_poll_test_events'] = [];
$same_result = $service->call_scheduler_poll_date( 7, '2026-08-20 10:00', [ 'generate_zoom' => true ] );
meeting_poll_assert( ! is_wp_error( $same_result ) && 'called' === $same_result->status, 'repeating the same winning option was not idempotent' );
meeting_poll_assert( 1 === IARF_Meetings_Service::$mark_calls && 1 === IARF_Poll_Completion_Outbox::$intent_calls, 'same-option retry repeated meeting mutations or immutable intent' );
meeting_poll_assert( [ 'START TRANSACTION', 'ROLLBACK', 'outbox_wake' ] === $GLOBALS['meeting_poll_test_events'], 'same-option retry did not exit without another commit or recovery wake' );

$GLOBALS['meeting_poll_test_events'] = [];
$different_result = $service->call_scheduler_poll_date( 7, '2026-08-21 14:00' );
meeting_poll_assert( is_wp_error( $different_result ), 'a different winner replaced an already called option' );
meeting_poll_assert( 'poll_already_closed' === $different_result->get_error_code(), 'a conflicting repeat returned the wrong conflict code' );
meeting_poll_assert( 1 === IARF_Meetings_Service::$mark_calls && 1 === IARF_Poll_Completion_Outbox::$intent_calls, 'conflicting repeat reached meeting mutation or immutable intent' );
meeting_poll_assert( [ 'START TRANSACTION', 'ROLLBACK' ] === $GLOBALS['meeting_poll_test_events'], 'conflicting repeat did not roll back its read transaction' );

$meeting_failed_db = new Meeting_Poll_Test_DB();
$GLOBALS['wpdb'] = $meeting_failed_db;
IARF_Meetings_Service::$mark_calls = 0;
IARF_Meetings_Service::$completion_calls = 0;
IARF_Poll_Completion_Outbox::$intent_calls = 0;
IARF_Meetings_Service::$fail_mark = true;
$GLOBALS['meeting_poll_test_events'] = [];
$meeting_failed_result = $service->call_scheduler_poll_date( 7, '2026-08-20 10:00' );
meeting_poll_assert( is_wp_error( $meeting_failed_result ) && 'meeting_schedule_failed' === $meeting_failed_result->get_error_code(), 'a failed meeting state write was reported as success' );
meeting_poll_assert( [ 'START TRANSACTION', 'meeting_state', 'ROLLBACK' ] === $GLOBALS['meeting_poll_test_events'], 'a failed meeting state write did not roll back before touching the poll' );
meeting_poll_assert( [] === $meeting_failed_db->updates, 'a failed meeting state write still updated the poll' );
IARF_Meetings_Service::$fail_mark = false;

$failed_db = new Meeting_Poll_Test_DB();
$failed_db->fail_poll_update = true;
$GLOBALS['wpdb'] = $failed_db;
IARF_Meetings_Service::$mark_calls = 0;
IARF_Meetings_Service::$completion_calls = 0;
IARF_Poll_Completion_Outbox::$intent_calls = 0;
$GLOBALS['meeting_poll_test_events'] = [];
$failed_result = $service->call_scheduler_poll_date( 7, '2026-08-20 10:00' );
meeting_poll_assert( is_wp_error( $failed_result ) && 'poll_call_failed' === $failed_result->get_error_code(), 'a failed poll state write was reported as success' );
meeting_poll_assert( in_array( 'ROLLBACK', $GLOBALS['meeting_poll_test_events'], true ), 'a failed poll state write did not roll back the transaction' );
meeting_poll_assert( ! in_array( 'COMMIT', $GLOBALS['meeting_poll_test_events'], true ), 'a failed poll state write was committed' );
meeting_poll_assert( 0 === IARF_Meetings_Service::$completion_calls && 0 === IARF_Poll_Completion_Outbox::$intent_calls, 'provider effects or intent writes ran after a rolled-back state transition' );
meeting_poll_assert( 'open' === $failed_db->polls[7]->status, 'the failed poll update changed its stored status' );

$outbox_db = new Meeting_Poll_Test_DB();
$GLOBALS['wpdb'] = $outbox_db;
IARF_Meetings_Service::$mark_calls = 0;
IARF_Meetings_Service::$completion_calls = 0;
IARF_Poll_Completion_Outbox::$intent_calls = 0;
$GLOBALS['meeting_poll_test_events'] = [];
$outbox_result = $service->call_scheduler_poll_date( 7, '2026-08-20 10:00', [ 'generate_zoom' => true ] );
meeting_poll_assert( ! is_wp_error( $outbox_result ) && 'called' === $outbox_result->status, 'a queued post-commit follow-up changed the called poll result' );
meeting_poll_assert( 1 === IARF_Poll_Completion_Outbox::$intent_calls && 0 === IARF_Meetings_Service::$completion_calls, 'the call-date request did not replace provider work with durable intent' );
meeting_poll_assert( in_array( 'COMMIT', $GLOBALS['meeting_poll_test_events'], true ), 'the durable poll and meeting state was not committed before queueing' );
meeting_poll_assert( ! in_array( 'ROLLBACK', $GLOBALS['meeting_poll_test_events'], true ), 'a queued post-commit follow-up attempted to roll back durable state' );

echo "Meeting poll lifecycle test passed.\n";
