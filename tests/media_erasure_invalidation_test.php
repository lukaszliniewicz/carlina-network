<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
const DAY_IN_SECONDS = 86400;
$GLOBALS['media_erasure_transients'] = [];
function get_transient( string $key ) { return $GLOBALS['media_erasure_transients'][ $key ] ?? false; }
function set_transient( string $key, $value, int $expiration = 0 ): bool { $GLOBALS['media_erasure_transients'][ $key ] = $value; return true; }
function delete_transient( string $key ): bool { unset( $GLOBALS['media_erasure_transients'][ $key ] ); return true; }
function apply_filters( string $hook, $value, ...$args ) { return $value; }
function media_erase_for( string $email, int $page = 1 ): array {
    $user = get_user_by( 'email', $email );
    return IARF_Media_Privacy::erase_media( $user ? (int) $user->ID : 0, $email, $page );
}

function media_export_for( string $email, int $page = 1 ): array {
    $user = get_user_by( 'email', $email );
    return IARF_Media_Privacy::export_media( $user ? (int) $user->ID : 0, $email, $page );
}

function iarf_network_name(): string { return 'IARF Network'; }
define( 'ARRAY_A', 'ARRAY_A' );

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function __( $text, $domain = '' ) {
    return $text;
}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

$GLOBALS['media_erasure_avatar_present'] = false;
$GLOBALS['media_erasure_avatar_delete_works'] = true;
$GLOBALS['media_erasure_avatar_calls'] = [];

function bp_get_user_has_avatar( $user_id ) {
    return ! empty( $GLOBALS['media_erasure_avatar_present'] );
}

function bp_core_delete_existing_avatar( $args ) {
    $GLOBALS['media_erasure_avatar_calls'][] = $args;
    if ( empty( $GLOBALS['media_erasure_avatar_delete_works'] ) ) return false;
    $GLOBALS['media_erasure_avatar_present'] = false;
    return true;
}

$GLOBALS['media_erasure_uploads'] = sys_get_temp_dir() . '/media-erasure-' . getmypid();
register_shutdown_function( static function () {
    foreach ( [ '/avatars/11/history/*', '/avatars/11/*' ] as $files ) {
        foreach ( glob( $GLOBALS['media_erasure_uploads'] . $files ) as $file ) is_dir( $file ) ? rmdir( $file ) : unlink( $file );
    }
    foreach ( [ '/avatars/11', '/avatars', '' ] as $folder ) @rmdir( $GLOBALS['media_erasure_uploads'] . $folder );
} );

function bp_core_avatar_upload_path() {
    return $GLOBALS['media_erasure_uploads'];
}

function wp_delete_file( $file ) {
    if ( empty( $GLOBALS['media_erasure_earlier_stays'] ) ) unlink( $file );
}

function bp_core_fetch_avatar( $args ) {
    return 'https://example.test/avatar/' . (int) $args['item_id'];
}

function absint( $value ) {
    return abs( (int) $value );
}

$GLOBALS['media_erasure_meta'] = [];
$GLOBALS['media_erasure_cover_present'] = null;
$GLOBALS['media_erasure_cover_erase'] = [ false, false ];
$GLOBALS['media_erasure_cover_erase_calls'] = [];

function get_user_meta( $user_id, $key, $single = true ) {
    return $GLOBALS['media_erasure_meta'][ (int) $user_id ][ $key ] ?? '';
}

function delete_user_meta( $user_id, $key ) {
    if ( ! isset( $GLOBALS['media_erasure_meta'][ (int) $user_id ][ $key ] ) ) return false;
    unset( $GLOBALS['media_erasure_meta'][ (int) $user_id ][ $key ] );
    return true;
}

final class IARF_Profile_Cover_Picture_Service {
    public static function present( $owner_id, $stored, $viewer_id ) {
        return $GLOBALS['media_erasure_cover_present'];
    }
    public static function erase_picture( $owner_id ) {
        $GLOBALS['media_erasure_cover_erase_calls'][] = (int) $owner_id;
        $result = $GLOBALS['media_erasure_cover_erase'];
        if ( $result[0] ) unset( $GLOBALS['media_erasure_meta'][ (int) $owner_id ]['iarf_profile_cover_picture'] );
        return $result;
    }
}

function user_can( $user_id, $capability ) {
    unset( $user_id, $capability );
    return false;
}

function get_user_by( $field, $value ) {
    return 'email' === $field && 'person@example.test' === $value ? (object) [ 'ID' => 11 ] : false;
}

function clean_post_cache( $post_id ) {
    $GLOBALS['media_erasure_cleaned_posts'][] = (int) $post_id;
}

final class Iarf_Media_Erasure_Test_Wpdb {
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $comments = 'wp_comments';
    public string $last_error = '';
    public int $read_queries = 0;
    public array $objects = [];
    public array $references = [];
    public array $variants = [];
    public array $posts_rows = [];
    public array $queries = [];
    public array $clean_tables;
    public ?string $fail_update_table = null;
    public ?int $fail_bump_id = null;
    public ?string $fail_read_fragment = null;
    public $autocommit = 1;
    public bool $error_suppression = false;
    public bool $transaction_open = false;
    public bool $fail_commit = false;
    public bool $commit_stays_active = false;
    public bool $fail_rollback = false;
    public ?int $diagnostic_code = null;
    public ?array $transaction_snapshot = null;

