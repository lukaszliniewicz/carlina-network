<?php
/**
 * TR-23a: the translation-access service (one case per source in the access
 * table), bound invitations with an access end date, and the agent route's
 * records at the workflow seam are covered in lms_localization_noop_test.php.
 */
declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'HOUR_IN_SECONDS' ) ) define( 'HOUR_IN_SECONDS', 3600 );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );

final class WP_Error {
    public function __construct( private string $code, private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function absint( $value ): int { return abs( (int) $value ); }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function wp_salt( string $scheme = '' ): string { return str_repeat( 'access-test-salt-', 2 ); }
function current_time( $type, $gmt = false ): string { return gmdate( 'Y-m-d H:i:s' ); }
function get_current_user_id(): int { return (int) ( $GLOBALS['test_user'] ?? 0 ); }
function user_can( int $user_id, string $capability ): bool { return 'manage_options' === $capability && ! empty( $GLOBALS['test_staff'][ $user_id ] ); }
function get_user_meta( $user_id, $key = '', $single = false ) { return $GLOBALS['test_meta'][(int) $user_id][ $key ] ?? ''; }
function update_user_meta( $user_id, $key, $value ) { $GLOBALS['test_meta'][(int) $user_id][ $key ] = $value; return true; }
function apply_filters( $hook, $value, ...$args ) { return $GLOBALS['test_filters'][ $hook ] ?? $value; }
function get_userdata( $id ) {
    $id = (int) $id;
    if ( ! in_array( $id, $GLOBALS['test_users'] ?? [], true ) ) return null;
    return (object) [ 'ID' => $id, 'display_name' => 'User ' . $id, 'user_login' => 'user' . $id ];
}
function __( $text, $domain = null ) { return $text; }

$GLOBALS['test_staff'] = [ 1 => true ];
$GLOBALS['test_users'] = [ 1, 100, 201, 202, 206, 301, 302, 303, 304, 401, 402, 403, 404, 405 ];
$GLOBALS['test_meta'] = [];
// On example.org a ledger exists: an assignment entry lives only while it does.
$GLOBALS['test_filters'] = [
    'iarf_translation_review_ledger' => [
        'version' => 1,
        'live' => static fn( int $assignment_id, int $user_id ): bool => true,
    ],
];

final class Translation_Access_Test_DB {
    public string $prefix = 'wp_';
    public string $users = 'wp_users';
    public array $user_rows = [];
    public string $last_error = '';
    public int $insert_id = 0;
    public array $courses = [];
    public array $course_languages = [];
    public array $syllabus = [];
    public array $attachments = [];
    public array $invites = [];
    public array $grants = [];
    public array $columns = [];
    public array $last_args = [];
    public array $log = [];
    private array $sequences = [];

    public function prepare( string $query, ...$args ): string {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $this->last_args = array_values( $args );
        $index = 0;
        return (string) preg_replace_callback( '/%([isd])/i', function ( $m ) use ( $args, &$index ) {
            $value = $args[ $index++ ] ?? '';
            if ( 'i' === strtolower( $m[1] ) ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
            if ( 'd' === strtolower( $m[1] ) ) return (string) (int) $value;
            return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], (string) $value ) . "'";
        }, $query );
    }

    private function num( string $sql, string $pattern ) {
        return preg_match( $pattern, $sql, $m ) ? $m[1] : null;
    }

    public function get_var( string $sql ) {
        $this->log[] = $sql;
        $this->last_error = '';
        if ( str_contains( $sql, 'SHOW TABLES LIKE' ) ) {
            preg_match( "/'([^']+)'/", $sql, $m );
            $table = $m[1] ?? '';
            $known = [ 'iarf_lms_courses', 'iarf_lms_course_languages', 'iarf_lms_syllabus', 'iarf_lms_attachments', 'iarf_lms_translation_invites', 'iarf_lms_translation_grants', 'iarf_lms_localizations', 'iarf_content_languages' ];
            foreach ( $known as $suffix ) if ( str_ends_with( $table, $suffix ) ) return $table;
            return null;
        }
        if ( str_contains( $sql, 'SHOW COLUMNS FROM' ) ) {
            preg_match( '/SHOW COLUMNS FROM `([^`]+)` LIKE \'([^\']+)\'/', $sql, $m );
            $table = $m[1] ?? '';
            $column = $m[2] ?? '';
            return in_array( $column, $this->columns[ $table ] ?? [], true ) ? $column : null;
        }
        if ( str_contains( $sql, 'SELECT course_id FROM' ) && str_contains( $sql, 'iarf_lms_syllabus' ) ) {
            $id = (int) $this->num( $sql, '/WHERE id = (\d+)/' );
            foreach ( $this->syllabus as $row ) if ( (int) $row['id'] === $id ) return (string) $row['course_id'];
            return null;
        }
        if ( str_contains( $sql, 'recipient_user_id IS NULL' ) ) {
            $n = 0;
            foreach ( $this->invites as $row ) {
                if ( ! empty( $row['recipient_user_id'] ) || ! empty( $row['revoked_at'] ) ) continue;
                $status = $row['status'] ?? 'claimed';
                if ( 'claimed' === $status ) $n++;
                elseif ( 'pending' === $status && (string) ( $row['expires_at'] ?? '' ) > gmdate( 'Y-m-d H:i:s' ) ) $n++;
            }
            return (string) $n;
        }
        if ( str_contains( $sql, 'iarf_lms_translation_grants' ) && str_contains( $sql, 'COUNT(*)' ) ) {
            $invite_id = (int) $this->num( $sql, '/g\.invite_id = (\d+)/' );
            $user_id = (int) $this->num( $sql, '/g\.user_id = (\d+)/' );
            $invite = $this->invites[ $invite_id ] ?? null;
            if ( null !== $invite && str_contains( $sql, 'access_until' ) && ! empty( $invite['access_until'] ) && (string) $invite['access_until'] <= gmdate( 'Y-m-d H:i:s' ) ) return '0';
            foreach ( $this->grants as $grant ) {
                if ( (int) $grant['invite_id'] === $invite_id && (int) $grant['user_id'] === $user_id && empty( $grant['revoked_at'] ) ) return '1';
            }
            return '0';
        }
        if ( str_contains( $sql, 'iarf_lms_course_languages' ) && str_contains( $sql, 'COUNT(*)' ) ) {
            $course_id = (int) $this->num( $sql, '/course_id = (\d+)/' );
            $language = $this->num( $sql, "/language_code = '([^']*)'/" );
            foreach ( $this->course_languages as $row ) {
                if ( (int) $row['course_id'] === $course_id && ( null === $language || $row['language_code'] === $language ) ) return '1';
            }
            return '0';
        }
        if ( str_contains( $sql, 'iarf_content_languages' ) ) {
            $language = $this->num( $sql, "/language_code = '([^']*)'/" );
            return in_array( $language, [ 'en', 'pl', 'de', 'hu' ], true ) ? '1' : '0';
        }
        return null;
    }

    public function get_row( string $sql, $output = null ) {
        $this->log[] = $sql;
        $this->last_error = '';
        $convert = static fn( $row ) => 'ARRAY_A' === $output ? $row : (object) $row;
        if ( str_contains( $sql, 'FROM wp_iarf_lms_courses' ) ) {
            $id = (int) $this->num( $sql, '/WHERE id = (\d+)/' );
            return isset( $this->courses[ $id ] ) ? $convert( $this->courses[ $id ] ) : null;
        }
        if ( str_contains( $sql, 'FROM wp_iarf_lms_course_languages' ) || str_contains( $sql, 'iarf_lms_course_languages WHERE' ) ) {
            $course_id = (int) $this->num( $sql, '/course_id = (\d+)/' );
            $language = $this->num( $sql, "/language_code = '([^']*)'/" );
            foreach ( $this->course_languages as $row ) {
                if ( (int) $row['course_id'] === $course_id && $row['language_code'] === $language ) return $convert( $row );
            }
            return null;
        }
        if ( str_contains( $sql, 'iarf_lms_translation_invites' ) ) {
            if ( preg_match( "/token_hash = '([^']+)'/", $sql, $m ) ) {
                foreach ( $this->invites as $row ) if ( $row['token_hash'] === $m[1] ) return $convert( $row );
                return null;
            }
            if ( str_contains( $sql, 'idempotency_key_hash' ) ) {
                $creator = (int) $this->num( $sql, '/created_by_user_id = (\d+)/' );
                preg_match( "/idempotency_key_hash = '([^']+)'/", $sql, $m );
                foreach ( $this->invites as $row ) {
                    if ( (int) $row['created_by_user_id'] === $creator && ( $row['idempotency_key_hash'] ?? '' ) === ( $m[1] ?? '' ) ) return $convert( $row );
                }
                return null;
            }
            $id = (int) $this->num( $sql, '/id = (\d+)/' );
            foreach ( $this->invites as $row ) if ( (int) $row['id'] === $id ) return $convert( $row );
            return null;
        }
        return null;
    }

    /** Joined grant rows (grants + their invites) as the readers see them. */
    private function joined_grants( string $sql ): array {
        $course_id = $this->num( $sql, '/g\.course_id = (\d+)/' );
        $language = $this->num( $sql, "/g\.language_code = '([^']*)'/" );
        $user_id = $this->num( $sql, '/g\.user_id = (\d+)/' );
        $with_access_clause = str_contains( $sql, 'access_until' );
        $out = [];
        foreach ( $this->grants as $grant ) {
            $invite = $this->invites[ (int) $grant['invite_id'] ] ?? null;
            if ( null === $invite ) continue;
            if ( null !== $course_id && (int) $grant['course_id'] !== (int) $course_id ) continue;
            if ( null !== $language && $grant['language_code'] !== $language ) continue;
            if ( null !== $user_id && (int) $grant['user_id'] !== (int) $user_id ) continue;
            if ( ! empty( $grant['revoked_at'] ) || ! empty( $invite['revoked_at'] ) ) continue;
            if ( 'claimed' !== ( $invite['status'] ?? '' ) ) continue;
            // course_languages join: the language must still be a course target.
            $target = false;
            foreach ( $this->course_languages as $row ) {
                if ( (int) $row['course_id'] === (int) $grant['course_id'] && $row['language_code'] === $grant['language_code'] ) { $target = true; break; }
            }
            if ( ! $target ) continue;
            if ( $with_access_clause && ! empty( $invite['access_until'] ) && (string) $invite['access_until'] <= gmdate( 'Y-m-d H:i:s' ) ) continue;
            $out[] = array_merge( $grant, [ 'access_until' => $invite['access_until'] ?? null ] );
        }
        return $out;
    }

    public function get_col( string $sql ) {
        $this->log[] = $sql;
        $this->last_error = '';
        if ( str_contains( $sql, 'iarf_lms_translation_grants' ) ) {
            if ( str_contains( $sql, 'capabilities_json' ) ) {
                return array_map( static fn( $row ) => $row['capabilities_json'], $this->joined_grants( $sql ) );
            }
            return array_map( static fn( $row ) => (string) $row['course_id'], $this->joined_grants( $sql ) );
        }
        if ( str_contains( $sql, 'SELECT language_code FROM' ) && str_contains( $sql, 'iarf_lms_course_languages' ) ) {
            $course_id = (int) $this->num( $sql, '/course_id = (\d+)/' );
            $out = [];
            foreach ( $this->course_languages as $row ) if ( (int) $row['course_id'] === $course_id ) $out[] = $row['language_code'];
            return $out;
        }
        if ( str_contains( $sql, 'SELECT DISTINCT course_id FROM' ) && str_contains( $sql, 'iarf_lms_course_languages' ) ) {
            $translator = $this->num( $sql, '/translator_user_id = (\d+)/' );
            $reviewer = $this->num( $sql, '/reviewer_user_id = (\d+)/' );
            $out = [];
            foreach ( $this->course_languages as $row ) {
                if ( null !== $translator && (int) $row['translator_user_id'] === (int) $translator ) $out[] = (int) $row['course_id'];
                if ( null !== $reviewer && (int) $row['reviewer_user_id'] === (int) $reviewer ) $out[] = (int) $row['course_id'];
            }
            return array_map( 'strval', array_values( array_unique( $out ) ) );
        }
        if ( str_contains( $sql, 'FROM wp_iarf_lms_courses' ) && str_contains( $sql, 'manager_user_id' ) ) {
            $manager = (int) $this->num( $sql, '/manager_user_id = (\d+)/' );
            $instructor = (int) $this->num( $sql, '/instructor_id = (\d+)/' );
            $out = [];
            foreach ( $this->courses as $row ) {
                if ( (int) ( $row['manager_user_id'] ?? 0 ) === $manager || (int) ( $row['instructor_id'] ?? 0 ) === $instructor ) $out[] = (string) $row['id'];
            }
            return $out;
        }
        return [];
    }

    public function get_results( string $sql, $output = null ) {
        $this->log[] = $sql;
        $this->last_error = '';
        $convert = static function ( array $rows ) use ( $output ) {
            return 'ARRAY_A' === $output ? array_values( $rows ) : array_map( static fn( $row ) => (object) $row, array_values( $rows ) );
        };
        if ( str_contains( $sql, 'wp_users' ) ) {
            preg_match_all( '/\d+/', $sql, $matches );
            $ids = array_map( 'intval', $matches[0] ?? [] );
            return $convert( array_filter( $this->user_rows, static fn( $row ) => in_array( (int) $row['ID'], $ids, true ) ) );
        }
        if ( str_contains( $sql, 'iarf_lms_translation_grants' ) ) return $convert( $this->joined_grants( $sql ) );
        if ( str_contains( $sql, 'iarf_lms_syllabus' ) ) {
            $course_id = (int) $this->num( $sql, '/course_id = (\d+)/' );
            return $convert( array_filter( $this->syllabus, static fn( $row ) => (int) $row['course_id'] === $course_id ) );
        }
        if ( str_contains( $sql, 'iarf_lms_attachments' ) ) {
            $course_id = (int) $this->num( $sql, '/course_id = (\d+)/' );
            return $convert( array_filter( $this->attachments, static fn( $row ) => (int) $row['course_id'] === $course_id ) );
        }
        if ( str_contains( $sql, 'iarf_lms_translation_invites' ) ) {
            $course_id = (int) $this->num( $sql, '/course_id = (\d+)/' );
            $rows = array_filter( $this->invites, static fn( $row ) => (int) $row['course_id'] === $course_id );
            usort( $rows, static fn( $a, $b ) => ( (int) $b['id'] <=> (int) $a['id'] ) );
            return $convert( $rows );
        }
        return [];
    }

    public function insert( string $table, array $data ): int {
        $this->last_error = '';
        $store = match ( true ) {
            str_contains( $table, 'translation_invites' ) => 'invites',
            str_contains( $table, 'translation_grants' ) => 'grants',
            default => null,
        };
        if ( null === $store ) return 0;
        if ( 'invites' === $store ) {
            foreach ( $this->invites as $row ) {
                if ( $row['token_hash'] === $data['token_hash'] ) return 0;
                if ( ( $data['idempotency_key_hash'] ?? null ) && $row['created_by_user_id'] === $data['created_by_user_id'] && ( $row['idempotency_key_hash'] ?? '' ) === $data['idempotency_key_hash'] ) return 0;
            }
        }
        $id = ( $this->sequences[ $store ] = ( $this->sequences[ $store ] ?? 100 ) + 1 );
        $data = array_merge( [ 'id' => $id, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ], $data );
        $this->{$store}[ $id ] = $data;
        $this->insert_id = $id;
        return 1;
    }

    public function update( string $table, array $data, array $where ): int {
        $this->last_error = '';
        $store = match ( true ) {
            str_contains( $table, 'translation_invites' ) => 'invites',
            str_contains( $table, 'translation_grants' ) => 'grants',
            default => null,
        };
        if ( null === $store ) return 0;
        $affected = 0;
        foreach ( $this->{$store} as $id => $row ) {
            $matches = true;
            foreach ( $where as $key => $value ) {
                if ( ! array_key_exists( $key, $row ) || (string) $row[ $key ] !== (string) $value ) { $matches = false; break; }
            }
            if ( ! $matches ) continue;
            $changed = false;
            foreach ( $data as $key => $value ) if ( ( $row[ $key ] ?? null ) !== $value ) { $row[ $key ] = $value; $changed = true; }
            $this->{$store}[ $id ] = $row;
            if ( $changed ) $affected++;
        }
        return $affected;
    }

    public function query( string $sql ) {
        $this->last_error = '';
        if ( str_contains( $sql, 'START TRANSACTION' ) || str_contains( $sql, 'COMMIT' ) || str_contains( $sql, 'ROLLBACK' ) ) return 1;
        if ( str_contains( $sql, 'UPDATE' ) && str_contains( $sql, 'iarf_lms_translation_invites' ) && str_contains( $sql, 'expired' ) ) {
            foreach ( $this->invites as $id => $row ) {
                if ( 'pending' === $row['status'] && (string) $row['expires_at'] <= gmdate( 'Y-m-d H:i:s' ) ) $this->invites[ $id ]['status'] = 'expired';
            }
            return 1;
        }
        return 0;
    }
}

function access_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Translation access test failed: {$message}\n" );
        exit( 1 );
    }
}
function access_reset(): void {
    IARF_LMS_Translation_Access::reset_cache();
    IARF_LMS_DB_Installer::reset_translation_access_cache();
    IARF_Translation_Review_V1::reset_request_cache();
    $GLOBALS['test_meta'] = [];
}
function access_grant_meta( int $user_id, array $entries ): void {
    $grants = [];
    foreach ( $entries as $i => $entry ) {
        $grants[] = array_merge( [
            'id' => 'g' . str_pad( (string) ( $i + 1 ), 12, '0', STR_PAD_LEFT ),
            'language' => 'pl', 'role' => 'editor', 'scope' => [], 'expires_at' => null,
            'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z', 'granted_via' => 'person',
            'assignment' => null, 'note' => '',
        ], $entry );
    }
    $GLOBALS['test_meta'][ $user_id ]['iarf_translation_review_grants'] = json_encode( [ 'v' => 1, 'grants' => $grants ] );
}

