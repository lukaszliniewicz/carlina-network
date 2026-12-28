<?php
/**
 * Canonical course/session contributor photos after legacy image conversion.
 *
 * @package IARF_Network_Tests
 */

// phpcs:disable WordPress.Files.FileName, Universal.Files.SeparateFunctionsFromOO -- Standalone fixture follows repository naming and co-locates its fake and assertions.
declare(strict_types=1);

/**
 * Reject any revived attachment photo fallback.
 *
 * @param int    $attachment_id Retired stored image marker.
 * @param string $size Requested image size.
 * @return never
 * @throws LogicException If a contributor tries to resolve an old attachment.
 */
function wp_get_attachment_image_url( $attachment_id, $size = 'medium' ): never {
	unset( $attachment_id, $size );
	throw new LogicException( 'Retired contributor attachment fallback was invoked.' );
}

define( 'IARF_INSTRUCTOR_FIXTURE_LIBRARY_ONLY', true );
require __DIR__ . '/lms_instructor_projection_test.php';

/** Return synthetic author/relationship rows for both read projections. */
final class IARF_Canonical_Photo_DB extends IARF_Instructor_Projection_DB {
	/**
	 * Synthetic joined row, including deliberately positive retired markers.
	 *
	 * @var object
	 */
	public object $photo_row;

	/**
	 * Read the selected course or session relationship.
	 *
	 * @param string $query Prepared roster query.
	 * @return object[]
	 * @throws LogicException For unrelated queries.
	 */
	public function get_results( string $query ): array {
		if ( ! str_contains( $query, 'FROM wp_iarf_lms_course_contributors r' ) && ! str_contains( $query, 'FROM wp_iarf_lms_syllabus_contributors r' ) ) {
			throw new LogicException( 'Unexpected canonical photo fixture query.' );
		}
		$row = clone $this->photo_row;
		if ( str_contains( $query, 'FROM wp_iarf_lms_syllabus_contributors r' ) ) {
			$row->grant_access          = 0;
			$row->receive_notifications = 0;
		}
		return array( $row );
	}
}

$photo_assertions = 0;
$photo_cases      = array(
	'custom managed photo'     => array( 'custom', 0, 1, 'authors/canonical.jpg', 87, 'retired-drive', 'https://example.test/uploads/authors/canonical.jpg', 0 ),
	'custom Drive marker'      => array( 'custom', 0, 1, '', 0, 'retired-drive', '', 0 ),
	'custom attachment marker' => array( 'custom', 0, 1, '', 87, '', '', 0 ),
	'custom both markers'      => array( 'custom', 0, 1, '', 87, 'retired-drive', '', 0 ),
	'Network avatar'           => array( 'network', 44, 0, 'authors/canonical.jpg', 87, 'retired-drive', 'https://example.test/avatar/44', 1 ),
	'Network managed override' => array( 'network', 44, 1, 'authors/canonical.jpg', 87, 'retired-drive', 'https://example.test/uploads/authors/canonical.jpg', 0 ),
	'Network empty override'   => array( 'network', 44, 1, '', 87, 'retired-drive', '', 0 ),
	'Network unlinked managed' => array( 'network', 0, 0, 'authors/canonical.jpg', 87, 'retired-drive', 'https://example.test/uploads/authors/canonical.jpg', 0 ),
);
foreach ( $photo_cases as $photo_label => $photo_case ) {
	list( $photo_type, $photo_user, $photo_override, $photo_path, $photo_id, $photo_drive, $photo_expected, $photo_avatar_calls ) = $photo_case;
	$GLOBALS['iarf_instructor_metrics'] = array(
		'formatted_rows'    => 0,
		'get_userdata'      => 0,
		'xprofile'          => 0,
		'avatar'            => 0,
		'cache_clean_calls' => 0,
	);
	$photo_db                           = new IARF_Canonical_Photo_DB( array() );
	$photo_db->photo_row                = (object) array(
		'id'                    => 1,
		'course_id'             => 7,
		'syllabus_id'           => 9,
		'library_author_id'     => 42,
		'role'                  => 'instructor',
		'name'                  => 'Canonical Person',
		'display_name'          => 'Explicit credit',
		'slug'                  => 'canonical-person',
		'author_type'           => $photo_type,
		'entity_type'           => 'person',
		'network_user_id'       => $photo_user,
		'bio'                   => 'Canonical biography',
		'override_bio'          => 1,
		'photo_path'            => $photo_path,
		'photo_id'              => $photo_id,
		'photo_gdrive_id'       => $photo_drive,
		'override_photo'        => $photo_override,
		'sort_order'            => 3,
		'grant_access'          => 1,
		'receive_notifications' => 0,
	);
	$photo_preimage                     = (array) $photo_db->photo_row;
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone fixture supplies the WordPress database fake.
	$GLOBALS['wpdb']   = $photo_db;
	$photo_service     = new IARF_LMS_Contributor_Service();
	$photo_projections = array(
		'course'  => $photo_service->get_for_courses( array( 7 ) )[7]['contributors'][0],
		'session' => $photo_service->get_for_syllabus_ids( 7, array( 9 ) )[9][0],
	);
	foreach ( $photo_projections as $photo_scope => $photo_projection ) {
		++$photo_assertions;
		if ( $photo_expected !== $photo_projection['photo_url'] || 42 !== $photo_projection['library_author_id'] || 'instructor' !== $photo_projection['role'] || 'Explicit credit' !== $photo_projection['name'] || 'Canonical biography' !== $photo_projection['bio'] || 3 !== $photo_projection['sort_order'] || ( 'course' === $photo_scope ) !== $photo_projection['grant_access'] || false !== $photo_projection['receive_notifications'] || array() !== array_intersect( array( 'photo_id', 'photo_gdrive_id' ), array_keys( $photo_projection ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion labels are fixed fixture inputs.
			throw new LogicException( 'Canonical photo/relationship projection failed: ' . $photo_label . ' ' . $photo_scope );
		}
	}
	++$photo_assertions;
	if ( $photo_preimage !== (array) $photo_db->photo_row || 2 * $photo_avatar_calls !== $GLOBALS['iarf_instructor_metrics']['avatar'] || 0 !== $GLOBALS['iarf_instructor_metrics']['xprofile'] ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion labels are fixed fixture inputs.
		throw new LogicException( 'Canonical photos changed stored facts or avatar override authority: ' . $photo_label );
	}
}
printf( "LMS canonical contributor photos: %d assertions passed.\n", (int) $photo_assertions );