    public function __construct() {
        $this->clean_tables = [ 'wp_iarf_media_objects', 'wp_iarf_media_references', 'wp_iarf_media_variants' ];
        $this->objects = [
            1 => [ 'id' => 1, 'uuid' => '11111111-1111-4111-8111-111111111111', 'legacy_attachment_id' => 501, 'owner_user_id' => 11, 'kind' => 'app_media', 'original_name' => 'first.jpg', 'mime_type' => 'image/jpeg', 'bytes' => 100, 'checksum_sha256' => str_repeat( 'a', 64 ), 'storage_driver' => 'local', 'storage_key' => 'objects/first', 'state' => 'ready', 'source_generation' => 2, 'policy_generation' => 4, 'metadata' => '{"owner":"private"}' ],
            2 => [ 'id' => 2, 'uuid' => '22222222-2222-4222-8222-222222222222', 'legacy_attachment_id' => 502, 'owner_user_id' => 33, 'kind' => 'app_media', 'original_name' => 'shared.jpg', 'mime_type' => 'image/jpeg', 'bytes' => 200, 'checksum_sha256' => str_repeat( 'b', 64 ), 'storage_driver' => 'local', 'storage_key' => 'objects/shared', 'state' => 'ready', 'source_generation' => 3, 'policy_generation' => 1, 'metadata' => '{"keep":"other"}' ],
            3 => [ 'id' => 3, 'uuid' => '33333333-3333-4333-8333-333333333333', 'legacy_attachment_id' => 503, 'owner_user_id' => 33, 'kind' => 'app_media', 'original_name' => 'unrelated.jpg', 'mime_type' => 'image/jpeg', 'bytes' => 300, 'checksum_sha256' => str_repeat( 'c', 64 ), 'storage_driver' => 'local', 'storage_key' => 'objects/unrelated', 'state' => 'ready', 'source_generation' => 1, 'policy_generation' => 1, 'metadata' => '{"unrelated":true}' ],
        ];
        $this->references = [
            [ 'id' => 11, 'object_id' => 1, 'reference_type' => 'user_library', 'reference_id' => 11, 'reference_sub_id' => 0, 'role' => 'master', 'visibility' => 'user_private', 'owner_user_id' => 11, 'group_id' => 0 ],
            [ 'id' => 12, 'object_id' => 1, 'reference_type' => 'activity', 'reference_id' => 81, 'reference_sub_id' => 0, 'role' => 'attachment', 'visibility' => 'public', 'owner_user_id' => 11, 'group_id' => 0 ],
            [ 'id' => 13, 'object_id' => 1, 'reference_type' => 'user_library', 'reference_id' => 22, 'reference_sub_id' => 0, 'role' => 'shared', 'visibility' => 'user_private', 'owner_user_id' => 22, 'group_id' => 0 ],
            [ 'id' => 21, 'object_id' => 2, 'reference_type' => 'user_library', 'reference_id' => 11, 'reference_sub_id' => 0, 'role' => 'master', 'visibility' => 'user_private', 'owner_user_id' => 11, 'group_id' => 0 ],
            [ 'id' => 22, 'object_id' => 2, 'reference_type' => 'user_library', 'reference_id' => 22, 'reference_sub_id' => 0, 'role' => 'shared', 'visibility' => 'user_private', 'owner_user_id' => 22, 'group_id' => 0 ],
        ];
        $this->variants = [
            [ 'id' => 31, 'object_id' => 1, 'profile' => 'thumb', 'state' => 'ready', 'source_generation' => 2, 'checksum_sha256' => str_repeat( 'd', 64 ), 'storage_driver' => 'local', 'storage_key' => 'objects/first-thumb', 'mime_type' => 'image/webp' ],
            [ 'id' => 32, 'object_id' => 2, 'profile' => 'thumb', 'state' => 'ready', 'source_generation' => 3, 'checksum_sha256' => str_repeat( 'e', 64 ), 'storage_driver' => 'local', 'storage_key' => 'objects/shared-thumb', 'mime_type' => 'image/webp' ],
            [ 'id' => 33, 'object_id' => 3, 'profile' => 'thumb', 'state' => 'ready', 'source_generation' => 1, 'checksum_sha256' => str_repeat( 'f', 64 ), 'storage_driver' => 'local', 'storage_key' => 'objects/unrelated-thumb', 'mime_type' => 'image/webp' ],
        ];
        $this->posts_rows = [
            [ 'ID' => 501, 'post_type' => 'attachment', 'post_author' => 11 ],
            [ 'ID' => 502, 'post_type' => 'attachment', 'post_author' => 22 ],
            [ 'ID' => 999, 'post_type' => 'page', 'post_author' => 11 ],
        ];
        $this->objects[1]['created_at'] = '2026-12-20 08:00:00';
    }

    public function prepare( $query, ...$args ) {
        if ( in_array( $query, [ 'SAVEPOINT %i', 'RELEASE SAVEPOINT %i' ], true ) ) {
            $identifier = (string) ( $args[0] ?? '' );
            return str_replace( '%i', '`' . str_replace( '`', '``', $identifier ) . '`', (string) $query );
        }
        return [ 'query' => (string) $query, 'args' => $args ];
    }

    public function suppress_errors( $suppress = true ): bool {
        $previous = $this->error_suppression;
        $this->error_suppression = (bool) $suppress;
        return $previous;
    }

    public function open_outer_transaction(): void {
        if ( $this->transaction_open ) throw new RuntimeException( 'An outer transaction is already open.' );
        $this->transaction_snapshot = $this->snapshot_rows();
        $this->transaction_open = true;
    }

    public function snapshot_rows(): array {
        return [ $this->objects, $this->references, $this->variants, $this->posts_rows ];
    }

    public function esc_like( $value ) {
        return (string) $value;
    }

    public function get_col( $prepared ) {
        $this->last_error = '';
        $sql = (string) $prepared['query'];
        $args = (array) $prepared['args'];
        // The member's own objects after a given id, in id order, as the media erasure pages through them.
        if ( str_contains( $sql, 'SELECT id FROM wp_iarf_media_objects WHERE owner_user_id = %d AND id > %d' ) ) {
            $owner = (int) $args[0];
            $after = (int) $args[1];
            $ids = [];
            foreach ( $this->objects as $object ) {
                if ( (int) $object['owner_user_id'] === $owner && (int) $object['id'] > $after && ! in_array( $object['kind'], [ 'user_avatar', 'user_avatar_master', 'profile_cover' ], true ) ) {
                    $ids[] = (string) $object['id'];
                }
            }
            sort( $ids, SORT_NUMERIC );
            return array_slice( $ids, 0, 500 );
        }
        return [];
    }

