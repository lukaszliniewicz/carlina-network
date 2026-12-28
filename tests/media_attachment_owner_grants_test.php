<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'IARF_ACTIVITY_UPLOAD_PENDING_META', '_iarf_activity_upload_pending' );

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private string $code;
        private string $message;

        public function __construct( string $code, string $message ) {
            $this->code = $code;
            $this->message = $message;
        }

        public function get_error_code(): string {
            return $this->code;
        }

        public function get_error_message(): string {
            return $this->message;
        }
    }
}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function sanitize_file_name( $value ) {
    return basename( str_replace( [ '\\', '/' ], '-', (string) $value ) );
}

function sanitize_mime_type( $value ) {
    return trim( (string) $value );
}

function wp_json_encode( $value ) {
    return json_encode( $value );
}

function wp_parse_args( $args, $defaults = [] ) {
    return array_merge( (array) $defaults, (array) $args );
}

function get_post_field( $field, $post_id ) {
    unset( $post_id );
    return 'post_author' === $field ? 22 : null;
}

function get_post_meta( $post_id, $key, $single = false ) {
    unset( $post_id, $key, $single );
    return false;
}

function get_post_type( $post_id ) {
    unset( $post_id );
    return 'attachment';
}

function get_attached_file( $attachment_id ) {
    unset( $attachment_id );
    return $GLOBALS['iarf_owner_test_attached_file'] ?? false;
}

function iarf_is_network_app_media_attachment( $attachment_id ) {
    unset( $attachment_id );
    return true;
}

function wp_attachment_is_image( $attachment_id ) {
    unset( $attachment_id );
    return false;
}

function get_post_mime_type( $attachment_id ) {
    unset( $attachment_id );
    return 'application/octet-stream';
}

function user_can( $user_id, $capability ) {
    unset( $user_id, $capability );
    return false;
}

final class Iarf_Media_Owner_Grant_Storage_Driver {
    public function exists( $key ) {
        return '' !== (string) $key;
    }
}

final class IARF_Media_Storage_Manager {
    public static function driver( $name ) {
        unset( $name );
        return new Iarf_Media_Owner_Grant_Storage_Driver();
    }
}

final class Iarf_Media_Owner_Grant_Wpdb {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public array $objects = [];
    public array $references = [];
    public bool $fail_object_update = false;
    public bool $fail_policy_bump = false;
    public ?int $fail_delete_id = null;

    public function __construct( bool $include_independent_grants = true ) {
        $this->objects[71] = [
            'id' => 71,
            'uuid' => 'a3b2c1d0-1234-4abc-9def-0123456789ab',
            'legacy_attachment_id' => 701,
            'owner_user_id' => 11,
            'bytes' => 100,
            'checksum_sha256' => hash( 'sha256', 'owner sync test source' ),
            'storage_driver' => 'local',
            'storage_key' => 'objects/71/original',
            'source_generation' => 2,
            'policy_generation' => 1,
            'metadata' => '{}',
            'state' => 'ready',
        ];
        $this->references = [
            [ 'id' => 101, 'object_id' => 71, 'reference_type' => 'user_library', 'reference_id' => 22, 'reference_sub_id' => 0, 'role' => 'master', 'visibility' => 'user_private', 'owner_user_id' => 22, 'group_id' => 0 ],
            [ 'id' => 102, 'object_id' => 71, 'reference_type' => 'user_library', 'reference_id' => 11, 'reference_sub_id' => 0, 'role' => 'master', 'visibility' => 'user_private', 'owner_user_id' => 11, 'group_id' => 0 ],
        ];
        if ( $include_independent_grants ) {
            $this->references[] = [ 'id' => 103, 'object_id' => 71, 'reference_type' => 'user_library', 'reference_id' => 11, 'reference_sub_id' => 0, 'role' => 'preview', 'visibility' => 'user_private', 'owner_user_id' => 11, 'group_id' => 0 ];
            $this->references[] = [ 'id' => 104, 'object_id' => 71, 'reference_type' => 'user_library', 'reference_id' => 11, 'reference_sub_id' => 4, 'role' => 'master', 'visibility' => 'user_private', 'owner_user_id' => 11, 'group_id' => 0 ];
            $this->references[] = [ 'id' => 105, 'object_id' => 71, 'reference_type' => 'user_library', 'reference_id' => 11, 'reference_sub_id' => 0, 'role' => 'master', 'visibility' => 'members', 'owner_user_id' => 11, 'group_id' => 0 ];
        }
    }