$root = dirname( __DIR__ );
require_once $root . '/wp-content/plugins/iarf-network/inc/review-v1/class-translation-review-v1.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-translation-access.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-translation-invitation-service.php';

$db = new Translation_Access_Test_DB();
$GLOBALS['wpdb'] = $db;
$db->courses[11] = [ 'id' => 11, 'title' => 'Course', 'slug' => 'course', 'manager_user_id' => 100, 'instructor_id' => 0, 'source_language' => 'en', 'description' => '', 'content_revision' => 3, 'status' => 'published', 'published_revision_id' => 1, 'access_mode' => 'members' ];
$db->courses[12] = [ 'id' => 12, 'title' => 'Draft course', 'slug' => 'draft', 'manager_user_id' => 100, 'instructor_id' => 0, 'source_language' => 'en', 'description' => '', 'content_revision' => 1, 'status' => 'draft', 'access_mode' => 'members' ];
$db->courses[13] = [ 'id' => 13, 'title' => 'Enrolled course', 'slug' => 'enrolled', 'manager_user_id' => 100, 'instructor_id' => 0, 'source_language' => 'en', 'description' => '', 'content_revision' => 1, 'status' => 'published', 'published_revision_id' => 1, 'access_mode' => 'enrollment' ];
$db->course_languages = [
    [ 'course_id' => 11, 'language_code' => 'pl', 'translator_user_id' => 201, 'reviewer_user_id' => 202 ],
    [ 'course_id' => 11, 'language_code' => 'de', 'translator_user_id' => 206, 'reviewer_user_id' => 0 ],
    [ 'course_id' => 11, 'language_code' => 'hu', 'translator_user_id' => 206, 'reviewer_user_id' => 0 ],
    [ 'course_id' => 12, 'language_code' => 'pl', 'translator_user_id' => 207, 'reviewer_user_id' => 0 ],
    [ 'course_id' => 13, 'language_code' => 'pl', 'translator_user_id' => 0, 'reviewer_user_id' => 0 ],
];
$db->syllabus = [
    [ 'id' => 21, 'course_id' => 11, 'parent_id' => 0, 'title' => 'Session one', 'description' => '', 'sort_order' => 0 ],
    [ 'id' => 22, 'course_id' => 11, 'parent_id' => 0, 'title' => 'Session two', 'description' => '', 'sort_order' => 1 ],
    [ 'id' => 23, 'course_id' => 11, 'parent_id' => 21, 'title' => 'Occurrence', 'description' => '', 'sort_order' => 0 ],
];
$db->attachments = [
    [ 'id' => 31, 'course_id' => 11, 'syllabus_id' => 21, 'custom_title' => 'Material 31', 'description' => '', 'sort_order' => 0, 'library_item_id' => 0, 'library_sync_mode' => 'owned' ],
    [ 'id' => 32, 'course_id' => 11, 'syllabus_id' => 23, 'custom_title' => 'Material 32', 'description' => '', 'sort_order' => 0, 'library_item_id' => 0, 'library_sync_mode' => 'owned' ],
    [ 'id' => 33, 'course_id' => 11, 'syllabus_id' => 0, 'custom_title' => 'Material 33', 'description' => '', 'sort_order' => 0, 'library_item_id' => 0, 'library_sync_mode' => 'owned' ],
    [ 'id' => 34, 'course_id' => 11, 'syllabus_id' => 22, 'custom_title' => 'Material 34', 'description' => '', 'sort_order' => 0, 'library_item_id' => 0, 'library_sync_mode' => 'owned' ],
];
$db->columns = [
    'wp_iarf_lms_translation_invites' => [ 'recipient_user_id', 'access_until' ],
    'wp_iarf_lms_localizations' => [ 'reviewed_via' ],
];

