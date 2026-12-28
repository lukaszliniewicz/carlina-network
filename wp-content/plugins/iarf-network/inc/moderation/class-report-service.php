<?php
/**
 * Filing a report, deciding about a case, and the list and count the report page shows. Whether a report is stored, a case is
 * closed or content is removed is decided here, under the lock of the thing concerned, and the answer is read again inside it.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Report_Service {
    /** Reports one member may have stored in an hour. Counted from the stored reports, so a refused or repeated request is not counted. */
    public const HOURLY_LIMIT = 10;
    private const DECISION_MIN = 3;
    private const DECISION_MAX = 1000;

    /**
     * Files a report. Checks run in one order whatever the thing: the input, the reporter's hourly limit, then the thing. A thing that
     * is not there, that the reporter cannot see or that is their own gets the one refusal, so a reply to a refusal reveals nothing.
     *
     * @return true|WP_Error
     */
    public static function file( int $reporter_id, $kind, $object_id, $reason, $note ): true|WP_Error {
        $kind      = is_string( $kind ) ? $kind : '';
        $object_id = is_int( $object_id ) ? $object_id : 0;
        $reason    = is_string( $reason ) ? $reason : '';
        $note      = IARF_Report_Text::note( $note );
        $length    = IARF_Report_Text::note_length( $note );
        if (
            ! in_array( $kind, IARF_Report_Store::KINDS, true )
            || $object_id <= 0
            || ! in_array( $reason, IARF_Report_Store::REASONS, true )
            || $length > IARF_Report_Text::NOTE_MAX
            || ( 'other' === $reason && $length < IARF_Report_Text::NOTE_MIN_OTHER )
        ) {
            return self::invalid();
        }

        return IARF_Report_Locks::run( IARF_Report_Locks::reporter( $reporter_id ), static function () use ( $reporter_id, $kind, $object_id, $reason, $note ) {
            if ( IARF_Report_Store::reporter_count_since( $reporter_id, self::utc( -HOUR_IN_SECONDS ) ) >= self::HOURLY_LIMIT ) {
                return new WP_Error(
                    'report_rate_limited',
                    __( 'You have reported a lot of things in the last hour. Please try again later.', 'iarf-network' ),
                    [ 'status' => 429, 'retry_after' => HOUR_IN_SECONDS ]
                );
            }
            $filed = IARF_Report_Locks::run( IARF_Report_Locks::thing( $kind, $object_id ), static fn() => self::store( $reporter_id, $kind, $object_id, $reason, $note ) );
            // Reported again by the same person: the answer is the same as the first time, and nothing is stored or mailed.
            if ( $filed instanceof WP_Error || null === $filed ) return $filed ?? true;
            self::audit( 'report_filed', [ 'actor_id' => $reporter_id, 'target_type' => $kind, 'target_id' => $object_id ] );
            if ( $filed['alert'] ) IARF_Report_Mail::queue_handlers( $filed['id'], $filed['group_id'], $reason, $filed['author_id'], $reporter_id );
            return true;
        } );
    }

    /**
     * Decides about a case: dismisses it, or removes the thing and marks the case removed. The case is the one the report belongs to;
     * a report that is not in the viewer's reach gets the same answer as one that does not exist. $latest is the newest report the
     * viewer had read. When another has come in since, nothing is decided: it may say that somebody is in danger.
     *
     * @return array{success: true, email_sent: bool}|WP_Error
     */
    public static function decide( int $report_id, int $latest, int $viewer_id, string $decision, bool $notify, string $message ): array|WP_Error {
        $message = IARF_Report_Text::note( $message );
        $length  = IARF_Report_Text::note_length( $message );
        if ( ! in_array( $decision, [ 'dismiss', 'remove' ], true ) ) return self::invalid_decision();
        if ( 'remove' === $decision && $notify && ( $length < self::DECISION_MIN || $length > self::DECISION_MAX ) ) return self::invalid_decision();

        $report = $report_id > 0 ? IARF_Report_Store::find( $report_id ) : null;
        if ( null === $report || ! self::may_see_case( $viewer_id, $report ) ) return self::report_not_found();

        $outcome = IARF_Report_Locks::run( IARF_Report_Locks::thing( (string) $report['kind'], (int) $report['object_id'] ), static function () use ( $report, $latest, $viewer_id, $decision, $notify, $message ) {
            return self::decide_locked( $report, $latest, $viewer_id, $decision, $notify, $message );
        } );
        if ( $outcome instanceof WP_Error ) return $outcome;

        $email_sent = false;
        if ( null !== $outcome['mail'] ) {
            $email_sent = IARF_Report_Mail::send_removed( $outcome['mail'] );
        }
        return [ 'success' => true, 'email_sent' => $email_sent ];
    }

    /** @return array{success: true, email_sent: bool, mail: array<string, mixed>|null}|WP_Error The decision's answer, with the mail to send after the lock is released. */
    private static function decide_locked( array $report, int $latest, int $viewer_id, string $decision, bool $notify, string $message ): array|WP_Error {
        $kind      = (string) $report['kind'];
        $object_id = (int) $report['object_id'];
        $open      = IARF_Report_Store::open_of_thing( $kind, $object_id );
        $open_ids  = array_map( 'intval', array_column( $open, 'id' ) );
        // A newer case about the same thing is not the one this report belonged to.
        if ( ! in_array( (int) $report['id'], $open_ids, true ) ) return self::closed();

        $thing = IARF_Report_Things::current( $kind, $object_id );
        if ( ! self::may_handle_reports( $viewer_id, $open, $thing ) ) return self::report_not_found();
        if ( null === $thing ) {
            return self::close_as_gone( $kind, $object_id ) ? self::closed() : self::unavailable();
        }
        if ( max( $open_ids ) > $latest ) return self::reported_again();

        if ( 'dismiss' === $decision ) {
            $closed = IARF_Report_Store::close_open( $kind, $object_id, IARF_Report_Store::DISMISSED, $viewer_id, self::utc(), (int) $thing['group_id'] );
            if ( false === $closed ) return self::unavailable();
            self::audit( 'report_dismissed', [ 'actor_id' => $viewer_id, 'target_type' => $kind, 'target_id' => $object_id, 'item_count' => $closed ] );
            return [ 'success' => true, 'email_sent' => false, 'mail' => null ];
        }

        if ( 'member' === $kind ) {
            return new WP_Error( 'report_cannot_remove', __( 'A member’s profile cannot be removed. You can close the report instead.', 'iarf-network' ), [ 'status' => 409 ] );
        }
        if ( ! IARF_Report_Things::remove( $thing ) ) {
            // A removal that did not happen leaves the case open, unless the thing went in the meantime, which closes it as gone.
            if ( null === IARF_Report_Things::current( $kind, $object_id ) ) {
                return self::close_as_gone( $kind, $object_id ) ? self::closed() : self::unavailable();
            }
            return new WP_Error( 'report_remove_failed', __( 'The content could not be removed. Nothing was changed; please try again.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        $closed = IARF_Report_Store::close_open( $kind, $object_id, IARF_Report_Store::REMOVED, $viewer_id, self::utc(), (int) $thing['group_id'] );
        if ( false === $closed ) return self::unavailable();
        self::audit( 'report_removed', [ 'actor_id' => $viewer_id, 'target_type' => $kind, 'target_id' => $object_id, 'target_user_id' => (int) $thing['author_id'], 'item_count' => $closed ] );

        $mail = $notify && (int) $thing['author_id'] > 0 ? [
            'case_id'    => (int) $open[0]['id'],
            'author_id'  => (int) $thing['author_id'],
            'thing'      => (string) ( 'activity' === $kind ? $thing['type'] : $kind ),
            'created_at' => (string) $thing['created_at'],
            'words'      => (string) $thing['words'],
            'message'    => $message,
        ] : null;
        return [ 'success' => true, 'email_sent' => false, 'mail' => $mail ];
    }

    /**
     * Closes every open report about a thing that is gone, as gone. A removal under way in this request closes its own reports as
     * removed, so this leaves them alone. Called by the deletion hooks and by the daily check.
     */
    public static function close_gone( string $kind, int $object_id ): void {
        if ( IARF_Report_Things::removing( $kind, $object_id ) ) return;
        IARF_Report_Locks::run( IARF_Report_Locks::thing( $kind, $object_id ), static function () use ( $kind, $object_id ) {
            if ( IARF_Report_Things::removing( $kind, $object_id ) ) return null;
            if ( null !== IARF_Report_Things::current( $kind, $object_id ) ) return null;
            return self::close_as_gone( $kind, $object_id );
        } );
    }

    /** An erased member's open reports are closed as gone: their profile's content is removed with the data. */
    public static function close_erased_member( int $user_id ): bool {
        $closed = IARF_Report_Locks::run( IARF_Report_Locks::thing( 'member', $user_id ), static fn() => self::close_as_gone( 'member', $user_id ) );
        return true === $closed;
    }

    /**
     * Stores the report, or answers null when the same person has an open one about this thing. Handlers are alerted to the first
     * report of a case. Danger cannot wait behind an earlier report: the first one that names it is stored and alerts them again,
     * whoever reported what before.
     *
     * @return array{id: int, alert: bool, group_id: int, author_id: int}|WP_Error|null
     */
    private static function store( int $reporter_id, string $kind, int $object_id, string $reason, string $note ): array|WP_Error|null {
        $thing = IARF_Report_Things::reportable( $kind, $object_id, $reporter_id );
        if ( null === $thing ) return self::not_found();

        $open   = IARF_Report_Store::open_of_thing( $kind, $object_id );
        $theirs = array_filter( $open, static fn( array $report ): bool => (int) $report['reporter_id'] === $reporter_id );
        $danger = static fn( array $reports ): bool => in_array( 'danger', array_column( $reports, 'reason' ), true );
        if ( [] !== $theirs && ( 'danger' !== $reason || $danger( $theirs ) ) ) return null;

        $id = IARF_Report_Store::insert( [
            'kind'        => $kind,
            'thing'       => 'activity' === $kind ? (string) $thing['type'] : '',
            'object_id'   => $object_id,
            'group_id'    => (int) $thing['group_id'],
            'author_id'   => (int) $thing['author_id'],
            'reporter_id' => $reporter_id,
            'reason'      => $reason,
            'note'        => $note,
            'words'       => (string) $thing['words'],
            'context'     => (string) $thing['context'],
            'state'       => IARF_Report_Store::OPEN,
            'closed_by'   => 0,
            'created_at'  => self::utc(),
        ] );
        if ( false === $id ) return self::unavailable();

        return [
            'id'        => $id,
            'alert'     => [] === $open || ( 'danger' === $reason && ! $danger( $open ) ),
            'group_id'  => (int) $thing['group_id'],
            'author_id' => (int) $thing['author_id'],
        ];
    }

    /** Whether the viewer may see this report's case at all: the same test the list applies, read now. */
    private static function may_see_case( int $viewer_id, array $report ): bool {
        return self::may_handle_reports( $viewer_id, [ $report ], IARF_Report_Things::current( (string) $report['kind'], (int) $report['object_id'] ) );
    }

    /** The rule for reports about one thing. What is gone belongs to the group it was in. @param array<int, array<string, mixed>> $reports */
    private static function may_handle_reports( int $viewer_id, array $reports, ?array $thing ): bool {
        return IARF_Report_Handlers::may_handle(
            $viewer_id,
            (string) $reports[0]['kind'],
            IARF_Report_Handlers::authors_of( $reports, $thing ),
            (int) ( null === $thing ? $reports[0]['group_id'] : $thing['group_id'] )
        );
    }

    /** Closes the open reports of a gone thing as gone, with no closer. */
    private static function close_as_gone( string $kind, int $object_id ): bool {
        return false !== IARF_Report_Store::close_open( $kind, $object_id, IARF_Report_Store::GONE, 0, self::utc() );
    }

    /** The current time in UTC, as the store keeps it, moved by a number of seconds. */
    public static function utc( int $offset = 0 ): string {
        return gmdate( 'Y-m-d H:i:s', time() + $offset );
    }

    private static function audit( string $event, array $context ): void {
        if ( function_exists( 'iarf_security_audit_event' ) ) iarf_security_audit_event( $event, $context );
    }

    private static function invalid(): WP_Error {
        return new WP_Error( 'report_invalid', __( 'The report is not complete. Check the reason and the note, then try again.', 'iarf-network' ), [ 'status' => 400 ] );
    }

    private static function invalid_decision(): WP_Error {
        return new WP_Error( 'report_invalid', __( 'Close the report, or remove what it is about. A removal that tells the author needs a message of 3 to 1000 characters.', 'iarf-network' ), [ 'status' => 400 ] );
    }

    /** The one refusal for a thing that cannot be reported, whatever the reason. */
    private static function not_found(): WP_Error {
        return new WP_Error( 'report_target_unavailable', __( 'This cannot be reported.', 'iarf-network' ), [ 'status' => 404 ] );
    }

    private static function report_not_found(): WP_Error {
        return new WP_Error( 'report_not_found', __( 'This report was not found.', 'iarf-network' ), [ 'status' => 404 ] );
    }

    private static function closed(): WP_Error {
        return new WP_Error( 'report_closed', __( 'This report has already been decided.', 'iarf-network' ), [ 'status' => 409 ] );
    }

    /** Another report came in after the handler read the case, so the decision waits until that one is read too. */
    private static function reported_again(): WP_Error {
        return new WP_Error( 'report_changed', __( 'Somebody has reported this again. Please read the new report, then decide.', 'iarf-network' ), [ 'status' => 409 ] );
    }

    public static function unavailable(): WP_Error {
        return new WP_Error( 'report_unavailable', __( 'Reports are busy right now. Please try again in a moment.', 'iarf-network' ), [ 'status' => 503 ] );
    }
}