    public function prepare( $query, ...$args ) {
        return [ 'query' => (string) $query, 'args' => $args ];
    }

    public function get_row( $prepared, $output = null ) {
        unset( $output );
        $sql = (string) $prepared['query'];
        $args = (array) $prepared['args'];
        if ( str_contains( $sql, 'wp_iarf_media_objects' ) ) {
            if ( str_contains( $sql, 'WHERE id = %d' ) ) {
                return $this->objects[(int) ( $args[0] ?? 0 )] ?? null;
            }
            if ( str_contains( $sql, 'WHERE legacy_attachment_id = %d' ) ) {
                foreach ( $this->objects as $object ) {
                    if ( (int) $object['legacy_attachment_id'] === (int) ( $args[0] ?? 0 ) ) return $object;
                }
                return null;
            }
        }
        if ( str_contains( $sql, 'wp_iarf_media_references' ) && str_contains( $sql, 'WHERE object_id = %d AND reference_type = %s' ) ) {
            foreach ( $this->references as $row ) {
                if ( (int) $row['object_id'] === (int) $args[0]
                    && $row['reference_type'] === $args[1]
                    && (int) $row['reference_id'] === (int) $args[2]
                    && (int) $row['reference_sub_id'] === (int) $args[3]
                    && $row['role'] === $args[4]
                ) return $row;
            }
            return null;
        }
        throw new RuntimeException( 'Unexpected media registry row lookup.' );
    }

    public function get_results( $prepared, $output = null ) {
        unset( $output );
        $sql = (string) $prepared['query'];
        $args = (array) $prepared['args'];
        if ( str_contains( $sql, 'wp_iarf_media_references' ) && str_contains( $sql, 'WHERE object_id = %d' ) ) {
            return array_values( array_filter( $this->references, static fn( array $row ): bool => (int) $row['object_id'] === (int) $args[0] ) );
        }
        throw new RuntimeException( 'Unexpected media registry result lookup.' );
    }

    public function get_var( $prepared ) {
        $sql = (string) $prepared['query'];
        $args = (array) $prepared['args'];
        if ( str_contains( $sql, 'wp_iarf_media_references' ) && str_contains( $sql, 'WHERE id = %d' ) ) {
            foreach ( $this->references as $row ) {
                if ( (int) $row['id'] === (int) $args[0] ) return (int) $row['object_id'];
            }
            return 0;
        }
        if ( str_contains( $sql, 'COUNT(*)' ) && str_contains( $sql, 'wp_iarf_media_references' ) && str_contains( $sql, 'WHERE object_id = %d' ) ) {
            $count = 0;
            foreach ( $this->references as $row ) {
                if ( (int) $row['object_id'] === (int) $args[0] ) $count++;
            }
            return $count;
        }
        throw new RuntimeException( 'Unexpected media registry scalar lookup.' );
    }

    public function update( $table, $data, $where ) {
        if ( 'wp_iarf_media_objects' === $table ) {
            if ( $this->fail_object_update ) return false;
            $id = (int) ( $where['id'] ?? 0 );
            if ( ! isset( $this->objects[$id] ) ) return 0;
            $this->objects[$id] = array_merge( $this->objects[$id], (array) $data );
            return 1;
        }
        if ( 'wp_iarf_media_references' !== $table ) return false;
        foreach ( $this->references as &$row ) {
            if ( (int) $row['id'] === (int) ( $where['id'] ?? 0 ) ) {
                $row = array_merge( $row, (array) $data );
                unset( $row );
                return 1;
            }
        }
        unset( $row );
        return 0;
    }

    public function insert( $table, $data ) {
        if ( 'wp_iarf_media_references' !== $table ) return false;
        $this->insert_id = 200 + count( $this->references );
        $this->references[] = [ 'id' => $this->insert_id ] + (array) $data;
        return 1;
    }

    public function delete( $table, $where ) {
        if ( 'wp_iarf_media_references' !== $table ) return false;
        $id = (int) ( $where['id'] ?? 0 );
        if ( $this->fail_delete_id === $id ) return false;
        $before = count( $this->references );
        $this->references = array_values( array_filter( $this->references, static fn( array $row ): bool => (int) $row['id'] !== $id ) );
        return $before - count( $this->references );
    }

