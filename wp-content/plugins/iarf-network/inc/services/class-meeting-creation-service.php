<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-pending-action.php';
require_once __DIR__ . '/class-meeting-command-store.php';
require_once __DIR__ . '/class-meeting-zoom-service.php';
require_once __DIR__ . '/class-request-idempotency-store.php';
require_once __DIR__ . '/class-meeting-creation-operation-store.php';
require_once __DIR__ . '/class-meeting-creation-resources.php';
require_once __DIR__ . '/class-meeting-participant-store.php';
require_once __DIR__ . '/class-meeting-publication-plan.php';
require_once __DIR__ . '/class-meeting-draft-store.php';
require_once __DIR__ . '/class-meeting-artifact-command-store.php';
require_once __DIR__ . '/class-meeting-calendar-service.php';
require_once __DIR__ . '/class-meeting-activity-publication-service.php';
require_once __DIR__ . '/class-meeting-creation-transaction.php';
require_once __DIR__ . '/class-meeting-repeats.php';

/** Own primary meeting creation and its replay checkpoint boundary. */
final class IARF_Meeting_Creation_Service {

    public static function register_hooks() {
        IARF_Meeting_Creation_Operation_Store::register_hooks();
        add_action( 'iarf_meeting_creation_run', [ __CLASS__, 'worker' ], 10, 1 );
        add_action( 'iarf_meeting_creation_sweep', [ __CLASS__, 'sweep' ] );
        add_action( 'init', static function() {
            if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'iarf_meeting_creation_sweep' ) ) wp_schedule_event( time() + 60, 'hourly', 'iarf_meeting_creation_sweep' );
        } );
    }
    public static function worker( $operation_id ) { return ( new self() )->run( $operation_id ); }
    public static function sweep() {
        foreach ( ( new IARF_Meeting_Creation_Operation_Store() )->pending() as $operation_id ) self::enqueue( $operation_id );
    }
    public static function enqueue( $operation_id ) {
        // run() takes an expiring lease before it touches the operation, so a second pending job for the same
        // operation finds the lease held and stops without work.
        $queued = IARF_Pending_Action::schedule( 'iarf_meeting_creation_run', [ $operation_id ], 'iarf-meetings', time() );
        if ( false !== $queued ) return $queued;
        if ( function_exists( 'wp_schedule_single_event' ) ) return wp_schedule_single_event( time() + 1, 'iarf_meeting_creation_run', [ $operation_id ] );
        return false;
    }
    public function start( array $plan, array $request_identity ) {
        return ( new IARF_Meeting_Creation_Operation_Store() )->start( $plan, $request_identity );
    }

    /** Resume one immutable operation; never calls the Meetings facade. */
    public function run( $operation_id ) {
        $store = new IARF_Meeting_Creation_Operation_Store();
        $operation = $store->get_for_worker( $operation_id );
        if ( is_wp_error( $operation ) ) return $operation;
        if ( in_array( $operation['state'], [ 'completed', 'needs_attention', 'abandoned' ], true ) ) return self::receipt( $operation );
        $ready = IARF_Meeting_Creation_Transaction::assert_ready( $this->transaction_tables( $operation ) );
        if ( is_wp_error( $ready ) ) return $ready;
        $operation = $store->acquire( $operation );
        if ( is_wp_error( $operation ) ) return $operation;
        if ( ! iarf_meetings_user_can_manage_group( (int) $operation['actor_id'], (int) $operation['group_id'] ) ) return $this->stop_operation( $operation, new WP_Error( 'meeting_draft_forbidden', __( 'Only group admins and moderators can manage meeting drafts.', 'iarf-network' ), [ 'status' => 403 ] ), false );
        $previous_actor = get_current_user_id();
        if ( function_exists( 'wp_set_current_user' ) ) wp_set_current_user( (int) $operation['actor_id'] );
        try {
            if ( empty( $operation['meeting_id'] ) && empty( $operation['checkpoint']['steps'] ) && isset( $operation['plan']['source_payload'] ) ) {
                $current = ( new IARF_Meeting_Publication_Plan() )->preview( (int) $operation['group_id'], $operation['plan']['source_payload'] );
                if ( ! $current['ready'] || ! hash_equals( $operation['plan']['preview_hash'], $current['preview_hash'] ) ) return $this->stop_operation( $operation, new WP_Error( 'meeting_draft_staleplan', __( 'The publication preview changed. Review it again.', 'iarf-network' ), [ 'status' => 409 ] ), true );
                if ( ! empty( $operation['draft_id'] ) ) {
                    $draft = ( new IARF_Meeting_Draft_Store() )->get( (int) $operation['group_id'], (int) $operation['draft_id'] );
                    if ( is_wp_error( $draft ) || (int) $draft['revision'] !== (int) $operation['draft_revision'] || (int) $draft['publication_operation_id'] !== (int) $operation['operation_id'] ) return $this->stop_operation( $operation, new WP_Error( 'meeting_draft_conflict', __( 'This draft changed. Reload it before saving.', 'iarf-network' ), [ 'status' => 409 ] ), true );
                }
            }
            foreach ( $operation['checkpoint']['steps'] ?? [] as $step ) {
                if ( 'started' === ( $step['state'] ?? '' ) ) return $this->stop_operation( $operation, new WP_Error( 'meeting_draft_attention', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 409 ] ), true );
            }
            $effect = function( $name, callable $callback ) use ( &$operation, $store ) {
                if ( ! iarf_meetings_user_can_manage_group( (int) $operation['actor_id'], (int) $operation['group_id'] ) ) return new WP_Error( 'meeting_draft_forbidden', __( 'Only group admins and moderators can manage meeting drafts.', 'iarf-network' ), [ 'status' => 403 ] );
                $step = $operation['checkpoint']['steps'][ $name ] ?? null;
                if ( $step && 'completed' === ( $step['state'] ?? '' ) ) return $step['result'];
                if ( $step && 'started' === ( $step['state'] ?? '' ) ) return new WP_Error( 'meeting_draft_attention', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 409 ] );
                $checkpoint = $operation['checkpoint'];
                $checkpoint['steps'][ $name ] = [ 'state' => 'started' ];
                $saved = $store->checkpoint( $operation, $checkpoint, $operation['meeting_id'] ? 'materialized' : 'preparing', $operation['meeting_id'] );
                if ( is_wp_error( $saved ) ) return $saved;
                $operation = $saved;
                try { $result = $callback(); } catch ( Throwable $throwable ) { return new WP_Error( 'meeting_draft_attention', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 503 ] ); }
                if ( is_wp_error( $result ) ) return $result;
                $checkpoint['steps'][ $name ] = [ 'state' => 'completed', 'result' => $result ];
                $operation['checkpoint'] = $checkpoint;
                $saved = $store->checkpoint( $operation, $checkpoint, $operation['meeting_id'] ? 'materialized' : 'preparing', $operation['meeting_id'] );
                if ( is_wp_error( $saved ) ) return $saved;
                $operation = $saved;
                return $result;
            };
            if ( empty( $operation['meeting_id'] ) ) {
                $prepared = ( new IARF_Meeting_Creation_Resources() )->prepare( $operation, $effect );
                if ( is_wp_error( $prepared ) ) {
                    $error_data = $prepared->get_error_data();
                    $safe_retry = is_array( $error_data ) && true === ( $error_data['retryable'] ?? null ) && false === ( $error_data['reconciliation_required'] ?? null );
                    return $this->stop_operation( $operation, $prepared, ! $safe_retry );
                }
                $materialized = $this->materialize_operation( $operation, $prepared );
                if ( is_wp_error( $materialized ) && 'meeting_draft_transaction_unavailable' === $materialized->get_error_code() ) return $materialized;
                if ( is_wp_error( $materialized ) ) return $this->stop_operation( $operation, $materialized, ! empty( ( $materialized->get_error_data() ?? [] )['reconciliation_required'] ) );
                $operation = $materialized;
            }
            $payload = $operation['plan']['effective_payload'];
            if ( ! empty( $payload['publish_activity'] ) ) {
                $activity = $effect( 'activity', static function() use ( $operation, $payload ) {
                    return ( new IARF_Meeting_Activity_Publication_Service() )->publish_created( (int) $operation['group_id'], (int) $operation['meeting_id'], $payload, $operation['operation_id'] );
                } );
                if ( is_wp_error( $activity ) ) return $this->stop_operation( $operation, $activity, 'meeting_draft_forbidden' !== $activity->get_error_code() );
            }
            $warnings = $operation['checkpoint']['warnings'] ?? [];
            if ( ! empty( $payload['export_to_calendar'] ) && 'date' === $payload['schedule_mode'] ) {
                // Calendar failure is an explicit optional outcome, never meeting failure.
                $calendar = $effect( 'calendar', static function() use ( $operation ) {
                    $meeting = ( new IARF_Meeting_Read_Store() )->find_for_group( $operation['group_id'], $operation['meeting_id'] );
                    if ( is_wp_error( $meeting ) ) return [ 'warning' => $meeting->get_error_message() ];
                    try { $result = ( new IARF_Meeting_Calendar_Service() )->sync( $meeting ); } catch ( Throwable $error ) { return [ 'warning' => 'Publication requires attention before it can continue.' ]; }
                    return is_wp_error( $result ) ? [ 'warning' => $result->get_error_message() ] : [ 'accepted' => true ];
                } );
                if ( is_wp_error( $calendar ) ) return $this->stop_operation( $operation, $calendar, true );
                if ( ! empty( $calendar['warning'] ) ) $warnings[] = [ 'code' => 'calendar_warning', 'message' => $calendar['warning'] ];
            }
            $changed = $effect( 'changed', static function() use ( $operation ) { do_action( 'iarf_group_meeting_changed', (int) $operation['meeting_id'], 'created' ); return [ 'accepted' => true ]; } );
            if ( is_wp_error( $changed ) ) return $this->stop_operation( $operation, $changed, true );
            $checkpoint = $operation['checkpoint'];
            $checkpoint['warnings'] = $warnings;
            $checkpoint['errors'] = [];
            $finished = $this->finalize_operation( $operation, $checkpoint );
            return is_wp_error( $finished ) ? $finished : self::receipt( $finished );
        } catch ( Throwable $error ) {
            return $this->stop_operation( $operation, new WP_Error( 'meeting_draft_attention', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 503 ] ), true );
        } finally {
            if ( function_exists( 'wp_set_current_user' ) ) wp_set_current_user( $previous_actor );
        }
    }

    private function transaction_tables( array $operation ): array {
        global $wpdb;
        $tables = [ $wpdb->prefix . 'iarf_group_meetings', $wpdb->prefix . 'iarf_group_meeting_artifacts', $wpdb->prefix . 'iarf_group_meeting_participants', IARF_Meeting_Creation_Operation_Store::table(), IARF_Meeting_Draft_Store::table() ];
        if ( 'poll' === ( $operation['plan']['effective_payload']['schedule_mode'] ?? '' ) ) $tables[] = $wpdb->prefix . 'iarf_polls';
        return $tables;
    }

    private function materialize_operation( array $operation, array $prepared ) {
        global $wpdb;
        $payload = $operation['plan']['effective_payload'];
        $group_id = (int) $operation['group_id'];
        $actor = (int) $operation['actor_id'];
        if ( ! iarf_meetings_user_can_manage_group( $actor, $group_id ) ) return new WP_Error( 'meeting_draft_forbidden', __( 'Only group admins and moderators can manage meeting drafts.', 'iarf-network' ), [ 'status' => 403 ] );
        $poll_data = null;
        $polls = null;
        if ( 'poll' === $payload['schedule_mode'] ) {
            $polls = new IARF_Polls_Service();
            $poll = $payload['poll'];
            $poll['title'] = ! empty( $poll['title'] ) ? $poll['title'] : 'Schedule: ' . $payload['title'];
            $poll['description'] = $poll['description'] ?? $payload['description'];
            $poll['settings']['timezone'] = $poll['settings']['timezone'] ?? $payload['timezone'];
            $poll['settings']['duration_minutes'] = $payload['duration_minutes'];
            $poll_data = $polls->prepare_scheduler_poll_data( $poll );
            if ( is_wp_error( $poll_data ) ) return $poll_data;
        }
        $ready = IARF_Meeting_Creation_Transaction::assert_ready( $this->transaction_tables( $operation ) );
        if ( is_wp_error( $ready ) ) return $ready;
        $wpdb->last_error = '';
        if ( false === $wpdb->query( 'START TRANSACTION' ) || ! empty( $wpdb->last_error ) ) return new WP_Error( 'meeting_draft_transaction_failed', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 503 ] );
        $stage = 'write';
        try {
            $data = [ 'group_id' => $group_id, 'type_id' => (int) ( $payload['type_id'] ?? 0 ), 'title' => $payload['title'], 'description' => $payload['description'] ?? '', 'announcement' => IARF_Meeting_Publication_Plan::post_text( $payload ), 'status' => 'poll' === $payload['schedule_mode'] ? 'polling' : 'scheduled', 'start_at' => $payload['start_at'], 'timezone' => $payload['timezone'], 'duration_minutes' => $payload['duration_minutes'], 'export_to_calendar' => empty( $payload['export_to_calendar'] ) ? 0 : 1, 'calendar_audience' => $payload['calendar_audience'] ?? 'network_members', 'share_zoom_with_calendar' => empty( $payload['share_zoom_with_calendar'] ) ? 0 : 1, 'calendar_category_id' => (int) ( $payload['calendar_category_id'] ?? 0 ), 'notify_all' => empty( $payload['notify_all'] ) ? 0 : 1, 'notification_audience' => $payload['notification_audience'] ?? 'group', 'publish_activity' => empty( $payload['publish_activity'] ) ? 0 : 1, 'created_by' => $actor, 'updated_by' => $actor, 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ];
            $commands = new IARF_Meeting_Command_Store();
            if ( isset( $payload['reminders'] ) && $payload['reminders'] !== IARF_Meeting_Reminder_Service::defaults() ) $data['reminders_json'] = wp_json_encode( $payload['reminders'] );
            $meeting = $commands->create( array_merge( $data, $prepared['zoom'] ) );
            if ( is_wp_error( $meeting ) ) return $this->rollback_materialization( $meeting );
            $meeting_id = (int) $meeting->id;
            $storage = $prepared['storage'];
            if ( 'local' === $storage['storage_provider'] ) $storage['local_storage_key'] = 'group-' . $group_id . '/meeting-' . $meeting_id;
            $meeting = $commands->save( $meeting, $storage );
            if ( is_wp_error( $meeting ) ) return $this->rollback_materialization( $meeting );
            if ( $poll_data ) {
                $poll = $polls->insert_prepared_scheduler_poll( $group_id, $meeting_id, $poll_data, $actor );
                if ( is_wp_error( $poll ) ) return $this->rollback_materialization( $poll );
                $meeting = $commands->link_scheduling_poll( $meeting, (int) $poll->poll_id );
                if ( is_wp_error( $meeting ) ) return $this->rollback_materialization( $meeting );
            }
            foreach ( $prepared['artifacts'] as $artifact ) {
                $artifact += [ 'meeting_id' => $meeting_id, 'group_id' => $group_id, 'created_by' => $actor, 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ];
                $result = ( new IARF_Meeting_Artifact_Command_Store() )->create( $artifact );
                if ( is_wp_error( $result ) ) return $this->rollback_materialization( $result );
            }
            $participants = ( new IARF_Meeting_Participant_Store() )->insert_initial( $group_id, $meeting_id, $payload['participant_user_ids'] ?? [], $actor );
            if ( is_wp_error( $participants ) ) return $this->rollback_materialization( $participants );
            $checkpoint = $operation['checkpoint'];
            $checkpoint['followup_intents'] = [ 'activity' => ! empty( $payload['publish_activity'] ), 'calendar' => ! empty( $payload['export_to_calendar'] ), 'changed' => true ];
            $checkpoint['poll_id'] = $poll_data ? (int) $poll->poll_id : null;
            $checkpoint['participant_record_ids'] = array_map( static function( $row ) { return (int) $row->id; }, $participants );
            $saved = ( new IARF_Meeting_Creation_Operation_Store() )->checkpoint( $operation, $checkpoint, 'materialized', $meeting_id );
            if ( is_wp_error( $saved ) ) return $this->rollback_materialization( $saved );
            $stage = 'commit';
            if ( false === $wpdb->query( 'COMMIT' ) || ! empty( $wpdb->last_error ) ) return $this->rollback_materialization( new WP_Error( 'meeting_draft_attention', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 503, 'reconciliation_required' => true, 'meeting_id' => $meeting_id ] ), true );
            return $saved;
        } catch ( Throwable $error ) {
            return $this->rollback_materialization( new WP_Error( 'meeting_draft_attention', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 503, 'reconciliation_required' => 'commit' === $stage ] ), 'commit' === $stage );
        }
    }
    /** Complete the draft and operation together only after requested followups. */
    private function finalize_operation( array $operation, array $checkpoint ) {
        global $wpdb;
        $ready = IARF_Meeting_Creation_Transaction::assert_ready( $this->transaction_tables( $operation ) );
        if ( is_wp_error( $ready ) ) return $ready;
        $repeats = new IARF_Meeting_Repeats();
        $plans = $repeats->plans( $operation );
        $wpdb->last_error = '';
        if ( false === $wpdb->query( 'START TRANSACTION' ) || ! empty( $wpdb->last_error ) ) return new WP_Error( 'meeting_draft_attention', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 503, 'operation_id' => (int) $operation['operation_id'] ] );
        try {
            if ( ! empty( $operation['draft_id'] ) ) {
                $bound = ( new IARF_Meeting_Draft_Store() )->complete_publication( (int) $operation['group_id'], (int) $operation['draft_id'], (int) $operation['operation_id'], (int) $operation['meeting_id'] );
                if ( is_wp_error( $bound ) ) { $wpdb->query( 'ROLLBACK' ); return $bound; }
            }
            $further = $repeats->start( $operation, $plans );
            if ( is_wp_error( $further ) ) { $wpdb->query( 'ROLLBACK' ); return $further; }
            if ( $plans ) $checkpoint['repeats'] = count( $further['started'] );
            if ( $further['left'] ) $checkpoint['warnings'][] = [ 'code' => 'repeat_warning', 'message' => /* translators: %d: number of meetings. */ sprintf( _n( '%d further meeting could not be published and waits among the drafts.', '%d further meetings could not be published and wait among the drafts.', $further['left'], 'iarf-network' ), $further['left'] ) ];
            $saved = ( new IARF_Meeting_Creation_Operation_Store() )->checkpoint( $operation, $checkpoint, 'completed', $operation['meeting_id'], true );
            if ( is_wp_error( $saved ) ) { $wpdb->query( 'ROLLBACK' ); return $saved; }
            if ( false === $wpdb->query( 'COMMIT' ) || ! empty( $wpdb->last_error ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'meeting_draft_attention', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 503, 'operation_id' => (int) $operation['operation_id'], 'meeting_id' => (int) $operation['meeting_id'] ] );
            }
            foreach ( $further['started'] as $operation_id ) self::enqueue( $operation_id );
            return $saved;
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'meeting_draft_attention', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 503, 'operation_id' => (int) $operation['operation_id'], 'meeting_id' => (int) $operation['meeting_id'] ] );
        }
    }

    private function rollback_materialization( WP_Error $error, $ambiguous = false ) {
        global $wpdb;
        $rolled = $wpdb->query( 'ROLLBACK' );
        if ( false === $rolled || ! empty( $wpdb->last_error ) ) return new WP_Error( 'meeting_draft_attention', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 503, 'reconciliation_required' => true ] );
        // A verified rollback leaves only journaled provider resources, reusable by retry.
        $data = $error->get_error_data();
        if ( ! is_array( $data ) ) $data = [];
        $data['reconciliation_required'] = $ambiguous;
        if ( ! $ambiguous ) unset( $data['meeting_id'], $data['poll_id'] );
        return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
    }
    private function stop_operation( array $operation, WP_Error $error, $attention ) {
        $checkpoint = $operation['checkpoint'];
        $data = $error->get_error_data();
        $checkpoint['errors'] = [ [ 'code' => $error->get_error_code(), 'message' => $error->get_error_message(), 'context' => is_array( $data ) ? $data : [] ] ];
        $saved = ( new IARF_Meeting_Creation_Operation_Store() )->checkpoint( $operation, $checkpoint, $attention ? 'needs_attention' : 'failed', $operation['meeting_id'], true );
        if ( is_wp_error( $saved ) ) return $saved;
        // Nothing outside was left in flight, so the draft is editable again; a retry takes it back for this operation.
        if ( ! $attention && ! self::has_started_step( $saved ) && ! empty( $operation['draft_id'] ) ) {
            ( new IARF_Meeting_Draft_Store() )->release_publication( (int) $operation['group_id'], (int) $operation['draft_id'], (int) $operation['operation_id'], (int) $operation['actor_id'] );
        }
        return self::receipt( $saved );
    }
    private static function has_started_step( array $operation ): bool {
        foreach ( $operation['checkpoint']['steps'] ?? [] as $step ) {
            if ( 'started' === ( $step['state'] ?? '' ) ) return true;
        }
        return false;
    }
    public static function receipt( array $operation ) {
        return [ 'draft_id' => isset( $operation['draft_id'] ) ? (int) $operation['draft_id'] : null, 'revision' => isset( $operation['draft_revision'] ) ? (int) $operation['draft_revision'] : null, 'operation_id' => (int) $operation['operation_id'], 'state' => ( in_array( $operation['state'], [ 'preparing', 'materialized' ], true ) ? 'running' : ( 'failed' === $operation['state'] ? 'needs_attention' : $operation['state'] ) ), 'meeting_id' => isset( $operation['meeting_id'] ) ? (int) $operation['meeting_id'] : null, 'recommended_action' => 'completed' === $operation['state'] ? 'view_meeting' : ( 'needs_attention' === $operation['state'] ? 'reconcile' : ( 'failed' === $operation['state'] ? 'retry' : 'poll' ) ), 'errors' => $operation['checkpoint']['errors'] ?? [], 'warnings' => $operation['checkpoint']['warnings'] ?? [], 'repeats' => (int) ( $operation['checkpoint']['repeats'] ?? 0 ), 'effects' => $operation['plan']['effects'] ?? [], 'steps' => self::steps( $operation ), 'can_resolve' => self::can_resolve( $operation ) ];
    }
    /** Every step the publication has run or still plans, in run order, with its state for the publication screen. */
    private static function steps( array $operation ): array {
        $steps = [];
        $checkpoint_steps = $operation['checkpoint']['steps'] ?? [];
        foreach ( $checkpoint_steps as $key => $step ) {
            $state = $step['state'] ?? '';
            $steps[] = [ 'key' => (string) $key, 'state' => 'completed' === $state ? 'done' : ( 'started' === $state ? 'started' : 'waiting' ) ];
        }
        $payload = $operation['plan']['effective_payload'] ?? [];
        $planned = [];
        if ( ! empty( $payload['publish_activity'] ) ) $planned[] = 'activity';
        if ( ! empty( $payload['export_to_calendar'] ) && 'date' === ( $payload['schedule_mode'] ?? '' ) ) $planned[] = 'calendar';
        $planned[] = 'changed';
        foreach ( $planned as $key ) {
            if ( ! array_key_exists( $key, $checkpoint_steps ) ) $steps[] = [ 'key' => $key, 'state' => 'waiting' ];
        }
        return $steps;
    }
    /** Whoever may manage the group may resume or abandon a publication that stopped. */
    private static function can_resolve( array $operation ): bool {
        if ( ! in_array( $operation['state'], [ 'needs_attention', 'failed' ], true ) ) return false;
        return function_exists( 'get_current_user_id' ) && function_exists( 'iarf_meetings_user_can_manage_group' )
            && iarf_meetings_user_can_manage_group( (int) get_current_user_id(), (int) $operation['group_id'] );
    }

}