    public function get_var( $prepared ) {
        $this->last_error = '';
        $this->read_queries++;
        if ( 'SELECT @@session.autocommit' === $prepared ) return $this->autocommit;
        $sql = (string) $prepared['query'];
        if ( str_contains( $sql, 'SHOW TABLES LIKE %s' ) ) {
            $table = (string) ( $prepared['args'][0] ?? '' );
            return in_array( $table, $this->clean_tables, true ) ? $table : null;
        }
        $owner = (int) ( $prepared['args'][0] ?? 0 );
        if ( str_contains( $sql, 'SELECT COUNT(*) FROM wp_iarf_media_objects WHERE owner_user_id = %d AND kind NOT IN' ) ) {
            return (string) count( array_filter( $this->objects, static fn( array $object ): bool => (int) ( $object['owner_user_id'] ?? 0 ) === $owner && ! in_array( $object['kind'] ?? '', [ 'user_avatar', 'user_avatar_master', 'profile_cover' ], true ) ) );
        }
        if ( str_contains( $sql, 'SELECT COUNT(*) FROM wp_iarf_media_references WHERE owner_user_id = %d' ) ) {
            return (string) count( array_filter( $this->references, static fn( array $reference ): bool => (int) ( $reference['owner_user_id'] ?? 0 ) === $owner ) );
        }
        if ( str_contains( $sql, 'SELECT COUNT(*) FROM wp_posts WHERE post_type = %s AND post_author = %d' ) ) return '0';
        return null;
    }

    public function get_results( $prepared, $output = null ) {
        unset( $output );
        $this->read_queries++;
        $this->last_error = '';
        $sql = (string) $prepared['query'];
        $args = (array) $prepared['args'];
        if ( null !== $this->fail_read_fragment && str_contains( $sql, $this->fail_read_fragment ) ) {
            $this->last_error = 'Injected media read failure.';
            return null;
        }
        if ( str_contains( $sql, 'SELECT DISTINCT media.id' ) ) {
            $owner_id = (int) ( $args[0] ?? 0 );
            $reference_owner_id = (int) ( $args[1] ?? 0 );
            $ids = [];
            foreach ( $this->objects as $object ) {
                $referenced_owner = false;
                foreach ( $this->references as $reference ) {
                    if ( (int) $reference['object_id'] === (int) $object['id'] && (int) $reference['owner_user_id'] === $reference_owner_id ) {
                        $referenced_owner = true;
                        break;
                    }
                }
                if ( (int) $object['owner_user_id'] === $owner_id || $referenced_owner ) $ids[] = [ 'id' => (int) $object['id'] ];
            }
            return $ids;
        }
        if ( str_contains( $sql, 'FROM wp_iarf_media_objects' ) && str_contains( $sql, 'owner_user_id = %d' ) && str_contains( $sql, 'ORDER BY id ASC' ) ) {
            $rows = array_values( array_filter( $this->objects, static fn( array $row ): bool => (int) $row['owner_user_id'] === (int) $args[0] ) );
            $limit = (int) ( $args[1] ?? 100 );
            $offset = (int) ( $args[2] ?? 0 );
            return array_slice( $rows, $offset, $limit );
        }
        if ( str_contains( $sql, 'FROM wp_iarf_media_references' ) && str_contains( $sql, 'owner_user_id = %d' ) && str_contains( $sql, 'ORDER BY id ASC' ) ) {
            $rows = array_values( array_filter( $this->references, static fn( array $row ): bool => (int) $row['owner_user_id'] === (int) $args[0] ) );
            $limit = (int) ( $args[1] ?? 100 );
            $offset = (int) ( $args[2] ?? 0 );
            return array_slice( $rows, $offset, $limit );
        }
        if ( str_contains( $sql, 'SELECT ID FROM wp_posts' ) ) {
            return array_values( array_map(
                static fn( array $post ): array => [ 'ID' => (int) $post['ID'] ],
                array_filter( $this->posts_rows, static fn( array $post ): bool => $post['post_type'] === $args[0] && (int) $post['post_author'] === (int) $args[1] )
            ) );
        }
        if ( str_contains( $sql, 'SELECT * FROM wp_iarf_media_references' ) && str_contains( $sql, 'WHERE object_id = %d' ) ) {
            return array_values( array_filter( $this->references, static fn( array $row ): bool => (int) $row['object_id'] === (int) $args[0] ) );
        }
        if ( str_contains( $sql, 'SELECT * FROM wp_iarf_media_variants' ) ) {
            return array_values( array_filter( $this->variants, static fn( array $row ): bool => (int) $row['object_id'] === (int) $args[0] && $row['profile'] === $args[1] ) );
        }
        throw new RuntimeException( 'Unexpected media erasure result query: ' . $sql );
    }

    public function get_row( $prepared, $output = null ) {
        unset( $output );
        $this->read_queries++;
        $this->last_error = '';
        if ( 'SHOW ERRORS LIMIT 1' === $prepared ) {
            return null === $this->diagnostic_code ? [] : [ 'Code' => $this->diagnostic_code ];
        }
        $sql = (string) $prepared['query'];
        $args = (array) $prepared['args'];
        if ( str_contains( $sql, 'wp_iarf_media_objects' ) ) {
            foreach ( $this->objects as $row ) {
                if ( str_contains( $sql, 'WHERE id = %d' ) && (int) $row['id'] === (int) $args[0] ) return $row;
                if ( str_contains( $sql, 'WHERE uuid = %s' ) && $row['uuid'] === $args[0] ) return $row;
                if ( str_contains( $sql, 'WHERE legacy_attachment_id = %d' ) && (int) $row['legacy_attachment_id'] === (int) $args[0] ) return $row;
            }
            return null;
        }
        if ( str_contains( $sql, 'wp_iarf_media_variants' ) ) {
            foreach ( $this->variants as $row ) {
                if ( (int) $row['object_id'] === (int) $args[0] && $row['profile'] === $args[1] ) return $row;
            }
            return null;
        }
        throw new RuntimeException( 'Unexpected media erasure row query: ' . $sql );
    }

