<?php

declare(strict_types=1);

// The erasure of a member's name, BuddyPress group memberships, activity, chat attachments and keys, private files,
// attachment names and learning records, over SQLite. The tables hold only the columns those rules read.

const ABSPATH = __DIR__;
const ARRAY_A = 'ARRAY_A';
const DAY_IN_SECONDS = 86400;

$GLOBALS['erasure_checks']           = 0;
$GLOBALS['erasure_transients']       = [];
$GLOBALS['erasure_filter_values']    = [];
$GLOBALS['erasure_hooks']            = [];
$GLOBALS['erasure_cache_deleted']    = [];
$GLOBALS['erasure_incrementor_calls'] = 0;
$GLOBALS['erasure_delete_calls']     = [];
$GLOBALS['erasure_deleted_activities'] = [];
$GLOBALS['erasure_saved_activities'] = [];
$GLOBALS['erasure_update_columns']   = [];
$GLOBALS['erasure_fail_sql']         = '';
$GLOBALS['erasure_like_queries']     = 0;
$GLOBALS['mention_hook_calls']       = 0;

function erasure_assert( bool $condition, string $message ): void {
    $GLOBALS['erasure_checks']++;
    if ( ! $condition ) {
        fwrite( STDERR, "Personal data erasure check failed: {$message}\n" );
        exit( 1 );
    }
}

function iarf_network_name(): string {
    return 'IARF Network';
}

function __( string $text, string $domain = '' ): string {
    return $text;
}

function _n( string $single, string $plural, int $number, string $domain = '' ): string {
    return 1 === $number ? $single : $plural;
}

function wp_json_encode( $value ): string {
    return (string) json_encode( $value );
}

function home_url( string $path = '' ): string {
    return 'https://example.test' . $path;
}

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '' ) {}
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function get_user_by( string $field, $value ) {
    // The e-mail lookup is recorded, so a test can see whether a real eraser searched for the member; it can also be made to fail.
    if ( 'email' === $field ) {
        $GLOBALS['erasure_email_lookups'][] = (string) $value;
        if ( ! empty( $GLOBALS['erasure_email_lookup_fails'] ) ) throw new RuntimeException( 'The member could not be read.' );
        return false;
    }
    return 'id' === $field ? ( $GLOBALS['erasure_accounts'][ (int) $value ] ?? false ) : false;
}

function get_user_meta( int $user_id, string $key = '', bool $single = false ) {
    $statement = $GLOBALS['erasure_pdo']->prepare( 'SELECT meta_value FROM wp_usermeta WHERE user_id = ? AND meta_key = ?' );
    $statement->execute( [ $user_id, $key ] );
    $value = $statement->fetchColumn();
    // BuddyPress answers last_activity from its own activity table, so a read can give a value where the usermeta table has no row.
    if ( false === $value && 'last_activity' === $key && ! empty( $GLOBALS['erasure_buddypress_answers_last_activity'] ) ) return '2026-12-24 08:00:00';
    return false === $value ? '' : $value;
}

function update_user_meta( int $user_id, string $key, $value ): bool {
    $statement = $GLOBALS['erasure_pdo']->prepare( 'INSERT OR REPLACE INTO wp_usermeta (user_id, meta_key, meta_value) VALUES (?, ?, ?)' );
    return $statement->execute( [ $user_id, $key, (string) $value ] );
}

function delete_user_meta( int $user_id, string $key ): bool {
    $statement = $GLOBALS['erasure_pdo']->prepare( 'DELETE FROM wp_usermeta WHERE user_id = ? AND meta_key = ?' );
    $statement->execute( [ $user_id, $key ] );
    return $statement->rowCount() > 0;
}

// As the profile eraser calls it: the account's fields change, and the name parts go when empty.
function wp_update_user( array $data ) {
    $id = (int) $data['ID'];
    if ( isset( $GLOBALS['erasure_accounts'][ $id ] ) ) {
        $GLOBALS['erasure_accounts'][ $id ]->display_name  = (string) $data['display_name'];
        $GLOBALS['erasure_accounts'][ $id ]->user_nicename = (string) $data['user_nicename'];
    }
    foreach ( [ 'first_name', 'last_name', 'nickname' ] as $key ) {
        if ( '' === ( $data[ $key ] ?? '' ) ) delete_user_meta( $id, $key );
        else update_user_meta( $id, $key, (string) $data[ $key ] );
    }
    return $id;
}

// The options, transients and hooks the erasure reads or runs. Transients and options live in memory here.
function get_transient( string $key ) {
    return $GLOBALS['erasure_transients'][ $key ] ?? false;
}

function set_transient( string $key, $value, int $expiration = 0 ): bool {
    $GLOBALS['erasure_transients'][ $key ] = $value;
    return true;
}

function delete_transient( string $key ): bool {
    unset( $GLOBALS['erasure_transients'][ $key ] );
    return true;
}

function apply_filters( string $hook, $value, ...$args ) {
    return array_key_exists( $hook, $GLOBALS['erasure_filter_values'] ) ? $GLOBALS['erasure_filter_values'][ $hook ] : $value;
}

function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    $GLOBALS['erasure_hooks'][ $hook ][] = [ 'callback' => $callback, 'priority' => $priority, 'args' => $accepted_args ];
    return true;
}

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    return true;
}

function do_action( string $hook, ...$args ): void {
    foreach ( $GLOBALS['erasure_hooks'][ $hook ] ?? [] as $hook_entry ) {
        $hook_entry['callback']( ...$args );
    }
}

function wp_cache_delete( $key, string $group = '' ): bool {
    $GLOBALS['erasure_cache_deleted'][] = [ $key, $group ];
    return true;
}

function clean_post_cache( $post_id ): void {
    $GLOBALS['erasure_cleaned_posts'][] = (int) $post_id;
}

function bp_activity_reset_cache_incrementor(): void {
    $GLOBALS['erasure_incrementor_calls']++;
}

/** BuddyPress's group membership delete: the row goes, and the answer is whether a row went, as BuddyPress gives it. */
final class BP_Groups_Member {
    /** @var array<int, array{int, int}> */
    public static array $calls = [];
    public static bool $fail = false;
    public static bool $gone_first = false;

    public static function delete( $user_id, $group_id ) {
        self::$calls[] = [ (int) $user_id, (int) $group_id ];
        if ( self::$fail ) return false;
        $statement = $GLOBALS['erasure_pdo']->prepare( 'DELETE FROM wp_bp_groups_members WHERE user_id = ? AND group_id = ?' );
        $statement->execute( [ (int) $user_id, (int) $group_id ] );
        // Another request ended the membership first: the row is gone by now, and BuddyPress answers false.
        if ( self::$gone_first ) return false;
        return $statement->rowCount() > 0;
    }
}

/** BuddyPress's activity object. A save runs the hooks BuddyPress and the Network run after a save, which mail and schedule mentions. */
class BP_Activity_Activity {
    public int $id = 0;
    public string $action = '';
    public string $primary_link = '';

    public function __construct( int $id = 0 ) {
        $statement = $GLOBALS['erasure_pdo']->prepare( 'SELECT id, action, primary_link FROM wp_bp_activity WHERE id = ?' );
        $statement->execute( [ $id ] );
        $row = $statement->fetch( PDO::FETCH_ASSOC );
        if ( is_array( $row ) ) {
            $this->id           = (int) $row['id'];
            $this->action       = (string) $row['action'];
            $this->primary_link = (string) $row['primary_link'];
        }
    }

    /** @return int|false */
    public function save() {
        $GLOBALS['erasure_saved_activities'][] = $this->id;
        do_action( 'bp_activity_after_save', $this );
        $statement = $GLOBALS['erasure_pdo']->prepare( 'UPDATE wp_bp_activity SET action = ?, primary_link = ? WHERE id = ?' );
        $statement->execute( [ $this->action, $this->primary_link, $this->id ] );
        return $this->id;
    }
}

/**
 * BuddyPress's delete of one activity item by its id: the item goes with the replies under it. BuddyPress takes one id per call,
 * so a list would delete its first id only; a list is recorded here and deletes nothing.
 */
function bp_activity_delete_by_activity_id( $activity_id ): bool {
    $GLOBALS['erasure_delete_calls'][] = $activity_id;
    if ( ! is_int( $activity_id ) ) return false;
    $statement = $GLOBALS['erasure_pdo']->prepare( "DELETE FROM wp_bp_activity WHERE id = ? OR (type = 'activity_comment' AND item_id = ?)" );
    $statement->execute( [ $activity_id, $activity_id ] );
    $GLOBALS['erasure_deleted_activities'][] = $activity_id;
    return $statement->rowCount() > 0;
}

/** The WordPress database for the statements these rules run. LIMIT on DELETE and UPDATE is applied by rowid. */
final class Erasure_Test_Database {
    public string $prefix     = 'wp_';
    public string $posts      = 'wp_posts';
    public string $postmeta   = 'wp_postmeta';
    public string $comments   = 'wp_comments';
    public string $usermeta   = 'wp_usermeta';
    public string $last_error = '';
    public bool $error_suppression = false;
    /** The MySQL error code of the last failed statement that the probe reads back with SHOW ERRORS. */
    public ?int $diagnostic_code = null;
    private bool $explicit_transaction = false;
    /** @var string[] Savepoints inside an explicit transaction; MySQL drops a savepoint in autocommit at once. */
    private array $savepoints = [];

    public function __construct( private PDO $pdo ) {}

