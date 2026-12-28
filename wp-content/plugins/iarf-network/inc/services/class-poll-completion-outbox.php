<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-effect-identity.php';
require_once __DIR__ . '/class-pending-action.php';

/**
 * Durable, per-effect completion work for a called meeting scheduling poll.
 *
 * The poll/meeting transaction only persists immutable intent.  Provider work
 * always happens after that transaction has committed, under a short database
 * lease with a token fence.  This means a request timeout can no longer lose a
 * Zoom/calendar/activity/notification follow-up, or make the winning option
 * appear callable again.
 */
final class IARF_Poll_Completion_Outbox {
    public const ACTION_HOOK = 'iarf_poll_completion_outbox_process';
    public const SWEEP_HOOK = 'iarf_poll_completion_outbox_sweep';
    public const ACTION_GROUP = 'iarf-poll-completion';
    public const LEASE_SECONDS = 900;
    public const RETRY_DELAYS = [ 30, 120, 600, 1800, 7200 ];
    public const EFFECTS = [ 'zoom', 'activity', 'calendar', 'notification' ];

    public static function register_hooks(): void {
        add_action( self::ACTION_HOOK, [ __CLASS__, 'process_scheduled_effect' ], 10, 1 );
        add_action( self::SWEEP_HOOK, [ __CLASS__, 'sweep_due_effects' ] );
        add_action( 'init', [ __CLASS__, 'ensure_sweeper' ] );
    }

    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'iarf_poll_completion_outbox';
    }

    /**
     * Persist the requested effects while the poll and meeting rows are still
     * locked by call_scheduler_poll_date().  No queueing and no provider call
     * belongs in this method.
     *
     * @param object $poll Locked scheduling-poll row.
     * @param array<string,mixed> $options Canonical call-date request options.
     */
    public static function enqueue_call_intents( object $poll, array $options ): array|WP_Error {
        global $wpdb;

        $meeting_id = (int) ( $poll->meeting_id ?? 0 );
        if ( $meeting_id <= 0 ) return [];

        $meetings_table = $wpdb->prefix . 'iarf_group_meetings';
        $meeting = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$meetings_table} WHERE id = %d FOR UPDATE",
            $meeting_id
        ) );
        if ( ! $meeting ) {
            return new WP_Error( 'meeting_not_found', __( 'Could not queue the linked meeting follow-up.', 'iarf-network' ), [ 'status' => 404 ] );
        }

        $selected_start_at = self::mysql_utc( (string) ( $poll->selected_start_at ?? $meeting->start_at ?? '' ) );
        if ( $selected_start_at === '' ) {
            $selected_start_at = self::mysql_utc( (string) ( $meeting->start_at ?? '' ) );
        }
        if ( $selected_start_at === '' ) {
            return new WP_Error( 'completion_intent_invalid', __( 'Could not queue a meeting follow-up without its selected time.', 'iarf-network' ), [ 'status' => 500 ] );
        }
        $actor_user_id = (int) get_current_user_id();
        if ( $actor_user_id <= 0 ) {
            return new WP_Error( 'completion_actor_invalid', __( 'Could not authorize the meeting follow-up.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        $selected_option = (string) ( $poll->selected_option ?? $meeting->scheduled_poll_option ?? '' );
        $call_identity = IARF_Meeting_Effect_Identity::called_poll(
            (int) $poll->poll_id,
            $meeting_id,
            $selected_option,
            $selected_start_at
        );
        $intent = [
            'version' => 1,
            'poll_id' => (int) $poll->poll_id,
            'meeting_id' => $meeting_id,
            'group_id' => (int) ( $meeting->group_id ?? 0 ),
            'selected_option' => $selected_option,
            'selected_start_at' => $selected_start_at,
            'meeting_title' => (string) ( $meeting->title ?? '' ),
            'meeting_description' => (string) ( $meeting->description ?? '' ),
            'duration_minutes' => max( 1, (int) ( $meeting->duration_minutes ?? 60 ) ),
            'timezone' => (string) ( $meeting->timezone ?? 'UTC' ),
            // The announcement is immutable for this called occurrence and is
            // passed only to the meeting domain, never exposed by the outbox.
            'announcement' => (string) ( $meeting->announcement ?? '' ),
            // Optional per-send email subject override. Blank means the
            // normal generated subject; it never changes the meeting title
            // and is excluded from every ledger identity.
            'notification_subject' => ( isset( $options['notification_subject'] ) && is_string( $options['notification_subject'] ) )
                ? (string) $options['notification_subject']
                : '',
            'notify_all' => ! empty( $meeting->notify_all ),
            'publish_activity' => ! isset( $meeting->publish_activity ) || ! empty( $meeting->publish_activity ),
            // Cron workers have no signed-in actor. Preserve the manager who
            // called the date so a newly-created activity is not attributed
            // to the anonymous user.
            'actor_user_id' => $actor_user_id,
            // Calendar configuration is part of the call-date effect. A
            // later edit must not turn a cancelled/disabled row into work or
            // change the payload being retried for this immutable call.
            'calendar' => [
                'export_to_calendar' => ! empty( $meeting->export_to_calendar ),
                'category_id' => (int) ( $meeting->calendar_category_id ?? 0 ),
                'audience' => (string) ( $meeting->calendar_audience ?? '' ),
                'share_zoom' => ! empty( $meeting->share_zoom_with_calendar ),
            ],
            'call_identity' => $call_identity,
        ];

        $publish_activity = ! isset( $meeting->publish_activity ) || ! empty( $meeting->publish_activity );
        $requests = [
            'zoom' => ! empty( $options['generate_zoom'] ),
            // Silent/imported meetings deliberately omit the group-feed card.
            'activity' => $publish_activity,
            'calendar' => ! empty( $meeting->calendar_event_id ) || ! empty( $meeting->export_to_calendar ),
            'notification' => $publish_activity && ! empty( $options['send_schedule_notification'] ),
        ];

        $rows = [];
        foreach ( self::EFFECTS as $effect ) {
            $requested = ! empty( $requests[ $effect ] );
            $already_done = (
                $effect === 'zoom'
                && ! empty( $meeting->zoom_join_url )
                && empty( $meeting->zoom_created )
            );
            $state = $requested ? ( $already_done ? 'succeeded' : 'queued' ) : 'cancelled';
            $effect_identity = IARF_Meeting_Effect_Identity::effect( $call_identity, $effect );
            $effect_intent = $intent;
            $effect_intent['effect'] = $effect;
            $effect_intent['effect_identity'] = $effect_identity;
            $encoded = self::encode_intent( $effect_intent );
            if ( $encoded === '' ) {
                return new WP_Error( 'completion_intent_encode_failed', __( 'Could not queue the meeting follow-up.', 'iarf-network' ), [ 'status' => 500 ] );
            }

            $inserted = $wpdb->query( $wpdb->prepare(
                "INSERT INTO " . self::table() . "
                    (call_identity, poll_id, meeting_id, selected_option, selected_start_at, effect, effect_identity, intent, requested, state, attempts, next_attempt_at, completed_at, created_at, updated_at)
                 VALUES (%s, %d, %d, %s, %s, %s, %s, %s, %d, %s, 0, " . ( $state === 'queued' ? 'UTC_TIMESTAMP()' : 'NULL' ) . ", " . ( $state === 'succeeded' || $state === 'cancelled' ? 'UTC_TIMESTAMP()' : 'NULL' ) . ", UTC_TIMESTAMP(), UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE id = id",
                $call_identity,
                (int) $poll->poll_id,
                $meeting_id,
                $selected_option,
                $selected_start_at,
                $effect,
                $effect_identity,
                $encoded,
                $requested ? 1 : 0,
                $state
            ) );
            if ( false === $inserted ) {
                return new WP_Error( 'completion_intent_save_failed', __( 'Could not queue the meeting follow-up.', 'iarf-network' ), [ 'status' => 500 ] );
            }
            $rows[] = [ 'effect' => $effect, 'state' => $state ];
        }

        return $rows;
    }

    /** Queue post-commit work without changing immutable intent rows. */
    public static function wake_poll( int $poll_id ): void {
        global $wpdb;
        if ( $poll_id <= 0 ) return;
        $ids = (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM " . self::table() . "
             WHERE poll_id = %d
               AND state IN ('queued','retryable')
               AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP())",
            $poll_id
        ) );
        foreach ( $ids as $id ) self::schedule_effect( (int) $id, 1 );
        self::ensure_sweeper();
    }

    /** @return array<string,mixed> */
    public static function completion_projection( int $poll_id, bool $can_manage = false ): array {
        global $wpdb;
        if ( $poll_id <= 0 ) return [ 'status' => 'not_requested', 'effects' => [] ];
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT effect, requested, state, attempts, next_attempt_at, last_error_code
             FROM " . self::table() . " WHERE poll_id = %d ORDER BY id ASC",
            $poll_id
        ) );
        if ( ! $rows ) return [ 'status' => 'not_requested', 'effects' => [] ];

        $effects = [];
        $states = [];
        foreach ( $rows as $row ) {
            $state = (string) $row->state;
            $states[] = $state;
            $failed = in_array( $state, [ 'retryable', 'dead_letter' ], true );
            $effects[] = [
                'effect' => (string) $row->effect,
                'status' => $state,
                'requested' => (bool) $row->requested,
                'attempts' => (int) $row->attempts,
                'next_attempt_at' => $state === 'retryable' ? (string) ( $row->next_attempt_at ?? '' ) : null,
                // Keep operational details out of the regular poll projection.
                'error' => $failed ? self::public_error_message( (string) $row->last_error_code ) : null,
                // A retryable row is already on bounded automatic backoff.
                // Manual resets are reserved for work that exhausted or
                // cannot enter that automatic path.
                'retry_eligible' => $can_manage && (bool) $row->requested && $state === 'dead_letter',
            ];
        }

        $aggregate = 'completed';
        if ( array_intersect( $states, [ 'queued', 'running', 'retryable' ] ) ) $aggregate = 'processing';
        elseif ( in_array( 'dead_letter', $states, true ) ) $aggregate = 'needs_attention';
        elseif ( count( array_unique( $states ) ) === 1 && $states[0] === 'cancelled' ) $aggregate = 'not_requested';

        return [ 'status' => $aggregate, 'effects' => $effects ];
    }

    /**
     * Explicit manager retry.  Only previously requested retryable/dead-letter
     * effects can be reset; a disabled option stays cancelled forever.
     *
     * @param string[] $effects
     */
    public static function retry_poll_effects( int $poll_id, int $meeting_id, array $effects = [] ): array|WP_Error {
        global $wpdb;
        $normalized_effects = [];
        foreach ( $effects as $effect ) {
            if ( ! is_string( $effect ) ) {
                return new WP_Error( 'invalid_completion_effect', __( 'Choose a valid follow-up action.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            $effect = sanitize_key( $effect );
            if ( ! in_array( $effect, self::EFFECTS, true ) ) {
                return new WP_Error( 'invalid_completion_effect', __( 'Choose a valid follow-up action.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            $normalized_effects[] = $effect;
        }
        $effects = array_values( array_unique( $normalized_effects ) );

        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'completion_retry_failed', __( 'Could not safely retry the meeting follow-up.', 'iarf-network' ), [ 'status' => 500 ] );
        }
        try {
            $rows = (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT id, effect, requested, state FROM " . self::table() . "
                 WHERE poll_id = %d AND meeting_id = %d FOR UPDATE",
                $poll_id,
                $meeting_id
            ) );
            if ( ! $rows ) throw new DomainException( 'completion_not_found|' . __( 'No meeting follow-up is available for this poll.', 'iarf-network' ) );
            $accepted = [];
            foreach ( $rows as $row ) {
                $effect = (string) $row->effect;
                if ( $effects && ! in_array( $effect, $effects, true ) ) continue;
                if ( empty( $row->requested ) || 'dead_letter' !== (string) $row->state ) continue;
                $saved = $wpdb->update( self::table(), [
                    'state' => 'queued',
                    'attempts' => 0,
                    'next_attempt_at' => gmdate( 'Y-m-d H:i:s' ),
                    'locked_at' => null,
                    'lease_token' => null,
                    'last_error_code' => '',
                    'last_error' => '',
                    'completed_at' => null,
                    'updated_at' => gmdate( 'Y-m-d H:i:s' ),
                ], [ 'id' => (int) $row->id, 'state' => (string) $row->state ] );
                if ( 1 === (int) $saved ) $accepted[] = (int) $row->id;
            }
            if ( ! $accepted ) throw new DomainException( 'completion_not_retryable|' . __( 'Only requested failed follow-up actions can be retried.', 'iarf-network' ) );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( __( 'Could not commit the follow-up retry.', 'iarf-network' ) );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            [ $code, $message ] = array_pad( explode( '|', $error->getMessage(), 2 ), 2, __( 'Could not retry the meeting follow-up.', 'iarf-network' ) );
            return new WP_Error( $code === 'completion_not_retryable' || $code === 'completion_not_found' ? $code : 'completion_retry_failed', $message, [ 'status' => $code === 'completion_not_retryable' || $code === 'completion_not_found' ? 409 : 500 ] );
        }

        foreach ( $accepted as $id ) self::schedule_effect( $id, 1, true );
        self::ensure_sweeper();
        return self::completion_projection( $poll_id, true );
    }

    public static function process_scheduled_effect( int $job_id ): void {
        global $wpdb;
        $job_id = (int) $job_id;
        if ( $job_id <= 0 ) return;
        $job = self::job( $job_id );
        if ( ! $job || in_array( (string) $job->state, [ 'succeeded', 'cancelled', 'dead_letter' ], true ) ) return;

        $lease = self::claim( $job_id );
        if ( ! is_string( $lease ) ) return;
        $job = self::job( $job_id );
        if ( ! $job || (string) $job->lease_token !== $lease || (string) $job->state !== 'running' ) return;
        $started_at = microtime( true );
        $explicit_retryable = null;
        try {
            $dependency_state = self::dependency_state( $job );
            if ( is_wp_error( $dependency_state ) ) {
                $error_data = $dependency_state->get_error_data();
                if ( is_array( $error_data ) && array_key_exists( 'retryable', $error_data ) ) {
                    $explicit_retryable = (bool) $error_data['retryable'];
                }
                throw new RuntimeException( $dependency_state->get_error_code() . '|' . $dependency_state->get_error_message() );
            }
            if ( $dependency_state === 'waiting' ) {
                // Preserve the retry budget while a sibling effect (normally Zoom
                // or the activity source) is still working. The next sweep also
                // recovers this hand-off if process scheduling is lost.
                $deferred = self::finish( $job_id, $lease, [
                    'state' => 'queued',
                    'attempts' => max( 0, (int) $job->attempts - 1 ),
                    'locked_at' => null,
                    'lease_token' => null,
                    'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + 5 ),
                    'updated_at' => gmdate( 'Y-m-d H:i:s' ),
                ] );
                if ( $deferred ) self::schedule_effect( $job_id, 5 );
                return;
            }
            if ( $dependency_state === 'failed' ) {
                // Do not publish calendar/email content from an incomplete
                // occurrence. A manager retry resets the failed prerequisite and
                // these dependants together, after which normal ordering resumes.
                self::finish( $job_id, $lease, [
                    'state' => 'dead_letter',
                    'attempts' => max( 0, (int) $job->attempts - 1 ),
                    'locked_at' => null,
                    'lease_token' => null,
                    'next_attempt_at' => null,
                    'last_error_code' => 'completion_dependency_failed',
                    'last_error' => 'A required follow-up action did not complete.',
                    'completed_at' => null,
                    'updated_at' => gmdate( 'Y-m-d H:i:s' ),
                ] );
                return;
            }

            $intent = json_decode( (string) $job->intent, true );
            if ( ! is_array( $intent ) ) throw new RuntimeException( 'completion_intent_invalid|The saved follow-up intent is invalid.' );
            $result = self::run_effect( $job, $intent, $lease );
            if ( is_wp_error( $result ) ) {
                $error_data = $result->get_error_data();
                if ( is_array( $error_data ) && array_key_exists( 'retryable', $error_data ) ) {
                    $explicit_retryable = (bool) $error_data['retryable'];
                }
                throw new RuntimeException( $result->get_error_code() . '|' . $result->get_error_message() );
            }
            self::finish( $job_id, $lease, [
                'state' => 'succeeded',
                'locked_at' => null,
                'lease_token' => null,
                'next_attempt_at' => null,
                'last_error_code' => '',
                'last_error' => '',
                'completed_at' => gmdate( 'Y-m-d H:i:s' ),
                'updated_at' => gmdate( 'Y-m-d H:i:s' ),
            ] );
        } catch ( Throwable $error ) {
            [ $code, $message ] = array_pad( explode( '|', $error->getMessage(), 2 ), 2, 'The meeting follow-up failed.' );
            $attempts = max( 1, (int) ( $job->attempts ?? 1 ) );
            $retryable = self::is_retryable( $code, $explicit_retryable );
            if ( ! $retryable || $attempts > count( self::RETRY_DELAYS ) ) {
                self::finish( $job_id, $lease, [
                    'state' => 'dead_letter',
                    'locked_at' => null,
                    'lease_token' => null,
                    'next_attempt_at' => null,
                    'last_error_code' => self::safe_code( $code ),
                    'last_error' => self::safe_error( $message ),
                    'completed_at' => null,
                    'updated_at' => gmdate( 'Y-m-d H:i:s' ),
                ] );
            } else {
                $delay = self::RETRY_DELAYS[ $attempts - 1 ];
                $next = gmdate( 'Y-m-d H:i:s', time() + $delay );
                $saved = self::finish( $job_id, $lease, [
                    'state' => 'retryable',
                    'locked_at' => null,
                    'lease_token' => null,
                    'next_attempt_at' => $next,
                    'last_error_code' => self::safe_code( $code ),
                    'last_error' => self::safe_error( $message ),
                    'updated_at' => gmdate( 'Y-m-d H:i:s' ),
                ] );
                if ( $saved ) self::schedule_effect( $job_id, $delay );
            }
            error_log( sprintf( 'iarf-network: poll completion effect %d failed after %.0fms: %s', $job_id, ( microtime( true ) - $started_at ) * 1000, self::safe_code( $code ) ) );
        }
    }

    public static function sweep_due_effects(): void {
        global $wpdb;
        // A crashed PHP worker must not strand a lease forever.  Reclaiming is
        // fenced: the old token can no longer record a completion afterwards.
        $wpdb->query(
            "UPDATE " . self::table() . "
             SET state = 'retryable', locked_at = NULL, lease_token = NULL,
                 next_attempt_at = UTC_TIMESTAMP(), last_error_code = 'worker_lease_expired',
                 last_error = 'The background worker lease expired.', updated_at = UTC_TIMESTAMP()
             WHERE state = 'running' AND locked_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . (int) self::LEASE_SECONDS . " SECOND)"
        );
        $ids = (array) $wpdb->get_col(
            "SELECT id FROM " . self::table() . "
             WHERE state IN ('queued','retryable')
               AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP())
             ORDER BY id ASC LIMIT 50"
        );
        foreach ( $ids as $id ) self::schedule_effect( (int) $id, 1 );
        self::ensure_sweeper();
    }

    public static function ensure_sweeper(): void {
        if ( ! function_exists( 'wp_schedule_single_event' ) || ! function_exists( 'wp_next_scheduled' ) ) return;
        if ( ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
            wp_schedule_single_event( time() + 60, self::SWEEP_HOOK );
        }
    }

    private static function schedule_effect( int $job_id, int $delay, bool $force = false ): void {
        $args = [ $job_id ];
        $timestamp = time() + max( 0, $delay );
        // A forced effect is stored even when one is pending; the lease in claim() decides which run does the work.
        if ( $force && function_exists( 'as_schedule_single_action' ) ) {
            as_schedule_single_action( $timestamp, self::ACTION_HOOK, $args, self::ACTION_GROUP, false );
            return;
        }
        if ( false !== IARF_Pending_Action::schedule( self::ACTION_HOOK, $args, self::ACTION_GROUP, $timestamp ) ) return;
        if ( function_exists( 'wp_schedule_single_event' ) && ( $force || ! function_exists( 'wp_next_scheduled' ) || ! wp_next_scheduled( self::ACTION_HOOK, $args ) ) ) {
            wp_schedule_single_event( $timestamp, self::ACTION_HOOK, $args );
        }
    }

    private static function job( int $job_id ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::table() . " WHERE id = %d", $job_id ) ) ?: null;
    }

    private static function claim( int $job_id ): ?string {
        global $wpdb;
        try {
            $token = bin2hex( random_bytes( 32 ) );
        } catch ( Throwable $error ) {
            $token = hash( 'sha256', uniqid( 'iarf-poll-completion-', true ) . microtime( true ) );
        }
        $claimed = $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::table() . "
             SET state = 'running', lease_token = %s, locked_at = UTC_TIMESTAMP(), attempts = attempts + 1, updated_at = UTC_TIMESTAMP()
             WHERE id = %d AND (
                (state IN ('queued','retryable') AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP()))
                OR (state = 'running' AND locked_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . (int) self::LEASE_SECONDS . " SECOND))
             )",
            $token,
            $job_id
        ) );
        return 1 === (int) $claimed ? $token : null;
    }

    private static function heartbeat( int $job_id, string $lease_token ): bool {
        global $wpdb;
        $saved = $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::table() . " SET locked_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
             WHERE id = %d AND state = 'running' AND lease_token = %s",
            $job_id,
            $lease_token
        ) );
        if ( 1 === (int) $saved ) return true;
        return 1 === (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::table() . " WHERE id = %d AND state = 'running' AND lease_token = %s",
            $job_id,
            $lease_token
        ) );
    }

    private static function finish( int $job_id, string $lease_token, array $data ): bool {
        global $wpdb;
        if ( ! array_key_exists( 'updated_at', $data ) ) $data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
        return 1 === (int) $wpdb->update( self::table(), $data, [
            'id' => $job_id,
            'state' => 'running',
            'lease_token' => $lease_token,
        ] );
    }

    private static function run_effect( object $job, array $intent, string $lease_token ): mixed {
        if ( ! self::heartbeat( (int) $job->id, $lease_token ) ) {
            return new WP_Error( 'completion_lease_lost', __( 'Another worker now owns this follow-up.', 'iarf-network' ), [ 'retryable' => true ] );
        }
        if ( ! class_exists( 'IARF_Meetings_Service' ) || ! method_exists( 'IARF_Meetings_Service', 'process_scheduled_poll_completion_effect' ) ) {
            return new WP_Error( 'meetings_unavailable', __( 'The meeting follow-up service is unavailable.', 'iarf-network' ), [ 'retryable' => true ] );
        }
        $service = new IARF_Meetings_Service();
        return $service->process_scheduled_poll_completion_effect(
            (int) $job->meeting_id,
            (string) $job->effect,
            $intent,
            static function() use ( $job, $lease_token ): bool {
                return self::heartbeat( (int) $job->id, $lease_token );
            }
        );
    }

    /**
     * Calendar and notification payloads should see a settled Zoom/activity
     * source. Failed siblings are terminal and therefore do not permanently
     * block independent follow-ups.
     */
    private static function dependency_state( object $job ): string|WP_Error {
        $effect = (string) ( $job->effect ?? '' );
        if ( ! in_array( $effect, [ 'calendar', 'notification' ], true ) ) return 'ready';
        global $wpdb;
        try {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT effect, requested, state FROM " . self::table() . " WHERE call_identity = %s",
                (string) $job->call_identity
            ) );
        } catch ( Throwable $throwable ) {
            return new WP_Error( 'completion_dependency_read_failed', __( 'Could not load meeting follow-up prerequisites.', 'iarf-network' ), [ 'retryable' => true ] );
        }
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'completion_dependency_read_failed', __( 'Could not load meeting follow-up prerequisites.', 'iarf-network' ), [ 'retryable' => true ] );
        }
        $intent = json_decode( (string) ( $job->intent ?? '' ), true );
        $calendar_needs_zoom = $effect === 'calendar'
            && is_array( $intent )
            && ! empty( $intent['calendar']['share_zoom'] );
        foreach ( $rows as $row ) {
            if ( ! in_array( (string) $row->effect, [ 'zoom', 'activity' ], true ) || empty( $row->requested ) ) continue;
            if ( $row->effect === 'activity' && $effect === 'calendar' ) continue;
            if ( $row->effect === 'zoom' && $effect === 'calendar' && ! $calendar_needs_zoom ) continue;
            if ( in_array( (string) $row->state, [ 'queued', 'running', 'retryable' ], true ) ) return 'waiting';
            if ( (string) $row->state === 'dead_letter' ) return 'failed';
        }
        return 'ready';
    }

    private static function is_retryable( string $code, ?bool $explicit = null ): bool {
        if ( $explicit !== null ) return $explicit;
        $code = self::safe_code( $code );
        if ( in_array( $code, [
            'completion_intent_invalid', 'meeting_not_found', 'meeting_not_scheduled',
            'meeting_completion_mismatch', 'past_zoom', 'zoom_config_missing',
            'zoom_auth_failed', 'calendar_category_required', 'invalid_start',
            'notification_unavailable', 'completion_effect_invalid',
            'completion_actor_invalid', 'completion_actor_forbidden',
            'rest_invalid_source_owner', 'rest_forbidden', 'rest_source_owned',
        ], true ) ) return false;
        return true;
    }

    private static function mysql_utc( string $value ): string {
        $timestamp = strtotime( $value );
        return $timestamp ? gmdate( 'Y-m-d H:i:s', $timestamp ) : '';
    }

    private static function encode_intent( array $intent ): string {
        $encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $intent ) : json_encode( $intent );
        return is_string( $encoded ) ? $encoded : '';
    }

    private static function safe_code( string $code ): string {
        $code = function_exists( 'sanitize_key' ) ? sanitize_key( $code ) : preg_replace( '/[^a-z0-9_-]/i', '', $code );
        return substr( (string) $code, 0, 80 ) ?: 'completion_failed';
    }

    private static function safe_error( string $message ): string {
        $message = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $message ) : strip_tags( $message );
        return substr( (string) $message, 0, 1000 );
    }

    private static function public_error_message( string $code ): string {
        if ( $code === 'worker_lease_expired' ) return __( 'The follow-up is being recovered.', 'iarf-network' );
        if ( $code === 'completion_lease_lost' ) return __( 'Another worker is completing this follow-up.', 'iarf-network' );
        return __( 'This follow-up needs attention.', 'iarf-network' );
    }
}
