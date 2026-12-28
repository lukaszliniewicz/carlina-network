<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Stable, public LMS permalinks.
 *
 * Database IDs remain the canonical identifiers for REST writes and internal
 * relationships. Slugs are immutable public identifiers: title edits do not
 * break links, while legacy numeric browser URLs are permanently redirected.
 */
class IARF_LMS_Permalink_Service {
    private const COURSE_RESERVED = [ 'create' ];
    private const SESSION_RESERVED = [ 'materials' ];

    public static function register_hooks() {
        add_action( 'template_redirect', [ __CLASS__, 'redirect_legacy_request' ], 1 );
    }

    public static function base_slug( $value, $fallback = 'item' ) {
        $slug = sanitize_title( wp_strip_all_tags( (string) $value ) );
        $fallback = sanitize_title( (string) $fallback ) ?: 'item';

        // Purely numeric slugs are deliberately avoided so a public slug can
        // never be confused with the backwards-compatible database ID route.
        if ( '' === $slug ) {
            $slug = $fallback;
        } elseif ( ctype_digit( $slug ) ) {
            $slug = $fallback . '-' . $slug;
        }

        $slug = self::truncate_slug( $slug, 170 );
        return '' !== $slug ? $slug : $fallback;
    }

    public static function unique_course_slug( $title, $exclude_id = 0 ) {
        global $wpdb;
        $base = self::base_slug( $title, 'course' );
        if ( in_array( $base, self::COURSE_RESERVED, true ) ) {
            $base = 'course-' . $base;
        }

        return self::unique_slug(
            $base,
            function( $candidate ) use ( $wpdb, $exclude_id ) {
                $found = $wpdb->get_var( $wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}iarf_lms_courses WHERE slug = %s LIMIT 1",
                    $candidate
                ) );
                return $found && (int) $found !== (int) $exclude_id;
            }
        );
    }

    public static function unique_syllabus_slug( $course_id, $title, $exclude_id = 0 ) {
        global $wpdb;
        $base = self::base_slug( $title, 'session' );
        if ( in_array( $base, self::SESSION_RESERVED, true ) ) {
            $base = 'session-' . $base;
        }

        return self::unique_slug(
            $base,
            function( $candidate ) use ( $wpdb, $course_id, $exclude_id ) {
                $found = $wpdb->get_var( $wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d AND slug = %s LIMIT 1",
                    (int) $course_id,
                    $candidate
                ) );
                return $found && (int) $found !== (int) $exclude_id;
            }
        );
    }

    private static function unique_slug( $base, $is_taken ) {
        $candidate = $base;
        $suffix = 2;
        while ( $is_taken( $candidate ) ) {
            $suffix_text = '-' . $suffix++;
            $candidate = self::truncate_slug( $base, 170 - strlen( $suffix_text ) ) . $suffix_text;
        }
        return $candidate;
    }

    private static function truncate_slug( $slug, $length ) {
        if ( function_exists( '_truncate_post_slug' ) ) {
            return trim( _truncate_post_slug( (string) $slug, (int) $length ), '-' );
        }
        $slug = substr( (string) $slug, 0, (int) $length );
        // Avoid leaving a partial percent-escape in lightweight test/runtime
        // environments where WordPress's multibyte-aware helper is absent.
        $slug = preg_replace( '/%(?:[0-9a-f])?$/i', '', $slug );
        return trim( (string) $slug, '-' );
    }

    /**
     * Idempotently assign missing slugs after the nullable schema columns have
     * been installed. Existing slugs are never regenerated from edited titles.
     */
    public static function backfill_missing_slugs() {
        global $wpdb;
        $counts = [ 'courses' => 0, 'sessions' => 0 ];

        $courses = $wpdb->get_results(
            "SELECT id, title FROM {$wpdb->prefix}iarf_lms_courses WHERE slug IS NULL OR slug = '' ORDER BY id ASC"
        );
        foreach ( (array) $courses as $course ) {
            $slug = self::unique_course_slug( $course->title, (int) $course->id );
            $updated = $wpdb->update(
                $wpdb->prefix . 'iarf_lms_courses',
                [ 'slug' => $slug, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ],
                [ 'id' => (int) $course->id ],
                [ '%s', '%s' ],
                [ '%d' ]
            );
            if ( false === $updated ) {
                return new WP_Error( 'course_slug_migration_failed', 'Could not assign a stable course slug.', [ 'course_id' => (int) $course->id ] );
            }
            $counts['courses']++;
        }

        $sessions = $wpdb->get_results(
            "SELECT id, course_id, title FROM {$wpdb->prefix}iarf_lms_syllabus WHERE slug IS NULL OR slug = '' ORDER BY course_id ASC, id ASC"
        );
        foreach ( (array) $sessions as $session ) {
            $slug = self::unique_syllabus_slug( (int) $session->course_id, $session->title, (int) $session->id );
            $updated = $wpdb->update(
                $wpdb->prefix . 'iarf_lms_syllabus',
                [ 'slug' => $slug ],
                [ 'id' => (int) $session->id ],
                [ '%s' ],
                [ '%d' ]
            );
            if ( false === $updated ) {
                return new WP_Error( 'session_slug_migration_failed', 'Could not assign a stable session slug.', [ 'syllabus_id' => (int) $session->id ] );
            }
            $counts['sessions']++;
        }

        return $counts;
    }

    public static function resolve_course( $identifier ) {
        global $wpdb;
        $identifier = rawurldecode( trim( (string) $identifier ) );
        if ( '' === $identifier ) return null;

        if ( ctype_digit( $identifier ) ) {
            return $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
                (int) $identifier
            ) );
        }

        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE slug = %s",
            sanitize_title( $identifier )
        ) );
    }

    public static function resolve_syllabus( $course_id, $identifier ) {
        global $wpdb;
        $identifier = rawurldecode( trim( (string) $identifier ) );
        if ( '' === $identifier ) return null;

        if ( ctype_digit( $identifier ) ) {
            return $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d AND id = %d",
                (int) $course_id,
                (int) $identifier
            ) );
        }

        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d AND slug = %s",
            (int) $course_id,
            sanitize_title( $identifier )
        ) );
    }

    public static function course_path( $course, $tab = '', $session = null ) {
        if ( ! is_object( $course ) ) $course = self::resolve_course( $course );
        if ( ! $course || empty( $course->slug ) ) return '';

        $path = '/network/courses/' . self::path_segment( $course->slug );
        $tab = sanitize_key( (string) $tab );
        if ( 'about' === $tab ) $tab = '';
        if ( '' !== $tab ) $path .= '/' . rawurlencode( $tab );

        if ( null !== $session && '' !== $session ) {
            $session_slug = is_object( $session ) ? ( $session->slug ?? '' ) : (string) $session;
            if ( 'globals' === $session_slug ) $session_slug = 'materials';
            if ( '' !== $session_slug ) $path .= '/' . self::path_segment( $session_slug );
        }

        return trailingslashit( $path );
    }

    /**
     * Encode a stored slug as one path segment.
     *
     * WordPress stores a non-Latin slug already percent-encoded
     * (`sanitize_title()`), so encoding it again produced `%25e6...` URLs.
     * Decoding first makes the segment single-encoded; ASCII slugs are
     * unchanged.
     */
    public static function path_segment( $slug ) {
        return rawurlencode( rawurldecode( (string) $slug ) );
    }

    public static function course_url( $course, $tab = '', $session = null ) {
        $path = self::course_path( $course, $tab, $session );
        return $path ? home_url( $path ) : '';
    }

    /**
     * Convert browser-facing legacy links in a single 301 hop:
     * /courses/71/content/?session=128 -> /courses/course-slug/content/session-slug/
     */
    /**
     * The slug of a session the visitor may read. Managers read the working syllabus; everyone else reads
     * the published snapshot, so a session that is not published is never named by a redirect.
     */
    private static function visible_session_slug( $course, $identifier, $may_manage ) {
        if ( $may_manage ) {
            $row = self::resolve_syllabus( (int) $course->id, $identifier );
            return $row && ! empty( $row->slug ) ? (string) $row->slug : null;
        }
        $snapshot = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( (int) $course->id );
        $identifier = rawurldecode( trim( (string) $identifier ) );
        $is_number = ctype_digit( $identifier );
        $slug = sanitize_title( $identifier );
        foreach ( (array) ( $snapshot['syllabus'] ?? [] ) as $row ) {
            if ( ! is_array( $row ) || '' === (string) ( $row['slug'] ?? '' ) ) continue;
            if ( ( $is_number && (int) ( $row['id'] ?? 0 ) === (int) $identifier ) || (string) $row['slug'] === $slug ) {
                return (string) $row['slug'];
            }
        }
        return null;
    }

    public static function redirect_legacy_request() {
        if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) return;
        $method = strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' );
        if ( ! in_array( $method, [ 'GET', 'HEAD' ], true ) ) return;

        $request_uri = wp_unslash( $_SERVER['REQUEST_URI'] ?? '' );
        $request_path = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
        $courses_path = trailingslashit( (string) wp_parse_url( home_url( '/network/courses/' ), PHP_URL_PATH ) );
        if ( 0 !== strpos( trailingslashit( $request_path ), $courses_path ) ) return;

        $relative = trim( substr( $request_path, strlen( rtrim( $courses_path, '/' ) ) ), '/' );
        if ( '' === $relative ) return;
        $segments = array_values( array_filter( explode( '/', $relative ), 'strlen' ) );
        $identifier = rawurldecode( $segments[0] ?? '' );
        if ( '' === $identifier || 'create' === $identifier ) return;

        $allowed_tabs = [ '', 'about', 'edit', 'content', 'contributors', 'students', 'discussion', 'notifications' ];
        $requested_tab = sanitize_key( $segments[1] ?? '' );
        if ( ! in_array( $requested_tab, $allowed_tabs, true ) ) return;
        if ( ( 'content' === $requested_tab && count( $segments ) > 3 ) || ( 'content' !== $requested_tab && count( $segments ) > 2 ) ) return;

        $course = self::resolve_course( $identifier );
        if ( ! $course || empty( $course->slug ) ) return;
        // A numbered link the visitor may not open gets no redirect, so the title it names stays private.
        $viewer_id = get_current_user_id();
        $policy_course = IARF_LMS_Access_Policy::course( (int) $course->id );
        if ( ! $policy_course || ! IARF_LMS_Access_Policy::can_view_overview( $policy_course, $viewer_id ) ) return;
        $may_manage = IARF_LMS_Access_Policy::can_manage( $policy_course, $viewer_id );

        $tab = $requested_tab;
        $session = $segments[2] ?? null;
        if ( 'about' === $tab ) $tab = '';

        $query = [];
        $query_string = (string) wp_parse_url( $request_uri, PHP_URL_QUERY );
        if ( '' !== $query_string ) parse_str( $query_string, $query );

        if ( 'content' === $tab ) {
            $legacy_session = isset( $query['session'] ) && is_scalar( $query['session'] )
                ? (string) $query['session']
                : '';
            if ( '' === (string) $session && '' !== $legacy_session ) $session = $legacy_session;
            unset( $query['session'] );

            if ( 'globals' === $session || 'materials' === $session ) {
                $session = 'materials';
            } elseif ( null !== $session && '' !== $session ) {
                $visible_session = self::visible_session_slug( $course, $session, $may_manage );
                if ( null !== $visible_session ) {
                    $session = $visible_session;
                } elseif ( ! $may_manage ) {
                    return;
                }
            }
        } else {
            $session = null;
        }

        $canonical_path = self::course_path( $course, $tab, $session );
        if ( ! $canonical_path ) return;
        $target = home_url( $canonical_path );
        if ( $query ) $target = add_query_arg( $query, $target );

        $current = home_url( $request_path );
        if ( $query_string ) $current .= '?' . $query_string;
        // Compare decoded forms: browsers may send `%e6` where the canonical
        // path has `%E6`, and that difference alone is not worth a redirect.
        if ( rawurldecode( untrailingslashit( $current ) ) === rawurldecode( untrailingslashit( $target ) ) ) return;

        wp_safe_redirect( $target, 301, 'iarf-network' );
        exit;
    }
}
