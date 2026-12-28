<?php
/**
 * Current canonical classification admission and contributor grant regression.
 *
 * @package IARF_Network_Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName, Universal.Files.SeparateFunctionsFromOO -- Standalone fixture follows repository naming and keeps its narrow fake with assertions.
define( 'IARF_ENROLLMENT_FIXTURE_LIBRARY_ONLY', true );
require __DIR__ . '/lms_contributor_enrollment_test.php';

/** Inject exact current profile faults without mutating ordinary snapshots. */
final class IARF_Contributor_Classification_DB extends IARF_Contributor_Enrollment_DB {
	/** Current shared-read diagnostic entries.
	 *
	 * @var array
	 */
	public array $profile_diagnostics = array();

	/**
	 * Execute the exact shared current classification query or retained shapes.
	 *
	 * @param string $query Prepared query.
	 * @param mixed  $output wpdb output format.
	 * @return mixed
	 * @throws RuntimeException For injected shared-read failures.
	 */
	public function get_row( string $query, $output = null ) {
		if ( ! preg_match( '/^SELECT id, author_type, entity_type, network_user_id, name, slug, bio, override_bio, photo_path, override_photo FROM `wp_free_library_authors` WHERE id=(\d+) LOCK IN SHARE MODE$/', $query, $match ) ) {
			return parent::get_row( $query, $output );
		}
		$this->profile_diagnostics[] = $this->last_error;
		$row                         = parent::get_row( $query, $output );
		$mode                        = $this->config['profile_reads'][ (int) $match[1] ] ?? '';
		if ( 'throw' === $mode ) {
			throw new RuntimeException( 'Fixture shared profile failure.' );
		}
		if ( 'diagnostic' === $mode ) {
			$this->last_error = 'Fixture shared profile diagnostic.';
		}
		if ( 'diagnostic_false' === $mode ) {
			$this->last_error = false;
		}
		if ( 'diagnostic_null' === $mode ) {
			$this->last_error = null;
		}
		if ( 'missing' === $mode ) {
			return null;
		}
		if ( 'false' === $mode ) {
			return false;
		}
		if ( 'object' === $mode ) {
			return (object) $row;
		}
		return $row;
	}

	/**
	 * Separate exact author engine admission from LMS engine and course locks.
	 *
	 * @param string $query Prepared query.
	 * @return mixed
	 * @throws RuntimeException For injected engine failures.
	 */
	public function get_var( string $query ) {
		$row = parent::get_var( $query );
		if ( "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wp_free_library_authors'" !== $query ) {
			return $row;
		}
		$mode = $this->config['classification_engine'] ?? '';
		if ( 'throw' === $mode ) {
			throw new RuntimeException( 'Fixture canonical engine failure.' );
		}
		if ( 'missing' === $mode ) {
			return null;
		}
		if ( 'myisam' === $mode ) {
			return 'MyISAM';
		}
		if ( 'malformed' === $mode ) {
			return array( 'ENGINE' => 'InnoDB' );
		}
		if ( 'diagnostic' === $mode ) {
			$this->last_error = 'Fixture canonical engine diagnostic.';
		}
		if ( 'diagnostic_zero' === $mode ) {
			$this->last_error = 0;
		}
		return $row;
	}
}

/**
 * Build raw canonical facts, never a grant map.
 *
 * @param string $type Canonical author type.
 * @param string $entity Canonical entity type.
 * @param mixed  $linked_value WordPress-user link.
 * @param int    $id Canonical author ID.
 * @return array
 */
function classification_profile( string $type = 'network', string $entity = 'person', $linked_value = 44, int $id = 44 ): array {
	return array(
		'id'              => $id,
		'author_type'     => $type,
		'entity_type'     => $entity,
		'network_user_id' => $linked_value,
		'name'            => 'Canonical contributor ' . $id,
		'slug'            => 'canonical-contributor-' . $id,
		'bio'             => 'Canonical biography',
		'override_bio'    => 1,
		'photo_path'      => '',
		'override_photo'  => 1,
	);
}

/**
 * Supply one bounded pure fixture connection.
 *
 * @param array $config Fixed fault configuration.
 * @return IARF_Contributor_Classification_DB
 */