    public function prepare( string $query, ...$args ): string {
        $index = 0;
        return (string) preg_replace_callback( '/%([dsi])/', function ( array $m ) use ( &$index, $args ): string {
            $value = $args[ $index++ ] ?? null;
            if ( 'i' === $m[1] ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
            return 'd' === $m[1] ? (string) (int) $value : $this->pdo->quote( (string) $value );
        }, $query );
    }

    public function esc_like( string $text ): string {
        return $text;
    }

    public function suppress_errors( $suppress = true ): bool {
        $previous = $this->error_suppression;
        $this->error_suppression = (bool) $suppress;
        return $previous;
    }

    public function get_results( string $sql, $output = null ) {
        $statement = $this->run( $sql );
        return $statement ? $statement->fetchAll( ARRAY_A === $output ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ ) : null;
    }

    public function get_var( string $sql ) {
        $statement = $this->run( $sql );
        $value = $statement ? $statement->fetchColumn( 0 ) : null;
        return false === $value ? null : $value;
    }

    public function get_col( string $sql ): array {
        $statement = $this->run( $sql );
        return $statement ? $statement->fetchAll( PDO::FETCH_COLUMN, 0 ) : [];
    }

    public function get_row( string $sql, $output = null ) {
        $statement = $this->run( $sql );
        $row = $statement ? $statement->fetch( ARRAY_A === $output ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ ) : false;
        return false === $row ? null : $row;
    }

    /** Statements named by $GLOBALS['erasure_fail_sql'] fail, as a refused write does. */
    public function query( string $sql ) {
        $this->diagnostic_code = null;
        $fail = (string) $GLOBALS['erasure_fail_sql'];
        if ( '' !== $fail && str_contains( $sql, $fail ) ) {
            $this->last_error = 'forced failure';
            return false;
        }
        if ( 'START TRANSACTION' === $sql ) {
            $this->pdo->beginTransaction();
            $this->explicit_transaction = true;
            return 0;
        }
        if ( 'COMMIT AND NO CHAIN NO RELEASE' === $sql ) {
            $this->pdo->commit();
            $this->explicit_transaction = false;
            $this->savepoints = [];
            return 0;
        }
        if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $sql ) {
            $this->pdo->rollBack();
            $this->explicit_transaction = false;
            $this->savepoints = [];
            return 0;
        }
        if ( preg_match( '/^SAVEPOINT `?(\w+)`?$/', $sql, $m ) ) {
            if ( $this->explicit_transaction ) $this->savepoints[] = $m[1];
            return 0;
        }
        if ( preg_match( '/^RELEASE SAVEPOINT `?(\w+)`?$/', $sql, $m ) ) {
            if ( ! $this->explicit_transaction || ! in_array( $m[1], $this->savepoints, true ) ) {
                $this->last_error = 'SAVEPOINT does not exist.';
                $this->diagnostic_code = 1305;
                return false;
            }
            return 0;
        }
        $statement = $this->run( $sql );
        return $statement ? $statement->rowCount() : false;
    }

    /** @param array<string, mixed> $data @param array<string, mixed> $where */
    public function update( string $table, array $data, array $where ) {
        $GLOBALS['erasure_update_columns'][] = array_keys( $data );
        $set = [];
        foreach ( $data as $column => $value ) $set[] = $column . ' = ' . $this->pdo->quote( (string) $value );
        $conditions = [];
        foreach ( $where as $column => $value ) $conditions[] = $column . ' = ' . ( is_int( $value ) ? $value : $this->pdo->quote( (string) $value ) );
        return $this->query( "UPDATE {$table} SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $conditions ) );
    }

    private function run( string $sql ): ?PDOStatement {
        $this->last_error = '';
        if ( str_contains( $sql, ' LIKE ' ) && ! str_starts_with( $sql, 'SHOW TABLES' ) ) $GLOBALS['erasure_like_queries']++;
        // The idle-connection probe of the transaction control: autocommit is on, and the last diagnostic is read back.
        if ( str_contains( $sql, ' LIKE BINARY ' ) ) $GLOBALS['erasure_binary_like'] = true;
        $sql = str_replace( ' LIKE BINARY ', ' LIKE ', $sql );
        if ( 'SELECT @@session.autocommit' === $sql ) return $this->pdo->query( 'SELECT 1' );
        if ( 'SHOW ERRORS LIMIT 1' === $sql ) return $this->pdo->query( 'SELECT ' . (int) ( $this->diagnostic_code ?? 0 ) . " AS Code, 'Error' AS Level, 'diagnostic' AS Message" );
        if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", $sql, $m ) ) {
            $statement = $this->pdo->prepare( "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?" );
            $statement->execute( [ $m[1] ] );
            return $statement;
        }
        if ( preg_match( '/^(DELETE FROM|UPDATE)\s+(\S+)\s+((?:SET\s.+?\s)?)WHERE\s+(.+)\s+LIMIT\s+(\d+)$/s', $sql, $m ) ) {
            $sql = "{$m[1]} {$m[2]} {$m[3]}WHERE rowid IN (SELECT rowid FROM {$m[2]} WHERE {$m[4]} LIMIT {$m[5]})";
        }
        try {
            return $this->pdo->query( $sql ) ?: null;
        } catch ( PDOException $error ) {
            $this->last_error = $error->getMessage();
            return null;
        }
    }
}

/** The media registry as the private file eraser reads it: the objects and their references. */
final class IARF_Media_Registry {
    /** The request cache has nothing to release in this test. */
    public static function release_request_cache_for_object( int $object_id ): void {
        unset( $object_id );
    }

    public static function get_object( $object_id ) {
        $statement = $GLOBALS['erasure_pdo']->prepare( 'SELECT * FROM wp_iarf_media_objects WHERE id = ?' );
        $statement->execute( [ (int) $object_id ] );
        return $statement->fetch( PDO::FETCH_ASSOC ) ?: null;
    }

    public static function get_references( $object_id ) {
        $statement = $GLOBALS['erasure_pdo']->prepare( 'SELECT * FROM wp_iarf_media_references WHERE object_id = ?' );
        $statement->execute( [ (int) $object_id ] );
        return $statement->fetchAll( PDO::FETCH_ASSOC );
    }

    /** Counts the policy changes; the access generation is not part of these tests. */
    public static function bump_policy_generation( int $object_id ): int {
        $GLOBALS['erasure_policy_bumps'][] = $object_id;
        return 1;
    }

    public static function get_object_by_attachment_id( int $attachment_id ): ?array {
        $statement = $GLOBALS['erasure_pdo']->prepare( 'SELECT * FROM wp_iarf_media_objects WHERE legacy_attachment_id = ?' );
        $statement->execute( [ $attachment_id ] );
        return $statement->fetch( PDO::FETCH_ASSOC ) ?: null;
    }

    /** @param array<string, mixed> $fields @return array<string, mixed>|false The row after the update. */
    public static function update_object( int $object_id, array $fields ) {
        $columns = [];
        $values  = [];
        foreach ( $fields as $column => $value ) {
            $columns[] = $column . ' = ?';
            $values[]  = is_array( $value ) ? json_encode( $value ) : $value;
        }
        $values[]  = $object_id;
        $statement = $GLOBALS['erasure_pdo']->prepare( 'UPDATE wp_iarf_media_objects SET ' . implode( ', ', $columns ) . ' WHERE id = ?' );
        $statement->execute( $values );
        return self::get_object( $object_id ) ?? false;
    }
}

/** Records the files the erasure removes; the storage behind them is not part of these tests. */
final class IARF_Media_Object_Removal {
    public static array $removed = [];