$A = static fn( int $user, string $lang = 'pl' ) => IARF_LMS_Translation_Access::access( $user, 11, $lang );

/* Staff and course manager */
access_reset();
$a = $A( 1 );
access_assert( $a['read'] && 'all' === $a['save'] && 'all' === $a['submit'] && 'all' === $a['approve'] && $a['publish_course'], 'network staff may do everything' );
access_assert( in_array( 'network_staff', $a['sources'], true ), 'the staff source is recorded' );
$a = $A( 100 );
access_assert( $a['read'] && 'all' === $a['save'] && 'all' === $a['approve'] && $a['publish_course'] && in_array( 'course_manager', $a['sources'], true ), 'a course manager with no translator row may save, submit, approve and publish' );
access_assert( IARF_LMS_Translation_Access::can_save_entity( 100, 11, 'pl', 'syllabus', 22 ), 'the manager may save a session entity' );
access_assert( IARF_LMS_Translation_Access::can_submit_entity( 100, 11, 'pl', 'course', 11 ), 'the manager may submit' );
access_assert( IARF_LMS_Translation_Access::can_approve_entity( 100, 11, 'pl', 'attachment', 33 ), 'the manager may approve' );
access_assert( IARF_LMS_Translation_Access::can_publish_course( 100, 11 ), 'the manager may publish the course' );