    public function update( $table, $data, $where ) {
        if ( $this->fail_update_table === $table ) {
            $this->last_error = 'Injected media write failure.';
            return false;
        }
        $rows =& $this->table_rows( $table );
        $count = 0;
        foreach ( $rows as &$row ) {
            $matches = true;
            foreach ( (array) $where as $key => $value ) {
                if ( ! array_key_exists( $key, $row ) || (string) $row[ $key ] !== (string) $value ) {
                    $matches = false;
                    break;
                }
            }
            if ( $matches ) {
                $row = array_merge( $row, (array) $data );
                $count++;
            }
        }
        unset( $row );
        return $count;
    }

    public function query( $prepared ) {
        $sql = is_array( $prepared ) ? (string) $prepared['query'] : (string) $prepared;
        $args = is_array( $prepared ) ? (array) $prepared['args'] : [];
        $this->queries[] = $sql;
        $this->last_error = '';
        $this->diagnostic_code = null;
        if ( preg_match( '/^SAVEPOINT `?iarf_course_lifecycle_probe_[a-f0-9]+`?$/', $sql ) ) return 0;
        if ( preg_match( '/^RELEASE SAVEPOINT `?iarf_course_lifecycle_probe_[a-f0-9]+`?$/', $sql ) ) {
            if ( ! $this->transaction_open ) {
                $this->last_error = 'SAVEPOINT does not exist.';
                $this->diagnostic_code = 1305;
                return false;
            }
            return 0;
        }
        if ( 'START TRANSACTION' === $sql ) {
            // A nested start replaces the snapshot to model MySQL's implicit
            // commit boundary. The caller must reject active outer state first.
            $this->transaction_snapshot = $this->snapshot_rows();
            $this->transaction_open = true;
            return 0;
        }
        if ( 'COMMIT AND NO CHAIN NO RELEASE' === $sql ) {
            if ( $this->fail_commit ) {
                $this->last_error = 'Injected commit failure.';
                if ( ! $this->commit_stays_active ) {
                    $this->transaction_snapshot = null;
                    $this->transaction_open = false;
                }
                return false;
            }
            $this->transaction_snapshot = null;
            $this->transaction_open = false;
            return 0;
        }
        if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $sql ) {
            if ( $this->fail_rollback ) {
                $this->last_error = 'Injected rollback failure.';
                return false;
            }
            if ( null !== $this->transaction_snapshot ) {
                [ $this->objects, $this->references, $this->variants, $this->posts_rows ] = $this->transaction_snapshot;
                $this->transaction_snapshot = null;
            }
            $this->transaction_open = false;
            return 0;
        }
        if ( str_contains( $sql, 'UPDATE wp_iarf_media_objects SET policy_generation = policy_generation + 1, updated_at = %s WHERE id = %d' ) ) {
            $object_id = (int) ( $args[1] ?? 0 );
            if ( $this->fail_bump_id === $object_id ) {
                $this->last_error = 'Injected policy generation failure.';
                return false;
            }
            if ( ! isset( $this->objects[ $object_id ] ) ) return 0;
            $this->objects[ $object_id ]['policy_generation']++;
            return 1;
        }
        if ( str_contains( $sql, 'UPDATE wp_iarf_media_objects' ) && str_contains( $sql, 'SET owner_user_id = 0, original_name = %s, metadata = NULL' ) ) {
            if ( $this->fail_update_table === 'wp_iarf_media_objects' ) {
                $this->last_error = 'Injected media write failure.';
                return false;
            }
            $count = 0;
            foreach ( $this->objects as &$object ) {
                if ( (int) $object['owner_user_id'] === (int) $args[2] && ! str_contains( $sql, "'{$object['kind']}'" ) ) {
                    $object['owner_user_id'] = 0;
                    $object['original_name'] = (string) $args[0];
                    $object['metadata'] = null;
                    $object['updated_at'] = (string) $args[1];
                    $count++;
                }
            }
            unset( $object );
            return $count;
        }
        throw new RuntimeException( 'Unexpected media erasure query: ' . $sql );
    }

    private function &table_rows( $table ) {
        if ( 'wp_iarf_media_references' === $table ) return $this->references;
        if ( 'wp_posts' === $table ) return $this->posts_rows;
        throw new RuntimeException( 'Unexpected media update table: ' . $table );
    }
}

function media_erasure_fixture(): Iarf_Media_Erasure_Test_Wpdb {
    $wpdb = new Iarf_Media_Erasure_Test_Wpdb();
    $GLOBALS['wpdb'] = $wpdb;
    $GLOBALS['media_erasure_cleaned_posts'] = [];
    $GLOBALS['media_erasure_avatar_present'] = false;
    $GLOBALS['media_erasure_avatar_delete_works'] = true;
    $GLOBALS['media_erasure_avatar_calls'] = [];
    $GLOBALS['media_erasure_meta'] = [];
    $GLOBALS['media_erasure_cover_present'] = null;
    $GLOBALS['media_erasure_cover_erase'] = [ false, false ];
    $GLOBALS['media_erasure_cover_erase_calls'] = [];
    foreach ( [ 1, 2, 3 ] as $object_id ) IARF_Media_Registry::release_request_cache_for_object( $object_id );
    return $wpdb;
}

