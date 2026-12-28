<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', __DIR__ . '/' );
}

if ( ! function_exists( 'absint' ) ) {
    function absint( $value ): int {
        return abs( (int) $value );
    }
}

if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $value ): string {
        return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
    }
}

if ( ! function_exists( 'rest_url' ) ) {
    function rest_url( $path = '' ): string {
        return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' );
    }
}

if ( ! function_exists( 'is_user_logged_in' ) ) {
    function is_user_logged_in(): bool {
        return false;
    }
}


// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- The isolated harness supplies WordPress functions and an error stand-in.
/** Inert WordPress error value for checked metadata reads. */
class WP_Error {
	/**
	 * Construct the synthetic finite error.
	 *
	 * @param string $code Error identifier.
	 * @param string $message Error text.
	 * @param array  $data HTTP status data.
	 */
	public function __construct( public string $code, public string $message, public array $data ) {}

	/**
	 * Return the HTTP status data.
	 *
	 * @return array Error data.
	 */
	public function get_error_data(): array {
		return $this->data;
	}
}
// phpcs:enable Universal.Files.SeparateFunctionsFromOO.Mixed

/**
 * Recognize only the isolated fixture error.
 *
 * @param mixed $value Result to inspect.
 * @return bool Error membership.
 */
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

/**
 * Preserve the translated finite message in the inert fixture.
 *
 * @param string $value Message text.
 * @param string $domain Translation domain.
 * @return string Original message.
 * @throws RuntimeException For an unexpected translation domain.
 */
