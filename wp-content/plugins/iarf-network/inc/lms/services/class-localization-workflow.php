<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-localization-contract.php';
require_once __DIR__ . '/class-language-registry.php';
require_once __DIR__ . '/class-translation-source-reader.php';
require_once __DIR__ . '/class-course-revision-store.php';

class IARF_LMS_Localization_Workflow {
    private $language_registry;
    private $translation_source_reader;
    private $revision_store;

    public function __construct( IARF_LMS_Language_Registry $language_registry, IARF_LMS_Translation_Source_Reader $translation_source_reader, IARF_LMS_Course_Revision_Store $revision_store ) {
        $this->language_registry = $language_registry;
        $this->translation_source_reader = $translation_source_reader;
        $this->revision_store = $revision_store;
    }

    public function get_localizations( $course_id, $filters = [], $include_working = false ) {
        global $wpdb;
        $has_entity_type = isset( $filters['entity_type'] ) && $filters['entity_type'] !== '';
        $has_entity_id = isset( $filters['entity_id'] ) && $filters['entity_id'] !== '';
        $has_language = isset( $filters['language'] ) && $filters['language'] !== '';
        $entity_type = $has_entity_type ? sanitize_key( $filters['entity_type'] ) : null;
        $entity_id = $has_entity_id ? (int) $filters['entity_id'] : null;
        $language = $has_language ? IARF_LMS_Language_Registry::normalize_language( $filters['language'] ) : null;
        $mask = ( $has_entity_type ? 1 : 0 ) | ( $has_entity_id ? 2 : 0 ) | ( $has_language ? 4 : 0 );
        $rows = [];

        // Literal prepared variants preserve indexed equality predicates for every optional-filter combination.
        if ( ! $include_working ) {
            switch ( $mask ) {
                case 0:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND workflow_status = 'published' ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id
                    ), ARRAY_A );
                    break;
                case 1:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_type = %s AND workflow_status = 'published' ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id,
                        $entity_type
                    ), ARRAY_A );
                    break;
                case 2:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_id = %d AND workflow_status = 'published' ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id,
                        $entity_id
                    ), ARRAY_A );
                    break;
                case 3:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_type = %s AND entity_id = %d AND workflow_status = 'published' ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id,
                        $entity_type,
                        $entity_id
                    ), ARRAY_A );
                    break;
                case 4:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND language_code = %s AND workflow_status = 'published' ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id,
                        $language
                    ), ARRAY_A );
                    break;
                case 5:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_type = %s AND language_code = %s AND workflow_status = 'published' ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id,
                        $entity_type,
                        $language
                    ), ARRAY_A );
                    break;
                case 6:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_id = %d AND language_code = %s AND workflow_status = 'published' ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id,
                        $entity_id,
                        $language
                    ), ARRAY_A );
                    break;
                case 7:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_type = %s AND entity_id = %d AND language_code = %s AND workflow_status = 'published' ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id,
                        $entity_type,
                        $entity_id,
                        $language
                    ), ARRAY_A );
                    break;
            }
        } else {
            switch ( $mask ) {
                case 0:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id
                    ), ARRAY_A );
                    break;
                case 1:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_type = %s ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id,
                        $entity_type
                    ), ARRAY_A );
                    break;
                case 2:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_id = %d ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id,
                        $entity_id
                    ), ARRAY_A );
                    break;
                case 3:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_type = %s AND entity_id = %d ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id,
                        $entity_type,
                        $entity_id
                    ), ARRAY_A );
                    break;
                case 4:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND language_code = %s ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id,
                        $language
                    ), ARRAY_A );
                    break;
                case 5:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_type = %s AND language_code = %s ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id,
                        $entity_type,
                        $language
                    ), ARRAY_A );
                    break;
                case 6:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_id = %d AND language_code = %s ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id,
                        $entity_id,
                        $language
                    ), ARRAY_A );
                    break;
                case 7:
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_type = %s AND entity_id = %d AND language_code = %s ORDER BY language_code ASC, entity_type ASC, entity_id ASC",
                        (int) $course_id,
                        $entity_type,
                        $entity_id,
                        $language
                    ), ARRAY_A );
                    break;
            }
        }
        $rows = (array) $rows;
        foreach ( $rows as &$row ) $row = $this->format_localization( $row );
        unset( $row );
        return (array) $rows;
    }

    /**
     * Atomically save up to 100 draft units and advance content_revision once.
     */
    public function save_translation_drafts( $course_id, $language, $units, $expected_revision, $source_language = '', $provenance = 'manual' ) {
        global $wpdb;
        $normalized = $this->normalize_translation_batch_units( $units, true );
        if ( is_wp_error( $normalized ) ) return $normalized;
        $language = IARF_LMS_Language_Registry::normalize_language( $language );
        $source_language = IARF_LMS_Language_Registry::normalize_language( $source_language );
        $provenance = sanitize_key( $provenance );
        if ( ! in_array( $provenance, [ 'manual', 'mcp', 'import' ], true ) ) $provenance = 'manual';
        // A save that is not a person's browser request is an agent's work,
        // whatever the body says (contract 3.6, decision 14).
        if ( ! $this->is_person_request() ) $provenance = 'mcp';
        foreach ( $normalized as $unit ) {
            $denied = $this->save_denied( $course_id, $language, $unit['entity_type'], $unit['entity_id'] );
            if ( $denied ) return $denied;
        }

        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'localization_batch_save_failed', 'Could not save the translation batch.', [ 'status' => 500 ] );
        }
        $check = $this->revision_store->assert_expected_revision( $course_id, $expected_revision, true );
        if ( is_wp_error( $check ) ) {
            $wpdb->query( 'ROLLBACK' );
            return $check;
        }
        if ( ! $language || 'und' === $language || ! $this->is_course_target_language( $course_id, $language ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'course_target_language_required', 'That language is not an enabled target for this course.', [ 'status' => 409, 'language' => $language ] );
        }

        $sources = $this->translation_source_reader->load_units( $course_id, $normalized );
        if ( is_wp_error( $sources ) ) {
            $wpdb->query( 'ROLLBACK' );
            return $sources;
        }
        if ( ! $source_language || 'und' === $source_language || ! hash_equals( $sources['source_language'], $source_language ) || $source_language === $language ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'translation_source_language_mismatch', 'source_language must match the current canonical course source and differ from the target.', [ 'status' => 409, 'source_language' => $sources['source_language'] ] );
        }
        $source_map = [];
        foreach ( $sources['units'] as $unit ) $source_map[$unit['entity_type'] . ':' . $unit['entity_id']] = $unit;
        if ( count( $source_map ) !== count( $normalized ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'localization_entity_not_found', 'One or more translation units no longer belong to this course.', [ 'status' => 404 ] );
        }

        $existing_map = [];
        foreach ( $this->get_localizations( $course_id, [ 'language' => $language ], true ) as $row ) {
            $existing_map[$row['entity_type'] . ':' . (int) $row['entity_id']] = $row;
        }
        $requested_keys = [];
        $changed_keys = [];
        $notes_only_keys = [];
        $unchanged = 0;
        foreach ( $normalized as $unit ) {
            $key = $unit['entity_type'] . ':' . $unit['entity_id'];
            $source = $source_map[$key];
            if ( ! hash_equals( $source['source_hash'], $unit['source_hash'] ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'localization_source_changed', 'A source unit changed. Read the workspace again before saving.', [ 'status' => 409, 'entity_type' => $unit['entity_type'], 'entity_id' => $unit['entity_id'], 'source_hash' => $source['source_hash'] ] );
            }
            $existing = $existing_map[$key] ?? null;
            $data = [
                'course_id' => (int) $course_id,
                'entity_type' => $unit['entity_type'],
                'entity_id' => (int) $unit['entity_id'],
                'language_code' => $language,
                'title' => array_key_exists( 'title', $unit ) ? sanitize_text_field( $unit['title'] ) : ( $existing['title'] ?? '' ),
                'description' => array_key_exists( 'description', $unit ) ? wp_kses_post( $unit['description'] ) : ( $existing['description'] ?? '' ),
                'review_notes' => array_key_exists( 'review_notes', $unit ) ? sanitize_textarea_field( (string) $unit['review_notes'] ) : ( $existing['review_notes'] ?? '' ),
                'workflow_status' => 'draft',
                'source_hash' => $source['source_hash'],
                'is_stale' => 0,
                'provenance' => $provenance,
                'revision' => (int) ( $existing['revision'] ?? 0 ) + 1,
                'translator_user_id' => get_current_user_id(),
                'reviewer_user_id' => 0,
                'reviewed_at' => null,
                'published_at' => null,
            ];
            if ( $this->reviewed_via_column_ready() ) $data['reviewed_via'] = null;
            $requested_keys[$key] = true;
            if ( $this->localization_matches_effective_data( $existing, $data ) ) {
                $unchanged++;
                continue;
            }
            // A note on unchanged text touches only the note: provenance,
            // source hash, staleness, status and actors stay exactly as
            // stored, whatever the request claims. The course revision does
            // not move, so no queued publication candidate is superseded.
            if ( $existing && array_key_exists( 'review_notes', $unit )
                && $this->sent_text_matches_existing( $existing, $data['title'], $data['description'] )
            ) {
                $ok = $wpdb->update( $wpdb->prefix . 'iarf_lms_localizations', [
                    'review_notes' => $data['review_notes'],
                    'revision' => (int) ( $existing['revision'] ?? 0 ) + 1,
                    'updated_at' => gmdate( 'Y-m-d H:i:s' ),
                ], [ 'id' => (int) $existing['id'] ] );
                if ( false === $ok ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'localization_batch_save_failed', 'Could not save the translation batch.', [ 'status' => 500, 'entity_type' => $unit['entity_type'], 'entity_id' => $unit['entity_id'] ] );
                }
                $notes_only_keys[$key] = true;
                continue;
            }
            if ( ! $existing ) $data['created_at'] = gmdate( 'Y-m-d H:i:s' );
            $data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
            $ok = $existing
                ? $wpdb->update( $wpdb->prefix . 'iarf_lms_localizations', $data, [ 'id' => (int) $existing['id'] ] )
                : $wpdb->insert( $wpdb->prefix . 'iarf_lms_localizations', $data );
            if ( false === $ok ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'localization_batch_save_failed', 'Could not save the translation batch.', [ 'status' => 500, 'entity_type' => $unit['entity_type'], 'entity_id' => $unit['entity_id'] ] );
            }
            $changed_keys[$key] = true;
        }

        if ( ! $changed_keys ) {
            if ( $notes_only_keys ) {
                $saved_map = [];
                foreach ( $this->get_localizations( $course_id, [ 'language' => $language ], true ) as $row ) {
                    $saved_map[$row['entity_type'] . ':' . (int) $row['entity_id']] = $row;
                }
                $existing_map = $saved_map;
            }
            if ( false === $wpdb->query( 'COMMIT' ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'localization_batch_save_failed', 'Could not save the translation batch.', [ 'status' => 500 ] );
            }
            $saved = [];
            foreach ( $normalized as $unit ) {
                $key = $unit['entity_type'] . ':' . $unit['entity_id'];
                if ( isset( $existing_map[$key] ) ) $saved[] = $existing_map[$key];
            }
            return [
                'localizations' => $saved,
                'updated' => count( $notes_only_keys ),
                'unchanged' => $unchanged,
                'content_revision' => (int) $expected_revision,
            ];
        }

        $revision = $this->revision_store->advance_course_revision( $course_id, 'dirty' );
        if ( is_wp_error( $revision ) ) {
            $wpdb->query( 'ROLLBACK' );
            return $revision;
        }
        $completion = $this->recalculate_completion( $course_id, $language );
        if ( is_wp_error( $completion ) ) {
            $wpdb->query( 'ROLLBACK' );
            return $completion;
        }

        $saved_map = [];
        foreach ( $this->get_localizations( $course_id, [ 'language' => $language ], true ) as $row ) {
            $saved_map[$row['entity_type'] . ':' . (int) $row['entity_id']] = $row;
        }
        $saved = [];
        foreach ( $normalized as $unit ) {
            $key = $unit['entity_type'] . ':' . $unit['entity_id'];
            if ( isset( $requested_keys[$key], $saved_map[$key] ) ) $saved[] = $saved_map[$key];
        }
        if ( false === $wpdb->query( 'COMMIT' ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'localization_batch_save_failed', 'Could not save the translation batch.', [ 'status' => 500 ] );
        }
        do_action( 'iarf_lms_course_revision_advanced', (int) $course_id, $revision );
        return [
            'localizations' => $saved,
            'updated' => count( $changed_keys ) + count( $notes_only_keys ),
            'unchanged' => $unchanged,
            'content_revision' => $revision,
        ];
    }

    /**
     * Atomically move a set of translation units through one workflow step.
     * Publication remains exclusively owned by the course publication gate.
     */
    public function transition_translation_batch( $course_id, $language, $units, $status, $expected_revision, $source_language = '', $notes = null ) {
        global $wpdb;
        $normalized = $this->normalize_translation_batch_units( $units, false );
        if ( is_wp_error( $normalized ) ) return $normalized;
        $language = IARF_LMS_Language_Registry::normalize_language( $language );
        $source_language = IARF_LMS_Language_Registry::normalize_language( $source_language );
        $status = sanitize_key( $status );
        if ( ! in_array( $status, [ 'draft', 'in_review', 'approved' ], true ) ) {
            return new WP_Error( 'invalid_workflow_status', 'Bulk transitions support draft, in_review, or approved. Publication requires a course publication request.', [ 'status' => 400 ] );
        }
        foreach ( $normalized as $unit ) {
            $denied = $this->transition_denied( $course_id, $language, $status, $unit['entity_type'], $unit['entity_id'] );
            if ( $denied ) return $denied;
        }

        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'localization_batch_transition_failed', 'Could not transition the translation batch.', [ 'status' => 500 ] );
        }
        $check = $this->revision_store->assert_expected_revision( $course_id, $expected_revision, true );
        if ( is_wp_error( $check ) ) {
            $wpdb->query( 'ROLLBACK' );
            return $check;
        }
        if ( ! $language || 'und' === $language || ! $this->is_course_target_language( $course_id, $language ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'course_target_language_required', 'That language is not an enabled target for this course.', [ 'status' => 409, 'language' => $language ] );
        }
        $sources = $this->translation_source_reader->load_units( $course_id, $normalized );
        if ( is_wp_error( $sources ) ) {
            $wpdb->query( 'ROLLBACK' );
            return $sources;
        }
        if ( ! $source_language || 'und' === $source_language || ! hash_equals( $sources['source_language'], $source_language ) || $source_language === $language ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'translation_source_language_mismatch', 'source_language must match the current canonical course source and differ from the target.', [ 'status' => 409, 'source_language' => $sources['source_language'] ] );
        }

        $source_map = [];
        foreach ( $sources['units'] as $unit ) $source_map[$unit['entity_type'] . ':' . $unit['entity_id']] = $unit;
        $rows = [];
        foreach ( $this->get_localizations( $course_id, [ 'language' => $language ], true ) as $row ) {
            $rows[$row['entity_type'] . ':' . (int) $row['entity_id']] = $row;
        }
        $allowed = [
            'draft' => [ 'draft', 'in_review' ],
            'in_review' => [ 'draft', 'approved' ],
            'approved' => [ 'draft', 'published' ],
            'published' => [ 'draft' ],
        ];

        foreach ( $normalized as $unit ) {
            $key = $unit['entity_type'] . ':' . $unit['entity_id'];
            if ( empty( $source_map[$key] ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'localization_entity_not_found', 'A translation unit no longer belongs to this course.', [ 'status' => 404, 'entity_type' => $unit['entity_type'], 'entity_id' => $unit['entity_id'] ] );
            }
            if ( empty( $rows[$key] ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'localization_not_found', 'Save every translation unit before moving it through review.', [ 'status' => 404, 'entity_type' => $unit['entity_type'], 'entity_id' => $unit['entity_id'] ] );
            }
            $source = $source_map[$key];
            $row = $rows[$key];
            // Sending back to draft publishes nothing, so stale units can
            // be sent back in a batch for the same reason as singly.
            if (
                'draft' !== $status
                && (
                    ! hash_equals( $source['source_hash'], $unit['source_hash'] )
                    || ! hash_equals( $source['source_hash'], (string) $row['source_hash'] )
                    || ! empty( $row['is_stale'] )
                )
            ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'localization_source_changed', 'A translation unit is stale. Read the workspace and update the draft before review.', [ 'status' => 409, 'entity_type' => $unit['entity_type'], 'entity_id' => $unit['entity_id'], 'source_hash' => $source['source_hash'] ] );
            }
            $current_status = sanitize_key( $row['status'] ?? $row['workflow_status'] ?? '' );
            if ( ! in_array( $status, $allowed[$current_status] ?? [], true ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'invalid_workflow_transition', 'At least one translation unit cannot make that workflow transition.', [ 'status' => 409, 'entity_type' => $unit['entity_type'], 'entity_id' => $unit['entity_id'], 'current_status' => $current_status, 'requested_status' => $status ] );
            }

            $data = [ 'workflow_status' => $status ];
            // A transition that sends no notes keeps the stored ones.
            $unit_notes = array_key_exists( 'review_notes', $unit ) ? $unit['review_notes'] : $notes;
            if ( null !== $unit_notes ) $data['review_notes'] = sanitize_textarea_field( $unit_notes );
            if ( 'approved' === $status ) {
                $data['reviewer_user_id'] = get_current_user_id();
                $data['reviewed_at'] = current_time( 'mysql' );
                if ( $this->reviewed_via_column_ready() ) $data['reviewed_via'] = $this->is_person_request() ? 'person' : 'agent';
            }
            if ( 'draft' === $status ) {
                $data['published_at'] = null;
                if ( $this->reviewed_via_column_ready() ) $data['reviewed_via'] = null;
            }
            if ( $this->stored_values_differ( $data, $row ) ) $data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
            $ok = $wpdb->update( $wpdb->prefix . 'iarf_lms_localizations', $data, [ 'id' => (int) $row['id'] ] );
            if ( false === $ok ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'localization_batch_transition_failed', 'Could not transition the translation batch.', [ 'status' => 500, 'entity_type' => $unit['entity_type'], 'entity_id' => $unit['entity_id'] ] );
            }
        }

        $revision = $this->revision_store->advance_course_revision( $course_id, 'dirty' );
        if ( is_wp_error( $revision ) ) {
            $wpdb->query( 'ROLLBACK' );
            return $revision;
        }
        $completion = $this->recalculate_completion( $course_id, $language );
        if ( is_wp_error( $completion ) ) {
            $wpdb->query( 'ROLLBACK' );
            return $completion;
        }
        if ( false === $wpdb->query( 'COMMIT' ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'localization_batch_transition_failed', 'Could not transition the translation batch.', [ 'status' => 500 ] );
        }
        do_action( 'iarf_lms_course_revision_advanced', (int) $course_id, $revision );
        return [
            'status' => $status,
            'updated' => count( $normalized ),
            'content_revision' => $revision,
        ];
    }

    public function save_localization( $course_id, $entity_type, $entity_id, $language, $params ) {
        global $wpdb;
        $entity_type = sanitize_key( $entity_type );
        $entity_id = (int) $entity_id;
        $language = IARF_LMS_Language_Registry::normalize_language( $language );
        $valid = $this->validate_entity( $course_id, $entity_type, $entity_id );
        if ( is_wp_error( $valid ) ) return $valid;
        if ( ! $language || $language === 'und' || ! $this->language_registry->language_exists( $language ) ) return new WP_Error( 'invalid_content_language', 'Use an enabled BCP 47 target language.', [ 'status' => 400 ] );
        $denied = $this->save_denied( $course_id, $language, $entity_type, $entity_id );
        if ( $denied ) return $denied;
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'localization_save_failed', 'Could not save localization.', [ 'status' => 500 ] );
        }
        $check = $this->revision_store->assert_expected_revision( $course_id, $params['expected_revision'] ?? null, true );
        if ( is_wp_error( $check ) ) {
            $wpdb->query( 'ROLLBACK' );
            return $check;
        }
        if ( ! $this->is_course_target_language( $course_id, $language ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'course_target_language_required', 'Add and assign this target language on the course before translating it.', [ 'status' => 409, 'language' => $language ] );
        }
        $source_hash = $this->translation_source_reader->source_hash( $course_id, $entity_type, $entity_id );
        if ( is_wp_error( $source_hash ) ) {
            $wpdb->query( 'ROLLBACK' );
            return $source_hash;
        }
        $provided_source_hash = strtolower( trim( (string) ( $params['source_hash'] ?? '' ) ) );
        if ( ! preg_match( '/^[a-f0-9]{64}$/', $provided_source_hash ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'localization_source_hash_required', 'A current 64-character source_hash is required.', [ 'status' => 428, 'source_hash' => $source_hash ] );
        }
        if ( ! hash_equals( $source_hash, $provided_source_hash ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'localization_source_changed', 'The source changed. Read it again before updating this translation.', [ 'status' => 409, 'source_hash' => $source_hash ] );
        }

        $existing = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_type = %s AND entity_id = %d AND language_code = %s",
            $course_id, $entity_type, $entity_id, $language
        ), ARRAY_A );
        // "Still correct": the person has read the current source and keeps the stored text. Only the
        // source hash and the stale mark change, and the row keeps its step, so a reviewed text is not demoted.
        if ( ! empty( $params['still_correct'] ) ) {
            if ( ! $existing ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'localization_not_found', 'There is no translation to confirm.', [ 'status' => 404 ] );
            }
            if ( empty( $existing['is_stale'] ) && hash_equals( $source_hash, (string) ( $existing['source_hash'] ?? '' ) ) ) {
                if ( false === $wpdb->query( 'COMMIT' ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'localization_save_failed', 'Could not save localization.', [ 'status' => 500 ] );
                }
                return [
                    'localization' => $this->format_localization( $existing ),
                    'content_revision' => (int) $params['expected_revision'],
                    'unchanged' => true,
                ];
            }
            $ok = $wpdb->update( $wpdb->prefix . 'iarf_lms_localizations', [
                'source_hash' => $source_hash,
                'is_stale' => 0,
                'revision' => (int) ( $existing['revision'] ?? 0 ) + 1,
                'updated_at' => gmdate( 'Y-m-d H:i:s' ),
            ], [ 'id' => (int) $existing['id'] ] );
            if ( false === $ok ) { $wpdb->query( 'ROLLBACK' ); return new WP_Error( 'localization_save_failed', 'Could not save localization.', [ 'status' => 500 ] ); }
            $revision = $this->revision_store->advance_course_revision( $course_id, 'dirty' );
            if ( is_wp_error( $revision ) ) { $wpdb->query( 'ROLLBACK' ); return $revision; }
            $completion = $this->recalculate_completion( $course_id, $language );
            if ( is_wp_error( $completion ) ) { $wpdb->query( 'ROLLBACK' ); return $completion; }
            if ( false === $wpdb->query( 'COMMIT' ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'localization_save_failed', 'Could not save localization.', [ 'status' => 500 ] );
            }
            do_action( 'iarf_lms_course_revision_advanced', (int) $course_id, $revision );
            $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_type = %s AND entity_id = %d AND language_code = %s", $course_id, $entity_type, $entity_id, $language ), ARRAY_A );
            return [ 'localization' => $this->format_localization( $row ), 'content_revision' => $revision ];
        }
        // A note on unchanged text touches only the note: provenance, source
        // hash, staleness, status and actors stay exactly as stored, and the
        // course revision does not move, so no queued publication candidate
        // is superseded. This holds whatever provenance the request claims.
        if ( $existing && array_key_exists( 'review_notes', $params ) ) {
            $sent_title = array_key_exists( 'title', $params ) ? sanitize_text_field( $params['title'] ) : ( $existing['title'] ?? '' );
            $sent_description = array_key_exists( 'description', $params ) ? wp_kses_post( $params['description'] ) : ( $existing['description'] ?? '' );
            if ( $this->sent_text_matches_existing( $existing, $sent_title, $sent_description ) ) {
                $sent_notes = sanitize_textarea_field( (string) $params['review_notes'] );
                if ( (string) ( $existing['review_notes'] ?? '' ) === $sent_notes ) {
                    if ( false === $wpdb->query( 'COMMIT' ) ) {
                        $wpdb->query( 'ROLLBACK' );
                        return new WP_Error( 'localization_save_failed', 'Could not save localization.', [ 'status' => 500 ] );
                    }
                    return [
                        'localization' => $this->format_localization( $existing ),
                        'content_revision' => (int) $params['expected_revision'],
                        'unchanged' => true,
                    ];
                }
                $ok = $wpdb->update( $wpdb->prefix . 'iarf_lms_localizations', [
                    'review_notes' => $sent_notes,
                    'revision' => (int) ( $existing['revision'] ?? 0 ) + 1,
                    'updated_at' => gmdate( 'Y-m-d H:i:s' ),
                ], [ 'id' => (int) $existing['id'] ] );
                if ( false === $ok ) { $wpdb->query( 'ROLLBACK' ); return new WP_Error( 'localization_save_failed', 'Could not save localization.', [ 'status' => 500 ] ); }
                if ( false === $wpdb->query( 'COMMIT' ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'localization_save_failed', 'Could not save localization.', [ 'status' => 500 ] );
                }
                $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_type = %s AND entity_id = %d AND language_code = %s", $course_id, $entity_type, $entity_id, $language ), ARRAY_A );
                return [ 'localization' => $this->format_localization( $row ), 'content_revision' => (int) $params['expected_revision'] ];
            }
        }
        $data = [
            'course_id' => (int) $course_id,
            'entity_type' => $entity_type,
            'entity_id' => $entity_id,
            'language_code' => $language,
            'title' => array_key_exists( 'title', $params ) ? sanitize_text_field( $params['title'] ) : ( $existing['title'] ?? '' ),
            'description' => array_key_exists( 'description', $params ) ? wp_kses_post( $params['description'] ) : ( $existing['description'] ?? '' ),
            'review_notes' => array_key_exists( 'review_notes', $params ) ? sanitize_textarea_field( (string) $params['review_notes'] ) : ( $existing['review_notes'] ?? '' ),
            'workflow_status' => 'draft',
            'source_hash' => $source_hash,
            'is_stale' => 0,
            'provenance' => $this->is_person_request() ? ( in_array( sanitize_key( $params['provenance'] ?? 'manual' ), [ 'manual', 'mcp', 'import' ], true ) ? sanitize_key( $params['provenance'] ?? 'manual' ) : 'manual' ) : 'mcp',
            'revision' => (int) ( $existing['revision'] ?? 0 ) + 1,
            'translator_user_id' => get_current_user_id(),
            'reviewer_user_id' => 0,
            'reviewed_at' => null,
            'published_at' => null,
        ];
        if ( $this->reviewed_via_column_ready() ) $data['reviewed_via'] = null;
        if ( $this->localization_matches_effective_data( $existing, $data ) ) {
            if ( false === $wpdb->query( 'COMMIT' ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'localization_save_failed', 'Could not save localization.', [ 'status' => 500 ] );
            }
            return [
                'localization' => $this->format_localization( $existing ),
                'content_revision' => (int) $params['expected_revision'],
                'unchanged' => true,
            ];
        }
        if ( ! $existing ) $data['created_at'] = gmdate( 'Y-m-d H:i:s' );
        $data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
        $ok = $existing
            ? $wpdb->update( $wpdb->prefix . 'iarf_lms_localizations', $data, [ 'id' => (int) $existing['id'] ] )
            : $wpdb->insert( $wpdb->prefix . 'iarf_lms_localizations', $data );
        if ( false === $ok ) { $wpdb->query( 'ROLLBACK' ); return new WP_Error( 'localization_save_failed', 'Could not save localization.', [ 'status' => 500 ] ); }
        $revision = $this->revision_store->advance_course_revision( $course_id, 'dirty' );
        if ( is_wp_error( $revision ) ) { $wpdb->query( 'ROLLBACK' ); return $revision; }
        $completion = $this->recalculate_completion( $course_id, $language );
        if ( is_wp_error( $completion ) ) { $wpdb->query( 'ROLLBACK' ); return $completion; }
        if ( false === $wpdb->query( 'COMMIT' ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'localization_save_failed', 'Could not save localization.', [ 'status' => 500 ] );
        }
        do_action( 'iarf_lms_course_revision_advanced', (int) $course_id, $revision );
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_type = %s AND entity_id = %d AND language_code = %s", $course_id, $entity_type, $entity_id, $language ), ARRAY_A );
        return [ 'localization' => $this->format_localization( $row ), 'content_revision' => $revision ];
    }

    /** Whether the sent title and description are exactly the stored text. */
    private function sent_text_matches_existing( $existing, $title, $description ) {
        if ( ! is_array( $existing ) || ! $existing ) return false;
        return (string) ( $existing['title'] ?? '' ) === (string) $title
            && (string) ( $existing['description'] ?? '' ) === (string) $description;
    }

    /** Whether an existing row already contains the effective saved values, note included. */
    private function localization_matches_effective_data( $existing, $data ) {
        if ( ! is_array( $existing ) || ! $existing || ! empty( $existing['is_stale'] ) || ! empty( $data['is_stale'] ) ) return false;
        foreach ( [ 'title', 'description', 'source_hash' ] as $field ) {
            if ( (string) ( $existing[$field] ?? '' ) !== (string) ( $data[$field] ?? '' ) ) return false;
        }
        if ( array_key_exists( 'review_notes', $data ) && (string) ( $existing['review_notes'] ?? '' ) !== (string) $data['review_notes'] ) return false;
        return true;
    }

    public function transition_localization( $course_id, $entity_type, $entity_id, $language, $status, $expected_revision, $notes = null, $expected_source_hash = null ) {
        global $wpdb;
        $status = sanitize_key( $status );
        if ( ! in_array( $status, IARF_LMS_Localization_Contract::WORKFLOW_STATES, true ) ) return new WP_Error( 'invalid_workflow_status', 'Invalid localization workflow state.', [ 'status' => 400 ] );
        if ( $status === 'published' ) return new WP_Error( 'publication_request_required', 'Approve the localization, then publish the course candidate. Localizations cannot bypass the publication gate.', [ 'status' => 409 ] );
        $transition_language = IARF_LMS_Language_Registry::normalize_language( $language );
        $denied = $this->transition_denied( $course_id, $transition_language, $status, sanitize_key( $entity_type ), (int) $entity_id );
        if ( $denied ) return $denied;
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'localization_transition_failed', 'Could not change localization state.', [ 'status' => 500 ] );
        }
        $check = $this->revision_store->assert_expected_revision( $course_id, $expected_revision, true );
        if ( is_wp_error( $check ) ) {
            $wpdb->query( 'ROLLBACK' );
            return $check;
        }
        $language = IARF_LMS_Language_Registry::normalize_language( $language );
        if ( ! $this->is_course_target_language( $course_id, $language ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'course_target_language_required', 'That language is not an enabled target for this course.', [ 'status' => 409, 'language' => $language ] );
        }
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d AND entity_type = %s AND entity_id = %d AND language_code = %s",
            $course_id, sanitize_key( $entity_type ), (int) $entity_id, $language
        ), ARRAY_A );
        if ( ! $row ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'localization_not_found', 'Localization not found.', [ 'status' => 404 ] );
        }
        $current_hash = $this->translation_source_reader->source_hash( $course_id, $row['entity_type'], $row['entity_id'] );
        if ( is_wp_error( $current_hash ) ) {
            $wpdb->query( 'ROLLBACK' );
            return $current_hash;
        }
        $expected_source_hash = strtolower( trim( (string) $expected_source_hash ) );
        if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected_source_hash ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'localization_source_hash_required', 'Review transitions require the current 64-character source_hash.', [ 'status' => 428, 'source_hash' => $current_hash ] );
        }
        // Sending back to draft publishes nothing, so a stale item can be
        // sent back; every other target still requires the current hash.
        if ( 'draft' !== $status && ( ! hash_equals( $current_hash, $expected_source_hash ) || ! hash_equals( $row['source_hash'], $expected_source_hash ) ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'localization_source_changed', 'The source changed. Read it again before changing review state.', [ 'status' => 409, 'source_hash' => $current_hash ] );
        }
        if ( 'approved' === $status && ( ! empty( $row['is_stale'] ) || ! hash_equals( $current_hash, $row['source_hash'] ) ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'stale_localization', 'A stale localization cannot be approved or published.', [ 'status' => 409, 'source_hash' => $current_hash ] );
        }
        $allowed = [
            'draft' => [ 'draft', 'in_review' ],
            'in_review' => [ 'draft', 'approved' ],
            'approved' => [ 'draft', 'published' ],
            'published' => [ 'draft' ],
        ];
        if ( ! in_array( $status, $allowed[$row['workflow_status']] ?? [], true ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'invalid_workflow_transition', 'That workflow transition is not allowed.', [ 'status' => 409 ] );
        }
        $data = [ 'workflow_status' => $status ];
        // A transition that sends no notes keeps the stored ones.
        if ( null !== $notes ) $data['review_notes'] = sanitize_textarea_field( $notes );
        if ( 'approved' === $status ) {
            $data['reviewer_user_id'] = get_current_user_id();
            $data['reviewed_at'] = current_time( 'mysql' );
            if ( $this->reviewed_via_column_ready() ) $data['reviewed_via'] = $this->is_person_request() ? 'person' : 'agent';
        }
        if ( $status === 'draft' ) {
            $data['published_at'] = null;
            if ( $this->reviewed_via_column_ready() ) $data['reviewed_via'] = null;
        }
        if ( $this->stored_values_differ( $data, $row ) ) $data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
        $ok = $wpdb->update( $wpdb->prefix . 'iarf_lms_localizations', $data, [ 'id' => (int) $row['id'] ] );
        if ( false === $ok ) { $wpdb->query( 'ROLLBACK' ); return new WP_Error( 'localization_transition_failed', 'Could not change localization state.', [ 'status' => 500 ] ); }
        $revision = $this->revision_store->advance_course_revision( $course_id, 'dirty' );
        if ( is_wp_error( $revision ) ) { $wpdb->query( 'ROLLBACK' ); return $revision; }
        $completion = $this->recalculate_completion( $course_id, $language );
        if ( is_wp_error( $completion ) ) { $wpdb->query( 'ROLLBACK' ); return $completion; }
        if ( false === $wpdb->query( 'COMMIT' ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'localization_transition_failed', 'Could not change localization state.', [ 'status' => 500 ] );
        }
        do_action( 'iarf_lms_course_revision_advanced', (int) $course_id, $revision );
        return [ 'status' => $status, 'content_revision' => $revision ];
    }

    /** A write that leaves every stored value as it is must not move updated_at. */
    private function stored_values_differ( array $data, array $row ): bool {
        foreach ( $data as $column => $value ) {
            if ( (string) ( $row[ $column ] ?? '' ) !== (string) ( $value ?? '' ) ) return true;
        }
        return false;
    }

    public function normalize_translation_batch_units( $units, $require_text ) {
        if ( ! is_array( $units ) || count( $units ) < 1 || count( $units ) > 100 ) {
            return new WP_Error( 'invalid_translation_batch', 'A translation batch must contain between 1 and 100 units.', [ 'status' => 400 ] );
        }
        $normalized = [];
        $seen = [];
        foreach ( array_values( $units ) as $index => $unit ) {
            if ( ! is_array( $unit ) ) {
                return new WP_Error( 'invalid_translation_unit', 'Every translation unit must be an object.', [ 'status' => 400, 'index' => $index ] );
            }
            $entity_type = sanitize_key( $unit['entity_type'] ?? '' );
            $entity_id = (int) ( $unit['entity_id'] ?? 0 );
            $source_hash = strtolower( trim( (string) ( $unit['source_hash'] ?? '' ) ) );
            if ( ! in_array( $entity_type, IARF_LMS_Localization_Contract::ENTITY_TYPES, true ) || $entity_id < 1 ) {
                return new WP_Error( 'invalid_translation_unit', 'Every unit requires a valid entity_type and positive entity_id.', [ 'status' => 400, 'index' => $index ] );
            }
            if ( ! preg_match( '/^[a-f0-9]{64}$/', $source_hash ) ) {
                return new WP_Error( 'localization_source_hash_required', 'Every translation unit requires its exact current 64-character source_hash.', [ 'status' => 428, 'index' => $index ] );
            }
            if ( $require_text && ! array_key_exists( 'title', $unit ) && ! array_key_exists( 'description', $unit ) ) {
                return new WP_Error( 'translation_text_required', 'Every draft unit must supply title and/or description.', [ 'status' => 400, 'index' => $index ] );
            }
            $key = $entity_type . ':' . $entity_id;
            if ( isset( $seen[$key] ) ) {
                return new WP_Error( 'duplicate_translation_unit', 'A translation batch cannot contain the same entity more than once.', [ 'status' => 400, 'index' => $index, 'entity_type' => $entity_type, 'entity_id' => $entity_id ] );
            }
            $seen[$key] = true;
            $clean = [
                'entity_type' => $entity_type,
                'entity_id' => $entity_id,
                'source_hash' => $source_hash,
            ];
            foreach ( [ 'title', 'description', 'review_notes' ] as $field ) {
                if ( ! array_key_exists( $field, $unit ) ) continue;
                if ( ! is_scalar( $unit[$field] ) && null !== $unit[$field] ) {
                    return new WP_Error( 'invalid_translation_unit', 'Translation text and notes must be strings.', [ 'status' => 400, 'index' => $index, 'field' => $field ] );
                }
                $clean[$field] = (string) $unit[$field];
            }
            $normalized[] = $clean;
        }
        return $normalized;
    }

    public function validate_entity( $course_id, $entity_type, $entity_id ) {
        global $wpdb;
        if ( ! in_array( $entity_type, IARF_LMS_Localization_Contract::ENTITY_TYPES, true ) ) return new WP_Error( 'invalid_localization_entity', 'Invalid entity_type.', [ 'status' => 400 ] );
        if ( $entity_type === 'course' ) $valid = $entity_id === (int) $course_id && (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id ) );
        elseif ( $entity_type === 'syllabus' ) $valid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_syllabus WHERE id = %d AND course_id = %d", $entity_id, $course_id ) );
        else $valid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_attachments WHERE id = %d AND course_id = %d", $entity_id, $course_id ) );
        return $valid ? true : new WP_Error( 'localization_entity_not_found', 'Entity does not belong to this course.', [ 'status' => 404 ] );
    }

    public function is_course_target_language( $course_id, $language ) {
        global $wpdb;
        if ( ! $language || 'und' === $language ) return false;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_course_languages WHERE course_id = %d AND language_code = %s",
            (int) $course_id,
            $language
        ) ) > 0;
    }

    public function recalculate_completion( $course_id, $language ) {
        global $wpdb;
        $source = $this->translation_source_reader->load_units( $course_id );
        if ( is_wp_error( $source ) ) return $source;

        $rows = [];
        foreach ( $this->get_localizations( $course_id, [ 'language' => $language ], true ) as $row ) {
            $rows[$row['entity_type'] . ':' . (int) $row['entity_id']] = $row;
        }

        $total = 0;
        $complete = 0;
        $published = 0;
        $approved = 0;
        $in_review = 0;
        foreach ( (array) $source['units'] as $unit ) {
            $source_has_title = IARF_LMS_Localization_Contract::localized_text_is_present( $unit['title'] ?? '' );
            $source_has_description = IARF_LMS_Localization_Contract::localized_text_is_present( $unit['description'] ?? '' );
            if ( ! $source_has_title && ! $source_has_description ) continue;
            $total++;

            $key = $unit['entity_type'] . ':' . (int) $unit['entity_id'];
            $row = $rows[$key] ?? null;
            if ( ! $row || ! empty( $row['is_stale'] ) || ! hash_equals( (string) $unit['source_hash'], (string) ( $row['source_hash'] ?? '' ) ) ) continue;
            if ( $source_has_title && ! IARF_LMS_Localization_Contract::localized_text_is_present( $row['title'] ?? '' ) ) continue;
            if ( $source_has_description && ! IARF_LMS_Localization_Contract::localized_text_is_present( $row['description'] ?? '' ) ) continue;

            $status = sanitize_key( $row['status'] ?? $row['workflow_status'] ?? 'draft' );
            if ( 'in_review' === $status ) {
                $in_review++;
                continue;
            }
            if ( 'approved' === $status ) {
                $approved++;
                $complete++;
                continue;
            }
            if ( 'published' === $status ) {
                $published++;
                $complete++;
            }
        }

        // Texts and section headings count the same way: empty sources are
        // skipped, stale rows never complete, and only `ready` completes.
        $structure_counts = $this->completion_structure_counts( (int) $course_id, $language );
        if ( is_wp_error( $structure_counts ) ) return $structure_counts;
        list( $structure_total, $structure_complete ) = $structure_counts;
        $total += $structure_total;
        $complete += $structure_complete;

        $percent = $total ? min( 100, (int) floor( $complete * 100 / $total ) ) : 0;
        if ( $in_review > 0 ) $workflow_status = 'in_review';
        elseif ( $approved > 0 ) $workflow_status = 'approved';
        elseif ( $published > 0 ) $workflow_status = 'published';
        else $workflow_status = 'draft';

        $updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}iarf_lms_course_languages SET updated_at = CASE WHEN completion_percent = %d AND workflow_status = %s THEN updated_at ELSE UTC_TIMESTAMP() END, completion_percent = %d, workflow_status = %s WHERE course_id = %d AND language_code = %s", $percent, $workflow_status, $percent, $workflow_status, $course_id, $language ) );
        if ( false === $updated ) {
            return new WP_Error( 'localization_completion_update_failed', 'Could not update localization completion.', [ 'status' => 500 ] );
        }
        return true;
    }

    /**
     * Recalculate the stored completion figure after a write outside the
     * localization workflow (a text or heading write, a page or section
     * change), for one language or for every target language of the course.
     * With course structure off there is nothing extra to count and the
     * localization writes alone maintain the figure, so this is a no-op.
     *
     * @param int       $course_id Course ID.
     * @param string|null $language Target language, or null for all targets.
     * @return bool|WP_Error
     */
    public static function recalculate_completion_for_course( $course_id, $language = null ) {
        if ( ! function_exists( 'get_option' ) || ! class_exists( 'IARF_LMS_Course_Structure_Gate' ) || ! IARF_LMS_Course_Structure_Gate::enabled( (int) $course_id ) ) {
            return true;
        }
        $workflow = new self(
            new IARF_LMS_Language_Registry(),
            new IARF_LMS_Translation_Source_Reader(),
            new IARF_LMS_Course_Revision_Store()
        );
        if ( null !== $language && '' !== $language ) {
            return $workflow->recalculate_completion( $course_id, $language );
        }
        global $wpdb;
        $wpdb->last_error = '';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT language_code FROM {$wpdb->prefix}iarf_lms_course_languages WHERE course_id = %d ORDER BY language_code ASC",
            (int) $course_id
        ), ARRAY_A );
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'localization_completion_read_failed', 'Could not read translation completion.', [ 'status' => 500 ] );
        }
        foreach ( $rows as $row ) {
            $code = IARF_LMS_Language_Registry::normalize_language( $row['language_code'] ?? '' );
            if ( ! $code || 'und' === $code ) continue;
            $result = $workflow->recalculate_completion( $course_id, $code );
            if ( is_wp_error( $result ) ) return $result;
        }
        return true;
    }

    /**
     * Texts (P5) and section headings (P7) for the one completion figure.
     *
     * Both families exist only with course structure switched on and their
     * tables migrated, so both probes fail closed to no rows.
     *
     * A failed read is an error, never a partial total: the caller keeps
     * the previously stored figure rather than storing a wrong one.
     *
     * @return array{0:int,1:int}|WP_Error Total countable units and completed units.
     */
    private function completion_structure_counts( $course_id, $language ) {
        global $wpdb;
        $total = 0;
        $complete = 0;
        if ( ! function_exists( 'get_option' ) || ! class_exists( 'IARF_LMS_Course_Structure_Gate' ) || ! IARF_LMS_Course_Structure_Gate::enabled( $course_id ) ) {
            return [ $total, $complete ];
        }

        if ( class_exists( 'IARF_LMS_Course_Structure_Schema' )
            && IARF_LMS_Course_Structure_Schema::pages_ready()
            && IARF_LMS_Course_Structure_Schema::translations_ready()
        ) {
            $wpdb->last_error = '';
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT p.title, p.body, p.body_hash, t.status AS translation_status, t.source_body_hash FROM {$wpdb->prefix}iarf_lms_pages p LEFT JOIN {$wpdb->prefix}iarf_lms_page_translations t ON t.course_id = p.course_id AND t.page_id = p.id AND t.language_code = %s WHERE p.course_id = %d ORDER BY p.id ASC",
                $language,
                $course_id
            ), ARRAY_A );
            if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
                return new WP_Error( 'localization_completion_read_failed', 'Could not read translation completion.', [ 'status' => 500 ] );
            }
            foreach ( (array) $rows as $row ) {
                $row = (array) $row;
                if ( ! IARF_LMS_Localization_Contract::localized_text_is_present( $row['title'] ?? '' )
                    && ! IARF_LMS_Localization_Contract::localized_text_is_present( $row['body'] ?? '' )
                ) continue;
                $total++;
                if ( 'ready' === ( $row['translation_status'] ?? '' ) && hash_equals( (string) ( $row['body_hash'] ?? '' ), (string) ( $row['source_body_hash'] ?? '' ) ) ) $complete++;
            }
        }

        if ( class_exists( 'IARF_LMS_Course_Structure_Schema' ) && IARF_LMS_Course_Structure_Schema::sections_ready() ) {
            $wpdb->last_error = '';
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT s.title, s.description, t.status AS translation_status FROM {$wpdb->prefix}iarf_lms_sections s LEFT JOIN {$wpdb->prefix}iarf_lms_section_translations t ON t.section_id = s.id AND t.language_code = %s WHERE s.course_id = %d ORDER BY s.id ASC",
                $language,
                $course_id
            ), ARRAY_A );
            if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
                return new WP_Error( 'localization_completion_read_failed', 'Could not read translation completion.', [ 'status' => 500 ] );
            }
            foreach ( (array) $rows as $row ) {
                $row = (array) $row;
                if ( ! IARF_LMS_Localization_Contract::localized_text_is_present( $row['title'] ?? '' )
                    && ! IARF_LMS_Localization_Contract::localized_text_is_present( $row['description'] ?? '' )
                ) continue;
                $total++;
                if ( 'ready' === ( $row['translation_status'] ?? '' ) ) $complete++;
            }
        }

        return [ $total, $complete ];
    }

    /** Whether this request arrived as a signed-in person's browser session. */
    private function is_person_request() {
        if ( function_exists( 'iarf_translation_review_ready_v1' ) && iarf_translation_review_ready_v1( 1, [ 'is_person_request' ] ) ) {
            return true === IARF_Translation_Review_V1::is_person_request();
        }
        return true;
    }

    /** Whether the reviewed_via column exists on this site yet. */
    private function reviewed_via_column_ready() {
        return class_exists( 'IARF_LMS_DB_Installer' )
            && IARF_LMS_DB_Installer::translation_access_column_ready( 'iarf_lms_localizations', 'reviewed_via' );
    }

    /**
     * How an approval came about, for one stored row. A stated reviewed_via
     * wins; a legacy NULL counts as a person's approval only when a reviewer
     * is set and provenance is manual, and as an agent's otherwise.
     */
    public static function reviewed_via_for_row( $row ) {
        if ( ! is_array( $row ) ) return null;
        $via = $row['reviewed_via'] ?? null;
        if ( 'person' === $via || 'agent' === $via ) return $via;
        $status = sanitize_key( (string) ( $row['status'] ?? $row['workflow_status'] ?? '' ) );
        if ( ! in_array( $status, [ 'approved', 'published' ], true ) ) return null;
        return (int) ( $row['reviewer_user_id'] ?? 0 ) > 0 && 'manual' === ( $row['provenance'] ?? '' ) ? 'person' : 'agent';
    }

    /** A 403 when the current user may not save this entity, or null. */
    private function save_denied( $course_id, $language, $entity_type, $entity_id ) {
        if ( ! class_exists( 'IARF_LMS_Translation_Access' ) ) return new WP_Error( 'translation_access_denied', 'You may not save this translation.', [ 'status' => 403 ] );
        $user_id = get_current_user_id();
        if ( IARF_LMS_Translation_Access::can_save_entity( $user_id, (int) $course_id, (string) $language, $entity_type, (int) $entity_id ) ) return null;
        return new WP_Error( 'translation_access_denied', 'You may not save this translation.', [ 'status' => 403 ] );
    }

    /** A 403 when the current user may not move this entity to $status, or null. */
    private function transition_denied( $course_id, $language, $status, $entity_type, $entity_id ) {
        if ( ! class_exists( 'IARF_LMS_Translation_Access' ) ) {
            $message = 'approved' === $status
                ? 'Only a course manager, the declared reviewer or a shared editor may approve this translation.'
                : 'You may not change this translation state.';
            return new WP_Error( 'translation_access_denied', $message, [ 'status' => 403 ] );
        }
        $user_id = get_current_user_id();
        $allowed = false;
        if ( 'approved' === $status ) {
            $allowed = IARF_LMS_Translation_Access::can_approve_entity( $user_id, (int) $course_id, (string) $language, $entity_type, (int) $entity_id );
        } elseif ( 'in_review' === $status ) {
            $allowed = IARF_LMS_Translation_Access::can_submit_entity( $user_id, (int) $course_id, (string) $language, $entity_type, (int) $entity_id );
        } elseif ( 'draft' === $status ) {
            // Sending back, or returning one's own draft: either side may.
            $allowed = IARF_LMS_Translation_Access::can_submit_entity( $user_id, (int) $course_id, (string) $language, $entity_type, (int) $entity_id )
                || IARF_LMS_Translation_Access::can_approve_entity( $user_id, (int) $course_id, (string) $language, $entity_type, (int) $entity_id );
        }
        if ( $allowed ) return null;
        $message = 'approved' === $status
            ? 'Only a course manager, the declared reviewer or a shared editor may approve this translation.'
            : 'You may not change this translation state.';
        return new WP_Error( 'translation_access_denied', $message, [ 'status' => 403 ] );
    }

    private function format_localization( $row ) {
        if ( ! $row ) return $row;
        foreach ( [ 'id', 'course_id', 'entity_id', 'revision', 'translator_user_id', 'reviewer_user_id' ] as $field ) $row[$field] = (int) $row[$field];
        $row['language'] = $row['language_code'];
        $row['status'] = $row['workflow_status'];
        $row['is_stale'] = (bool) $row['is_stale'];
        $row['reviewed_via'] = self::reviewed_via_for_row( $row );
        // reviewed_at is stored site-local (current_time('mysql')) while
        // published_at is UTC_TIMESTAMP(): convert only the former to GMT
        // at read, so existing rows come out right on non-UTC sites too.
        if ( ! empty( $row['reviewed_at'] ) && function_exists( 'get_gmt_from_date' ) ) {
            $row['reviewed_at'] = get_gmt_from_date( (string) $row['reviewed_at'] );
        }
        return $row;
    }
}