function media_erasure_prime_caches( Iarf_Media_Erasure_Test_Wpdb $wpdb ): void {
    unset( $wpdb );
    foreach ( [
        [ 'id' => 1, 'uuid' => '11111111-1111-4111-8111-111111111111', 'attachment' => 501 ],
        [ 'id' => 2, 'uuid' => '22222222-2222-4222-8222-222222222222', 'attachment' => 502 ],
    ] as $identity ) {
        IARF_Media_Registry::get_object_by_uuid( $identity['uuid'] );
        IARF_Media_Registry::get_object_by_attachment_id( $identity['attachment'] );
        IARF_Media_Registry::get_references( $identity['id'] );
        IARF_Media_Registry::get_variant( $identity['id'], 'thumb' );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-registry.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-access-policy.php';
final class IARF_User_Avatar_Media_Service {
    public static array $answer = [ false, false ];
    public static function erase_copies( int $user_id ): array { return 11 === $user_id ? self::$answer : [ false, false ]; }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-object-removal.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/class-events-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/privacy/class-personal-data-lifecycle.php';

// The attachment address that a kept attachment takes in place of its file name (WordPress supplies it in production).
function home_url( string $path = '' ): string {
    return 'https://example.test' . $path;
}

$failures = [];
$assert = static function ( bool $condition, string $message ) use ( &$failures ): void {
    if ( ! $condition ) $failures[] = $message;
};

$wpdb = media_erasure_fixture();
media_erasure_prime_caches( $wpdb );
media_erase_for( 'person@example.test', 1 );
$wpdb->queries = [];
$page_two = media_erase_for( 'person@example.test', 2 );
$assert( false === $page_two['items_removed'] && false === $page_two['items_retained'] && true === $page_two['done'], 'A later call finds nothing left and changes nothing.' );
$assert( ! in_array( 'START TRANSACTION', $wpdb->queries, true ), 'A later call with nothing left opens no erasure transaction.' );

$active_outer_db = media_erasure_fixture();
media_erasure_prime_caches( $active_outer_db );
$active_outer_db->open_outer_transaction();
$active_outer_db->objects[3]['metadata'] = '{"outer":"uncommitted"}';
$outer_rows_before = $active_outer_db->snapshot_rows();
$outer_snapshot_before = $active_outer_db->transaction_snapshot;
$active_outer_result = media_erase_for( 'person@example.test' );
$assert( [ false, true, true, [ 'Media anonymization could not be completed. Please retry.' ] ] === [ $active_outer_result['items_removed'], $active_outer_result['items_retained'], $active_outer_result['done'], $active_outer_result['messages'] ], 'An active caller transaction must receive the existing generic failure result.' );
$assert( true === $active_outer_db->transaction_open && $outer_snapshot_before === $active_outer_db->transaction_snapshot && $outer_rows_before === $active_outer_db->snapshot_rows(), 'An active caller transaction must remain open with its snapshot and pending changes untouched.' );
$assert( [] === array_values( array_intersect( [ 'START TRANSACTION', 'COMMIT AND NO CHAIN NO RELEASE', 'ROLLBACK AND NO CHAIN NO RELEASE' ], $active_outer_db->queries ) ), 'An active caller transaction must not receive start, commit, or rollback controls.' );
$assert( false === $active_outer_db->error_suppression && '' === $active_outer_db->last_error, 'The active-state probe must restore database error suppression and diagnostics.' );

$unknown_state_db = media_erasure_fixture();
media_erasure_prime_caches( $unknown_state_db );
$unknown_state_db->autocommit = 0;
$unknown_rows_before = $unknown_state_db->snapshot_rows();
$unknown_state_result = media_erase_for( 'person@example.test' );
$assert( [ false, true, true, [ 'Media anonymization could not be completed. Please retry.' ] ] === [ $unknown_state_result['items_removed'], $unknown_state_result['items_retained'], $unknown_state_result['done'], $unknown_state_result['messages'] ], 'An unknown caller transaction state must receive the existing generic failure result.' );
$assert( [] === $unknown_state_db->queries && $unknown_rows_before === $unknown_state_db->snapshot_rows(), 'An unknown state must cause zero transaction controls or data writes.' );
$assert( false === $unknown_state_db->error_suppression && '' === $unknown_state_db->last_error, 'An unknown-state refusal must leave database diagnostics and error suppression clean.' );

$leftover_db = media_erasure_fixture();
$leftover_db->objects[1]['kind'] = 'profile_cover';
media_erase_for( 'person@example.test' );
$assert( 11 === (int) $leftover_db->objects[1]['owner_user_id'], 'A picture whose files could not be deleted must still be found by its owner next time.' );

$wpdb = media_erasure_fixture();
media_erasure_prime_caches( $wpdb );
$result = media_erase_for( 'person@example.test' );
$assert( true === $result['items_removed'] && true === $result['items_retained'] && true === $result['done'], 'Successful media anonymization must report retained shared media.' );
$assert( [ 'Referenced media files were retained to avoid breaking shared conversations, meetings, and learning content; owner attribution and file metadata were anonymized.' ] === $result['messages'], 'Successful media erasure text must remain unchanged.' );
$assert( in_array( 'START TRANSACTION', $wpdb->queries, true ) && in_array( 'COMMIT AND NO CHAIN NO RELEASE', $wpdb->queries, true ) && ! in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $wpdb->queries, true ) && false === $wpdb->transaction_open, 'Successful anonymization must use checked transaction controls and finish idle.' );
$assert( 0 === (int) $wpdb->objects[1]['owner_user_id'] && 'redacted' === $wpdb->objects[1]['original_name'] && null === $wpdb->objects[1]['metadata'], 'The former object owner, name, and metadata must be anonymized.' );
$assert( isset( $wpdb->objects[1]['updated_at'] ) && abs( strtotime( $wpdb->objects[1]['updated_at'] . ' UTC' ) - time() ) <= 5, 'Anonymization stamps updated_at with the UTC time.' );
$assert( 5 === (int) $wpdb->objects[1]['policy_generation'] && 2 === (int) $wpdb->objects[2]['policy_generation'], 'Every object owned by the user or referenced by the user must receive a policy generation bump.' );
$assert( 'objects/first' === $wpdb->objects[1]['storage_key'] && 'objects/shared' === $wpdb->objects[2]['storage_key'], 'Anonymization must retain canonical storage references.' );
$assert( 'public' === $wpdb->references[1]['visibility'] && 0 === (int) $wpdb->references[1]['owner_user_id'], 'Shared public visibility must remain while the erased owner attribution is cleared.' );
$assert( 22 === (int) $wpdb->references[2]['owner_user_id'] && 0 === (int) $wpdb->references[3]['owner_user_id'] && 22 === (int) $wpdb->references[4]['owner_user_id'], 'Unrelated grants must survive and the erased private owner grant must be removed.' );
$assert( 0 === (int) $wpdb->posts_rows[0]['post_author'] && 22 === (int) $wpdb->posts_rows[1]['post_author'] && 11 === (int) $wpdb->posts_rows[2]['post_author'], 'Only attachments authored by the erased user must be anonymized.' );
$assert( [ 501 ] === $GLOBALS['media_erasure_cleaned_posts'], 'Successful author changes must clean the affected attachment post cache.' );
$assert( $wpdb->variants[0]['storage_key'] === 'objects/first-thumb' && $wpdb->variants[1]['storage_key'] === 'objects/shared-thumb', 'Variants and retained bytes must remain untouched.' );
$fresh_first = IARF_Media_Registry::get_object_by_uuid( '11111111-1111-4111-8111-111111111111' );
$fresh_second = IARF_Media_Registry::get_object_by_uuid( '22222222-2222-4222-8222-222222222222' );
$assert( 0 === $fresh_first['owner_user_id'] && 'redacted' === $fresh_first['original_name'] && 5 === $fresh_first['policy_generation'], 'Immediate UUID reads must observe the anonymized object and bumped generation.' );
$assert( 2 === $fresh_second['policy_generation'], 'Immediate UUID reads must refresh the reference-owned object generation.' );
$assert( 3 === count( IARF_Media_Registry::get_references( 1 ) ) && 2 === count( IARF_Media_Registry::get_references( 2 ) ), 'Immediate reference reads must reflect erasure while retaining every reference row.' );
$private_refs = IARF_Media_Registry::get_references( 2 );
$assert( ! IARF_Media_Access_Policy::can_view_object( $fresh_second, $private_refs, 11 ), 'A former private reference owner must lose access after owner attribution is cleared.' );
$assert( IARF_Media_Access_Policy::can_view_object( $fresh_second, $private_refs, 22 ), 'An unrelated owner grant must continue to authorize access.' );

$write_failure_db = media_erasure_fixture();
media_erasure_prime_caches( $write_failure_db );
$write_failure_db->fail_update_table = 'wp_iarf_media_references';
$write_failure = media_erase_for( 'person@example.test' );
$assert( [ false, true, true, [ 'Media anonymization could not be completed. Please retry.' ] ] === [ $write_failure['items_removed'], $write_failure['items_retained'], $write_failure['done'], $write_failure['messages'] ], 'A failed anonymization write must return the approved generic error result.' );
$assert( in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $write_failure_db->queries, true ) && false === $write_failure_db->transaction_open && 11 === (int) $write_failure_db->objects[1]['owner_user_id'], 'A failed write must roll back prior anonymization writes and verify an idle connection.' );
$write_reads_before = $write_failure_db->read_queries;
$write_fresh = IARF_Media_Registry::get_object_by_uuid( '11111111-1111-4111-8111-111111111111' );
$assert( $write_failure_db->read_queries > $write_reads_before && 11 === $write_fresh['owner_user_id'] && 'first.jpg' === $write_fresh['original_name'], 'Rollback must release cached aliases so immediate reads see restored data.' );
$assert( [] === $GLOBALS['media_erasure_cleaned_posts'], 'Failed anonymization must not clean post caches as if the transaction committed.' );

$bump_failure_db = media_erasure_fixture();
media_erasure_prime_caches( $bump_failure_db );
$bump_failure_db->fail_bump_id = 2;
$bump_failure = media_erase_for( 'person@example.test' );
$assert( [ false, true, true, [ 'Media anonymization could not be completed. Please retry.' ] ] === [ $bump_failure['items_removed'], $bump_failure['items_retained'], $bump_failure['done'], $bump_failure['messages'] ], 'A failed policy generation bump must return the approved generic error result.' );
$assert( in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $bump_failure_db->queries, true ) && false === $bump_failure_db->transaction_open && 11 === (int) $bump_failure_db->objects[1]['owner_user_id'] && 4 === (int) $bump_failure_db->objects[1]['policy_generation'], 'A failed policy generation bump must roll back the whole anonymization and verify an idle connection.' );
$bump_reads_before = $bump_failure_db->read_queries;
$bump_fresh = IARF_Media_Registry::get_object_by_uuid( '22222222-2222-4222-8222-222222222222' );
$assert( $bump_failure_db->read_queries > $bump_reads_before && 1 === $bump_fresh['policy_generation'] && 33 === $bump_fresh['owner_user_id'], 'Bump rollback must release aliases for a fresh restored read.' );
$assert( 11 === (int) $bump_failure_db->references[0]['owner_user_id'] && [] === $GLOBALS['media_erasure_cleaned_posts'], 'Bump rollback must restore grants and skip post-cache cleanup.' );

