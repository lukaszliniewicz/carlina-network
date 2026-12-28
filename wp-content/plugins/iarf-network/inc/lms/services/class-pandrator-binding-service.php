<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Bindings between course recordings and Pandrator translation projects
 * (TR-63a1, design section 1). Staff create everything in Pandrator and
 * then bind here; the Network never creates, renames or deletes anything
 * there. A binding keeps, per entity and timeline, the source subtitle
 * track and its hash, the main recording's default source, Pandrator's
 * project id for the branch session, the translation project with its
 * revision and source content hash, and per bound language the Network tag
 * and Pandrator's target language as a stored pair (never inferred), the
 * branch and its session, and the last import (filled from TR-63a3 on).
 */
final class IARF_LMS_Pandrator_Binding_Service {
    private $client;

    public function __construct( $client = null ) {
        $this->client = $client ?: ( class_exists( 'IARF_Pandrator_Client' ) ? IARF_Pandrator_Client::from_settings() : null );
    }

    /**
     * @param array $params course_id, entity_type, entity_id, timeline_group,
     *                      translation_project_id, branches [{language, branch_id}],
     *                      expected_revision
     * @return array|WP_Error The stored binding with its languages.
     */
    public function bind( array $params, $actor_user_id ) {
        $identity = $this->normalize_identity( $params );
        if ( is_wp_error( $identity ) ) return $identity;
        $branches = $this->normalize_branches( $params['branches'] ?? null );
        if ( is_wp_error( $branches ) ) return $branches;
        if ( ! preg_match( '/^[A-Za-z0-9-]{36}$/', $identity['translation_project_id'] ) ) {
            return new WP_Error( 'pandrator_binding_invalid', 'A translation project id is required to bind.', [ 'status' => 400, 'field' => 'translation_project_id' ] );
        }
        if ( ! $this->is_staff( $identity['course_id'], (int) $actor_user_id ) ) {
            return new WP_Error( 'forbidden', 'Only administrators may bind a Pandrator translation project.', [ 'status' => 403 ] );
        }
        $settings = class_exists( 'IARF_Pandrator_Settings' ) ? IARF_Pandrator_Settings::get() : [];
        if ( empty( $settings['enabled'] ) ) {
            return new WP_Error( 'pandrator_connection_disabled', 'The Pandrator connection is disabled.', [ 'status' => 409 ] );
        }
        if ( '' === (string) ( $settings['origin'] ?? '' ) || ! $this->client || empty( $this->client->secrets_status()['pandrator_token'] ) ) {
            return new WP_Error( 'pandrator_not_configured', 'The Pandrator connection is not configured.', [ 'status' => 409 ] );
        }
        // A rebind must not strand or reset queued corrections (fix 6).
        $store = $this->subtitle_store();
        $bound_rows = null !== $store ? $store::bound_languages() : [];
        $existing_binding_id = null;
        foreach ( $bound_rows as $bound_row ) {
            if ( (int) $bound_row['course_id'] === $identity['course_id'] && (string) $bound_row['entity_type'] === $identity['entity_type'] && (int) $bound_row['entity_id'] === $identity['entity_id'] && (string) $bound_row['timeline_group'] === $identity['timeline_group'] ) { $existing_binding_id = (int) $bound_row['binding_id']; break; }
        }
        $entries_error = $this->entries_waiting_error( $existing_binding_id, array_map( static fn( $b ) => $b['language'], $branches ), array_map( static fn( $b ) => $b['branch_id'], $branches ) );
        if ( null !== $entries_error ) return $entries_error;
        $import_error = $this->import_running_error( $existing_binding_id, array_map( static fn( $b ) => $b['language'], $branches ), array_map( static fn( $b ) => $b['branch_id'], $branches ) );
        if ( null !== $import_error ) return $import_error;
        $course = $this->course_row( $identity['course_id'] );
        if ( is_wp_error( $course ) ) return $course;
        if ( $identity['expected_revision'] !== (int) $course['content_revision'] ) {
            return new WP_Error( 'course_revision_conflict', 'The course changed since it was read; read it again before binding.', [ 'status' => 409, 'current_revision' => (int) $course['content_revision'] ] );
        }
        foreach ( $branches as $branch ) {
            if ( ! $this->language_offered( $identity['course_id'], $branch['language'] ) ) {
                return new WP_Error( 'pandrator_language_not_offered', 'The course does not offer language ' . $branch['language'] . '.', [ 'status' => 422, 'language' => $branch['language'] ] );
            }
        }
        $source_track = $this->resolve_source_track( $identity, (string) $course['source_language'] );
        if ( is_wp_error( $source_track ) ) return $source_track;
        $main_source = $this->resolve_main_source( $identity );

        $project = $this->client->get_translation_project( $identity['translation_project_id'] );
        if ( is_wp_error( $project ) ) return $project;
        $project_branches = [];
        foreach ( (array) ( $project['branches'] ?? [] ) as $row ) {
            if ( is_array( $row ) && '' !== (string) ( $row['id'] ?? '' ) ) $project_branches[ (string) $row['id'] ] = $row;
        }
        $languages = [];
        $pandrator_project_id = '';
        foreach ( $branches as $branch ) {
            $row = $project_branches[ $branch['branch_id'] ] ?? null;
            if ( null === $row ) {
                return new WP_Error( 'pandrator_branch_unknown', 'That branch is not in the translation project.', [ 'status' => 422, 'branch_id' => $branch['branch_id'] ] );
            }
            if ( ! empty( $row['trashed_at'] ) ) {
                return new WP_Error( 'pandrator_branch_trashed', 'That branch has been trashed in Pandrator.', [ 'status' => 409, 'branch_id' => $branch['branch_id'] ] );
            }
            if ( '' === (string) ( $row['target_language'] ?? '' ) ) {
                return new WP_Error( 'pandrator_branch_unknown', 'That branch has no target language in Pandrator.', [ 'status' => 422, 'branch_id' => $branch['branch_id'] ] );
            }
            $languages[] = [
                'language' => $branch['language'],
                'pandrator_target_language' => (string) $row['target_language'],
                'branch_id' => $branch['branch_id'],
                'branch_session_id' => (string) ( $row['session_id'] ?? '' ),
            ];
        }
        $media_edit_id = (string) ( $project['source_media_edit_revision_id'] ?? '' );
        if ( '' !== $media_edit_id ) {
            // Every media-edit project is refused: its cue times refer to
            // the edited render, and the edit content hash is the hash of
            // the edit plan's JSON, not of the render's bytes, so no hash
            // comparison can show the course main recording is that render.
            return new WP_Error(
                'pandrator_media_edit',
                'This translation project carries a media edit, so its cue times refer to the edited render and it cannot be bound.',
                [ 'status' => 409, 'source_media_edit_revision_id' => $media_edit_id ]
            );
        }
        foreach ( $languages as $language ) {
            $session = $this->client->get_session( $language['branch_session_id'] );
            if ( is_wp_error( $session ) ) return $session;
            if ( (string) ( $session['id'] ?? '' ) !== $language['branch_session_id'] ) {
                return new WP_Error( 'pandrator_branch_session_mismatch', 'Pandrator answered a different session for this branch.', [ 'status' => 422, 'branch_id' => $language['branch_id'] ] );
            }
            if ( ! empty( $session['trashed_at'] ) ) {
                return new WP_Error( 'pandrator_branch_trashed', 'That branch session has been trashed in Pandrator.', [ 'status' => 409, 'branch_id' => $language['branch_id'] ] );
            }
            if ( '' === $pandrator_project_id ) $pandrator_project_id = (string) ( $session['project_id'] ?? '' );
        }

        $existing = $this->find_binding( $identity );
        if ( is_wp_error( $existing ) ) return $existing;
        if ( null !== $existing && (string) $existing['translation_project_id'] !== $identity['translation_project_id'] ) {
            return new WP_Error( 'pandrator_binding_exists', 'This recording is already bound to another translation project. Unbind it first.', [ 'status' => 409 ] );
        }
        // A branch may be bound only once, anywhere. Pre-check the unique
        // branch key here so a branch bound elsewhere (or as another
        // language of this binding) answers 409, not a store failure.
        foreach ( $languages as $language ) {
            $bound_rows = $this->branch_rows( $language['branch_id'] );
            if ( is_wp_error( $bound_rows ) ) return $bound_rows;
            foreach ( $bound_rows as $bound_row ) {
                $unchanged = null !== $existing
                    && (int) ( $bound_row['binding_id'] ?? 0 ) === (int) $existing['id']
                    && (string) ( $bound_row['language_code'] ?? '' ) === $language['language'];
                if ( ! $unchanged ) {
                    return new WP_Error(
                        'pandrator_branch_bound',
                        'That Pandrator branch is already bound.',
                        [ 'status' => 409, 'branch_id' => $language['branch_id'], 'bound_language' => (string) ( $bound_row['language_code'] ?? '' ) ]
                    );
                }
            }
        }

        global $wpdb;
        $now = gmdate( 'Y-m-d H:i:s' );
        $binding_id = null !== $existing ? (int) $existing['id'] : 0;
        $wpdb->query( 'START TRANSACTION' );
        $data = [
            'course_id' => $identity['course_id'],
            'entity_type' => $identity['entity_type'],
            'entity_id' => $identity['entity_id'],
            'timeline_group' => $identity['timeline_group'],
            'source_track_id' => (int) $source_track['track_id'],
            'source_hash' => (string) $source_track['source_hash'],
            'main_track_id' => (int) ( $main_source['track_id'] ?? 0 ),
            'main_source_id' => (int) ( $main_source['source_id'] ?? 0 ),
            'main_library_version_id' => (int) ( $main_source['library_version_id'] ?? 0 ),
            'main_source_hash' => (string) ( $main_source['source_hash'] ?? '' ),
            'pandrator_project_id' => $pandrator_project_id,
            'translation_project_id' => $identity['translation_project_id'],
            'translation_project_revision' => (int) ( $project['revision'] ?? 0 ),
            'source_content_hash' => (string) ( $project['source_content_hash'] ?? '' ),
            'bound_by' => (int) $actor_user_id,
            'updated_at' => $now,
        ];
        $current_languages = [];
        if ( null !== $existing ) {
            $current_rows = $this->language_rows( $binding_id );
            if ( is_wp_error( $current_rows ) ) { $this->rollback(); return $current_rows; }
            foreach ( $current_rows as $current ) {
                $current_languages[ (string) ( $current['language_code'] ?? '' ) ] = $current;
            }
            $updated = $wpdb->update( $wpdb->prefix . 'iarf_lms_pandrator_bindings', $data, [ 'id' => $binding_id ] );
            if ( false === $updated || ! empty( $wpdb->last_error ) ) {
                $this->rollback();
                return new WP_Error( 'pandrator_binding_store_failed', 'The binding could not be stored.', [ 'status' => 500 ] );
            }
        } else {
            $data['created_at'] = $now;
            $inserted = $wpdb->insert( $wpdb->prefix . 'iarf_lms_pandrator_bindings', $data );
            $binding_id = (int) ( $wpdb->insert_id ?? 0 );
            if ( false === $inserted || $binding_id < 1 || ! empty( $wpdb->last_error ) ) {
                $this->rollback();
                return new WP_Error( 'pandrator_binding_store_failed', 'The binding could not be stored.', [ 'status' => 500 ] );
            }
        }
        // Per-language upsert: an unchanged branch keeps its row (and its
        // last import), a changed branch replaces that row, a new language
        // is inserted, and languages not sent stay bound.
        $fresh_languages = [];
        foreach ( $languages as $language ) {
            $current = $current_languages[ $language['language'] ] ?? null;
            if ( null !== $current && (string) ( $current['branch_id'] ?? '' ) === $language['branch_id'] ) {
                continue;
            }
            if ( null !== $current ) {
                $updated_language = $wpdb->update(
                    $wpdb->prefix . 'iarf_lms_pandrator_binding_languages',
                    [
                        'pandrator_target_language' => $language['pandrator_target_language'],
                        'branch_id' => $language['branch_id'],
                        'branch_session_id' => $language['branch_session_id'],
                        'last_import_json' => null,
                        'updated_at' => $now,
                    ],
                    [ 'binding_id' => $binding_id, 'language_code' => $language['language'] ]
                );
                if ( false === $updated_language || ! empty( $wpdb->last_error ) ) {
                    $this->rollback();
                    return new WP_Error( 'pandrator_binding_store_failed', 'A bound language could not be stored.', [ 'status' => 500 ] );
                }
                $fresh_languages[] = $language;
                continue;
            }
            $inserted = $wpdb->insert( $wpdb->prefix . 'iarf_lms_pandrator_binding_languages', [
                'binding_id' => $binding_id,
                'language_code' => $language['language'],
                'pandrator_target_language' => $language['pandrator_target_language'],
                'branch_id' => $language['branch_id'],
                'branch_session_id' => $language['branch_session_id'],
                'last_import_json' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ] );
            if ( false === $inserted || ! empty( $wpdb->last_error ) ) {
                $this->rollback();
                return new WP_Error( 'pandrator_binding_store_failed', 'A bound language could not be stored.', [ 'status' => 500 ] );
            }
            $fresh_languages[] = $language;
        }
        // TR-63a3 fix 4: a freshly bound (or rebranched) language records
        // the target track's current hash as its first-import baseline
        // (import_id null), so a later Network change to that track holds
        // the first import instead of being overwritten by it.
        foreach ( $fresh_languages as $language ) {
            $baseline = $this->target_baseline( $identity, $language['language'] );
            $updated_baseline = $wpdb->update(
                $wpdb->prefix . 'iarf_lms_pandrator_binding_languages',
                [ 'last_import_json' => wp_json_encode( $baseline ), 'updated_at' => $now ],
                [ 'binding_id' => $binding_id, 'language_code' => $language['language'] ]
            );
            if ( false === $updated_baseline || ! empty( $wpdb->last_error ) ) {
                $this->rollback();
                return new WP_Error( 'pandrator_binding_store_failed', 'A bound language baseline could not be stored.', [ 'status' => 500 ] );
            }
        }
        if ( false === $wpdb->query( 'COMMIT' ) || ! empty( $wpdb->last_error ) ) {
            $this->rollback();
            return new WP_Error( 'pandrator_binding_store_failed', 'The binding could not be stored.', [ 'status' => 500 ] );
        }
        $stored = $this->find_binding( $identity );
        if ( is_wp_error( $stored ) ) return $stored;
        return null !== $stored ? $this->present_binding( $stored ) : new WP_Error( 'pandrator_binding_not_found', 'The binding was stored but could not be read back.', [ 'status' => 500 ] );
    }