/* Assigned translator and declared reviewer */
$a = $A( 201 );
access_assert( $a['read'] && 'all' === $a['save'] && 'all' === $a['submit'] && [] === $a['approve'] && ! $a['publish_course'], 'the assigned translator saves and submits but does not approve' );
access_assert( ! $A( 201, 'de' )['read'], 'the assigned translator gains nothing in another language' );
$a = $A( 202 );
access_assert( $a['read'] && [] === $a['save'] && [] === $a['submit'] && 'all' === $a['approve'] && ! $a['publish_course'], 'the declared reviewer reads and approves but does not save' );
access_assert( ! IARF_LMS_Translation_Access::can_save_entity( 202, 11, 'pl', 'course', 11 ), 'the declared reviewer may not save' );
access_assert( IARF_LMS_Translation_Access::can_approve_entity( 202, 11, 'pl', 'syllabus', 21 ), 'the declared reviewer may approve a session' );
access_assert( [ 'pl' ] === IARF_LMS_Translation_Access::read_languages( 11, 202 ) && [] === IARF_LMS_Translation_Access::save_languages( 11, 202 ), 'language lists follow the reviewer' );
access_assert( [ 'pl' ] === IARF_LMS_Translation_Access::save_languages( 11, 201 ), 'the translator language list' );
access_assert( [ 'de', 'hu' ] === IARF_LMS_Translation_Access::save_languages( 11, 206 ), 'a translator of two languages keeps both' );

/* Claimed invitation, in date */
$db->invites[501] = [
    'id' => 501, 'course_id' => 11, 'language_code' => 'pl', 'token_hash' => str_repeat( 'a', 64 ),
    'idempotency_key_hash' => str_repeat( 'b', 64 ), 'request_hash' => str_repeat( 'c', 64 ),
    'capabilities_json' => json_encode( [ 'target_translation' ] ), 'status' => 'claimed',
    'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ), 'recipient_user_id' => 301,
    'access_until' => gmdate( 'Y-m-d H:i:s', time() + 86400 ),
    'created_by_user_id' => 100, 'created_at' => gmdate( 'Y-m-d H:i:s' ),
    'claimed_by_user_id' => 301, 'claimed_at' => gmdate( 'Y-m-d H:i:s' ), 'revoked_by_user_id' => 0, 'revoked_at' => null,
];
$db->grants[601] = [
    'id' => 601, 'invite_id' => 501, 'course_id' => 11, 'language_code' => 'pl', 'user_id' => 301,
    'capabilities_json' => json_encode( [ 'target_translation' ] ), 'granted_by_user_id' => 100,
    'granted_at' => gmdate( 'Y-m-d H:i:s' ), 'revoked_by_user_id' => 0, 'revoked_at' => null,
];
access_reset();
$a = $A( 301 );
access_assert( $a['read'] && 'all' === $a['save'] && 'all' === $a['submit'] && [] === $a['approve'] && in_array( 'invitation', $a['sources'], true ), 'a claimed in-date invitation saves like a translator (past link expiry does not matter)' );
access_assert( [ 'pl' ] === IARF_LMS_Translation_Access::read_languages( 11, 301 ), 'an invitation for Polish reads the Polish text only' );
access_assert( ! $A( 301, 'de' )['read'] && ! $A( 301, 'hu' )['read'], 'an invitation for Polish opens no German or Hungarian track' );
$db->invites[501]['access_until'] = gmdate( 'Y-m-d H:i:s', time() - 3600 );
access_reset();
access_assert( ! $A( 301 )['read'], 'the invitation stops granting access at its access end date' );
$db->invites[501]['access_until'] = gmdate( 'Y-m-d H:i:s', time() + 86400 );

/* An old unbound invitation still works and is counted as an open link */
$db->invites[502] = array_merge( $db->invites[501], [
    'id' => 502, 'token_hash' => str_repeat( 'd', 64 ), 'idempotency_key_hash' => str_repeat( 'e', 64 ),
    'recipient_user_id' => null, 'access_until' => null, 'claimed_by_user_id' => 304,
] );
$db->grants[602] = array_merge( $db->grants[601], [ 'id' => 602, 'invite_id' => 502, 'user_id' => 304 ] );
access_reset();
access_assert( $A( 304 )['read'], 'an old unbound invitation without an end date still grants access' );
$invitations = new IARF_LMS_Translation_Invitation_Service();
$db->invites[503] = array_merge( $db->invites[501], [
    'id' => 503, 'token_hash' => str_repeat( '2', 64 ), 'idempotency_key_hash' => str_repeat( '3', 64 ),
    'status' => 'pending', 'recipient_user_id' => null, 'access_until' => null,
    'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ), 'claimed_by_user_id' => 0, 'claimed_at' => null,
] );
$db->invites[504] = array_merge( $db->invites[502], [
    'id' => 504, 'token_hash' => str_repeat( '4', 64 ), 'idempotency_key_hash' => str_repeat( '5', 64 ),
    'status' => 'claimed', 'revoked_at' => gmdate( 'Y-m-d H:i:s' ),
] );
access_assert( 1 === (int) $invitations->count_open_link_invitations(), 'only live unbound invitations are counted open links' );

