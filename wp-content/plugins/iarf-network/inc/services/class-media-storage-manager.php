<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-media-private-folder.php';

class IARF_Media_Storage_Manager {
    private static $drivers;

    public static function driver( $driver_id ) {
        $drivers = self::drivers();
        $driver_id = sanitize_key( (string) $driver_id );
        return $drivers[ $driver_id ] ?? new WP_Error( 'media_storage_driver_missing', 'The requested media storage driver is not registered.' );
    }

    public static function preferred_driver() {
        $preferred = defined( 'IARF_NETWORK_MEDIA_STORAGE_DRIVER' )
            ? sanitize_key( (string) IARF_NETWORK_MEDIA_STORAGE_DRIVER )
            : '';
        if ( '' !== $preferred ) {
            $driver = self::driver( $preferred );
            return ! is_wp_error( $driver ) && $driver->is_available()
                ? $driver
                : new WP_Error( 'media_storage_preferred_unavailable', 'The configured media storage driver is unavailable.' );
        }

        foreach ( [ 'local_private', 'encrypted_local' ] as $driver_id ) {
            $driver = self::driver( $driver_id );
            if ( ! is_wp_error( $driver ) && $driver->is_available() ) return $driver;
        }
        return new WP_Error( 'media_private_storage_unavailable', 'No safe private media storage driver is available.' );
    }

    public static function object_key( $uuid, $profile = 'original', $generation = 1 ) {
        $uuid = strtolower( trim( (string) $uuid ) );
        if ( ! preg_match( '/^[a-f0-9-]{36}$/', $uuid ) ) return '';
        $profile = sanitize_key( (string) $profile );
        if ( '' === $profile ) $profile = 'original';
        return sprintf( 'objects/%s/%s/g%d-%s', substr( $uuid, 0, 2 ), $uuid, max( 1, (int) $generation ), $profile );
    }

    /**
     * The folder for one kind of work, or an empty string when no folder may hold it. An empty folder is never
     * written to: callers that build paths from it must check for it.
     */
    public static function work_dir( $namespace ) {
        $base = self::work_base();
        if ( is_wp_error( $base ) ) {
            return '';
        }
        return untrailingslashit( $base ) . '/' . self::namespace_name( $namespace );
    }

    /**
     * Report whether the private work directory is ready for this process. Who owns the WordPress files
     * does not matter; what matters is that this process can write to it and no other account can use it.
     */
    public static function work_dir_health( $namespace ) {
        $dir = self::work_dir( $namespace );
        $exists = '' !== $dir && is_dir( $dir );
        $permissions = $exists ? @fileperms( $dir ) : false;
        $mode = is_int( $permissions ) ? ( $permissions & 0777 ) : null;

        return [
            'path'             => $dir,
            'exists'           => $exists,
            'ready'            => $exists && true === IARF_Media_Private_Folder::usable( $dir ) && IARF_Media_Private_Folder::is_owner_only( $dir ),
            'mode'             => null !== $mode ? sprintf( '%04o', $mode ) : '',
            'runtime_writable' => $exists && is_writable( $dir ),
        ];
    }

    /**
     * Prepare a private work directory and return its path, or the reason it cannot be used.
     *
     * @return string|WP_Error
     */
    public static function prepare_work_dir( $namespace ) {
        $base = self::work_base();
        if ( is_wp_error( $base ) ) {
            return $base;
        }
        $dir = untrailingslashit( $base ) . '/' . self::namespace_name( $namespace );
        $ready = IARF_Media_Private_Folder::ensure( $dir, false );
        if ( is_wp_error( $ready ) ) {
            return $ready;
        }
        if ( ! IARF_Media_Private_Folder::is_owner_only( $dir ) ) {
            return new WP_Error(
                'media_work_dir_unavailable',
                __( 'Private media staging is open to other accounts. Set its folder to 0700.', 'iarf-network' ),
                [ 'status' => 503 ]
            );
        }
        return $dir;
    }

    /** @return string|WP_Error The folder that holds the work directories, chosen with the other private folders. */
    private static function work_base() {
        return IARF_Media_Private_Folder::choose(
            IARF_Media_Private_Folder::constant_value( 'IARF_NETWORK_MEDIA_WORK_DIR' ),
            IARF_Media_Private_Folder::default_dir( 'work' ),
            'work'
        );
    }

    /** @return WP_Error|null Why no folder may hold the work directories, or null when one may. */
    public static function work_refusal() {
        $base = self::work_base();
        return is_wp_error( $base ) ? $base : null;
    }

    private static function namespace_name( $namespace ) {
        $namespace = sanitize_key( (string) $namespace );
        return '' !== $namespace ? $namespace : 'general';
    }

    public static function health() {
        $health = [];
        foreach ( self::drivers() as $id => $driver ) {
            $health[ $id ] = [
                'available' => (bool) $driver->is_available(),
                'preferred' => false,
            ];
        }
        $preferred = self::preferred_driver();
        if ( ! is_wp_error( $preferred ) && isset( $health[ $preferred->id() ] ) ) {
            $health[ $preferred->id() ]['preferred'] = true;
        }
        return $health;
    }

    private static function drivers() {
        if ( null !== self::$drivers ) return self::$drivers;
        $drivers = [
            'local_private'  => new IARF_Local_Private_Storage_Driver(),
            'encrypted_local' => new IARF_Encrypted_Local_Storage_Driver(),
        ];
        if ( function_exists( 'apply_filters' ) ) {
            /**
             * Filters the media storage drivers, so that a plugin can add another place to keep files. Return drivers
             * that implement IARF_Media_Storage_Driver, keyed by their ID; others are dropped.
             */
            $drivers = apply_filters( 'iarf_network_media_storage_drivers', $drivers );
        }
        self::$drivers = array_filter( (array) $drivers, static function( $driver ) {
            return $driver instanceof IARF_Media_Storage_Driver;
        } );
        return self::$drivers;
    }
}