function __( $value, $domain = '' ): string {
	if ( 'iarf-network' !== $domain ) {
		throw new RuntimeException( 'Unexpected fixture translation domain.' );
	}
	return $value;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php';

final class IARF_Course_Library_Version_Test_WPDB {
	/**
	 * Fixture table prefix.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';
	/**
	 * Last read diagnostic.
	 *
	 * @var string
	 */
	public string $last_error = '';
	/**
	 * Exact prepared metadata ID sets.
	 *
	 * @var array
	 */
	public array $prepare_arguments = array();
	/**
	 * Metadata query count.
	 *
	 * @var int
	 */
	public int $read_count = 0;
	/**
	 * Synthetic fault to inject.
	 *
	 * @var string
	 */
	public string $fault = '';
	/**
	 * Whether metadata is cleanly absent.
	 *
	 * @var bool
	 */
	public bool $missing = false;

	/**
	 * Capture exact bindings without changing SQL.
	 *
	 * @param string $query Prepared query template.
	 * @param mixed  ...$arguments Bound version identifiers.
	 * @return string Query template.
	 */
	public function prepare( string $query, ...$arguments ): string {
		$this->prepare_arguments[] = 1 === count( $arguments ) && is_array( $arguments[0] ) ? $arguments[0] : $arguments;
		return $query;
	}

	/**
	 * Return requested metadata or a controlled malformed result.
	 *
	 * @param string $query Metadata SQL template.
	 * @return mixed Exact metadata or synthetic fault.
	 * @throws RuntimeException For unexpected query bindings or injected failure.
	 */
	public function get_results( string $query ) {
		if ( count( end( $this->prepare_arguments ) ) !== substr_count( $query, '%d' ) ) {
			throw new RuntimeException( 'Metadata query binding count mismatch.' );
		}
		++$this->read_count;
		if ( 'throw' === $this->fault ) {
			throw new RuntimeException( 'Synthetic metadata failure.' );
		}
		if ( 'diagnostic' === $this->fault ) {
			$this->last_error = 'Synthetic metadata diagnostic.';
		}
		if ( 'false' === $this->fault ) {
			return false;
		}
		if ( 'object' === $this->fault ) {
			return new stdClass();
		}
		if ( $this->missing ) {
			return array();
		}
		$rows = array();
		foreach ( end( $this->prepare_arguments ) as $id ) {
			$rows[] = (object) array(
				'id'                => $id,
				'original_filename' => 'version-' . $id . '.bin',
			);
		}
		if ( 'invalid_id' === $this->fault ) {
			$rows[0]->id = '12bad';
		}
		if ( 'missing_name' === $this->fault ) {
			unset( $rows[0]->original_filename );
		}
		if ( 'invalid_name' === $this->fault ) {
			$rows[0]->original_filename = array();
		}
		if ( 'duplicate' === $this->fault ) {
			$rows[] = clone $rows[0];
		}
		if ( 'unrequested' === $this->fault ) {
			$rows[0]->id = 9999;
		}
		return $rows;
	}
}

$service  = new IARF_LMS_Course_Projection_Service();
$load     = new ReflectionMethod( IARF_LMS_Course_Projection_Service::class, 'library_versions_for_ids' );
$enrich   = new ReflectionMethod( IARF_LMS_Course_Projection_Service::class, 'enrich_attachment_file_data' );
$failures = array();
$check    = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Inject the isolated database double for this invocation.
$wpdb     = new IARF_Course_Library_Version_Test_WPDB();
$versions = $load->invoke( $service, array( 12, 15, 12, 0, 14 ) );
$check( 1 === $wpdb->read_count && array( array( 12, 15, 14 ) ) === $wpdb->prepare_arguments, 'metadata query must contain the exact deduplicated positive pins' );
$check( array( 12, 15, 14 ) === array_keys( $versions ), 'version map must preserve exact returned IDs' );

$track = static function ( int $entity_id, int $version_id ): array {
	return array(
		'course_id'        => 34,
		'entity_type'      => 'attachment',
		'entity_id'        => $entity_id,
		'role'             => 'main',
		'readiness_status' => 'ready',
		'is_default'       => true,
		'sources'          => array(
			array(
				'library_version_id' => $version_id,
				'readiness_status'   => 'ready',
				'is_default'         => true,
			),
		),
	);
};
$file  = $enrich->invoke(
	$service,
	(object) array(
		'id'                  => 91,
		'file_version_id'     => 999,
		'original_filename'   => 'obsolete.pdf',
		'subtitle_version_id' => 15,
		'subtitle_filename'   => 'obsolete.vtt',
		'subtitle_url'        => 'https://example.test/obsolete-subtitle',
		'url'                 => '',
		'gdrive_file_id'      => 'obsolete',
		'youtube_id'          => 'obsolete',
		'is_encrypted'        => 1,
	),
	$versions,
	34,
	array( $track( 91, 12 ) )
);
$check( ! isset( $file->file_version_id ) && 'version-12.bin' === $file->original_filename, 'canonical filename must replace stored mirrors without exposing a flat pin' );
$check( array() === array_intersect_key( (array) $file, array_flip( array( 'file_version_id', 'media_url', 'subtitle_filename', 'subtitle_url', 'subtitle_version_id', 'gdrive_file_id', 'youtube_id', 'is_encrypted' ) ) ), 'attachment flat source/subtitle aliases must be removed' );
$check( 'https://example.test/wp-json/iarf-lms/v1/courses/34/attachments/91/download' === $file->url && $file->url === $file->download_url, 'canonical attachment must retain proxy routing' );

foreach ( array( array(), array( array_replace( $track( 91, 12 ), array( 'readiness_status' => 'failed' ) ) ), array( $track( 92, 12 ) ) ) as $tracks ) {
	$file = $enrich->invoke(
		$service,
		(object) array(
			'id'                => 91,
			'file_version_id'   => 12,
			'original_filename' => 'obsolete.pdf',
			'download_url'      => 'https://example.test/old',
			'url'               => 'https://example.test/wp-json/iarf-lms/v1/courses/34/attachments/91/download?expired=1',
		),
		$versions,
		34,
		$tracks
	);
	$check( ! isset( $file->file_version_id ) && '' === $file->original_filename && empty( $file->url ) && ! isset( $file->download_url ), 'missing or unready canonical source must not revive flat pins, names or delivery URLs' );
}
$file = $enrich->invoke(
	$service,
	(object) array(
		'id'                => 91,
		'file_version_id'   => 999,
		'original_filename' => 'obsolete.pdf',
	),
	array(),
	34,
	array( $track( 91, 12 ) )
);
$check( ! isset( $file->file_version_id ) && '' === $file->original_filename, 'cleanly absent selected metadata must not borrow a stored filename' );
$context_link = $enrich->invoke(
	$service,
	(object) array(
		'id'      => 92,
		'context' => 'link',
		'url'     => 'https://example.test/context-link',
	),
	$versions,
	34,
	array( $track( 92, 14 ) )
);
$check( 'https://example.test/context-link' === $context_link->url && ! isset( $context_link->download_url ), 'context links must retain independent URLs' );

foreach ( array( 10, 25, 50 ) as $size ) {
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Give each query-budget case a fresh isolated database double.
	$wpdb     = new IARF_Course_Library_Version_Test_WPDB();
	$ids      = range( 1, $size );
	$versions = $load->invoke( $service, array_merge( $ids, $ids ) );
	$check( 1 === $wpdb->read_count && array( $ids ) === $wpdb->prepare_arguments && count( $versions ) === $size, 'metadata budget must remain one exact batched query for ' . $size . ' pins' );
}
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Inject the isolated empty-batch database double.
$wpdb = new IARF_Course_Library_Version_Test_WPDB();
$check( array() === $load->invoke( $service, array() ) && 0 === $wpdb->read_count, 'empty canonical pins must not query Library metadata' );
$wpdb->missing = true;
$check( array() === $load->invoke( $service, array( 12 ) ), 'cleanly missing metadata must return an empty map' );
foreach ( array( 'false', 'throw', 'diagnostic', 'object', 'invalid_id', 'missing_name', 'invalid_name', 'duplicate', 'unrequested' ) as $fault ) {
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace only the isolated fixture global for each finite fault.
	$wpdb        = new IARF_Course_Library_Version_Test_WPDB();
	$wpdb->fault = $fault;
	$result      = $load->invoke( $service, array( 12 ) );
	$check( is_wp_error( $result ) && 503 === $result->get_error_data()['status'], 'metadata fault must fail closed with 503: ' . $fault );
}
if ( $failures ) {
    fwrite( STDERR, "LMS course Library version batch test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}
echo "LMS course Library version batch test passed.\n";
