<?php
/**
 * Suspending an account: the state every access check already refuses (iarf_approval_status = suspended), the record of who
 * suspended it, when and why (iarf_suspension), the sign-in and application-password refusals, and the rules the mail, push,
 * post and member-directory gates read.
 *
 * The record is written before the state and removed after a restore. A suspended account can still lose it, for example when
 * its personal data is erased: then its posts are hidden, and a restore gives back "approved", the only state that can be
 * suspended.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Account_Suspension {
    public const STATE_META    = 'iarf_approval_status';
    public const RECORD_META   = 'iarf_suspension';
    /** Set by the suspension notice only; nothing a visitor sends can set it. */
    public const NOTICE_MARKER = 'account_suspension_notice';

    private const SUSPENDED   = 'suspended';
    private const REASON_MIN  = 3;
    private const REASON_MAX  = 1000;
    private const LOCK_WAIT   = 5;

    /** True while restore() writes the state back, so the approval hooks do not stamp or welcome the account. */
    private static bool $restoring = false;

    public static function register_hooks(): void {
        // Priority 100 runs after WordPress has checked the password and its spam check (99). A wrong password never reaches here
        // as a WP_User, so only the owner of the right password learns of the suspension.
        add_filter( 'authenticate', [ __CLASS__, 'refuse_suspended_sign_in' ], 100, 3 );
        add_filter( 'determine_current_user', [ __CLASS__, 'nobody_when_suspended' ], 1000 );
        add_filter( 'wp_is_application_passwords_available_for_user', [ __CLASS__, 'application_passwords_for_user' ], 100, 2 );
        // Pandatask sends its mail itself and asks here first whether the account gets any.
        add_filter( 'pandatask_account_receives_email', [ __CLASS__, 'other_plugins_may_mail' ], 10, 2 );
    }

    public static function restoring(): bool {
        return self::$restoring;
    }

    /**
     * The same answer as iarf_user_approval_status() = suspended. The administrator check that function runs first cannot
     * change a stored suspension, so this skips it and stays cheap when a mail or push is sent.
     */
    public static function is_suspended( int $user_id ): bool {
        return $user_id > 0 && self::SUSPENDED === sanitize_key( (string) get_user_meta( $user_id, self::STATE_META, true ) );
    }

    /** Mail to a suspended recipient is held back, except the one notice that tells them about the suspension. */
    public static function may_receive_mail( int $recipient_id, array $metadata ): bool {
        if ( ! empty( $metadata[ self::NOTICE_MARKER ] ) ) return true;
        return ! self::is_suspended( $recipient_id );
    }

    /**
     * The answer for a plugin that sends its own mail. It only ever takes the permission away: a no from the plugin stays a no.
     *
     * @param mixed $receives What the plugin found so far.
     * @param mixed $user_id  The account the mail is for.
     */
    public static function other_plugins_may_mail( $receives, $user_id = 0 ): bool {
        return (bool) $receives && ! self::is_suspended( (int) $user_id );
    }

    /** Whether the account's posts stay visible: suspended, with a readable record that does not ask for them to be hidden. */
    public static function keeps_posts_visible( int $user_id ): bool {
        if ( ! self::is_suspended( $user_id ) ) return false;
        $record = self::read_record( $user_id );
        return null !== $record && false === $record['hide_posts'];
    }

    /**
     * The accounts among the given IDs whose posts stay visible. The caller has already read these accounts' meta in one batch;
     * the update below fills whatever is still missing in one query, so no account costs a query of its own.
     *
     * @param int[] $user_ids
     * @return int[]
     */
    public static function ids_keeping_posts_visible( array $user_ids ): array {
        if ( [] === $user_ids ) return [];
        update_meta_cache( 'user', $user_ids );
        $kept = [];
        foreach ( $user_ids as $user_id ) {
            if ( self::keeps_posts_visible( (int) $user_id ) ) $kept[] = (int) $user_id;
        }
        return $kept;
    }

    /**
     * The suspension as administrators see it, or null when the account is not suspended. Without a readable record the
     * account is still suspended, so it is shown, with nothing known about when, by whom or why.
     *
     * @return array{at: string, by: int, by_name: string, reason: string, hide_posts: bool}|null
     */
    public static function details( int $user_id ): ?array {
        if ( ! self::is_suspended( $user_id ) ) return null;
        $record = self::read_record( $user_id );
        if ( null === $record ) return [ 'at' => '', 'by' => 0, 'by_name' => '', 'reason' => '', 'hide_posts' => true ];

        $administrator = get_userdata( $record['by'] );
        return [
            'at'         => $record['at'],
            'by'         => $record['by'],
            'by_name'    => $administrator ? (string) $administrator->display_name : '',
            'reason'     => $record['reason'],
            'hide_posts' => $record['hide_posts'],
        ];
    }

    /**
     * Why an account cannot be suspended now, or null when it can. Answers for can_suspend as well as for suspend().
     */
    public static function refusal( int $user_id, int $actor_id ): ?WP_Error {
        $user = $user_id > 0 ? get_userdata( $user_id ) : false;
        if ( ! $user ) {
            return new WP_Error( 'member_not_found', __( 'This member is unavailable.', 'iarf-network' ), [ 'status' => 404 ] );
        }
        // A site administrator cannot be suspended from here: their role has to be changed first.
        if ( $user_id === $actor_id || iarf_user_is_site_administrator( $user_id ) ) {
            return new WP_Error( 'user_suspend_forbidden', __( 'This account cannot be suspended.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        if ( 'approved' !== iarf_user_approval_status( $user_id ) ) {
            return new WP_Error( 'suspension_state_conflict', __( 'Only an approved account can be suspended.', 'iarf-network' ), [ 'status' => 409 ] );
        }
        return null;
    }

    /**
     * Suspends an approved account: records who did it, writes the state with a compare-and-swap, ends its sign-in sessions and
     * logs the event. Application passwords and push devices are kept and refused while the suspension lasts. The mail, when asked
     * for, goes after the state is saved, so a failed suspension never leaves a false mail behind; a failed mail does not undo it.
     *
     * @return array{success: true, email_sent: bool, suspension: array}|WP_Error
     */
    public static function suspend( int $user_id, int $actor_id, string $reason, bool $hide_posts, bool $notify = false ): array|WP_Error {
        $reason = trim( sanitize_textarea_field( $reason ) );
        $length = mb_strlen( $reason );
        if ( $length < self::REASON_MIN || $length > self::REASON_MAX ) {
            return new WP_Error( 'suspension_reason_invalid', __( 'Give a reason of 3 to 1000 characters.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $saved = self::locked( $user_id, static fn(): ?WP_Error => self::save_suspension( $user_id, $actor_id, $reason, $hide_posts ) );
        if ( $saved instanceof WP_Error ) return $saved;

        if ( class_exists( 'WP_Session_Tokens' ) ) {
            WP_Session_Tokens::get_instance( $user_id )->destroy_all();
        }
        self::audit( 'account_suspended', $actor_id, $user_id );

        $email_sent = false;
        if ( $notify && function_exists( 'iarf_send_account_suspension_email' ) ) {
            $email_sent = true === iarf_send_account_suspension_email( $user_id, $reason );
        }

        return [
            'success'    => true,
            'email_sent' => $email_sent,
            'suspension' => self::details( $user_id ),
        ];
    }

    /** Writes the record and the state, or neither. Null when both are saved. */
    private static function save_suspension( int $user_id, int $actor_id, string $reason, bool $hide_posts ): ?WP_Error {
        $refusal = self::refusal( $user_id, $actor_id );
        if ( $refusal instanceof WP_Error ) return $refusal;

        // Whether a row exists matters: a row that holds an empty string is a third case, and "no row" is the account that predates states.
        $has_row  = metadata_exists( 'user', $user_id, self::STATE_META );
        $previous = $has_row ? (string) get_user_meta( $user_id, self::STATE_META, true ) : null;

        // A record on an account that is not suspended was left behind by a restore that could not remove it.
        delete_user_meta( $user_id, self::RECORD_META );
        // The record first: if the state cannot be written, the record is removed again, and nothing shows a suspension without one.
        // Slashed, because WordPress takes slashes off whatever it stores.
        $record_written = add_user_meta( $user_id, self::RECORD_META, wp_slash( [
            'previous'   => $previous,
            'by'         => $actor_id,
            'at'         => current_time( 'mysql', true ),
            'reason'     => $reason,
            'hide_posts' => $hide_posts,
        ] ), true );
        if ( ! $record_written ) return self::conflict();

        if ( ! self::swap_state( $user_id, $has_row, $previous, self::SUSPENDED ) ) {
            delete_user_meta( $user_id, self::RECORD_META );
            return self::conflict();
        }
        // Read back before anything else is done; a value that is not there means nothing was saved.
        if ( self::SUSPENDED !== (string) self::read_state( $user_id ) ) {
            self::undo_state( $user_id, $previous );
            delete_user_meta( $user_id, self::RECORD_META );
            return new WP_Error( 'suspension_unavailable', __( 'The suspension could not be saved. Please refresh and try again.', 'iarf-network' ), [ 'status' => 503 ] );
        }
        return null;
    }

    /**
     * Restores the state that was stored before the suspension. A restore sends no mail, joins no groups and stamps no approval
     * time, and it still cuts live connections. An account with no stored state gets none back: the row is removed.
     *
     * @return array{success: true}|WP_Error
     */
    public static function restore( int $user_id, int $actor_id ): array|WP_Error {
        $user = $user_id > 0 ? get_userdata( $user_id ) : false;
        if ( ! $user ) {
            return new WP_Error( 'member_not_found', __( 'This member is unavailable.', 'iarf-network' ), [ 'status' => 404 ] );
        }

        $saved = self::locked( $user_id, static fn(): ?WP_Error => self::save_restore( $user_id ) );
        if ( $saved instanceof WP_Error ) return $saved;

        self::audit( 'account_restored', $actor_id, $user_id );
        return [ 'success' => true ];
    }

    /** Puts the stored state back and removes the record. Null when the state is back. */
    private static function save_restore( int $user_id ): ?WP_Error {
        $stored = self::read_state( $user_id );
        if ( null === $stored || self::SUSPENDED !== sanitize_key( $stored ) ) {
            return new WP_Error( 'suspension_state_conflict', __( 'This account is not suspended.', 'iarf-network' ), [ 'status' => 409 ] );
        }
        $record = self::read_record( $user_id ) ?? [ 'previous' => 'approved' ];

        // Only the approval hooks look at this flag; the socket cut below still runs.
        self::$restoring = true;
        try {
            $restored = null === $record['previous']
                ? (bool) delete_user_meta( $user_id, self::STATE_META, $stored )
                : (bool) update_user_meta( $user_id, self::STATE_META, $record['previous'], $stored );
            if ( ! $restored ) return self::conflict();

            wp_cache_delete( $user_id, 'user_meta' );
            $back = self::read_state( $user_id );
            $matches = null === $record['previous'] ? null === $back : $back === $record['previous'];
            if ( ! $matches ) return self::conflict();

            // Removing the row runs no approval hook, so the live connections are cut here; a written state already cuts them.
            if ( null === $record['previous'] && function_exists( 'iarf_revoke_socket_user_access' ) ) {
                iarf_revoke_socket_user_access( $user_id );
            }
            delete_user_meta( $user_id, self::RECORD_META );
        } finally {
            self::$restoring = false;
        }
        return null;
    }

    /**
     * One change of an account's suspension at a time. Two administrators at once would otherwise share the record: the one who
     * comes second would remove it from under the first.
     *
     * @param callable(): ?WP_Error $change
     */
    private static function locked( int $user_id, callable $change ): ?WP_Error {
        global $wpdb;
        $database = defined( 'DB_NAME' ) ? DB_NAME : '';
        $name = 'iarf_suspension_' . substr( hash( 'sha256', $database . '|' . $wpdb->usermeta . '|' . $user_id ), 0, 40 );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::LOCK_WAIT ) ) ) return self::conflict();
        try {
            // What this request read before it had the lock may be out of date.
            wp_cache_delete( $user_id, 'user_meta' );
            return $change();
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
        }
    }

    /**
     * Sign-in with a suspended account: the answer that names the support contact. The message is plain text; the login page
     * escapes it.
     */
    public static function sign_in_message(): string {
        $contact = iarf_account_support_contact();
        if ( null === $contact ) {
            return __( 'Your account is suspended. Please contact the site administrator.', 'iarf-network' );
        }
        /* translators: %s: an e-mail address. */
        return sprintf( __( 'Your account is suspended. To find out why, write to %s.', 'iarf-network' ), $contact['email'] );
    }

    /**
     * Filters the answer of wp_authenticate(). Only a user whose password was just checked is refused, with the same answer
     * for every suspended account, so nobody learns of a suspension without the right password.
     *
     * @param mixed  $user     WP_User after a correct password, or the error WordPress gave.
     * @param string $username Unused.
     * @param string $password Unused.
     * @return mixed
     */
    public static function refuse_suspended_sign_in( $user, $username = '', $password = '' ) {
        unset( $username, $password );
        if ( ! $user instanceof WP_User || ! self::is_suspended( (int) $user->ID ) ) return $user;
        // WordPress prints this error as HTML, so the contact in it is escaped here.
        return new WP_Error( 'account_suspended', esc_html( self::sign_in_message() ) );
    }

    /**
     * A suspended account is a visitor on every request, however it was identified. Its sessions are ended when it is suspended,
     * but a sign-in that was under way at that moment can still open one afterwards.
     *
     * @param mixed $user_id The account WordPress has found, or false.
     * @return mixed
     */
    public static function nobody_when_suspended( $user_id ) {
        return self::is_suspended( (int) $user_id ) ? false : $user_id;
    }

    /** @param mixed $available @param WP_User|int $user */
    public static function application_passwords_for_user( $available, $user ) {
        if ( ! $available ) return $available;
        $user_id = $user instanceof WP_User ? (int) $user->ID : (int) $user;
        return self::is_suspended( $user_id ) ? false : $available;
    }

    /**
     * The names of the groups that nobody else can run: the account is their administrator, and there is no other one who is not
     * suspended. An administrator is told before the suspension.
     *
     * @return string[]
     */
    public static function sole_admin_groups( int $user_id ): array {
        if ( $user_id <= 0 || ! function_exists( 'groups_get_user_groups' ) || ! function_exists( 'groups_is_user_admin' ) || ! function_exists( 'groups_get_group_admins' ) ) {
            return [];
        }
        $names = [];
        $found = groups_get_user_groups( $user_id );
        foreach ( (array) ( $found['groups'] ?? [] ) as $group_id ) {
            $group_id = (int) $group_id;
            if ( $group_id <= 0 || ! groups_is_user_admin( $user_id, $group_id ) ) continue;
            foreach ( (array) groups_get_group_admins( $group_id ) as $admin ) {
                if ( (int) $admin->user_id !== $user_id && iarf_user_is_approved( (int) $admin->user_id ) ) continue 2;
            }
            $group = groups_get_group( $group_id );
            if ( is_object( $group ) && ! empty( $group->id ) ) {
                $names[] = wp_specialchars_decode( stripslashes( (string) $group->name ), ENT_QUOTES );
            }
        }
        return $names;
    }

    /**
     * The suspension fields of an administrator's view of a member: the record, whether the viewer may suspend the member and the
     * groups the member alone administers. The groups are named before a suspension, so the administrator knows what it leaves behind.
     *
     * @return array{suspension: ?array, can_suspend: bool, sole_admin_groups: string[]}
     */
    public static function admin_view( int $user_id, int $actor_id ): array {
        return [
            'suspension'        => self::details( $user_id ),
            'can_suspend'       => null === self::refusal( $user_id, $actor_id ),
            'sole_admin_groups' => self::sole_admin_groups( $user_id ),
        ];
    }

    /**
     * Moves the state from its previous value to the new one, with a compare-and-swap. A row that holds an empty string is the one
     * case WordPress cannot compare: an empty previous value means "no previous value" to update_metadata(), so that row is changed
     * with a conditional statement and the hooks WordPress would run after the update are run by hand.
     */
    private static function swap_state( int $user_id, bool $has_row, ?string $previous, string $new ): bool {
        if ( ! $has_row ) {
            return (bool) add_user_meta( $user_id, self::STATE_META, $new, true );
        }
        if ( '' === $previous ) {
            return self::swap_empty_state( $user_id, $new );
        }
        return (bool) update_user_meta( $user_id, self::STATE_META, $new, $previous );
    }

    /** Puts back what swap_state() replaced: the row is removed when there was none, otherwise the previous value is written. */
    private static function undo_state( int $user_id, ?string $previous ): void {
        if ( null === $previous ) {
            delete_user_meta( $user_id, self::STATE_META, self::SUSPENDED );
            return;
        }
        update_user_meta( $user_id, self::STATE_META, $previous, self::SUSPENDED );
    }

    private static function swap_empty_state( int $user_id, string $new ): bool {
        global $wpdb;
        $changed = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->usermeta} SET meta_value = %s WHERE user_id = %d AND meta_key = %s AND meta_value = ''",
            $new,
            $user_id,
            self::STATE_META
        ) );
        if ( 1 !== (int) $changed ) return false;

        wp_cache_delete( $user_id, 'user_meta' );
        $meta_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT umeta_id FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s LIMIT 1",
            $user_id,
            self::STATE_META
        ) );
        // The approval hooks clear the cache of the unapproved list and cut the socket connections on this change.
        do_action( 'updated_user_meta', $meta_id, $user_id, self::STATE_META, $new );
        return true;
    }

    /** The stored state exactly as written, or null when there is no row. */
    private static function read_state( int $user_id ): ?string {
        return metadata_exists( 'user', $user_id, self::STATE_META )
            ? (string) get_user_meta( $user_id, self::STATE_META, true )
            : null;
    }

    /**
     * The record as written. Anything that does not have the expected shape reads as missing, which hides the posts.
     *
     * @return array{previous: ?string, by: int, at: string, reason: string, hide_posts: bool}|null
     */
    private static function read_record( int $user_id ): ?array {
        $raw = get_user_meta( $user_id, self::RECORD_META, true );
        if ( ! is_array( $raw ) || ! array_key_exists( 'previous', $raw ) ) return null;
        $previous = $raw['previous'];
        if ( null !== $previous && ! is_string( $previous ) ) return null;

        $by = $raw['by'] ?? 0;
        $at = $raw['at'] ?? '';
        $reason = $raw['reason'] ?? '';
        $hide_posts = $raw['hide_posts'] ?? null;
        if ( ! is_int( $by ) || $by <= 0 ) return null;
        if ( ! is_string( $at ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $at ) ) return null;
        if ( ! is_string( $reason ) || mb_strlen( $reason ) < self::REASON_MIN || mb_strlen( $reason ) > self::REASON_MAX ) return null;
        if ( ! is_bool( $hide_posts ) ) return null;

        return [ 'previous' => $previous, 'by' => $by, 'at' => $at, 'reason' => $reason, 'hide_posts' => $hide_posts ];
    }

    private static function conflict(): WP_Error {
        return new WP_Error(
            'suspension_state_conflict',
            __( 'This member\'s account state has changed. Please refresh and try again.', 'iarf-network' ),
            [ 'status' => 409 ]
        );
    }

    /** The security log gets the numbers of the accounts and never the reason. */
    private static function audit( string $event, int $actor_id, int $user_id ): void {
        if ( ! function_exists( 'iarf_security_audit_event' ) ) return;
        iarf_security_audit_event( $event, [
            'actor_id'       => $actor_id,
            'target_user_id' => $user_id,
            'source'         => 'administrator',
        ] );
    }
}
