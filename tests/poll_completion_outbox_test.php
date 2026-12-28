<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function __( string $text, string $domain = 'default' ): string { return $text; }
function sanitize_key( mixed $value ): string { return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ?? '' ); }
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
function add_action( mixed ...$args ): void {}
function get_current_user_id(): int { return 11; }

$GLOBALS['poll_completion_schedule'] = [];
function wp_next_scheduled( string $hook, array $args = [] ): false { return false; }
function wp_schedule_single_event( int $timestamp, string $hook, array $args = [] ): bool {
    $GLOBALS['poll_completion_schedule'][] = compact( 'timestamp', 'hook', 'args' );
    return true;
}

final class Poll_Completion_Outbox_Test_DB {
    public string $prefix = 'wp_';
    public array $queries = [];
    public array $updates = [];
    public array $projection_rows = [];
    public array $retry_rows = [];

    public function prepare( string $query, mixed ...$args ): string {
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

    public function get_row( string $query ): ?object {
        if ( str_contains( $query, 'iarf_group_meetings' ) ) {
            return (object) [
                'id' => 41, 'group_id' => 5, 'title' => 'Planning meeting',
                'duration_minutes' => 60, 'timezone' => 'UTC',
                'announcement' => '<p>Confirmed</p>', 'calendar_event_id' => 0,
                'export_to_calendar' => 1, 'zoom_meeting_id' => '', 'zoom_join_url' => '',
            ];
        }
        return null;
    }

    public function get_results( string $query ): array {
        if ( str_contains( $query, 'FOR UPDATE' ) ) return $this->retry_rows;
        return $this->projection_rows;
    }

    public function get_col( string $query ): array {
        if ( str_contains( $query, 'WHERE poll_id = 7' ) ) return [ 91, 92 ];
        if ( str_contains( $query, "state IN ('queued','retryable')" ) ) return [ 91 ];
        return [];
    }

    public function get_var( string $query ): int { return 1; }

    public function query( string $query ): int|false {
        $this->queries[] = $query;
        if ( str_contains( $query, 'completion_outbox' ) && str_contains( $query, "state = 'running'" ) ) return 1;
        return true === true ? 1 : false;
    }

    public function update( string $table, array $data, array $where ): int {
        $this->updates[] = compact( 'table', 'data', 'where' );
        return 1;
    }
}

function poll_completion_outbox_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Poll completion outbox test failed: {$message}\n" );
        exit( 1 );
    }
}

$db = new Poll_Completion_Outbox_Test_DB();
$GLOBALS['wpdb'] = $db;
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-poll-completion-outbox.php';

$poll = (object) [
    'poll_id' => 7,
    'meeting_id' => 41,
    'selected_option' => '2026-09-10 14:00',
    'selected_start_at' => '2026-09-10 14:00:00',
];
$intents = IARF_Poll_Completion_Outbox::enqueue_call_intents( $poll, [
    'generate_zoom' => true,
    'send_schedule_notification' => true,
] );
poll_completion_outbox_assert( ! is_wp_error( $intents ) && 4 === count( $intents ), 'one immutable intent must be created for every completion effect' );
$intent_sql = implode( "\n", $db->queries );
poll_completion_outbox_assert(
    4 === substr_count( $intent_sql, 'INSERT INTO wp_iarf_poll_completion_outbox' )
        && 4 === substr_count( $intent_sql, 'ON DUPLICATE KEY UPDATE id = id' ),
    'intent upserts must be one-per-effect and never rewrite an existing call effect'
);
poll_completion_outbox_assert(
    false !== strpos( $intent_sql, "'zoom'")
        && false !== strpos( $intent_sql, "'activity'")
        && false !== strpos( $intent_sql, "'calendar'")
        && false !== strpos( $intent_sql, "'notification'"),
    'the immutable intent rows must cover Zoom, activity, calendar, and notification independently'
);

