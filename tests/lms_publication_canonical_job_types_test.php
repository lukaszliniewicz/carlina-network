<?php
/**
 * Exercise actual publication job selection with canonical current associations.
 *
 * @package IARF_Network
 */

// phpcs:disable WordPress.Files.FileName -- The fixed CLI entry point owns its isolated SQL-aware fixture class.
declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
// These expectations pin the live site, where the Library is present; the no-Library walk lives in its own test.
if ( ! class_exists( 'Free_Library', false ) ) {
	require_once __DIR__ . '/stubs/free_library_stub.php';
}
require_once __DIR__ . '/lms_course_lifecycle_transaction_test.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';


/** Fixed SQL-aware database; unexpected queries are fixture failures. */
final class WPDB {
	/** Fixed prefix.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';
	/** Native connection diagnostic.
	 *
	 * @var string
	 */
	public string $last_error = '';
	/** Prepared count calls.
	 *
	 * @var array<int,array{sql:string,bindings:array}>
	 */
	public array $calls = array();
	/** Current fixture rows and flags.
	 *
	 * @var array<string,mixed>
	 */
	private array $state;

	/** Exact count read identities.
	 *
	 * @var string[]
	 */
	public array $reads = array();

	/**
	 * Bind one finite current state.
	 *
	 * @param array<string,mixed> $state Current associations.
	 */
	public function __construct( array $state ) {
		$this->state = $state;
	}

	/**
	 * Admit only the two fixed count templates and exact course bindings.
	 *
	 * @param string $sql Actual query template.
	 * @param int    ...$bindings Course IDs.
	 * @return mixed Fixed fixture query identity or configured preparation fault.
	 * @throws RuntimeException On an unexpected query or binding.
	 */
	public function prepare( string $sql, int ...$bindings ): mixed {
		$sql          = preg_replace( '/\s+/', ' ', trim( $sql ) );
		$library      = 'SELECT (SELECT COUNT(*) FROM wp_iarf_lms_syllabus WHERE course_id = %d AND library_item_id > 0) + (SELECT COUNT(*) FROM wp_iarf_lms_attachments WHERE course_id = %d) + (SELECT COUNT(*) FROM wp_iarf_lms_media_sources ms INNER JOIN wp_iarf_lms_media_tracks mt ON mt.id = ms.track_id WHERE mt.course_id = %d AND ms.library_version_id > 0)';
		$integrations = "SELECT COUNT(*) FROM wp_iarf_lms_syllabus WHERE course_id = %d AND (publish_to_calendar = 1 OR calendar_event_id > 0 OR zoom_mode <> 'none' OR zoom_meeting_id <> '')";
		if ( ( $library !== $sql || array( 17, 17, 17 ) !== $bindings ) && ( $integrations !== $sql || array( 17 ) !== $bindings ) ) {
			throw new RuntimeException( 'Unexpected publication count query or bindings.' );
		}
		$this->calls[] = array(
			'sql'      => $sql,
			'bindings' => $bindings,
		);
		$family        = $library === $sql ? 'library' : 'integrations';
		if ( ( $this->state['fault_family'] ?? null ) === $family ) {
			if ( 'throw' === ( $this->state['prepare_fault'] ?? null ) ) {
				throw new RuntimeException( 'Configured count preparation failure.' );
			}
			if ( array_key_exists( 'prepare_raw', $this->state ) ) {
				return $this->state['prepare_raw'];
			}
			if ( ! empty( $this->state['prepare_diagnostic'] ) ) {
				$this->last_error = 'Configured count preparation diagnostic.';
			}
		}
		return $family;
	}

	/**
	 * Evaluate real canonical associations, including inert legacy bytes.
	 *
	 * @param string $query Fixed prepared query identity.
	 * @return mixed Count consumed by the actual selector or selected native fault.
	 * @throws RuntimeException On an unexpected read.
	 */
	public function get_var( string $query ): mixed {
		$this->reads[] = $query;
		if ( ( $this->state['fault_family'] ?? null ) === $query ) {
			if ( ! empty( $this->state['read_throw'] ) ) {
				throw new RuntimeException( 'Configured count read failure.' );
			}
			if ( ! empty( $this->state['read_diagnostic'] ) ) {
				$this->last_error = 'Configured count read diagnostic.';
			}
			if ( array_key_exists( 'read_raw', $this->state ) ) {
				return $this->state['read_raw'];
			}
		}
		if ( array_key_exists( $query . '_raw', $this->state ) ) {
			return $this->state[ $query . '_raw' ];
		}
		if ( 'library' === $query && isset( $this->state['replacement'] ) ) {
			$GLOBALS['wpdb'] = $this->state['replacement']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Prove both reads retain the same captured connection.
		}
		if ( 'integrations' === $query ) {
			return (int) ( $this->state['integrations'] ?? 0 );
		}
		if ( 'library' !== $query ) {
			throw new RuntimeException( 'Unexpected publication count read.' );
		}
		return (int) ( ( $this->state['syllabus_item'] ?? 0 ) > 0 )
			+ (int) ( ( $this->state['attachment_item'] ?? 0 ) > 0 || ( $this->state['attachment_flat'] ?? 0 ) > 0 || ! empty( $this->state['attachment_link'] ) )
			+ (int) ( ( $this->state['source_version'] ?? 0 ) > 0 );
	}
}

