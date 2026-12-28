<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-group-documents-access.php';

/**
 * Named reader access to a group's Drive folders for the group's members.
 *
 * In a members-only group each member's Google address is given reader access on the group's configured folders, and
 * every file in them inherits it. The record follows the membership: joining adds, leaving, removal, a ban and a changed
 * address take the old access away. Only access recorded here is ever removed, so access given by hand in Drive stays
 * as it is. Work runs as platform jobs, paced and retried on rate limits and server errors. An address Google refuses
 * is remembered: it is not asked again until it changes, a week has passed, or an administrator asks. The record of a
 * deleted group is kept until its access has been taken away.
 */
final class IARF_Group_Documents_Sharing {
    public const JOB_HOOK = 'iarf_group_documents_share_sync';
    public const ERASE_HOOK = 'iarf_group_documents_share_erase';
    public const DELETION_CHECK_HOOK = 'iarf_group_documents_share_deletion_check';
    public const GROUP = 'iarf-network';
    /** Recorded access: folder ID => user ID => [ 'email' => ..., 'permission' => ..., 'at' => ... ]. */
    public const SHARED_META = 'iarf_docs_shared';
    /** What is still wrong: user ID (or 'drive') => [ 'reason' => ..., 'at' => ..., 'email' => ... ]. */
    public const PROBLEMS_META = 'iarf_docs_share_problems';
    /** Records of deleted groups until their access is taken away: group ID => [ 'record' => ..., 'at' => ... ]. */
    public const KEPT_OPTION = 'iarf_docs_share_deleted_groups';
    private const CALLS_PER_RUN = 20;
    private const MAX_ATTEMPTS = 5;
    /** Seven days, in seconds. */
    private const REFUSAL_SECONDS = 604800;

    private IARF_GDrive_Service $drive;

    public function __construct( IARF_GDrive_Service $drive ) {
        $this->drive = $drive;
    }

    public static function register_hooks(): void {
        add_action( 'groups_member_after_save', [ __CLASS__, 'on_member_changed' ], 40, 1 );
        add_action( 'groups_member_after_remove', [ __CLASS__, 'on_member_changed' ], 40, 1 );
        add_action( 'bp_groups_member_after_delete', [ __CLASS__, 'on_member_deleted' ], 40, 2 );
        add_action( 'profile_update', [ __CLASS__, 'on_profile_updated' ], 40, 2 );
        add_action( 'groups_before_delete_group', [ __CLASS__, 'on_group_deleting' ], 10, 1 );
        add_action( 'groups_delete_group', [ __CLASS__, 'on_group_deleted' ], 10, 1 );
        add_action( self::JOB_HOOK, [ __CLASS__, 'run' ], 10, 2 );
        add_action( self::DELETION_CHECK_HOOK, [ __CLASS__, 'run_deletion_check' ], 10, 1 );
        add_action( self::ERASE_HOOK, [ __CLASS__, 'run_erase' ], 10, 3 );
    }

    public static function on_member_changed( $member ): void {
        if ( ! is_object( $member ) || empty( $member->group_id ) ) return;
        self::schedule( (int) $member->group_id );
    }

    public static function on_member_deleted( $user_id, $group_id ): void {
        self::schedule( (int) $group_id );
    }