$outbox = new ReflectionClass( IARF_Poll_Completion_Outbox::class );
$claim = $outbox->getMethod( 'claim' );
$claim->setAccessible( true );
$lease = $claim->invoke( null, 91 );
poll_completion_outbox_assert( is_string( $lease ) && strlen( $lease ) === 64, 'a worker claim must issue an unguessable lease token' );
$claim_sql = end( $db->queries );
poll_completion_outbox_assert(
    false !== strpos( $claim_sql, "state IN ('queued','retryable')")
        && false !== strpos( $claim_sql, "state = 'running'")
        && false !== strpos( $claim_sql, 'lease_token'),
    'worker claims must use a CAS fence and reclaim only stale running leases'
);
$retryability = $outbox->getMethod( 'is_retryable' );
$retryability->setAccessible( true );
poll_completion_outbox_assert(
    false === $retryability->invoke( null, 'zoom_auth_failed' )
        && false === $retryability->invoke( null, 'calendar_category_required' )
        && true === $retryability->invoke( null, 'provider_timeout' ),
    'terminal configuration errors and retryable provider failures must be classified separately'
);

$db->retry_rows = [
    (object) [ 'id' => 91, 'effect' => 'zoom', 'requested' => 1, 'state' => 'dead_letter' ],
    (object) [ 'id' => 92, 'effect' => 'activity', 'requested' => 1, 'state' => 'succeeded' ],
    (object) [ 'id' => 93, 'effect' => 'notification', 'requested' => 0, 'state' => 'cancelled' ],
];
$db->projection_rows = [
    (object) [ 'effect' => 'zoom', 'requested' => 1, 'state' => 'queued', 'attempts' => 0, 'next_attempt_at' => '', 'last_error_code' => '' ],
    (object) [ 'effect' => 'activity', 'requested' => 1, 'state' => 'succeeded', 'attempts' => 1, 'next_attempt_at' => null, 'last_error_code' => '' ],
    (object) [ 'effect' => 'notification', 'requested' => 0, 'state' => 'cancelled', 'attempts' => 0, 'next_attempt_at' => null, 'last_error_code' => '' ],
];
$GLOBALS['poll_completion_schedule'] = [];
$retried = IARF_Poll_Completion_Outbox::retry_poll_effects( 7, 41, [ 'zoom' ] );
poll_completion_outbox_assert( ! is_wp_error( $retried ) && 'processing' === $retried['status'], 'an authorized dead-letter effect should be reset to queued status' );
$retry_updates = array_values( array_filter( $db->updates, static fn( array $update ): bool => 'queued' === ( $update['data']['state'] ?? '' ) ) );
poll_completion_outbox_assert(
    1 === count( $retry_updates )
        && 91 === (int) $retry_updates[0]['where']['id']
        && 0 === (int) $retry_updates[0]['data']['attempts'],
    'manual retry must reset only the selected failed effect and its attempt budget'
);
$retry_schedules = array_values( array_filter(
    $GLOBALS['poll_completion_schedule'],
    static fn( array $scheduled ): bool => IARF_Poll_Completion_Outbox::ACTION_HOOK === $scheduled['hook']
) );
poll_completion_outbox_assert(
    1 === count( $retry_schedules )
        && [ 91 ] === $retry_schedules[0]['args'],
    'accepted retry must enqueue only the eligible effect after commit'
);

$db->projection_rows = [
    (object) [ 'effect' => 'zoom', 'requested' => 1, 'state' => 'retryable', 'attempts' => 1, 'next_attempt_at' => '2026-09-10 14:00:30', 'last_error_code' => 'provider_timeout' ],
];
$automatic_retry = IARF_Poll_Completion_Outbox::completion_projection( 7, true );
poll_completion_outbox_assert(
    'processing' === $automatic_retry['status']
        && empty( $automatic_retry['effects'][0]['retry_eligible'] ),
    'bounded automatic backoff must remain processing and must not expose an attempt-budget reset'
);