$commit_failure_db = media_erasure_fixture();
media_erasure_prime_caches( $commit_failure_db );
$commit_failure_db->fail_commit = true;
$commit_failure_db->commit_stays_active = true;
$commit_failure = media_erase_for( 'person@example.test' );
$assert( [ false, true, true, [ 'Media anonymization could not be completed. Please retry.' ] ] === [ $commit_failure['items_removed'], $commit_failure['items_retained'], $commit_failure['done'], $commit_failure['messages'] ], 'A failed commit must never report successful anonymization.' );
$assert( in_array( 'COMMIT AND NO CHAIN NO RELEASE', $commit_failure_db->queries, true ) && in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $commit_failure_db->queries, true ) && false === $commit_failure_db->transaction_open && 11 === (int) $commit_failure_db->objects[1]['owner_user_id'], 'A failed commit with an active transaction must attempt and verify rollback.' );
$commit_reads_before = $commit_failure_db->read_queries;
$commit_fresh = IARF_Media_Registry::get_object_by_uuid( '11111111-1111-4111-8111-111111111111' );
$assert( $commit_failure_db->read_queries > $commit_reads_before && 11 === (int) $commit_fresh['owner_user_id'] && 'first.jpg' === $commit_fresh['original_name'], 'Commit failure must release aliases so immediate reads observe restored data.' );

