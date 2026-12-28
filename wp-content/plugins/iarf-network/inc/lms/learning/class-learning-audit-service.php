<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Append-only audit trail for consequential Learning Operations commands. */
final class IARF_LMS_Learning_Audit_Service {
    public static function record( $event_type, $course_id, $target_type, $target_id, array $context = [], $reason = '', $before = null, $after = null, $actor_user_id = null ) {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) return false;

        $table = $wpdb->prefix . 'iarf_lms_learning_audit_events';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) return false;
        $uuid = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : self::fallback_uuid();
        $correlation_id = self::correlation_id();
        $encode = static function( $value ) {
            if ( null === $value ) return '';
            $encoded = wp_json_encode( $value, defined( 'JSON_UNESCAPED_SLASHES' ) ? JSON_UNESCAPED_SLASHES : 0 );
            return is_string( $encoded ) ? hash( 'sha256', $encoded ) : '';
        };

        return false !== $wpdb->insert( $table, [
            'event_uuid' => $uuid,
            'event_type' => sanitize_key( (string) $event_type ),
            'course_id' => absint( $course_id ),
            'actor_user_id' => null === $actor_user_id ? get_current_user_id() : absint( $actor_user_id ),
            'target_type' => sanitize_key( (string) $target_type ),
            'target_id' => absint( $target_id ),
            'reason' => sanitize_text_field( (string) $reason ),
            'before_checksum' => $encode( $before ),
            'after_checksum' => $encode( $after ),
            'context' => wp_json_encode( self::bounded_context( $context ) ),
            'correlation_id' => $correlation_id,
            'created_at' => gmdate( 'Y-m-d H:i:s' ),
        ] );
    }

    private static function bounded_context( array $context ) {
        $allowed = [
            'role', 'status', 'capabilities', 'config_revision', 'assessment_id',
            'placement_id', 'attempt_id', 'award_id', 'reason_code', 'source',
            'attempt_revision', 'evaluation_mode', 'passed', 'from', 'to',
        ];
        $bounded = [];
        foreach ( $allowed as $key ) {
            if ( array_key_exists( $key, $context ) ) $bounded[ $key ] = $context[ $key ];
        }
        return $bounded;
    }

    private static function correlation_id() {
        $header = isset( $_SERVER['HTTP_X_REQUEST_ID'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REQUEST_ID'] ) ) : '';
        return $header ? substr( $header, 0, 64 ) : substr( hash( 'sha256', uniqid( '', true ) ), 0, 32 );
    }

    private static function fallback_uuid() {
        $hex = bin2hex( random_bytes( 16 ) );
        return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
    }
}