$GLOBALS['poll_completion_schedule'] = [];
IARF_Poll_Completion_Outbox::sweep_due_effects();
$sweep_sql = implode( "\n", $db->queries );
poll_completion_outbox_assert(
    false !== strpos( $sweep_sql, "last_error_code = 'worker_lease_expired'")
        && ! empty( $GLOBALS['poll_completion_schedule'] ),
    'the due-row sweep must reclaim stale leases and recover a lost enqueue'
);

$controller = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-polls-controller.php' );
$poll_service = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-polls-service.php' );
$meeting_service = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meetings-service.php' );
$meeting_calendar_service = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meeting-calendar-service.php' );
$meeting_zoom_service = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meeting-zoom-service.php' );
$meeting_resource_lock = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meeting-resource-lock.php' );
$zoom_service = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-zoom-service.php' );
$poll_core = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/polls-core.php' );
poll_completion_outbox_assert(
    false !== strpos( $controller, '/completion/retry' )
        && false !== strpos( $controller, 'can_retry_scheduler_poll_completion' )
        && false !== strpos( $poll_service, 'can_manage_calendar_source' ),
    'the retry route must be linked-meeting-manager authorized rather than account-only'
);
poll_completion_outbox_assert(
    false !== strpos( $meeting_service, 'effect_identity' )
        && false !== strpos( $meeting_service, 'IARF_Meeting_Zoom_Service' )
        && false !== strpos( $meeting_zoom_service, 'IARF_Meeting_Resource_Lock::run' )
        && false !== strpos( $meeting_zoom_service, 'idempotency_key' )
        && false !== strpos( $meeting_calendar_service, 'IARF_Events_Service::find_event_by_source' )
        && false !== strpos( $meeting_service, '( new IARF_Meeting_Calendar_Service() )->resolve_reference' )
        && false !== strpos( $meeting_service, 'process_scheduled_poll_completion_effect' ),
    'Zoom uses a stable effect identity and Calendar resolves an existing source before create'
);
poll_completion_outbox_assert(
    false !== strpos( $intent_sql, 'meeting_description' )
        && false !== strpos( $intent_sql, 'selected_start_at' )
        && false !== strpos( $intent_sql, 'calendar' )
        && false !== strpos( $intent_sql, 'actor_user_id' ),
    'intent rows must persist immutable meeting, calendar, and authorization data without later request input'
);
poll_completion_outbox_assert(
    false !== strpos( $meeting_service, 'meeting_snapshot' )
        && false !== strpos( $meeting_resource_lock, 'SELECT GET_LOCK' )
        && false !== strpos( $meeting_service, 'wp_set_current_user( $actor_user_id )' )
        && false !== strpos( $meeting_service, 'wp_set_current_user( $previous_user_id )' ),
    'activity/calendar creation must use frozen input, a source lock, and a narrowly restored saved-manager context'
);
poll_completion_outbox_assert(
    false !== strpos( $zoom_service, "'next_page_token'" )
        && false !== strpos( $zoom_service, 'zoom_idempotency_lookup_incomplete' )
        && false !== strpos( $zoom_service, 'zoom_idempotency_lookup_invalid_response' )
        && false !== strpos( $zoom_service, 'zoom_idempotency_lookup_ambiguous' )
        && false !== strpos( $zoom_service, 'api.zoom.us/v2/meetings/' ),
    'Zoom reconciliation must exhaust pagination, reject ambiguity, and verify the authoritative meeting before creating again'
);
poll_completion_outbox_assert(
    false !== strpos( $poll_core, 'ENGINE=InnoDB' )
        && false !== strpos( $poll_core, 'SHOW INDEX FROM {$outbox_table}' )
        && false !== strpos( $poll_core, "Column_name ?? '' ) === 'call_identity'" ),
    'schema completion must require a transactional engine and the call/effect uniqueness fence'
);

echo "Poll completion outbox test passed.\n";
