<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Read and save subtitle cue drafts without changing canonical media.
 *
 * The source cue sequence is always derived from the ready, canonical LMS
 * subtitle track. Drafts are keyed by course/entity/language/timeline and
 * carry the source hash that was current when the writer saved them.
 */
final class IARF_LMS_Subtitle_Workspace_Service {
    private const MAX_BYTES = 2097152;
    private const MAX_CUES = 10000;
    private const MAX_CUE_TEXT_BYTES = 65536;
    private const MAX_TOTAL_TEXT_BYTES = 2097152;

    /** Inspect one canonical Library subtitle without requiring a source track. */
    public function snapshot_version( array $version, $expected_hash = '' ) {
        $hash = strtolower( (string) ( $version['source_hash'] ?? '' ) );
        if ( ! preg_match( '/^[a-f0-9]{64}$/', $hash ) || ( '' !== $expected_hash && ! hash_equals( strtolower( (string) $expected_hash ), $hash ) ) ) {
            return new WP_Error( 'subtitle_source_hash_conflict', 'The canonical subtitle hash differs from the selected source.', [ 'status' => 409 ] );
        }
        $cues = $this->read_version_cues( $version );
        if ( is_wp_error( $cues ) ) return $cues;
        return [
            'source_hash' => $hash,
            'cue_count' => count( $cues ),
            'timing_hash' => $this->timing_hash( $cues ),
            'first_start' => $cues ? $cues[0]['start_ms'] / 1000 : null,
            'last_end' => $cues ? $cues[count( $cues ) - 1]['end_ms'] / 1000 : null,
            'boundaries' => array_map( static function ( $cue ) { return [ (int) $cue['start_ms'], (int) $cue['end_ms'] ]; }, $cues ),
        ];
    }