$rollback_uncertain_db = media_erasure_fixture();
media_erasure_prime_caches( $rollback_uncertain_db );
$rollback_uncertain_db->fail_update_table = 'wp_iarf_media_references';
$rollback_uncertain_db->fail_rollback = true;
$rollback_uncertain = media_erase_for( 'person@example.test' );
$assert( [ false, true, true, [ 'Media anonymization could not be completed. Please retry.' ] ] === [ $rollback_uncertain['items_removed'], $rollback_uncertain['items_retained'], $rollback_uncertain['done'], $rollback_uncertain['messages'] ], 'An unverified rollback must return the generic failure without claiming completion.' );
$assert( in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $rollback_uncertain_db->queries, true ) && true === $rollback_uncertain_db->transaction_open && 0 === (int) $rollback_uncertain_db->objects[1]['owner_user_id'] && [] === $GLOBALS['media_erasure_cleaned_posts'], 'A failed rollback must remain reported as uncertain and skip post-cache cleanup.' );

$read_failure_db = media_erasure_fixture();
media_erasure_prime_caches( $read_failure_db );
$read_failure_db->fail_read_fragment = 'SELECT DISTINCT media.id';
$read_failure = media_erase_for( 'person@example.test' );
$assert( [ false, true, true, [ 'Media anonymization could not be completed. Please retry.' ] ] === [ $read_failure['items_removed'], $read_failure['items_retained'], $read_failure['done'], $read_failure['messages'] ], 'A failed affected-object read must return the approved generic error result.' );
$assert( in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $read_failure_db->queries, true ) && false === $read_failure_db->transaction_open && 11 === (int) $read_failure_db->objects[1]['owner_user_id'], 'A failed pre-read must roll back and leave media untouched.' );

// Profile photo export and erasure.
$export_db = media_erasure_fixture();
$GLOBALS['media_erasure_avatar_present'] = true;
$photo_export = media_export_for( 'person@example.test' );
$photo_items = array_values( array_filter( $photo_export['data'], static fn( array $item ): bool => 'profile-photo-11' === $item['item_id'] ) );
$assert( 1 === count( $photo_items ) && 'iarf-network-media' === $photo_items[0]['group_id'], 'A present profile photo is exported in the media group.' );
$assert( [ [ 'name' => 'Profile photo', 'value' => 'https://example.test/avatar/11' ] ] === $photo_items[0]['data'], 'The exported profile photo carries its address.' );
$photo_page_two = media_export_for( 'person@example.test', 2 );
$object_item = array_values( array_filter( $photo_export['data'], static fn( array $item ): bool => 'media-object-1' === $item['item_id'] ) );
$object_values = array_column( $object_item[0]['data'] ?? [], 'value', 'name' );
$assert( 1 === count( $object_item ) && str_contains( (string) ( $object_values['File'] ?? '' ), 'media object 1' ), 'An exported media file says how to ask for the file itself, since the copy does not hold it.' );
$assert( [] === $photo_page_two['data'] && true === $photo_page_two['done'], 'Later media export pages do not repeat the photo and keep the offset.' );
$GLOBALS['media_erasure_avatar_present'] = false;
$no_photo_export = media_export_for( 'person@example.test' );
$assert( [] === array_filter( $no_photo_export['data'], static fn( array $item ): bool => str_starts_with( $item['item_id'], 'profile-photo-' ) ), 'An absent profile photo is not exported.' );
$unknown_export = media_export_for( 'nobody@example.test' );
$assert( [ 'data' => [], 'done' => true ] === $unknown_export, 'An unknown email exports no media data.' );
$unknown_erase = media_erase_for( 'nobody@example.test' );
$assert( false === $unknown_erase['items_removed'] && false === $unknown_erase['items_retained'] && true === $unknown_erase['done'], 'An unknown email erases no media data.' );

$absent_avatar_db = media_erasure_fixture();
$absent_avatar = media_erase_for( 'person@example.test' );
$assert( [] === $GLOBALS['media_erasure_avatar_calls'] && ! str_contains( implode( ' ', $absent_avatar['messages'] ), 'profile photo' ), 'An absent profile photo is left alone and reported normally.' );

$present_avatar_db = media_erasure_fixture();
$present_avatar_db->clean_tables = [];
$present_avatar_db->posts_rows = [];
$GLOBALS['media_erasure_avatar_present'] = true;
$present_avatar = media_erase_for( 'person@example.test' );
$assert( true === $present_avatar['items_removed'] && false === $present_avatar['items_retained'] && [] === $present_avatar['messages'], 'A present profile photo is erased and reported as removed.' );
$assert( [ [ 'item_id' => 11, 'object' => 'user' ] ] === $GLOBALS['media_erasure_avatar_calls'] && false === $GLOBALS['media_erasure_avatar_present'], 'The profile photo is deleted through BuddyPress with the member ID and user object.' );