    public function query( $prepared ) {
        $sql = (string) $prepared['query'];
        $args = (array) $prepared['args'];
        if ( str_contains( $sql, 'UPDATE wp_iarf_media_objects SET policy_generation = policy_generation + 1, updated_at = %s WHERE id = %d' ) ) {
            if ( $this->fail_policy_bump ) return false;
            $id = (int) ( $args[1] ?? 0 );
            if ( ! isset( $this->objects[$id] ) ) return 0;
            $this->objects[$id]['policy_generation']++;
            $this->objects[$id]['updated_at'] = (string) $args[0];
            return 1;
        }
        throw new RuntimeException( 'Unexpected media registry write query.' );
    }
}

$wpdb = new Iarf_Media_Owner_Grant_Wpdb();
$GLOBALS['wpdb'] = $wpdb;

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-registry.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-access-policy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-image-normaliser.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-picture-copy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-attachment-bridge.php';

$failures = [];
$assert = static function ( bool $condition, string $message ) use ( &$failures ): void {
    if ( ! $condition ) $failures[] = $message;
};
$activate_db = static function ( Iarf_Media_Owner_Grant_Wpdb $database ): void {
    $GLOBALS['wpdb'] = $database;
    IARF_Media_Registry::release_request_cache_for_object( 71 );
};
$sync_references = new ReflectionMethod( IARF_Media_Attachment_Bridge::class, 'sync_references' );
$sync_references->setAccessible( true );

// Reconciliation must refresh the canonical object's direct owner and remove
// only its stale canonical private master grant.
$activate_db( $wpdb );
$sync_result = $sync_references->invoke( null, 701, $wpdb->objects[71] );
$references = IARF_Media_Registry::get_references( 71 );
$ids = array_column( $references, 'id' );
$find = static function ( int $id ) use ( $references ): ?array {
    foreach ( $references as $reference ) {
        if ( (int) $reference['id'] === $id ) return $reference;
    }
    return null;
};
$assert( is_array( $sync_result ) && 22 === (int) $sync_result['owner_user_id'], 'Reconciliation must return the object refreshed to the current attachment owner.' );
$assert( 22 === (int) $wpdb->objects[71]['owner_user_id'], 'Reconciliation must update the canonical object owner.' );
$assert( ! in_array( 102, $ids, true ), 'Reconciliation must delete a stale canonical private master grant.' );
$current_owner = $find( 101 );
$assert( is_array( $current_owner ) && 22 === (int) $current_owner['owner_user_id'], 'Reconciliation must preserve the current owner grant.' );
$assert( is_array( $find( 103 ) ), 'Reconciliation must preserve an independent role grant.' );
$assert( is_array( $find( 104 ) ), 'Reconciliation must preserve a context grant with a nonzero sub-id.' );
$assert( is_array( $find( 105 ) ), 'Reconciliation must preserve a grant whose visibility is not user_private.' );
$assert( 3 === (int) $wpdb->objects[71]['policy_generation'], 'Owner refresh and stale-grant deletion must each invalidate policy generation.' );

// With only the canonical owner grant, actual access policy must deny the
// former owner after reconciliation while retaining access for the new owner.
$canonical_only = new Iarf_Media_Owner_Grant_Wpdb( false );
$activate_db( $canonical_only );
$sync_references->invoke( null, 701, $canonical_only->objects[71] );
$canonical_object = IARF_Media_Registry::get_object( 71 );
$canonical_refs = IARF_Media_Registry::get_references( 71 );
$assert( IARF_Media_Access_Policy::can_view_object( $canonical_object, $canonical_refs, 22 ), 'The current attachment owner must retain media access.' );
$assert( ! IARF_Media_Access_Policy::can_view_object( $canonical_object, $canonical_refs, 11 ), 'The former owner must lose access when the stale canonical grant was their only grant.' );

// A separate independent preview grant remains a valid reason for the former
// owner to retain access after the canonical grant is removed.
$independent = new Iarf_Media_Owner_Grant_Wpdb( false );
$independent->references[] = [ 'id' => 103, 'object_id' => 71, 'reference_type' => 'user_library', 'reference_id' => 11, 'reference_sub_id' => 0, 'role' => 'preview', 'visibility' => 'user_private', 'owner_user_id' => 11, 'group_id' => 0 ];
$activate_db( $independent );
$sync_references->invoke( null, 701, $independent->objects[71] );
$independent_object = IARF_Media_Registry::get_object( 71 );
$independent_refs = IARF_Media_Registry::get_references( 71 );
$assert( IARF_Media_Access_Policy::can_view_object( $independent_object, $independent_refs, 11 ), 'An independent private preview grant must continue to allow its owner access.' );