    public static function remove( int $object_id ): bool {
        self::$removed[] = $object_id;
        return true;
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/privacy/class-personal-data-support.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/privacy/class-personal-data-register.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/moderation/class-report-store.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/moderation/class-report-privacy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-meeting-notices.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/privacy/class-social-privacy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/privacy/class-profile-privacy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/privacy/class-media-privacy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/privacy/class-personal-data-lifecycle.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/privacy/class-privacy-adapters.php';

// The Calendar rows are not part of this erasure, so the Events repository answers as it does when absent, and the event
// texts are read from the fixture table.
final class IARF_Events_Repository {
    public static function media_text_sources(): array {
        return [
            [ 'wp_iarf_cal_events', [ 'id' => '%d' ], 'description', null ],
            [ 'wp_iarf_cal_events', [ 'id' => '%d' ], 'image_url', null ],
        ];
    }

    public static function personal_data_rows( $user_id, $email, $limit, $offset ): array {
        return [];
    }

    public static function erase_personal_data( $user_id, $email ): array {
        return [ 'removed' => false, 'retained' => false ];
    }
}

// Stand-ins for classes that the privacy chain does not load. The identity class is checked through its call; the cover, avatar and
// group contacts services have their own tests, and this member has no cover, avatar copy or group contact to clear.
final class IARF_User_Avatar_Media_Service {
    /** @return array{0:bool, 1:bool} Removed, failed. */
    public static function erase_copies( int $user_id ): array {
        unset( $user_id );
        return [ false, false ];
    }
}

final class IARF_Group_Contacts_Lifecycle {
    public static function clear_member_references( int $user_id, bool $with_authorship ): int|false {
        unset( $user_id, $with_authorship );
        return 0;
    }
}

final class IARF_Profile_Cover_Picture_Service {
    /** @return array{0:bool, 1:bool} Removed, failed. */
    public static function erase_picture( int $owner_id ): array {
        unset( $owner_id );
        return [ false, false ];
    }
}

final class IARF_Identity_Privacy {
    /** @var int[] The owners whose sign-in identities were ended. */
    public static array $forgotten = [];
    public static bool $fail = false;

    public static function forget_user( int $owner ): true|WP_Error {
        self::$forgotten[] = $owner;
        return self::$fail ? new WP_Error( 'forget_failed', 'The identities could not be ended.' ) : true;
    }
}

function erasure_reset(): void {
    $pdo = $GLOBALS['erasure_pdo'];
    foreach ( [ 'wp_usermeta', 'wp_bp_groups_members', 'wp_bp_activity', 'wp_iarf_chat_messages', 'wp_iarf_chat_threads', 'wp_iarf_chat_participants', 'wp_iarf_media_references', 'wp_iarf_media_objects', 'wp_posts', 'wp_postmeta', 'wp_comments', 'wp_iarf_lms_certificate_awards', 'wp_iarf_lms_assessment_attempts', 'wp_iarf_lms_assessment_artifacts', 'wp_iarf_lms_page_translations', 'wp_iarf_cal_events', 'wp_bp_messages_messages' ] as $table ) {
        $pdo->exec( "DROP TABLE IF EXISTS {$table}" );
    }
    $pdo->exec( 'CREATE TABLE wp_usermeta (user_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT, PRIMARY KEY (user_id, meta_key))' );
    $pdo->exec( 'CREATE TABLE wp_bp_groups_members (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, is_admin INTEGER NOT NULL DEFAULT 0, is_mod INTEGER NOT NULL DEFAULT 0, is_confirmed INTEGER NOT NULL DEFAULT 1, inviter_id INTEGER NOT NULL DEFAULT 0, is_banned INTEGER NOT NULL DEFAULT 0)' );
    $pdo->exec( "CREATE TABLE wp_bp_activity (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, component TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT '', action TEXT NOT NULL DEFAULT '', content TEXT NOT NULL DEFAULT '', primary_link TEXT NOT NULL DEFAULT '', item_id INTEGER NOT NULL DEFAULT 0, secondary_item_id INTEGER NOT NULL DEFAULT 0)" );
    $pdo->exec( 'CREATE TABLE wp_iarf_chat_messages (id INTEGER PRIMARY KEY, thread_id INTEGER NOT NULL, sender_id INTEGER NOT NULL, content TEXT NOT NULL DEFAULT \'\', meta TEXT NULL, is_edited INTEGER NOT NULL DEFAULT 0)' );
    $pdo->exec( "CREATE TABLE wp_iarf_chat_threads (id INTEGER PRIMARY KEY, participant_key TEXT NULL DEFAULT NULL, last_sender_id INTEGER NOT NULL DEFAULT 0, last_message_preview TEXT NOT NULL DEFAULT '')" );
    $pdo->exec( 'CREATE TABLE wp_iarf_chat_participants (thread_id INTEGER NOT NULL, user_id INTEGER NOT NULL, is_deleted INTEGER NOT NULL DEFAULT 0, unread_count INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (thread_id, user_id))' );
    $pdo->exec( 'CREATE TABLE wp_iarf_cal_events (id INTEGER PRIMARY KEY, image_url TEXT NOT NULL DEFAULT \'\', description TEXT NOT NULL DEFAULT \'\')' );
    $pdo->exec( 'CREATE TABLE wp_bp_messages_messages (id INTEGER PRIMARY KEY, sender_id INTEGER NOT NULL DEFAULT 0, message TEXT NOT NULL DEFAULT \'\')' );
    $pdo->exec( "CREATE TABLE wp_iarf_lms_page_translations (page_id INTEGER NOT NULL, language_code TEXT NOT NULL, title TEXT NOT NULL DEFAULT '', body TEXT NOT NULL DEFAULT '', updated_by INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (page_id, language_code))" );
    $pdo->exec( 'CREATE TABLE wp_iarf_media_objects (id INTEGER PRIMARY KEY, created_at TEXT NOT NULL DEFAULT \'\', updated_at TEXT NOT NULL DEFAULT \'\', uuid TEXT NOT NULL DEFAULT \'\', owner_user_id INTEGER NOT NULL, kind TEXT NOT NULL, legacy_attachment_id INTEGER NOT NULL DEFAULT 0, storage_key TEXT NOT NULL DEFAULT \'\', original_name TEXT NOT NULL DEFAULT \'\', metadata TEXT NULL)' );
    $pdo->exec( 'CREATE TABLE wp_iarf_media_references (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL DEFAULT \'\', updated_at TEXT NOT NULL DEFAULT \'\', object_id INTEGER NOT NULL, reference_type TEXT NOT NULL, reference_id INTEGER NOT NULL, reference_sub_id INTEGER NULL, role TEXT NOT NULL, owner_user_id INTEGER NOT NULL)' );
    $pdo->exec( "CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_parent INTEGER NOT NULL DEFAULT 0, post_author INTEGER NOT NULL, post_type TEXT NOT NULL DEFAULT 'post', post_title TEXT NOT NULL DEFAULT '', post_name TEXT NOT NULL DEFAULT '', post_content TEXT NOT NULL DEFAULT '', guid TEXT NOT NULL DEFAULT '')" );
    $pdo->exec( 'CREATE TABLE wp_postmeta (post_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT)' );
    $pdo->exec( "CREATE TABLE wp_comments (comment_ID INTEGER PRIMARY KEY, comment_post_ID INTEGER NOT NULL DEFAULT 0, comment_content TEXT NOT NULL DEFAULT '', user_id INTEGER NOT NULL DEFAULT 0)" );
    $pdo->exec( 'CREATE TABLE wp_iarf_lms_certificate_awards (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, recipient_name_snapshot TEXT NOT NULL, revoked_by INTEGER NOT NULL DEFAULT 0)' );
    $pdo->exec( 'CREATE TABLE wp_iarf_lms_assessment_attempts (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, grader_user_id INTEGER NOT NULL DEFAULT 0, updated_at TEXT)' );
    $pdo->exec( 'CREATE TABLE wp_iarf_lms_assessment_artifacts (id INTEGER PRIMARY KEY, attempt_id INTEGER NOT NULL, media_object_id INTEGER NOT NULL)' );
    IARF_Media_Object_Removal::$removed = [];
    BP_Groups_Member::$calls            = [];
    BP_Groups_Member::$fail             = false;
    BP_Groups_Member::$gone_first       = false;
    $GLOBALS['erasure_transients']          = [];
    $GLOBALS['erasure_filter_values']       = [];
    $GLOBALS['erasure_cache_deleted']       = [];
    $GLOBALS['erasure_incrementor_calls']   = 0;
    $GLOBALS['erasure_delete_calls']        = [];
    $GLOBALS['erasure_deleted_activities']  = [];
    $GLOBALS['erasure_saved_activities']    = [];
    $GLOBALS['erasure_update_columns']      = [];
    $GLOBALS['erasure_fail_sql']            = '';
    $GLOBALS['erasure_like_queries']        = 0;
    $GLOBALS['mention_hook_calls']          = 0;
}

/** The media pass as the erasure runs it, with the time the call started. */
function remove_pass( int $user_id, bool $account = false ): array {
    return ( new ReflectionMethod( IARF_Media_Privacy::class, 'remove_unshown_member_files' ) )->invoke( null, $user_id, $account, microtime( true ) );
}

$pdo = new PDO( 'sqlite::memory:', null, null, [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
$GLOBALS['erasure_pdo']      = $pdo;
$GLOBALS['wpdb']             = new Erasure_Test_Database( $pdo );
$GLOBALS['erasure_accounts'] = [];

// Two stand-ins for what a saved activity runs: BuddyPress mails the people a post mentions, and the Network schedules a mention scan.
add_action( 'bp_activity_after_save', static function (): void { $GLOBALS['mention_hook_calls']++; } );
add_action( 'bp_activity_after_save', static function (): void { $GLOBALS['mention_hook_calls']++; } );

/* 1. The account name. */
erasure_reset();
$GLOBALS['erasure_accounts'][7] = (object) [ 'ID' => 7, 'display_name' => 'Ada Lovelace', 'user_nicename' => 'ada-lovelace' ];
update_user_meta( 7, 'first_name', 'Ada' );
update_user_meta( 7, 'last_name', 'Lovelace' );
update_user_meta( 7, 'nickname', 'Ada' );
$name = IARF_Profile_Privacy::erase_account_name( 7, 'member7@example.test', 1 );
erasure_assert( true === $name['items_removed'] && false === $name['items_retained'] && true === $name['done'], 'the account name erasure reports what it removed' );
erasure_assert( 'Former member' === $GLOBALS['erasure_accounts'][7]->display_name && 'former-member-7' === $GLOBALS['erasure_accounts'][7]->user_nicename, 'the display name becomes Former member and the login name is replaced' );
erasure_assert( '' === get_user_meta( 7, 'first_name', true ) && '' === get_user_meta( 7, 'last_name', true ) && 'Former member' === get_user_meta( 7, 'nickname', true ), 'the name parts are gone, and the nickname is the former-member name, not the login name' );
$again = IARF_Profile_Privacy::erase_account_name( 7, 'member7@example.test', 1 );
erasure_assert( false === $again['items_removed'] && false === $again['items_retained'], 'a second erasure of the name changes nothing' );
erasure_assert( [] === IARF_Profile_Privacy::erase_account_name( 0, '', 1 )['messages'], 'a missing id changes no account' );

/* 2. Group memberships end through BuddyPress, except where the member is the only admin of a group. */
erasure_reset();
$members = [ [ 10, 7, 1 ], [ 10, 8, 0 ], [ 11, 7, 1 ], [ 11, 8, 1 ], [ 12, 7, 0 ], [ 13, 8, 1 ] ];
$insert  = $pdo->prepare( 'INSERT INTO wp_bp_groups_members (group_id, user_id, is_admin) VALUES (?, ?, ?)' );
foreach ( $members as $row ) $insert->execute( $row );
$memberships = IARF_Social_Privacy::erase_group_memberships( 7, 'member7@example.test', 1 );
erasure_assert( true === $memberships['items_removed'] && true === $memberships['items_retained'] && false === ( $memberships['failed'] ?? false ) && [ 'The member is the only admin of 1 group, so that membership stays until another admin is appointed.' ] === $memberships['messages'], 'the result says which membership stays, and why' );
$left = $pdo->query( 'SELECT group_id, user_id FROM wp_bp_groups_members ORDER BY group_id, user_id' )->fetchAll( PDO::FETCH_NUM );
erasure_assert( [ [ 10, 7 ], [ 10, 8 ], [ 11, 8 ], [ 13, 8 ] ] === $left, 'the only admin keeps the membership, other memberships of the member end, and others are untouched: ' . wp_json_encode( $left ) );
$calls = BP_Groups_Member::$calls;
sort( $calls );
erasure_assert( [ [ 7, 11 ], [ 7, 12 ] ] === $calls, 'the memberships end through BuddyPress, one group at a time: ' . wp_json_encode( $calls ) );
$none = IARF_Social_Privacy::erase_group_memberships( 0, '', 1 );
erasure_assert( false === $none['items_removed'] && [] === $none['messages'] && 2 === count( BP_Groups_Member::$calls ), 'a missing id ends no membership' );

/* 2b. BuddyPress answers false when the membership ended a moment earlier: that is done. A row still there is a failure. */
erasure_reset();
$pdo->exec( 'INSERT INTO wp_bp_groups_members (group_id, user_id, is_admin) VALUES (14, 7, 0)' );
BP_Groups_Member::$gone_first = true;
$raced = IARF_Social_Privacy::erase_group_memberships( 7, '', 1 );
BP_Groups_Member::$gone_first = false;
erasure_assert( empty( $raced['failed'] ) && false === $raced['items_removed'] && [] === $raced['messages'], 'a membership that ended a moment earlier is not a failure' );

erasure_reset();
$pdo->exec( 'INSERT INTO wp_bp_groups_members (group_id, user_id, is_admin) VALUES (15, 7, 0)' );
BP_Groups_Member::$fail = true;
$stuck = IARF_Social_Privacy::erase_group_memberships( 7, '', 1 );
BP_Groups_Member::$fail = false;
erasure_assert( true === $stuck['failed'] && [ 'Group memberships could not be ended.' ] === $stuck['messages'], 'a membership that is still there after BuddyPress refused is a failure' );
erasure_assert( 1 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_bp_groups_members WHERE group_id = 15' )->fetchColumn(), 'the membership that could not be ended is still there, so the erasure can be run again' );

/* 3. The files sent in chats are detached from the member's messages. */
erasure_reset();
$pdo->exec( 'INSERT INTO wp_iarf_chat_messages (id, thread_id, sender_id) VALUES (1, 5, 7), (2, 5, 8)' );
$pdo->exec( "INSERT INTO wp_iarf_media_references (object_id, reference_type, reference_id, reference_sub_id, role, owner_user_id) VALUES (100, 'chat_thread', 5, 1, 'message_attachment', 7), (101, 'chat_thread', 5, 2, 'message_attachment', 8), (102, 'activity', 9, NULL, 'post', 7)" );
$chat = IARF_Personal_Data_Lifecycle::drop_chat_attachments( 7, '', 1 );
erasure_assert( true === $chat['items_removed'] && true === $chat['done'], 'the chat attachments of the member are detached' );
$kept_refs = $pdo->query( 'SELECT object_id FROM wp_iarf_media_references ORDER BY object_id' )->fetchAll( PDO::FETCH_COLUMN );
erasure_assert( [ 101, 102 ] === array_map( 'intval', $kept_refs ), 'a file another member sent, and a post, keep their references' );

/* 3b. A thread keeps the key of its participants. Leaving clears the key of each thread the member is in, while the membership
   rows still name the thread, and only where a key is set. The other participants keep their rows and their messages. */
erasure_reset();
$pdo->exec( "INSERT INTO wp_iarf_chat_threads (id, participant_key, last_sender_id) VALUES (5, 'key-5', 8), (6, NULL, 9)" );
$pdo->exec( 'INSERT INTO wp_iarf_chat_participants (thread_id, user_id, is_deleted, unread_count) VALUES (5, 7, 0, 0), (5, 8, 0, 1), (6, 7, 0, 0), (6, 9, 0, 0)' );
$pdo->exec( "INSERT INTO wp_iarf_chat_messages (id, thread_id, sender_id, content) VALUES (40, 5, 8, 'Hello Ada')" );
$chat_keys = IARF_Privacy_Adapters::chat_participation_erase( 7, '', 1 );
erasure_assert( true === $chat_keys['items_removed'] && empty( $chat_keys['failed'] ) && true === $chat_keys['done'], 'the chat participation erasure reports what it removed and finishes in one call' );
$keys_after = $pdo->query( 'SELECT id, participant_key FROM wp_iarf_chat_threads ORDER BY id' )->fetchAll( PDO::FETCH_NUM );
erasure_assert( [ [ 5, null ], [ 6, null ] ] === $keys_after, 'the key of the thread the member left goes, and a thread with no key is unchanged: ' . wp_json_encode( $keys_after ) );
$memberships_after = $pdo->query( 'SELECT thread_id, user_id FROM wp_iarf_chat_participants ORDER BY thread_id, user_id' )->fetchAll( PDO::FETCH_NUM );
erasure_assert( [ [ 5, 8 ], [ 6, 9 ] ] === $memberships_after, 'the member\'s membership rows go, and the other participants keep theirs: ' . wp_json_encode( $memberships_after ) );
$messages_after = $pdo->query( 'SELECT id, sender_id, content FROM wp_iarf_chat_messages ORDER BY id' )->fetchAll( PDO::FETCH_NUM );
erasure_assert( [ [ 40, 8, 'Hello Ada' ] ] === $messages_after, 'the other participant\'s message stays in the thread' );

erasure_reset();
$pdo->exec( "INSERT INTO wp_iarf_chat_threads (id, participant_key, last_sender_id) VALUES (5, 'key-5', 8)" );
$pdo->exec( 'INSERT INTO wp_iarf_chat_participants (thread_id, user_id, is_deleted, unread_count) VALUES (5, 7, 0, 0), (5, 8, 0, 1)' );
$GLOBALS['erasure_fail_sql'] = 'UPDATE wp_iarf_chat_threads';
$chat_failed = IARF_Privacy_Adapters::chat_participation_erase( 7, '', 1 );
$GLOBALS['erasure_fail_sql'] = '';
erasure_assert( true === $chat_failed['failed'] && [ 'Chat thread keys could not be cleared.' ] === $chat_failed['messages'], 'a failed key update stops the step' );
erasure_assert( 'key-5' === $pdo->query( 'SELECT participant_key FROM wp_iarf_chat_threads WHERE id = 5' )->fetchColumn() && 2 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_iarf_chat_participants' )->fetchColumn(), 'nothing is deleted when the key update fails, so the step can run again' );

/* 4. A member's files that nothing else shows are removed; the rest keep the file. */
erasure_reset();
$objects = [
    [ 100, 'uuid-100', 7, 'chat_file', 0 ],        // in the member's chat, which is detached: nothing shows it
    [ 101, 'uuid-101', 7, 'private_upload', 0 ],   // in a post: kept
    [ 102, 'uuid-102', 7, 'private_upload', 0 ],   // in another member's chat: kept
    [ 103, 'uuid-103', 7, 'user_avatar', 0 ],      // avatars are erased with the profile photo
    [ 104, 'uuid-104', 7, 'private_upload', 0 ],   // a draft still holds it: kept
    [ 105, 'uuid-105', 8, 'private_upload', 0 ],   // another member's file
    [ 106, 'uuid-106', 7, 'private_upload', 500 ], // in another member's post by its attachment id: kept
    [ 107, 'uuid-107', 7, 'private_upload', 0 ],   // nothing shows it: removed
    [ 108, 'uuid-108', 7, 'private_upload', 0 ],   // only the member's own library copy holds it: removed with the member
    [ 109, 'uuid-109', 7, 'private_upload', 0 ],   // another member's library copy holds it: kept
    [ 110, 'uuid-110', 7, 'private_upload', 0 ],   // a course's working image holds it: kept
    [ 111, 'uuid-111', 7, 'private_upload', 0 ],   // an activity names it by its address: kept
    [ 112, 'uuid-112', 7, 'private_upload', 777 ], // a post names it by its attachment address: kept
];
$insert_object = $pdo->prepare( 'INSERT INTO wp_iarf_media_objects (id, uuid, owner_user_id, kind, legacy_attachment_id) VALUES (?, ?, ?, ?, ?)' );
foreach ( $objects as $row ) $insert_object->execute( $row );
$pdo->exec( "INSERT INTO wp_iarf_media_references (object_id, reference_type, reference_id, reference_sub_id, role, owner_user_id) VALUES (101, 'activity', 9, NULL, 'post', 7), (102, 'chat_thread', 5, 2, 'message_attachment', 8), (104, 'activity_pending', 7, NULL, 'pending', 7), (108, 'user_library', 7, NULL, 'attachment', 7), (109, 'user_library', 8, NULL, 'attachment', 8), (110, 'lms_course', 5, 3, 'image_working', 7)" );
$pdo->exec( "INSERT INTO wp_bp_activity (id, user_id, component, type, action, content, primary_link, item_id, secondary_item_id) VALUES (50, 8, 'activity', 'activity_update', 'Grace Hopper posted', 'Look at /assets/uuid-111 here', 'https://example.test/members/grace/activity/50/', 0, 0)" );
$pdo->exec( "INSERT INTO wp_posts (ID, post_author, post_type, post_content) VALUES (900, 8, 'post', 'A photo: <img src=\"wp-image-500.jpg\">'), (901, 8, 'post', 'Read more at iarf/v1/media/777/file')" );
$removal = remove_pass( 7 );
$removed = IARF_Media_Object_Removal::$removed;
sort( $removed );
erasure_assert( [ 100, 107, 108 ] === $removed, 'only the files nothing shows are removed, and the member\'s own library copy does not count as showing one: ' . wp_json_encode( $removed ) );
erasure_assert( true === $removal['removed'] && false === $removal['failed'] && true === $removal['done'], 'the removal reports what it did and finishes in one call' );
$no_member = remove_pass( 0 );
erasure_assert( false === $no_member['removed'] && false === $no_member['failed'], 'a missing id removes no file' );
$set = IARF_Media_Privacy::files_named_in_texts( 7, false );
erasure_assert( IARF_Media_Privacy::named_in_texts( [ 'uuid' => 'uuid-111', 'legacy_attachment_id' => 0 ], $set ), 'a file its address names in an activity is named in the texts' );
erasure_assert( IARF_Media_Privacy::named_in_texts( [ 'uuid' => 'uuid-999', 'legacy_attachment_id' => 777 ], $set ), 'a file its attachment address names in a post is named in the texts' );
erasure_assert( ! IARF_Media_Privacy::named_in_texts( [ 'uuid' => 'uuid-999', 'legacy_attachment_id' => 0 ], $set ), 'a file no text names is not named in the texts' );

/* 4b. An attachment that stays keeps its file, not the member's file name. */
erasure_reset();
$pdo->exec( "INSERT INTO wp_posts (ID, post_author, post_type, post_title, post_name, post_content, guid) VALUES (501, 8, 'attachment', 'jan-kowalski-1', 'jan-kowalski-1', '', 'https://example.test/wp-content/uploads/jan-kowalski-1.jpg')" );
IARF_Media_Privacy::rename_kept_attachments( [ 501 ] );
$renamed = $pdo->query( 'SELECT post_title, post_name, guid FROM wp_posts WHERE ID = 501' )->fetch( PDO::FETCH_NUM );
erasure_assert( [ 'Attachment 501', 'attachment-501', 'https://example.test/?attachment_id=501' ] === $renamed, 'the kept attachment takes its number for the title, the slug and the address: ' . wp_json_encode( $renamed ) );

/** Files named, or not named, by texts: the same files, with the texts present or left out. */
function named_file_fixture( PDO $pdo, bool $with_texts ): void {
    erasure_reset();
    $pdo->exec( "INSERT INTO wp_posts (ID, post_author, post_type, post_title, post_name, post_content, guid) VALUES (610, 7, 'attachment', 'alpha', 'alpha', '', 'https://example.test/wp-content/uploads/2026/03/alpha.jpg'), (614, 7, 'attachment', 'delta', 'delta', '', 'https://example.test/wp-content/uploads/2026/03/delta.jpg')" );
    $pdo->exec( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (610, '_wp_attached_file', '2026/03/alpha.jpg'), (614, '_wp_attached_file', '2026/03/delta.jpg')" );
    $pdo->exec( "INSERT INTO wp_iarf_media_objects (id, uuid, owner_user_id, kind, legacy_attachment_id, storage_key) VALUES (610, 'uuid-610', 7, 'private_upload', 610, ''), (612, 'uuid-612', 7, 'private_upload', 0, 'uploads/iarf-media/2026/04/gamma.jpg'), (613, 'uuid-613', 7, 'private_upload', 0, ''), (614, 'uuid-614', 7, 'private_upload', 614, ''), (615, 'uuid-615', 7, 'private_upload', 0, ''), (616, 'uuid-616', 7, 'private_upload', 0, '')" );
    if ( ! $with_texts ) return;
    // A resized copy of the file in someone else's post, a post with the stored path, another member's chat and private message, and a calendar image.
    $pdo->exec( "INSERT INTO wp_posts (ID, post_author, post_type, post_title, post_name, post_content, guid) VALUES (902, 8, 'post', 'Their post', 'their-post', '<img src=\"https://example.test/wp-content/uploads/2026/03/alpha-300x200.jpg\">', ''), (903, 8, 'post', 'Their photo', 'their-photo', '<img src=\"https://example.test/wp-content/uploads/iarf-media/2026/04/gamma-600x400.jpg\">', '')" );
    $pdo->exec( "INSERT INTO wp_iarf_chat_messages (id, thread_id, sender_id, content) VALUES (20, 5, 8, 'Have a look at /assets/uuid-613')" );
    $pdo->exec( "INSERT INTO wp_bp_messages_messages (id, sender_id, message) VALUES (30, 8, 'Look at /assets/uuid-616')" );
    $pdo->exec( "INSERT INTO wp_iarf_cal_events (id, image_url, description) VALUES (1, 'https://example.test/wp-content/uploads/2026/03/delta-1024x768.jpg', 'Picnic')" );
}

/* 4c. A file a text names stays while the text does, and goes when nothing names it: by its upload path in a resized copy
   in someone else's post, by its stored path, and by another member's chat, private message or calendar image. */
named_file_fixture( $pdo, true );
remove_pass( 7 );
$named_removed = IARF_Media_Object_Removal::$removed;
sort( $named_removed );
erasure_assert( [ 615 ] === $named_removed, 'a file a text names stays, and the others go: ' . wp_json_encode( $named_removed ) );
named_file_fixture( $pdo, false );
remove_pass( 7 );
$unnamed_removed = IARF_Media_Object_Removal::$removed;
sort( $unnamed_removed );
erasure_assert( [ 610, 612, 613, 614, 615, 616 ] === $unnamed_removed, 'without those texts the same files go: ' . wp_json_encode( $unnamed_removed ) );

/** Long and escaped texts: a JSON path with escaped slashes, a percent-encoded path, a named asset, and rows past the first page. */
function text_fixture( PDO $pdo ): void {
    erasure_reset();
    $pdo->exec( "INSERT INTO wp_posts (ID, post_author, post_type, post_title, post_name, post_content, guid) VALUES (620, 7, 'attachment', 'eta', 'eta', '', '')" );
    $pdo->exec( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (620, '_wp_attached_file', '2026/03/eta.jpg'), (621, '_wp_attached_file', '2026/03/zeta one.jpg'), (623, '_wp_attached_file', '2026/03/far-away.jpg')" );
    $json = '{"image":"https:\/\/example.test\/wp-content\/uploads\/2026\/03\/eta-300x200.jpg","asset":"https:\/\/example.test\/iarf\/v1\/assets\/uuid-625\/large"}';
    $pdo->prepare( 'INSERT INTO wp_bp_activity (id, user_id, component, type, action, content, primary_link, item_id, secondary_item_id) VALUES (60, 8, ?, ?, ?, ?, ?, 0, 0)' )
        ->execute( [ 'activity', 'activity_update', 'Grace Hopper posted', $json, 'https://example.test/members/grace/activity/60/' ] );
    $pdo->exec( "INSERT INTO wp_bp_activity (id, user_id, component, type, action, content, primary_link, item_id, secondary_item_id) VALUES (70, 8, 'activity', 'activity_update', 'Grace Hopper posted', 'Look at /assets/uuid-742 and /assets/uuid-744', 'https://example.test/members/grace/activity/70/', 0, 0)" );
    $calendar = $pdo->prepare( 'INSERT INTO wp_iarf_cal_events (id, image_url, description) VALUES (?, ?, \'\')' );
    for ( $id = 1; $id <= 1200; $id++ ) $calendar->execute( [ $id, '' ] );
    $calendar->execute( [ 1201, 'https://example.test/wp-content/uploads/2026/03/far-away.jpg' ] );      // on the third page
    $calendar->execute( [ 1202, 'https://example.test/wp-content/uploads/2026/03/zeta%20one.jpg' ] );     // a percent-encoded name
    $pages = $pdo->prepare( "INSERT INTO wp_iarf_lms_page_translations (page_id, language_code, title, body) VALUES (?, 'en', '', ?)" );
    for ( $id = 1; $id <= 1200; $id++ ) $pages->execute( [ $id, '' ] );
    $pages->execute( [ 1201, 'See /assets/uuid-624 in the course' ] );                                       // a composite key, on the third page
}

/* 4d. The texts name a file in JSON with escaped slashes, by a percent-encoded path, by a named asset, and on a page after the first. */
text_fixture( $pdo );
foreach ( [ 620, 621, 622, 623, 624, 625 ] as $object_id ) {
    $pdo->exec( "INSERT INTO wp_iarf_media_objects (id, uuid, owner_user_id, kind, legacy_attachment_id) VALUES ({$object_id}, 'uuid-{$object_id}', 7, 'private_upload', " . ( in_array( $object_id, [ 620, 621, 623 ], true ) ? $object_id : 0 ) . ')' );
}
$pdo->exec( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (621, '_wp_attached_file', '2026/03/zeta one.jpg')" );
remove_pass( 7 );
$texts_removed = IARF_Media_Object_Removal::$removed;
sort( $texts_removed );
erasure_assert( [ 622 ] === $texts_removed, 'a path with escaped slashes, a percent-encoded path, a named asset and the rows after the first page keep their files: ' . wp_json_encode( $texts_removed ) );

/* 4e. The texts are read once for the whole step: fifty files cost no more text reads than one file. */
text_fixture( $pdo );
$pdo->exec( "INSERT INTO wp_iarf_media_objects (id, uuid, owner_user_id, kind, legacy_attachment_id) VALUES (800, 'uuid-800', 7, 'private_upload', 0)" );
$GLOBALS['erasure_like_queries'] = 0;
remove_pass( 7 );
$reads_for_one = $GLOBALS['erasure_like_queries'];
text_fixture( $pdo );
for ( $id = 801; $id <= 850; $id++ ) {
    $pdo->exec( "INSERT INTO wp_iarf_media_objects (id, uuid, owner_user_id, kind, legacy_attachment_id) VALUES ({$id}, 'uuid-{$id}', 7, 'private_upload', 0)" );
}
$GLOBALS['erasure_like_queries'] = 0;
remove_pass( 7 );
$reads_for_fifty = $GLOBALS['erasure_like_queries'];
erasure_assert( $reads_for_one > 0 && $reads_for_one === $reads_for_fifty, "the texts are read once per step, whatever the number of files: one file {$reads_for_one} reads, fifty files {$reads_for_fifty} reads" );

/* 4f. A text that cannot be read keeps every file, and the step fails so the member is not deleted with the files. */
erasure_reset();
$pdo->exec( "INSERT INTO wp_iarf_media_objects (id, uuid, owner_user_id, kind, legacy_attachment_id) VALUES (730, 'uuid-730', 7, 'private_upload', 0), (731, 'uuid-731', 7, 'private_upload', 0)" );
$pdo->exec( 'DROP TABLE wp_bp_messages_messages' );
$pdo->exec( 'CREATE TABLE wp_bp_messages_messages (id INTEGER PRIMARY KEY, sender_id INTEGER NOT NULL DEFAULT 0)' );
$unread = IARF_Media_Privacy::erase_media( 7, '', 1 );
erasure_assert( true === $unread['failed'] && [] === IARF_Media_Object_Removal::$removed, 'an unreadable text removes no file' );
erasure_assert( in_array( 'The texts could not be read, so the private files that the texts may name were kept. Run the erasure again.', $unread['messages'], true ), 'the result says why the files were kept: ' . wp_json_encode( $unread['messages'] ) );
erasure_assert( 2 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_iarf_media_objects WHERE owner_user_id = 7' )->fetchColumn(), 'the member still owns the files, so a retry finds them' );

/* 4g. The time budget: a step that runs out of time answers done = false and resumes after its last decision, so each file is decided once. */
erasure_reset();
$pdo->exec( "INSERT INTO wp_iarf_media_objects (id, uuid, owner_user_id, kind, legacy_attachment_id) VALUES (740, 'uuid-740', 7, 'private_upload', 0), (741, 'uuid-741', 7, 'private_upload', 0), (742, 'uuid-742', 7, 'private_upload', 0), (743, 'uuid-743', 7, 'private_upload', 0), (744, 'uuid-744', 7, 'private_upload', 0), (745, 'uuid-745', 7, 'private_upload', 0)" );
$pdo->exec( "INSERT INTO wp_bp_activity (id, user_id, component, type, action, content, primary_link, item_id, secondary_item_id) VALUES (71, 8, 'activity', 'activity_update', 'Grace Hopper posted', 'See /assets/uuid-742 and /assets/uuid-744', 'https://example.test/members/grace/activity/71/', 0, 0)" );
$GLOBALS['erasure_filter_values']['iarf_media_erasure_time_budget'] = 0.0;
$calls       = 0;
$removed_all = [];
do {
    $calls++;
    IARF_Media_Object_Removal::$removed = [];
    $pass = remove_pass( 7 );
    $removed_all = array_merge( $removed_all, IARF_Media_Object_Removal::$removed );
} while ( ! $pass['done'] && $calls < 50 );
$GLOBALS['erasure_filter_values'] = [];
sort( $removed_all );
erasure_assert( true === $pass['done'] && $calls > 1 && [ 740, 741, 743, 745 ] === $removed_all, "a step that runs out of time resumes after its last decision and decides each file once: {$calls} calls, " . wp_json_encode( $removed_all ) );
erasure_assert( ! isset( $GLOBALS['erasure_transients']['iarf_media_erasure_resume_7'] ), 'the resume point is cleared once the step is done' );

/* 4h. A picture that the member's own post shows goes with the account, because BuddyPress deletes the post with it. An ordinary
   erasure keeps it, because the post stays. A picture that another member's post also shows stays either way. */
function erasure_post_pictures(): void {
    $pdo = $GLOBALS['erasure_pdo'];
    $pdo->exec( "INSERT INTO wp_iarf_media_objects (id, uuid, owner_user_id, kind, legacy_attachment_id, storage_key) VALUES (810, 'uuid-810', 7, 'app_media', 0, ''), (811, 'uuid-811', 7, 'app_media', 0, ''), (812, 'uuid-812', 7, 'app_media', 0, '')" );
    $pdo->exec( "INSERT INTO wp_iarf_media_references (object_id, reference_type, reference_id, reference_sub_id, role, owner_user_id) VALUES (810, 'activity', 90, NULL, 'attachment', 7), (811, 'activity', 91, NULL, 'attachment', 7), (811, 'activity', 92, NULL, 'attachment', 8), (812, 'activity', 93, NULL, 'attachment', 7)" );
}

erasure_reset();
erasure_post_pictures();
$GLOBALS['erasure_binary_like'] = false;
remove_pass( 7, true );
erasure_assert( [ 810, 812 ] === IARF_Media_Object_Removal::$removed, 'an account deletion removes the pictures that only the member\'s own posts show, and keeps a picture that another member\'s post also shows' );
erasure_assert( ! empty( $GLOBALS['erasure_binary_like'] ), 'the texts are searched with a binary match' );

erasure_reset();
erasure_post_pictures();
remove_pass( 7, false );
erasure_assert( [] === IARF_Media_Object_Removal::$removed, 'an ordinary erasure keeps those pictures, because the member\'s posts stay' );

/* 4i. BuddyPress answers get_user_meta() for last_activity from its own activity table, so a read can give a value where the usermeta
   table has no row. The social group has no row to delete for it and must not fail. */
erasure_reset();
$pdo = $GLOBALS['erasure_pdo'];
$pdo->exec( 'DROP TABLE IF EXISTS wp_bp_activity_meta' );
$pdo->exec( "CREATE TABLE wp_bp_activity_meta (id INTEGER PRIMARY KEY, activity_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT)" );
$GLOBALS['erasure_buddypress_answers_last_activity'] = true;
erasure_assert( '' !== get_user_meta( 7, 'last_activity', true ) && 0 === (int) $GLOBALS['erasure_pdo']->query( "SELECT COUNT(*) FROM wp_usermeta WHERE user_id = 7 AND meta_key = 'last_activity'" )->fetchColumn(), 'the fixture reads a last-activity value that has no usermeta row' );
$social_group = IARF_Personal_Data_Register::erase_member( 7, 'member7@example.test', 'social' );
$GLOBALS['erasure_buddypress_answers_last_activity'] = false;
erasure_assert( empty( $social_group['failed'] ) && true === $social_group['done'], 'the social group does not fail on a last-activity value that has no usermeta row' );

/* 4j. The public page of a member's event is a post with the member as author. The author goes, in batches of 500, and the page stays, so
   an event of a former member has no author. Another member's event and a post of another type keep their author. */
erasure_reset();
$GLOBALS['erasure_cleaned_posts'] = [];
$pdo = $GLOBALS['erasure_pdo'];
$pdo->exec( "INSERT INTO wp_posts (ID, post_author, post_type, post_title) VALUES (70, 7, 'iarf_event', 'Our meeting'), (71, 8, 'iarf_event', 'Their meeting'), (72, 7, 'post', 'A news item')" );
$event_group = IARF_Personal_Data_Register::erase_member( 7, 'member7@example.test', 'calendar' );
erasure_assert( true === $event_group['done'] && empty( $event_group['failed'] ), 'the calendar erasure clears the member\'s event pages and is done' );
erasure_assert( 0 === (int) $pdo->query( 'SELECT post_author FROM wp_posts WHERE ID = 70' )->fetchColumn() && 8 === (int) $pdo->query( 'SELECT post_author FROM wp_posts WHERE ID = 71' )->fetchColumn() && 7 === (int) $pdo->query( 'SELECT post_author FROM wp_posts WHERE ID = 72' )->fetchColumn(), 'the public page of the member\'s event has no author, and another member\'s event and a post of another type keep theirs' );
erasure_assert( [ 70 ] === $GLOBALS['erasure_cleaned_posts'], 'the cache of the page that changed is cleared, and only that one' );

erasure_reset();
$GLOBALS['erasure_cleaned_posts'] = [];
$pdo = $GLOBALS['erasure_pdo'];
$pdo->exec( "INSERT INTO wp_posts (ID, post_author, post_type, post_title) VALUES (70, 7, 'iarf_event', 'Our meeting'), (71, 8, 'iarf_event', 'Their meeting')" );
$account_group = IARF_Personal_Data_Register::erase_member( 7, 'member7@example.test', 'calendar', true );
erasure_assert( true === $account_group['done'] && empty( $account_group['failed'] ) && 0 === (int) $pdo->query( 'SELECT post_author FROM wp_posts WHERE ID = 70' )->fetchColumn(), 'an account deletion clears the author of the member\'s event pages in the same way' );

erasure_reset();
$GLOBALS['erasure_cleaned_posts'] = [];
$pdo = $GLOBALS['erasure_pdo'];
$insert_page = $pdo->prepare( 'INSERT INTO wp_posts (ID, post_author, post_type, post_title) VALUES (?, ?, ?, ?)' );
for ( $page_id = 1000; $page_id <= 1500; $page_id++ ) $insert_page->execute( [ $page_id, 7, 'iarf_event', 'Event ' . $page_id ] );
$first_batch = IARF_Personal_Data_Register::erase_member( 7, 'member7@example.test', 'calendar' );
erasure_assert( false === $first_batch['done'] && 500 === count( $GLOBALS['erasure_cleaned_posts'] ), 'the event pages change in batches of 500, and the step is not done until the last batch' );
$last_batch = IARF_Personal_Data_Register::erase_member( 7, 'member7@example.test', 'calendar' );
erasure_assert( true === $last_batch['done'] && 501 === count( $GLOBALS['erasure_cleaned_posts'] ) && 0 === (int) $pdo->query( "SELECT COUNT(*) FROM wp_posts WHERE post_type = 'iarf_event' AND post_author = 7" )->fetchColumn(), 'the last batch finishes the step, and no event page keeps the member as author' );

erasure_reset();
$GLOBALS['erasure_cleaned_posts'] = [];
$pdo = $GLOBALS['erasure_pdo'];
$pdo->exec( "INSERT INTO wp_posts (ID, post_author, post_type, post_title) VALUES (70, 7, 'iarf_event', 'Our meeting')" );
$GLOBALS['erasure_fail_sql'] = 'UPDATE wp_posts';
$refused = IARF_Personal_Data_Register::erase_member( 7, 'member7@example.test', 'calendar' );
$GLOBALS['erasure_fail_sql'] = '';
erasure_assert( true === $refused['failed'] && 7 === (int) $pdo->query( 'SELECT post_author FROM wp_posts WHERE ID = 70' )->fetchColumn() && [] === $GLOBALS['erasure_cleaned_posts'], 'a refused update leaves the author as it was, clears no cache, and fails the step' );

/* 5. Certificates keep their credential without the name; assignment files go with the attempts; the learning records go through the register. */
erasure_reset();
$pdo->exec( "INSERT INTO wp_iarf_lms_certificate_awards (id, user_id, recipient_name_snapshot, revoked_by) VALUES (1, 7, 'Ada Lovelace', 0), (2, 8, 'Grace Hopper', 0)" );
$pdo->exec( 'INSERT INTO wp_iarf_lms_assessment_attempts (id, user_id, grader_user_id) VALUES (1, 7, 0), (2, 8, 7), (3, 8, 8)' );
$pdo->exec( "INSERT INTO wp_iarf_media_objects (id, uuid, owner_user_id, kind, legacy_attachment_id) VALUES (300, 'uuid-300', 7, 'assessment_artifact', 0), (301, 'uuid-301', 7, 'assessment_artifact', 0), (302, 'uuid-302', 7, 'assessment_artifact', 0)" );
$pdo->exec( "INSERT INTO wp_iarf_media_references (object_id, reference_type, reference_id, reference_sub_id, role, owner_user_id) VALUES (300, 'lms_course', 5, 1, 'assessment_submission', 7), (301, 'lms_course', 5, 1, 'assessment_submission', 7), (301, 'activity', 9, NULL, 'post', 7), (302, 'lms_course', 5, 1, 'assessment_submission', 7), (302, 'lms_course', 5, 3, 'image_working', 7)" );
$pdo->exec( 'INSERT INTO wp_iarf_lms_assessment_artifacts (id, attempt_id, media_object_id) VALUES (10, 1, 300), (11, 1, 301), (12, 1, 302)' );
$learning = IARF_Personal_Data_Register::erase_member( 7, 'member7@example.test', 'learning' );
erasure_assert( true === $learning['items_removed'] && true === $learning['done'], 'the learning erasure removes what it can and finishes in one call' );
erasure_assert( [ 300 ] === IARF_Media_Object_Removal::$removed, 'an assignment file nothing else holds is removed; one a post shows stays, and one a course still uses stays' );
$held = array_map( 'intval', $pdo->query( 'SELECT object_id FROM wp_iarf_media_references ORDER BY object_id' )->fetchAll( PDO::FETCH_COLUMN ) );
erasure_assert( [ 301, 302 ] === $held, 'the attempt reference goes, and the other references stay: ' . wp_json_encode( $held ) );
erasure_assert( 0 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_iarf_lms_assessment_artifacts' )->fetchColumn(), 'the assignment file rows go with the attempts' );
$awards = $pdo->query( 'SELECT id, user_id, recipient_name_snapshot FROM wp_iarf_lms_certificate_awards ORDER BY id' )->fetchAll( PDO::FETCH_NUM );
erasure_assert( [ [ 1, 7, '' ], [ 2, 8, 'Grace Hopper' ] ] === $awards, 'the name on the member\'s certificate goes and the certificate stays: ' . wp_json_encode( $awards ) );
$attempts = $pdo->query( 'SELECT id, user_id, grader_user_id FROM wp_iarf_lms_assessment_attempts ORDER BY id' )->fetchAll( PDO::FETCH_NUM );
erasure_assert( [ [ 2, 8, 0 ], [ 3, 8, 8 ] ] === $attempts, 'the member\'s attempts go, and the grades the member gave are cleared: ' . wp_json_encode( $attempts ) );

/* 6. Activity. A notice goes by its own BuddyPress call, unless somebody replied to it: then it stays, as a post does. Posts and
   replies stay, and every link to the member becomes a former-member link, in the member's rows and in other people's rows that name
   the member. */
function activity_fixture( PDO $pdo ): void {
    erasure_reset();
    $GLOBALS['erasure_accounts'][7] = (object) [ 'ID' => 7, 'display_name' => 'Ada Lovelace', 'user_nicename' => 'ada-lovelace' ];
    $insert = $pdo->prepare( 'INSERT INTO wp_bp_activity (id, user_id, component, type, action, content, primary_link, item_id, secondary_item_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)' );
    foreach ( [
        // A notice of the member's own, without replies: goes.
        [ 1, 7, 'members', 'new_member', 'Ada Lovelace joined', '', 'https://example.test/members/ada-lovelace/', 0, 0 ],
        [ 2, 7, 'members', 'last_activity', 'Ada Lovelace was last active', '', 'https://example.test/members/ada-lovelace/', 0, 0 ],
        [ 3, 7, 'friends', 'friendship_created', '<a href="https://example.test/members/ada-lovelace/">Ada Lovelace</a> and <a href="https://example.test/members/grace/">Grace Hopper</a> are friends', '', 'https://example.test/members/ada-lovelace/', 3, 8 ],
        // Another member's friendship that names the member as the friend, without replies: goes.
        [ 4, 8, 'friends', 'friendship_created', '<a href="https://example.test/members/grace/">Grace Hopper</a> and <a href="https://example.test/members/ada-lovelace/">Ada Lovelace</a> are friends', '', 'https://example.test/members/grace/', 4, 7 ],
        // Another member's friendship that names nobody here: stays. Its item id is the member's id by chance: it must not match.
        [ 5, 8, 'friends', 'friendship_created', 'Grace Hopper and Alan Turing are friends', '', 'https://example.test/members/grace/', 9, 10 ],
        // The member's own post, with a link to the member: stays, changed like a post.
        [ 6, 7, 'activity', 'activity_update', '<a href="https://example.test/members/ada-lovelace/">Ada Lovelace</a> wrote', 'Hello @ada-lovelace, see /assets/uuid-600', 'https://example.test/members/ada-lovelace/activity/6/', 0, 0 ],
        // Another member's post: stays, unchanged.
        [ 7, 8, 'activity', 'activity_update', 'Grace Hopper posted', 'Her post', 'https://example.test/members/grace/activity/7/', 0, 0 ],
        // The member's own post, whose action starts with the name: stays, changed like a post.
        [ 8, 7, 'activity', 'activity_update', 'Ada Lovelace posted', 'Another post', 'https://example.test/members/ada-lovelace/activity/8/', 0, 0 ],
        // The member's own notice, without replies: goes.
        [ 9, 7, 'groups', 'joined_group', 'Ada Lovelace joined a group', '', 'https://example.test/groups/analysis/', 3, 0 ],
        // The member's own notice, with a reply under it: stays, changed like a post.
        [ 10, 7, 'xprofile', 'updated_profile', 'Ada Lovelace updated her profile', '', 'https://example.test/members/ada-lovelace/profile/', 0, 0 ],
        // Another member's friendship that names nobody here, with the member's friendship number as its item id: stays.
        [ 11, 9, 'friends', 'friendship_created', '<a href="https://example.test/members/stranger/">Stranger</a> and <a href="https://example.test/members/grace/">Grace Hopper</a> are friends', '', 'https://example.test/members/stranger/', 7, 10 ],
        // Another member's reply to the member's notice 10: stays, and names the member by link, so the link changes.
        [ 12, 8, 'activity', 'activity_comment', '<a href="https://example.test/members/grace/">Grace Hopper</a> replied to <a href="https://example.test/members/ada-lovelace/">Ada Lovelace</a>', 'Welcome!', 'https://example.test/members/grace/activity/10/', 10, 10 ],
        // Another member's friendship that names the member as the friend, with a reply under it: stays, changed like a post.
        [ 13, 8, 'friends', 'friendship_created', '<a href="https://example.test/members/grace/">Grace Hopper</a> and <a href="https://example.test/members/ada-lovelace/">Ada Lovelace</a> are friends', '', 'https://example.test/members/grace/', 77, 7 ],
        [ 14, 9, 'activity', 'activity_comment', 'Stranger replied', 'Nice', 'https://example.test/members/stranger/activity/13/', 13, 13 ],
        // The member's own reply to Grace's post: stays, changed like a post.
        [ 15, 7, 'activity', 'activity_comment', '<a href="https://example.test/members/ada-lovelace/">Ada Lovelace</a> replied to Grace Hopper', 'Thanks', 'https://example.test/members/ada-lovelace/activity/7/', 7, 7 ],
        // Another member's reply that names nobody here: stays, unchanged.
        [ 16, 8, 'activity', 'activity_comment', 'Grace Hopper replied', 'Hi', 'https://example.test/members/grace/activity/6/', 6, 6 ],
    ] as $row ) {
        $insert->execute( $row );
    }
}

activity_fixture( $pdo );
$activity = IARF_Social_Privacy::erase_activity( 7, 'member7@example.test', 1 );
erasure_assert( true === $activity['items_removed'] && true === $activity['items_retained'] && true === $activity['done'] && empty( $activity['failed'] ), 'the activity erasure removes the notices without replies, keeps the others, and finishes in one call' );
$ids = array_map( 'intval', $pdo->query( 'SELECT id FROM wp_bp_activity ORDER BY id' )->fetchAll( PDO::FETCH_COLUMN ) );
erasure_assert( [ 5, 6, 7, 8, 10, 11, 12, 13, 14, 15, 16 ] === $ids, 'the notices without replies go; posts, replies, notices with replies and other people\'s rows stay: ' . wp_json_encode( $ids ) );
$delete_calls = $GLOBALS['erasure_delete_calls'];
erasure_assert( [ 1, 2, 3, 4, 9 ] === $delete_calls, 'each notice goes by its own BuddyPress call, one id at a time: ' . wp_json_encode( $delete_calls ) );
erasure_assert( [] === array_values( array_filter( $delete_calls, static fn( $id ): bool => ! is_int( $id ) ) ), 'no call names a list of ids' );
$rows = [];
foreach ( $pdo->query( 'SELECT id, action, primary_link FROM wp_bp_activity' )->fetchAll( PDO::FETCH_ASSOC ) as $row ) $rows[ (int) $row['id'] ] = $row;
erasure_assert( 'Former member wrote' === $rows[6]['action'] && 'https://example.test/members/former-member-7/activity/6/' === $rows[6]['primary_link'], 'a post of the member\'s that links to them shows Former member, and its address names no one: ' . wp_json_encode( $rows[6] ) );
erasure_assert( 'Former member posted' === $rows[8]['action'] && 'https://example.test/members/former-member-7/activity/8/' === $rows[8]['primary_link'], 'a post that starts with the name is changed to Former member' );
erasure_assert( 'Former member updated her profile' === $rows[10]['action'] && 'https://example.test/members/former-member-7/profile/' === $rows[10]['primary_link'], 'a notice with a reply stays and is changed like a post' );
erasure_assert( '<a href="https://example.test/members/grace/">Grace Hopper</a> replied to Former member' === $rows[12]['action'] && 'https://example.test/members/grace/activity/10/' === $rows[12]['primary_link'], 'another member\'s reply keeps that member\'s link and loses the member\'s: ' . wp_json_encode( $rows[12] ) );
erasure_assert( '<a href="https://example.test/members/grace/">Grace Hopper</a> and Former member are friends' === $rows[13]['action'] && 'https://example.test/members/grace/' === $rows[13]['primary_link'], 'another member\'s friendship with a reply keeps that member\'s link and loses the member\'s: ' . wp_json_encode( $rows[13] ) );
erasure_assert( 'Former member replied to Grace Hopper' === $rows[15]['action'] && 'https://example.test/members/former-member-7/activity/7/' === $rows[15]['primary_link'], 'the member\'s own reply is changed like a post' );
erasure_assert( 'Grace Hopper posted' === $rows[7]['action'] && 'https://example.test/members/grace/activity/7/' === $rows[7]['primary_link'], 'other members\' posts are not changed' );
erasure_assert( '<a href="https://example.test/members/stranger/">Stranger</a> and <a href="https://example.test/members/grace/">Grace Hopper</a> are friends' === $rows[11]['action'] && 'https://example.test/members/stranger/' === $rows[11]['primary_link'], 'a friendship that names nobody here is not changed, though its item id is the member\'s id' );
erasure_assert( 'Grace Hopper and Alan Turing are friends' === $rows[5]['action'], 'another friendship that names nobody here is not changed' );
erasure_assert( 'Stranger replied' === $rows[14]['action'] && 'Grace Hopper replied' === $rows[16]['action'], 'replies that name nobody here are not changed' );
$updated_columns = array_values( array_unique( array_map( static fn( array $columns ): string => implode( ',', $columns ), $GLOBALS['erasure_update_columns'] ) ) );
erasure_assert( [ 'action,primary_link' ] === $updated_columns && 6 === count( $GLOBALS['erasure_update_columns'] ), 'each changed row is updated in its two columns only, one statement per row: ' . wp_json_encode( $updated_columns ) );
erasure_assert( [] === $GLOBALS['erasure_saved_activities'], 'no activity is saved, so no save hook runs' );
erasure_assert( 0 === $GLOBALS['mention_hook_calls'], 'no mention is mailed or scheduled by the erasure' );
( new BP_Activity_Activity( 6 ) )->save();
erasure_assert( 2 === $GLOBALS['mention_hook_calls'], 'the stand-ins do count a save: a save would have run both mention hooks' );
$changed_ids = [];
$comment_items = [];
foreach ( $GLOBALS['erasure_cache_deleted'] as [ $key, $group ] ) {
    if ( 'bp_activity' === $group ) $changed_ids[] = (int) $key;
    if ( 'bp_activity_comments' === $group ) $comment_items[] = (int) $key;
}
sort( $changed_ids );
sort( $comment_items );
erasure_assert( [ 6, 8, 10, 12, 13, 15 ] === $changed_ids, 'the cache of each changed activity is cleared: ' . wp_json_encode( $changed_ids ) );
erasure_assert( [ 7, 10 ] === $comment_items, 'the comments under the changed replies are cleared: ' . wp_json_encode( $comment_items ) );
erasure_assert( in_array( [ 'bp_activity_sitewide_front', 'bp' ], $GLOBALS['erasure_cache_deleted'], true ) && 1 === $GLOBALS['erasure_incrementor_calls'], 'the list cache is cleared once, with its incrementor' );
$none_activity = IARF_Social_Privacy::erase_activity( 0, '', 1 );
erasure_assert( false === $none_activity['items_removed'] && [] === $none_activity['messages'], 'a missing id changes no activity' );

activity_fixture( $pdo );
$GLOBALS['erasure_fail_sql'] = 'UPDATE wp_bp_activity';
$unsaved = IARF_Social_Privacy::erase_activity( 7, '', 1 );
$GLOBALS['erasure_fail_sql'] = '';
erasure_assert( true === $unsaved['failed'] && [ 'Some posts could not be updated.' ] === $unsaved['messages'], 'a post that cannot be changed is reported as a failure' );

/* 6b. The first profile link in the member's own row is the member's, whatever old address and name it shows: a member who changed both
   still has the old link in older rows. Another member's row changes only by the member's current address. */
erasure_reset();
$pdo = $GLOBALS['erasure_pdo'];
$GLOBALS['erasure_accounts'][7] = (object) [ 'ID' => 7, 'user_email' => 'member7@example.test', 'display_name' => 'Ada Lovelace', 'user_nicename' => 'ada-lovelace' ];
$pdo->exec( "INSERT INTO wp_bp_activity (id, user_id, component, type, action, content, primary_link, item_id, secondary_item_id) VALUES (30, 7, 'activity', 'activity_update', '<a href=\"/members/old-ada/\">Old Ada</a> posted a photo', '', '', 0, 0), (32, 8, 'activity', 'activity_update', '<a href=\"/members/old-ada/\">Old Ada</a> replied', '', '', 0, 0)" );
IARF_Social_Privacy::erase_activity( 7, 'member7@example.test', 1 );
erasure_assert( 'Former member posted a photo' === $pdo->query( 'SELECT action FROM wp_bp_activity WHERE id = 30' )->fetchColumn(), 'the first profile link of the member\'s own row goes, whatever old address and name it shows' );
erasure_assert( '<a href="/members/old-ada/">Old Ada</a> replied' === $pdo->query( 'SELECT action FROM wp_bp_activity WHERE id = 32' )->fetchColumn(), 'another member\'s row keeps a profile link whose address is not the member\'s current one' );

/* 7. Deleting an account: the erasure runs from delete_user by user id, the media step runs last, and a failed group keeps the account. */
function account_fixture(): void {
    $pdo = $GLOBALS['erasure_pdo'];
    erasure_reset();
    $pdo->exec( 'DROP TABLE IF EXISTS wp_bp_groups' );
    $pdo->exec( "CREATE TABLE wp_bp_groups (id INTEGER PRIMARY KEY, creator_id INTEGER NOT NULL DEFAULT 0, name TEXT NOT NULL DEFAULT '', description TEXT NOT NULL DEFAULT '')" );
    $pdo->exec( 'DROP TABLE IF EXISTS wp_iarf_topics_index' );
    $pdo->exec( "CREATE TABLE wp_iarf_topics_index (id INTEGER PRIMARY KEY, author_id INTEGER NOT NULL DEFAULT 0, title TEXT NOT NULL DEFAULT '')" );
    $pdo->exec( 'DROP TABLE IF EXISTS wp_bp_activity_meta' );
    $pdo->exec( "CREATE TABLE wp_bp_activity_meta (id INTEGER PRIMARY KEY, activity_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT)" );
    $pdo->exec( 'DROP TABLE IF EXISTS wp_bp_friends' );
    $pdo->exec( "CREATE TABLE wp_bp_friends (id INTEGER PRIMARY KEY, initiator_user_id INTEGER NOT NULL, friend_user_id INTEGER NOT NULL, is_confirmed INTEGER NOT NULL DEFAULT 1, date_created TEXT NOT NULL DEFAULT '')" );
    $pdo->exec( "INSERT INTO wp_iarf_lms_certificate_awards (id, user_id, recipient_name_snapshot, revoked_by) VALUES (1, 7, 'Ada Lovelace', 0), (2, 8, 'Grace Hopper', 0)" );
    $pdo->exec( 'INSERT INTO wp_iarf_lms_assessment_attempts (id, user_id, grader_user_id) VALUES (1, 7, 0), (2, 8, 7)' );
    $pdo->exec( "INSERT INTO wp_iarf_media_objects (id, uuid, owner_user_id, kind, legacy_attachment_id, storage_key) VALUES (300, 'uuid-300', 7, 'assessment_artifact', 0, ''), (310, 'uuid-310', 8, 'app_media', 0, '')" );
    $pdo->exec( "INSERT INTO wp_iarf_media_references (object_id, reference_type, reference_id, reference_sub_id, role, owner_user_id) VALUES (300, 'lms_course', 5, 1, 'assessment_submission', 7)" );
    $pdo->exec( 'INSERT INTO wp_iarf_lms_assessment_artifacts (id, attempt_id, media_object_id) VALUES (10, 1, 300)' );
    $pdo->exec( "INSERT INTO wp_bp_groups (id, creator_id, name) VALUES (50, 7, 'Garden'), (51, 8, 'Choir')" );
    $pdo->exec( "INSERT INTO wp_iarf_topics_index (id, author_id, title) VALUES (60, 7, 'Mine'), (61, 8, 'Theirs')" );
    $pdo->exec( "INSERT INTO wp_bp_friends (id, initiator_user_id, friend_user_id, is_confirmed, date_created) VALUES (70, 7, 8, 1, '2026-01-01'), (71, 8, 9, 1, '2026-01-02')" );
    $pdo->exec( 'INSERT INTO wp_iarf_chat_participants (thread_id, user_id, is_deleted, unread_count) VALUES (5, 7, 0, 0), (5, 8, 0, 0)' );
    $pdo->exec( "INSERT INTO wp_iarf_chat_threads (id, participant_key, last_sender_id, last_message_preview) VALUES (5, 'key-5', 7, 'hello')" );
}

function member_seven(): object {
    return (object) [ 'ID' => 7, 'user_email' => 'member7@example.test', 'display_name' => 'Ada Lovelace', 'user_nicename' => 'ada-lovelace' ];
}

// The hook: deleting a user runs the account erasure at priority 2, with the user, reassign and user arguments.
IARF_Personal_Data_Lifecycle::register_hooks();
$account_hooks = array_values( array_filter(
    $GLOBALS['erasure_hooks']['delete_user'] ?? [],
    static fn( array $entry ): bool => is_array( $entry['callback'] ) && 'erase_account_before_deletion' === $entry['callback'][1]
) );
erasure_assert( 1 === count( $account_hooks ) && 2 === $account_hooks[0]['priority'] && 3 === $account_hooks[0]['args'], 'the account erasure is hooked to delete_user at priority 2 with three arguments' );

// A deleted account: one call from the hook erases each group by user id. The media step runs last, after the learning group has dropped
// the references, so the file that only the deleted member's attempt held goes, and another member's file stays.
account_fixture();
$pdo = $GLOBALS['erasure_pdo'];
$GLOBALS['erasure_accounts'][7] = member_seven();
$failure = null;
try {
    do_action( 'delete_user', 7, null, $GLOBALS['erasure_accounts'][7] );
} catch ( RuntimeException $error ) {
    $failure = $error->getMessage();
}
erasure_assert( null === $failure, 'deleting the account erases its data without an error: ' . (string) $failure );
erasure_assert( 'Former member' === $GLOBALS['erasure_accounts'][7]->display_name, 'the deleted account keeps no name' );
erasure_assert( 0 === (int) $pdo->query( 'SELECT user_id FROM wp_iarf_lms_certificate_awards WHERE id = 1' )->fetchColumn() && '' === $pdo->query( 'SELECT recipient_name_snapshot FROM wp_iarf_lms_certificate_awards WHERE id = 1' )->fetchColumn(), 'a certificate stays valid, unlinked from the deleted account and without the name' );
erasure_assert( 8 === (int) $pdo->query( 'SELECT user_id FROM wp_iarf_lms_certificate_awards WHERE id = 2' )->fetchColumn(), 'another member\'s certificate is not touched' );
erasure_assert( 0 === (int) $pdo->query( 'SELECT creator_id FROM wp_bp_groups WHERE id = 50' )->fetchColumn() && 8 === (int) $pdo->query( 'SELECT creator_id FROM wp_bp_groups WHERE id = 51' )->fetchColumn(), 'a group keeps its record, and its creator is cleared when the account is deleted' );
erasure_assert( 0 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_iarf_topics_index WHERE author_id = 7' )->fetchColumn() && 1 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_iarf_topics_index WHERE author_id = 8' )->fetchColumn(), 'the topic index loses the deleted member\'s topics and keeps the others' );
erasure_assert( 0 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_bp_friends WHERE initiator_user_id = 7' )->fetchColumn() && 1 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_bp_friends WHERE initiator_user_id = 8' )->fetchColumn(), 'the deleted member\'s friendships go, and another member\'s stay' );
erasure_assert( 0 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_iarf_lms_assessment_attempts WHERE user_id = 7' )->fetchColumn() && 0 === (int) $pdo->query( 'SELECT grader_user_id FROM wp_iarf_lms_assessment_attempts WHERE id = 2' )->fetchColumn(), 'the deleted member\'s attempts go, and the grader of another member\'s attempt is cleared' );
erasure_assert( 0 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_iarf_chat_participants WHERE user_id = 7' )->fetchColumn() && 1 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_iarf_chat_participants WHERE user_id = 8' )->fetchColumn() && null === $pdo->query( 'SELECT participant_key FROM wp_iarf_chat_threads WHERE id = 5' )->fetchColumn(), 'the deleted member leaves the thread and its key goes, and the other participant keeps the row' );
erasure_assert( in_array( 300, IARF_Media_Object_Removal::$removed, true ) && ! in_array( 310, IARF_Media_Object_Removal::$removed, true ), 'the media step runs last: the file only the deleted attempt held goes, and another member\'s file stays' );

// A missing id does nothing, whether the hook passes it as 0 or the user is unknown.
account_fixture();
$failure = null;
try {
    do_action( 'delete_user', 0, null, null );
} catch ( RuntimeException $error ) {
    $failure = $error->getMessage();
}
erasure_assert( null === $failure && 7 === (int) $pdo->query( 'SELECT user_id FROM wp_iarf_lms_certificate_awards WHERE id = 1' )->fetchColumn() && 2 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_bp_friends' )->fetchColumn(), 'deleting with a missing id changes nothing' );

// A group that cannot finish keeps the account: the exception carries the message, and the groups after the failed one do not run.
account_fixture();
$GLOBALS['erasure_accounts'][7] = member_seven();
$GLOBALS['erasure_fail_sql'] = 'DELETE FROM wp_iarf_chat_participants';
$failure = null;
try {
    do_action( 'delete_user', 7, null, $GLOBALS['erasure_accounts'][7] );
} catch ( RuntimeException $error ) {
    $failure = $error->getMessage();
}
$GLOBALS['erasure_fail_sql'] = '';
erasure_assert( 'Member data could not be erased, so the account was not deleted.' === $failure, 'a group that cannot finish keeps the account, with a message' );
erasure_assert( 7 === (int) $pdo->query( 'SELECT user_id FROM wp_iarf_lms_certificate_awards WHERE id = 1' )->fetchColumn() && 1 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_bp_friends WHERE initiator_user_id = 7' )->fetchColumn(), 'the groups after the failed chat group do not run' );

// Sign-in identities: the identity eraser ends them, so an account deletion ends them, and a failure is reported.
IARF_Identity_Privacy::$forgotten = [];
$ended_identity = IARF_Privacy_Adapters::identity_erase( 7, 'member7@example.test', 1 );
erasure_assert( [ 7 ] === IARF_Identity_Privacy::$forgotten && empty( $ended_identity['failed'] ), 'the sign-in identities are ended by the identity eraser' );
IARF_Identity_Privacy::$fail = true;
$failed_identity = IARF_Privacy_Adapters::identity_erase( 7, '', 1 );
IARF_Identity_Privacy::$fail = false;
erasure_assert( true === $failed_identity['failed'] && [ 'Sign-in identities could not be erased.' ] === $failed_identity['messages'], 'sign-in identities that cannot be ended are a failure' );

// Activity translation work: the real eraser finds the member by e-mail. Without an e-mail nothing is looked up; a lookup that fails is a failure.
$GLOBALS['erasure_email_lookups'] = [];
$guarded = IARF_Privacy_Adapters::translation_erase( 7, '', 1, true );
erasure_assert( [] === $GLOBALS['erasure_email_lookups'] && empty( $guarded['failed'] ), 'without an e-mail the translation eraser is not called' );
$translated = IARF_Privacy_Adapters::translation_erase( 7, 'member7@example.test', 1 );
erasure_assert( [ 'member7@example.test' ] === $GLOBALS['erasure_email_lookups'] && true === $translated['done'] && false === $translated['failed'], 'activity translation work is found by the member\'s e-mail, which the translation eraser takes' );
$GLOBALS['erasure_email_lookup_fails'] = true;
$unreadable = IARF_Privacy_Adapters::translation_erase( 7, 'member7@example.test', 1 );
$GLOBALS['erasure_email_lookup_fails'] = false;
erasure_assert( true === $unreadable['failed'] && [ 'Activity translation work could not be erased.' ] === $unreadable['messages'], 'activity translation work that cannot be read is a failure' );

echo "Personal data erasure passed ({$GLOBALS['erasure_checks']} checks).\n";