function classification_database( array $config = array() ): IARF_Contributor_Classification_DB {
	$db = new IARF_Contributor_Classification_DB( $config );
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone fake deliberately supplies the WordPress connection.
	$GLOBALS['wpdb']                    = $db;
	$GLOBALS['iarf_instructor_metrics'] = array(
		'formatted_rows'    => 0,
		'get_userdata'      => 0,
		'xprofile'          => 0,
		'avatar'            => 0,
		'cache_clean_calls' => 0,
	);
	return $db;
}

/**
 * Exercise actual save admission; borrowed admission precedes caller course work.
 *
 * @param array      $config Current/ordinary/joined facts and faults.
 * @param array|null $contributors Raw contributor replacement.
 * @param array|null $organisers Raw organiser replacement.
 * @param bool       $owned Own save transaction controls.
 * @param mixed      $map_fault Missing/malformed supplied-map injection.
 * @return array
 */
function classification_save( array $config = array(), ?array $contributors = null, ?array $organisers = null, bool $owned = true, $map_fault = 'none' ): array {
	$db       = classification_database( $config );
	$service  = new IARF_LMS_Contributor_Service();
	$profiles = null;
	if ( ! $owned ) {
		$db->query( 'START TRANSACTION', 'caller' );
		if ( 'none' === $map_fault ) {
			$profiles = $service->admit_course_profiles( $contributors, $organisers );
			if ( is_wp_error( $profiles ) ) {
				return array(
					'db'       => $db,
					'result'   => $profiles,
					'before'   => $db->persisted_state(),
					'profiles' => $profiles,
				);
			}
			$db->get_var( $db->prepare( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', 'wp_iarf_lms_courses', 7 ) );
		} elseif ( 'malformed' === $map_fault ) {
			$profiles = array( 44 => array( 'id' => 44 ) );
		} elseif ( 'wrong_echo' === $map_fault ) {
			$profiles = array( 44 => classification_profile( 'network', 'person', 44, 45 ) );
		}
	}
	$before = $db->persisted_state();
	$result = $service->save_for_course( 7, $contributors, $organisers, $owned, $profiles );
	return array(
		'db'       => $db,
		'result'   => $result,
		'before'   => $before,
		'profiles' => $profiles,
	);
}

if ( in_array( '--absent-probe', $argv, true ) ) {
	$db     = classification_database();
	$result = IARF_LMS_Contributor_Classification_Admission::capture( array() );
	enrollment_check( is_wp_error( $result ) && 'contributors_classification_unavailable' === $result->get_error_code() && 0 === $db->classification_engine_reads && array() === $db->transaction_records, 'absent transaction probe fails closed before any work' );
	if ( $GLOBALS['enrollment_failures'] ) {
		exit( 1 );
	}
	echo "LMS contributor classification absent-probe fixture passed.\n";
	return;
}

$canonical = classification_profile();
foreach ( array( 'id', 'author_type', 'entity_type', 'network_user_id' ) as $field ) {
	$missing = $canonical;
	unset( $missing[ $field ] );
	enrollment_check( null === IARF_LMS_Contributor_Classification_Admission::profile( $missing, 44 ), 'parser requires ' . $field );
}
foreach ( array(
	'id'              => array( null, false, 44.0, '44junk', '0', 45, '999999999999999999999999' ),
	'author_type'     => array( null, false, array() ),
	'entity_type'     => array( null, 1, array() ),
	'network_user_id' => array( false, -1, '-1', 44.0, '44junk', '999999999999999999999999' ),
) as $field => $values ) {
	foreach ( $values as $value ) {
		$malformed           = $canonical;
		$malformed[ $field ] = $value;
		enrollment_check( null === IARF_LMS_Contributor_Classification_Admission::profile( $malformed, 44 ), 'parser refuses malformed ' . $field );
	}
}
foreach ( array( null, false, (object) $canonical ) as $malformed ) {
	enrollment_check( null === IARF_LMS_Contributor_Classification_Admission::profile( $malformed, 44 ), 'parser refuses non-array' );
}
foreach ( array( null, 0, '000', '44', PHP_INT_MAX, (string) PHP_INT_MAX ) as $linked_value ) {
	$parsed = IARF_LMS_Contributor_Classification_Admission::profile( classification_profile( 'other', 'institution', $linked_value ), 44 );
	enrollment_check( is_array( $parsed ) && (int) $linked_value === $parsed['network_user_id'] && array( 'id', 'author_type', 'entity_type', 'network_user_id' ) === array_keys( $parsed ), 'parser canonical facts and null/nonnegative integer link' );
}

$required_fields          = array( 'name', 'slug', 'bio', 'override_bio', 'photo_path', 'override_photo' );
$complete                 = classification_profile( 'custom', 'person', null );
$parsed                   = IARF_LMS_Contributor_Classification_Admission::required_profile( $complete, 44 );
$canonical_profile_fields = array( 'id', 'author_type', 'entity_type', 'network_user_id', 'name', 'slug', 'bio', 'override_bio', 'photo_path', 'override_photo' );
$parsed_fields            = is_array( $parsed ) ? array_keys( $parsed ) : array();
$expected_fields          = $canonical_profile_fields;
sort( $parsed_fields, SORT_STRING );
sort( $expected_fields, SORT_STRING );
enrollment_check( is_array( $parsed ) && $expected_fields === $parsed_fields && 10 === count( $parsed ) && 0 === $parsed['network_user_id'] && 'Canonical biography' === $parsed['bio'] && ! array_key_exists( 'photo_id', $parsed ) && ! array_key_exists( 'photo_gdrive_id', $parsed ), 'required parser accepts the complete canonical profile without retired media markers' );
foreach ( $required_fields as $field ) {
	$missing = $complete;
	unset( $missing[ $field ] );
	enrollment_check( null === IARF_LMS_Contributor_Classification_Admission::required_profile( $missing, 44 ), 'required parser requires ' . $field );
}
foreach ( array( 'name', 'slug' ) as $field ) {
	foreach ( array( null, false, 7, 7.0, array(), (object) array() ) as $value ) {
		$malformed           = $complete;
		$malformed[ $field ] = $value;
		enrollment_check( null === IARF_LMS_Contributor_Classification_Admission::required_profile( $malformed, 44 ), 'required parser rejects malformed identity string ' . $field );
	}
	$empty           = $complete;
	$empty[ $field ] = '';
	enrollment_check( '' === IARF_LMS_Contributor_Classification_Admission::required_profile( $empty, 44 )[ $field ], 'required parser retains empty identity string ' . $field );
}
foreach ( array( 'bio', 'photo_path' ) as $field ) {
	$nullable           = $complete;
	$nullable[ $field ] = null;
	enrollment_check( '' === IARF_LMS_Contributor_Classification_Admission::required_profile( $nullable, 44 )[ $field ], 'required parser retains nullable string semantics ' . $field );
	foreach ( array( false, 7, 7.0, array(), (object) array() ) as $value ) {
		$malformed           = $complete;
		$malformed[ $field ] = $value;
		enrollment_check( null === IARF_LMS_Contributor_Classification_Admission::required_profile( $malformed, 44 ), 'required parser rejects malformed nullable string ' . $field );
	}
}
foreach ( array( 'override_bio', 'override_photo' ) as $field ) {
	foreach ( array( null, 0, '000', 2, '003', PHP_INT_MAX, (string) PHP_INT_MAX ) as $value ) {
		$numeric           = $complete;
		$numeric[ $field ] = $value;
		enrollment_check( IARF_LMS_Contributor_Classification_Admission::required_profile( $numeric, 44 )[ $field ] === (int) $value, 'required parser preserves nullable checked integers and nonzero flags ' . $field );
	}
	foreach ( array( false, true, -1, '-1', 1.0, '1junk', '1.0', '', array(), (object) array(), '999999999999999999999999' ) as $value ) {
		$malformed           = $complete;
		$malformed[ $field ] = $value;
		enrollment_check( null === IARF_LMS_Contributor_Classification_Admission::required_profile( $malformed, 44 ), 'required parser rejects malformed or overflowing integer ' . $field );
	}
}
foreach ( array( null, false, (object) $complete, array_merge( $complete, array( 'id' => 45 ) ) ) as $malformed ) {
	enrollment_check( null === IARF_LMS_Contributor_Classification_Admission::required_profile( $malformed, 44 ), 'required parser retains complete classification refusal' );
}

$capture_profiles = array(
	11 => classification_profile( 'custom', 'person', 0, 11 ),
	12 => classification_profile( 'custom', 'person', 0, 12 ),
	44 => classification_profile(),
);
$db               = classification_database( array( 'current_profiles' => $capture_profiles ) );
$db->query( 'START TRANSACTION', 'caller' );
$capture_before = $db->persisted_state();
$db->last_error = 'Stale fixture diagnostic.';
$captured       = IARF_LMS_Contributor_Classification_Admission::capture( array( 44, 12, 44, 11 ) );
enrollment_check( is_array( $captured ) && array( 11, 12, 44 ) === array_keys( $captured ) && array( 11, 12, 44 ) === $db->classification_locks, 'capture deduplicates/sorts only known shared profile locks' );
$captured_profile        = is_array( $captured ) && isset( $captured[44] ) && is_array( $captured[44] ) ? $captured[44] : array();
$captured_profile_fields = array_keys( $captured_profile );
sort( $captured_profile_fields, SORT_STRING );
enrollment_check(
	is_array( $captured ) && array_key_exists( 44, $captured ) && $expected_fields === $captured_profile_fields && ! array_key_exists( 'photo_id', $captured_profile ) && ! array_key_exists( 'photo_gdrive_id', $captured_profile ),
	'capture accepts a complete canonical profile without retired media markers'
);
enrollment_check( array( '', '', '' ) === $db->profile_diagnostics && $capture_before === $db->persisted_state(), 'capture clears diagnostics and changes no persistent rows' );
foreach ( $captured as $canonical_id => $facts ) {
	enrollment_check( IARF_LMS_Contributor_Classification_Admission::required_profile( $capture_profiles[ $canonical_id ], $canonical_id ) === $facts, 'capture retains each complete canonical profile without extra queries' );
}
enrollment_check(
	array(
		array(
			'command' => 'transaction_start',
			'actor'   => 'caller',
		),
	) === $db->transaction_records,
	'capture issues no controls'
);
$db = classification_database();
$db->query( 'START TRANSACTION', 'caller' );
enrollment_check( array() === IARF_LMS_Contributor_Classification_Admission::capture( array() ) && 0 === $db->classification_engine_reads, 'empty capture still proves active and skips author engine' );
foreach ( array( 'idle', 'unknown', 'throw' ) as $fault_mode ) {
	$db = classification_database( array( 'classification_probe' => $fault_mode ) );
	$db->query( 'START TRANSACTION', 'caller' );
	$result = IARF_LMS_Contributor_Classification_Admission::capture( array() );
	enrollment_check( is_wp_error( $result ) && 'contributors_classification_unavailable' === $result->get_error_code() && 0 === $db->classification_engine_reads, 'empty capture refuses unavailable active proof ' . $fault_mode );
}
foreach ( array( 'missing', 'myisam', 'malformed', 'throw', 'diagnostic', 'diagnostic_zero' ) as $fault_mode ) {
	$db = classification_database( array( 'classification_engine' => $fault_mode ) );
	$db->query( 'START TRANSACTION', 'caller' );
	$result = IARF_LMS_Contributor_Classification_Admission::capture( array( 44 ) );
	enrollment_check( is_wp_error( $result ) && 'contributors_classification_unavailable' === $result->get_error_code() && array() === $db->classification_locks, 'capture refuses engine ' . $fault_mode );
}
foreach ( array( 'missing', 'false', 'object', 'throw', 'diagnostic', 'diagnostic_false', 'diagnostic_null' ) as $fault_mode ) {
	$db = classification_database( array( 'profile_reads' => array( 44 => $fault_mode ) ) );
	$db->query( 'START TRANSACTION', 'caller' );
	$before = $db->persisted_state();
	$result = IARF_LMS_Contributor_Classification_Admission::capture( array( 44 ) );
	enrollment_check( is_wp_error( $result ) && ( 'missing' === $fault_mode ? 'contributors_classification_changed' : 'contributors_classification_unavailable' ) === $result->get_error_code(), 'capture finite shared profile failure ' . $fault_mode );
	enrollment_check( $before === $db->persisted_state() && $db->transaction_open && 1 === count( $db->transaction_records ), 'capture failure retains caller boundary ' . $fault_mode );
}

$rows         = array( array( 'library_author_id' => 44 ) );
$organization = classification_profile( 'network', 'organization' );
foreach ( array( true, false ) as $owned ) {
	$org = classification_save( array( 'current_profiles' => array( 44 => $organization ) ), $rows, null, $owned );
	enrollment_check( true === $org['result'] && 0 === $org['db']->roster[0]['grant_access'] && 0 === $org['db']->roster[0]['receive_notifications'] && 0 === $org['db']->enrollment_reads, 'current organization clamps stale person flags, owned=' . (int) $owned );
	enrollment_check( 44 === $org['db']->course['instructor_id'], 'positive link preserves instructor presentation for organization' );
	$person = classification_save(
		array(
			'ordinary_profiles' => array( 44 => $organization ),
			'joined_profiles'   => array( 44 => $organization ),
		),
		$rows,
		null,
		$owned
	);
	enrollment_check( true === $person['result'] && 1 === $person['db']->roster[0]['grant_access'] && 1 === $person['db']->roster[0]['receive_notifications'] && isset( $person['db']->enrollment[44] ), 'current person derives defaults despite stale organization, owned=' . (int) $owned );
	$linked_value = classification_save(
		array(
			'ordinary_profiles' => array( 44 => classification_profile( 'network', 'person', 0 ) ),
			'joined_profiles'   => array( 44 => classification_profile( 'network', 'person', 0 ) ),
		),
		$rows,
		null,
		$owned
	);
	enrollment_check( true === $linked_value['result'] && 44 === $linked_value['db']->course['instructor_id'] && isset( $linked_value['db']->enrollment[44] ), 'required projection/enrollment use current linked principal despite old join' );
	enrollment_check( array( 44 ) === $linked_value['db']->classification_locks, 'save acquires no second/late profile locks' );
	$sql = implode( "\n", $linked_value['db']->sql );
	enrollment_check( strpos( $sql, 'LOCK IN SHARE MODE' ) < strpos( $sql, 'FOR UPDATE' ), 'known profile lock precedes first course lock' );
}
foreach ( array( false, true ) as $explicit ) {
	$raw = array(
		array(
			'library_author_id'     => 44,
			'grant_access'          => $explicit,
			'receive_notifications' => $explicit,
		),
	);
	$run = classification_save( array( 'current_profiles' => array( 44 => $organization ) ), $raw );
	enrollment_check( true === $run['result'] && 0 === $run['db']->roster[0]['grant_access'] && 0 === $run['db']->roster[0]['receive_notifications'], 'explicit flags clamp for nonperson' );
	$run = classification_save( array(), $raw );
	enrollment_check( true === $run['result'] && (int) $explicit === $run['db']->roster[0]['grant_access'] && (int) $explicit === $run['db']->roster[0]['receive_notifications'], 'registered person honors explicit flags' );
}
foreach ( array( classification_profile( 'custom', 'person', 44 ), classification_profile( 'network', 'person', 0 ), classification_profile( 'network', 'person', null ) ) as $profile ) {
	$run = classification_save(
		array( 'current_profiles' => array( 44 => $profile ) ),
		array(
			array(
				'library_author_id'     => 44,
				'grant_access'          => true,
				'receive_notifications' => true,
			),
		)
	);
	enrollment_check( true === $run['result'] && 0 === $run['db']->roster[0]['grant_access'] && 0 === $run['db']->enrollment_reads, 'custom/unlinked/null classification cannot grant access' );
}
foreach ( array( true, false ) as $owned ) {
	foreach ( array( '', 'Explicit instructor credit' ) as $credit ) {
		$current                   = classification_profile( 'custom', 'person', 0, 11 );
		$current['name']           = 'Current canonical instructor';
		$current['slug']           = 'current-canonical-instructor';
		$current['bio']            = '<p>Current canonical biography.</p>';
		$current['photo_path']     = 'authors/current-canonical.jpg';
		$current['override_bio']   = 2;
		$current['override_photo'] = 3;
		$stale                     = $current;
		$stale['name']             = 'Stale ordinary instructor';
		$stale['slug']             = 'stale-instructor';
		$stale['bio']              = '<p>Stale ordinary biography.</p>';
		$stale['photo_path']       = 'authors/stale.jpg';
		$run                       = classification_save(
			array(
				'current_profiles'  => array( 11 => $current ),
				'ordinary_profiles' => array( 11 => $stale ),
				'joined_profiles'   => array( 11 => $stale ),
			),
			array(
				array(
					'library_author_id'     => 11,
					'role'                  => 'instructor',
					'display_name'          => $credit,
					'sort_order'            => 8,
					'grant_access'          => true,
					'receive_notifications' => true,
				),
			),
			array(),
			$owned
		);
		if ( ! $owned ) {
			$borrowed_profile        = is_array( $run['profiles'] ) && isset( $run['profiles'][11] ) && is_array( $run['profiles'][11] ) ? $run['profiles'][11] : array();
			$borrowed_profile_fields = array_keys( $borrowed_profile );
			sort( $borrowed_profile_fields, SORT_STRING );
			enrollment_check(
				$expected_fields === $borrowed_profile_fields && ! array_key_exists( 'photo_id', $borrowed_profile ) && ! array_key_exists( 'photo_gdrive_id', $borrowed_profile ) && 'authors/current-canonical.jpg' === $borrowed_profile['photo_path'] && 3 === $borrowed_profile['override_photo'],
				'borrowed profile map accepts canonical photo fields without retired markers'
			);
		}
		enrollment_check( true === $run['result'] && 0 === $run['db']->course['instructor_id'] && ( '' === $credit ? $current['name'] : $credit ) === $run['db']->course['instructor_name_override'], 'required first custom instructor uses admitted name or explicit credit, owned=' . (int) $owned );
		enrollment_check( $current['bio'] === $run['db']->course['instructor_bio_override'] && free_library_get_local_file_url( $current['photo_path'] ) === $run['db']->course['instructor_image_override'], 'required custom projection uses admitted biography and local photo despite stale join' );
		enrollment_check( 11 === $run['db']->roster[0]['library_author_id'] && 7 === $run['db']->roster[0]['course_id'] && 'instructor' === $run['db']->roster[0]['role'] && ( '' === $credit ? null : $credit ) === $run['db']->roster[0]['display_name'] && 8 === $run['db']->roster[0]['sort_order'] && 0 === $run['db']->roster[0]['grant_access'] && 0 === $run['db']->roster[0]['receive_notifications'] && 0 === $run['db']->enrollment_reads, 'required author overlay preserves relationship fields and custom no-access policy' );
		enrollment_check( array( 11 ) === $run['db']->classification_locks && 0 === $GLOBALS['iarf_instructor_metrics']['get_userdata'] && 0 === $GLOBALS['iarf_instructor_metrics']['xprofile'] && 0 === $GLOBALS['iarf_instructor_metrics']['avatar'], 'complete canonical inputs add no late lock or custom provider work' );
	}
}
foreach ( $required_fields as $field ) {
	$missing = classification_profile();
	unset( $missing[ $field ] );
	$db = classification_database();
	$db->query( 'START TRANSACTION', 'caller' );
	$before = $db->persisted_state();
	$result = ( new IARF_LMS_Contributor_Service() )->save_for_course( 7, $rows, null, false, array( 44 => $missing ) );
	enrollment_check( is_wp_error( $result ) && 'contributors_classification_unavailable' === $result->get_error_code() && 503 === $result->get_error_data()['status'], 'borrowed save rejects missing complete profile field ' . $field );
	enrollment_check( $before === $db->persisted_state() && $db->transaction_open && 1 === count( $db->transaction_records ) && array() === $db->classification_locks, 'incomplete borrowed profile fails before required locks or DML ' . $field );
	$run = classification_save( array( 'current_profiles' => array( 44 => $missing ) ), $rows );
	enrollment_check( is_wp_error( $run['result'] ) && 503 === $run['result']->get_error_data()['status'] && $run['before'] === $run['db']->persisted_state() && ! $run['db']->transaction_open && array( 'transaction_start', 'transaction_rollback' ) === array_column( $run['db']->transaction_records, 'command' ), 'incomplete captured profile retains checked owned rollback ' . $field );
}
$run = classification_save( array(), array(), $rows );
enrollment_check( true === $run['result'] && 0 === $run['db']->roster[0]['grant_access'] && 0 === $run['db']->roster[0]['receive_notifications'] && 0 === $run['db']->enrollment_reads, 'organizer registered-person defaults remain off' );
$run = classification_save(
	array(),
	array(
		array(
			'library_author_id' => 44,
			'role'              => 'speaker',
		),
		array(
			'library_author_id' => 44,
			'role'              => 'host',
		),
	),
	array( array( 'library_author_id' => 11 ) )
);
enrollment_check( true === $run['result'] && array( 11, 44 ) === $run['db']->classification_locks && 1 === $run['db']->enrollment_inserts, 'save groups share sorted unique profile locks and per-user enrollment' );
foreach ( array( 'missing', 'malformed', 'wrong_echo' ) as $fault_mode ) {
	$run = classification_save( array(), $rows, null, false, $fault_mode );
	enrollment_check( is_wp_error( $run['result'] ) && 'contributors_classification_unavailable' === $run['result']->get_error_code(), 'borrowed save requires valid supplied facts ' . $fault_mode );
	enrollment_check( $run['before'] === $run['db']->persisted_state() && $run['db']->transaction_open && 1 === count( $run['db']->transaction_records ) && array() === $run['db']->classification_locks, 'borrowed map refusal precedes writes/locks and leaves caller active' );
}
foreach ( array( 'missing', 'diagnostic', 'throw' ) as $fault_mode ) {
	$run = classification_save( array( 'profile_reads' => array( 44 => $fault_mode ) ), $rows );
	enrollment_check( is_wp_error( $run['result'] ) && ( 'missing' === $fault_mode ? 409 : 503 ) === $run['result']->get_error_data()['status'], 'owned admission failure preserves exact classification status' );
	enrollment_check( $run['before'] === $run['db']->persisted_state() && ! $run['db']->transaction_open && array( 'transaction_start', 'transaction_rollback' ) === array_column( $run['db']->transaction_records, 'command' ) && 0 === $GLOBALS['iarf_instructor_metrics']['cache_clean_calls'], 'owned admission failure uses checked rollback before course DML/cache' );
}
foreach ( array(
	'invalid_library_author'       => array(
		array(
			'library_author_id' => 899,
			'role'              => 'bogus',
		),
	),
	'invalid_contributor_role'     => array(
		array(
			'library_author_id' => 44,
			'role'              => 'bogus',
		),
	),
	'duplicate_course_contributor' => array( array( 'library_author_id' => 44 ), array( 'library_author_id' => 44 ) ),
) as $expected_code => $raw ) {
	$run = classification_save( array( 'current_profiles' => array( 44 => null ) ), $raw );
	enrollment_check( is_wp_error( $run['result'] ) && $expected_code === $run['result']->get_error_code() && array() === $run['db']->transaction_records, 'ordinary preflight preserves finite validation order ' . $expected_code );
}
$library_role = classification_save( array(), array( array( 'library_author_id' => 11, 'role' => 'translation_editor' ) ) );
enrollment_check( true === $library_role['result'], 'a translation editor credit was refused by the course save' );
$unsupported_role = classification_save( array( 'current_profiles' => array( 44 => null ) ), array( array( 'library_author_id' => 44, 'role' => 'bogus' ) ) );
enrollment_check( is_wp_error( $unsupported_role['result'] ) && 44 === $unsupported_role['result']->get_error_data()['library_author_id'], 'an unsupported public role does not name its credit' );
foreach ( array( 'active', 'completed' ) as $enrollment_status ) {
	$db                 = classification_database( array( 'current_profiles' => array( 44 => $organization ) ) );
	$existing           = enrollment_row( $enrollment_status, null, null );
	$db->enrollment[44] = $existing;
	$result             = ( new IARF_LMS_Contributor_Service() )->save_for_course( 7, $rows );
	enrollment_check( true === $result && $existing === $db->enrollment[44] && 0 === $db->enrollment_reads, 'organization classification retains existing ' . $enrollment_status . ' enrollment identity/progress/date' );
}
$db            = classification_database( array( 'current_profiles' => array( 44 => $organization ) ) );
$db->roster[0] = array(
	'id'                    => 400,
	'course_id'             => 7,
	'library_author_id'     => 44,
	'role'                  => 'speaker',
	'display_name'          => '',
	'sort_order'            => 0,
	'grant_access'          => 0,
	'receive_notifications' => 0,
);
$result        = ( new IARF_LMS_Contributor_Service() )->save_for_course( 7, null, array( array( 'library_author_id' => 11 ) ) );
enrollment_check( true === $result && array( 11 ) === $db->classification_locks && 'speaker' === $db->roster[0]['role'] && 0 === $db->roster[0]['grant_access'], 'partial organiser replacement locks only replacement identities and retains contributor flags' );
if ( $GLOBALS['enrollment_failures'] ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI diagnostics.
	fwrite( STDERR, implode( "\n", $GLOBALS['enrollment_failures'] ) . "\n" );
	exit( 1 );
}
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output contains integer assertion count only.
echo 'LMS contributor classification fixture passed: ' . $GLOBALS['enrollment_assertions'] . " assertions.\n";
