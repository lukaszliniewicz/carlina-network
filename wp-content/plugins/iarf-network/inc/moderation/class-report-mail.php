<?php
/**
 * The two mails about reports. Handlers are told once about a case, with the kind, the group and the reason, and never the words,
 * the note or a name. The people who look after the site hear of every report of danger, even when the case closes first. The author of a removed thing is told what it was, with its first characters and the moderator's message,
 * and nothing that says a report was made. Both go through the account stream and the delivery ledger, so each mail is sent once,
 * to the person it is for, in their own language, and the answer says whether it went.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Report_Mail {
    public const HANDLER_HOOK = 'iarf_send_report_handler_email';
    private const KIND_HANDLER = 'report_handler';
    /** An author who exports their data finds this name in it, so it must not say that there was a report. */
    private const KIND_REMOVED = 'content_removed';
    private const MAX_ATTEMPTS = 5;

    public static function register_hooks(): void {
        add_action( self::HANDLER_HOOK, [ __CLASS__, 'run_handler' ], 10, 2 );
    }

    /** The scheduler's entry point. An action has no use for the answer, which send_handler() gives its tests and callers. */
    public static function run_handler( int $case_id, int $recipient_id ): void {
        self::send_handler( $case_id, $recipient_id );
    }

    /**
     * Queues the handlers' notice for the first open report about a case. A danger report also goes to those who look after the
     * site, whatever the group. Without staff who may handle it, they are the ones who get it.
     */
    public static function queue_handlers( int $case_id, int $group_id, string $reason, int $author_id, int $reporter_id ): void {
        foreach ( self::handler_recipients( $group_id, $reason, $author_id, $reporter_id ) as $recipient_id ) {
            try {
                $queued = iarf_notification_schedule_action( self::HANDLER_HOOK, [ $case_id, $recipient_id ] );
            } catch ( Throwable $error ) {
                $queued = false;
            }
            if ( ! $queued ) {
                error_log( sprintf( 'iarf-network: report handler mail could not be queued for case=%d recipient=%d', $case_id, $recipient_id ) );
            }
        }
    }

    /**
     * Who gets the handlers' notice: the staff of the group who may handle the case, and those who look after the site when there
     * are none or somebody may be in danger. The author and the reporter never get it, whatever their role, and nobody gets it twice.
     *
     * @return int[] Members, and 0 for the site's notice address.
     */
    public static function handler_recipients( int $group_id, string $reason, int $author_id, int $reporter_id ): array {
        $staff = [];
        foreach ( IARF_Report_Handlers::staff_of_group( $group_id ) as $staff_id ) {
            if ( $staff_id === $reporter_id || ! IARF_Report_Handlers::may_handle( $staff_id, 'activity', array_filter( [ $author_id ] ), $group_id ) ) continue;
            $staff[] = $staff_id;
        }
        if ( [] !== $staff && 'danger' !== $reason ) return $staff;

        $owner_id = self::notice_owner();
        if ( 0 === $owner_id || ! in_array( $owner_id, [ $author_id, $reporter_id ], true ) ) {
            return [ ...array_values( array_diff( $staff, [ $owner_id ] ) ), 0 ];
        }
        // The notice address is the author's or the reporter's own, so the other administrators are told instead.
        $others = array_diff( IARF_Report_Handlers::site_administrators(), [ $author_id, $reporter_id ] );
        return array_values( array_unique( [ ...$staff, ...$others ] ) );
    }

    /** The account whose address is the site's notice address, or 0 when it is nobody's own. */
    private static function notice_owner(): int {
        $address = trim( (string) get_option( 'admin_email' ) );
        $owner   = '' === $address ? false : get_user_by( 'email', $address );
        return $owner instanceof WP_User ? (int) $owner->ID : 0;
    }

    /**
     * One handler's copy of the notice, sent later by the queue. Nothing is sent to somebody who may no longer handle the case. A
     * case that closed in the meantime needs no notice, except to those who look after the site when somebody may be in danger.
     */
    public static function send_handler( int $case_id, int $recipient_id ): bool {
        $report = IARF_Report_Store::find( $case_id );
        if ( null === $report ) return false;

        $kind     = (string) $report['kind'];
        $reason   = (string) $report['reason'];
        $thing    = IARF_Report_Things::current( $kind, (int) $report['object_id'] );
        $group_id = (int) ( null === $thing ? $report['group_id'] : $thing['group_id'] );
        $authors  = IARF_Report_Handlers::authors_of( [ $report ], $thing );
        // The notice address may belong to a member, and a mail queued before the case changed hands is still not for the author.
        $reader_id = $recipient_id > 0 ? $recipient_id : self::notice_owner();
        if ( in_array( $reader_id, [ ...$authors, (int) $report['reporter_id'] ], true ) && $reader_id > 0 ) return false;
        if ( $recipient_id > 0 && ! IARF_Report_Handlers::may_handle( $recipient_id, $kind, $authors, $group_id ) ) return false;

        $closed = IARF_Report_Store::OPEN !== (string) $report['state'];
        $site   = 0 === $recipient_id || IARF_Report_Handlers::is_site_administrator( $recipient_id );
        if ( $closed && ! ( 'danger' === $reason && $site ) ) return false;

        $user = $recipient_id > 0 ? get_userdata( $recipient_id ) : false;
        $user = $user instanceof WP_User ? $user : null;
        $to   = null === $user ? (string) get_option( 'admin_email' ) : (string) $user->user_email;
        if ( '' === $to ) return false;

        $mail = static fn(): array => self::handler_mail( $kind, $group_id, $reason, $closed, $to, $user );
        $sent = self::deliver( self::KIND_HANDLER, $case_id, $recipient_id, static fn(): bool =>
            IARF_Mail_Locale::in_locale( max( 0, $recipient_id ), static fn(): bool => true === iarf_send_notification_email( $mail() ) )
        );
        if ( ! $sent ) self::try_again( $case_id, $recipient_id );
        return $sent;
    }

    /** A notice the mail server did not take is sent again later: after 5, 10, 20 and 40 minutes. */
    private static function try_again( int $case_id, int $recipient_id ): void {
        $db_error = false;
        $row      = iarf_account_email_read_ledger_row( [ 'kind' => self::KIND_HANDLER, 'user_id' => $case_id, 'recipient_id' => $recipient_id ], $db_error );
        if ( $db_error || ! is_array( $row ) || 'failed' !== $row['status'] || $row['attempts'] >= self::MAX_ATTEMPTS ) return;
        iarf_notification_schedule_action( self::HANDLER_HOOK, [ $case_id, $recipient_id ], 5 * MINUTE_IN_SECONDS * 2 ** max( 0, $row['attempts'] - 1 ) );
    }

    /**
     * Tells the author that the removed thing is gone. Returns whether the mail went, so the answer to the moderator tells the truth.
     *
     * @param array{case_id: int, author_id: int, thing: string, created_at: string, words: string, message: string} $mail
     */
    public static function send_removed( array $mail ): bool {
        $author = get_userdata( (int) $mail['author_id'] );
        if ( ! $author instanceof WP_User ) return false;

        return self::deliver( self::KIND_REMOVED, (int) $mail['case_id'], (int) $author->ID, static function () use ( $author, $mail ): bool {
            $send = static fn(): bool => true === iarf_send_notification_email( self::removed_mail( $author, $mail ) );
            return IARF_Mail_Locale::in_locale( (int) $author->ID, $send );
        } );
    }

    /**
     * Runs one send through the delivery ledger. A mail already sent is not sent again, and the answer is true only when the
     * ledger records it as sent.
     */
    private static function deliver( string $kind, int $source_id, int $recipient_id, callable $send ): bool {
        $identity = [ 'kind' => $kind, 'user_id' => $source_id, 'recipient_id' => $recipient_id ];
        $db_error = false;
        $previous = iarf_account_email_read_ledger_row( $identity, $db_error );
        if ( $db_error ) return false;
        if ( is_array( $previous ) && 'sent' === $previous['status'] ) return true;
        if ( is_array( $previous ) && 'skipped' === $previous['status'] ) return false;

        iarf_notification_deliver_once( $kind, $source_id, $recipient_id, 'email', static fn(): bool => true === $send() );

        $row = iarf_account_email_read_ledger_row( $identity, $db_error );
        return ! $db_error && is_array( $row ) && 'sent' === $row['status'];
    }

    /** @return array<string, mixed> */
    private static function handler_mail( string $kind, int $group_id, string $reason, bool $closed, string $to, ?WP_User $user ): array {
        $brand   = iarf_email_effective_brand();
        $group   = self::group_name( $group_id );
        $subject = $closed ? __( 'A report you should read', 'iarf-network' ) : __( 'A report needs a decision', 'iarf-network' );
        $about   = match ( true ) {
            'message' === $kind => __( 'A member has reported a private message.', 'iarf-network' ),
            'member' === $kind  => __( 'A member has reported another member.', 'iarf-network' ),
            '' !== $group       => /* translators: %s: the name of the group. */ sprintf( __( 'A member has reported a post or a reply in the group %s.', 'iarf-network' ), $group ),
            default             => __( 'A member has reported a post or a reply.', 'iarf-network' ),
        };
        $next    = $closed
            ? __( 'This report is closed already, because what it is about is gone or somebody has decided. You can still read it among the closed reports.', 'iarf-network' )
            : __( 'You can read it and decide on the page with the reports.', 'iarf-network' );
        $content = '<p>' . esc_html( $about ) . '</p><p><strong>' . esc_html( __( 'Reason:', 'iarf-network' ) ) . '</strong> '
            . esc_html( self::reason_label( $reason ) ) . '</p><p>' . esc_html( $next ) . '</p>';

        return [
            'stream'             => 'account',
            'to'                 => $to,
            'subject'            => $subject,
            'display_title'      => $subject,
            'header_label'       => __( 'Reports', 'iarf-network' ),
            'preheader'          => $closed ? $subject : __( 'A report is waiting for a decision.', 'iarf-network' ),
            'author_name'        => $brand['organisation_name'],
            'content'            => $content,
            'link'               => home_url( '/network/reports' ),
            'button_text'        => __( 'Open reports', 'iarf-network' ),
            'context'            => __( 'Reports', 'iarf-network' ),
            'target_user'        => $user,
            'show_author_header' => false,
            'footer_link'        => '',
            'footer_text'        => $brand['organisation_name'],
            'footer_note'        => __( 'You receive this because you handle reports on this site.', 'iarf-network' ),
        ];
    }

    /** @return array<string, mixed> */
    private static function removed_mail( WP_User $author, array $mail ): array {
        $brand = iarf_email_effective_brand();
        $thing = (string) $mail['thing'];
        $title = match ( $thing ) {
            'reply'   => __( 'Your reply was removed', 'iarf-network' ),
            'message' => __( 'Your message was removed', 'iarf-network' ),
            default   => __( 'Your post was removed', 'iarf-network' ),
        };
        $removed = match ( $thing ) {
            /* translators: %s: the date and time at which it was written. */
            'reply'   => __( 'A moderator has removed the reply you wrote on %s.', 'iarf-network' ),
            /* translators: %s: the date and time at which it was written. */
            'message' => __( 'A moderator has removed the message you wrote on %s.', 'iarf-network' ),
            /* translators: %s: the date and time at which it was written. */
            default   => __( 'A moderator has removed the post you wrote on %s.', 'iarf-network' ),
        };
        $written = iarf_mail_moment_wording( (int) strtotime( (string) $mail['created_at'] . ' UTC' ), (int) $author->ID );
        $excerpt = IARF_Report_Text::excerpt( (string) $mail['words'] );

        $content = '<p>' . sprintf( esc_html__( 'Dear %s,', 'iarf-network' ), esc_html( $author->display_name ) ) . '</p>'
            . '<p>' . esc_html( sprintf( $removed, $written ) ) . '</p>'
            // A post may hold a picture and no words.
            . ( '' === $excerpt ? '' : '<p><strong>' . esc_html( __( 'Your text:', 'iarf-network' ) ) . '</strong><br>' . nl2br( esc_html( $excerpt ) ) . '</p>' )
            . '<p><strong>' . esc_html( __( 'The moderator wrote:', 'iarf-network' ) ) . '</strong><br>' . nl2br( esc_html( (string) $mail['message'] ) ) . '</p>';

        return [
            'stream'             => 'account',
            'to'                 => $author->user_email,
            'subject'            => $title,
            'display_title'      => $title,
            'header_label'       => __( 'Account', 'iarf-network' ),
            'preheader'          => $title,
            'content'            => $content,
            'link'               => '',
            'button_text'        => '',
            'context'            => __( 'Removed Content', 'iarf-network' ),
            'target_user'        => $author,
            'show_author_header' => false,
            'footer_link'        => '',
            'footer_text'        => $brand['organisation_name'],
            'footer_note'        => sprintf( __( 'This is a transactional account email from %s.', 'iarf-network' ), $brand['organisation_name'] ),
        ];
    }

    private static function reason_label( string $reason ): string {
        return match ( $reason ) {
            'danger'  => __( 'Somebody may be in danger', 'iarf-network' ),
            'abuse'   => __( 'Harassment or abuse', 'iarf-network' ),
            'privacy' => __( 'It gives away private details', 'iarf-network' ),
            'spam'    => __( 'Advertising or spam', 'iarf-network' ),
            default   => __( 'Something else', 'iarf-network' ),
        };
    }

    private static function group_name( int $group_id ): string {
        if ( $group_id <= 0 || ! function_exists( 'groups_get_group' ) ) return '';
        $group = groups_get_group( [ 'group_id' => $group_id ] );
        return is_object( $group ) && ! empty( $group->name )
            ? wp_specialchars_decode( stripslashes( (string) $group->name ), ENT_QUOTES )
            : '';
    }
}
