<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Persistence for the one typed Learning Operations profile per LMS item. */
final class IARF_LMS_Learning_Profile_Repository {
    public function table_name() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_lms_learning_profiles';
    }

    public function is_available() {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) return false;
        $table = $this->table_name();
        return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
    }

    public function get( $course_id, $for_update = false ) {
        global $wpdb;
        if ( ! $this->is_available() ) return null;
        $sql = $wpdb->prepare( "SELECT * FROM {$this->table_name()} WHERE course_id = %d", absint( $course_id ) );
        if ( $for_update ) $sql .= ' FOR UPDATE';
        $row = $wpdb->get_row( $sql, ARRAY_A );
        return $row ? $this->normalize( $row ) : null;
    }

    public function ensure_default( $course_id, $user_id = 0 ) {
        global $wpdb;
        if ( ! $this->is_available() ) {
            return new WP_Error( 'learning_profile_schema_unavailable', 'Learning profile storage is not available.', [ 'status' => 503 ] );
        }
        $existing = $this->get( $course_id );
        if ( $existing ) return $existing;

        $inserted = $wpdb->insert( $this->table_name(), [
            'course_id' => absint( $course_id ),
            'progress_mode' => 'off',
            'quizzes_enabled' => 0,
            'assignments_enabled' => 0,
            'credential_mode' => 'none',
            'certificate_template_id' => 0,
            'config_revision' => 1,
            'updated_by' => absint( $user_id ),
            'created_at' => gmdate( 'Y-m-d H:i:s' ),
            'updated_at' => gmdate( 'Y-m-d H:i:s' ),
        ] );
        if ( false === $inserted ) {
            // A concurrent idempotent creator may have won the unique key.
            $existing = $this->get( $course_id );
            if ( $existing ) return $existing;
            return new WP_Error( 'learning_profile_create_failed', 'Could not create the learning profile.', [ 'status' => 500 ] );
        }
        return $this->get( $course_id );
    }

    public function update_locked( $course_id, array $data, $expected_config_revision ) {
        global $wpdb;
        $allowed = [
            'progress_mode', 'quizzes_enabled', 'assignments_enabled',
            'credential_mode', 'certificate_template_id', 'updated_by',
        ];
        $record = [];
        foreach ( $allowed as $field ) {
            if ( ! array_key_exists( $field, $data ) ) continue;
            if ( in_array( $field, [ 'quizzes_enabled', 'assignments_enabled' ], true ) ) {
                $record[ $field ] = empty( $data[ $field ] ) ? 0 : 1;
            } elseif ( in_array( $field, [ 'certificate_template_id', 'updated_by' ], true ) ) {
                $record[ $field ] = absint( $data[ $field ] );
            } else {
                $record[ $field ] = sanitize_key( (string) $data[ $field ] );
            }
        }
        $record['config_revision'] = absint( $expected_config_revision ) + 1;
        $record['updated_at'] = gmdate( 'Y-m-d H:i:s' );
        $updated = $wpdb->update(
            $this->table_name(),
            $record,
            [ 'course_id' => absint( $course_id ), 'config_revision' => absint( $expected_config_revision ) ]
        );
        if ( false === $updated ) {
            return new WP_Error( 'learning_profile_save_failed', 'Could not save the learning profile.', [ 'status' => 500 ] );
        }
        if ( 0 === (int) $updated ) {
            return new WP_Error( 'learning_profile_revision_conflict', 'The learning profile changed in another editor. Reload and try again.', [ 'status' => 409, 'current' => $this->get( $course_id ) ] );
        }
        return $this->get( $course_id );
    }

    public function normalize( $row ) {
        $row = (array) $row;
        foreach ( [ 'course_id', 'certificate_template_id', 'config_revision', 'updated_by' ] as $field ) {
            $row[ $field ] = (int) ( $row[ $field ] ?? 0 );
        }
        foreach ( [ 'quizzes_enabled', 'assignments_enabled' ] as $field ) {
            $row[ $field ] = ! empty( $row[ $field ] );
        }
        return $row;
    }
}