    /** Resolve an omitted timeline only after checking this actor's language grant. */
    public function resolve_timeline( $course_id, $entity_type, $entity_id, $language, $timeline_group, $target_language, $actor_user_id ) {
        if ( null !== $timeline_group && '' !== (string) $timeline_group ) return $timeline_group;
        $identity = $this->normalize_identity( $course_id, $entity_type, $entity_id, $language, 'original', $target_language );
        if ( is_wp_error( $identity ) ) return $identity;
        $authorization = $this->authorize_actor( $identity, (int) $actor_user_id, 'read' );
        if ( is_wp_error( $authorization ) ) return $authorization;
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT DISTINCT t.id AS track_id,t.timeline_group FROM {$wpdb->prefix}iarf_lms_media_tracks t
             INNER JOIN {$wpdb->prefix}iarf_lms_media_sources s ON s.track_id=t.id AND s.is_default=1 AND s.readiness_status='ready'
             INNER JOIN {$wpdb->prefix}free_library_item_versions v ON v.id=s.library_version_id AND v.readiness_status='ready'
             WHERE t.course_id=%d AND t.entity_type=%s AND t.entity_id=%d AND t.role='subtitle'
               AND t.language_code=(SELECT source_language FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d)
               AND t.readiness_status='ready' AND v.version_role='subtitle' AND v.source_type='local_file'
               AND v.provider_managed=1 AND v.playback_compatible=1 AND v.timeline_group=t.timeline_group
             ORDER BY t.timeline_group,t.id",
            $identity['course_id'], $identity['entity_type'], $identity['entity_id'], $identity['course_id']
        ), ARRAY_A );
        if ( ! empty( $wpdb->last_error ) ) return new WP_Error( 'subtitle_workspace_schema_unavailable', 'Subtitle timelines are unavailable.', [ 'status' => 503 ] );
        $candidates = array_map( static function ( $row ) { return [ 'timeline_group' => (string) $row['timeline_group'], 'track_id' => (int) $row['track_id'] ]; }, (array) $rows );
        if ( 1 === count( $candidates ) ) return $candidates[0]['timeline_group'];
        return new WP_Error( $candidates ? 'subtitle_timeline_required' : 'canonical_source_subtitle_required',
            $candidates ? 'Choose a subtitle timeline for this entity.' : 'No ready canonical source subtitle is available for this entity.',
            [ 'status' => 409, 'available_timelines' => $candidates, 'course_id' => $identity['course_id'], 'entity_type' => $identity['entity_type'], 'entity_id' => $identity['entity_id'] ] );
    }

    /** Compact read projection; full remains the REST default for the editor. */
    public function project_workspace( array $workspace, $mode = 'full', $offset = 0, $limit = 50 ) {
        if ( 'full' === $mode ) return $workspace;
        foreach ( [ 'source_cues', 'target_cues', 'draft_cues' ] as $key ) {
            if ( 'cues' === $mode ) {
                $count = (int) ( $workspace[str_replace( '_cues', '_cue_count', $key )] ?? 0 );
                $workspace[$key] = is_array( $workspace[$key] ?? null ) ? array_slice( $workspace[$key], $offset, $limit ) : null;
                $workspace[$key . '_page'] = [ 'offset' => $offset, 'limit' => $limit, 'total' => $count, 'has_more' => $offset + $limit < $count ];
            } else {
                unset( $workspace[$key] );
            }
        }
        $workspace['response_mode'] = $mode;
        return $workspace;
    }

    /**
     * The Pandrator binding of this target track, when the language is
     * bound (TR-63a3): its review item ref, so a bound track reads as
     * read-only here with a pointer to the item. Null when unbound (the
     * common case) or when the binding tables are absent.
     *
     * @return array{ref:string,source_track_id:int,branch_id:string}|null
     */
    public function pandrator_bound_track( array $identity ) {
        if ( ! empty( $identity['source_mode'] ) ) return null;
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) return null;
        $this->clear_db_error();
        $bindings = $wpdb->prefix . 'iarf_lms_pandrator_bindings';
        $languages = $wpdb->prefix . 'iarf_lms_pandrator_binding_languages';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT b.source_track_id AS source_track_id, l.branch_id AS branch_id, l.language_code AS language_code FROM {$bindings} b INNER JOIN {$languages} l ON l.binding_id=b.id WHERE b.course_id=%d AND b.entity_type=%s AND b.entity_id=%d AND b.timeline_group=%s",
            $identity['course_id'], $identity['entity_type'], $identity['entity_id'], $identity['timeline_group']
        ), ARRAY_A );
        if ( ! is_array( $rows ) || $this->has_db_error() ) return null;
        // The full normalised tag must match: a bound pt-br does not make
        // an unbound pt-pt read-only (TR-63a3 fix 8).
        $normalised = static function ( $tag ) {
            return strtolower( str_replace( '_', '-', trim( (string) $tag ) ) );
        };
        $wanted = $normalised( $identity['language'] );
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) ) continue;
            if ( $normalised( $row['language_code'] ?? '' ) !== $wanted ) continue;
            $source_track_id = (int) ( $row['source_track_id'] ?? 0 );
            if ( $source_track_id < 1 ) continue;
            $ref = 'subtitle.' . $source_track_id;
            return [
                'ref' => $ref,
                'source_track_id' => $source_track_id,
                'branch_id' => (string) ( $row['branch_id'] ?? '' ),
                // Where the review item is, when the site has a desk for it; empty otherwise, and no link is shown.
                'review_url' => function_exists( 'iarf_network_site_link' ) ? iarf_network_site_link( 'iarf_pandrator_review_url', '', $identity['language'], $ref ) : '',
            ];
        }
        return null;
    }

    /** @return array|WP_Error */
    public function get_workspace( $course_id, $entity_type, $entity_id, $language, $timeline_group = 'original', $target_language = '', $actor_user_id = 0 ) {
        $actor_user_id = (int) ( $actor_user_id ?: get_current_user_id() );
        $identity = $this->normalize_identity( $course_id, $entity_type, $entity_id, $language, $timeline_group, $target_language );
        if ( is_wp_error( $identity ) ) return $identity;

        $authorization = $this->authorize_actor( $identity, $actor_user_id, 'read' );
        if ( is_wp_error( $authorization ) ) return $authorization;
        $course = $this->course_row( $identity['course_id'], false );
        if ( is_wp_error( $course ) ) return $course;
        $entity = $this->validate_entity( $identity );
        if ( is_wp_error( $entity ) ) return $entity;
        $source = $this->resolve_source( $identity, false );
        if ( is_wp_error( $source ) ) return $source;
        $source_cues = $this->read_version_cues( $source );
        if ( is_wp_error( $source_cues ) ) return $source_cues;

        $target = null;
        $target_cues = null;
        $target_hash = '';
        $target_binding = 'none';
        if ( ! $identity['source_mode'] ) {
            $target = $this->resolve_target( $identity, $source['source_hash'], false );
            if ( is_wp_error( $target ) ) return $target;
            if ( $target ) {
                // A differing target segmentation is preserved, never blanked:
                // translators keep their independent timing and map the source
                // reference by timestamp overlap. An unreadable target fails
                // closed instead of presenting an empty editable translation.
                $target_cues = $this->read_version_cues( $target );
                if ( is_wp_error( $target_cues ) ) return $target_cues;
                $target_hash = (string) $target['source_hash'];
                $target_binding = 'current';
            } else {
                // The source_hash binding hides a target older than the
                // current source (e.g. DE bound to the previous EN revision).
                // Surface it readably as a stale binding instead of blanking.
                $unbound = $this->resolve_target( $identity, $source['source_hash'], false, false );
                if ( is_wp_error( $unbound ) ) return $unbound;
                if ( $unbound ) {
                    $target = $unbound;
                    $target_cues = $this->read_version_cues( $target );
                    if ( is_wp_error( $target_cues ) ) return $target_cues;
                    $target_hash = (string) $target['source_hash'];
                    $target_binding = 'stale';
                }
            }
        }

        $draft = $this->load_draft( $identity, false );
        if ( is_wp_error( $draft ) ) return $draft;
        $seed_basis = $identity['source_mode'] ? 'source' : ( null !== $target_cues ? 'target' : 'source' );
        $seed_cues = $identity['source_mode']
            ? $source_cues
            : ( null !== $target_cues ? $target_cues : $this->blank_cues( $source_cues ) );
        $draft_row = $draft ?: [
            'source_hash' => $source['source_hash'],
            'revision' => 0,
            'cues' => $seed_cues,
            'basis' => $seed_basis,
            'timing_hash' => $this->timing_hash( $seed_cues ),
            'target_hash' => $target_hash,
        ];
        return $this->response( $identity, $course, $source, $source_cues, $target, $draft_row, $authorization, [
            'target_cues' => $target_cues,
            'target_hash' => $target_hash,
            'target_binding' => $target_binding,
            'pandrator_bound' => $this->pandrator_bound_track( $identity ),
        ] );
    }

    /** @return array|WP_Error */
    public function save_workspace( $course_id, $entity_type, $entity_id, $language, $timeline_group, $target_language, $expected_revision, $expected_source_hash, $cues, $actor_user_id = 0, $expected_timing_hash = '', $expected_target_hash = '' ) {
        $actor_user_id = (int) ( $actor_user_id ?: get_current_user_id() );
        $identity = $this->normalize_identity( $course_id, $entity_type, $entity_id, $language, $timeline_group, $target_language );
        if ( is_wp_error( $identity ) ) return $identity;
        if ( ( is_string( $expected_revision ) && ! ctype_digit( $expected_revision ) ) || ( ! is_int( $expected_revision ) && ! is_string( $expected_revision ) ) ) {
            return new WP_Error( 'subtitle_draft_revision_required', 'expected_draft_revision must be zero or greater.', [ 'status' => 400 ] );
        }
        $expected_revision = (int) $expected_revision;
        $expected_source_hash = strtolower( trim( (string) $expected_source_hash ) );
        if ( $expected_revision < 0 ) return new WP_Error( 'subtitle_draft_revision_required', 'expected_draft_revision must be zero or greater.', [ 'status' => 400 ] );
        if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected_source_hash ) ) {
            return new WP_Error( 'subtitle_draft_source_hash_required', 'expected_source_hash must be a SHA-256 hash.', [ 'status' => 400 ] );
        }
        if ( ! is_array( $cues ) ) return new WP_Error( 'subtitle_draft_cues_required', 'cues must be an array.', [ 'status' => 400 ] );
        $expected_timing_hash = strtolower( trim( (string) $expected_timing_hash ) );
        $expected_target_hash = strtolower( trim( (string) $expected_target_hash ) );
        foreach ( [ 'timing' => $expected_timing_hash, 'target' => $expected_target_hash ] as $kind => $hash ) {
            if ( '' !== $hash && ! preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
                return new WP_Error( 'subtitle_draft_timing_hash_required', 'expected_' . $kind . '_hash must be a SHA-256 hash.', [ 'status' => 400 ] );
            }
        }

        global $wpdb;
        $this->clear_db_error();
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'subtitle_draft_transaction_failed', 'The subtitle draft could not be saved.', [ 'status' => 500 ] );
        }
        if ( $this->has_db_error() ) {
            $this->rollback();
            return $this->db_error( 'subtitle_draft_transaction_failed', 'The subtitle draft could not be saved.' );
        }

        // This is deliberately the first row lock in the write transaction.
        $course = $this->course_row( $identity['course_id'], true );
        if ( is_wp_error( $course ) ) { $this->rollback(); return $course; }
        $authorization = $this->authorize_actor( $identity, $actor_user_id, 'save' );
        if ( is_wp_error( $authorization ) ) { $this->rollback(); return $authorization; }
        // A bound target track refuses saves for everyone (TR-63a3);
        // unbinding lifts the refusal.
        $pandrator_bound = $this->pandrator_bound_track( $identity );
        if ( null !== $pandrator_bound ) {
            $this->rollback();
            return new WP_Error( 'pandrator_bound_track', 'These subtitles are reviewed in Pandrator and cannot be edited here.', [ 'status' => 409, 'ref' => $pandrator_bound['ref'] ] );
        }
        $source = $this->resolve_source( $identity, true );
        if ( is_wp_error( $source ) ) { $this->rollback(); return $source; }
        $source_cues = $this->read_version_cues( $source );
        if ( is_wp_error( $source_cues ) ) { $this->rollback(); return $source_cues; }
        if ( ! hash_equals( $source['source_hash'], $expected_source_hash ) ) {
            $this->rollback();
            return new WP_Error( 'subtitle_draft_source_conflict', 'The canonical source subtitle changed. Reload before saving this draft.', [ 'status' => 409, 'source_hash' => $source['source_hash'] ] );
        }

        $draft = $this->load_draft( $identity, true );
        if ( is_wp_error( $draft ) ) { $this->rollback(); return $draft; }
        $current_revision = $draft ? (int) $draft['revision'] : 0;
        if ( $current_revision !== $expected_revision ) {
            $this->rollback();
            return new WP_Error( 'subtitle_draft_revision_conflict', 'The subtitle draft changed. Reload before saving it.', [ 'status' => 409, 'draft_revision' => $current_revision ] );
        }

        // The timing basis is the server-selected canonical sequence: the
        // ready target cues when they exist (independent segmentation is
        // preserved), otherwise the canonical source cues. Submitted text must
        // sit on exactly that basis; arbitrary retiming is never accepted.
        $target = null;
        $target_cues = null;
        $target_hash = '';
        $target_binding = 'none';
        if ( ! $identity['source_mode'] ) {
            $target = $this->resolve_target( $identity, $source['source_hash'], true );
            if ( is_wp_error( $target ) ) { $this->rollback(); return $target; }
            if ( $target ) {
                $target_binding = 'current';
            } else {
                $target = $this->resolve_target( $identity, $source['source_hash'], true, false );
                if ( is_wp_error( $target ) ) { $this->rollback(); return $target; }
                if ( $target ) $target_binding = 'stale';
            }
            if ( $target ) {
                $target_cues = $this->read_version_cues( $target );
                if ( is_wp_error( $target_cues ) ) { $this->rollback(); return $target_cues; }
                $target_hash = (string) $target['source_hash'];
            }
        }
        $basis_name = ( ! $identity['source_mode'] && null !== $target_cues ) ? 'target' : 'source';
        $basis_cues = 'target' === $basis_name ? $target_cues : $source_cues;
        $basis_timing_hash = $this->timing_hash( $basis_cues );
        if ( '' !== $expected_timing_hash && ! hash_equals( $basis_timing_hash, $expected_timing_hash ) ) {
            $this->rollback();
            return new WP_Error( 'subtitle_draft_timing_conflict', 'The subtitle timing changed. Reload before saving this draft.', [ 'status' => 409, 'timing_hash' => $basis_timing_hash ] );
        }
        if ( '' !== $expected_target_hash ) {
            if ( '' === $target_hash || ! hash_equals( $target_hash, $expected_target_hash ) ) {
                $this->rollback();
                return new WP_Error( 'subtitle_draft_target_conflict', 'The canonical target subtitle changed. Reload before saving this draft.', [ 'status' => 409, 'target_hash' => $target_hash ] );
            }
        } elseif ( 'target' === $basis_name ) {
            // Target-basis drafts must carry the exact canonical target hash
            // from their workspace read: concurrent target replacements (even
            // text-only ones with identical timings) must conflict rather
            // than silently rebase. The guard may be absent only when no
            // target-basis draft exists (source mode or first translation).
            $this->rollback();
            return new WP_Error( 'subtitle_draft_target_hash_required', 'expected_target_hash must be the current canonical target subtitle hash.', [ 'status' => 400, 'target_hash' => $target_hash ] );
        }
        $normalized = $this->normalize_submitted_cues( $cues, $basis_cues, $identity['source_mode'] );
        if ( is_wp_error( $normalized ) ) { $this->rollback(); return $normalized; }
        $stored = $this->encode_stored_cues( $normalized, $basis_name, $basis_timing_hash, $target_hash, $source['source_hash'] );
        $json = wp_json_encode( $stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( false === $json || strlen( $json ) > self::MAX_BYTES ) {
            $this->rollback();
            return new WP_Error( 'subtitle_draft_too_large', 'The subtitle draft exceeds the permitted size.', [ 'status' => 413 ] );
        }
        $table = $wpdb->prefix . 'iarf_lms_subtitle_drafts';
        $new_revision = $current_revision + 1;
        $now = function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );
        if ( $draft ) {
            $this->clear_db_error();
            $updated = $wpdb->query( $wpdb->prepare(
                "UPDATE {$table} SET source_hash=%s,cues_json=%s,revision=%d,updated_by=%d,updated_at=%s WHERE id=%d AND revision=%d",
                $source['source_hash'], $json, $new_revision, $actor_user_id, $now, (int) $draft['id'], $current_revision
            ) );
            if ( false === $updated || $this->has_db_error() ) {
                $this->rollback();
                return $this->db_error( 'subtitle_draft_update_failed', 'The subtitle draft could not be updated.' );
            }
            if ( 1 !== (int) $updated ) {
                $this->rollback();
                return new WP_Error( 'subtitle_draft_revision_conflict', 'The subtitle draft changed. Reload before saving it.', [ 'status' => 409 ] );
            }
        } else {
            $this->clear_db_error();
            $inserted = $wpdb->insert( $table, [
                'course_id' => $identity['course_id'],
                'entity_type' => $identity['entity_type'],
                'entity_id' => $identity['entity_id'],
                'language_code' => $identity['language'],
                'timeline_group' => $identity['timeline_group'],
                'source_hash' => $source['source_hash'],
                'cues_json' => $json,
                'revision' => $new_revision,
                'updated_by' => $actor_user_id,
                'updated_at' => $now,
            ] );
            if ( false === $inserted || $this->has_db_error() ) {
                $this->rollback();
                return $this->db_error( 'subtitle_draft_insert_failed', 'The subtitle draft could not be saved.' );
            }
        }
        $this->clear_db_error();
        if ( false === $wpdb->query( 'COMMIT' ) || $this->has_db_error() ) {
            $this->rollback();
            return $this->db_error( 'subtitle_draft_commit_failed', 'The subtitle draft could not be committed.' );
        }

        $target = null;
        if ( ! $identity['source_mode'] ) {
            $target = $this->resolve_target( $identity, $source['source_hash'], false );
            if ( is_wp_error( $target ) ) $target = null;
        }
        $saved_target_cues = null;
        $saved_target_hash = '';
        $saved_target_binding = 'none';
        if ( $target ) {
            $saved_target_binding = 'current';
        } elseif ( ! $identity['source_mode'] ) {
            $target = $this->resolve_target( $identity, $source['source_hash'], false, false );
            if ( is_wp_error( $target ) ) $target = null;
            if ( $target ) $saved_target_binding = 'stale';
        }
        if ( $target ) {
            $saved_target_cues = $this->read_version_cues( $target );
            if ( is_wp_error( $saved_target_cues ) ) {
                $saved_target_cues = null;
            } else {
                $saved_target_hash = (string) $target['source_hash'];
            }
        }
        return $this->response( $identity, $course, $source, $source_cues, $target, [
            'source_hash' => $source['source_hash'],
            'revision' => $new_revision,
            'cues' => $normalized,
            'basis' => $basis_name,
            'timing_hash' => $basis_timing_hash,
            'target_hash' => $saved_target_hash,
        ], $authorization, [
            'target_cues' => $saved_target_cues,
            'target_hash' => $saved_target_hash,
            'target_binding' => $saved_target_binding,
        ] );
    }

    /**
     * Moves the saved draft onto the canonical file that an apply has just written. The cues are kept
     * as saved; saving them again binds them to the file the server now holds, so the next open is
     * current and the next save is accepted.
     *
     * @return array|WP_Error The workspace after the move, or the reason it could not be made.
     */
    public function rebind_draft( $course_id, $entity_type, $entity_id, $language, $timeline_group, $target_language, $actor_user_id = 0 ) {
        $workspace = $this->get_workspace( $course_id, $entity_type, $entity_id, $language, $timeline_group, $target_language, $actor_user_id );
        if ( is_wp_error( $workspace ) ) return $workspace;
        if ( empty( $workspace['draft_revision'] ) ) return $workspace;
        return $this->save_workspace(
            $course_id,
            $entity_type,
            $entity_id,
            $language,
            $timeline_group,
            $target_language,
            (int) $workspace['draft_revision'],
            (string) $workspace['source_hash'],
            (array) $workspace['draft_cues'],
            $actor_user_id,
            '',
            (string) ( $workspace['target_hash'] ?? '' )
        );
    }

    /** Parse canonical WEBVTT or SRT bytes into deterministic millisecond cues. */
    public function parse_subtitle_contents( $contents ) {
        if ( ! is_string( $contents ) || '' === $contents || strlen( $contents ) > self::MAX_BYTES ) {
            return new WP_Error( 'subtitle_file_size_invalid', 'The subtitle file exceeds the permitted size.', [ 'status' => 413 ] );
        }
        if ( false !== strpos( $contents, "\0" ) || ! preg_match( '//u', $contents ) ) {
            return new WP_Error( 'subtitle_file_invalid_utf8', 'The subtitle file must contain valid UTF-8 text.', [ 'status' => 422 ] );
        }
        $contents = preg_replace( '/^\xEF\xBB\xBF/', '', $contents );
        $lines = explode( "\n", str_replace( "\r", "\n", str_replace( "\r\n", "\n", $contents ) ) );
        $index = 0;
        $count = count( $lines );
        $is_vtt = isset( $lines[0] ) && preg_match( '/^WEBVTT(?:[ \t].*)?$/i', trim( $lines[0] ) );
        if ( $is_vtt ) {
            $index = 1;
            while ( $index < $count && '' !== trim( $lines[ $index ] ) ) {
                if ( preg_match( '/^(STYLE|REGION)(?:\s|$)/', trim( $lines[ $index ] ) ) ) {
                    return new WP_Error( 'subtitle_unsupported_block', 'STYLE and REGION blocks are not supported.', [ 'status' => 422 ] );
                }
                if ( false !== strpos( $lines[ $index ], '-->' ) ) break;
                $index++;
            }
        }
        $cues = [];
        $total_text_bytes = 0;
        $previous_start = -1;
        while ( $index < $count ) {
            while ( $index < $count && '' === trim( $lines[ $index ] ) ) $index++;
            if ( $index >= $count ) break;
            $line = trim( $lines[ $index ] );
            if ( preg_match( '/^NOTE(?:\s|$)/i', $line ) ) {
                $index++;
                while ( $index < $count && '' !== trim( $lines[ $index ] ) ) $index++;
                continue;
            }
            if ( preg_match( '/^(STYLE|REGION)(?:\s|$)/', $line ) ) {
                return new WP_Error( 'subtitle_unsupported_block', 'STYLE and REGION blocks are not supported.', [ 'status' => 422 ] );
            }

            $identifier = '';
            if ( ! preg_match( '/^\S+\s+-->\s+\S+/', $line ) ) {
                $identifier = $line;
                $index++;
                if ( $index >= $count ) return new WP_Error( 'subtitle_timing_invalid', 'A cue identifier must be followed by cue timing.', [ 'status' => 422 ] );
                $line = trim( $lines[ $index ] );
            }
            if ( ! preg_match( '/^([^\s]+)\s+-->\s+([^\s]+)(?:[ \t]+(.*))?$/', $line, $matches ) ) {
                return new WP_Error( 'subtitle_timing_invalid', 'Subtitle cue timing is malformed.', [ 'status' => 422 ] );
            }
            $start = $this->parse_time_ms( $matches[1] );
            $end = $this->parse_time_ms( $matches[2] );
            if ( null === $start || null === $end || $start < 0 || $end < 0 || $start >= $end || $start < $previous_start ) {
                return new WP_Error( 'subtitle_timing_invalid', 'Subtitle cue timing must be finite, nonnegative, ordered, and start before end.', [ 'status' => 422 ] );
            }
            $settings = trim( (string) ( $matches[3] ?? '' ) );
            if ( false !== strpos( $identifier, '-->' ) || false !== strpos( $settings, '-->' ) || false !== strpos( $settings, "\0" ) || false !== strpos( $identifier, "\0" ) ) {
                return new WP_Error( 'subtitle_timing_invalid', 'Subtitle cue identifiers and settings contain an unsupported delimiter.', [ 'status' => 422 ] );
            }
            $index++;
            $text_lines = [];
            while ( $index < $count && '' !== trim( $lines[ $index ] ) ) {
                $text_lines[] = (string) $lines[ $index++ ];
            }
            $text = implode( "\n", $text_lines );
            if ( false !== strpos( $text, "\0" ) || false !== strpos( $text, '-->' ) || preg_match( '/(?:^|\n)[ \t]*\n/', $text ) || ! preg_match( '//u', $text ) || strlen( $text ) > self::MAX_CUE_TEXT_BYTES ) {
                return new WP_Error( 'subtitle_cue_text_invalid', 'Subtitle cue text is invalid or too large.', [ 'status' => 422 ] );
            }
            $total_text_bytes += strlen( $text );
            if ( $total_text_bytes > self::MAX_TOTAL_TEXT_BYTES ) {
                return new WP_Error( 'subtitle_text_too_large', 'Subtitle cue text exceeds the permitted size.', [ 'status' => 413 ] );
            }
            $cues[] = [ 'start_ms' => $start, 'end_ms' => $end, 'text' => $text, 'settings' => $settings, 'identifier' => $identifier ];
            if ( count( $cues ) > self::MAX_CUES ) return new WP_Error( 'subtitle_cue_count_invalid', 'Subtitle files may contain at most 10000 cues.', [ 'status' => 422 ] );
            $previous_start = $start;
        }
        if ( ! $cues ) return new WP_Error( 'subtitle_cues_missing', 'The subtitle file contains no timed cues.', [ 'status' => 422 ] );
        return $cues;
    }

    /** Render already-validated workspace cues as WebVTT for the canonical apply step. */
    public function render_vtt( array $cues ) {
        if ( ! $cues || count( $cues ) > self::MAX_CUES ) {
            return new WP_Error( 'subtitle_draft_cues_required', 'A saved subtitle draft with timed cues is required.', [ 'status' => 422 ] );
        }
        $lines = [ 'WEBVTT', '' ];
        $total = 0;
        foreach ( $cues as $index => $cue ) {
            $cue = (array) $cue;
            $start = isset( $cue['start_ms'] ) ? (int) $cue['start_ms'] : $this->seconds_to_ms( $cue['start'] ?? null );
            $end = isset( $cue['end_ms'] ) ? (int) $cue['end_ms'] : $this->seconds_to_ms( $cue['end'] ?? null );
            $text = $cue['text'] ?? null;
            $settings = (string) ( $cue['settings'] ?? '' );
            $identifier = (string) ( $cue['identifier'] ?? '' );
            $total += is_string( $text ) ? strlen( $text ) : 0;
            if ( null === $start || null === $end || $start < 0 || $start >= $end || ! is_string( $text )
                || false !== strpos( $text, "\0" ) || false !== strpos( $text, '-->') || preg_match( '/(?:^|\n)[ \t]*\n/', $text )
                || ! preg_match( '//u', $text ) || strlen( $text ) > self::MAX_CUE_TEXT_BYTES || $total > self::MAX_TOTAL_TEXT_BYTES
                || false !== strpos( $settings, "\0" ) || false !== strpos( $settings, '-->') || false !== strpos( $settings, "\n" )
                || false !== strpos( $identifier, "\0" ) || false !== strpos( $identifier, '-->') || false !== strpos( $identifier, "\n" ) ) {
                return new WP_Error( 'subtitle_draft_cue_invalid', 'The saved subtitle draft cannot be rendered safely.', [ 'status' => 422, 'cue' => $index ] );
            }
            if ( '' !== $identifier ) $lines[] = $identifier;
            $timing = $this->format_vtt_time( $start ) . ' --> ' . $this->format_vtt_time( $end );
            if ( '' !== $settings ) $timing .= ' ' . $settings;
            $lines[] = $timing;
            $lines[] = $text;
            $lines[] = '';
        }
        $vtt = implode( "\n", $lines );
        if ( strlen( $vtt ) > self::MAX_BYTES ) {
            return new WP_Error( 'subtitle_draft_too_large', 'The rendered subtitle draft exceeds the permitted size.', [ 'status' => 413 ] );
        }
        return $vtt;
    }

    private function format_vtt_time( $milliseconds ) {
        $milliseconds = max( 0, (int) $milliseconds );
        $hours = intdiv( $milliseconds, 3600000 );
        $milliseconds %= 3600000;
        $minutes = intdiv( $milliseconds, 60000 );
        $milliseconds %= 60000;
        $seconds = intdiv( $milliseconds, 1000 );
        $milliseconds %= 1000;
        return sprintf( '%02d:%02d:%02d.%03d', $hours, $minutes, $seconds, $milliseconds );
    }

    private function normalize_identity( $course_id, $entity_type, $entity_id, $language, $timeline_group, $target_language ) {
        $course_id = absint( $course_id );
        $entity_type = sanitize_key( $entity_type );
        $entity_id = absint( $entity_id );
        $language = $this->normalize_language( $language );
        $timeline_group = sanitize_key( $timeline_group ?: 'original' ) ?: 'original';
        $target_language = $this->normalize_language( $target_language );
        if ( ! $course_id || ! $entity_id || ! in_array( $entity_type, [ 'course', 'syllabus', 'attachment' ], true ) || ! $language || 'und' === $language || strlen( $timeline_group ) > 64 ) {
            return new WP_Error( 'subtitle_workspace_identity_invalid', 'The subtitle workspace identity is invalid.', [ 'status' => 400 ] );
        }
        if ( ! $target_language ) $target_language = '';
        return [
            'course_id' => $course_id, 'entity_type' => $entity_type, 'entity_id' => $entity_id,
            'language' => $language, 'timeline_group' => $timeline_group, 'target_language' => $target_language,
            'source_mode' => false,
        ];
    }

    /**
     * Whether this actor may use the workspace. Target-language reads and
     * saves also ask TR-23's access service, as the subtitle routes do, so a
     * shared session grant (or a declared reviewer, or a subtitle-only
     * invitation) is answered the same way here as at the route: reading
     * needs the service's read answer for this entity, saving needs its
     * save answer. The legacy assigned-translator answers keep counting.
     *
     * @param string $intent 'read' or 'save'.
     * @return array|WP_Error
     */
    private function authorize_actor( array &$identity, $actor_user_id, $intent = 'read' ) {
        if ( ! $actor_user_id ) return new WP_Error( 'login_required', 'Sign in before opening the subtitle workspace.', [ 'status' => 401 ] );
        $course = $this->course_row( $identity['course_id'], false );
        if ( is_wp_error( $course ) ) return $course;
        $source_language = $this->normalize_language( $course['source_language'] ?? '' );
        if ( ! $source_language ) return new WP_Error( 'source_language_missing', 'The course has no canonical source language.', [ 'status' => 409 ] );
        $identity['source_mode'] = $identity['language'] === $source_language;
        $manager = class_exists( 'IARF_LMS_Access_Policy' ) && IARF_LMS_Access_Policy::can_manage_course_id( $identity['course_id'], $actor_user_id );
        if ( $manager ) {
            return [ 'manager' => true, 'target_permission' => ! $identity['source_mode'], 'source_permission' => true ];
        }
        if ( $identity['source_mode'] ) {
            if ( ! $identity['target_language'] || ! class_exists( 'IARF_LMS_Source_Subtitle_Revision_Service' ) ) {
                return new WP_Error( 'source_subtitle_grant_required', 'An active source-subtitle grant is required for source-language editing.', [ 'status' => 403 ] );
            }
            $source_authorization = ( new IARF_LMS_Source_Subtitle_Revision_Service() )->authorization_for_actor(
                $identity['course_id'], $identity['target_language'], $actor_user_id
            );
            if ( is_wp_error( $source_authorization ) ) return $source_authorization;
            return [ 'manager' => false, 'target_permission' => false, 'source_permission' => true ] + $source_authorization;
        }
        if ( ! $this->is_target_language( $identity['course_id'], $identity['language'] ) ) {
            return new WP_Error( 'translation_language_not_enabled', 'This language is not enabled for the course.', [ 'status' => 403 ] );
        }
        $legacy_permission = $this->has_target_permission( $identity['course_id'], $identity['language'], $actor_user_id );
        $access_save = class_exists( 'IARF_LMS_Translation_Access' )
            && method_exists( 'IARF_LMS_Translation_Access', 'can_save_entity' )
            && IARF_LMS_Translation_Access::can_save_entity( $actor_user_id, $identity['course_id'], $identity['language'], $identity['entity_type'], $identity['entity_id'] );
        $access_read = $access_save || ( class_exists( 'IARF_LMS_Translation_Access' )
            && method_exists( 'IARF_LMS_Translation_Access', 'can_read_entity' )
            && IARF_LMS_Translation_Access::can_read_entity( $actor_user_id, $identity['course_id'], $identity['language'], $identity['entity_type'], $identity['entity_id'] ) );
        if ( 'save' === $intent ) {
            if ( ! $legacy_permission && ! $access_save ) {
                return new WP_Error( 'forbidden', 'You are not assigned to translate this course language.', [ 'status' => 403 ] );
            }
            $target_permission = true;
        } else {
            if ( ! $legacy_permission && ! $access_read ) {
                return new WP_Error( 'forbidden', 'You are not assigned to translate this course language.', [ 'status' => 403 ] );
            }
            $target_permission = $legacy_permission || $access_save;
        }
        $source_permission = false;
        if ( class_exists( 'IARF_LMS_Source_Subtitle_Revision_Service' ) ) {
            $source_authorization = ( new IARF_LMS_Source_Subtitle_Revision_Service() )->authorization_for_actor(
                $identity['course_id'], $identity['language'], $actor_user_id
            );
            $source_permission = ! is_wp_error( $source_authorization );
        }
        return [ 'manager' => false, 'target_permission' => $target_permission, 'source_permission' => $source_permission ];
    }

    private function has_target_permission( $course_id, $language, $actor_user_id ) {
        global $wpdb;
        $this->clear_db_error();
        $assigned = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_course_languages cl
             INNER JOIN {$wpdb->prefix}iarf_content_languages registry ON registry.language_code=cl.language_code AND registry.enabled=1
             WHERE cl.course_id=%d AND cl.language_code=%s AND cl.translator_user_id=%d",
            (int) $course_id, $language, (int) $actor_user_id
        ) );
        if ( $this->has_db_error() ) return false;
        if ( $assigned > 0 ) return true;
        if ( ! class_exists( 'IARF_LMS_Translation_Invitation_Service' ) ) return false;
        return in_array(
            IARF_LMS_Translation_Invitation_Service::CAPABILITY_TARGET_TRANSLATION,
            ( new IARF_LMS_Translation_Invitation_Service() )->capabilities_for_user( $course_id, $language, $actor_user_id ),
            true
        );
    }

    /** @return true|WP_Error */
    private function validate_entity( array $identity ) {
        global $wpdb;
        if ( 'course' === $identity['entity_type'] ) {
            if ( (int) $identity['entity_id'] !== (int) $identity['course_id'] ) return new WP_Error( 'subtitle_entity_not_found', 'The subtitle entity does not belong to this course.', [ 'status' => 404 ] );
            return true;
        }
        $table = 'syllabus' === $identity['entity_type'] ? $wpdb->prefix . 'iarf_lms_syllabus' : $wpdb->prefix . 'iarf_lms_attachments';
        $this->clear_db_error();
        $owned = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id=%d AND course_id=%d", $identity['entity_id'], $identity['course_id'] ) );
        if ( $this->has_db_error() ) return $this->db_error( 'subtitle_workspace_schema_unavailable', 'The subtitle workspace schema is unavailable.' );
        return $owned > 0 ? true : new WP_Error( 'subtitle_entity_not_found', 'The subtitle entity does not belong to this course.', [ 'status' => 404 ] );
    }

    private function is_target_language( $course_id, $language ) {
        global $wpdb;
        $this->clear_db_error();
        $value = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_course_languages cl
             INNER JOIN {$wpdb->prefix}iarf_content_languages registry ON registry.language_code=cl.language_code AND registry.enabled=1
             WHERE cl.course_id=%d AND cl.language_code=%s",
            (int) $course_id, $language
        ) );
        return ! $this->has_db_error() && (int) $value > 0;
    }

    /** @return array|WP_Error */
    private function course_row( $course_id, $for_update ) {
        global $wpdb;
        $this->clear_db_error();
        $sql = $wpdb->prepare( "SELECT id,source_language,content_revision,published_revision_id,status,publication_state FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d", (int) $course_id );
        if ( $for_update ) $sql .= ' FOR UPDATE';
        $row = $wpdb->get_row( $sql, ARRAY_A );
        if ( $this->has_db_error() ) return $this->db_error( 'subtitle_workspace_schema_unavailable', 'The subtitle workspace schema is unavailable.' );
        if ( ! $row ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        $row['id'] = (int) $row['id'];
        $row['content_revision'] = (int) $row['content_revision'];
        return $row;
    }

    /** @return array|WP_Error */
    private function resolve_source( array $identity, $for_update ) {
        global $wpdb;
        if ( ! $for_update && class_exists( 'IARF_LMS_Source_Subtitle_Revision_Service' ) ) {
            // An interrupted correction is settled on the read of the file itself, without its key.
            ( new IARF_LMS_Source_Subtitle_Revision_Service() )->settle_interrupted_replacements( (int) $identity['course_id'] );
        }
        $this->clear_db_error();
        $sql = $wpdb->prepare(
            "SELECT t.id AS track_id,t.entity_type,t.entity_id,t.timeline_group,t.readiness_status AS track_readiness_status,
                    s.id AS source_id,s.library_version_id,s.readiness_status AS source_readiness_status,s.source_hash AS projected_source_hash,
                    v.source_hash,v.source_type,v.source_value,v.source_metadata,v.version_role,v.language_code,v.timeline_group AS version_timeline_group,
                    v.readiness_status AS version_readiness_status,v.file_type,v.provider_managed,v.playback_compatible
             FROM {$wpdb->prefix}iarf_lms_media_tracks t
             INNER JOIN {$wpdb->prefix}iarf_lms_media_sources s ON s.track_id=t.id AND s.is_default=1
             INNER JOIN {$wpdb->prefix}free_library_item_versions v ON v.id=s.library_version_id
             WHERE t.course_id=%d AND t.entity_type=%s AND t.entity_id=%d
               AND t.role='subtitle' AND t.language_code=(SELECT source_language FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d)
               AND t.timeline_group=%s AND t.readiness_status='ready' AND s.readiness_status='ready'
               AND v.version_role='subtitle' AND v.readiness_status='ready' AND v.source_type='local_file'
               AND v.provider_managed=1 AND v.playback_compatible=1
               AND ((t.entity_type='course' AND t.entity_id=t.course_id)
                 OR (t.entity_type='syllabus' AND EXISTS (SELECT 1 FROM {$wpdb->prefix}iarf_lms_syllabus sy WHERE sy.id=t.entity_id AND sy.course_id=t.course_id))
                 OR (t.entity_type='attachment' AND EXISTS (SELECT 1 FROM {$wpdb->prefix}iarf_lms_attachments at WHERE at.id=t.entity_id AND at.course_id=t.course_id))
               ) LIMIT 1",
            $identity['course_id'], $identity['entity_type'], $identity['entity_id'], $identity['course_id'], $identity['timeline_group']
        );
        if ( $for_update ) $sql .= ' FOR UPDATE';
        $row = $wpdb->get_row( $sql, ARRAY_A );
        if ( $this->has_db_error() ) return $this->db_error( 'subtitle_workspace_schema_unavailable', 'The subtitle workspace schema is unavailable.' );
        if ( ! $row ) {
            $required_source_language = $this->normalize_language( (string) $this->course_language( $identity['course_id'] ) ) ?: 'und';
            return new WP_Error( 'canonical_source_subtitle_required', 'A ready canonical source subtitle was not found for this entity and timeline. Import the source-language subtitle as timed text first, then reopen the workspace.', [
                'status' => 409,
                'course_id' => (int) $identity['course_id'],
                'entity_type' => $identity['entity_type'],
                'entity_id' => (int) $identity['entity_id'],
                'requested_language' => $identity['language'],
                'required_source_language' => $required_source_language,
                'timeline_group' => $identity['timeline_group'],
                'mcp_tool' => 'iarf_lms_translations',
                'next_action' => 'import_subtitle_text',
            ] );
        }
        $hash = strtolower( (string) ( $row['source_hash'] ?? '' ) );
        $source_language = $this->normalize_language( $row['language_code'] ?? '' );
        $version_timeline = sanitize_key( $row['version_timeline_group'] ?? '' ) ?: 'original';
        if ( ! preg_match( '/^[a-f0-9]{64}$/', $hash ) || $source_language !== $this->normalize_language( (string) $this->course_language( $identity['course_id'] ) ) || $version_timeline !== $identity['timeline_group'] ) {
            return new WP_Error( 'canonical_source_subtitle_invalid', 'The canonical source subtitle is not valid for this workspace.', [ 'status' => 409 ] );
        }
        return [
            'track_id' => (int) $row['track_id'], 'source_id' => (int) $row['source_id'],
            'library_version_id' => (int) $row['library_version_id'], 'source_hash' => $hash,
            'source_value' => (string) $row['source_value'], 'source_type' => (string) $row['source_type'],
            'source_metadata' => (string) ( $row['source_metadata'] ?? '' ),
            'language' => $source_language, 'timeline_group' => $identity['timeline_group'],
        ];
    }

    /**
     * @return array|null|WP_Error The bound target, or with $require_binding=false
     * the existing target regardless of its source binding (stale after a source edit).
     */
    private function resolve_target( array $identity, $source_hash, $for_update, $require_binding = true ) {
        global $wpdb;
        $this->clear_db_error();
        $args = [
            $identity['course_id'], $identity['entity_type'], $identity['entity_id'], $identity['language'], $identity['timeline_group'],
        ];
        $binding = '';
        if ( $require_binding ) {
            $binding = ' AND t.source_hash=%s';
            $args[] = $source_hash;
        }
        $track_readiness_filter = $require_binding ? "t.readiness_status='ready'" : "t.readiness_status IN ('ready','draft')";
        $args[] = $identity['language'];
        $args[] = $identity['timeline_group'];
        $sql = $wpdb->prepare(
            "SELECT t.id AS track_id,t.readiness_status AS track_readiness_status,s.id AS source_id,s.library_version_id,v.source_hash,v.source_type,v.source_value,
                    v.source_metadata,v.version_role,v.language_code,v.timeline_group,v.readiness_status,v.provider_managed,v.playback_compatible
             FROM {$wpdb->prefix}iarf_lms_media_tracks t
             INNER JOIN {$wpdb->prefix}iarf_lms_media_sources s ON s.track_id=t.id AND s.is_default=1
             INNER JOIN {$wpdb->prefix}free_library_item_versions v ON v.id=s.library_version_id
             WHERE t.course_id=%d AND t.entity_type=%s AND t.entity_id=%d AND t.role='subtitle'
               AND t.language_code=%s AND t.timeline_group=%s{$binding} AND {$track_readiness_filter} AND s.readiness_status='ready'
               AND v.version_role='subtitle' AND v.language_code=%s AND v.timeline_group=%s
               AND v.readiness_status='ready' AND v.source_type='local_file'
               AND v.provider_managed=1 AND v.playback_compatible=1 ORDER BY t.id DESC LIMIT 1",
            $args
        );
        if ( $for_update ) $sql .= ' FOR UPDATE';
        $row = $wpdb->get_row( $sql, ARRAY_A );
        if ( $this->has_db_error() ) return $this->db_error( 'subtitle_workspace_schema_unavailable', 'The subtitle workspace media schema is unavailable.' );
        if ( ! $row ) return null;
        $hash = strtolower( (string) ( $row['source_hash'] ?? '' ) );
        if ( ! preg_match( '/^[a-f0-9]{64}$/', $hash ) ) return null;
        return [
            'track_id' => (int) $row['track_id'], 'track_readiness_status' => (string) ( $row['track_readiness_status'] ?? 'ready' ), 'source_id' => (int) $row['source_id'],
            'library_version_id' => (int) $row['library_version_id'], 'source_hash' => $hash,
            'source_value' => (string) $row['source_value'], 'source_type' => (string) $row['source_type'],
            'source_metadata' => (string) ( $row['source_metadata'] ?? '' ),
        ];
    }

    /** @return array|WP_Error */
    private function load_draft( array $identity, $for_update ) {
        global $wpdb;
        $this->clear_db_error();
        $sql = $wpdb->prepare(
            "SELECT id,source_hash,cues_json,revision FROM {$wpdb->prefix}iarf_lms_subtitle_drafts
             WHERE course_id=%d AND entity_type=%s AND entity_id=%d AND language_code=%s AND timeline_group=%s LIMIT 1",
            $identity['course_id'], $identity['entity_type'], $identity['entity_id'], $identity['language'], $identity['timeline_group']
        );
        if ( $for_update ) $sql .= ' FOR UPDATE';
        $row = $wpdb->get_row( $sql, ARRAY_A );
        if ( $this->has_db_error() ) return $this->db_error( 'subtitle_workspace_schema_unavailable', 'The subtitle draft schema is unavailable.' );
        if ( ! $row ) return null;
        $cues = json_decode( (string) $row['cues_json'], true );
        if ( ! is_array( $cues ) ) return new WP_Error( 'subtitle_draft_corrupt', 'The saved subtitle draft cannot be read safely.', [ 'status' => 500 ] );
        $decoded = $this->decode_stored_cues( $cues );
        if ( is_wp_error( $decoded ) ) return $decoded;
        return [
            'id' => (int) $row['id'],
            'source_hash' => strtolower( (string) $row['source_hash'] ),
            'revision' => (int) $row['revision'],
            'cues' => $decoded['cues'],
            'basis' => $decoded['basis'],
            'timing_hash' => $decoded['timing_hash'],
            'target_hash' => $decoded['target_hash'],
        ];
    }

    /** @return array|WP_Error */
    private function read_version_cues( array $version ) {
        // Prefer the Library canonical reader when the sibling exposes it: it
        // verifies the hash and falls back to bounded Drive bytes when the
        // local copy is missing, without persistent GET writes. Otherwise use
        // the legacy protected-local read below.
        if ( class_exists( 'Free_Library_Media_Service' ) && method_exists( 'Free_Library_Media_Service', 'read_canonical_subtitle_contents' ) ) {
            // The Library stages a file it fetches from Drive with wp_tempnam(), which WordPress loads in wp-admin only.
            if ( ! function_exists( 'wp_tempnam' ) && is_readable( ABSPATH . 'wp-admin/includes/file.php' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
            try {
                $contents = ( new Free_Library_Media_Service() )->read_canonical_subtitle_contents( $version );
            } catch ( Throwable $error ) {
                return new WP_Error( 'subtitle_storage_unavailable', 'Canonical subtitle storage is unavailable.', [ 'status' => 503 ] );
            }
            if ( is_wp_error( $contents ) ) return $contents;
            if ( ! is_string( $contents ) ) {
                return new WP_Error( 'subtitle_file_unreadable', 'The canonical subtitle file could not be read.', [ 'status' => 503 ] );
            }
            if ( ! hash_equals( strtolower( (string) $version['source_hash'] ), strtolower( hash( 'sha256', $contents ) ) ) ) {
                return new WP_Error( 'subtitle_source_hash_conflict', 'The canonical subtitle file changed. Reload before editing it.', [ 'status' => 409 ] );
            }
            return $this->parse_subtitle_contents( $contents );
        }
        if ( ! class_exists( 'Free_Library_Local_Storage' ) || ! method_exists( 'Free_Library_Local_Storage', 'get_path' ) ) {
            return new WP_Error( 'subtitle_storage_unavailable', 'Canonical subtitle storage is unavailable.', [ 'status' => 503 ] );
        }
        $path = ( new Free_Library_Local_Storage() )->get_path( $version['source_value'] );
        if ( ! is_string( $path ) || '' === $path || ! is_readable( $path ) || ! is_file( $path ) ) {
            return new WP_Error( 'subtitle_file_unreadable', 'The canonical subtitle file could not be read.', [ 'status' => 503 ] );
        }
        $size = filesize( $path );
        if ( false === $size || $size < 1 || $size > self::MAX_BYTES ) return new WP_Error( 'subtitle_file_size_invalid', 'The canonical subtitle file exceeds the permitted size.', [ 'status' => 413 ] );
        $contents = file_get_contents( $path );
        if ( false === $contents || strlen( $contents ) > self::MAX_BYTES ) return new WP_Error( 'subtitle_file_unreadable', 'The canonical subtitle file could not be read.', [ 'status' => 503 ] );
        if ( ! hash_equals( strtolower( (string) $version['source_hash'] ), strtolower( hash( 'sha256', $contents ) ) ) ) {
            return new WP_Error( 'subtitle_source_hash_conflict', 'The canonical subtitle file changed. Reload before editing it.', [ 'status' => 409 ] );
        }
        return $this->parse_subtitle_contents( $contents );
    }

    private function response( array $identity, array $course, array $source, array $source_cues, $target, array $draft, array $authorization, array $target_context = [] ) {
        $draft_cues = (array) ( $draft['cues'] ?? [] );
        $draft_hash = (string) ( $draft['source_hash'] ?? $source['source_hash'] );
        $stale = ! hash_equals( $draft_hash, $source['source_hash'] );
        $target_cues = array_key_exists( 'target_cues', $target_context ) ? $target_context['target_cues'] : null;
        $target_hash = (string) ( $target_context['target_hash'] ?? ( $target ? (string) ( $target['source_hash'] ?? '' ) : '' ) );
        $target_binding = (string) ( $target_context['target_binding'] ?? ( $target ? 'current' : 'none' ) );
        if ( ! in_array( $target_binding, [ 'current', 'stale', 'none' ], true ) ) $target_binding = $target ? 'current' : 'none';
        $source_timing_hash = $this->timing_hash( $source_cues );
        $target_timing_hash = is_array( $target_cues ) ? $this->timing_hash( $target_cues ) : '';
        $timing_mode = ! is_array( $target_cues ) ? 'none' : ( $this->same_timing( $target_cues, $source_cues ) ? 'same' : 'independent' );
        $basis_name = $identity['source_mode'] ? 'source' : ( is_array( $target_cues ) ? 'target' : 'source' );
        if ( ! $stale && ! $identity['source_mode'] && is_array( $target_cues ) ) {
            // A target canonical replacement marks the draft stale even when
            // the source is unchanged: stale target text must never silently
            // rebase or overwrite the new target.
            $stored_target_hash = array_key_exists( 'target_hash', $draft ) ? $draft['target_hash'] : null;
            if ( null !== $stored_target_hash && '' !== (string) $stored_target_hash ) {
                $stale = ! hash_equals( strtolower( (string) $stored_target_hash ), strtolower( $target_hash ) );
            } else {
                $stale = ! hash_equals( $this->timing_hash( $draft_cues ), $target_timing_hash );
            }
        }
        if ( ! $stale && ! $identity['source_mode'] && null === $target ) {
            // A versioned target-basis draft whose canonical target no longer
            // resolves (deleted or unready) is stale: it must not silently
            // reset to a blank source-timed draft.
            $stored_target_hash = array_key_exists( 'target_hash', $draft ) ? $draft['target_hash'] : null;
            if ( 'target' === ( $draft['basis'] ?? null ) || ( null !== $stored_target_hash && '' !== (string) $stored_target_hash ) ) {
                $stale = true;
            }
        }
        return [
            'course_id' => (int) $identity['course_id'],
            'entity_type' => $identity['entity_type'],
            'entity_id' => (int) $identity['entity_id'],
            'language' => $identity['language'],
            'source_language' => $source['language'],
            'timeline_group' => $identity['timeline_group'],
            'content_revision' => (int) $course['content_revision'],
            'published_revision_id' => (int) ( $course['published_revision_id'] ?? 0 ),
            'course_status' => (string) ( $course['status'] ?? '' ),
            'publication_state' => (string) ( $course['publication_state'] ?? '' ),
            'source_hash' => $source['source_hash'],
            'source_track_id' => (int) $source['track_id'],
            'source_id' => (int) $source['source_id'],
            'source_library_version_id' => (int) $source['library_version_id'],
            'source_readiness_status' => 'ready',
            'source_cue_count' => count( $source_cues ),
            'target_cue_count' => is_array( $target_cues ) ? count( $target_cues ) : 0,
            'draft_cue_count' => count( $draft_cues ),
            'source_cues' => $this->format_cues( $source_cues ),
            'target_cues' => is_array( $target_cues ) ? $this->format_cues( $target_cues ) : null,
            'target_hash' => $target_hash,
            'target_readiness_status' => $target ? (string) ( $target['track_readiness_status'] ?? 'ready' ) : 'missing',
            'target_binding' => $target_binding,
            'target_timing_hash' => $target_timing_hash,
            'timing_hash' => $source_timing_hash,
            'timing_mode' => $timing_mode,
            'draft_basis' => (string) ( $draft['basis'] ?? $basis_name ),
            'draft_timing_hash' => (string) ( $draft['timing_hash'] ?? $this->timing_hash( $draft_cues ) ),
            'draft_target_hash' => (string) ( $draft['target_hash'] ?? $target_hash ),
            'draft_cues' => $this->format_cues( $draft_cues ),
            'draft_revision' => (int) ( $draft['revision'] ?? 0 ),
            'draft_source_hash' => $draft_hash,
            'is_stale' => $stale,
            'target_track_id' => $target ? (int) $target['track_id'] : null,
            'target_source_id' => $target ? (int) $target['source_id'] : null,
            'target_library_version_id' => $target ? (int) $target['library_version_id'] : null,
            'source_revision_context' => $authorization['source_permission'] ? [
                'track_id' => (int) $source['track_id'], 'source_id' => (int) $source['source_id'],
                'expected_library_version_id' => (int) $source['library_version_id'], 'expected_source_hash' => $source['source_hash'],
            ] : null,
            // A bound target track is read-only here for everyone
            // (TR-63a3): Pandrator holds the master copy and the review
            // item is where it is edited. Unbinding lifts this.
            'pandrator_bound' => $target_context['pandrator_bound'] ?? null,
            // Saving follows the mode: a source-subtitle invitation for a
            // target language does not make its holder a saver of that
            // target workspace (and vice versa).
            'can_save' => $identity['source_mode'] ? ! empty( $authorization['source_permission'] ) : ( ! empty( $authorization['target_permission'] ) && empty( $target_context['pandrator_bound'] ) ),
            'can_apply' => $identity['source_mode'] ? ! empty( $authorization['source_permission'] ) : ( ! empty( $authorization['manager'] ) && empty( $target_context['pandrator_bound'] ) ),
        ];
    }

    private function normalize_submitted_cues( array $cues, array $basis_cues, $source_mode ) {
        if ( count( $cues ) !== count( $basis_cues ) || count( $cues ) > self::MAX_CUES ) {
            return new WP_Error( 'subtitle_draft_timing_conflict', 'Subtitle drafts must retain the current cue count and timing.', [ 'status' => 409 ] );
        }
        $normalized = [];
        $total = 0;
        foreach ( $basis_cues as $index => $basis ) {
            $cue = (array) ( $cues[ $index ] ?? [] );
            foreach ( [ 'start', 'end', 'text' ] as $required ) if ( ! array_key_exists( $required, $cue ) ) return new WP_Error( 'subtitle_draft_cue_invalid', 'Every subtitle draft cue requires start, end, and text.', [ 'status' => 400 ] );
            $start = $this->seconds_to_ms( $cue['start'] );
            $end = $this->seconds_to_ms( $cue['end'] );
            if ( null === $start || null === $end || $start !== (int) $basis['start_ms'] || $end !== (int) $basis['end_ms'] ) {
                return new WP_Error( 'subtitle_draft_timing_conflict', 'Subtitle drafts must retain the current cue count and timing.', [ 'status' => 409, 'cue' => $index ] );
            }
            // Validate the same line boundaries that a VTT reader will use.
            if ( is_string( $cue['text'] ) ) $cue['text'] = str_replace( [ "\r\n", "\r" ], "\n", $cue['text'] );
            if ( ! is_string( $cue['text'] ) || false !== strpos( $cue['text'], "\0" ) || false !== strpos( $cue['text'], '-->' ) || preg_match( '/(?:^|\n)[ \t]*\n/', $cue['text'] ) || ! preg_match( '//u', $cue['text'] ) || strlen( $cue['text'] ) > self::MAX_CUE_TEXT_BYTES ) {
                return new WP_Error( 'subtitle_draft_cue_invalid', 'Subtitle draft text is invalid or too large.', [ 'status' => 422, 'cue' => $index ] );
            }
            $settings_supplied = array_key_exists( 'settings', $cue );
            $settings = $settings_supplied ? (string) $cue['settings'] : (string) ( $basis['settings'] ?? '' );
            $identifier = array_key_exists( 'identifier', $cue ) ? (string) $cue['identifier'] : '';
            if ( false !== strpos( $settings, '-->' ) || false !== strpos( $settings, "\0" ) || false !== strpos( $settings, "\n" ) || false !== strpos( $identifier, '-->' ) || false !== strpos( $identifier, "\0" ) || false !== strpos( $identifier, "\n" ) ) {
                return new WP_Error( 'subtitle_draft_cue_invalid', 'Subtitle cue identifiers and settings contain an unsupported delimiter.', [ 'status' => 422, 'cue' => $index ] );
            }
            if ( $settings_supplied && $settings !== (string) ( $basis['settings'] ?? '' ) ) return new WP_Error( 'subtitle_draft_settings_conflict', 'Subtitle cue settings are inherited from the canonical timing basis.', [ 'status' => 409, 'cue' => $index ] );
            $total += strlen( $cue['text'] );
            if ( $total > self::MAX_TOTAL_TEXT_BYTES ) return new WP_Error( 'subtitle_text_too_large', 'Subtitle draft text exceeds the permitted size.', [ 'status' => 413 ] );
            $normalized[] = [
                'start_ms' => $start, 'end_ms' => $end, 'text' => $cue['text'],
                'settings' => (string) ( $basis['settings'] ?? '' ), 'identifier' => (string) ( $basis['identifier'] ?? '' ),
            ];
        }
        unset( $source_mode );
        return $normalized;
    }

    private function decode_stored_cues( array $cues ) {
        // Versioned envelope (v2, no DDL): timing basis plus the canonical
        // target binding the draft was written against. Legacy rows remain a
        // bare cue array (v1) with no binding.
        $envelope = null;
        if ( array_key_exists( 'cues', $cues ) && is_array( $cues['cues'] )
            && array_key_exists( 'version', $cues ) && 2 === (int) $cues['version'] ) {
            $envelope = $cues;
            $cues = $cues['cues'];
        }
        if ( count( $cues ) > self::MAX_CUES ) return new WP_Error( 'subtitle_draft_corrupt', 'The saved subtitle draft cannot be read safely.', [ 'status' => 500 ] );
        $decoded = [];
        $total = 0;
        foreach ( $cues as $cue ) {
            $cue = (array) $cue;
            if ( isset( $cue['start_ms'], $cue['end_ms'] ) ) {
                $start = (int) $cue['start_ms']; $end = (int) $cue['end_ms'];
            } else {
                $start = $this->seconds_to_ms( $cue['start'] ?? null ); $end = $this->seconds_to_ms( $cue['end'] ?? null );
            }
            $text = $cue['text'] ?? null;
            $settings = (string) ( $cue['settings'] ?? '' );
            $identifier = (string) ( $cue['identifier'] ?? '' );
            $total += is_string( $text ) ? strlen( $text ) : 0;
            if ( null === $start || null === $end || $start < 0 || $start >= $end || ! is_string( $text ) || false !== strpos( $text, "\0" ) || false !== strpos( $text, '-->' ) || preg_match( '/(?:^|\n)[ \t]*\n/', $text ) || ! preg_match( '//u', $text ) || strlen( $text ) > self::MAX_CUE_TEXT_BYTES || $total > self::MAX_TOTAL_TEXT_BYTES || false !== strpos( $settings, "\0" ) || false !== strpos( $settings, '-->' ) || false !== strpos( $settings, "\n" ) || false !== strpos( $identifier, "\0" ) || false !== strpos( $identifier, '-->' ) || false !== strpos( $identifier, "\n" ) ) {
                return new WP_Error( 'subtitle_draft_corrupt', 'The saved subtitle draft cannot be read safely.', [ 'status' => 500 ] );
            }
            $decoded[] = [ 'start_ms' => $start, 'end_ms' => $end, 'text' => $text, 'settings' => $settings, 'identifier' => $identifier ];
        }
        if ( null === $envelope ) return [ 'cues' => $decoded, 'basis' => null, 'timing_hash' => null, 'target_hash' => null ];
        $basis = in_array( $envelope['basis'] ?? '', [ 'source', 'target' ], true ) ? (string) $envelope['basis'] : null;
        $timing_hash = is_string( $envelope['timing_hash'] ?? null ) && preg_match( '/^[a-f0-9]{64}$/', $envelope['timing_hash'] ) ? strtolower( $envelope['timing_hash'] ) : null;
        $target_hash = is_string( $envelope['target_hash'] ?? null ) && preg_match( '/^[a-f0-9]{64}$/', $envelope['target_hash'] ) ? strtolower( $envelope['target_hash'] ) : null;
        return [ 'cues' => $decoded, 'basis' => $basis, 'timing_hash' => $timing_hash, 'target_hash' => $target_hash ];
    }

    /** Timing-only identity for one cue sequence: start/end milliseconds, never text. */
    public function timing_hash( array $cues ) {
        $parts = [];
        foreach ( $cues as $cue ) {
            $cue = (array) $cue;
            if ( isset( $cue['start_ms'], $cue['end_ms'] ) ) {
                $start = (int) $cue['start_ms'];
                $end = (int) $cue['end_ms'];
            } else {
                $start = $this->seconds_to_ms( $cue['start'] ?? null );
                $end = $this->seconds_to_ms( $cue['end'] ?? null );
                if ( null === $start || null === $end ) return str_repeat( '0', 64 );
            }
            $parts[] = $start . ':' . $end;
        }
        return hash( 'sha256', implode( ';', $parts ) );
    }

    private function encode_stored_cues( array $normalized, $basis, $timing_hash, $target_hash, $source_hash ) {
        return [
            'version' => 2,
            'basis' => $basis,
            'timing_hash' => $timing_hash,
            'target_hash' => '' !== (string) $target_hash ? strtolower( (string) $target_hash ) : '',
            'source_hash' => strtolower( (string) $source_hash ),
            'cues' => $normalized,
        ];
    }

    private function format_cues( array $cues ) {
        $formatted = [];
        foreach ( $cues as $cue ) {
            $row = [ 'start' => round( (int) $cue['start_ms'] / 1000, 3 ), 'end' => round( (int) $cue['end_ms'] / 1000, 3 ), 'text' => (string) $cue['text'] ];
            if ( '' !== (string) ( $cue['settings'] ?? '' ) ) $row['settings'] = (string) $cue['settings'];
            if ( '' !== (string) ( $cue['identifier'] ?? '' ) ) $row['identifier'] = (string) $cue['identifier'];
            $formatted[] = $row;
        }
        return $formatted;
    }

    private function blank_cues( array $source_cues ) {
        return array_map( static function( $cue ) { $cue['text'] = ''; return $cue; }, $source_cues );
    }

    private function same_timing( array $left, array $right ) {
        if ( count( $left ) !== count( $right ) ) return false;
        foreach ( $left as $index => $cue ) if ( (int) $cue['start_ms'] !== (int) $right[ $index ]['start_ms'] || (int) $cue['end_ms'] !== (int) $right[ $index ]['end_ms'] ) return false;
        return true;
    }

    private function parse_time_ms( $value ) {
        if ( ! preg_match( '/^(?:(\d{1,2}):)?(\d{2}):(\d{2})[\.,](\d{3})$/', trim( (string) $value ), $matches ) ) return null;
        $hours = isset( $matches[1] ) && '' !== $matches[1] ? (int) $matches[1] : 0;
        $minutes = (int) $matches[2]; $seconds = (int) $matches[3]; $milliseconds = (int) $matches[4];
        if ( $minutes > 59 || $seconds > 59 ) return null;
        return ( $hours * 3600000 ) + ( $minutes * 60000 ) + ( $seconds * 1000 ) + $milliseconds;
    }

    private function seconds_to_ms( $value ) {
        if ( is_bool( $value ) || ! is_numeric( $value ) ) return null;
        $value = (float) $value;
        if ( function_exists( 'is_finite' ) && ! is_finite( $value ) ) return null;
        if ( $value < 0 || $value > 8640000 ) return null;
        return (int) round( $value * 1000 );
    }

    private function course_language( $course_id ) {
        global $wpdb;
        $this->clear_db_error();
        return (string) $wpdb->get_var( $wpdb->prepare( "SELECT source_language FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d", (int) $course_id ) );
    }

    private function normalize_language( $value ) {
        if ( class_exists( 'IARF_LMS_Localization_Service' ) && method_exists( 'IARF_LMS_Localization_Service', 'normalize_language' ) ) return IARF_LMS_Localization_Service::normalize_language( $value );
        return strtolower( trim( (string) $value ) );
    }

    private function clear_db_error() {
        global $wpdb;
        if ( isset( $wpdb->last_error ) ) $wpdb->last_error = '';
    }

    private function has_db_error() {
        global $wpdb;
        return isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error;
    }

    private function db_error( $code, $message ) {
        return new WP_Error( $code, $message, [ 'status' => 503 ] );
    }

    private function rollback() {
        global $wpdb;
        $wpdb->query( 'ROLLBACK' );
    }
}
