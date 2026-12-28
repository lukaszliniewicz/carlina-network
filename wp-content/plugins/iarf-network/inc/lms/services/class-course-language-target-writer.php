<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-language-registry.php';
require_once __DIR__ . '/class-course-revision-store.php';

/** Owns complete course-language target replacement and its transaction. */
final class IARF_LMS_Course_Language_Target_Writer {
    public const DELIVERY_LEVELS = [ 'text', 'subtitled', 'dubbed' ];

    private $language_registry;
    private $revision_store;

    public function __construct( IARF_LMS_Language_Registry $language_registry, IARF_LMS_Course_Revision_Store $revision_store ) {
        $this->language_registry = $language_registry;
        $this->revision_store = $revision_store;
    }

    /**
     * Replace the complete enabled target set and advance its owning course revision.
     *
     * @return int|WP_Error
     */
    public function replace_course_languages( $course_id, $languages, $expected_revision ) {
        global $wpdb;
        $normalized = [];
        $target_language_rows = $wpdb->get_col( $wpdb->prepare(
            "SELECT language_code FROM {$wpdb->prefix}iarf_lms_course_languages WHERE course_id = %d",
            $course_id
        ) );
        if ( ! empty( $wpdb->last_error ) ) return $this->read_failed();

        $existing_target_languages = array_map( [ IARF_LMS_Language_Registry::class, 'normalize_language' ], (array) $target_language_rows );

        foreach ( (array) $languages as $row ) {
            $row = (array) $row;
            $language = IARF_LMS_Language_Registry::normalize_language( $row['language'] ?? $row['language_code'] ?? '' );
            if ( ! $language || 'und' === $language ) {
                return new WP_Error( 'invalid_content_language', 'A new target must use an enabled BCP 47 language from the registry. An existing disabled target may be retained or removed.', [ 'status' => 400, 'language' => $language ] );
            }
            $language_enabled = $this->language_registry->language_exists( $language );
            if ( ! empty( $wpdb->last_error ) ) return $this->read_failed();
            if ( ! $language_enabled && ! in_array( $language, $existing_target_languages, true ) ) {
                return new WP_Error( 'invalid_content_language', 'A new target must use an enabled BCP 47 language from the registry. An existing disabled target may be retained or removed.', [ 'status' => 400, 'language' => $language ] );
            }

            $delivery = sanitize_key( $row['delivery_level'] ?? 'text' );
            if ( ! in_array( $delivery, self::DELIVERY_LEVELS, true ) ) {
                return new WP_Error( 'invalid_delivery_level', 'delivery_level must be text, subtitled, or dubbed.', [ 'status' => 400 ] );
            }
            $normalized[$language] = [ 'delivery_level' => $delivery ];
            foreach ( [ 'translator_user_id', 'reviewer_user_id' ] as $assignment ) {
                if ( ! array_key_exists( $assignment, $row ) ) continue;
                $user_id = max( 0, (int) $row[$assignment] );
                if ( $user_id > 0 && function_exists( 'get_userdata' ) && ! get_userdata( $user_id ) ) {
                    return new WP_Error( 'invalid_translation_assignee', 'Translator and reviewer assignments must reference existing WordPress users.', [ 'status' => 400, 'field' => $assignment, 'user_id' => $user_id ] );
                }
                $normalized[$language][$assignment] = $user_id;
            }
        }

        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'course_languages_save_failed', 'Could not start the course language transaction.', [ 'status' => 500 ] );
        }
        $check = $this->revision_store->assert_expected_revision( $course_id, $expected_revision, true );
        if ( is_wp_error( $check ) ) {
            $wpdb->query( 'ROLLBACK' );
            return $check;
        }

        $source_language_value = $wpdb->get_var( $wpdb->prepare( "SELECT source_language FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id ) );
        if ( ! empty( $wpdb->last_error ) || null === $source_language_value || false === $source_language_value ) {
            $wpdb->query( 'ROLLBACK' );
            return $this->read_failed();
        }
        $source_language = IARF_LMS_Language_Registry::normalize_language( $source_language_value );
        if ( isset( $normalized[$source_language] ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'source_language_cannot_be_target', 'The canonical source language cannot also be configured as a translation target.', [ 'status' => 400 ] );
        }

        try {
            $existing = $wpdb->get_results( $wpdb->prepare(
                "SELECT language_code, delivery_level, workflow_status, completion_percent, translator_user_id, reviewer_user_id FROM {$wpdb->prefix}iarf_lms_course_languages WHERE course_id = %d",
                $course_id
            ), OBJECT_K );
            if ( ! empty( $wpdb->last_error ) || ! is_array( $existing ) ) {
                $wpdb->query( 'ROLLBACK' );
                return $this->read_failed();
            }

            foreach ( $normalized as $language => $row ) {
                $data = array_merge( $row, [ 'course_id' => (int) $course_id, 'language_code' => $language ] );
                if ( isset( $existing[$language] ) ) {
                    if ( (string) $existing[$language]->delivery_level !== (string) $row['delivery_level'] ) {
                        // Changing the public promise (text/subtitles/dub) needs
                        // a fresh review. The previous approved presentation is
                        // carried forward until this working declaration passes.
                        $data['workflow_status'] = 'draft';
                    }
                    $data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
                    $ok = $wpdb->update( $wpdb->prefix . 'iarf_lms_course_languages', $data, [ 'course_id' => $course_id, 'language_code' => $language ] );
                } else {
                    $data += [ 'translator_user_id' => 0, 'reviewer_user_id' => 0 ];
                    $data['workflow_status'] = 'draft';
                    $data['completion_percent'] = 0;
                    $data += array( 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) );
                    $ok = $wpdb->insert( $wpdb->prefix . 'iarf_lms_course_languages', $data );
                }
                if ( false === $ok ) throw new RuntimeException( 'Could not save a course language.' );
            }
            $keep = array_keys( $normalized );
            if ( $keep ) {
                $placeholders = implode( ',', array_fill( 0, count( $keep ), '%s' ) );
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only generated %s placeholders are interpolated; every course/language value is bound separately.
                $removed = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}iarf_lms_course_languages WHERE course_id = %d AND language_code NOT IN ({$placeholders})", array_merge( [ $course_id ], $keep ) ) );
            } else {
                $removed = $wpdb->delete( $wpdb->prefix . 'iarf_lms_course_languages', [ 'course_id' => $course_id ] );
            }
            if ( false === $removed ) throw new RuntimeException( 'Could not remove course languages.' );
            $revision = $this->revision_store->advance_course_revision( $course_id, 'dirty' );
            if ( is_wp_error( $revision ) ) throw new RuntimeException( $revision->get_error_message() );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the course language transaction.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'course_languages_save_failed', $error->getMessage(), [ 'status' => 500 ] );
        }

        // Publication listeners also change scheduler/cache state, which SQL
        // rollback cannot restore. Notify only once this write is committed.
        /**
         * Fires after a course's language revision has been saved and committed.
         * The database has already committed the revision, so a listener cannot rely on a rollback to undo what it changes elsewhere.
         */
        do_action( 'iarf_lms_course_revision_advanced', (int) $course_id, $revision );
        return $revision;
    }

    private function read_failed(): WP_Error {
        return new WP_Error( 'course_languages_read_failed', 'Could not read course languages.', [ 'status' => 503 ] );
    }
}