    /** A changed address moves the group's access for that person, in every group the person belongs to. */
    public static function on_profile_updated( $user_id, $old_user_data ): void {
        $old_email = is_object( $old_user_data ) ? (string) ( $old_user_data->user_email ?? '' ) : '';
        $user = get_userdata( (int) $user_id );
        if ( ! $user || 0 === strcasecmp( $old_email, (string) $user->user_email ) ) return;
        global $wpdb;
        $bp = buddypress();
        $group_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT group_id FROM {$bp->groups->table_name_members} WHERE user_id = %d",
            (int) $user_id
        ) );
        foreach ( (array) $group_ids as $group_id ) self::schedule( (int) $group_id );
    }

    /** Queues one pass for a group. A plain change queues one unless a pass for the group is already waiting. */
    public static function schedule( int $group_id, int $attempt = 0, int $delay = 0 ): void {
        if ( $group_id <= 0 ) return;
        self::queue( self::JOB_HOOK, [ $group_id, $attempt ], $delay );
    }

    /**
     * Queues a job for a group through the notification scheduler, which looks at waiting jobs with the same arguments only.
     * A running job does not stop a change that arrives while it runs: that job may have read the members before the change.
     */
    private static function queue( string $hook, array $args, int $delay = 0 ): void {
        iarf_notification_schedule_action( $hook, $args, $delay, self::GROUP );
    }

    /** Queues a pass for every group that has folders or recorded access, for a change that reaches them all. */
    public static function schedule_all(): void {
        global $wpdb;
        $bp = buddypress();
        $group_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT group_id FROM {$bp->groups->table_name_groupmeta}
             WHERE ( meta_key IN (%s, %s) AND meta_value NOT IN (%s, %s, %s) ) OR meta_key = %s",
            'iarf_gdrive_folders', 'iarf_gdrive_folder_id', '', 'a:0:{}', '0', self::SHARED_META
        ) );
        foreach ( (array) $group_ids as $group_id ) self::schedule( (int) $group_id );
    }

    /** The platform job for a group. It takes a group ID and the attempt number, and nothing a browser sent. */
    public static function run( $group_id, $attempt = 0 ): void {
        self::run_job( self::JOB_HOOK, [ (int) $group_id, (int) $attempt ] );
    }

    /** The job that checks, after a deletion was asked for, whether the group is really gone. */
    public static function run_deletion_check( $group_id ): void {
        self::run_job( self::DELETION_CHECK_HOOK, [ (int) $group_id ] );
    }

    /** The platform job that takes one person's access away in one group, for the data register. */
    public static function run_erase( $group_id, $user_id, $attempt = 0 ): void {
        self::run_job( self::ERASE_HOOK, [ (int) $group_id, (int) $user_id, (int) $attempt ] );
    }

    /**
     * Runs a waiting job for one group under the group's lock. The platform passes no Drive service; tests pass one.
     * A deletion check with nothing kept for the group has nothing to do and makes no Google call.
     */
    public static function run_job( string $hook, array $args, ?IARF_GDrive_Service $drive = null ): bool {
        $group_id = (int) ( $args[0] ?? 0 );
        return self::with_group_lock( $group_id, $hook, $args, static function () use ( $hook, $args, $drive ): void {
            $job = new self( $drive ?? new IARF_GDrive_Service() );
            if ( self::JOB_HOOK === $hook ) {
                $job->reconcile( (int) $args[0], (int) $args[1] );
            } elseif ( self::DELETION_CHECK_HOOK === $hook ) {
                if ( null !== self::kept_access( (int) $args[0] ) ) $job->reconcile( (int) $args[0], 0 );
            } elseif ( self::ERASE_HOOK === $hook ) {
                $job->erase_user_in_group( (int) $args[0], (int) $args[1], (int) $args[2] );
            }
        } );
    }

    /**
     * Runs one job for a group under the group's MySQL lock, so that a pass and an erasure never read and write the record
     * at the same time. When the lock is held, the same job is queued again a minute on; the scheduler keeps it from being
     * queued twice. The lock is released however the job ends.
     */
    public static function with_group_lock( int $group_id, string $hook, array $args, callable $work ): bool {
        global $wpdb;
        $name = self::lock_name( $group_id );
        $acquired = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 0 ) );
        if ( ! $acquired ) {
            self::queue( $hook, $args, MINUTE_IN_SECONDS );
            return false;
        }
        try {
            $work();
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
        }
        return true;
    }

    /** The table prefix keeps installations that share a database server apart, as the contacts reconciliation lock does. */
    private static function lock_name( int $group_id ): string {
        global $wpdb;
        return $wpdb->prefix . 'iarf_docs_share_' . $group_id;
    }

    /** BuddyPress is about to delete the group, and the deletion takes the group's meta with it: the record is kept first. */
    public static function on_group_deleting( $group_id ): void {
        $group_id = (int) $group_id;
        $record = self::recorded( $group_id );
        if ( $group_id <= 0 || [] === $record ) return;
        $kept = self::kept_all();
        $kept[ $group_id ] = [ 'record' => $record, 'at' => time() ];
        update_option( self::KEPT_OPTION, $kept, false );
        // If BuddyPress does not delete the group, nothing else would look at this record again. The check job takes the
        // record away without removing anything when the group still exists; it survives a request that dies early.
        self::queue( self::DELETION_CHECK_HOOK, [ $group_id ], 10 * MINUTE_IN_SECONDS );
    }

    /** The group is gone: its recorded access is taken away as a job, paced and retried like the others. */
    public static function on_group_deleted( $group_id ): void {
        $group_id = (int) $group_id;
        if ( $group_id > 0 && null !== self::kept_access( $group_id ) ) self::queue( self::JOB_HOOK, [ $group_id, 0 ], 0 );
    }

    /** For the data register: the groups that hold this person's access or a note about it, and since when, if known. */
    public static function export_for_user( int $user_id ): array {
        $items = [];
        foreach ( self::groups_holding( $user_id ) as $group_id ) {
            $times = self::times_for_user( $group_id, $user_id );
            $items[] = [ 'group_id' => $group_id, 'since' => [] === $times ? null : gmdate( 'c', min( $times ) ) ];
        }
        return $items;
    }

    /** For the data register: takes this person's access and notes away in every group that holds them, even where membership is gone. */
    public static function erase_for_user( int $user_id ): void {
        if ( $user_id <= 0 ) return;
        foreach ( self::groups_holding( $user_id ) as $group_id ) {
            self::queue( self::ERASE_HOOK, [ $group_id, $user_id, 0 ], 0 );
        }
    }

    /**
     * An administrator asks Google again for a member whose grant or removal was refused. False when nothing waits for
     * that member in the group.
     */
    public static function retry_for_user( int $group_id, int $user_id ): bool {
        $problems = self::problems( $group_id );
        if ( $group_id <= 0 || ! isset( $problems[ $user_id ] ) ) return false;
        unset( $problems[ $user_id ] );
        groups_update_groupmeta( $group_id, self::PROBLEMS_META, $problems );
        self::queue( self::JOB_HOOK, [ $group_id, 0 ], 0 );
        return true;
    }

    /**
     * One pass over a group's folders. Returns 'done', 'more' (paced, another pass is queued), 'retry' (Google did not
     * answer; a later attempt is queued) or 'failed' (waits for an administrator or a membership change).
     */
    public function reconcile( int $group_id, int $attempt = 0 ): string {
        if ( $group_id <= 0 ) return 'done';
        $kept = self::kept_access( $group_id );
        if ( null !== $kept ) {
            // The record of a deleted group is used only once the group is really gone. A group that still exists was not
            // deleted: nothing is removed, the record goes, and the normal pass runs.
            $exists = self::group_exists( $group_id );
            if ( null === $exists ) {
                // The database did not answer. Nobody loses access on a guess: the record stays and the pass comes back.
                if ( $attempt + 1 >= self::MAX_ATTEMPTS ) return 'done';
                self::queue( self::JOB_HOOK, [ $group_id, $attempt + 1 ], MINUTE_IN_SECONDS * ( 2 ** $attempt ) );
                return 'retry';
            }
            if ( ! $exists ) return $this->finish_deleted_group( $group_id, $attempt, $kept['record'] );
            self::save_kept( $group_id, [] );
        }

        $roots = $this->drive->group_root_ids( $group_id );
        $recorded = self::recorded( $group_id );
        $mode = IARF_Group_Documents_Access::for_group( $group_id );
        $members = $this->member_addresses( $group_id );
        // Without recorded access, only a members-only group has anything for Google to do.
        if ( empty( $recorded ) && ( empty( $roots ) || IARF_Group_Documents_Access::MEMBERS !== $mode ) ) {
            self::prune_problems( $group_id, $members, $recorded );
            return 'done';
        }
        if ( ! $this->drive->is_active() ) {
            self::problem( $group_id, 'drive', 'drive_unavailable' );
            return 'failed';
        }

        $budget = self::CALLS_PER_RUN;
        $removal_refused = false;
        $folders = array_values( array_unique( array_merge( $roots, array_keys( $recorded ) ) ) );

        foreach ( $folders as $folder ) {
            $configured = in_array( $folder, $roots, true );
            $current = $recorded[ $folder ] ?? [];

            // Removals come first: access that should no longer exist is the urgent part.
            foreach ( $current as $user_id => $entry ) {
                $user_id = (int) $user_id;
                $member = $members[ $user_id ] ?? null;
                if ( $configured && $member && '' !== $member['email'] && 0 === strcasecmp( $member['email'], (string) $entry['email'] ) ) continue;
                if ( $budget <= 0 ) return $this->paced( $group_id );
                $budget--;
                $revoked = $this->drive->revoke_folder_access( (string) $folder, (string) $entry['permission'] );
                if ( is_wp_error( $revoked ) && 'absent' !== (string) ( $revoked->get_error_data()['kind'] ?? '' ) ) {
                    if ( 'refused' !== (string) ( $revoked->get_error_data()['kind'] ?? '' ) ) return $this->after_drive_error( $group_id, $attempt, $revoked );
                    // Google refused this removal. With the account gone there is no one left to ask, so the record goes;
                    // otherwise the person is named, the record stays, and the rest goes on.
                    if ( ! get_userdata( $user_id ) ) {
                        self::log_dropped( $group_id, $user_id, 'Google refused the removal and the account no longer exists' );
                        unset( $current[ $user_id ] );
                        self::record( $group_id, $folder, $current );
                        continue;
                    }
                    $removal_refused = true;
                    self::problem( $group_id, $user_id, 'removal_refused' );
                    continue;
                }
                unset( $current[ $user_id ] );
                self::record( $group_id, $folder, $current );
            }

            // Members get access only where the group is open to its members, on the configured folders. Links never need it.
            if ( ! $configured || IARF_Group_Documents_Access::MEMBERS !== $mode ) continue;
            $problems = self::problems( $group_id );
            $wanted = [];
            foreach ( $members as $user_id => $member ) {
                $user_id = (int) $user_id;
                if ( '' === $member['email'] || isset( $current[ $user_id ] ) ) continue;
                // An address Google refused is not asked again until it changes, a week has passed, or an administrator asks.
                if ( self::refused_recently( $problems[ $user_id ] ?? null, $member['email'] ) ) continue;
                $wanted[ $user_id ] = $member['email'];
            }
            if ( [] === $wanted ) continue;
            if ( $budget <= 0 ) return $this->paced( $group_id );
            $budget--;
            $existing = $this->drive->folder_access_emails( (string) $folder );
            if ( is_wp_error( $existing ) ) {
                if ( 'retry' === (string) ( $existing->get_error_data()['kind'] ?? '' ) ) return $this->after_drive_error( $group_id, $attempt, $existing );
                self::problem( $group_id, 'drive', 'folder_unavailable' );
                return 'failed';
            }
            foreach ( $wanted as $user_id => $email ) {
                // Access given by hand, the folder's owner included, stays as it is: nothing is recorded for it.
                if ( isset( $existing[ strtolower( $email ) ] ) ) {
                    self::clear_problem( $group_id, $user_id );
                    continue;
                }
                if ( $budget <= 0 ) return $this->paced( $group_id );
                $budget--;
                $granted = $this->drive->grant_folder_reader( (string) $folder, $email );
                if ( is_wp_error( $granted ) ) {
                    $kind = (string) ( $granted->get_error_data()['kind'] ?? 'failed' );
                    if ( 'refused' === $kind ) {
                        self::problem( $group_id, $user_id, 'refused', [ 'email' => $email ] );
                        continue;
                    }
                    if ( 'retry' === $kind ) return $this->after_drive_error( $group_id, $attempt, $granted );
                    self::problem( $group_id, 'drive', 'folder_unavailable' );
                    return 'failed';
                }
                if ( '' === (string) $granted ) {
                    self::problem( $group_id, 'drive', 'folder_unavailable' );
                    return 'failed';
                }
                $current[ $user_id ] = [ 'email' => $email, 'permission' => (string) $granted, 'at' => time() ];
                self::record( $group_id, $folder, $current );
                self::clear_problem( $group_id, $user_id );
            }
        }
        self::clear_problem( $group_id, 'drive' );
        self::prune_problems( $group_id, $members, self::recorded( $group_id ) );
        return $removal_refused ? 'failed' : 'done';
    }

    /**
     * Takes one person's recorded access away in one group. The record and the note go whatever Google answers, except a
     * failure worth another attempt, so an erased person is not kept in the record after the attempt.
     */
    public function erase_user_in_group( int $group_id, int $user_id, int $attempt = 0 ): string {
        $kept = self::kept_access( $group_id );
        $record = null !== $kept ? $kept['record'] : self::recorded( $group_id );
        $retry = false;
        foreach ( $record as $folder => $current ) {
            if ( ! isset( $current[ $user_id ] ) ) continue;
            $revoked = $this->drive->revoke_folder_access( (string) $folder, (string) $current[ $user_id ]['permission'] );
            if ( is_wp_error( $revoked ) && 'absent' !== (string) ( $revoked->get_error_data()['kind'] ?? '' ) ) {
                $kind = (string) ( $revoked->get_error_data()['kind'] ?? '' );
                if ( 'refused' !== $kind && $attempt + 1 < self::MAX_ATTEMPTS ) {
                    $retry = true;
                    continue;
                }
                self::log_dropped( $group_id, $user_id, 'refused' === $kind ? 'Google refused the removal' : 'Google did not finish the removal' );
            }
            unset( $record[ $folder ][ $user_id ] );
            if ( [] === $record[ $folder ] ) unset( $record[ $folder ] );
        }
        if ( null !== $kept ) {
            self::save_kept( $group_id, $record );
        } else {
            groups_update_groupmeta( $group_id, self::SHARED_META, $record );
            if ( ! $retry ) self::clear_problem( $group_id, $user_id );
        }
        if ( $retry ) {
            self::queue( self::ERASE_HOOK, [ $group_id, $user_id, $attempt + 1 ], MINUTE_IN_SECONDS * ( 2 ** $attempt ) );
            return 'retry';
        }
        return 'done';
    }

    /**
     * Confirmed, unbanned members by user ID, with the address to share with. A member with no usable address has an empty
     * address: nothing is shared with them, and the administrators are told by name.
     */
    protected function member_addresses( int $group_id ): array {
        global $wpdb;
        $bp = buddypress();
        $user_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$bp->groups->table_name_members} WHERE group_id = %d AND is_confirmed = 1 AND is_banned = 0",
            $group_id
        ) );
        $members = [];
        foreach ( (array) $user_ids as $user_id ) {
            $user_id = (int) $user_id;
            if ( $user_id <= 0 ) continue;
            $user = get_userdata( $user_id );
            $email = $user ? sanitize_email( (string) $user->user_email ) : '';
            if ( '' === $email || ! is_email( $email ) ) {
                $email = '';
                self::problem( $group_id, $user_id, 'no_address' );
            }
            $members[ $user_id ] = [ 'email' => $email ];
        }
        return $members;
    }

    /** A deleted group has no page on which to show its problems, so its record holds only the access still to take away. */
    private function finish_deleted_group( int $group_id, int $attempt, array $record ): string {
        $budget = self::CALLS_PER_RUN;
        foreach ( $record as $folder => $current ) {
            foreach ( $current as $user_id => $entry ) {
                if ( $budget <= 0 ) return $this->paced( $group_id );
                $budget--;
                $revoked = $this->drive->revoke_folder_access( (string) $folder, (string) $entry['permission'] );
                if ( is_wp_error( $revoked ) && 'absent' !== (string) ( $revoked->get_error_data()['kind'] ?? '' ) ) {
                    $kind = (string) ( $revoked->get_error_data()['kind'] ?? '' );
                    if ( 'refused' !== $kind && $attempt + 1 < self::MAX_ATTEMPTS ) {
                        self::queue( self::JOB_HOOK, [ $group_id, $attempt + 1 ], MINUTE_IN_SECONDS * ( 2 ** $attempt ) );
                        return 'retry';
                    }
                    self::log_dropped( $group_id, (int) $user_id, 'refused' === $kind ? 'Google refused the removal of a deleted group' : 'Google did not finish the removal of a deleted group' );
                }
                unset( $record[ $folder ][ $user_id ] );
                if ( [] === $record[ $folder ] ) unset( $record[ $folder ] );
                self::save_kept( $group_id, $record );
            }
        }
        self::save_kept( $group_id, [] );
        return 'done';
    }

    private function paced( int $group_id ): string {
        self::queue( self::JOB_HOOK, [ $group_id, 0 ], MINUTE_IN_SECONDS );
        return 'more';
    }

    private function after_drive_error( int $group_id, int $attempt, WP_Error $error ): string {
        if ( $attempt + 1 < self::MAX_ATTEMPTS ) {
            self::queue( self::JOB_HOOK, [ $group_id, $attempt + 1 ], MINUTE_IN_SECONDS * ( 2 ** $attempt ) );
            return 'retry';
        }
        self::problem( $group_id, 'drive', 'drive_unavailable' );
        return 'failed';
    }

    /** @return array<string,array<int,array{email:string,permission:string,at?:int}>> */
    private static function recorded( int $group_id ): array {
        $stored = groups_get_groupmeta( $group_id, self::SHARED_META, true );
        if ( is_string( $stored ) ) $stored = maybe_unserialize( $stored );
        return is_array( $stored ) ? $stored : [];
    }

    private static function record( int $group_id, string $folder, array $current ): void {
        $all = self::recorded( $group_id );
        if ( [] === $current ) {
            unset( $all[ $folder ] );
        } else {
            $all[ $folder ] = $current;
        }
        groups_update_groupmeta( $group_id, self::SHARED_META, $all );
    }

    private static function problems( int $group_id ): array {
        $stored = groups_get_groupmeta( $group_id, self::PROBLEMS_META, true );
        if ( is_string( $stored ) ) $stored = maybe_unserialize( $stored );
        return is_array( $stored ) ? $stored : [];
    }

    private static function problem( int $group_id, $key, string $reason, array $details = [] ): void {
        $all = self::problems( $group_id );
        $all[ $key ] = array_merge( $details, [ 'reason' => $reason, 'at' => time() ] );
        groups_update_groupmeta( $group_id, self::PROBLEMS_META, $all );
    }

    private static function clear_problem( int $group_id, $key ): void {
        $all = self::problems( $group_id );
        if ( ! array_key_exists( $key, $all ) ) return;
        unset( $all[ $key ] );
        groups_update_groupmeta( $group_id, self::PROBLEMS_META, $all );
    }

    /**
     * Keeps the notes that still matter. A person who is no longer a member has no note about a grant or an address, but
     * a removal Google refused stays noted while the record still holds that person's access.
     */
    private static function prune_problems( int $group_id, array $members, array $recorded ): void {
        $all = self::problems( $group_id );
        $kept = [];
        foreach ( $all as $key => $problem ) {
            if ( ! is_int( $key ) ) {
                $kept[ $key ] = $problem;
                continue;
            }
            $waiting = 'removal_refused' === ( $problem['reason'] ?? '' ) ? self::has_user_record( $recorded, $key ) : isset( $members[ $key ] );
            if ( $waiting ) $kept[ $key ] = $problem;
        }
        if ( count( $kept ) !== count( $all ) ) groups_update_groupmeta( $group_id, self::PROBLEMS_META, $kept );
    }

    /** Whether a refusal of this exact address is still inside its week. */
    private static function refused_recently( $problem, string $email ): bool {
        if ( ! is_array( $problem ) || 'refused' !== ( $problem['reason'] ?? '' ) ) return false;
        if ( 0 !== strcasecmp( (string) ( $problem['email'] ?? '' ), $email ) ) return false;
        return time() - (int) ( $problem['at'] ?? 0 ) < self::REFUSAL_SECONDS;
    }

    private static function has_user_record( array $record, int $user_id ): bool {
        foreach ( $record as $entries ) {
            if ( is_array( $entries ) && isset( $entries[ $user_id ] ) ) return true;
        }
        return false;
    }

    private static function kept_all(): array {
        $value = get_option( self::KEPT_OPTION, [] );
        return is_array( $value ) ? $value : [];
    }

    private static function kept_access( int $group_id ): ?array {
        $all = self::kept_all();
        return isset( $all[ $group_id ] ) && is_array( $all[ $group_id ] ) ? $all[ $group_id ] : null;
    }

    /** Whether the group is there; null when the database could not say. */
    private static function group_exists( int $group_id ): ?bool {
        global $wpdb;
        $bp = buddypress();
        $found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$bp->groups->table_name} WHERE id = %d", $group_id ) );
        if ( null === $found && '' !== (string) ( $wpdb->last_error ?? '' ) ) return null;
        return null !== $found;
    }

    private static function save_kept( int $group_id, array $record ): void {
        $all = self::kept_all();
        if ( [] === $record ) {
            unset( $all[ $group_id ] );
        } else {
            $all[ $group_id ] = [ 'record' => $record, 'at' => (int) ( $all[ $group_id ]['at'] ?? time() ) ];
        }
        update_option( self::KEPT_OPTION, $all, false );
    }

    /** Groups that hold this person's recorded access or a note: live groups, and deleted groups whose record is still kept. */
    private static function groups_holding( int $user_id ): array {
        global $wpdb;
        $bp = buddypress();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT group_id, meta_key, meta_value FROM {$bp->groups->table_name_groupmeta} WHERE meta_key IN (%s, %s)",
            self::SHARED_META,
            self::PROBLEMS_META
        ) );
        $groups = [];
        foreach ( (array) $rows as $row ) {
            $value = maybe_unserialize( $row->meta_value );
            if ( ! is_array( $value ) ) continue;
            $holds = self::PROBLEMS_META === $row->meta_key ? isset( $value[ $user_id ] ) : self::has_user_record( $value, $user_id );
            if ( $holds ) $groups[] = (int) $row->group_id;
        }
        foreach ( self::kept_all() as $group_id => $kept ) {
            if ( is_array( $kept ) && self::has_user_record( (array) ( $kept['record'] ?? [] ), $user_id ) ) $groups[] = (int) $group_id;
        }
        return array_values( array_unique( $groups ) );
    }

    /** The times a grant or a note was made for this person in one group, where they are known. */
    private static function times_for_user( int $group_id, int $user_id ): array {
        $sources = [ self::recorded( $group_id ) ];
        $kept = self::kept_access( $group_id );
        if ( null !== $kept ) $sources[] = (array) $kept['record'];
        $times = [];
        foreach ( $sources as $record ) {
            foreach ( $record as $entries ) {
                if ( is_array( $entries ) && isset( $entries[ $user_id ]['at'] ) ) $times[] = (int) $entries[ $user_id ]['at'];
            }
        }
        $note = self::problems( $group_id )[ $user_id ] ?? null;
        if ( is_array( $note ) && isset( $note['at'] ) ) $times[] = (int) $note['at'];
        return $times;
    }

    /** Written to the server log without any address: the group, the person and the reason. */
    private static function log_dropped( int $group_id, int $user_id, string $reason ): void {
        error_log( sprintf( 'iarf-network: Group Documents: the access of user %d in group %d was dropped from the record: %s.', $user_id, $group_id, $reason ) );
    }
}