/* Shared grants through the vendored helper */
access_grant_meta( 401, [ [ 'role' => 'editor', 'scope' => [ 'owner' => 'network', 'refs' => [ 'course.11' ] ] ] ] );
$a = $A( 401 );
access_assert( $a['read'] && 'all' === $a['save'] && 'all' === $a['approve'] && 'all' === $a['submit'] && ! $a['publish_course'], 'a shared editor grant on the course saves and approves everything in it' );

access_grant_meta( 402, [ [ 'role' => 'editor', 'scope' => [ 'owner' => 'network', 'refs' => [ 'session.21' ] ] ] ] );
$a = $A( 402 );
$expected_session_keys = [ 'attachment:31', 'attachment:32', 'syllabus:21', 'syllabus:23' ];
sort( $expected_session_keys, SORT_STRING );
access_assert( $a['read'] && $expected_session_keys === $a['save'], 'a session editor grant saves exactly its session entities (occurrence and its attachments included)' );
access_assert( $expected_session_keys === $a['approve'] && $expected_session_keys === $a['submit'], 'the session grant submits and approves the same entities' );
access_assert( IARF_LMS_Translation_Access::can_save_entity( 402, 11, 'pl', 'syllabus', 21 ), 'the session grant saves its own session' );
access_assert( ! IARF_LMS_Translation_Access::can_save_entity( 402, 11, 'pl', 'syllabus', 22 ), 'the session grant is refused on another session' );
access_assert( ! IARF_LMS_Translation_Access::can_save_entity( 402, 11, 'pl', 'course', 11 ), 'the session grant is refused on the course entity' );
access_assert( ! IARF_LMS_Translation_Access::can_save_entity( 402, 11, 'pl', 'attachment', 33 ), 'the session grant is refused on a course-wide attachment' );
access_assert( in_array( 'syllabus:21', (array) $a['read_entities'], true ) && ! in_array( 'course:11', (array) $a['read_entities'], true ) && ! in_array( 'syllabus:22', (array) $a['read_entities'], true ), 'the session grant reads only its own session working entities' );
access_assert( ! $A( 402, 'de' )['read'], 'a Polish session grant gains nothing in German' );

access_grant_meta( 403, [ [ 'role' => 'reviewer', 'scope' => [ 'owner' => 'network', 'refs' => [ 'session.22' ] ], 'assignment' => 55 ] ] );
$a = $A( 403 );
access_assert( $a['read'] && is_array( $a['save'] ) && in_array( 'syllabus:22', $a['save'], true ) && [] === $a['approve'], 'a reviewer grant with an assignment saves inside what they took' );

access_grant_meta( 404, [ [ 'role' => 'reviewer', 'scope' => [] ] ] );
$a = $A( 404 );
access_assert( $a['read'] && [] === $a['save'] && [] === $a['submit'], 'a reviewer grant without an assignment reads but may not save' );

access_grant_meta( 405, [ [ 'role' => 'editor', 'scope' => [], 'expires_at' => '2020-01-01T00:00:00Z' ] ] );
access_assert( ! $A( 405 )['read'], 'an expired shared grant is honoured by the helper' );

/* The reviewer-work check needs a covering editor entry, not any editor role */
$GLOBALS['test_filters'] = [];
access_reset();
access_grant_meta( 450, [
    [ 'role' => 'reviewer', 'scope' => [ 'owner' => 'network', 'kind' => 'course' ] ],
    [ 'role' => 'editor', 'scope' => [ 'owner' => 'network', 'refs' => [ 'activity.9' ] ] ],
] );
access_assert( [] === $A( 450 )['save'], 'an editor grant elsewhere does not let a reviewer save without an assignment' );
access_reset();
access_grant_meta( 450, [
    [ 'role' => 'reviewer', 'scope' => [ 'owner' => 'network', 'kind' => 'course' ] ],
    [ 'role' => 'editor', 'scope' => [ 'owner' => 'network', 'refs' => [ 'course.11' ] ] ],
] );
access_assert( 'all' === $A( 450 )['save'], 'a covering editor entry still saves' );
$GLOBALS['test_filters'] = [
    'iarf_translation_review_ledger' => [
        'version' => 1,
        'live' => static fn( int $assignment_id, int $user_id ): bool => true,
    ],
];
access_reset();

/* A shared grant alone never opens a course the person may not view */
access_grant_meta( 404, [ [ 'role' => 'reviewer', 'scope' => [] ] ] );
access_assert( $A( 404 )['read'], 'the scope-wide reviewer reads the published members course they may view' );
access_assert( ! IARF_LMS_Translation_Access::access( 404, 12, 'pl' )['read'], 'the scope-wide reviewer gets nothing for an unpublished course' );
access_assert( ! IARF_LMS_Translation_Access::access( 404, 13, 'pl' )['read'], 'the scope-wide reviewer gets nothing for a restricted course they may not view' );
access_assert( IARF_LMS_Translation_Access::access( 207, 12, 'pl' )['read'], 'the assigned translator of the draft course still reads it' );
access_assert( IARF_LMS_Translation_Access::access( 100, 12, 'pl' )['read'], 'the manager of the draft course still reads it' );

/* Invitation lifecycle: binding, end date, defaults and caps */
$service = new IARF_LMS_Translation_Invitation_Service();
$created = $service->create( 11, 'pl', [], 168, 100, 'access-test-key-0001', [
    'recipient_user_id' => 302,
    'access_until' => gmdate( 'Y-m-d H:i:s', time() + 10 * 86400 ),
] );
access_assert( ! is_wp_error( $created ) && ! empty( $created['token'] ), 'a bound invitation can be created' );
access_assert( 302 === (int) $created['invite']['recipient_user_id'] && ! empty( $created['invite']['access_until'] ), 'the created invitation stores its recipient and end date' );
$refused = $service->claim( $created['token'], 303 );
access_assert( is_wp_error( $refused ) && 'translation_invite_recipient_required' === $refused->get_error_code() && 403 === $refused->get_error_data()['status'], 'someone else cannot claim a bound invitation' );
access_assert( ! str_contains( $refused->get_error_message(), '302' ) && ! str_contains( $refused->get_error_message(), 'User' ), 'the refusal does not name the recipient' );
$claimed = $service->claim( $created['token'], 302 );
access_assert( ! is_wp_error( $claimed ) && 11 === (int) ( $claimed['course_id'] ?? 0 ), 'the named recipient can claim' );
access_reset();
access_assert( $A( 302 )['read'], 'the claimed bound invitation grants access' );

