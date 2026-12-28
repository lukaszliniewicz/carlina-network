<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Takes media objects away for good: every stored file first, then what is known about them. */
final class IARF_Media_Object_Removal {
    /** True once nothing is left. Until then nobody can open the object, and a later call can finish. */
    public static function remove( int $object_id ): bool {
        if ( $object_id <= 0 ) return false;
        $files = IARF_Media_Registry::stored_files( $object_id );
        $gone  = null !== $files;
        foreach ( $files ?? [] as [ $driver_id, $storage_key ] ) {
            $driver = IARF_Media_Storage_Manager::driver( $driver_id );
            if ( is_wp_error( $driver ) || ! $driver->delete( $storage_key ) ) $gone = false;
        }
        if ( $gone && IARF_Media_Registry::purge_object( $object_id ) ) return true;
        IARF_Media_Registry::delete_all_references( $object_id );
        IARF_Media_Registry::update_object( $object_id, [ 'state' => 'deleted' ] );
        IARF_Media_Registry::release_request_cache_for_object( $object_id );
        return false;
    }

    /**
     * Everything of some kinds that one member owns, also what their account no longer points to.
     *
     * @param string[] $kinds
     * @param int      $except An object that stays.
     * @return array{0:bool,1:bool} Removed, failed.
     */
    public static function remove_owned( int $owner_id, array $kinds, int $except = 0 ): array {
        $ids = IARF_Media_Registry::owned_object_ids( $owner_id, $kinds );
        if ( null === $ids ) return [ false, true ];
        $removed = false;
        $failed  = false;
        foreach ( array_diff( $ids, [ $except ] ) as $id ) {
            if ( self::remove( $id ) ) $removed = true;
            else $failed = true;
        }
        return [ $removed, $failed ];
    }
}