// A failed object write is reported with generic error text, and the syncing
// guard is cleared so the same attachment can be reconciled on retry.
$failed_object_write = new Iarf_Media_Owner_Grant_Wpdb( false );
$failed_object_write->fail_object_update = true;
$activate_db( $failed_object_write );
$error = IARF_Media_Attachment_Bridge::sync_attachment_references( 701 );
$assert( is_wp_error( $error ) && 'media_attachment_owner_sync_failed' === $error->get_error_code(), 'An owner update failure must return the generic reconciliation error.' );
$assert( is_wp_error( $error ) && 'Media ownership could not be reconciled. Please retry.' === $error->get_error_message(), 'An owner update failure must not expose database details.' );
$failed_object_write->fail_object_update = false;
$retry = IARF_Media_Attachment_Bridge::sync_attachment_references( 701 );
$assert( is_array( $retry ) && 22 === (int) $retry['owner_user_id'], 'A failed synchronization must clear its guard and allow a successful retry.' );

// A failed policy generation bump must leave the owner unchanged even when no
// stale old-owner grant exists; retry then advances generation and updates it.
$failed_bump = new Iarf_Media_Owner_Grant_Wpdb( false );
$failed_bump->references = [ $failed_bump->references[0] ];
$failed_bump->fail_policy_bump = true;
$activate_db( $failed_bump );
$error = IARF_Media_Attachment_Bridge::sync_attachment_references( 701 );
$assert( is_wp_error( $error ) && 'media_attachment_owner_sync_failed' === $error->get_error_code(), 'A failed policy generation bump must stop reconciliation.' );
$assert( 11 === (int) $failed_bump->objects[71]['owner_user_id'] && 1 === (int) $failed_bump->objects[71]['policy_generation'], 'A failed bump must leave the owner and generation unchanged when no stale grant exists.' );
$failed_bump->fail_policy_bump = false;
$retry = IARF_Media_Attachment_Bridge::sync_attachment_references( 701 );
$assert( is_array( $retry ) && 22 === (int) $retry['owner_user_id'] && 2 === (int) $retry['policy_generation'] && 22 === (int) $failed_bump->objects[71]['owner_user_id'], 'A failed bump must clear its guard and allow retry to advance generation and update the owner.' );

// A database failure deleting the stale canonical grant must also be surfaced.
$failed_delete = new Iarf_Media_Owner_Grant_Wpdb( false );
$failed_delete->fail_delete_id = 102;
$activate_db( $failed_delete );
$error = IARF_Media_Attachment_Bridge::sync_attachment_references( 701 );
$assert( is_wp_error( $error ) && 'media_attachment_owner_sync_failed' === $error->get_error_code(), 'A stale canonical grant deletion failure must be reported.' );
$assert( 22 === (int) $failed_delete->objects[71]['owner_user_id'] && count( $failed_delete->references ) === 2, 'A failed stale-grant delete must leave the reference available for retry.' );
$failed_delete->fail_delete_id = null;
$retry = IARF_Media_Attachment_Bridge::sync_attachment_references( 701 );
$assert( is_array( $retry ) && 1 === count( $failed_delete->references ), 'A stale-grant deletion failure must clear its guard and permit a successful retry.' );

// Both existing registration fastpaths must return the refreshed object.
$ready_fastpath = new Iarf_Media_Owner_Grant_Wpdb( false );
$activate_db( $ready_fastpath );
$GLOBALS['iarf_owner_test_attached_file'] = false;
$ready_result = IARF_Media_Attachment_Bridge::register_attachment( 701 );
$assert( is_array( $ready_result ) && 22 === (int) $ready_result['owner_user_id'], 'The ready-storage fastpath must return the refreshed object owner.' );

$current_fastpath = new Iarf_Media_Owner_Grant_Wpdb( false );
$activate_db( $current_fastpath );
$source_path = tempnam( sys_get_temp_dir(), 'iarf-owner-test-' );
if ( false === $source_path ) {
    $assert( false, 'The checksum-current fastpath fixture must create a temporary source.' );
} else {
    try {
        file_put_contents( $source_path, 'owner sync test source' );
        $GLOBALS['iarf_owner_test_attached_file'] = $source_path;
        $current_result = IARF_Media_Attachment_Bridge::register_attachment( 701 );
        $assert( is_array( $current_result ) && 22 === (int) $current_result['owner_user_id'], 'The checksum-current fastpath must return the refreshed object owner.' );
    } finally {
        unlink( $source_path );
        $GLOBALS['iarf_owner_test_attached_file'] = false;
    }
}

if ( $failures ) {
    fwrite( STDERR, "Media attachment owner grants test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo "Media attachment owner grants test passed (22 checks).\n";