$created_default = $service->create( 11, 'de', [], 168, 100, 'access-test-key-0002', [ 'recipient_user_id' => 302 ] );
access_assert( ! is_wp_error( $created_default ), 'an invitation without an explicit end date can be created' );
$empty_db_invite = end( $db->invites );
$until = strtotime( (string) $empty_db_invite['access_until'] . ' UTC' );
access_assert( $until > time() + 29 * 86400 && $until < time() + 31 * 86400, 'the access end date defaults to thirty days' );

$created_capped = $service->create( 11, 'de', [], 168, 100, 'access-test-key-0003', [
    'recipient_user_id' => 302,
    'access_until' => gmdate( 'Y-m-d H:i:s', time() + 900 * 86400 ),
] );
access_assert( is_wp_error( $created_capped ) && 'translation_invite_access_until_invalid' === $created_capped->get_error_code() && 400 === $created_capped->get_error_data()['status'] && 'access_until' === ( $created_capped->get_error_data()['field'] ?? null ), 'an access end date beyond 365 days is refused naming the field' );

// An empty access_until is not sent: the thirty-day default is stored.
$created_empty = $service->create( 11, 'de', [], 168, 100, 'access-test-key-0005', [
    'recipient_user_id' => 302,
    'access_until' => '',
] );
access_assert( ! is_wp_error( $created_empty ), 'an empty access end date was refused' );
$empty_db_invite = end( $db->invites );
access_assert( ! empty( $empty_db_invite['access_until'] ), 'an empty access end date stored no end date' );
$until_empty = strtotime( (string) $empty_db_invite['access_until'] . ' UTC' );
access_assert( $until_empty > time() + 29 * 86400 && $until_empty < time() + 31 * 86400, 'an empty access end date did not take the thirty-day default' );
foreach ( [ 'not-a-date', gmdate( 'Y-m-d H:i:s', time() - 3600 ) ] as $bad_until ) {
    $refused_until = $service->create( 11, 'de', [], 168, 100, 'access-test-key-bad-' . substr( hash( 'sha256', $bad_until ), 0, 6 ), [
        'recipient_user_id' => 302,
        'access_until' => $bad_until,
    ] );
    access_assert( is_wp_error( $refused_until ) && 'translation_invite_access_until_invalid' === $refused_until->get_error_code() && 'access_until' === ( $refused_until->get_error_data()['field'] ?? null ), 'an unparsable or past access end date is refused naming the field' );
}

// A same-key retry with the default end date replays a second later.
$retry_first = $service->create( 11, 'pl', [], 168, 100, 'access-test-key-retry', [ 'recipient_user_id' => 302 ] );
access_assert( ! is_wp_error( $retry_first ), 'the first invitation for the retry case was refused' );
sleep( 1 );
$retry_second = $service->create( 11, 'pl', [], 168, 100, 'access-test-key-retry', [ 'recipient_user_id' => 302 ] );
access_assert( ! is_wp_error( $retry_second ) && ! empty( $retry_second['idempotent'] ) && $retry_second['invite']['id'] === $retry_first['invite']['id'], 'a same-key retry with the default end date did not replay' );

/* A claim after the access end date is refused */
$db->invites[509] = [
    'id' => 509, 'course_id' => 11, 'language_code' => 'pl', 'token_hash' => hash( 'sha256', str_repeat( 'x', 43 ) ),
    'idempotency_key_hash' => str_repeat( 'f', 64 ), 'request_hash' => str_repeat( '1', 64 ),
    'capabilities_json' => json_encode( [ 'target_translation' ] ), 'status' => 'pending',
    'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 86400 ), 'recipient_user_id' => 302,
    'access_until' => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
    'created_by_user_id' => 100, 'created_at' => gmdate( 'Y-m-d H:i:s' ),
    'claimed_by_user_id' => 0, 'claimed_at' => null, 'revoked_by_user_id' => 0, 'revoked_at' => null,
];
$ended = $service->claim( str_repeat( 'x', 43 ), 302 );
access_assert( is_wp_error( $ended ) && 'translation_invite_access_ended' === $ended->get_error_code(), 'a claim after the access end date is refused' );

/* Old schema: without the columns, bound details are ignored, old access stands */
$db->columns = [];
access_reset();
access_assert( $A( 304 )['read'], 'without the access columns an old claimed invitation still grants access' );
$legacy = $service->create( 11, 'pl', [], 168, 100, 'access-test-key-0004', [ 'recipient_user_id' => 302 ] );
access_assert( ! is_wp_error( $legacy ), 'creating on the old schema still works (columns ignored)' );
$legacy_row = end( $db->invites );
access_assert( ! isset( $legacy_row['recipient_user_id'] ), 'no recipient column is written before the migration step' );
$db->columns = [
    'wp_iarf_lms_translation_invites' => [ 'recipient_user_id', 'access_until' ],
    'wp_iarf_lms_localizations' => [ 'reviewed_via' ],
];

/* An activity-kind grant covers no course (R3) */
access_grant_meta( 470, [ [ 'role' => 'editor', 'scope' => [ 'owner' => 'network', 'kind' => 'activity' ] ] ] );
$catalogue_470 = IARF_LMS_Translation_Access::catalogue_access( 470 );
access_assert( [] === $catalogue_470['all_languages'] && ! isset( $catalogue_470['courses'][11] ), 'an activity-kind grant names no course in the catalogue map' );
access_assert( ! $A( 470 )['read'], 'an activity-kind grant reads no course' );

/* A date-only end on day 365 itself is accepted (R6) */
$day_365 = $service->create( 11, 'pl', [], 168, 100, 'access-test-key-0365', [
    'recipient_user_id' => 302,
    'access_until' => gmdate( 'Y-m-d', time() + 365 * 86400 ),
] );
access_assert( ! is_wp_error( $day_365 ), 'a date-only access end on day 365 was refused' );
$day_366 = $service->create( 11, 'pl', [], 168, 100, 'access-test-key-0366', [
    'recipient_user_id' => 302,
    'access_until' => gmdate( 'Y-m-d', time() + 366 * 86400 ),
] );
access_assert( is_wp_error( $day_366 ) && 'translation_invite_access_until_invalid' === $day_366->get_error_code(), 'a date-only access end on day 366 was accepted' );

