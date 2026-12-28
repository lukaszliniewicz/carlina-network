<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Media_Registry {
    /** @var array<int,array<string,mixed>|null> */
    private static $objects_by_id = [];

    /** @var array<string,int> UUID to object ID; zero is a cached miss. */
    private static $object_ids_by_uuid = [];

    /** @var array<int,int> Attachment ID to object ID; zero is a cached miss. */
    private static $object_ids_by_attachment = [];

    /** @var array<int,array<int,array<string,mixed>>> */
    private static $references_by_object = [];

    /** @var array<int,array<string,array<string,mixed>|null>> */
    private static $variants_by_object = [];

    public static function create_object( $args ) {
        global $wpdb;

        $args = wp_parse_args( $args, [
            'uuid'                 => '',
            'legacy_attachment_id' => 0,
            'owner_user_id'        => 0,
            'kind'                 => 'app_media',
            'original_name'        => '',
            'mime_type'            => '',
            'bytes'                => 0,
            'checksum_sha256'      => '',
            'storage_driver'       => '',
            'storage_key'          => '',
            'encryption_key_id'    => '',
            'state'                => 'pending',
            'source_generation'    => 1,
            'policy_generation'    => 1,
            'metadata'             => [],
        ] );

        $uuid = self::normalize_uuid( $args['uuid'] );
        if ( '' === $uuid ) {
            $uuid = wp_generate_uuid4();
        }

        $now      = self::utc_now();
        $inserted = $wpdb->insert(
            self::objects_table(),
            [
                'uuid'                 => $uuid,
                'legacy_attachment_id' => max( 0, (int) $args['legacy_attachment_id'] ),
                'owner_user_id'        => max( 0, (int) $args['owner_user_id'] ),
                'kind'                 => sanitize_key( (string) $args['kind'] ),
                'original_name'        => sanitize_file_name( (string) $args['original_name'] ),
                'mime_type'            => sanitize_mime_type( (string) $args['mime_type'] ),
                'bytes'                => max( 0, (int) $args['bytes'] ),
                'checksum_sha256'      => self::normalize_checksum( $args['checksum_sha256'] ),
                'storage_driver'       => sanitize_key( (string) $args['storage_driver'] ),
                'storage_key'          => self::normalize_storage_key( $args['storage_key'] ),
                'encryption_key_id'    => sanitize_key( (string) $args['encryption_key_id'] ),
                'state'                => sanitize_key( (string) $args['state'] ),
                'source_generation'    => max( 1, (int) $args['source_generation'] ),
                'policy_generation'    => max( 1, (int) $args['policy_generation'] ),
                'metadata'             => wp_json_encode( is_array( $args['metadata'] ) ? $args['metadata'] : [] ),
                'created_at'           => $now,
                'updated_at'           => $now,
            ]
        );

        if ( false === $inserted ) {
            return new WP_Error( 'media_registry_insert_failed', 'Could not create the media object.' );
        }

        return self::get_object( (int) $wpdb->insert_id );
    }

    public static function get_object( $object_id ) {
        global $wpdb;
        $object_id = (int) $object_id;
        if ( $object_id <= 0 ) return null;
        if ( array_key_exists( $object_id, self::$objects_by_id ) ) {
            return self::$objects_by_id[ $object_id ];
        }
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::objects_table() . ' WHERE id = %d', $object_id ), ARRAY_A );
        $object = self::cache_object( $row );
        if ( ! $object ) self::$objects_by_id[ $object_id ] = null;
        return $object;
    }

    public static function get_object_by_uuid( $uuid ) {
        global $wpdb;
        $uuid = self::normalize_uuid( $uuid );
        if ( '' === $uuid ) {
            return null;
        }
        if ( array_key_exists( $uuid, self::$object_ids_by_uuid ) ) {
            $object_id = (int) self::$object_ids_by_uuid[ $uuid ];
            return $object_id > 0 ? self::get_object( $object_id ) : null;
        }
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::objects_table() . ' WHERE uuid = %s', $uuid ), ARRAY_A );
        $object = self::cache_object( $row );
        if ( ! $object && '' === (string) $wpdb->last_error ) self::$object_ids_by_uuid[ $uuid ] = 0;
        return $object;
    }

    public static function get_object_by_attachment_id( $attachment_id ) {
        global $wpdb;
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 ) return null;
        if ( array_key_exists( $attachment_id, self::$object_ids_by_attachment ) ) {
            $object_id = (int) self::$object_ids_by_attachment[ $attachment_id ];
            return $object_id > 0 ? self::get_object( $object_id ) : null;
        }
        $row = $wpdb->get_row(
            $wpdb->prepare( 'SELECT * FROM ' . self::objects_table() . ' WHERE legacy_attachment_id = %d ORDER BY id ASC LIMIT 1', $attachment_id ),
            ARRAY_A
        );
        $object = self::cache_object( $row );
        if ( ! $object ) self::$object_ids_by_attachment[ $attachment_id ] = 0;
        return $object;
    }

    /**
     * Prime objects and their delivery dependencies for a read projection.
     *
     * @param string[] $uuids Canonical object UUIDs.
     * @param string[] $profiles Variant profiles required by the projection.
     * @return array<string,array<string,mixed>|null> Objects keyed by UUID.
     */
    public static function prime_objects_by_uuid( $uuids, $profiles = [] ) {
        global $wpdb;
        $uuids = array_values( array_unique( array_filter( array_map( [ __CLASS__, 'normalize_uuid' ], (array) $uuids ) ) ) );
        $missing = array_values( array_filter( $uuids, static function( $uuid ) {
            return ! array_key_exists( $uuid, self::$object_ids_by_uuid );
        } ) );

        if ( $missing ) {
            $placeholders = implode( ', ', array_fill( 0, count( $missing ), '%s' ) );
            $rows = $wpdb->get_results( $wpdb->prepare(
                'SELECT * FROM ' . self::objects_table() . " WHERE uuid IN ({$placeholders})",
                ...$missing
            ), ARRAY_A );
            foreach ( (array) $rows as $row ) self::cache_object( $row );
            foreach ( $missing as $uuid ) {
                if ( ! array_key_exists( $uuid, self::$object_ids_by_uuid ) ) self::$object_ids_by_uuid[ $uuid ] = 0;
            }
        }

        $objects = [];
        $object_ids = [];
        foreach ( $uuids as $uuid ) {
            $object_id = (int) ( self::$object_ids_by_uuid[ $uuid ] ?? 0 );
            $objects[ $uuid ] = $object_id > 0 ? self::get_object( $object_id ) : null;
            if ( $object_id > 0 ) $object_ids[] = $object_id;
        }
        self::prime_references( $object_ids );
        self::prime_variants( $object_ids, $profiles );
        return $objects;
    }

    /** @param int[] $object_ids */
    public static function prime_references( $object_ids ) {
        global $wpdb;
        $object_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $object_ids ) ) ) );
        $missing = array_values( array_filter( $object_ids, static function( $object_id ) {
            return ! array_key_exists( $object_id, self::$references_by_object );
        } ) );
        if ( ! $missing ) return;

        foreach ( $missing as $object_id ) self::$references_by_object[ $object_id ] = [];
        $placeholders = implode( ', ', array_fill( 0, count( $missing ), '%d' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::references_table() . " WHERE object_id IN ({$placeholders}) ORDER BY object_id ASC, id ASC",
            ...$missing
        ), ARRAY_A );
        foreach ( (array) $rows as $row ) {
            $row = self::normalize_reference_row( $row );
            self::$references_by_object[ (int) $row['object_id'] ][] = $row;
        }
    }

    /**
     * @param int[] $object_ids Object identifiers.
     * @param string[] $profiles Variant profiles.
     */
    public static function prime_variants( $object_ids, $profiles ) {
        global $wpdb;
        $object_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $object_ids ) ) ) );
        $profiles = array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $profiles ) ) ) );
        if ( ! $object_ids || ! $profiles ) return;

        $needs_query = false;
        foreach ( $object_ids as $object_id ) {
            foreach ( $profiles as $profile ) {
                if ( ! isset( self::$variants_by_object[ $object_id ] ) || ! array_key_exists( $profile, self::$variants_by_object[ $object_id ] ) ) {
                    self::$variants_by_object[ $object_id ][ $profile ] = null;
                    $needs_query = true;
                }
            }
        }
        if ( ! $needs_query ) return;

        $id_placeholders = implode( ', ', array_fill( 0, count( $object_ids ), '%d' ) );
        $profile_placeholders = implode( ', ', array_fill( 0, count( $profiles ), '%s' ) );
        $args = array_merge( $object_ids, $profiles );
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::variants_table() . " WHERE object_id IN ({$id_placeholders}) AND profile IN ({$profile_placeholders})",
            ...$args
        ), ARRAY_A );
        foreach ( (array) $rows as $row ) {
            $object_id = (int) ( $row['object_id'] ?? 0 );
            $profile = sanitize_key( (string) ( $row['profile'] ?? '' ) );
            if ( $object_id > 0 && '' !== $profile ) self::$variants_by_object[ $object_id ][ $profile ] = $row;
        }
    }

    public static function update_object( $object_id, $fields ) {
        global $wpdb;
        $allowed = [
            'legacy_attachment_id' => 'int',
            'owner_user_id'        => 'int',
            'kind'                 => 'key',
            'original_name'        => 'filename',
            'mime_type'            => 'mime',
            'bytes'                => 'int',
            'checksum_sha256'      => 'checksum',
            'storage_driver'       => 'key',
            'storage_key'          => 'storage_key',
            'encryption_key_id'    => 'key',
            'state'                => 'key',
            'source_generation'    => 'generation',
            'policy_generation'    => 'generation',
            'metadata'             => 'json',
        ];
        $data = self::sanitize_fields( $fields, $allowed );
        if ( empty( $data ) ) {
            return self::get_object( $object_id );
        }

        $data['updated_at'] = self::utc_now();
        $updated            = $wpdb->update( self::objects_table(), $data, [ 'id' => (int) $object_id ] );
        if ( false === $updated ) {
            return new WP_Error( 'media_registry_update_failed', 'Could not update the media object.' );
        }
        self::invalidate_object_cache( (int) $object_id );
        return self::get_object( $object_id );
    }

    public static function bump_policy_generation( $object_id ) {
        global $wpdb;
        $object_id = (int) $object_id;
        $updated = $wpdb->query( $wpdb->prepare(
            'UPDATE ' . self::objects_table() . ' SET policy_generation = policy_generation + 1, updated_at = %s WHERE id = %d',
            self::utc_now(),
            $object_id
        ) );
        self::invalidate_object_cache( $object_id );
        if ( false === $updated ) return 0;
        $object = self::get_object( $object_id );
        return $object ? (int) $object['policy_generation'] : 0;
    }

    public static function upsert_reference( $object_id, $args ) {
        global $wpdb;
        $object_id = (int) $object_id;
        $args = wp_parse_args( $args, [
            'reference_type'   => '',
            'reference_id'     => 0,
            'reference_sub_id' => 0,
            'role'             => 'attachment',
            'visibility'       => 'user_private',
            'owner_user_id'    => 0,
            'group_id'         => 0,
        ] );
        $identity = [
            'object_id'       => $object_id,
            'reference_type' => sanitize_key( (string) $args['reference_type'] ),
            'reference_id'   => max( 0, (int) $args['reference_id'] ),
            'reference_sub_id' => max( 0, (int) $args['reference_sub_id'] ),
            'role'             => sanitize_key( (string) $args['role'] ),
        ];
        if ( $object_id <= 0 || '' === $identity['reference_type'] ) {
            return new WP_Error( 'media_reference_invalid', 'A media reference requires an object and reference type.' );
        }

        $existing = $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::references_table() . ' WHERE object_id = %d AND reference_type = %s AND reference_id = %d AND reference_sub_id = %d AND role = %s',
            $identity['object_id'],
            $identity['reference_type'],
            $identity['reference_id'],
            $identity['reference_sub_id'],
            $identity['role']
        ), ARRAY_A );
        $existing_id = is_array( $existing ) ? (int) ( $existing['id'] ?? 0 ) : 0;
        $data = $identity + [
            'visibility'    => sanitize_key( (string) $args['visibility'] ),
            'owner_user_id' => max( 0, (int) $args['owner_user_id'] ),
            'group_id'      => max( 0, (int) $args['group_id'] ),
        ];

        if ( $existing_id > 0
            && sanitize_key( (string) ( $existing['visibility'] ?? '' ) ) === $data['visibility']
            && (int) ( $existing['owner_user_id'] ?? 0 ) === $data['owner_user_id']
            && (int) ( $existing['group_id'] ?? 0 ) === $data['group_id']
        ) {
            return $existing_id;
        }

        $now    = self::utc_now();
        $result = $existing_id > 0
            ? $wpdb->update( self::references_table(), $data + [ 'updated_at' => $now ], [ 'id' => $existing_id ] )
            : $wpdb->insert( self::references_table(), $data + [ 'created_at' => $now, 'updated_at' => $now ] );
        if ( false === $result ) {
            return new WP_Error( 'media_reference_write_failed', 'Could not save the media reference.' );
        }

        unset( self::$references_by_object[ $object_id ] );
        self::bump_policy_generation( $object_id );
        return $existing_id > 0 ? $existing_id : (int) $wpdb->insert_id;
    }

    public static function delete_reference( $reference_id ) {
        global $wpdb;
        $reference_id = (int) $reference_id;
        $object_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT object_id FROM ' . self::references_table() . ' WHERE id = %d', $reference_id ) );
        if ( $object_id <= 0 ) {
            return false;
        }
        $deleted = $wpdb->delete( self::references_table(), [ 'id' => $reference_id ] );
        if ( false !== $deleted ) {
            unset( self::$references_by_object[ $object_id ] );
            self::bump_policy_generation( $object_id );
            self::stamp_if_unreferenced( [ $object_id ] );
        }
        return false !== $deleted;
    }

    public static function delete_all_references( $object_id ) {
        global $wpdb;
        $object_id = (int) $object_id;
        if ( $object_id <= 0 ) return false;
        $deleted = $wpdb->delete( self::references_table(), [ 'object_id' => $object_id ] );
        if ( false !== $deleted && $deleted > 0 ) {
            unset( self::$references_by_object[ $object_id ] );
            self::bump_policy_generation( $object_id );
            self::stamp_if_unreferenced( [ $object_id ] );
        }
        return false !== $deleted;
    }

    /**
     * Remove references for one owning context without touching the media
     * object itself. A null sub-id removes every reference in the context;
     * callers use the exact sub-id form for message lifecycle updates.
     */
    public static function delete_references_by_context( $reference_type, $reference_id, $reference_sub_id = null, $role = '' ) {
        global $wpdb;

        $reference_type = sanitize_key( (string) $reference_type );
        $reference_id = max( 0, (int) $reference_id );
        if ( '' === $reference_type || $reference_id <= 0 ) return false;

        $where = 'reference_type = %s AND reference_id = %d';
        $args = [ $reference_type, $reference_id ];
        if ( null !== $reference_sub_id ) {
            $where .= ' AND reference_sub_id = %d';
            $args[] = max( 0, (int) $reference_sub_id );
        }
        if ( '' !== (string) $role ) {
            $where .= ' AND role = %s';
            $args[] = sanitize_key( (string) $role );
        }

        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT id, object_id FROM ' . self::references_table() . " WHERE {$where}",
            ...$args
        ), ARRAY_A );
        $deleted = $wpdb->query( $wpdb->prepare(
            'DELETE FROM ' . self::references_table() . " WHERE {$where}",
            ...$args
        ) );
        if ( false === $deleted ) return false;

        foreach ( (array) $rows as $row ) {
            $object_id = (int) ( $row['object_id'] ?? 0 );
            if ( $object_id > 0 ) {
                unset( self::$references_by_object[ $object_id ] );
                self::bump_policy_generation( $object_id );
            }
        }
        self::stamp_if_unreferenced( array_column( (array) $rows, 'object_id' ) );
        return true;
    }

    /**
     * Permanently remove a registry object after its storage objects have
     * already been removed by the owning service.
     *
     * This is intentionally not a REST operation. It exists for compensating
     * rollback when a multi-step ingestion fails before the object is exposed.
     */
    /** @return list<array{0:string,1:string}>|null Driver and key of every file of an object; null when they cannot be read. */
    public static function stored_files( int $object_id ): ?array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT storage_driver, storage_key FROM ' . self::objects_table() . " WHERE id = %d AND storage_key <> ''
             UNION SELECT storage_driver, storage_key FROM " . self::variants_table() . " WHERE object_id = %d AND storage_key <> ''",
            $object_id,
            $object_id
        ), ARRAY_A );
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) return null;
        return array_map( static fn( array $row ): array => [ (string) $row['storage_driver'], (string) $row['storage_key'] ], array_values( $rows ) );
    }

    /**
     * @param string[] $kinds
     * @return list<int>|null Null when they cannot be read.
     */
    public static function owned_object_ids( int $owner_id, array $kinds ): ?array {
        global $wpdb;
        if ( $owner_id <= 0 || [] === $kinds ) return [];
        $ids = $wpdb->get_col( $wpdb->prepare(
            'SELECT id FROM ' . self::objects_table() . ' WHERE owner_user_id = %d AND kind IN (' . implode( ',', array_fill( 0, count( $kinds ), '%s' ) ) . ')',
            $owner_id,
            ...array_values( $kinds )
        ) );
        return is_array( $ids ) && '' === (string) $wpdb->last_error ? array_map( 'intval', $ids ) : null;
    }

    /**
     * Ready objects of the given MIME types after an object id, oldest first.
     *
     * @param string[] $mimes
     * @return list<array<string,mixed>>|null Null when they cannot be read.
     */
    public static function ready_objects_by_mime( int $after_id, int $limit, array $mimes ): ?array {
        global $wpdb;
        if ( [] === $mimes ) return [];
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::objects_table() . " WHERE state = 'ready' AND storage_key <> '' AND id > %d"
            . ' AND mime_type IN (' . implode( ',', array_fill( 0, count( $mimes ), '%s' ) ) . ') ORDER BY id ASC LIMIT %d',
            ...array_merge( [ max( 0, $after_id ) ], array_values( $mimes ), [ max( 1, $limit ) ] )
        ), ARRAY_A );
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) return null;
        return array_map( [ __CLASS__, 'normalize_object_row' ], $rows );
    }

    /**
     * Objects that were orphaned (their attachment was deleted) or whose removal failed, and that
     * nothing refers to any more. Bytes are the original plus its variants.
     *
     * @return list<array{id:int,bytes:int}>|null Null when they cannot be read.
     */
    public static function orphaned_objects(): ?array {
        global $wpdb;
        $rows = $wpdb->get_results(
            'SELECT o.id, o.bytes + COALESCE( ( SELECT SUM(v.bytes) FROM ' . self::variants_table() . ' v WHERE v.object_id = o.id ), 0 ) AS bytes'
            . ' FROM ' . self::objects_table() . " o WHERE o.state IN ('orphaned', 'deleted')"
            . ' AND NOT EXISTS ( SELECT 1 FROM ' . self::references_table() . ' r WHERE r.object_id = o.id )'
            . ' ORDER BY o.id ASC',
            ARRAY_A
        );
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) return null;
        return array_map( static fn( array $row ): array => [ 'id' => (int) $row['id'], 'bytes' => (int) $row['bytes'] ], array_values( $rows ) );
    }

    /** How many references point at the object, read from the table now. Null when the table cannot be read. */
    public static function reference_count( $object_id ): ?int {
        global $wpdb;
        $object_id = (int) $object_id;
        if ( $object_id <= 0 ) return null;
        $count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::references_table() . ' WHERE object_id = %d', $object_id ) );
        return null === $count || '' !== (string) $wpdb->last_error ? null : (int) $count;
    }

    /**
     * An object that loses its last reference keeps the time it lost it, in its metadata. The orphan sweep counts
     * from that time, so only objects that were referenced once are ever swept.
     *
     * @param array<int,mixed> $object_ids Objects whose references were just deleted.
     */
    private static function stamp_if_unreferenced( array $object_ids ): void {
        foreach ( array_unique( array_map( 'intval', $object_ids ) ) as $object_id ) {
            if ( $object_id <= 0 || 0 !== self::reference_count( $object_id ) ) continue;
            $object = self::get_object( $object_id );
            if ( ! is_array( $object ) ) continue;
            $metadata = is_array( $object['metadata'] ?? null ) ? $object['metadata'] : [];
            $metadata['unreferenced_at'] = time();
            self::update_object( $object_id, [ 'metadata' => $metadata ] );
        }
    }

    /**
     * Ready, orphaned or deleted objects that no reference points to, with the time their last reference went
     * (0 when nothing recorded it) and whether they belong to a media-library attachment.
     *
     * @return array<int,array{id:int,state:string,legacy_attachment_id:int,bytes:int,unreferenced_at:int}>|null
     */
    public static function unreferenced_objects(): ?array {
        global $wpdb;
        $rows = $wpdb->get_results(
            'SELECT o.id, o.state, o.legacy_attachment_id, o.metadata, o.bytes + COALESCE( ( SELECT SUM(v.bytes) FROM ' . self::variants_table() . ' v WHERE v.object_id = o.id ), 0 ) AS bytes'
            . ' FROM ' . self::objects_table() . " o WHERE o.state IN ('ready', 'orphaned', 'deleted')"
            . ' AND NOT EXISTS ( SELECT 1 FROM ' . self::references_table() . ' r WHERE r.object_id = o.id )'
            . ' ORDER BY o.id ASC',
            ARRAY_A
        );
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) return null;
        return array_map( static function ( array $row ): array {
            $metadata = json_decode( (string) ( $row['metadata'] ?? '' ), true );
            return [
                'id'                   => (int) $row['id'],
                'state'                => (string) $row['state'],
                'legacy_attachment_id' => (int) $row['legacy_attachment_id'],
                'bytes'                => (int) $row['bytes'],
                'unreferenced_at'      => is_array( $metadata ) ? (int) ( $metadata['unreferenced_at'] ?? 0 ) : 0,
            ];
        }, array_values( $rows ) );
    }

    public static function purge_object( $object_id ) {
        global $wpdb;
        $object_id = (int) $object_id;
        if ( $object_id <= 0 ) return false;

        $wpdb->delete( self::references_table(), [ 'object_id' => $object_id ] );
        $wpdb->delete( self::variants_table(), [ 'object_id' => $object_id ] );
        $deleted = $wpdb->delete( self::objects_table(), [ 'id' => $object_id ] );
        self::invalidate_object_cache( $object_id );
        unset( self::$references_by_object[ $object_id ], self::$variants_by_object[ $object_id ] );
        return false !== $deleted;
    }

    public static function get_references( $object_id ) {
        global $wpdb;
        $object_id = (int) $object_id;
        if ( $object_id <= 0 ) return [];
        if ( array_key_exists( $object_id, self::$references_by_object ) ) {
            return self::$references_by_object[ $object_id ];
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::references_table() . ' WHERE object_id = %d ORDER BY id ASC',
            $object_id
        ), ARRAY_A );
        self::$references_by_object[ $object_id ] = is_array( $rows ) ? array_map( [ __CLASS__, 'normalize_reference_row' ], $rows ) : [];
        return self::$references_by_object[ $object_id ];
    }

    public static function upsert_variant( $object_id, $profile, $fields ) {
        global $wpdb;
        $object_id = (int) $object_id;
        $profile = sanitize_key( (string) $profile );
        if ( $object_id <= 0 || '' === $profile ) {
            return new WP_Error( 'media_variant_invalid', 'A media variant requires an object and profile.' );
        }

        $allowed = [
            'source_generation' => 'generation',
            'mime_type'         => 'mime',
            'width'             => 'int',
            'height'            => 'int',
            'bytes'             => 'int',
            'checksum_sha256'   => 'checksum',
            'storage_driver'    => 'key',
            'storage_key'       => 'storage_key',
            'encryption_key_id' => 'key',
            'state'             => 'key',
            'error'             => 'text',
        ];
        $data = [ 'object_id' => $object_id, 'profile' => $profile ] + self::sanitize_fields( $fields, $allowed );
        $existing_id = (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT id FROM ' . self::variants_table() . ' WHERE object_id = %d AND profile = %s',
            $object_id,
            $profile
        ) );
        $now    = self::utc_now();
        $result = $existing_id > 0
            ? $wpdb->update( self::variants_table(), $data + [ 'updated_at' => $now ], [ 'id' => $existing_id ] )
            : $wpdb->insert( self::variants_table(), $data + [ 'created_at' => $now, 'updated_at' => $now ] );
        if ( false === $result ) {
            return new WP_Error( 'media_variant_write_failed', 'Could not save the media variant.' );
        }
        unset( self::$variants_by_object[ $object_id ][ $profile ] );
        return self::get_variant( $object_id, $profile );
    }

    public static function get_variant( $object_id, $profile ) {
        global $wpdb;
        $object_id = (int) $object_id;
        $profile = sanitize_key( (string) $profile );
        if ( $object_id <= 0 || '' === $profile ) return null;
        if ( isset( self::$variants_by_object[ $object_id ] ) && array_key_exists( $profile, self::$variants_by_object[ $object_id ] ) ) {
            return self::$variants_by_object[ $object_id ][ $profile ];
        }
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::variants_table() . ' WHERE object_id = %d AND profile = %s',
            $object_id,
            $profile
        ), ARRAY_A );
        self::$variants_by_object[ $object_id ][ $profile ] = is_array( $row ) ? $row : null;
        return self::$variants_by_object[ $object_id ][ $profile ];
    }

    /**
     * The ready variants made from one generation of an object's original.
     *
     * @return list<array<string,mixed>>|null Null when they cannot be read.
     */
    public static function variants_of_generation( int $object_id, int $generation ): ?array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::variants_table() . " WHERE object_id = %d AND source_generation = %d AND state = 'ready' ORDER BY id ASC",
            $object_id,
            $generation
        ), ARRAY_A );
        return is_array( $rows ) && '' === (string) $wpdb->last_error ? array_values( $rows ) : null;
    }

    /**
     * What the rows say about an object's variants: true for one that can be sent, false for one made from an earlier
     * original, which the asset route refuses. A variant without a row is left out. Null when the original itself is
     * not stored.
     *
     * @param array<string,mixed> $object   Media object row.
     * @param string[]            $profiles Variant profiles.
     * @return array<string,bool>|null
     */
    public static function variants_ready( array $object, array $profiles ): ?array {
        if ( ( $object['state'] ?? '' ) !== 'ready' ) return null;

        self::prime_variants( [ (int) $object['id'] ], $profiles );
        $ready = [];
        foreach ( $profiles as $profile ) {
            $variant = self::get_variant( (int) $object['id'], $profile );
            if ( ! is_array( $variant ) ) continue;
            $ready[ $profile ] = ( $variant['state'] ?? '' ) === 'ready'
                && (int) ( $variant['source_generation'] ?? 0 ) === (int) ( $object['source_generation'] ?? 1 );
        }
        return $ready;
    }

    private static function cache_object( $row ) {
        $object = self::normalize_object_row( $row );
        if ( ! $object ) return null;

        $object_id = (int) $object['id'];
        self::$objects_by_id[ $object_id ] = $object;
        self::$object_ids_by_uuid[ (string) $object['uuid'] ] = $object_id;
        $attachment_id = (int) ( $object['legacy_attachment_id'] ?? 0 );
        if ( $attachment_id > 0 ) self::$object_ids_by_attachment[ $attachment_id ] = $object_id;
        return $object;
    }

    private static function invalidate_object_cache( $object_id ) {
        $object_id = (int) $object_id;
        if ( $object_id <= 0 ) return;
        unset( self::$objects_by_id[ $object_id ] );
        foreach ( self::$object_ids_by_uuid as $uuid => $cached_id ) {
            if ( $object_id === (int) $cached_id ) unset( self::$object_ids_by_uuid[ $uuid ] );
        }
        foreach ( self::$object_ids_by_attachment as $attachment_id => $cached_id ) {
            if ( $object_id === (int) $cached_id ) unset( self::$object_ids_by_attachment[ $attachment_id ] );
        }
    }

    private static function sanitize_fields( $fields, $allowed ) {
        $data = [];
        foreach ( $allowed as $field => $type ) {
            if ( ! array_key_exists( $field, (array) $fields ) ) {
                continue;
            }
            $value = $fields[ $field ];
            if ( 'int' === $type ) $value = max( 0, (int) $value );
            elseif ( 'generation' === $type ) $value = max( 1, (int) $value );
            elseif ( 'key' === $type ) $value = sanitize_key( (string) $value );
            elseif ( 'filename' === $type ) $value = sanitize_file_name( (string) $value );
            elseif ( 'mime' === $type ) $value = sanitize_mime_type( (string) $value );
            elseif ( 'checksum' === $type ) $value = self::normalize_checksum( $value );
            elseif ( 'storage_key' === $type ) $value = self::normalize_storage_key( $value );
            elseif ( 'json' === $type ) $value = wp_json_encode( is_array( $value ) ? $value : [] );
            elseif ( 'text' === $type ) $value = sanitize_textarea_field( (string) $value );
            $data[ $field ] = $value;
        }
        return $data;
    }

    private static function normalize_object_row( $row ) {
        if ( ! is_array( $row ) || empty( $row['id'] ) ) {
            return null;
        }
        foreach ( [ 'id', 'legacy_attachment_id', 'owner_user_id', 'bytes', 'source_generation', 'policy_generation' ] as $field ) {
            $row[ $field ] = (int) ( $row[ $field ] ?? 0 );
        }
        $metadata = json_decode( (string) ( $row['metadata'] ?? '' ), true );
        $row['metadata'] = is_array( $metadata ) ? $metadata : [];
        return $row;
    }

    public static function normalize_reference_row( $row ) {
        foreach ( [ 'id', 'object_id', 'reference_id', 'reference_sub_id', 'owner_user_id', 'group_id' ] as $field ) {
            $row[ $field ] = (int) ( $row[ $field ] ?? 0 );
        }
        return $row;
    }

    /**
     * Release request-local registry state after bounded batch work.
     * Normal web requests benefit from these caches; long-running CLI jobs
     * call this explicitly so memory is bounded by their active page.
     */
    public static function release_request_cache_for_object( $object_id ) {
        $object_id = (int) $object_id;
        if ( $object_id <= 0 ) return;
        self::invalidate_object_cache( $object_id );
        unset( self::$references_by_object[ $object_id ], self::$variants_by_object[ $object_id ] );
    }

    private static function normalize_uuid( $uuid ) {
        $uuid = strtolower( trim( (string) $uuid ) );
        return preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $uuid ) ? $uuid : '';
    }

    private static function normalize_checksum( $checksum ) {
        $checksum = strtolower( trim( (string) $checksum ) );
        return preg_match( '/^[a-f0-9]{64}$/', $checksum ) ? $checksum : '';
    }

    private static function normalize_storage_key( $key ) {
        // Storage keys are identifiers, not filenames. Preserve every valid
        // segment byte-for-byte; only separators and the explicitly ignorable
        // empty/dot segments are normalized.
        $key = str_replace( '\\', '/', (string) $key );
        $parts = array_values( array_filter( explode( '/', $key ), static function( $part ) {
            return '' !== $part && '.' !== $part;
        } ) );
        foreach ( $parts as $part ) {
            if ( '..' === $part || ! preg_match( '/\A[A-Za-z0-9_.-]+\z/', $part ) ) {
                return '';
            }
        }
        return implode( '/', $parts );
    }

    /**
     * Media rows are stamped in UTC by this class: the database would otherwise
     * fill created_at and updated_at in its own (server-local) time zone.
     */
    private static function utc_now(): string {
        return gmdate( 'Y-m-d H:i:s' );
    }

    private static function objects_table() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_media_objects';
    }

    private static function variants_table() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_media_variants';
    }

    private static function references_table() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_media_references';
    }
}
