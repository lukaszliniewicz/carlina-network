<?php
/**
 * Who sees which course in the catalogue: the course list, course search (hits
 * and totals) and the structured data of the public catalogue, for five
 * viewers and seven course states, and who may read a course page.
 *
 * Each viewer runs in its own PHP process, as a request does, because the
 * structured data keeps its course list for the request. The rows come from the
 * shared catalogue harness, which runs the real list, search and catalogue code
 * over SQLite. The withdrawn course has the row the withdrawal statement leaves
 * behind: status draft, with the published revision kept.
 */

declare( strict_types=1 );

const MATRIX_ROOT = __DIR__ . '/..';

const MATRIX_VIEWERS = array(
	'visitor'       => array( 'id' => 0, 'admin' => false ),
	'member'        => array( 'id' => 40, 'admin' => false ),
	'learner'       => array( 'id' => 41, 'admin' => false ),
	'manager'       => array( 'id' => 30, 'admin' => false ),
	'administrator' => array( 'id' => 50, 'admin' => true ),
);

// Course 11 is a draft, 12 is published and open, 13 is withdrawn, 14 is published for members only,
// 15 is archived without ever being published, 16 is published and then archived, and 17 is published
// with no readable snapshot.
const MATRIX_TITLES = array(
	'draft'            => 'Colloquium draft',
	'published'        => 'Colloquium open',
	'withdrawn'        => 'Colloquium withdrawn',
	'members-only'     => 'Colloquium members',
	'archived-draft'   => 'Colloquium archived draft',
	'archived'         => 'Colloquium archived',
	'unreadable'       => 'Colloquium unreadable',
);

// The course states each viewer may see in the list and in search.
const MATRIX_EXPECTED = array(
	'visitor'       => array( 'published', 'members-only', 'archived' ),
	'member'        => array( 'published', 'members-only', 'archived' ),
	'learner'       => array( 'published', 'members-only', 'archived' ),
	'manager'       => array( 'published', 'members-only', 'archived', 'unreadable' ),
	'administrator' => array( 'draft', 'published', 'withdrawn', 'members-only', 'archived-draft', 'archived', 'unreadable' ),
);

/**
 * The three lifecycle states the matrix adds to the shared seed: an archived course never published, a course
 * published and then archived, and a published course whose revision row is missing.
 */
function matrix_seed_lifecycle_states( Catalogue_Harness_Database $db ): void {
	$p = $db->prefix;
	$courses = array(
		// Archived without ever being published: an unfinished draft put away. Managed by user 30.
		15 => array( 'title' => 'Colloquium archived draft', 'status' => 'archived', 'publication_state' => 'draft', 'access_mode' => 'public', 'manager_user_id' => 30, 'published_revision_id' => 0 ),
		// Published and later archived: the archived course keeps its published revision.
		16 => array( 'title' => 'Colloquium archived', 'status' => 'archived', 'publication_state' => 'published', 'access_mode' => 'public', 'published_revision_id' => 1601 ),
		// Published, but its revision row is missing, so no snapshot can be read. Managed by user 30.
		17 => array( 'title' => 'Colloquium unreadable', 'status' => 'published', 'publication_state' => 'published', 'access_mode' => 'public', 'manager_user_id' => 30, 'published_revision_id' => 1701 ),
	);
	foreach ( $courses as $id => $fields ) {
		$db->seed( "{$p}iarf_lms_courses", array_merge( array(
			'id'            => $id,
			'slug'          => 'course-' . $id,
			'type'          => 'live',
			'instructor_id' => 31,
			'created_at'    => sprintf( '2026-11-%02d 10:00:00', $id - 10 ),
			'updated_at'    => '2026-12-01 10:00:00',
		), $fields ) );
	}
	$db->seed( "{$p}iarf_lms_course_revisions", array(
		'id'               => 1601,
		'course_id'        => 16,
		'content_revision' => 1,
		'revision_state'   => 'published',
		'payload'          => catalogue_harness_payload( 16, array( 'title' => $courses[16]['title'] ), array() ),
		'checksum'         => str_repeat( '0', 64 ),
		'created_at'       => '2026-12-01 10:00:00',
	) );
}

function matrix_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

function matrix_titles( array $states ): array {
	$titles = array();
	foreach ( $states as $state ) {
		$titles[] = MATRIX_TITLES[ $state ];
	}
	sort( $titles );
	return $titles;
}

function matrix_row_title( $row ): string {
	return (string) ( is_array( $row ) ? ( $row['title'] ?? '' ) : ( $row->title ?? '' ) );
}