/* The create route refuses (503) until the access columns exist */
if ( ! function_exists( 'rest_ensure_response' ) ) {
    function rest_ensure_response( $value ) { return $value; }
}
final class Translation_Access_Request implements ArrayAccess {
    public function __construct( private array $params = [], private array $route = [] ) {}
    public function get_json_params() { return $this->params; }
    public function get_header( $name ) { return 'route-access-test-key-99'; }
    public function get_param( $name ) { return $this->params[ $name ] ?? $this->route[ $name ] ?? null; }
    public function offsetExists( mixed $offset ): bool { return isset( $this->route[ $offset ] ); }
    public function offsetGet( mixed $offset ): mixed { return $this->route[ $offset ] ?? null; }
    public function offsetSet( mixed $offset, mixed $value ): void { $this->route[ $offset ] = $value; }
    public function offsetUnset( mixed $offset ): void { unset( $this->route[ $offset ] ); }
}
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';
$controller = ( new ReflectionClass( 'IARF_LMS_API_Controller' ) )->newInstanceWithoutConstructor();
$service_property = new ReflectionProperty( 'IARF_LMS_API_Controller', 'translation_invitation_service' );
$service_property->setAccessible( true );
$service_property->setValue( $controller, new IARF_LMS_Translation_Invitation_Service() );
$GLOBALS['test_user'] = 100;
$route_request = new Translation_Access_Request(
    [ 'language' => 'pl', 'recipient_user_id' => 302, 'access_until' => gmdate( 'Y-m-d H:i:s', time() + 86400 ) ],
    [ 'id' => 11 ]
);
IARF_LMS_DB_Installer::reset_translation_access_cache();
$ok_route = $controller->create_translation_invitation( $route_request );
access_assert( ! is_wp_error( $ok_route ), 'the create route refuses while the access columns exist: ' . ( is_wp_error( $ok_route ) ? $ok_route->get_error_code() . ' ' . $ok_route->get_error_message() : 'ok' ) );
$db->columns = [];
IARF_LMS_DB_Installer::reset_translation_access_cache();
$pending_route = $controller->create_translation_invitation( $route_request );
access_assert( is_wp_error( $pending_route ) && 'translation_access_schema_pending' === $pending_route->get_error_code() && 503 === $pending_route->get_error_data()['status'], 'the create route does not answer 503 schema-pending before the migration step' );
$db->columns = [
    'wp_iarf_lms_translation_invites' => [ 'recipient_user_id', 'access_until' ],
    'wp_iarf_lms_localizations' => [ 'reviewed_via' ],
];
IARF_LMS_DB_Installer::reset_translation_access_cache();

/* Session-grant read filtering on the localizations list (S3) */
if ( ! function_exists( 'current_user_can' ) ) {
    function current_user_can( $capability ): bool { return user_can( get_current_user_id(), $capability ); }
}
final class Translation_Access_Localization_Stub {
    public array $rows = [];
    public function get_localizations( $course_id, $filters = [], $include_working = false ) { return $this->rows; }
    public function get_source_entities( $course_id ) { return []; }
}
final class Translation_Access_Course_Stub {
    public function get_course_record( $course_id ) {
        return (object) [ 'id' => (int) $course_id, 'manager_user_id' => 100, 'instructor_id' => 0, 'source_language' => 'en', 'content_revision' => 3, 'status' => 'published', 'published_revision_id' => 1, 'access_mode' => 'members' ];
    }
}
$loc_property = new ReflectionProperty( 'IARF_LMS_API_Controller', 'localization_service' );
$loc_property->setAccessible( true );
$loc_stub = new Translation_Access_Localization_Stub();
$db->user_rows = [
    [ 'ID' => 201, 'display_name' => 'Translator One' ],
    [ 'ID' => 202, 'display_name' => 'Reviewer Two' ],
];
$loc_stub->rows = [
    [ 'entity_type' => 'course', 'entity_id' => 11, 'language_code' => 'pl', 'language' => 'pl', 'title' => 'Course pl', 'translator_user_id' => 201, 'reviewer_user_id' => 202 ],
    [ 'entity_type' => 'syllabus', 'entity_id' => 21, 'language_code' => 'pl', 'language' => 'pl', 'title' => 'Session 21 pl', 'translator_user_id' => 201, 'reviewer_user_id' => 202 ],
    [ 'entity_type' => 'syllabus', 'entity_id' => 22, 'language_code' => 'pl', 'language' => 'pl', 'title' => 'Session 22 pl', 'translator_user_id' => 0, 'reviewer_user_id' => 0 ],
];
$loc_property->setValue( $controller, $loc_stub );
$course_property = new ReflectionProperty( 'IARF_LMS_API_Controller', 'course_service' );
$course_property->setAccessible( true );
$course_property->setValue( $controller, new Translation_Access_Course_Stub() );
access_reset();
access_grant_meta( 402, [ [ 'role' => 'editor', 'scope' => [ 'owner' => 'network', 'refs' => [ 'session.21' ] ] ] ] );
$GLOBALS['test_user'] = 402;
$session_read = $controller->get_localizations( new Translation_Access_Request( [ 'language' => 'pl' ], [ 'id' => 11 ] ) );
$session_keys = array_map( static fn( $row ) => $row['entity_type'] . ':' . $row['entity_id'], is_array( $session_read ) ? ( $session_read['localizations'] ?? [] ) : [] );
access_assert( [ 'syllabus:21' ] === $session_keys, 'a session grant holder sees only their session working translation' );
$GLOBALS['test_user'] = 100;
$manager_read = $controller->get_localizations( new Translation_Access_Request( [ 'language' => 'pl' ], [ 'id' => 11 ] ) );
$manager_keys = array_map( static fn( $row ) => $row['entity_type'] . ':' . $row['entity_id'], is_array( $manager_read ) ? ( $manager_read['localizations'] ?? [] ) : [] );
access_assert( [ 'course:11', 'syllabus:21', 'syllabus:22' ] === $manager_keys, 'the manager still sees every working translation' );
// Actor names ride on the working payload, resolved in one users query.
access_assert( 'Translator One' === ( $manager_read['localizations'][0]['translator_name'] ?? null ) && 'Reviewer Two' === ( $manager_read['localizations'][0]['reviewer_name'] ?? null ), 'working rows did not carry translator and approver names' );
access_assert( array_key_exists( 'translator_name', $manager_read['localizations'][2] ) && null === $manager_read['localizations'][2]['translator_name'], 'an unassigned actor gained a name' );
$user_queries = array_filter( $db->log ?? [], static fn( $sql ) => str_contains( (string) $sql, 'wp_users' ) );
access_assert( 2 === count( $user_queries ), 'actor names were not resolved in one query per read' );

/* Subtitle write routes require save on the path entity (N7) */
access_reset();
access_grant_meta( 402, [ [ 'role' => 'editor', 'scope' => [ 'owner' => 'network', 'refs' => [ 'session.21' ] ] ] ] );
$subtitle_write = static function ( int $user, string $entity_type, int $entity_id ) use ( $controller ) {
    $GLOBALS['test_user'] = $user;
    return $controller->check_subtitle_workspace_write_permission(
        new Translation_Access_Request(
            [ 'language' => 'pl', 'entity_type' => $entity_type, 'entity_id' => $entity_id ],
            [ 'id' => 11 ]
        )
    );
};
access_assert( true === $subtitle_write( 402, 'syllabus', 21 ), 'a session grant holder may save subtitles in their own session' );
access_assert( is_wp_error( $subtitle_write( 402, 'syllabus', 22 ) ), 'a session grant holder may not save subtitles in another session' );
access_assert( true === $subtitle_write( 201, 'syllabus', 22 ), 'the assigned translator may save subtitles anywhere in the language' );
access_assert( is_wp_error( $subtitle_write( 202, 'syllabus', 21 ) ), 'the declared reviewer may not save subtitles' );

