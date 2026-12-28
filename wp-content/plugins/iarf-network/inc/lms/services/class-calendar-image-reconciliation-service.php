<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Reconcile public LMS images onto already-bound Calendar events. */
final class IARF_LMS_Calendar_Image_Reconciliation_Service {
    private static $booted = false;

    /** Register the post-publication hook and the scoped WP-CLI command. */
    public static function boot() {
        if ( self::$booted ) return;
        self::$booted = true;

        add_action( 'iarf_lms_course_revision_published', [ __CLASS__, 'handle_published' ], 20, 2 );
        if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
            WP_CLI::add_command( 'iarf-lms calendar-images', [ __CLASS__, 'cli' ] );
        }
    }

    /**
     * Hook adapter. Calendar image failures never roll back a committed publication.
     *
     * @param mixed $course_id Published course ID.
     * @param mixed $revision_id Published revision ID.
     * @return void
     */
    public static function handle_published( $course_id, $revision_id ) {
        $normalized_course_id = self::positive_id( $course_id );
        $normalized_revision_id = self::positive_id( $revision_id );
        $receipt = null;
        $failure_code = '';

        try {
            $result = self::reconcile( $normalized_course_id, $normalized_revision_id, true );
            if ( is_wp_error( $result ) ) {
                $failure_code = self::safe_error_code( $result->get_error_code() );
                $receipt = self::error_receipt( $normalized_course_id, $normalized_revision_id, $failure_code );
            } else {
                $receipt = $result;
                if ( empty( $receipt['success'] ) ) {
                    $failure_code = self::first_error_code( $receipt );
                }
            }
        } catch ( Throwable $error ) {
            $failure_code = 'calendar_image_reconciliation_failed';
            $receipt = self::error_receipt( $normalized_course_id, $normalized_revision_id, $failure_code );
        }

        try {
            update_option(
                'iarf_lms_calendar_image_reconciliation_' . $normalized_course_id,
                $receipt,
                false
            );
        } catch ( Throwable $error ) {
            $failure_code = 'calendar_image_receipt_write_failed';
        }

        if ( '' !== $failure_code ) self::log_failure( $failure_code );
    }

    /**
     * Plan or apply image-only reconciliation for one exact published revision.
     *
     * @param mixed $course_id Course ID.
     * @param mixed $expected_published_revision_id Expected current published revision ID.
     * @param bool  $write Whether to write the matching Calendar image columns.
     * @return array|WP_Error Safe receipt or a generic failure.
     */
    public static function reconcile( $course_id, $expected_published_revision_id, $write = false ) {
        $course_id = self::positive_id( $course_id );
        $expected_published_revision_id = self::positive_id( $expected_published_revision_id );
        if ( $course_id < 1 || $expected_published_revision_id < 1 ) {
            return new WP_Error( 'calendar_image_reconciliation_invalid_arguments', 'Positive course and published revision IDs are required.' );
        }

        $receipt = self::new_receipt( $course_id, $expected_published_revision_id, ! $write );
        $published = self::read_published_snapshot( $course_id, $expected_published_revision_id );
        if ( is_wp_error( $published ) ) return $published;
        if ( null === $published ) {
            self::record_skip( $receipt, 0, 'published_revision_mismatch', true );
            return $receipt;
        }
        if ( false === $published ) {
            self::record_skip( $receipt, 0, 'published_snapshot_invalid', true );
            return $receipt;
        }

        $snapshot = $published['snapshot'];
        $cache_bumped = false;
        foreach ( $snapshot['syllabus'] as $item ) {
            if ( ! self::is_root_calendar_item( $item ) ) continue;

            $event_id = self::positive_id( $item['calendar_event_id'] ?? null );
            if ( $event_id < 1 ) continue;
            $item_id = self::positive_id( $item['id'] ?? null );
            if ( $item_id < 1 ) {
                self::record_skip( $receipt, $event_id, 'invalid_published_item', true );
                continue;
            }

            $event = self::read_event( $event_id );
            if ( is_wp_error( $event ) ) return $event;
            if ( null === $event ) {
                self::record_skip( $receipt, $event_id, 'bound_event_missing', true );
                continue;
            }
            if ( ! self::event_matches_item( $event, $course_id, $item_id, $event_id ) ) {
                self::record_skip( $receipt, $event_id, 'bound_event_mismatch', true );
                continue;
            }

            if ( ! class_exists( 'IARF_LMS_Published_Calendar_Image_Service' ) ) {
                self::record_skip( $receipt, $event_id, 'image_resolver_unavailable', true );
                continue;
            }

            try {
                $resolved = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( $event );
            } catch ( Throwable $error ) {
                $resolved = null;
            }
            if ( ! is_array( $resolved ) ) {
                self::record_skip( $receipt, $event_id, 'published_image_unresolved', true );
                continue;
            }
            if ( ! empty( $resolved['review_required'] ) ) {
                self::record_skip( $receipt, $event_id, 'legacy_image_unresolved', false );
                continue;
            }

            $desired = self::desired_image( $resolved );
            if ( is_wp_error( $desired ) ) {
                self::record_skip( $receipt, $event_id, 'published_image_invalid', true );
                continue;
            }

            $old_image_id = self::nullable_nonnegative_id( self::event_value( $event, 'image_id' ) );
            $old_image_url = self::nullable_string( self::event_value( $event, 'image_url' ) );
            $source_revision = self::nullable_string( self::event_value( $event, 'source_revision' ) );
            $root_recurrence_id = self::nullable_string( self::event_value( $event, 'recurrence_id' ) );
            if ( false === $old_image_id || false === $old_image_url || false === $source_revision || false === $root_recurrence_id ) {
                self::record_skip( $receipt, $event_id, 'bound_event_state_invalid', true );
                continue;
            }

            $recurrence_id = self::recurrence_id( $root_recurrence_id );
            $receipt['planned']++;
            if ( ! $write ) {
                self::record_item( $receipt, $event_id, 'dry_run', false );
                continue;
            }

            $updated_rows = self::update_series_images(
                $course_id,
                $expected_published_revision_id,
                $event_id,
                $item_id,
                $source_revision,
                $root_recurrence_id,
                $recurrence_id,
                $old_image_id,
                $old_image_url,
                $desired['image_id'],
                $desired['image_url']
            );
            if ( is_wp_error( $updated_rows ) ) return $updated_rows;

            if ( $updated_rows > 0 ) {
                $receipt['updated']++;
                self::record_item( $receipt, $event_id, 'updated', false, $updated_rows );
                if ( ! $cache_bumped && function_exists( 'iarf_cal_bump_public_cache_version' ) ) {
                    iarf_cal_bump_public_cache_version();
                    $cache_bumped = true;
                }
                continue;
            }

            $classification = self::classify_zero_update(
                $course_id,
                $expected_published_revision_id,
                $event_id,
                $item_id,
                $source_revision,
                $root_recurrence_id,
                $desired
            );
            if ( is_wp_error( $classification ) ) return $classification;
            if ( 'already_current' === $classification ) {
                self::record_item( $receipt, $event_id, 'already_current', false, 0 );
            } else {
                self::record_skip( $receipt, $event_id, $classification, true );
            }
        }

        $receipt['success'] = empty( $receipt['errors'] );
        return $receipt;
    }

    /**
     * Scoped CLI entry point. A write requires both explicit scope and capability.
     *
     * @param array $args Positional CLI arguments.
     * @param array $assoc_args Named CLI arguments.
     * @return void
     */
    public static function cli( $args, $assoc_args ) {
        unset( $args );
        $course_id = self::positive_id( $assoc_args['course-id'] ?? null );
        $revision_id = self::positive_id( $assoc_args['revision-id'] ?? null );
        $write = ! empty( $assoc_args['write'] );

        if ( $course_id < 1 || $revision_id < 1 ) {
            WP_CLI::error( 'Both --course-id and --revision-id are required and must be positive.' );
            return;
        }
        if ( $write && ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) ) {
            WP_CLI::error( 'Calendar image writes require manage_options.' );
            return;
        }

        $result = self::reconcile( $course_id, $revision_id, $write );
        if ( is_wp_error( $result ) ) {
            WP_CLI::error( 'Calendar image reconciliation could not complete.' );
            return;
        }

        WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
        if ( empty( $result['success'] ) ) WP_CLI::error( 'Calendar image reconciliation reported conflicts or skipped bound events.' );
    }

    /** @return array<string, mixed> */
    private static function new_receipt( $course_id, $revision_id, $dry_run ) {
        return [
            'course_id' => (int) $course_id,
            'published_revision_id' => (int) $revision_id,
            'dry_run' => (bool) $dry_run,
            'planned' => 0,
            'updated' => 0,
            'skipped' => 0,
            'success' => true,
            'errors' => [],
            'items' => [],
        ];
    }

    /** @return array<string, mixed> */
    private static function error_receipt( $course_id, $revision_id, $error_code ) {
        $receipt = self::new_receipt( $course_id, $revision_id, false );
        self::record_skip( $receipt, 0, $error_code, true );
        return $receipt;
    }

    /** @param array<string, mixed> $receipt */
    private static function record_skip( &$receipt, $event_id, $reason, $is_error ) {
        $receipt['skipped']++;
        self::record_item( $receipt, $event_id, $reason, $is_error );
    }

    /** @param array<string, mixed> $receipt */
    private static function record_item( &$receipt, $event_id, $reason, $is_error, $rows_updated = null ) {
        $item = [ 'calendar_event_id' => (int) $event_id, 'reason' => (string) $reason ];
        if ( null !== $rows_updated ) $item['rows_updated'] = (int) $rows_updated;
        $receipt['items'][] = $item;
        if ( $is_error ) {
            $receipt['errors'][] = self::safe_error_code( $reason );
            $receipt['success'] = false;
        }
    }

    /** @return array<string, mixed>|false|null|WP_Error */
    private static function read_published_snapshot( $course_id, $revision_id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT c.id AS course_id, c.status, c.published_revision_id, r.id AS revision_id, r.course_id AS revision_course_id, r.revision_state, r.payload, r.checksum
             FROM %i AS c
             INNER JOIN %i AS r ON r.id = c.published_revision_id AND r.course_id = c.id
             WHERE c.id = %d AND c.status = \'published\' AND c.published_revision_id = %d AND r.id = %d AND r.revision_state = \'published\'',
            [ $wpdb->prefix . 'iarf_lms_courses', $wpdb->prefix . 'iarf_lms_course_revisions', (int) $course_id, (int) $revision_id, (int) $revision_id ]
        ), ARRAY_A );
        if ( self::database_error( $wpdb ) ) return self::database_failure();
        if ( ! is_array( $row ) ) return null;

        if ( (int) ( $row['course_id'] ?? 0 ) !== (int) $course_id
            || (int) ( $row['revision_course_id'] ?? 0 ) !== (int) $course_id
            || (int) ( $row['revision_id'] ?? 0 ) !== (int) $revision_id
            || (int) ( $row['published_revision_id'] ?? 0 ) !== (int) $revision_id
            || 'published' !== (string) ( $row['status'] ?? '' )
            || 'published' !== (string) ( $row['revision_state'] ?? '' )
        ) {
            return false;
        }

        $payload = $row['payload'] ?? null;
        $checksum = $row['checksum'] ?? null;
        if ( ! is_string( $payload ) || '' === $payload || ! is_string( $checksum )
            || ! preg_match( '/\A[a-f0-9]{64}\z/i', $checksum )
            || ! hash_equals( strtolower( $checksum ), hash( 'sha256', $payload ) )
        ) {
            return false;
        }

        $snapshot = json_decode( $payload, true );
        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $snapshot )
            || ! isset( $snapshot['course'] ) || ! is_array( $snapshot['course'] )
            || self::positive_id( $snapshot['course']['id'] ?? null ) !== (int) $course_id
            || ! isset( $snapshot['syllabus'] ) || ! is_array( $snapshot['syllabus'] )
        ) {
            return false;
        }
        foreach ( $snapshot['syllabus'] as $row_item ) {
            if ( ! is_array( $row_item ) ) return false;
        }

        return [ 'snapshot' => $snapshot ];
    }

    /** @return object|array|null|WP_Error */
    private static function read_event( $event_id ) {
        if ( ! class_exists( 'IARF_Cal_Database' ) ) return null;
        try {
            $event = IARF_Cal_Database::get_event( (int) $event_id );
        } catch ( Throwable $error ) {
            return self::database_failure();
        }
        if ( is_wp_error( $event ) ) return self::database_failure();
        return is_object( $event ) || is_array( $event ) ? $event : null;
    }

    private static function is_root_calendar_item( array $item ) {
        return self::is_zero( $item['parent_id'] ?? null ) && ! empty( $item['publish_to_calendar'] );
    }

    private static function event_matches_item( $event, $course_id, $item_id, $event_id ) {
        return self::positive_id( self::event_value( $event, 'id' ) ) === (int) $event_id
            && 'iarf_lms' === (string) self::event_value( $event, 'source_type' )
            && self::positive_id( self::event_value( $event, 'source_id' ) ) === (int) $course_id
            && self::positive_id( self::event_value( $event, 'source_sub_id' ) ) === (int) $item_id;
    }

    /** @return array<string, mixed>|WP_Error */
    private static function desired_image( array $resolved ) {
        $image_id = self::nonnegative_id( $resolved['image_id'] ?? null );
        $image_url = $resolved['image_url'] ?? null;
        if ( null === $image_id || ! is_string( $image_url ) ) {
            return new WP_Error( 'calendar_image_projection_invalid', 'Invalid image projection.' );
        }
        if ( $image_id > 0 ) return [ 'image_id' => $image_id, 'image_url' => '' ];
        if ( '' === $image_url ) return [ 'image_id' => 0, 'image_url' => '' ];
        if ( ! self::is_canonical_public_url( $image_url ) ) {
            return new WP_Error( 'calendar_image_projection_invalid', 'Invalid image projection.' );
        }
        return [ 'image_id' => 0, 'image_url' => $image_url ];
    }

    private static function is_canonical_public_url( $url ) {
        if ( '' === $url || preg_match( '/[\x00-\x20\x7f]/', $url ) ) return false;
        $parts = parse_url( $url );
        if ( ! is_array( $parts ) ) return false;
        $query = [];
        if ( isset( $parts['query'] ) ) parse_str( $parts['query'], $query );
        // Public Network routes carry generations and an optional content hash.
        // Viewer grants and signatures never belong in a stored public binding.
        foreach ( $query as $key => $value ) {
            if ( ! in_array( strtolower( (string) $key ), [ 'policy', 'v', 'hash', 'rest_route' ], true ) || ! is_string( $value ) ) return false;
        }
        return in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true )
            && '' !== (string) ( $parts['host'] ?? '' )
            && ! isset( $parts['user'] )
            && ! isset( $parts['pass'] )
            && ! isset( $parts['fragment'] );
    }

    /**
     * Apply one guarded Calendar image update to a root and its exact children/recurrence.
     *
     * @return int|WP_Error Number of changed Calendar rows or a generic database error.
     */
    private static function update_series_images( $course_id, $revision_id, $event_id, $item_id, $source_revision, $root_recurrence_id, $recurrence_id, $old_image_id, $old_image_url, $image_id, $image_url ) {
        global $wpdb;
        $source_root_predicate = self::nullable_predicate( 'root_guard.source_revision', $source_revision, $source_root_values );
        $source_event_predicate = self::nullable_predicate( 'e.source_revision', $source_revision, $source_event_values );
        $root_recurrence_predicate = self::nullable_predicate( 'root_guard.recurrence_id', $root_recurrence_id, $root_recurrence_values );
        $old_image_id_predicate = self::nullable_predicate( 'root_guard.image_id', $old_image_id, $old_image_id_values, '%d' );
        $old_url_predicate = self::nullable_predicate( 'root_guard.image_url', $old_image_url, $old_url_values );

        $series_scope = '(e.id = root_guard.id OR (e.parent_id = root_guard.id';
        $series_values = [];
        if ( '' !== $recurrence_id ) {
            $series_scope .= ' AND e.recurrence_id = %s) OR e.recurrence_id = %s';
            $series_values[] = $recurrence_id;
            $series_values[] = $recurrence_id;
        } else {
            $series_scope .= ')';
        }
        $series_scope .= ')';

        $query = 'UPDATE %i AS e
            INNER JOIN %i AS root_guard ON root_guard.id = %d
            INNER JOIN %i AS c ON c.id = %d
            INNER JOIN %i AS r ON r.id = c.published_revision_id AND r.course_id = c.id
            SET e.image_id = %d, e.image_url = %s, e.updated_at = e.updated_at
            WHERE c.status = \'published\' AND c.published_revision_id = %d AND r.revision_state = \'published\'
              AND root_guard.source_type = %s AND root_guard.source_id = %d AND root_guard.source_sub_id = %d
              AND ' . $source_root_predicate . '
              AND ' . $root_recurrence_predicate . '
              AND ' . $old_image_id_predicate . ' AND ' . $old_url_predicate . '
              AND e.source_type = %s AND e.source_id = %d AND e.source_sub_id = %d
              AND ' . $source_event_predicate . '
              AND ' . $series_scope;
        $values = array_merge(
            [
                $wpdb->prefix . 'iarf_cal_events',
                $wpdb->prefix . 'iarf_cal_events',
                (int) $event_id,
                $wpdb->prefix . 'iarf_lms_courses',
                (int) $course_id,
                $wpdb->prefix . 'iarf_lms_course_revisions',
                (int) $image_id,
                (string) $image_url,
                (int) $revision_id,
                'iarf_lms',
                (int) $course_id,
                (int) $item_id,
            ],
            $source_root_values,
            $root_recurrence_values,
            $old_image_id_values,
            $old_url_values,
            [ 'iarf_lms', (int) $course_id, (int) $item_id ],
            $source_event_values,
            $series_values
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Private builder combines fixed predicates only; identifiers and values are all bound in this prepare call.
        $result = $wpdb->query( $wpdb->prepare( $query, $values ) );
        if ( false === $result || self::database_error( $wpdb ) ) return self::database_failure();
        return (int) $result;
    }

    /** @return string SQL predicate; values are returned separately for prepare(). */
    private static function nullable_predicate( $column, $value, &$values, $placeholder = '%s' ) {
        if ( null === $value ) {
            $values = [];
            return $column . ' IS NULL';
        }
        $values = [ $value ];
        return $column . ' = ' . $placeholder;
    }

    /** @return string|WP_Error */
    private static function classify_zero_update( $course_id, $revision_id, $event_id, $item_id, $source_revision, $root_recurrence_id, array $desired ) {
        $current = self::read_current_publication_state( $course_id );
        if ( is_wp_error( $current ) ) return $current;
        if ( ! is_array( $current ) || 'published' !== $current['status'] || (int) $current['published_revision_id'] !== (int) $revision_id || 'published' !== $current['revision_state'] ) {
            return 'published_revision_changed';
        }

        $event = self::read_event( $event_id );
        if ( is_wp_error( $event ) ) return $event;
        if ( null === $event || ! self::event_matches_item( $event, $course_id, $item_id, $event_id ) ) return 'bound_event_changed';
        if ( self::nullable_string( self::event_value( $event, 'source_revision' ) ) !== $source_revision ) return 'source_revision_changed';
        if ( self::nullable_string( self::event_value( $event, 'recurrence_id' ) ) !== $root_recurrence_id ) return 'recurrence_changed';
        if ( self::nonnegative_id( self::event_value( $event, 'image_id' ) ) === $desired['image_id']
            && self::event_value( $event, 'image_url' ) === $desired['image_url']
        ) {
            return 'already_current';
        }
        return 'root_image_changed';
    }

    /** @return array<string, mixed>|null|WP_Error */
    private static function read_current_publication_state( $course_id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT c.status, c.published_revision_id, r.revision_state
             FROM %i AS c
             LEFT JOIN %i AS r ON r.id = c.published_revision_id AND r.course_id = c.id
             WHERE c.id = %d',
            [ $wpdb->prefix . 'iarf_lms_courses', $wpdb->prefix . 'iarf_lms_course_revisions', (int) $course_id ]
        ), ARRAY_A );
        if ( self::database_error( $wpdb ) ) return self::database_failure();
        return is_array( $row ) ? $row : null;
    }

    private static function database_error( $wpdb ) {
        return isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error;
    }

    /** @return WP_Error */
    private static function database_failure() {
        return new WP_Error( 'calendar_image_reconciliation_failed', 'Calendar image reconciliation could not complete.' );
    }

    private static function event_value( $event, $field ) {
        if ( is_array( $event ) ) return $event[ $field ] ?? null;
        if ( is_object( $event ) ) return $event->{$field} ?? null;
        return null;
    }

    private static function positive_id( $value ) {
        $integer = self::nonnegative_id( $value );
        return null === $integer || $integer < 1 ? 0 : $integer;
    }

    private static function nonnegative_id( $value ) {
        if ( is_int( $value ) ) return $value >= 0 ? $value : null;
        if ( ! is_string( $value ) || ! preg_match( '/\A\d+\z/', $value ) ) return null;
        $integer = filter_var( $value, FILTER_VALIDATE_INT );
        return false === $integer || $integer < 0 ? null : (int) $integer;
    }

    /** @return int|null|false Null is a valid database NULL; false is malformed. */
    private static function nullable_nonnegative_id( $value ) {
        if ( null === $value ) return null;
        $integer = self::nonnegative_id( $value );
        return null === $integer ? false : $integer;
    }

    private static function is_zero( $value ) {
        return 0 === $value || '0' === $value;
    }

    /** @return string|null|false False signals an invalid non-string database value. */
    private static function nullable_string( $value ) {
        return null === $value ? null : ( is_string( $value ) ? $value : false );
    }

    private static function recurrence_id( $value ) {
        return is_string( $value ) && '' !== trim( $value ) ? $value : '';
    }

    private static function safe_error_code( $code ) {
        $code = strtolower( (string) $code );
        return preg_match( '/\A[a-z0-9_]{1,80}\z/', $code ) ? $code : 'calendar_image_reconciliation_failed';
    }

    private static function first_error_code( array $receipt ) {
        $errors = $receipt['errors'] ?? [];
        return is_array( $errors ) && isset( $errors[0] ) ? self::safe_error_code( $errors[0] ) : 'calendar_image_reconciliation_failed';
    }

    private static function log_failure( $code ) {
        error_log( '[IARF LMS] Calendar image reconciliation failed: ' . self::safe_error_code( $code ) );
    }
}