    /**
     * @param array $params course_id, entity_type, entity_id, timeline_group,
     *                      language (optional), expected_revision
     * @return array|WP_Error
     */
    public function unbind( array $params, $actor_user_id ) {
        $identity = $this->normalize_identity( $params );
        if ( is_wp_error( $identity ) ) return $identity;
        $language = isset( $params['language'] ) && null !== $params['language'] && '' !== (string) $params['language']
            ? $this->normalize_language( $params['language'] ) : null;
        if ( null !== $language && ( '' === $language || 'und' === $language ) ) {
            return new WP_Error( 'pandrator_binding_invalid', 'A language to unbind must be named.', [ 'status' => 400 ] );
        }
        if ( ! $this->is_staff( $identity['course_id'], (int) $actor_user_id ) ) {
            return new WP_Error( 'forbidden', 'Only administrators may unbind a Pandrator translation project.', [ 'status' => 403 ] );
        }
        // Queued corrections must land or be taken back before unbinding (fix 6).
        $store = $this->subtitle_store();
        if ( null !== $store ) {
            $binding_id = null;
            $languages = [];
            $branch_ids = [];
            foreach ( $store::bound_languages() as $bound_row ) {
                if ( (int) $bound_row['course_id'] !== $identity['course_id'] || (string) $bound_row['entity_type'] !== $identity['entity_type'] || (int) $bound_row['entity_id'] !== $identity['entity_id'] || (string) $bound_row['timeline_group'] !== $identity['timeline_group'] ) continue;
                $binding_id = (int) $bound_row['binding_id'];
                if ( null === $language || (string) $bound_row['language_code'] === $language ) {
                    $languages[] = (string) $bound_row['language_code'];
                    $branch_ids[] = (string) $bound_row['branch_id'];
                }
            }
            $entries_error = $this->entries_waiting_error( $binding_id, $languages, $branch_ids );
            if ( null !== $entries_error ) return $entries_error;
            $import_error = $this->import_running_error( $binding_id, $languages, $branch_ids );
            if ( null !== $import_error ) return $import_error;
        }
        $course = $this->course_row( $identity['course_id'] );
        if ( is_wp_error( $course ) ) return $course;
        if ( $identity['expected_revision'] !== (int) $course['content_revision'] ) {
            return new WP_Error( 'course_revision_conflict', 'The course changed since it was read; read it again before unbinding.', [ 'status' => 409, 'current_revision' => (int) $course['content_revision'] ] );
        }
        $existing = $this->find_binding( $identity );
        if ( is_wp_error( $existing ) ) return $existing;
        if ( null === $existing ) {
            return new WP_Error( 'pandrator_binding_not_found', 'This recording is not bound to Pandrator.', [ 'status' => 404 ] );
        }
        global $wpdb;
        $binding_id = (int) $existing['id'];
        if ( null !== $language ) {
            $rows = $this->language_rows( $binding_id, $language );
            if ( is_wp_error( $rows ) ) return $rows;
            if ( [] === $rows ) {
                return new WP_Error( 'pandrator_binding_language_not_found', 'That language is not bound for this recording.', [ 'status' => 404, 'language' => $language ] );
            }
            $wpdb->query( 'START TRANSACTION' );
            if ( false === $wpdb->delete( $wpdb->prefix . 'iarf_lms_pandrator_binding_languages', [ 'binding_id' => $binding_id, 'language_code' => $language ] ) || ! empty( $wpdb->last_error ) ) {
                $this->rollback();
                return new WP_Error( 'pandrator_binding_store_failed', 'The language could not be unbound.', [ 'status' => 500 ] );
            }
            $remaining = $this->language_rows( $binding_id );
            if ( is_wp_error( $remaining ) ) { $this->rollback(); return $remaining; }
            if ( [] === $remaining ) {
                if ( false === $wpdb->delete( $wpdb->prefix . 'iarf_lms_pandrator_bindings', [ 'id' => $binding_id ] ) || ! empty( $wpdb->last_error ) ) {
                    $this->rollback();
                    return new WP_Error( 'pandrator_binding_store_failed', 'The binding could not be removed.', [ 'status' => 500 ] );
                }
                $remaining_binding = null;
            } else {
                $remaining_binding = $this->present_binding( $existing );
            }
            if ( false === $wpdb->query( 'COMMIT' ) || ! empty( $wpdb->last_error ) ) {
                $this->rollback();
                return new WP_Error( 'pandrator_binding_store_failed', 'The language could not be unbound.', [ 'status' => 500 ] );
            }
            return [ 'removed_language' => $language, 'binding' => $remaining_binding ];
        }
        $wpdb->query( 'START TRANSACTION' );
        if ( false === $wpdb->delete( $wpdb->prefix . 'iarf_lms_pandrator_binding_languages', [ 'binding_id' => $binding_id ] )
            || false === $wpdb->delete( $wpdb->prefix . 'iarf_lms_pandrator_bindings', [ 'id' => $binding_id ] )
            || ! empty( $wpdb->last_error ) ) {
            $this->rollback();
            return new WP_Error( 'pandrator_binding_store_failed', 'The binding could not be removed.', [ 'status' => 500 ] );
        }
        if ( false === $wpdb->query( 'COMMIT' ) || ! empty( $wpdb->last_error ) ) {
            $this->rollback();
            return new WP_Error( 'pandrator_binding_store_failed', 'The binding could not be removed.', [ 'status' => 500 ] );
        }
        return [ 'removed_language' => null, 'binding' => null ];
    }