/** Runs one viewer's requests and prints what it was shown, as one JSON line. */
function matrix_child( string $key ): void {
	$plugin = MATRIX_ROOT . '/wp-content/plugins/iarf-network/';
	require MATRIX_ROOT . '/tests/fixtures/lms-catalogue-sql-harness.php';
	require $plugin . 'inc/lms/services/class-course-service.php';
	require $plugin . 'inc/services/class-search-query.php';
	require $plugin . 'inc/services/class-search-access-context.php';
	require $plugin . 'inc/services/class-search-result.php';
	require $plugin . 'inc/services/class-search-provider.php';
	require $plugin . 'inc/services/class-search-provider-base.php';
	require $plugin . 'inc/services/class-search-provider-courses.php';
	require $plugin . 'inc/lms/services/class-catalogue-header-service.php';
	require $plugin . 'inc/seo-handler.php';
	catalogue_harness_boot();
	$GLOBALS['wpdb'] = new Catalogue_Harness_Database();
	catalogue_harness_seed_matrix( $GLOBALS['wpdb'] );
	matrix_seed_lifecycle_states( $GLOBALS['wpdb'] );

	$viewer = MATRIX_VIEWERS[ $key ];
	catalogue_harness_set_viewer( $viewer['id'], $viewer['admin'] );
	$_SERVER['REQUEST_URI'] = '/network/courses/';

	$list = ( new IARF_Course_Service() )->get_courses( 'catalog', $viewer['id'], array() );
	$hits = ( new IARF_Search_Provider_Courses() )->search(
		IARF_Search_Query::from_values( array( 'term' => 'Colloquium' ) ),
		IARF_Search_Access_Context::current(),
		null
	);
	$document = iarf_lms_filter_non_course_seo_document( array( 'schema' => array() ) );

	$item_names = array();
	foreach ( $document['schema'] as $node ) {
		if ( 'ItemList' === ( $node['@type'] ?? '' ) ) {
			$item_names = array_column( $node['itemListElement'], 'name' );
		}
	}

	// The course page itself: a never-published course that is archived must not be served.
	$archived_draft = ( new IARF_Course_Service() )->get_course( 'course-15', $viewer['id'] );
	$open_course    = ( new IARF_Course_Service() )->get_course( 'course-12', $viewer['id'] );

	echo json_encode( array(
		'list'                => array_map( 'matrix_row_title', (array) $list ),
		'search'              => array_map( 'matrix_row_title', (array) $hits ),
		'search_total'        => count( (array) $hits ),
		'schema_types'        => array_column( $document['schema'], '@type' ),
		'structured_list'     => array_values( $item_names ),
		'archived_draft_page' => is_object( $archived_draft ) && ! is_wp_error( $archived_draft ),
		'open_course_page'    => is_object( $open_course ) && ! is_wp_error( $open_course ),
	) ), "\n";
}

$viewer_argument = null;
foreach ( array_slice( $argv, 1 ) as $argument ) {
	if ( str_starts_with( $argument, '--viewer=' ) ) {
		$viewer_argument = substr( $argument, strlen( '--viewer=' ) );
	}
}

if ( null !== $viewer_argument ) {
	matrix_child( $viewer_argument );
	exit( 0 );
}

$checks = 0;
foreach ( MATRIX_VIEWERS as $key => $viewer ) {
	$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( '--viewer=' . $key ) . ' 2>&1';
	$output  = array();
	$status  = 0;
	exec( $command, $output, $status );
	matrix_assert( 0 === $status, "the {$key} request ran to the end: " . implode( "\n", $output ) );

	$shown = json_decode( (string) end( $output ), true );
	matrix_assert( is_array( $shown ), "the {$key} request answered with its data" );

	$expected = matrix_titles( MATRIX_EXPECTED[ $key ] );

	$list = $shown['list'];
	sort( $list );
	matrix_assert( $expected === $list, "the {$key} list shows " . implode( ', ', $expected ) . ', not ' . implode( ', ', $list ) );
	++$checks;

	$search = $shown['search'];
	sort( $search );
	matrix_assert( $expected === $search, "search shows the {$key} the same courses as the list" );
	matrix_assert( count( $expected ) === (int) $shown['search_total'], "search reports {$key} the same total as its hits" );
	$checks += 2;

	// Managers read their working course through a path this harness does not seed, so only
	// the readers whose page is decided by the published rule are compared here.
	if ( ! in_array( $key, array( 'manager', 'administrator' ), true ) ) {
		matrix_assert( true === $shown['open_course_page'], "the {$key} can read an open published course" );
		matrix_assert( false === $shown['archived_draft_page'], "the {$key} cannot read an archived course that was never published" );
		$checks += 2;
	}

	if ( 0 === $viewer['id'] ) {
		matrix_assert( in_array( 'ItemList', $shown['schema_types'], true ), 'a visitor\'s structured data carries the course list' );
		$structured = $shown['structured_list'];
		sort( $structured );
		matrix_assert( $expected === $structured, 'a visitor\'s structured data lists the same courses as the list' );
		$checks += 2;
	} else {
		matrix_assert(
			array() === array_intersect( array( 'ItemList', 'CollectionPage' ), $shown['schema_types'] ),
			"a signed-in {$key}'s structured data carries no course list"
		);
		++$checks;
	}
}

echo 'Course catalogue access matrix passed (' . $checks . " checks).\n";
