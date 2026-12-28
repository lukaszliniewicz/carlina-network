<?php
/**
 * Numbered course links name only what the visitor may see.
 *
 * A numbered link to a course the visitor may not open gets no redirect, and a
 * session outside the published snapshot is never named for a visitor who may not
 * read it. Managers still follow the working titles.
 *
 * @package IARF_Network
 */

declare(strict_types=1);
function iarf_network_name(): string { return 'IARF Network'; }

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class Legacy_Link_Redirect extends RuntimeException {
	public function __construct( public string $target ) {
		parent::__construct( $target );
	}
}

function is_admin(): bool { return false; }
function wp_doing_ajax(): bool { return false; }
function wp_unslash( $value ) { return $value; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function home_url( $path = '' ): string { return 'https://iarf.test' . $path; }
function trailingslashit( $value ): string { return rtrim( (string) $value, '/' ) . '/'; }
function untrailingslashit( $value ): string { return rtrim( (string) $value, '/' ); }
function sanitize_key( $value ): string { return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function sanitize_title( $value ): string { return trim( strtolower( (string) preg_replace( '/[^a-z0-9]+/i', '-', (string) $value ) ), '-' ); }
function add_query_arg( $args, $url ): string { return $url . '?' . http_build_query( $args ); }
function wp_safe_redirect( $url, $status = 302, $source = '' ): bool { throw new Legacy_Link_Redirect( (string) $url ); }
function get_current_user_id(): int { return (int) $GLOBALS['legacy_viewer_id']; }

/** Answers the two lookups the redirect makes, from the rows the scenario sets. */
final class Legacy_Link_DB {
	public string $prefix = 'wp_';

	public function prepare( string $query, ...$args ): string {
		return (string) json_encode( [ 'q' => $query, 'a' => $args ] );
	}

	public function get_row( string $encoded ): ?object {
		$call  = json_decode( $encoded, true );
		$query = (string) $call['q'];
		$args  = (array) $call['a'];
		if ( str_contains( $query, 'iarf_lms_courses' ) ) {
			foreach ( $GLOBALS['legacy_courses'] as $row ) {
				if ( str_contains( $query, 'id = %d' ) && (int) $row->id === (int) $args[0] ) return $row;
				if ( str_contains( $query, 'slug = %s' ) && $row->slug === $args[0] ) return $row;
			}
			return null;
		}
		foreach ( $GLOBALS['legacy_sessions'] as $row ) {
			if ( (int) $row->course_id !== (int) $args[0] ) continue;
			if ( str_contains( $query, 'id = %d' ) && (int) $row->id === (int) $args[1] ) return $row;
			if ( str_contains( $query, 'slug = %s' ) && $row->slug === $args[1] ) return $row;
		}
		return null;
	}
}

/** The access rules the redirect consults: published courses are visible to anyone, the rest to managers. */
final class IARF_LMS_Access_Policy {
	public static function course( $course_id ) {
		foreach ( $GLOBALS['legacy_courses'] as $row ) {
			if ( (int) $row->id === (int) $course_id ) return $row;
		}
		return null;
	}

	public static function can_manage( $course, $user_id, $lock_staff = false ): bool {
		return (bool) $GLOBALS['legacy_viewer_manages'];
	}

	public static function can_view_overview( $course, $user_id ): bool {
		return (bool) $GLOBALS['legacy_viewer_manages'] || 'published' === $course->status;
	}
}

/** The published snapshot the redirect reads sessions from for a visitor who may not manage the course. */
final class IARF_LMS_Publication_Service {
	public function get_published_snapshot( $course_id ) {
		return $GLOBALS['legacy_snapshots'][ (int) $course_id ] ?? null;
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-permalink-service.php';

$GLOBALS['wpdb'] = new Legacy_Link_DB();
$GLOBALS['legacy_courses'] = [
	(object) [ 'id' => 71, 'slug' => 'secret-draft-course', 'status' => 'draft', 'published_revision_id' => 0 ],
	(object) [ 'id' => 72, 'slug' => 'open-course', 'status' => 'published', 'published_revision_id' => 9 ],
];
$GLOBALS['legacy_sessions'] = [
	(object) [ 'id' => 5, 'course_id' => 72, 'slug' => 'week-one', 'title' => 'Week one' ],
	(object) [ 'id' => 6, 'course_id' => 72, 'slug' => 'unpublished-week', 'title' => 'Unpublished week' ],
];
$GLOBALS['legacy_snapshots'] = [
	72 => [ 'syllabus' => [ [ 'id' => 5, 'slug' => 'week-one', 'title' => 'Week one' ] ] ],
];

/** The target the redirect sends the visitor to, or null when it does not redirect. */
function legacy_link_target( string $uri, int $viewer_id, bool $manages ): ?string {
	$GLOBALS['legacy_viewer_id']       = $viewer_id;
	$GLOBALS['legacy_viewer_manages']  = $manages;
	$_SERVER['REQUEST_METHOD']         = 'GET';
	$_SERVER['REQUEST_URI']            = $uri;
	try {
		IARF_LMS_Permalink_Service::redirect_legacy_request();
		return null;
	} catch ( Legacy_Link_Redirect $redirect ) {
		return $redirect->target;
	}
}

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};

$assert( null === legacy_link_target( '/network/courses/71/', 0, false ), 'A signed-out visitor was redirected from a numbered link to an unpublished course, which names its title.' );
$assert( null === legacy_link_target( '/network/courses/72/content/6', 0, false ), 'A signed-out visitor was redirected to a session that is not published, which names its title.' );
$assert( 'https://iarf.test/network/courses/open-course/content/week-one/' === legacy_link_target( '/network/courses/72/content/5', 0, false ), 'A published session was not redirected to its slug.' );
$assert( 'https://iarf.test/network/courses/open-course/' === legacy_link_target( '/network/courses/72/', 0, false ), 'A published course was not redirected to its slug.' );
$assert( null === legacy_link_target( '/network/courses/secret-draft-course/', 0, false ), 'A signed-out visitor was redirected from a draft course slug.' );
$assert( 'https://iarf.test/network/courses/secret-draft-course/' === legacy_link_target( '/network/courses/71/', 1, true ), 'A manager was not redirected from a numbered link to a draft course.' );
$assert( 'https://iarf.test/network/courses/open-course/content/unpublished-week/' === legacy_link_target( '/network/courses/72/content/6', 1, true ), 'A manager was not redirected to a working session.' );

echo "LMS legacy course link checks passed: {$assertion_count}\n";
