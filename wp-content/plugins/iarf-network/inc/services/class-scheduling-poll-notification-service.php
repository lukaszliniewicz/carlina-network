<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-notification-policy.php';
require_once dirname( __DIR__ ) . '/notifications/class-mail-locale.php';

/**
 * Durable organiser notifications for scheduling-poll response changes.
 *
 * Response choices are never copied into this outbox. Immediate push/in-app
 * alerts are per-event; email is coalesced by organiser + poll into a fixed
 * one-hour summary window.
 */
final class IARF_Scheduling_Poll_Notification_Service {
    public const EVENT_HOOK = 'iarf_scheduling_poll_response_notification';
    public const EMAIL_HOOK = 'iarf_scheduling_poll_response_email_rollup';
    public const SWEEP_HOOK = 'iarf_scheduling_poll_response_notification_sweep';
    public const EMAIL_WINDOW_SECONDS = HOUR_IN_SECONDS;

    public static function register_hooks(): void {
        add_action( self::EVENT_HOOK, [ __CLASS__, 'dispatch_event' ], 10, 2 );
        add_action( self::EMAIL_HOOK, [ __CLASS__, 'send_email_rollup' ], 10, 3 );
        add_action( self::SWEEP_HOOK, [ __CLASS__, 'sweep_due_email' ] );
        add_action( 'init', [ __CLASS__, 'ensure_sweeper' ] );
    }

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'iarf_scheduling_poll_response_events';
    }

    /**
     * Resolve the poll's current meeting link before notifying its organiser.
     * Standalone polls retain their existing recipient behavior; linked polls
     * use the canonical meeting audience and participant status.
     */
    private static function organizer_is_eligible_for_poll( $poll_id, $organizer_user_id ): bool {
        global $wpdb;
        $poll_id = (int) $poll_id;
        $organizer_user_id = (int) $organizer_user_id;
        if ( $poll_id <= 0 || $organizer_user_id <= 0 ) return false;
        if ( ! is_object( $wpdb ) || ! is_callable( [ $wpdb, 'prepare' ] ) || ! is_callable( [ $wpdb, 'get_row' ] ) ) return false;

        $poll = $wpdb->get_row( $wpdb->prepare(
            "SELECT poll_id, bp_group_id, meeting_id FROM {$wpdb->prefix}iarf_polls WHERE poll_id = %d LIMIT 1",
            $poll_id
        ) );
        if ( ! empty( $wpdb->last_error ) || ! is_object( $poll ) || (int) ( $poll->poll_id ?? 0 ) !== $poll_id || ! property_exists( $poll, 'meeting_id' ) ) {
            return false;
        }

        $meeting_id = (int) $poll->meeting_id;
        if ( $meeting_id <= 0 ) return true;

        $group_id = (int) ( $poll->bp_group_id ?? 0 );
        if ( $group_id <= 0 || ! class_exists( 'IARF_Meeting_Notification_Policy' ) ) return false;

        return IARF_Meeting_Notification_Policy::allows( $meeting_id, $organizer_user_id, $group_id );
    }

    /**
     * Record an immutable notification event after a scheduling response write.
     * Notification persistence/scheduling failure is deliberately non-fatal to
     * the already-committed scheduling response; callers should log WP_Error.
     */
    public static function record_response_event( $poll, $response_id, $event_type, $actor_user_id, $participant_user_id, $participant_name, $response_count ) {
        global $wpdb;
        if ( ! is_object( $poll ) ) {
            return new WP_Error( 'invalid_poll_notification_event', __( 'Scheduling poll notification event is missing its poll.', 'iarf-network' ) );
        }

        $poll_id = (int) ( $poll->poll_id ?? 0 );
        $organizer_user_id = (int) ( $poll->created_by ?? 0 );
        $actor_user_id = (int) $actor_user_id;
        $participant_user_id = (int) $participant_user_id;
        if ( $poll_id <= 0 || $organizer_user_id <= 0 ) return 0;

        // Do not notify organisers about their own response edits/admin actions.
        if ( $actor_user_id > 0 && $actor_user_id === $organizer_user_id ) return 0;

        $event_type = sanitize_key( (string) $event_type );
        if ( ! in_array( $event_type, [ 'created', 'updated', 'deleted' ], true ) ) {
            return new WP_Error( 'invalid_poll_notification_event_type', __( 'Unsupported scheduling poll response event.', 'iarf-network' ) );
        }

        $table = self::table();
        $now_mysql = current_time( 'mysql', true );
        $existing_due = $wpdb->get_var( $wpdb->prepare(
            "SELECT email_due_at FROM {$table}
             WHERE organizer_user_id = %d AND poll_id = %d
               AND email_batched_at IS NULL AND email_due_at > %s
             ORDER BY event_id ASC LIMIT 1",
            $organizer_user_id,
            $poll_id,
            $now_mysql
        ) );
        $email_due_at = $existing_due
            ? (string) $existing_due
            : gmdate( 'Y-m-d H:i:s', time() + self::EMAIL_WINDOW_SECONDS );

        $inserted = $wpdb->insert( $table, [
            'poll_id' => $poll_id,
            'response_id' => max( 0, (int) $response_id ),
            'organizer_user_id' => $organizer_user_id,
            'actor_user_id' => max( 0, $actor_user_id ),
            'participant_user_id' => max( 0, $participant_user_id ),
            'participant_name' => sanitize_text_field( (string) $participant_name ),
            'poll_title' => sanitize_text_field( (string) ( $poll->title ?? '' ) ),
            'bp_group_id' => max( 0, (int) ( $poll->bp_group_id ?? 0 ) ),
            'meeting_id' => max( 0, (int) ( $poll->meeting_id ?? 0 ) ),
            'event_type' => $event_type,
            'response_count' => max( 0, (int) $response_count ),
            'email_due_at' => $email_due_at,
            'occurred_at' => $now_mysql,
        ], [ '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%d', '%s', '%s' ] );

        if ( false === $inserted || (int) $wpdb->insert_id <= 0 ) {
            return new WP_Error( 'poll_notification_event_write_failed', __( 'Could not record the scheduling poll notification event.', 'iarf-network' ) );
        }

        $event_id = (int) $wpdb->insert_id;
        if ( function_exists( 'iarf_notification_schedule_action' ) ) {
            iarf_notification_schedule_action( self::EVENT_HOOK, [ $event_id, 0 ], 0 );
            $delay = max( 1, strtotime( $email_due_at . ' UTC' ) - time() );
            iarf_notification_schedule_action( self::EMAIL_HOOK, [ $organizer_user_id, $poll_id, 0 ], $delay );
        }

        return $event_id;
    }

    public static function dispatch_event( $event_id, $attempt = 0 ): void {
        global $wpdb;
        $event_id = (int) $event_id;
        $attempt = (int) $attempt;
        $event = $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE event_id = %d',
            $event_id
        ) );
        if ( ! $event ) return;

        $recipient_id = (int) $event->organizer_user_id;
        if ( $recipient_id <= 0 ) return;

        if ( ! self::organizer_is_eligible_for_poll( (int) ( $event->poll_id ?? 0 ), $recipient_id ) ) {
            $wpdb->update(
                self::table(),
                [ 'immediate_dispatched_at' => current_time( 'mysql', true ) ],
                [ 'event_id' => $event_id ],
                [ '%s' ],
                [ '%d' ]
            );
            return;
        }

        $snapshot = self::snapshot_from_row( $event );
        $failed = false;

        if (
            function_exists( 'iarf_notification_scheduling_poll_organizer_channel_is_enabled' )
            && iarf_notification_scheduling_poll_organizer_channel_is_enabled( $recipient_id, 'push' )
            && function_exists( 'iarf_send_web_push' )
        ) {
            $icon = ! empty( $event->actor_user_id ) ? get_avatar_url( (int) $event->actor_user_id ) : '';
            $failed = ! iarf_notification_deliver_once(
                'scheduling_poll_response',
                $event_id,
                $recipient_id,
                'push',
                static function() use ( $recipient_id, $snapshot, $icon, $event_id ) {
                    $text = IARF_Mail_Locale::in_locale( (int) $recipient_id, static function() use ( $snapshot ) {
                        return [
                            'title' => __( 'Scheduling poll updated', 'iarf-network' ),
                            'body' => self::event_text( $snapshot ),
                        ];
                    } );
                    return iarf_send_web_push( $recipient_id, [
                        'title' => $text['title'],
                        'body' => $text['body'],
                        'url' => $snapshot['link'],
                        'icon' => $icon,
                        'tag' => 'scheduling-poll-response-' . $event_id,
                    ] );
                }
            ) || $failed;
        }

        if (
            function_exists( 'iarf_notification_scheduling_poll_organizer_channel_is_enabled' )
            && iarf_notification_scheduling_poll_organizer_channel_is_enabled( $recipient_id, 'in_app' )
            && function_exists( 'bp_notifications_add_notification' )
        ) {
            $failed = ! iarf_notification_deliver_once(
                'scheduling_poll_response',
                $event_id,
                $recipient_id,
                'in_app',
                static function() use ( $recipient_id, $event_id, $event ) {
                    return false !== bp_notifications_add_notification( [
                        'user_id' => $recipient_id,
                        'item_id' => $event_id,
                        'secondary_item_id' => max( 0, (int) $event->actor_user_id ),
                        'component_name' => 'activity',
                        'component_action' => 'scheduling_poll_response',
                        'date_notified' => bp_core_current_time(),
                        'is_new' => 1,
                    ] );
                }
            ) || $failed;
        }

        if ( $failed ) {
            if ( function_exists( 'iarf_notification_schedule_retry' ) ) {
                iarf_notification_schedule_retry( self::EVENT_HOOK, [ $event_id, $attempt + 1 ], $attempt );
            }
            return;
        }

        $wpdb->update(
            self::table(),
            [ 'immediate_dispatched_at' => current_time( 'mysql', true ) ],
            [ 'event_id' => $event_id ],
            [ '%s' ],
            [ '%d' ]
        );
    }

    public static function send_email_rollup( $organizer_user_id, $poll_id, $attempt = 0 ): void {
        global $wpdb;
        $organizer_user_id = (int) $organizer_user_id;
        $poll_id = (int) $poll_id;
        $attempt = (int) $attempt;
        if ( $organizer_user_id <= 0 || $poll_id <= 0 ) return;

        $now_mysql = current_time( 'mysql', true );
        $events = (array) $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . '
             WHERE organizer_user_id = %d AND poll_id = %d
               AND email_batched_at IS NULL AND email_due_at <= %s
             ORDER BY event_id ASC',
            $organizer_user_id,
            $poll_id,
            $now_mysql
        ) );
        if ( ! $events ) {
            self::schedule_next_email_batch( $organizer_user_id, $poll_id );
            return;
        }

        $event_ids = array_map( static fn( $event ) => (int) $event->event_id, $events );
        if ( ! self::organizer_is_eligible_for_poll( $poll_id, $organizer_user_id ) ) {
            self::mark_email_batched( $event_ids, $now_mysql );
            self::schedule_next_email_batch( $organizer_user_id, $poll_id );
            return;
        }

        $poll_status = $wpdb->get_var( $wpdb->prepare(
            "SELECT status FROM {$wpdb->prefix}iarf_polls WHERE poll_id = %d LIMIT 1",
            $poll_id
        ) );
        if ( 'open' !== (string) $poll_status ) {
            self::mark_email_batched( $event_ids, $now_mysql );
            self::schedule_next_email_batch( $organizer_user_id, $poll_id );
            return;
        }

        $email_enabled = function_exists( 'iarf_notification_scheduling_poll_organizer_channel_is_enabled' )
            && iarf_notification_scheduling_poll_organizer_channel_is_enabled( $organizer_user_id, 'email' );
        $user = get_userdata( $organizer_user_id );

        if ( ! $email_enabled || ! $user || empty( $user->user_email ) ) {
            self::mark_email_batched( $event_ids, $now_mysql );
            self::schedule_next_email_batch( $organizer_user_id, $poll_id );
            return;
        }

        $created = 0;
        $updated = 0;
        $deleted = 0;
        foreach ( $events as $event ) {
            if ( 'created' === $event->event_type ) $created++;
            elseif ( 'updated' === $event->event_type ) $updated++;
            elseif ( 'deleted' === $event->event_type ) $deleted++;
        }

        $last_event = end( $events );
        $snapshot = self::snapshot_from_row( $last_event );
        $live_response_count = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_poll_responses WHERE poll_id = %d",
            $poll_id
        ) );
        $response_count = null === $live_response_count
            ? max( 0, (int) $last_event->response_count )
            : max( 0, (int) $live_response_count );
        $mail = IARF_Mail_Locale::in_locale(
            (int) $organizer_user_id,
            static function() use ( $created, $updated, $deleted, $snapshot, $response_count ) {
                $summary = self::rollup_summary( $created, $updated, $deleted );
                $title = self::poll_title_text( $snapshot );
                $content = '<p>' . sprintf(
                    /* translators: %s: the title of the scheduling poll, in bold. */
                    __( 'Availability changed in %s.', 'iarf-network' ),
                    '<strong>' . esc_html( $title ) . '</strong>'
                ) . '</p>'
                    . "<div style='background:#f8fafc; border:1px solid #dbeafe; padding:15px; border-radius:8px; margin:18px 0;'>"
                    . "<div style='font-size:15px; font-weight:700; color:#111827;'>" . esc_html( $summary ) . "</div>"
                    . "<div style='margin-top:6px; color:#475569; font-size:13px;'>" . esc_html( sprintf(
                        /* translators: %d: the number of responses received so far. */
                        _n( '%d response received so far.', '%d responses received so far.', $response_count, 'iarf-network' ),
                        $response_count
                    ) ) . "</div>"
                    . "</div>"
                    . "<p style='font-size:13px; color:#64748b;'>" . __( 'Individual availability is not repeated in email; open the poll to review the scheduling grid.', 'iarf-network' ) . "</p>";
                return [
                    'summary' => $summary,
                    'content' => $content,
                    'subject' => sprintf(
                        /* translators: %s: the title of the scheduling poll. */
                        __( 'Scheduling poll responses: %s', 'iarf-network' ),
                        $title
                    ),
                    'display_title' => __( 'Scheduling poll updated', 'iarf-network' ),
                    'header_label' => __( 'Poll', 'iarf-network' ),
                    'button_text' => __( 'View Scheduling Poll', 'iarf-network' ),
                    'footer_note' => __( 'You received this one-hour summary because organiser notifications for scheduling polls are enabled.', 'iarf-network' ),
                ];
            }
        );

        $batch_source_id = (int) reset( $events )->event_id;
        $brand_name = class_exists( 'IARF_Email_Brand' ) && method_exists( 'IARF_Email_Brand', 'organisation_name' )
            ? trim( (string) IARF_Email_Brand::organisation_name() )
            : ( function_exists( 'get_bloginfo' ) ? trim( (string) get_bloginfo( 'name' ) ) : '' );
        if ( '' === $brand_name ) $brand_name = 'Network';
        $sent = function_exists( 'iarf_send_notification_email' ) && iarf_notification_deliver_once(
            'scheduling_poll_response_digest',
            $batch_source_id,
            $organizer_user_id,
            'email',
            static function() use ( $user, $snapshot, $mail, $brand_name ) {
                return iarf_send_notification_email( [
                    'stream' => 'scheduling_poll',
                    'to' => $user->user_email,
                    'subject' => $mail['subject'],
                    'display_title' => $mail['display_title'],
                    'header_label' => $mail['header_label'],
                    'preheader' => $mail['summary'],
                    'author_name' => $brand_name,
                    'content' => $mail['content'],
                    'link' => $snapshot['link'],
                    'button_text' => $mail['button_text'],
                    'target_user' => $user,
                    'show_author_header' => false,
                    'footer_note' => $mail['footer_note'],
                ] );
            }
        );

        if ( $sent ) {
            self::mark_email_batched( $event_ids, $now_mysql );
            self::schedule_next_email_batch( $organizer_user_id, $poll_id );
        } elseif ( function_exists( 'iarf_notification_schedule_retry' ) ) {
            iarf_notification_schedule_retry( self::EMAIL_HOOK, [ $organizer_user_id, $poll_id, $attempt + 1 ], $attempt );
        }
    }

    public static function notification_snapshot( $event_id ) {
        global $wpdb;
        $event = $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE event_id = %d',
            (int) $event_id
        ) );
        return $event ? self::snapshot_from_row( $event ) : null;
    }

    public static function event_text( $snapshot ): string {
        $participant = trim( (string) ( $snapshot['participant_name'] ?? '' ) ) ?: __( 'A participant', 'iarf-network' );
        $title = trim( (string) ( $snapshot['poll_title'] ?? '' ) ) ?: __( 'your scheduling poll', 'iarf-network' );
        $count = max( 0, (int) ( $snapshot['response_count'] ?? 0 ) );
        $count_text = sprintf( _n( '%d response so far', '%d responses so far', $count, 'iarf-network' ), $count );
        $event_type = (string) ( $snapshot['event_type'] ?? '' );

        if ( 'updated' === $event_type ) {
            return sprintf(
                /* translators: 1: the participant's name, 2: the poll title, 3: the number of responses so far. */
                __( '%1$s updated their availability for “%2$s” · %3$s', 'iarf-network' ),
                $participant,
                $title,
                $count_text
            );
        }
        if ( 'deleted' === $event_type ) {
            return sprintf(
                /* translators: 1: the participant's name, 2: the poll title, 3: the number of responses so far. */
                __( '%1$s’s availability was removed from “%2$s” · %3$s', 'iarf-network' ),
                $participant,
                $title,
                $count_text
            );
        }
        return sprintf(
            /* translators: 1: the participant's name, 2: the poll title, 3: the number of responses so far. */
            __( '%1$s submitted availability for “%2$s” · %3$s', 'iarf-network' ),
            $participant,
            $title,
            $count_text
        );
    }

    /** The title of a poll in a message, or the name of an untitled poll in the language of the current locale. */
    private static function poll_title_text( $snapshot ): string {
        $title = trim( (string) ( $snapshot['poll_title'] ?? '' ) );
        return '' !== $title ? $title : __( 'Scheduling poll', 'iarf-network' );
    }

    public static function ensure_sweeper(): void {
        if ( ! function_exists( 'wp_schedule_single_event' ) || ! function_exists( 'wp_next_scheduled' ) ) return;
        if ( ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
            wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, self::SWEEP_HOOK );
        }
    }

    public static function sweep_due_email(): void {
        global $wpdb;
        $now_mysql = current_time( 'mysql', true );

        // Recover immediate event workers that could not be scheduled or that
        // exhausted an earlier transient retry. deliver_once keeps replays safe.
        $pending_events = (array) $wpdb->get_col(
            'SELECT event_id FROM ' . self::table() . '
             WHERE immediate_dispatched_at IS NULL
             ORDER BY event_id ASC LIMIT 100'
        );
        foreach ( $pending_events as $event_id ) {
            if ( function_exists( 'iarf_notification_schedule_action' ) ) {
                iarf_notification_schedule_action( self::EVENT_HOOK, [ (int) $event_id, 0 ], 0 );
            }
        }

        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            'SELECT organizer_user_id, poll_id FROM ' . self::table() . '
             WHERE email_batched_at IS NULL AND email_due_at <= %s
             GROUP BY organizer_user_id, poll_id
             ORDER BY MIN(email_due_at) ASC LIMIT 100',
            $now_mysql
        ) );
        foreach ( $rows as $row ) {
            if ( function_exists( 'iarf_notification_schedule_action' ) ) {
                iarf_notification_schedule_action(
                    self::EMAIL_HOOK,
                    [ (int) $row->organizer_user_id, (int) $row->poll_id, 0 ],
                    0
                );
            }
        }
        if ( function_exists( 'wp_schedule_single_event' ) ) {
            wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, self::SWEEP_HOOK );
        }
    }

    private static function snapshot_from_row( $event ): array {
        return [
            'event_id' => (int) $event->event_id,
            'poll_id' => (int) $event->poll_id,
            'response_id' => (int) $event->response_id,
            'organizer_user_id' => (int) $event->organizer_user_id,
            'actor_user_id' => (int) $event->actor_user_id,
            'participant_user_id' => (int) $event->participant_user_id,
            'participant_name' => sanitize_text_field( (string) $event->participant_name ),
            'poll_title' => sanitize_text_field( (string) $event->poll_title ),
            'bp_group_id' => (int) $event->bp_group_id,
            'meeting_id' => (int) $event->meeting_id,
            'event_type' => sanitize_key( (string) $event->event_type ),
            'response_count' => (int) $event->response_count,
            'link' => self::build_link( $event ),
        ];
    }

    private static function build_link( $event ): string {
        $group_id = (int) ( $event->bp_group_id ?? 0 );
        $meeting_id = (int) ( $event->meeting_id ?? 0 );
        $poll_id = (int) ( $event->poll_id ?? 0 );
        $group = $group_id > 0 && function_exists( 'groups_get_group' )
            ? groups_get_group( [ 'group_id' => $group_id ] )
            : null;
        $group_slug = $group && ! empty( $group->slug ) ? (string) $group->slug : '';

        if ( $meeting_id > 0 && $group_slug ) {
            return home_url( '/network/groups/' . rawurlencode( $group_slug ) . '/meetings/' . $meeting_id . '/scheduling' );
        }
        if ( $poll_id > 0 && $group_slug ) {
            return home_url( '/network/groups/' . rawurlencode( $group_slug ) . '/polls?poll_id=' . $poll_id );
        }
        if ( $poll_id > 0 && function_exists( 'iarf_find_resource_activity_id' ) ) {
            $activity_id = (int) iarf_find_resource_activity_id( 'new_scheduling_poll', $poll_id );
            if ( $activity_id > 0 ) return home_url( '/network/activity/' . $activity_id . '/' );
        }
        return home_url( '/network/' );
    }

    private static function rollup_summary( $created, $updated, $deleted ): string {
        $parts = [];
        $created = (int) $created;
        $updated = (int) $updated;
        $deleted = (int) $deleted;
        if ( $created > 0 ) $parts[] = sprintf( _n( '%d new response', '%d new responses', $created, 'iarf-network' ), $created );
        if ( $updated > 0 ) $parts[] = sprintf( _n( '%d update', '%d updates', $updated, 'iarf-network' ), $updated );
        if ( $deleted > 0 ) $parts[] = sprintf( _n( '%d removal', '%d removals', $deleted, 'iarf-network' ), $deleted );
        return $parts ? implode( ', ', $parts ) : __( 'Scheduling availability changed', 'iarf-network' );
    }

    private static function mark_email_batched( $event_ids, $timestamp ): void {
        global $wpdb;
        $event_ids = array_values( array_filter( array_map( 'intval', (array) $event_ids ) ) );
        if ( ! $event_ids ) return;
        $placeholders = implode( ', ', array_fill( 0, count( $event_ids ), '%d' ) );
        $wpdb->query( $wpdb->prepare(
            'UPDATE ' . self::table() . " SET email_batched_at = %s WHERE event_id IN ({$placeholders})",
            array_merge( [ $timestamp ], $event_ids )
        ) );
    }

    private static function schedule_next_email_batch( $organizer_user_id, $poll_id ): void {
        global $wpdb;
        $due = $wpdb->get_var( $wpdb->prepare(
            'SELECT email_due_at FROM ' . self::table() . '
             WHERE organizer_user_id = %d AND poll_id = %d AND email_batched_at IS NULL
             ORDER BY email_due_at ASC LIMIT 1',
            (int) $organizer_user_id,
            (int) $poll_id
        ) );
        if ( ! $due || ! function_exists( 'iarf_notification_schedule_action' ) ) return;
        $delay = max( 1, strtotime( (string) $due . ' UTC' ) - time() );
        iarf_notification_schedule_action(
            self::EMAIL_HOOK,
            [ (int) $organizer_user_id, (int) $poll_id, 0 ],
            $delay
        );
    }
}
