<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Per-request proof that an integration verifier authenticated exact bytes.
 *
 * The context is process-local and keyed by object identity. It cannot be
 * populated by a request parameter supplied over HTTP.
 */
final class IARF_Service_Authentication_Context {
    private static $requests = [];

    public static function mark( $request, $scope, $key_id = '' ) {
        if ( ! is_object( $request ) ) return false;

        $scope = sanitize_key( (string) $scope );
        $key_id = preg_replace( '/[^a-zA-Z0-9_.:-]/', '', (string) $key_id );
        if ( $scope === '' ) return false;

        self::$requests[ spl_object_id( $request ) ] = [
            'scope'  => $scope,
            'key_id' => $key_id,
        ];
        return true;
    }

    public static function scope( $request ) {
        if ( ! is_object( $request ) ) return '';
        return (string) ( self::$requests[ spl_object_id( $request ) ]['scope'] ?? '' );
    }

    public static function key_id( $request ) {
        if ( ! is_object( $request ) ) return '';
        return (string) ( self::$requests[ spl_object_id( $request ) ]['key_id'] ?? '' );
    }

    public static function clear( $request ) {
        if ( is_object( $request ) ) unset( self::$requests[ spl_object_id( $request ) ] );
    }
}
