<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Prepared persistence operations for authored assessments and placements. */
final class IARF_LMS_Assessment_Repository {
    private $availability = [];

    public function is_available( $suffix = 'iarf_lms_assessments' ) {
        global $wpdb;
        if ( ! empty( $this->availability[ $suffix ] ) ) return true;
        $table = $wpdb->prefix . $suffix;
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
        if ( $exists ) $this->availability[ $suffix ] = true;
        return $exists;
    }

    public function list_assessments( $course_id, $include_retired = false ) {
        global $wpdb;
        if ( ! $this->is_available() ) return [];
        $where = $include_retired ? '' : " AND a.status <> 'retired'";
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT a.*,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_assessment_items i WHERE i.assessment_id=a.id) AS item_count,
                    (SELECT COALESCE(SUM(i.points),0) FROM {$wpdb->prefix}iarf_lms_assessment_items i WHERE i.assessment_id=a.id) AS points_possible,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_assessment_placements p WHERE p.assessment_id=a.id AND p.course_id=a.course_id) AS placement_count,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_assessment_attempts t WHERE t.assessment_id=a.id) AS attempt_count
             FROM {$wpdb->prefix}iarf_lms_assessments a
             WHERE a.course_id=%d{$where}
             ORDER BY a.sort_order ASC,a.id ASC",
            absint( $course_id )
        ), ARRAY_A );
        return array_map( [ $this, 'normalize_assessment_summary' ], (array) $rows );
    }

    public function get_assessment( $course_id, $assessment_id, $for_update = false ) {
        global $wpdb;
        if ( ! $this->is_available() ) return null;
        $lock = $for_update ? ' FOR UPDATE' : '';
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessments WHERE id=%d AND course_id=%d{$lock}",
            absint( $assessment_id ),
            absint( $course_id )
        ), ARRAY_A );
        return $row ? $this->hydrate_assessment( $row ) : null;
    }

    public function insert_assessment( $course_id, array $assessment, $actor_user_id ) {
        global $wpdb;
        $saved = $wpdb->insert( $wpdb->prefix . 'iarf_lms_assessments', [ 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ),
            'course_id' => absint( $course_id ),
            'assessment_type' => $assessment['assessment_type'],
            'title' => $assessment['title'],
            'instructions' => $assessment['instructions'],
            'settings' => wp_json_encode( $assessment['settings'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
            'status' => 'draft',
            'draft_revision' => 1,
            'published_revision_id' => 0,
            'sort_order' => (int) $assessment['sort_order'],
            'created_by' => absint( $actor_user_id ),
        ] );
        return false === $saved ? 0 : (int) $wpdb->insert_id;
    }

    public function update_assessment( $assessment_id, array $assessment, $expected_draft_revision ) {
        global $wpdb;
        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_lms_assessments
             SET assessment_type=%s,title=%s,instructions=%s,settings=%s,sort_order=%d,draft_revision=draft_revision+1,updated_at=UTC_TIMESTAMP()
             WHERE id=%d AND draft_revision=%d",
            $assessment['assessment_type'],
            $assessment['title'],
            $assessment['instructions'],
            wp_json_encode( $assessment['settings'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
            (int) $assessment['sort_order'],
            absint( $assessment_id ),
            absint( $expected_draft_revision )
        ) );
        return 1 === $updated;
    }

    public function replace_items( $assessment_id, array $items ) {
        global $wpdb;
        $item_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_lms_assessment_items WHERE assessment_id=%d",
            absint( $assessment_id )
        ) );
        if ( $item_ids ) {
            $placeholders = implode( ',', array_fill( 0, count( $item_ids ), '%d' ) );
            if ( false === $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$wpdb->prefix}iarf_lms_assessment_item_options WHERE item_id IN ({$placeholders})",
                ...array_map( 'absint', $item_ids )
            ) ) ) return false;
        }
        if ( false === $wpdb->delete( $wpdb->prefix . 'iarf_lms_assessment_items', [ 'assessment_id' => absint( $assessment_id ) ] ) ) return false;

        foreach ( $items as $item ) {
            $inserted = $wpdb->insert( $wpdb->prefix . 'iarf_lms_assessment_items', [ 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ),
                'item_uuid' => $item['item_uuid'],
                'assessment_id' => absint( $assessment_id ),
                'item_type' => $item['item_type'],
                'prompt' => $item['prompt'],
                'guidance' => $item['guidance'],
                'points' => $item['points'],
                'sort_order' => (int) $item['sort_order'],
                'settings' => wp_json_encode( $item['settings'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
            ] );
            if ( false === $inserted ) return false;
            $item_id = (int) $wpdb->insert_id;
            foreach ( $item['options'] as $option ) {
                if ( false === $wpdb->insert( $wpdb->prefix . 'iarf_lms_assessment_item_options', [
                    'option_uuid' => $option['option_uuid'],
                    'item_id' => $item_id,
                    'option_text' => $option['option_text'],
                    'sort_order' => (int) $option['sort_order'],
                    'is_correct' => ! empty( $option['is_correct'] ) ? 1 : 0,
                    'score_value' => $option['score_value'],
                    'feedback' => $option['feedback'],
                ] ) ) return false;
            }
        }
        return true;
    }

    public function list_placements( $course_id, $include_retired = false ) {
        global $wpdb;
        if ( ! $this->is_available( 'iarf_lms_assessment_placements' ) ) return [];
        $where = $include_retired ? '' : " AND p.status <> 'retired'";
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT p.*,a.title,a.assessment_type,a.status AS assessment_status,a.draft_revision,a.published_revision_id,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_assessment_attempts t WHERE t.assessment_placement_id=p.id) AS attempt_count
             FROM {$wpdb->prefix}iarf_lms_assessment_placements p
             INNER JOIN {$wpdb->prefix}iarf_lms_assessments a ON a.id=p.assessment_id AND a.course_id=p.course_id
             WHERE p.course_id=%d{$where} ORDER BY p.sort_order ASC,p.id ASC",
            absint( $course_id )
        ), ARRAY_A );
        return array_map( [ $this, 'normalize_placement' ], (array) $rows );
    }

    public function placement_attempt_count( $placement_id ) {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_assessment_attempts WHERE assessment_placement_id=%d",
            absint( $placement_id )
        ) );
    }

    public function retire_placement( $course_id, $placement_id ) {
        global $wpdb;
        return false !== $wpdb->update(
            $wpdb->prefix . 'iarf_lms_assessment_placements',
            [ 'status' => 'retired', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ],
            [ 'id' => absint( $placement_id ), 'course_id' => absint( $course_id ) ]
        );
    }

    public function delete_placement( $course_id, $placement_id ) {
        global $wpdb;
        return false !== $wpdb->delete(
            $wpdb->prefix . 'iarf_lms_assessment_placements',
            [ 'id' => absint( $placement_id ), 'course_id' => absint( $course_id ) ]
        );
    }

    public function get_placement( $course_id, $placement_id, $for_update = false ) {
        global $wpdb;
        if ( ! $this->is_available( 'iarf_lms_assessment_placements' ) ) return null;
        $lock = $for_update ? ' FOR UPDATE' : '';
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT p.*,a.title,a.assessment_type,a.status AS assessment_status,a.draft_revision,a.published_revision_id
             FROM {$wpdb->prefix}iarf_lms_assessment_placements p
             INNER JOIN {$wpdb->prefix}iarf_lms_assessments a ON a.id=p.assessment_id AND a.course_id=p.course_id
             WHERE p.id=%d AND p.course_id=%d{$lock}",
            absint( $placement_id ), absint( $course_id )
        ), ARRAY_A );
        return $row ? $this->normalize_placement( $row ) : null;
    }

    public function insert_placement( $course_id, array $placement, $actor_user_id ) {
        global $wpdb;
        $saved = $wpdb->insert( $wpdb->prefix . 'iarf_lms_assessment_placements', [ 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ),
            'placement_uuid' => wp_generate_uuid4(),
            'course_id' => absint( $course_id ),
            'assessment_id' => absint( $placement['assessment_id'] ),
            'status' => 'draft',
            'scope_type' => $placement['scope_type'],
            'scope_id' => absint( $placement['scope_id'] ),
            'required' => ! empty( $placement['required'] ) ? 1 : 0,
            'sort_order' => (int) $placement['sort_order'],
            'availability_mode' => $placement['availability_mode'],
            'available_at' => $placement['available_at'] ?: null,
            'due_at' => $placement['due_at'] ?: null,
            'attempt_policy_override' => wp_json_encode( $placement['attempt_policy_override'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
            'completion_contribution' => $placement['completion_contribution'],
            'config_revision' => 1,
            'created_by' => absint( $actor_user_id ),
        ] );
        return false === $saved ? 0 : (int) $wpdb->insert_id;
    }

    public function update_placement( $placement_id, array $placement, $expected_config_revision ) {
        global $wpdb;
        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_lms_assessment_placements
             SET assessment_id=%d,scope_type=%s,scope_id=%d,required=%d,sort_order=%d,availability_mode=%s,
                 available_at=NULLIF(%s,''),due_at=NULLIF(%s,''),attempt_policy_override=%s,completion_contribution=%s,
                 config_revision=config_revision+1, updated_at=UTC_TIMESTAMP()
             WHERE id=%d AND config_revision=%d",
            absint( $placement['assessment_id'] ),
            $placement['scope_type'],
            absint( $placement['scope_id'] ),
            ! empty( $placement['required'] ) ? 1 : 0,
            (int) $placement['sort_order'],
            $placement['availability_mode'],
            $placement['available_at'] ?: '',
            $placement['due_at'] ?: '',
            wp_json_encode( $placement['attempt_policy_override'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
            $placement['completion_contribution'],
            absint( $placement_id ),
            absint( $expected_config_revision )
        ) );
        return 1 === $updated;
    }

    /**
     * Fields of an assessment row that change without a new draft revision: publishing sets the
     * status and published revision, an attempt or a placement moves a count. They are not what
     * authors wrote, so they stay out of a frozen revision and its checksum; otherwise the next
     * publication finds revision N "with different content" (fault 6, 9 December 2026).
     */
    private const LIFECYCLE_FIELDS = [ 'status', 'published_revision_id', 'updated_at', 'item_count', 'placement_count', 'attempt_count' ];

    /** The frozen form of an assessment: its authored content as canonical JSON, or false. */
    private function frozen_payload( array $assessment ) {
        $encoded = wp_json_encode( $assessment, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        $content = is_string( $encoded ) ? json_decode( $encoded, true ) : null;
        if ( ! is_array( $content ) ) return false;
        foreach ( self::LIFECYCLE_FIELDS as $field ) unset( $content[ $field ] );
        $payload = wp_json_encode( $content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        return is_string( $payload ) ? $payload : false;
    }

    /**
     * Whether a stored revision holds this authored content. A revision frozen before the
     * lifecycle fields were left out is compared by its authored content too.
     */
    private function holds_content( array $existing, $payload ) {
        $checksum = hash( 'sha256', $payload );
        if ( hash_equals( (string) $existing['checksum'], $checksum ) ) return true;
        $stored = json_decode( (string) $existing['payload'], true );
        if ( ! is_array( $stored ) ) return false;
        $stored_payload = $this->frozen_payload( $stored );
        return is_string( $stored_payload ) && hash_equals( hash( 'sha256', $stored_payload ), $checksum );
    }

    public function create_revision( array $assessment, $actor_user_id ) {
        global $wpdb;
        $payload = $this->frozen_payload( $assessment );
        if ( ! is_string( $payload ) ) return new WP_Error( 'assessment_revision_encode_failed', 'Could not encode the assessment revision.', [ 'status' => 500 ] );
        $checksum = hash( 'sha256', $payload );
        $existing = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_revisions WHERE assessment_id=%d AND revision_number=%d LIMIT 1",
            absint( $assessment['id'] ), absint( $assessment['draft_revision'] )
        ), ARRAY_A );
        if ( $existing ) {
            if ( ! $this->holds_content( $existing, $payload ) ) {
                return new WP_Error( 'assessment_revision_conflict', 'The assessment revision identity already exists with different content.', [ 'status' => 409 ] );
            }
            return $this->normalize_revision( $existing );
        }
        $saved = $wpdb->insert( $wpdb->prefix . 'iarf_lms_assessment_revisions', [ 'created_at' => gmdate( 'Y-m-d H:i:s' ),
            'assessment_id' => absint( $assessment['id'] ),
            'revision_number' => absint( $assessment['draft_revision'] ),
            'revision_state' => 'candidate',
            'payload' => $payload,
            'checksum' => $checksum,
            'author_user_id' => absint( $actor_user_id ),
        ] );
        if ( false === $saved ) return new WP_Error( 'assessment_revision_save_failed', 'Could not freeze the assessment revision.', [ 'status' => 500 ] );
        return $this->normalize_revision( $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_revisions WHERE id=%d",
            (int) $wpdb->insert_id
        ), ARRAY_A ) );
    }

    /** Resolve an existing immutable revision or describe its future identity without writing. */
    public function preview_revision( array $assessment ) {
        global $wpdb;
        $payload = $this->frozen_payload( $assessment );
        if ( ! is_string( $payload ) ) return new WP_Error( 'assessment_revision_encode_failed', 'Could not encode the assessment revision.', [ 'status' => 500 ] );
        $checksum = hash( 'sha256', $payload );
        $existing = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_revisions WHERE assessment_id=%d AND revision_number=%d LIMIT 1",
            absint( $assessment['id'] ), absint( $assessment['draft_revision'] )
        ), ARRAY_A );
        if ( ! empty( $wpdb->last_error ) ) return new WP_Error( 'assessment_revision_read_failed', 'Assessment revision storage could not be read.', [ 'status' => 503 ] );
        if ( $existing ) {
            if ( ! $this->holds_content( $existing, $payload ) ) {
                return new WP_Error( 'assessment_revision_conflict', 'The assessment revision identity already exists with different content.', [ 'status' => 409 ] );
            }
            return $this->normalize_revision( $existing ) + [ 'would_create' => false ];
        }
        return [
            'id' => 0,
            'revision_number' => absint( $assessment['draft_revision'] ),
            'checksum' => $checksum,
            'would_create' => true,
        ];
    }

    public function revision( $revision_id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_revisions WHERE id=%d",
            absint( $revision_id )
        ), ARRAY_A );
        return $row ? $this->normalize_revision( $row ) : null;
    }

    private function hydrate_assessment( array $row ) {
        global $wpdb;
        $items = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_items WHERE assessment_id=%d ORDER BY sort_order ASC,id ASC",
            (int) $row['id']
        ), ARRAY_A );
        $ids = array_map( 'absint', wp_list_pluck( (array) $items, 'id' ) );
        $options_by_item = [];
        if ( $ids ) {
            $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $options = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_item_options WHERE item_id IN ({$placeholders}) ORDER BY sort_order ASC,id ASC",
                ...$ids
            ), ARRAY_A );
            foreach ( (array) $options as $option ) $options_by_item[ (int) $option['item_id'] ][] = $this->normalize_option( $option );
        }
        foreach ( $items as &$item ) {
            $item['id'] = (int) $item['id'];
            $item['assessment_id'] = (int) $item['assessment_id'];
            $item['points'] = (float) $item['points'];
            $item['sort_order'] = (int) $item['sort_order'];
            $item['settings'] = $this->decode_object( $item['settings'] ?? '' );
            $item['options'] = $options_by_item[ $item['id'] ] ?? [];
        }
        unset( $item );
        $row = $this->normalize_assessment_summary( $row );
        $row['settings'] = $this->decode_object( $row['settings'] ?? '' );
        $row['items'] = $items;
        $row['points_possible'] = array_sum( array_map( static function( $item ) { return (float) $item['points']; }, $items ) );
        return $row;
    }

    private function normalize_assessment_summary( array $row ) {
        foreach ( [ 'id', 'course_id', 'draft_revision', 'published_revision_id', 'sort_order', 'created_by', 'item_count', 'placement_count', 'attempt_count' ] as $key ) {
            if ( array_key_exists( $key, $row ) ) $row[ $key ] = (int) $row[ $key ];
        }
        if ( array_key_exists( 'points_possible', $row ) ) $row['points_possible'] = (float) $row['points_possible'];
        if ( array_key_exists( 'settings', $row ) ) $row['settings'] = $this->decode_object( $row['settings'] );
        return $row;
    }

    private function normalize_placement( array $row ) {
        foreach ( [ 'id', 'course_id', 'assessment_id', 'scope_id', 'sort_order', 'config_revision', 'created_by', 'draft_revision', 'published_revision_id', 'attempt_count' ] as $key ) {
            if ( array_key_exists( $key, $row ) ) $row[ $key ] = (int) $row[ $key ];
        }
        $row['required'] = ! empty( $row['required'] );
        $row['attempt_policy_override'] = $this->decode_object( $row['attempt_policy_override'] ?? '' );
        return $row;
    }

    private function normalize_option( array $row ) {
        $row['id'] = (int) $row['id'];
        $row['item_id'] = (int) $row['item_id'];
        $row['sort_order'] = (int) $row['sort_order'];
        $row['is_correct'] = ! empty( $row['is_correct'] );
        $row['score_value'] = (float) $row['score_value'];
        return $row;
    }

    private function normalize_revision( array $row ) {
        foreach ( [ 'id', 'assessment_id', 'revision_number', 'author_user_id' ] as $key ) $row[ $key ] = (int) $row[ $key ];
        $row['checksum_valid'] = hash_equals( (string) $row['checksum'], hash( 'sha256', (string) $row['payload'] ) );
        $row['assessment'] = json_decode( (string) $row['payload'], true );
        unset( $row['payload'] );
        return $row;
    }

    private function decode_object( $value ) {
        // Hydration first normalizes the summary row, which already decodes
        // settings. Accept that normalized value so a second decode cannot
        // erase valid assessment configuration or emit an array conversion
        // warning.
        if ( is_array( $value ) ) return $value;
        $decoded = json_decode( (string) $value, true );
        return is_array( $decoded ) ? $decoded : [];
    }
}