// BuddyPress keeps the photos a member replaced.
$earlier = $GLOBALS['media_erasure_uploads'] . '/avatars/11/history';
mkdir( $earlier, 0777, true );
foreach ( [ true, false ] as $stays ) {
    $earlier_db = media_erasure_fixture();
    $earlier_db->clean_tables = [];
    $earlier_db->posts_rows = [];
    file_put_contents( $earlier . '/old-full.jpg', 'picture' );
    $GLOBALS['media_erasure_earlier_stays'] = $stays;
    $answer = media_erase_for( 'person@example.test' );
    $assert( $stays === file_exists( $earlier . '/old-full.jpg' ), 'Erasure deletes the photos a member replaced earlier.' );
    $assert( ! $stays === $answer['items_removed'] && $stays === $answer['items_retained'], 'An earlier photo that stays is reported as retained.' );
}

// Private copies of photos that were replaced long ago have no photo beside them any more.
foreach ( [ [ true, false ], [ false, true ] ] as $copies ) {
    $copies_db = media_erasure_fixture();
    $copies_db->clean_tables = [];
    $copies_db->posts_rows = [];
    IARF_User_Avatar_Media_Service::$answer = $copies;
    $answer = media_erase_for( 'person@example.test' );
    $assert( $copies === [ $answer['items_removed'], $answer['items_retained'] ], 'Erasure takes the private copies of photos too, and says so when it cannot.' );
}
IARF_User_Avatar_Media_Service::$answer = [ false, false ];

$undeletable_avatar_db = media_erasure_fixture();
$undeletable_avatar_db->clean_tables = [];
$undeletable_avatar_db->posts_rows = [];
$GLOBALS['media_erasure_avatar_present'] = true;
$GLOBALS['media_erasure_avatar_delete_works'] = false;
$undeletable_avatar = media_erase_for( 'person@example.test' );
$assert( false === $undeletable_avatar['items_removed'] && true === $undeletable_avatar['items_retained'] && true === $undeletable_avatar['done'], 'A profile photo that cannot be deleted is reported as retained.' );
$assert( in_array( 'The profile photo could not be erased.', $undeletable_avatar['messages'], true ) && true === $GLOBALS['media_erasure_avatar_present'], 'A failed photo deletion names the photo without claiming success.' );

// Cover picture export and erasure.
$cover_export_db = media_erasure_fixture();
$GLOBALS['media_erasure_meta'][11][ IARF_Profile_Cover::PICTURE_KEY ] = [ 'uuid' => '11111111-1111-4111-8111-111111111111', 'x' => 50, 'y' => 50 ];
$GLOBALS['media_erasure_cover_present'] = [ 'url' => 'https://example.test/cover/11', 'srcset' => 'https://example.test/cover/11 2400w', 'width' => 2400, 'height' => 800, 'x' => 50, 'y' => 50 ];
$cover_export = media_export_for( 'person@example.test' );
$cover_items = array_values( array_filter( $cover_export['data'], static fn( array $item ): bool => 'profile-cover-picture-11' === $item['item_id'] ) );
$assert( 1 === count( $cover_items ) && 'iarf-network-media' === $cover_items[0]['group_id'], 'A cover picture is exported in the media group.' );
$cover_values = array_column( $cover_items[0]['data'], 'value', 'name' );
$assert( 'https://example.test/cover/11' === $cover_values['Profile cover picture'] && str_contains( $cover_values['Profile cover picture size'], '2400x800' ) && str_contains( $cover_values['Profile cover picture size'], '100 bytes' ) && '2026-12-20 08:00:00' === $cover_values['Profile cover picture date'], 'The exported cover picture lists its address, size and date.' );
$cover_export_page_two = media_export_for( 'person@example.test', 2 );
$assert( [] === array_filter( $cover_export_page_two['data'], static fn( array $item ): bool => str_starts_with( $item['item_id'], 'profile-cover-picture-' ) ), 'Later media export pages do not repeat the cover picture.' );

$cover_erase_db = media_erasure_fixture();
$cover_erase_db->clean_tables = [];
$cover_erase_db->posts_rows = [];
$GLOBALS['media_erasure_meta'][11][ IARF_Profile_Cover::PICTURE_KEY ] = [ 'uuid' => '11111111-1111-4111-8111-111111111111', 'x' => 50, 'y' => 50 ];
$GLOBALS['media_erasure_cover_erase'] = [ true, false ];
$cover_erased = media_erase_for( 'person@example.test' );
$assert( true === $cover_erased['items_removed'] && false === $cover_erased['items_retained'] && [] === $cover_erased['messages'], 'A cover picture is erased and reported as removed.' );
$assert( [ 11 ] === $GLOBALS['media_erasure_cover_erase_calls'] && ! isset( $GLOBALS['media_erasure_meta'][11][ IARF_Profile_Cover::PICTURE_KEY ] ), 'Media erasure asks the cover to remove its picture.' );

$cover_fail_db = media_erasure_fixture();
$cover_fail_db->clean_tables = [];
$cover_fail_db->posts_rows = [];
$GLOBALS['media_erasure_meta'][11][ IARF_Profile_Cover::PICTURE_KEY ] = [ 'uuid' => '11111111-1111-4111-8111-111111111111', 'x' => 50, 'y' => 50 ];
$GLOBALS['media_erasure_cover_erase'] = [ false, true ];
$cover_failed = media_erase_for( 'person@example.test' );
$assert( false === $cover_failed['items_removed'] && true === $cover_failed['items_retained'] && in_array( 'The cover picture could not be erased.', $cover_failed['messages'], true ), 'A cover picture that cannot be erased is reported honestly.' );
$assert( isset( $GLOBALS['media_erasure_meta'][11][ IARF_Profile_Cover::PICTURE_KEY ] ), 'A failed cover erasure keeps the record and does not claim success.' );

if ( $failures ) {
    fwrite( STDERR, "Media erasure invalidation test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo "Media erasure invalidation test passed (51 checks).\n";