/* The translation workspace endpoint filters units to the session (R2) */
access_reset();
access_grant_meta( 402, [ [ 'role' => 'editor', 'scope' => [ 'owner' => 'network', 'refs' => [ 'session.21' ] ] ] ] );
$workspace_service = new IARF_LMS_Localization_Service();
$workspace = $workspace_service->get_translation_workspace( 11, 'pl', [], 402 );
access_assert( is_array( $workspace ), 'the workspace read failed for the session holder: ' . ( is_wp_error( $workspace ) ? $workspace->get_error_code() : '' ) );
$workspace_keys = array_map( static fn( $unit ) => $unit['entity_type'] . ':' . $unit['entity_id'], $workspace['units'] ?? [] );
sort( $workspace_keys, SORT_STRING );
access_assert( [ 'attachment:31', 'attachment:32', 'syllabus:21', 'syllabus:23' ] === $workspace_keys, 'the workspace lists only the session grant holder units' );
$workspace_manager = $workspace_service->get_translation_workspace( 11, 'pl', [], 100 );
access_assert( is_array( $workspace_manager ) && 8 === count( $workspace_manager['units'] ?? [] ), 'the manager workspace still lists every unit' );
// The single-unit filter still honours read_entities: the session holder
// gets their own session by id and nothing for the other session.
$workspace_one = $workspace_service->get_translation_workspace( 11, 'pl', [ 'entity_type' => 'syllabus', 'entity_id' => 21 ], 402 );
access_assert( is_array( $workspace_one ) && 1 === count( $workspace_one['units'] ?? [] ) && 'syllabus' === $workspace_one['units'][0]['entity_type'] && 21 === (int) $workspace_one['units'][0]['entity_id'], 'the entity_id filter did not return the one readable unit' );
$workspace_other = $workspace_service->get_translation_workspace( 11, 'pl', [ 'entity_type' => 'syllabus', 'entity_id' => 22 ], 402 );
access_assert( is_array( $workspace_other ) && 0 === count( $workspace_other['units'] ?? [] ), 'the entity_id filter leaked a unit outside read_entities' );

/* An invitation past its access end date is refused by the permission
 * callback itself, not only by the access answer. */
$db->invites[501]['access_until'] = gmdate( 'Y-m-d H:i:s', time() - 3600 );
access_reset();
$GLOBALS['test_user'] = 301;
$expired_callback = $controller->check_translation_permission(
    new Translation_Access_Request( [ 'language' => 'pl' ], [ 'id' => 11 ] )
);
access_assert( is_wp_error( $expired_callback ) && 'forbidden' === $expired_callback->get_error_code() && 403 === $expired_callback->get_error_data()['status'], 'an invitation holder past access_until must be refused by check_translation_permission' );
$db->invites[501]['access_until'] = gmdate( 'Y-m-d H:i:s', time() + 86400 );
access_reset();
$live_callback = $controller->check_translation_permission(
    new Translation_Access_Request( [ 'language' => 'pl' ], [ 'id' => 11 ] )
);
access_assert( true === $live_callback, 'the same invitation holder in date must pass check_translation_permission' );

/* A guest is refused by the callback on every deferring route. The
 * kernel's anonymous branch would allow a guest whenever the callback
 * authorised, so this refusal is the only barrier. */
if ( ! function_exists( 'is_user_logged_in' ) ) {
    function is_user_logged_in(): bool { return (int) ( $GLOBALS['test_user'] ?? 0 ) > 0; }
}
$guest_routes = [
    [ 'check_translation_permission', [ 'language' => 'pl' ], [ 'id' => 11 ] ],
    [ 'check_translation_permission', [ 'language' => 'pl' ], [ 'id' => 11 ] ],
    [ 'check_translation_permission', [ 'language' => 'pl' ], [ 'id' => 11 ] ],
    [ 'check_subtitle_workspace_permission', [ 'language' => 'pl', 'entity_type' => 'syllabus', 'entity_id' => 21 ], [ 'id' => 11 ] ],
    [ 'check_subtitle_workspace_write_permission', [ 'language' => 'pl', 'entity_type' => 'syllabus', 'entity_id' => 21 ], [ 'id' => 11 ] ],
    [ 'check_subtitle_workspace_write_permission', [ 'language' => 'pl', 'entity_type' => 'syllabus', 'entity_id' => 21 ], [ 'id' => 11 ] ],
    [ 'check_translation_permission', [ 'language' => 'pl', 'entity_type' => 'course', 'entity_id' => 11 ], [ 'id' => 11 ] ],
    [ 'check_translation_permission', [ 'language' => 'pl', 'entity_type' => 'course', 'entity_id' => 11 ], [ 'id' => 11 ] ],
    [ 'check_source_subtitle_revision_permission', [ 'target_language' => 'pl', 'track_id' => 1, 'source_id' => 1 ], [ 'id' => 11 ] ],
    [ 'check_page_translation_permission', [ 'language' => 'pl' ], [ 'id' => 11, 'page_id' => 21 ] ],
    [ 'check_page_translation_permission', [ 'language' => 'pl' ], [ 'id' => 11, 'page_id' => 21 ] ],
    [ 'check_page_translation_permission', [ 'language' => 'pl' ], [ 'id' => 11, 'page_id' => 21 ] ],
    [ 'check_page_translation_permission', [ 'language' => 'pl' ], [ 'id' => 11, 'page_id' => 21 ] ],
    [ 'check_page_translation_permission', [ 'language' => 'pl' ], [ 'id' => 11, 'page_id' => 21 ] ],
    [ 'check_page_translation_permission', [ 'language' => 'pl' ], [ 'id' => 11 ] ],
    [ 'check_page_translation_permission', [ 'language' => 'pl' ], [ 'id' => 11 ] ],
];
access_assert( 16 === count( $guest_routes ), 'the guest loop must cover each of the 16 deferring routes' );
foreach ( $guest_routes as $index => [ $method, $params, $route ] ) {
    access_reset();
    $GLOBALS['test_user'] = 0;
    $guest_result = $controller->{$method}( new Translation_Access_Request( $params, $route ) );
    access_assert( is_wp_error( $guest_result ), "a guest must be refused by {$method} (route " . ( $index + 1 ) . ')' );
}
$GLOBALS['test_user'] = 100;

/* A person with no shared grant: the table checks happen once for the request, however many languages they open. */
$show_tables = static fn( array $log ): int => count( array_filter( $log, static fn( $sql ) => str_contains( (string) $sql, 'SHOW TABLES' ) ) );
IARF_LMS_Translation_Access::reset_cache();
$db->log = [];
IARF_LMS_Translation_Access::access( 499, 11, 'pl' );
$one_language = $show_tables( $db->log );
IARF_LMS_Translation_Access::reset_cache();
$db->log = [];
foreach ( [ 'pl', 'de', 'fr', 'it', 'es' ] as $language ) {
    IARF_LMS_Translation_Access::access( 499, 11, $language );
}
$five_languages = $show_tables( $db->log );
access_assert( $one_language > 0, 'the table readiness checks did not run for one language' );
access_assert( $five_languages === $one_language, "five languages ran {$five_languages} table checks; one language ran {$one_language}" );

echo "LMS translation access test passed.\n";