    /** Every binding with its languages, for status answers. */
    public function list_bindings() {
        global $wpdb;
        $this->clear_db_error();
        $rows = $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_pandrator_bindings ORDER BY course_id, entity_type, entity_id, timeline_group",
            ARRAY_A
        );
        if ( $this->has_db_error() ) {
            return new WP_Error( 'pandrator_bindings_schema_unavailable', 'The Pandrator binding tables are unavailable.', [ 'status' => 503 ] );
        }
        $bindings = [];
        foreach ( (array) $rows as $row ) {
            if ( is_array( $row ) ) $bindings[] = $this->present_binding( $row );
        }
        return $bindings;
    }

    /** The subtitle store class name, loading it when available. */
    private function subtitle_store() {
        if ( ! class_exists( 'IARF_Pandrator_Subtitle_Store', false ) ) {
            $store = dirname( __FILE__, 3 ) . '/localization/class-pandrator-subtitle-store.php';
            if ( is_file( $store ) ) require_once $store;
        }
        return class_exists( 'IARF_Pandrator_Subtitle_Store', false ) ? 'IARF_Pandrator_Subtitle_Store' : null;
    }

    /** 409 while an import of the named languages or branches is running (TR-63a3 fix 3). */
    private function import_running_error( $binding_id, array $languages, array $branch_ids ) {
        $store = $this->subtitle_store();
        if ( null === $store || ! $store::imports_ready() ) return null;
        $primaries = [];
        foreach ( $languages as $language ) {
            $primary = $store::primary( (string) $language );
            if ( '' !== $primary ) $primaries[ $primary ] = true;
        }
        foreach ( $store::import_entries( [ 'running' ] ) as $entry ) {
            $language_matches = isset( $primaries[ $store::primary( (string) ( $entry['language_code'] ?? '' ) ) ] );
            $branch_matches = in_array( (string) ( $entry['branch_id'] ?? '' ), $branch_ids, true );
            if ( ( null !== $binding_id && (int) ( $entry['binding_id'] ?? 0 ) === (int) $binding_id && $language_matches ) || $branch_matches ) {
                return new WP_Error( 'pandrator_import_running', 'A subtitle import for this language is running now. Wait for it to finish, then bind or unbind.', [ 'status' => 409 ] );
            }
        }
        return null;
    }

    /** 409 while the named binding languages still have entries waiting or sending (fix 6). */
    private function entries_waiting_error( $binding_id, array $languages, array $branch_ids ) {
        $store = $this->subtitle_store();
        if ( null === $store || ! $store::ready() ) return null;
        $primaries = [];
        foreach ( $languages as $language ) {
            $primary = $store::primary( (string) $language );
            if ( '' !== $primary ) $primaries[ $primary ] = true;
        }
        foreach ( $store::outbox_entries( [ 'waiting', 'sending' ] ) as $entry ) {
            $language_matches = isset( $primaries[ $store::primary( (string) ( $entry['language_code'] ?? '' ) ) ] );
            if ( ! $language_matches ) continue;
            if ( ( null !== $binding_id && (int) ( $entry['binding_id'] ?? 0 ) === (int) $binding_id ) || in_array( (string) ( $entry['branch_id'] ?? '' ), $branch_ids, true ) ) {
                return new WP_Error( 'pandrator_entries_waiting', 'Corrections are still waiting to be applied for this language. Retry, wait, or take them back first.', [ 'status' => 409 ] );
            }
        }
        return null;
    }

    /**
     * N3's pandrator_status answer: the connection, whether each secret is
     * set (never a value), last contact and failure, and the bindings.
     * Staff-only is enforced by the route permission callback.
     */
    public function status() {
        $settings = class_exists( 'IARF_Pandrator_Settings' ) ? IARF_Pandrator_Settings::get() : [];
        $state = class_exists( 'IARF_Pandrator_Settings' ) ? IARF_Pandrator_Settings::connection_state() : [ 'last_contact' => null, 'last_failure' => null ];
        $secrets = $this->client ? $this->client->secrets_status() : [];
        $bindings = $this->list_bindings();
        if ( is_wp_error( $bindings ) ) return $bindings;
        return [
            'enabled' => ! empty( $settings['enabled'] ),
            'origin' => (string) ( $settings['origin'] ?? '' ),
            'configured' => ! empty( $settings['enabled'] ) && '' !== (string) ( $settings['origin'] ?? '' ) && ! empty( $secrets['pandrator_token'] ),
            'secrets' => [
                'pandrator_token' => [ 'configured' => ! empty( $secrets['pandrator_token'] ) ],
                'pandrator_access_client_id' => [ 'configured' => ! empty( $secrets['pandrator_access_client_id'] ) ],
                'pandrator_access_client_secret' => [ 'configured' => ! empty( $secrets['pandrator_access_client_secret'] ) ],
            ],
            'last_contact' => $state['last_contact'] ?? null,
            'last_failure' => $state['last_failure'] ?? null,
            'notify_user_ids' => array_values( (array) ( $settings['notify_user_ids'] ?? [] ) ),
            'account_map' => (object) ( $settings['account_map'] ?? [] ),
            'bindings' => $bindings,
            'waiting_entries' => $this->waiting_entries(),
            'waiting_imports' => $this->waiting_imports(),
            'held_imports' => $this->held_imports(),
        ];
    }

    /** The outbox entries still waiting to be applied, for status and retry answers. */
    private function waiting_entries() {
        if ( ! class_exists( 'IARF_Pandrator_Subtitle_Store', false ) ) {
            $store = dirname( __FILE__, 3 ) . '/localization/class-pandrator-subtitle-store.php';
            if ( is_file( $store ) ) require_once $store;
        }
        if ( ! class_exists( 'IARF_Pandrator_Subtitle_Store', false ) || ! IARF_Pandrator_Subtitle_Store::ready() ) return [];
        $out = [];
        foreach ( IARF_Pandrator_Subtitle_Store::outbox_entries( [ 'waiting', 'sending' ] ) as $entry ) {
            $out[] = [
                'id' => (int) ( $entry['id'] ?? 0 ),
                'item_ref' => (string) ( $entry['item_ref'] ?? '' ),
                'language_code' => (string) ( $entry['language_code'] ?? '' ),
                'branch_id' => (string) ( $entry['branch_id'] ?? '' ),
                'intent' => (string) ( $entry['intent'] ?? '' ),
                'state' => (string) ( $entry['state'] ?? '' ),
                'attempts' => (int) ( $entry['attempts'] ?? 0 ),
                'next_attempt_at' => isset( $entry['next_attempt_at'] ) && '' !== (string) $entry['next_attempt_at'] ? IARF_Pandrator_Subtitle_Store::iso( (string) $entry['next_attempt_at'] ) : null,
                'last_error_code' => (string) ( $entry['last_error_code'] ?? '' ),
                'created_at' => IARF_Pandrator_Subtitle_Store::iso( (string) ( $entry['created_at'] ?? '' ) ),
            ];
        }
        return $out;
    }

    /**
     * N3's pandrator_retry: send waiting entries at once. With an entry id,
     * that entry (and any earlier entry blocking its branch) goes first in
     * the same round; without one, every waiting entry's schedule is
     * cleared and a round runs. Staff only.
     *
     * @param int|null $entry_id
     * @return array|WP_Error
     */
    public function retry( $entry_id, $actor_user_id ) {
        if ( ! $this->is_staff( 0, (int) $actor_user_id ) ) {
            return new WP_Error( 'forbidden', 'Only administrators may retry the Pandrator outbox.', [ 'status' => 403 ] );
        }
        if ( ! class_exists( 'IARF_Pandrator_Subtitle_Store', false ) ) {
            $store = dirname( __FILE__, 3 ) . '/localization/class-pandrator-subtitle-store.php';
            if ( is_file( $store ) ) require_once $store;
        }
        if ( ! class_exists( 'IARF_Pandrator_Subtitle_Store', false ) || ! IARF_Pandrator_Subtitle_Store::ready() ) {
            return new WP_Error( 'pandrator_outbox_unavailable', 'The Pandrator outbox is unavailable.', [ 'status' => 503 ] );
        }
        $entry_id = null === $entry_id || '' === $entry_id ? null : (int) $entry_id;
        if ( null !== $entry_id && $entry_id < 1 ) {
            return new WP_Error( 'pandrator_entry_invalid', 'entry_id must name a waiting outbox entry.', [ 'status' => 400, 'field' => 'entry_id' ] );
        }
        if ( null !== $entry_id ) {
            $entry = IARF_Pandrator_Subtitle_Store::outbox_entry( $entry_id );
            if ( null === $entry ) {
                return new WP_Error( 'pandrator_entry_not_found', 'That outbox entry does not exist.', [ 'status' => 404 ] );
            }
            if ( 'sending' === (string) ( $entry['state'] ?? '' ) ) {
                return new WP_Error( 'pandrator_entry_sending', 'That entry is being sent now.', [ 'status' => 409 ] );
            }
            if ( 'waiting' !== (string) ( $entry['state'] ?? '' ) ) {
                return new WP_Error( 'pandrator_entry_not_waiting', 'That entry is not waiting to be sent.', [ 'status' => 409 ] );
            }
            foreach ( IARF_Pandrator_Subtitle_Store::outbox_entries( [ 'waiting' ] ) as $candidate ) {
                if ( (int) $candidate['id'] === $entry_id || ( (string) ( $candidate['branch_id'] ?? '' ) === (string) ( $entry['branch_id'] ?? '' ) && (int) $candidate['id'] < $entry_id ) ) {
                    IARF_Pandrator_Subtitle_Store::outbox_clear_schedule( (int) $candidate['id'] );
                }
            }
        } else {
            foreach ( IARF_Pandrator_Subtitle_Store::outbox_entries( [ 'waiting' ] ) as $candidate ) {
                IARF_Pandrator_Subtitle_Store::outbox_clear_schedule( (int) $candidate['id'] );
            }
        }
        if ( ! class_exists( 'IARF_Pandrator_Subtitle_Outbox', false ) ) {
            $outbox = dirname( __FILE__, 3 ) . '/localization/class-pandrator-subtitle-outbox.php';
            if ( is_file( $outbox ) ) require_once $outbox;
        }
        if ( ! class_exists( 'IARF_Pandrator_Subtitle_Outbox', false ) ) {
            return new WP_Error( 'pandrator_outbox_unavailable', 'The Pandrator outbox is unavailable.', [ 'status' => 503 ] );
        }
        $round = IARF_Pandrator_Subtitle_Outbox::process_round( $this->client, true );
        if ( ! empty( $round['busy'] ) ) {
            return new WP_Error( 'pandrator_busy', 'The Pandrator outbox is being sent already; try again in a moment.', [ 'status' => 409 ] );
        }
        return [
            'processed' => (int) ( $round['processed'] ?? 0 ),
            'calls' => (int) ( $round['calls'] ?? 0 ),
            'outcomes' => $round['outcomes'] ?? [],
            'waiting_entries' => $this->waiting_entries(),
        ];
    }

    /**
     * N3's fetch_pandrator_outputs (TR-63a3): import a head made in
     * Pandrator on request (the subtitle import, queued for the job with
     * the same checks as an application's), and list dub outputs through
     * S7 without importing them. Administrators only, as binding is.
     *
     * @param array $params course_id, entity_type, entity_id, timeline_group,
     *                      language, include ["subtitle", "dub"], artifact_id?
     * @return array|WP_Error
     */
    public function fetch_pandrator_outputs( array $params, $actor_user_id ) {
        $course_id = absint( $params['course_id'] ?? 0 );
        $entity_type = sanitize_key( (string) ( $params['entity_type'] ?? '' ) );
        $entity_id = absint( $params['entity_id'] ?? 0 );
        $timeline_group = sanitize_key( (string) ( $params['timeline_group'] ?? '' ) );
        if ( $course_id < 1 || ! in_array( $entity_type, [ 'course', 'syllabus', 'attachment' ], true ) || $entity_id < 1 || '' === $timeline_group || strlen( $timeline_group ) > 64 ) {
            return new WP_Error( 'pandrator_binding_invalid', 'A course, entity and timeline are required to fetch Pandrator outputs.', [ 'status' => 400 ] );
        }
        $language = $this->normalize_language( $params['language'] ?? '' );
        if ( '' === $language || 'und' === $language ) {
            return new WP_Error( 'pandrator_binding_invalid', 'A language to fetch is required.', [ 'status' => 400, 'field' => 'language' ] );
        }
        $include_raw = $params['include'] ?? null;
        if ( ! is_array( $include_raw ) || [] === $include_raw ) {
            return new WP_Error( 'pandrator_fetch_invalid', 'include must name subtitle, dub, or both.', [ 'status' => 400, 'field' => 'include' ] );
        }
        $include = [];
        foreach ( $include_raw as $kind ) {
            $kind = sanitize_key( (string) $kind );
            if ( ! in_array( $kind, [ 'subtitle', 'dub' ], true ) ) {
                return new WP_Error( 'pandrator_fetch_invalid', 'include may name only subtitle and dub.', [ 'status' => 400, 'field' => 'include' ] );
            }
            if ( ! in_array( $kind, $include, true ) ) $include[] = $kind;
        }
        $artifact_id = isset( $params['artifact_id'] ) && null !== $params['artifact_id'] && '' !== trim( (string) $params['artifact_id'] )
            ? trim( (string) $params['artifact_id'] ) : null;
        if ( null !== $artifact_id && ! preg_match( '/^[A-Za-z0-9-]{36}$/', $artifact_id ) ) {
            return new WP_Error( 'pandrator_fetch_invalid', 'artifact_id must be a Pandrator artifact id.', [ 'status' => 400, 'field' => 'artifact_id' ] );
        }
        if ( ! $this->is_staff( $course_id, (int) $actor_user_id ) ) {
            return new WP_Error( 'forbidden', 'Only administrators may fetch Pandrator outputs.', [ 'status' => 403 ] );
        }
        $identity = [
            'course_id' => $course_id,
            'entity_type' => $entity_type,
            'entity_id' => $entity_id,
            'timeline_group' => $timeline_group,
        ];
        $existing = $this->find_binding( $identity );
        if ( is_wp_error( $existing ) ) return $existing;
        if ( null === $existing ) {
            return new WP_Error( 'pandrator_binding_not_found', 'This recording is not bound to Pandrator.', [ 'status' => 404 ] );
        }
        $language_rows = $this->language_rows( (int) $existing['id'] );
        if ( is_wp_error( $language_rows ) ) return $language_rows;
        $language_row = null;
        foreach ( $language_rows as $row ) {
            if ( (string) ( $row['language_code'] ?? '' ) === $language ) { $language_row = $row; break; }
        }
        if ( null === $language_row ) {
            return new WP_Error( 'pandrator_binding_language_not_found', 'That language is not bound for this recording.', [ 'status' => 404, 'language' => $language ] );
        }

        $dub_outputs = [];
        if ( in_array( 'dub', $include, true ) ) {
            if ( ! $this->client ) {
                return new WP_Error( 'pandrator_not_configured', 'The Pandrator connection is not configured.', [ 'status' => 409 ] );
            }
            foreach ( [ 'dub_audio', 'dub_video' ] as $kind ) {
                $outputs = $this->client->get_branch_outputs( (string) $language_row['branch_id'], $kind, 'long' );
                if ( is_wp_error( $outputs ) ) return $outputs;
                foreach ( (array) ( $outputs['items'] ?? [] ) as $item ) $dub_outputs[] = $item;
            }
        }

        $subtitle_import = null;
        $subtitle_outcome = null;
        if ( in_array( 'subtitle', $include, true ) ) {
            $store = $this->subtitle_store();
            if ( null === $store || ! $store::imports_ready() ) {
                return new WP_Error( 'pandrator_import_unavailable', 'The Pandrator import queue is unavailable.', [ 'status' => 503 ] );
            }
            $expected_head = $artifact_id;
            $expected_revision = null;
            if ( null === $expected_head ) {
                if ( ! $this->client ) {
                    return new WP_Error( 'pandrator_not_configured', 'The Pandrator connection is not configured.', [ 'status' => 409 ] );
                }
                $project = $this->client->get_translation_project( (string) $existing['translation_project_id'], 'long' );
                if ( is_wp_error( $project ) ) return $project;
                foreach ( (array) ( $project['branches'] ?? [] ) as $branch ) {
                    if ( is_array( $branch ) && (string) ( $branch['id'] ?? '' ) === (string) $language_row['branch_id'] ) {
                        $selected = is_array( $branch['selected_translation'] ?? null ) ? $branch['selected_translation'] : null;
                        $expected_head = null !== $selected ? (string) ( $selected['artifact_id'] ?? '' ) : '';
                        $expected_revision = null !== $selected && isset( $selected['revision'] ) ? (int) $selected['revision'] : null;
                        break;
                    }
                }
                if ( '' === (string) $expected_head ) {
                    return new WP_Error( 'pandrator_no_head', 'This branch has no selected translation in Pandrator to import.', [ 'status' => 409 ] );
                }
            }
            $bound = array_merge( $existing, [
                'binding_id' => (int) $existing['id'],
                'language_code' => (string) $language_row['language_code'],
                'branch_id' => (string) $language_row['branch_id'],
                'branch_session_id' => (string) $language_row['branch_session_id'],
                'pandrator_target_language' => (string) $language_row['pandrator_target_language'],
                'binding_source_hash' => (string) $existing['source_hash'],
                'last_import_json' => $language_row['last_import_json'] ?? null,
            ] );
            $item = $store::ensure_item( $bound );
            $before = $store::import_by_binding_head( (int) $existing['id'], (string) $language_row['language_code'], (string) $language_row['branch_id'], (string) $expected_head );
            $row = $store::queue_import( [
                'binding_id' => (int) $existing['id'],
                'item_id' => null !== $item ? (int) $item['id'] : null,
                'language_code' => (string) $language_row['language_code'],
                'branch_id' => (string) $language_row['branch_id'],
                'translation_project_id' => (string) $existing['translation_project_id'],
                'expected_head_artifact_id' => (string) $expected_head,
                'expected_head_revision' => $expected_revision,
                'origin' => 'fetch',
                'outbox_entry_id' => null,
                'actor_user_id' => (int) $actor_user_id,
            ] );
            if ( null === $row ) {
                return new WP_Error( 'pandrator_import_unavailable', 'The Pandrator import could not be queued.', [ 'status' => 503 ] );
            }
            if ( in_array( (string) ( $row['state'] ?? '' ), [ 'held', 'failed' ], true ) ) {
                $row = $store::import_requeue( (int) $row['id'] ) ?? $row;
            }
            $subtitle_outcome = self::fetch_outcome( $before );
            if ( ! class_exists( 'IARF_Pandrator_Subtitle_Outbox', false ) ) {
                $outbox = dirname( __FILE__, 3 ) . '/localization/class-pandrator-subtitle-outbox.php';
                if ( is_file( $outbox ) ) require_once $outbox;
            }
            if ( class_exists( 'IARF_Pandrator_Subtitle_Outbox', false ) ) {
                IARF_Pandrator_Subtitle_Outbox::schedule_next( 0 );
            }
            if ( ! class_exists( 'IARF_Pandrator_Subtitle_Import_Service', false ) ) {
                $import_service = dirname( __FILE__, 3 ) . '/localization/class-pandrator-subtitle-import-service.php';
                if ( is_file( $import_service ) ) require_once $import_service;
            }
            $subtitle_import = class_exists( 'IARF_Pandrator_Subtitle_Import_Service', false )
                ? IARF_Pandrator_Subtitle_Import_Service::present_import( is_array( $row ) ? $row : [] )
                : null;
        }

        return [
            'course_id' => $course_id,
            'entity_type' => $entity_type,
            'entity_id' => $entity_id,
            'timeline_group' => $timeline_group,
            'language' => $language,
            'include' => $include,
            'subtitle_import' => $subtitle_import,
            'subtitle_import_outcome' => $subtitle_outcome,
            'dub_outputs' => $dub_outputs,
        ];
    }

    /**
     * What a staff fetch did with its head, from the import row that head had before the fetch.
     * A landed or superseded head is answered, not queued again: a second import would change nothing.
     */
    private static function fetch_outcome( ?array $before ): string {
        if ( null === $before ) return 'queued';
        $state = (string) ( $before['state'] ?? '' );
        if ( in_array( $state, [ 'held', 'failed' ], true ) ) return 'requeued';
        if ( 'done' === $state ) return 'already_imported';
        if ( 'superseded' === $state ) return 'superseded';
        return 'pending';
    }

    /** Imports still waiting to land, for status answers. */
    private function waiting_imports() {
        return $this->import_status_list( [ 'waiting', 'running' ] );
    }

    /** Held and failed imports with their codes and reasons, for status answers. */
    private function held_imports() {
        return $this->import_status_list( [ 'held', 'failed' ] );
    }

    private function import_status_list( array $states ) {
        $store = $this->subtitle_store();
        if ( null === $store || ! $store::imports_ready() ) return [];
        if ( ! class_exists( 'IARF_Pandrator_Subtitle_Import_Service', false ) ) {
            $import_service = dirname( __FILE__, 3 ) . '/localization/class-pandrator-subtitle-import-service.php';
            if ( is_file( $import_service ) ) require_once $import_service;
        }
        $out = [];
        foreach ( $store::import_entries( $states ) as $entry ) {
            $out[] = class_exists( 'IARF_Pandrator_Subtitle_Import_Service', false )
                ? IARF_Pandrator_Subtitle_Import_Service::present_import( $entry ) + [
                    'attempts' => (int) ( $entry['attempts'] ?? 0 ),
                    'next_attempt_at' => isset( $entry['next_attempt_at'] ) && '' !== (string) $entry['next_attempt_at'] ? $store::iso( (string) $entry['next_attempt_at'] ) : null,
                    'created_at' => $store::iso( (string) ( $entry['created_at'] ?? '' ) ),
                ]
                : [ 'id' => (int) ( $entry['id'] ?? 0 ), 'state' => (string) ( $entry['state'] ?? '' ) ];
        }
        return $out;
    }

    /** @return array|WP_Error */
    private function normalize_identity( array $params ) {
        $course_id = absint( $params['course_id'] ?? 0 );
        $entity_type = sanitize_key( (string) ( $params['entity_type'] ?? '' ) );
        $entity_id = absint( $params['entity_id'] ?? 0 );
        $timeline_group = sanitize_key( (string) ( $params['timeline_group'] ?? '' ) );
        $expected = $params['expected_revision'] ?? null;
        if ( $course_id < 1 || ! in_array( $entity_type, [ 'course', 'syllabus', 'attachment' ], true ) || $entity_id < 1 || '' === $timeline_group || strlen( $timeline_group ) > 64 ) {
            return new WP_Error( 'pandrator_binding_invalid', 'A course, entity and timeline are required to bind.', [ 'status' => 400 ] );
        }
        if ( ! is_int( $expected ) && ! ( is_string( $expected ) && ctype_digit( $expected ) ) || (int) $expected < 1 ) {
            return new WP_Error( 'pandrator_binding_invalid', 'expected_revision is required.', [ 'status' => 400 ] );
        }
        return [
            'course_id' => $course_id,
            'entity_type' => $entity_type,
            'entity_id' => $entity_id,
            'timeline_group' => $timeline_group,
            'translation_project_id' => isset( $params['translation_project_id'] ) ? trim( (string) $params['translation_project_id'] ) : '',
            'expected_revision' => (int) $expected,
        ];
    }

    /** @return array|WP_Error */
    private function normalize_branches( $branches ) {
        if ( ! is_array( $branches ) || [] === $branches ) {
            return new WP_Error( 'pandrator_binding_invalid', 'At least one branch is required to bind.', [ 'status' => 400, 'field' => 'branches' ] );
        }
        $clean = [];
        $seen_languages = [];
        $seen_branches = [];
        foreach ( $branches as $branch ) {
            if ( ! is_array( $branch ) ) {
                return new WP_Error( 'pandrator_binding_invalid', 'Each branch needs a language and a branch_id.', [ 'status' => 400, 'field' => 'branches' ] );
            }
            $language = $this->normalize_language( $branch['language'] ?? '' );
            $branch_id = trim( (string) ( $branch['branch_id'] ?? '' ) );
            if ( '' === $language || 'und' === $language || ! preg_match( '/^[A-Za-z0-9-]{2,35}$/', $language ) ) {
                return new WP_Error( 'pandrator_binding_invalid', 'Each branch needs a valid language tag.', [ 'status' => 400, 'field' => 'branches' ] );
            }
            if ( ! preg_match( '/^[A-Za-z0-9-]{36}$/', $branch_id ) ) {
                return new WP_Error( 'pandrator_binding_invalid', 'Each branch needs its Pandrator branch id.', [ 'status' => 400, 'field' => 'branches' ] );
            }
            if ( isset( $seen_languages[ $language ] ) || isset( $seen_branches[ $branch_id ] ) ) {
                return new WP_Error( 'pandrator_binding_invalid', 'Each language and branch may be bound once.', [ 'status' => 400, 'field' => 'branches' ] );
            }
            $seen_languages[ $language ] = true;
            $seen_branches[ $branch_id ] = true;
            $clean[] = [ 'language' => $language, 'branch_id' => $branch_id ];
        }
        return $clean;
    }

    /**
     * Binding decides which Pandrator branch the Network's single token
     * writes to and imports from, so it is administrator-only: a course
     * manager who is not an administrator is refused like anyone else.
     */
    private function is_staff( $course_id, $actor_user_id ) {
        unset( $course_id );
        if ( $actor_user_id < 1 ) return false;
        return function_exists( 'user_can' ) && user_can( $actor_user_id, 'manage_options' );
    }

    private function normalize_language( $language ) {
        if ( class_exists( 'IARF_LMS_Localization_Service' ) && method_exists( 'IARF_LMS_Localization_Service', 'normalize_language' ) ) {
            return (string) IARF_LMS_Localization_Service::normalize_language( $language );
        }
        return strtolower( str_replace( '_', '-', trim( (string) $language ) ) );
    }

    /** @return array|WP_Error */
    private function course_row( $course_id ) {
        global $wpdb;
        $this->clear_db_error();
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id,source_language,content_revision FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d",
            (int) $course_id
        ), ARRAY_A );
        if ( $this->has_db_error() ) return new WP_Error( 'pandrator_bindings_schema_unavailable', 'The course tables are unavailable.', [ 'status' => 503 ] );
        if ( ! $row ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return $row;
    }

    private function language_offered( $course_id, $language ) {
        global $wpdb;
        $this->clear_db_error();
        $count = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_course_languages cl
             INNER JOIN {$wpdb->prefix}iarf_content_languages registry ON registry.language_code=cl.language_code AND registry.enabled=1
             WHERE cl.course_id=%d AND cl.language_code=%s",
            (int) $course_id, $language
        ) );
        return ! $this->has_db_error() && (int) $count > 0;
    }

    /**
     * The canonical source subtitle for the binding, using the subtitle
     * workspace's own filters. More than one matching track is ambiguous:
     * binding must not guess which source the translation belongs to.
     *
     * @return array|WP_Error
     */
    private function resolve_source_track( array $identity, $source_language ) {
        global $wpdb;
        $this->clear_db_error();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT t.id AS track_id,s.id AS source_id,s.library_version_id,v.source_hash
             FROM {$wpdb->prefix}iarf_lms_media_tracks t
             INNER JOIN {$wpdb->prefix}iarf_lms_media_sources s ON s.track_id=t.id AND s.is_default=1
             INNER JOIN {$wpdb->prefix}free_library_item_versions v ON v.id=s.library_version_id
             WHERE t.course_id=%d AND t.entity_type=%s AND t.entity_id=%d
               AND t.role='subtitle' AND t.language_code=%s AND t.timeline_group=%s
               AND t.readiness_status='ready' AND s.readiness_status='ready'
               AND v.version_role='subtitle' AND v.language_code=%s AND v.timeline_group=%s
               AND v.readiness_status='ready' AND v.source_type='local_file'
               AND v.provider_managed=1 AND v.playback_compatible=1
             ORDER BY t.id DESC LIMIT 2",
            $identity['course_id'], $identity['entity_type'], $identity['entity_id'], $source_language, $identity['timeline_group'], $source_language, $identity['timeline_group']
        ), ARRAY_A );
        if ( $this->has_db_error() ) return new WP_Error( 'pandrator_bindings_schema_unavailable', 'The media tables are unavailable.', [ 'status' => 503 ] );
        $rows = is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : [];
        if ( count( $rows ) > 1 ) {
            return new WP_Error(
                'pandrator_source_subtitle_ambiguous',
                'More than one canonical source subtitle matches this entity and timeline; bind only when exactly one does.',
                [ 'status' => 409, 'track_ids' => array_map( static function( $row ) { return (int) $row['track_id']; }, $rows ) ]
            );
        }
        $row = $rows[0] ?? null;
        $hash = $row ? strtolower( (string) ( $row['source_hash'] ?? '' ) ) : '';
        if ( ! $row || ! preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
            return new WP_Error( 'pandrator_source_subtitle_required', 'A ready canonical source subtitle is required for this entity and timeline before binding.', [ 'status' => 409 ] );
        }
        return [
            'track_id' => (int) $row['track_id'],
            'source_id' => (int) $row['source_id'],
            'library_version_id' => (int) $row['library_version_id'],
            'source_hash' => $hash,
        ];
    }

    /**
     * The bind-time baseline for one language: the target track's current
     * selected hash, or a null baseline when it has no ready track yet.
     *
     * @return array{import_id:null,library_hash:string|null,baseline:true,library_version_id?:int}
     */
    private function target_baseline( array $identity, $language ) {
        global $wpdb;
        $this->clear_db_error();
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT t.id AS track_id,s.id AS source_id,s.library_version_id,v.source_hash AS version_hash,s.source_hash AS projected_hash
             FROM {$wpdb->prefix}iarf_lms_media_tracks t
             INNER JOIN {$wpdb->prefix}iarf_lms_media_sources s ON s.track_id=t.id AND s.is_default=1
             INNER JOIN {$wpdb->prefix}free_library_item_versions v ON v.id=s.library_version_id
             WHERE t.course_id=%d AND t.entity_type=%s AND t.entity_id=%d
               AND t.role='subtitle' AND t.language_code=%s AND t.timeline_group=%s
               AND t.readiness_status='ready' AND s.readiness_status='ready'
               AND v.version_role='subtitle' AND v.language_code=%s AND v.timeline_group=%s
               AND v.readiness_status='ready' AND v.source_type='local_file'
             ORDER BY t.id DESC LIMIT 1",
            $identity['course_id'], $identity['entity_type'], $identity['entity_id'], $language, $identity['timeline_group'], $language, $identity['timeline_group']
        ), ARRAY_A );
        if ( $this->has_db_error() || ! is_array( $row ) ) {
            return [ 'import_id' => null, 'library_hash' => null, 'baseline' => true ];
        }
        $hash = strtolower( (string) ( $row['version_hash'] ?? ( $row['source_hash'] ?? ( $row['projected_hash'] ?? '' ) ) ) );
        if ( ! preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
            return [ 'import_id' => null, 'library_hash' => null, 'baseline' => true ];
        }
        return [ 'import_id' => null, 'library_hash' => $hash, 'library_version_id' => (int) ( $row['library_version_id'] ?? 0 ), 'baseline' => true ];
    }

    /**
     * The main recording's default source for one timeline, or zeroes
     * when there is none. The one shared query bind and the subtitle
     * import both use to tell whether the recording was replaced
     * (TR-63a3 fix 8).
     *
     * @return array{track_id:int,source_id:int,library_version_id:int,hash:string}
     */
    public static function main_source_for( $course_id, $entity_type, $entity_id, $timeline_group ) {
        global $wpdb;
        $wpdb->last_error = '';
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT t.id AS track_id,s.id AS source_id,s.library_version_id,COALESCE(NULLIF(v.source_hash,''),s.source_hash) AS source_hash
             FROM {$wpdb->prefix}iarf_lms_media_tracks t
             INNER JOIN {$wpdb->prefix}iarf_lms_media_sources s ON s.track_id=t.id AND s.is_default=1
             LEFT JOIN {$wpdb->prefix}free_library_item_versions v ON v.id=s.library_version_id
             WHERE t.course_id=%d AND t.entity_type=%s AND t.entity_id=%d
               AND t.role='main' AND t.timeline_group=%s
             ORDER BY t.is_default DESC,t.id DESC LIMIT 1",
            (int) $course_id, (string) $entity_type, (int) $entity_id, (string) $timeline_group
        ), ARRAY_A );
        if ( '' !== (string) ( $wpdb->last_error ?? '' ) || ! is_array( $row ) ) {
            return [ 'track_id' => 0, 'source_id' => 0, 'library_version_id' => 0, 'hash' => '' ];
        }
        return [
            'track_id' => (int) ( $row['track_id'] ?? 0 ),
            'source_id' => (int) ( $row['source_id'] ?? 0 ),
            'library_version_id' => (int) ( $row['library_version_id'] ?? 0 ),
            'hash' => strtolower( (string) ( $row['source_hash'] ?? '' ) ),
        ];
    }

    /** The main recording's default source, or zeroes when there is none. */
    private function resolve_main_source( array $identity ) {
        $main = self::main_source_for( $identity['course_id'], $identity['entity_type'], $identity['entity_id'], $identity['timeline_group'] );
        return [
            'track_id' => $main['track_id'],
            'source_id' => $main['source_id'],
            'library_version_id' => $main['library_version_id'],
            'source_hash' => $main['hash'],
        ];
    }

    /** @return array|null|WP_Error */
    private function find_binding( array $identity ) {
        global $wpdb;
        $this->clear_db_error();
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_pandrator_bindings
             WHERE course_id=%d AND entity_type=%s AND entity_id=%d AND timeline_group=%s LIMIT 1",
            $identity['course_id'], $identity['entity_type'], $identity['entity_id'], $identity['timeline_group']
        ), ARRAY_A );
        if ( $this->has_db_error() ) {
            return new WP_Error( 'pandrator_bindings_schema_unavailable', 'The Pandrator binding tables are unavailable.', [ 'status' => 503 ] );
        }
        return $row ? (array) $row : null;
    }

    /** @return array|WP_Error */
    private function language_rows( $binding_id, $language = null ) {
        global $wpdb;
        $this->clear_db_error();
        if ( null !== $language ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_lms_pandrator_binding_languages WHERE binding_id=%d AND language_code=%s",
                (int) $binding_id, $language
            ), ARRAY_A );
        } else {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_lms_pandrator_binding_languages WHERE binding_id=%d ORDER BY language_code",
                (int) $binding_id
            ), ARRAY_A );
        }
        if ( $this->has_db_error() ) {
            return new WP_Error( 'pandrator_bindings_schema_unavailable', 'The Pandrator binding tables are unavailable.', [ 'status' => 503 ] );
        }
        $clean = [];
        foreach ( (array) $rows as $row ) { if ( is_array( $row ) ) $clean[] = $row; }
        return $clean;
    }

    /** @return array|WP_Error Language rows carrying one branch id, anywhere. */
    private function branch_rows( $branch_id ) {
        global $wpdb;
        $this->clear_db_error();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_pandrator_binding_languages WHERE branch_id=%s",
            (string) $branch_id
        ), ARRAY_A );
        if ( $this->has_db_error() ) {
            return new WP_Error( 'pandrator_bindings_schema_unavailable', 'The Pandrator binding tables are unavailable.', [ 'status' => 503 ] );
        }
        $clean = [];
        foreach ( (array) $rows as $row ) { if ( is_array( $row ) ) $clean[] = $row; }
        return $clean;
    }

    private function present_binding( array $row ) {
        $languages = [];
        $rows = isset( $row['id'] ) ? $this->language_rows( (int) $row['id'] ) : [];
        if ( ! is_wp_error( $rows ) ) {
            foreach ( $rows as $language ) {
                $last_import = null;
                if ( isset( $language['last_import_json'] ) && is_string( $language['last_import_json'] ) && '' !== $language['last_import_json'] ) {
                    $decoded = json_decode( $language['last_import_json'], true );
                    $last_import = is_array( $decoded ) ? $decoded : null;
                }
                $languages[] = [
                    'language' => (string) ( $language['language_code'] ?? '' ),
                    'pandrator_target_language' => (string) ( $language['pandrator_target_language'] ?? '' ),
                    'branch_id' => (string) ( $language['branch_id'] ?? '' ),
                    'branch_session_id' => (string) ( $language['branch_session_id'] ?? '' ),
                    'last_import' => $last_import,
                ];
            }
        }
        return [
            'id' => (int) ( $row['id'] ?? 0 ),
            'course_id' => (int) ( $row['course_id'] ?? 0 ),
            'entity_type' => (string) ( $row['entity_type'] ?? '' ),
            'entity_id' => (int) ( $row['entity_id'] ?? 0 ),
            'timeline_group' => (string) ( $row['timeline_group'] ?? '' ),
            'source_track_id' => (int) ( $row['source_track_id'] ?? 0 ),
            'source_hash' => (string) ( $row['source_hash'] ?? '' ),
            'main_track_id' => (int) ( $row['main_track_id'] ?? 0 ),
            'main_source_id' => (int) ( $row['main_source_id'] ?? 0 ),
            'main_library_version_id' => (int) ( $row['main_library_version_id'] ?? 0 ),
            'main_source_hash' => (string) ( $row['main_source_hash'] ?? '' ),
            'pandrator_project_id' => (string) ( $row['pandrator_project_id'] ?? '' ),
            'translation_project_id' => (string) ( $row['translation_project_id'] ?? '' ),
            'translation_project_revision' => (int) ( $row['translation_project_revision'] ?? 0 ),
            'source_content_hash' => (string) ( $row['source_content_hash'] ?? '' ),
            'languages' => $languages,
        ];
    }

    private function rollback() {
        global $wpdb;
        $wpdb->query( 'ROLLBACK' );
    }

    private function clear_db_error() {
        global $wpdb;
        if ( isset( $wpdb->last_error ) ) $wpdb->last_error = '';
    }

    private function has_db_error() {
        global $wpdb;
        return ! empty( $wpdb->last_error );
    }
}