$method = new ReflectionMethod( IARF_LMS_Publication_Service::class, 'required_job_types' );
$cases  = array(
	'empty'                             => array(),
	'stale_attachment_flat_only'        => array( 'attachment_flat' => 999 ),
	'attachment_item'                   => array(
		'attachment_item' => 41,
		'attachment_flat' => 999,
	),
	'owned_link_attachment'             => array( 'attachment_link' => 1 ),
	'syllabus_item'                     => array( 'syllabus_item' => 42 ),
	'canonical_media_source'            => array( 'source_version' => 43 ),
	'course_show_in_library'            => array( 'show_in_library' => 1 ),
	'course_library_item'               => array( 'library_item_id' => 44 ),
	'integrations_without_library'      => array( 'integrations' => 1 ),
	'integrations_with_canonical_media' => array(
		'source_version' => 43,
		'integrations'   => 1,
	),
);
foreach ( $cases as $name => $state ) {
	$database        = new wpdb( $state );
	$GLOBALS['wpdb'] = $database; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Fixed isolated fixture binding.
	$course          = (object) array(
		'show_in_library' => $state['show_in_library'] ?? 0,
		'library_item_id' => $state['library_item_id'] ?? 0,
	);
	$actual          = $method->invoke( new IARF_LMS_Publication_Service(), 17, $course );
	$library         = in_array( $name, array( 'stale_attachment_flat_only', 'owned_link_attachment', 'attachment_item', 'syllabus_item', 'canonical_media_source', 'course_show_in_library', 'course_library_item', 'integrations_with_canonical_media' ), true );
	$expected        = $library ? array( 'library_stage', 'media_validate', 'caption_publish' ) : array( 'media_validate' );
	if ( ! empty( $state['integrations'] ) ) {
		$expected[] = 'calendar_zoom';
	}
	$expected[] = 'promote';
	$direct     = ! empty( $course->show_in_library ) || ! empty( $course->library_item_id );
	if ( $actual !== $expected || count( $database->calls ) !== ( $direct ? 1 : 2 ) || ( $direct ? array( 'integrations' ) : array( 'library', 'integrations' ) ) !== $database->reads || array( 17 ) !== $database->calls[ count( $database->calls ) - 1 ]['bindings'] ) {
		throw new RuntimeException( 'Canonical publication jobs or exact count calls changed.' );
	}
}
$fault_cases = array(
	'prepare_false'             => array( 'prepare_raw' => false ),
	'prepare_empty'             => array( 'prepare_raw' => '' ),
	'prepare_boolean'           => array( 'prepare_raw' => true ),
	'prepare_throw'             => array( 'prepare_fault' => 'throw' ),
	'prepare_diagnostic'        => array( 'prepare_diagnostic' => true ),
	'read_false'                => array( 'read_raw' => false ),
	'read_null'                 => array( 'read_raw' => null ),
	'read_boolean'              => array( 'read_raw' => true ),
	'read_negative'             => array( 'read_raw' => -1 ),
	'read_noncanonical_integer' => array( 'read_raw' => '01' ),
	'read_malformed'            => array( 'read_raw' => '1x' ),
	'read_float'                => array( 'read_raw' => 1.0 ),
	'read_overflow'             => array( 'read_raw' => (string) PHP_INT_MAX . '0' ),
	'read_diagnostic'           => array( 'read_diagnostic' => true ),
	'read_throw'                => array( 'read_throw' => true ),
);
foreach ( array( 'library', 'integrations' ) as $family ) {
	foreach ( $fault_cases as $fault ) {
		$database        = new wpdb( array_merge( $fault, array( 'fault_family' => $family ) ) );
		$GLOBALS['wpdb'] = $database; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated fault connection.
		$result          = $method->invoke(
			new IARF_LMS_Publication_Service(),
			17,
			(object) array(
				'show_in_library' => 0,
				'library_item_id' => 0,
			)
		);
		$preparation     = array_key_exists( 'prepare_raw', $fault ) || isset( $fault['prepare_fault'] ) || isset( $fault['prepare_diagnostic'] );
		$expected_reads  = 'library' === $family ? array() : array( 'library' );
		if ( ! $preparation ) {
			$expected_reads[] = $family;
		}
		if ( ! $result instanceof WP_Error || 'publication_request_failed' !== $result->get_error_code() || array( 'status' => 500 ) !== $result->get_error_data() || ( 'library' === $family ? 1 : 2 ) !== count( $database->calls ) || $expected_reads !== $database->reads ) {
			throw new RuntimeException( 'Count failure did not stop with the exact established publication error.' );
		}
		if ( ( isset( $fault['read_diagnostic'] ) || isset( $fault['prepare_diagnostic'] ) ) && '' === $database->last_error ) {
			throw new RuntimeException( 'Count failure erased its connection diagnostic.' );
		}
	}
}
$database        = new wpdb(
	array(
		'library_raw'      => '0',
		'integrations_raw' => '0',
	)
);
$GLOBALS['wpdb'] = $database; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Explicit native string-zero case.
if ( array( 'media_validate', 'promote' ) !== $method->invoke( new IARF_LMS_Publication_Service(), 17, (object) array() ) || array( 'library', 'integrations' ) !== $database->reads ) {
	throw new RuntimeException( 'Native string zero was rejected.' );
}
$replacement     = new wpdb( array() );
$database        = new wpdb(
	array(
		'replacement'    => $replacement,
		'source_version' => 43,
		'integrations'   => 1,
	)
);
$GLOBALS['wpdb'] = $database; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Explicit captured-connection proof.
if ( array( 'library_stage', 'media_validate', 'caption_publish', 'calendar_zoom', 'promote' ) !== $method->invoke( new IARF_LMS_Publication_Service(), 17, (object) array() ) || array( 'library', 'integrations' ) !== $database->reads || array() !== $replacement->calls || array() !== $replacement->reads ) {
	throw new RuntimeException( 'Count reads changed their captured database connection.' );
}
echo 'Canonical publication job types: 41 passed, 0 failed.' . PHP_EOL;
