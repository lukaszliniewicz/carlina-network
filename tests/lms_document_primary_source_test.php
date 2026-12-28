<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName -- Keep the established fixture filename.
/**
 * Verify canonical document primary source selection and fallback behavior.
 *
 * This standalone backend fixture uses finite WordPress and Library doubles.
 */
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed -- One fixture needs multiple doubles and helper functions to exercise the real resolver.
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/**
 * Check whether a value is the local WP_Error double.
 *
 * @param mixed $value Value to check.
 * @return bool Whether the value is a WP_Error.
 */
function esc_url_raw( $value, $allowed_protocols = null ) { return str_replace( '&amp;', '&', (string) $value ); }
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

/**
 * Provide the key sanitizer required by the resolver.
 *
 * @param mixed $value Value to sanitize.
 * @return string Sanitized key.
 */
function sanitize_key( $value ): string {
	return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}

/**
 * Provide the text sanitizer required by the resolver.
 *
 * @param mixed $value Value to sanitize.
 * @return string Sanitized text.
 */
function sanitize_text_field( $value ): string {
	return trim( (string) $value );
}

/**
 * Extract one field from each row in a list.
 *
 * @param array  $rows  Rows to inspect.
 * @param string $field Field name to extract.
 * @return array Values for the requested field.
 */
function wp_list_pluck( array $rows, string $field ): array {
	$values = array();
	foreach ( $rows as $row ) {
		$row      = (array) $row;
		$values[] = $row[ $field ] ?? null;
	}

	return $values;
}

/**
 * Return the fixed test catalogue base URL.
 *
 * @return string Catalogue URL.
 */
function free_library_get_catalogue_url(): string {
	return 'https://library.example.test';
}

/**
 * Return the fixed test principal.
 *
 * @return int Test user ID.
 */
function get_current_user_id(): int {
	return 7;
}

/** Minimal WP_Error double used by the resolver fixture. */
final class WP_Error {
	/**
	 * Error code.
	 *
	 * @var string
	 */
	private string $code;
	/**
	 * Error message.
	 *
	 * @var string
	 */
	private string $message;
	/**
	 * Error data.
	 *
	 * @var mixed
	 */
	private $data;

	/**
	 * Create the local error double.
	 *
	 * @param string $code    Error code.
	 * @param string $message Error message.
	 * @param mixed  $data    Error data.
	 */
	public function __construct( string $code = '', string $message = '', $data = array() ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	/**
	 * Get the error code.
	 *
	 * @return string Error code.
	 */
	public function get_error_code(): string {
		return $this->code;
	}

	/**
	 * Get the error message.
	 *
	 * @return string Error message.
	 */
	public function get_error_message(): string {
		return $this->message;
	}

	/**
	 * Get the error data.
	 *
	 * @return mixed Error data.
	 */
	public function get_error_data() {
		return $this->data;
	}

	/**
	 * Replace the error data.
	 *
	 * @param mixed  $data Error data.
	 * @param string $code Optional error code.
	 */
	public function add_data( $data, string $code = '' ): void {
		if ( '' !== $code ) {
			$this->code = $code;
		}
		$this->data = $data;
	}
}

/** Finite database double for exact published-copy and reader queries. */
final class Document_Primary_Source_Test_Database {
	/**
	 * Database table prefix.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';
	/**
	 * Most recent database error.
	 *
	 * @var string
	 */
	public string $last_error = '';
	/**
	 * Published-copy rows returned by the fixture.
	 *
	 * @var array
	 */
	public array $projection_rows = array();
	/**
	 * Reader rows returned by the fixture.
	 *
	 * @var array
	 */
	public array $reader_rows = array();
	/**
	 * SQL statements recorded by the fixture.
	 *
	 * @var array
	 */
	public array $queries = array();
	/**
	 * Exact published-copy lookup count.
	 *
	 * @var int
	 */
	public int $projection_reads = 0;
	/**
	 * Reader projection lookup count.
	 *
	 * @var int
	 */
	public int $reader_reads = 0;
	/**
	 * Forbidden media-track lookup count.
	 *
	 * @var int
	 */
	public int $media_track_reads = 0;
	/**
	 * Unexpected lookup count.
	 *
	 * @var int
	 */
	public int $unexpected_reads = 0;
	/**
	 * Write count.
	 *
	 * @var int
	 */
	public int $writes = 0;

	/**
	 * Apply the fixture's integer placeholders.
	 *
	 * @param string $query     SQL query.
	 * @param mixed  ...$arguments Values to interpolate.
	 * @return string Prepared query.
	 */
	public function prepare( string $query, ...$arguments ): string {
		if ( 1 === count( $arguments ) && is_array( $arguments[0] ) ) {
			$arguments = $arguments[0];
		}

		foreach ( $arguments as $argument ) {
			$query = preg_replace( '/%d/', (string) (int) $argument, $query, 1 ) ?? $query;
		}

		return $query;
	}

	/**
	 * Return rows for the supported fixture query shapes.
	 *
	 * @param string $query SQL query.
	 * @param mixed  $output Requested output format.
	 * @return array Query result rows.
	 * @throws RuntimeException When the query is outside the finite fixture contract.
	 */
	public function get_results( string $query, $output = null ): array {
		$this->queries[] = $query;

		if ( str_contains( $query, 'iarf_lms_media_tracks' ) ) {
			++$this->media_track_reads;
			throw new RuntimeException( 'Live media-track read is outside this fixture contract.' );
		}

		if ( preg_match( '/WHERE v\.item_id = ([0-9]+)/', $query, $matches ) ) {
			++$this->projection_reads;
			$item_id = (int) $matches[1];
			$rows    = array_values(
				array_filter(
					$this->projection_rows,
					static fn( array $row ): bool => (int) ( $row['item_id'] ?? 0 ) === $item_id
				)
			);

			return ARRAY_A === $output
				? $rows
				: array_map( static fn( array $row ): object => (object) $row, $rows );
		}

		if ( str_contains( $query, "source_type IN ('google_drive','local_file','media_library_id')" ) ) {
			++$this->reader_reads;
			return $this->reader_rows;
		}

		++$this->unexpected_reads;
		throw new RuntimeException( 'Unexpected database query in the document-primary fixture.' );
	}

	/** Reset query and write counters. */
	public function reset_counts(): void {
		$this->queries           = array();
		$this->projection_reads  = 0;
		$this->reader_reads      = 0;
		$this->media_track_reads = 0;
		$this->unexpected_reads  = 0;
		$this->writes            = 0;
	}
}

/**
 * Fail the fixture when a behavioral expectation is false.
 *
 * @param bool   $condition Whether the expectation passed.
 * @param string $message   Diagnostic for a failed expectation.
 * @throws RuntimeException When the expectation is false.
 */
function document_primary_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Assertion text is a local CLI diagnostic, never HTML output.
	}
}

/**
 * Build one typed attachment track for selector tests.
 *
 * @param int    $track_id        Track ID.
 * @param string $entity_type     Track entity type.
 * @param int    $entity_id       Track entity ID.
 * @param string $role            Track role.
 * @param string $readiness_status Track readiness.
 * @param bool   $is_default      Whether the track is the default.
 * @param array  $sources         Typed sources within the track.
 * @return array Attachment track record.
 */
function document_primary_track(
	int $track_id,
	string $entity_type,
	int $entity_id,
	string $role,
	string $readiness_status,
	bool $is_default,
	array $sources
): array {
	return array(
		'id'               => $track_id,
		'entity_type'      => $entity_type,
		'entity_id'        => $entity_id,
		'role'             => $role,
		'readiness_status' => $readiness_status,
		'is_default'       => $is_default,
		'sources'          => $sources,
	);
}

/**
 * Build one typed Library source record for selector tests.
 *
 * @param int    $version_id       Library version ID.
 * @param string $readiness_status Source readiness.
 * @param bool   $is_default       Whether the source is the default.
 * @return array Typed Library source record.
 */
function document_primary_source( int $version_id, string $readiness_status = 'ready', bool $is_default = false ): array {
	return array(
		'library_version_id' => $version_id,
		'readiness_status'   => $readiness_status,
		'is_default'         => $is_default,
	);
}

/**
 * Find one item choice in a resolver result.
 *
 * @param array $resolution Resolver result.
 * @param int   $item_id    Library item ID.
 * @return array|null Matching choice, when present.
 */
function document_primary_choice( array $resolution, int $item_id ): ?array {
	foreach ( $resolution['choices'] ?? array() as $choice ) {
		if ( (int) ( $choice['library_item_id'] ?? 0 ) === $item_id ) {
			return $choice;
		}
	}

	return null;
}

/**
 * Extract the Library version IDs from a resolved choice.
 *
 * @param array|null $choice Resolved document choice.
 * @return array Version IDs in descriptor order.
 */
function document_primary_version_ids( ?array $choice ): array {
	if ( ! is_array( $choice ) ) {
		return array();
	}

	return array_values(
		array_map(
			static fn( array $version ): int => (int) ( $version['id'] ?? 0 ),
			$choice['versions'] ?? array()
		)
	);
}

/** Reset the call records kept by the descriptor service double. */
function document_primary_reset_calls(): void {
	Free_Library_Document_Resource_Service::$batch_requests  = array();
	Free_Library_Document_Resource_Service::$single_requests = array();
	Free_Library_Document_Resource_Service::$contexts        = array();
}

$library_absent_mode = '--library-absence' === ( $argv[1] ?? '' );

if ( ! $library_absent_mode ) {
	/** Finite descriptor service double with exact-pin validation and call counts. */
	final class Free_Library_Document_Resource_Service {
		/**
		 * Requests passed to describe_many().
		 *
		 * @var array
		 */
		public static array $batch_requests = array();
		/**
		 * Requests passed to describe().
		 *
		 * @var array
		 */
		public static array $single_requests = array();
		/**
		 * Principal and context pairs passed to the doubles.
		 *
		 * @var array
		 */
		public static array $contexts = array();
		/** Synthetic URL-only projection descriptors for exact-link regression checks. */
		public static array $extra_descriptors = array();

		/**
		 * Describe every requested Library item.
		 *
		 * @param array  $requests Item and version pin requests.
		 * @param int    $user_id Current test principal.
		 * @param string $context Read context.
		 * @return array Descriptor results keyed by item ID.
		 */
		public static function describe_many( array $requests, $user_id = 0, $context = 'view' ): array {
			self::$batch_requests[] = $requests;
			self::$contexts[]       = array( (int) $user_id, (string) $context );
			$results                = array();

			foreach ( $requests as $request ) {
				$item_id             = (int) ( $request['item_id'] ?? 0 );
				$pins                = array_values( (array) ( $request['version_ids'] ?? array() ) );
				$results[ $item_id ] = self::descriptor_for( $item_id, $pins );
			}

			return $results;
		}

		/**
		 * Describe one item for an isolated pin request.
		 *
		 * @param int    $item_id     Library item ID.
		 * @param int    $user_id     Current test principal.
		 * @param array  $version_ids Exact requested pins.
		 * @param string $context     Read context.
		 * @return array|WP_Error Descriptor or exact-pin error.
		 */
		public static function describe( $item_id, $user_id = 0, $version_ids = array(), $context = 'view' ) {
			$pins                    = array_values( (array) $version_ids );
			self::$single_requests[] = array(
				'item_id'     => (int) $item_id,
				'version_ids' => $pins,
			);
			self::$contexts[]        = array( (int) $user_id, (string) $context );

			return self::descriptor_for( (int) $item_id, $pins );
		}

		/**
		 * Return a descriptor only when every supplied pin is present.
		 *
		 * @param int   $item_id Library item ID.
		 * @param array $pins    Exact version pins.
		 * @return array|WP_Error Descriptor or exact-pin error.
		 */
		private static function descriptor_for( int $item_id, array $pins ) {
            if ( isset( self::$extra_descriptors[ $item_id ] ) && ! $pins ) {
                return self::$extra_descriptors[ $item_id ];
            }
			$catalogue = array(
				100 => array(
					'item_id'        => 100,
					'title'          => 'Primary test document',
					'language_codes' => array( 'en' ),
					'edition_label'  => '',
					'metadata_only'  => false,
					'permalink'      => 'https://library.example.test/items/100',
					'contributors'   => array(),
					'provenance'     => array(),
					'versions'       => array(
						array(
							'id'             => 41,
							'language_codes' => array( 'en' ),
							'file_type'      => 'pdf',
							'label'          => 'Flat mirror',
							'reader_url'     => 'https://library.example.test/reader/41',
							'download_url'   => 'https://library.example.test/download/41',
							'external_url'   => '',
						),
						array(
							'id'             => 501,
							'language_codes' => array( 'en' ),
							'file_type'      => 'pdf',
							'label'          => 'Published 901 copy',
							'reader_url'     => 'https://library.example.test/reader/501',
							'download_url'   => 'https://library.example.test/download/501',
							'external_url'   => '',
						),
						array(
							'id'             => 503,
							'language_codes' => array( 'en' ),
							'file_type'      => 'pdf',
							'label'          => 'Published 903 copy',
							'reader_url'     => 'https://library.example.test/reader/503',
							'download_url'   => 'https://library.example.test/download/503',
							'external_url'   => '',
						),
						array(
							'id'             => 504,
							'language_codes' => array( 'en' ),
							'file_type'      => 'pdf',
							'label'          => 'Published 904 copy',
							'reader_url'     => 'https://library.example.test/reader/504',
							'download_url'   => 'https://library.example.test/download/504',
							'external_url'   => '',
						),
						array(
							'id'             => 505,
							'language_codes' => array( 'en' ),
							'file_type'      => 'pdf',
							'label'          => 'Published 905 copy',
							'reader_url'     => 'https://library.example.test/reader/505',
							'download_url'   => 'https://library.example.test/download/505',
							'external_url'   => '',
						),
					),
				),
				200 => array(
					'item_id'        => 200,
					'title'          => 'Curated alternative',
					'language_codes' => array( 'de' ),
					'edition_label'  => '',
					'metadata_only'  => false,
					'permalink'      => 'https://library.example.test/items/200',
					'contributors'   => array(),
					'provenance'     => array(),
					'versions'       => array(
						array(
							'id'             => 60,
							'language_codes' => array( 'de' ),
							'file_type'      => 'pdf',
							'label'          => 'Curated DE',
							'reader_url'     => 'https://library.example.test/reader/60',
							'download_url'   => 'https://library.example.test/download/60',
							'external_url'   => '',
						),
					),
				),
			);

			if ( ! isset( $catalogue[ $item_id ] ) ) {
				return new WP_Error( 'library_document_not_found', 'No such item.', array( 'status' => 404 ) );
			}

			$descriptor = $catalogue[ $item_id ];
			$known_ids  = array_map( 'intval', wp_list_pluck( $descriptor['versions'], 'id' ) );
			foreach ( $pins as $pin ) {
				if ( ! in_array( (int) $pin, $known_ids, true ) ) {
					return new WP_Error( 'pinned_version_unavailable', 'The exact supplied pin is not part of this item.', array( 'status' => 404 ) );
				}
			}

			return $descriptor;
		}
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-resource-reader-service.php';

if ( $library_absent_mode ) {
	$attachment = array(
		'id'               => 11,
		'library_item_id'  => 100,
		'file_version_id'  => 41,
		'document_options' => array(),
	);
	$args       = array(
		'course_source_language' => 'en',
		'user_id'                => 7,
		'media_tracks'           => array(
			document_primary_track( 1, 'attachment', 11, 'main', 'ready', true, array( document_primary_source( 904, 'ready', true ) ) ),
		),
	);
	$resolution = IARF_LMS_Document_Resource_Resolver::resolve( $attachment, $args );
	$choice     = document_primary_choice( $resolution, 100 );

	document_primary_assert( false === $resolution['library_available'], 'Separate process must have no Library descriptor service.' );
	document_primary_assert( 100 === $resolution['selected_document_item_id'], 'Library absence must retain the primary item selection.' );
	document_primary_assert( is_array( $choice ) && empty( $choice['available'] ), 'Library absence must keep the primary safely unavailable.' );
	document_primary_assert( is_wp_error( IARF_LMS_Document_Resource_Resolver::resolve_download( $attachment, $args ) ), 'Library absence must not create a fallback download target.' );

	echo "Document primary source Library-absence case passed.\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed CLI test result only.
	exit( 0 );
}

// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Bind the finite in-memory database double used by this standalone fixture.
$wpdb                  = new Document_Primary_Source_Test_Database();
$wpdb->projection_rows = array(
	array(
		'id'                => 501,
		'item_id'           => 100,
		'source_version_id' => 901,
	),
	array(
		'id'                => 503,
		'item_id'           => 100,
		'source_version_id' => 903,
	),
	array(
		'id'                => 504,
		'item_id'           => 100,
		'source_version_id' => 904,
	),
	array(
		'id'                => 505,
		'item_id'           => 100,
		'source_version_id' => 905,
	),
);
$GLOBALS['wpdb']       = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The actual resolver reads the explicit database double.

$selection_tracks                     = array(
	document_primary_track(
		1,
		'attachment',
		11,
		'main',
		'ready',
		true,
		array(
			document_primary_source( 901, 'ready', false ),
			document_primary_source( 902, 'ready', false ),
		)
	),
	document_primary_track( 2, 'attachment', 11, 'main', 'ready', false, array( document_primary_source( 903, 'ready', true ) ) ),
	document_primary_track( 3, 'attachment', 11, 'main', 'ready', true, array( document_primary_source( 904, 'ready', true ) ) ),
	document_primary_track( 4, 'attachment', 11, 'main', 'ready', true, array( document_primary_source( 905, 'ready', true ) ) ),
	document_primary_track( 5, 'attachment', 11, 'main', 'failed', true, array( document_primary_source( 906, 'ready', true ) ) ),
	document_primary_track( 6, 'attachment', 11, 'main', 'ready', true, array( document_primary_source( 907, 'quarantined', true ) ) ),
	document_primary_track( 7, 'attachment', 11, 'subtitle', 'ready', true, array( document_primary_source( 908, 'ready', true ) ) ),
	document_primary_track( 8, 'attachment', 11, 'translated_document', 'ready', true, array( document_primary_source( 909, 'ready', true ) ) ),
	document_primary_track( 9, 'attachment', 12, 'main', 'ready', true, array( document_primary_source( 910, 'ready', true ) ) ),
	document_primary_track( 10, 'syllabus', 11, 'main', 'ready', true, array( document_primary_source( 911, 'ready', true ) ) ),
);
$selection_tracks[7]['language_code'] = 'de';

document_primary_assert(
	904 === IARF_LMS_Attachment_Download_Source::version_id( 11, $selection_tracks ),
	'Default scoring, source-order tie behavior, readiness, role, and exact attachment membership must match the shared selector.'
);

$base_attachment = array(
	'id'               => 11,
	'library_item_id'  => 100,
	'file_version_id'  => 41,
	'document_options' => array(),
);
$base_args       = array(
	'course_source_language' => 'en',
	'requested_language'     => 'en',
	'user_id'                => 7,
	'context'                => 'view',
	'media_tracks'           => $selection_tracks,
);

document_primary_reset_calls();
$wpdb->reset_counts();
$resolution = IARF_LMS_Document_Resource_Resolver::resolve( $base_attachment, $base_args );
$primary    = document_primary_choice( $resolution, 100 );
document_primary_assert( 100 === $resolution['selected_document_item_id'], 'Canonical source selection must preserve the primary Library item.' );
document_primary_assert( is_array( $primary ) && ! empty( $primary['available'] ), 'The canonical primary must remain available.' );
document_primary_assert( array( 504 ) === document_primary_version_ids( $primary ), 'A ready typed main source must beat the flat mirror and map to its exact published copy.' );
document_primary_assert( array( 504 ) === Free_Library_Document_Resource_Service::$batch_requests[0][0]['version_ids'], 'Resolver descriptor lookup must receive only the canonical published copy pin.' );
document_primary_assert( 1 === $wpdb->projection_reads && 0 === $wpdb->media_track_reads, 'Canonical selection may use the existing exact-copy lookup but must not query live media tracks.' );

document_primary_reset_calls();
$download = IARF_LMS_Document_Resource_Resolver::resolve_download( $base_attachment, $base_args );
document_primary_assert( array( 'route' => '/free-library/v1/downloads/version/504' ) === $download, 'Download resolution must serve the canonical source published copy.' );

$alternative_attachment                     = $base_attachment;
$alternative_attachment['document_options'] = array(
	array(
		'library_item_id'     => 200,
		'version_ids'         => array( 60 ),
		'preferred_languages' => array( 'de' ),
		'label'               => 'Curated alternative',
		'suitability'         => 'complete',
		'scope_note'          => '',
	),
);
$alternative_args                           = array_merge( $base_args, array( 'explicit_item_id' => 200 ) );
document_primary_reset_calls();
$alternative_resolution = IARF_LMS_Document_Resource_Resolver::resolve( $alternative_attachment, $alternative_args );
document_primary_assert( 200 === $alternative_resolution['selected_document_item_id'], 'An explicit curated alternative must keep its existing selection behavior.' );
document_primary_assert( 1 === count( $alternative_resolution['legacy_translated_documents'] ), 'Legacy translated-document tracks must remain inventory only.' );
document_primary_assert( 8 === $alternative_resolution['legacy_translated_documents'][0]['track_id'], 'The existing legacy inventory track identity must remain unchanged.' );
document_primary_assert( 'de' === $alternative_resolution['legacy_translated_documents'][0]['language_code'], 'The legacy inventory language must remain unchanged.' );
document_primary_assert( array( 'route' => '/free-library/v1/downloads/version/60' ) === IARF_LMS_Document_Resource_Resolver::resolve_download( $alternative_attachment, $alternative_args ), 'Explicit alternative download must retain its exact curated pin.' );

$flat_attachment = $base_attachment;
foreach ( array( null, array(), 'malformed' ) as $missing_tracks ) {
	$flat_args = $base_args;
	if ( null === $missing_tracks ) {
		unset( $flat_args['media_tracks'] );
	} else {
		$flat_args['media_tracks'] = $missing_tracks;
	}
	document_primary_reset_calls();
	$flat_resolution = IARF_LMS_Document_Resource_Resolver::resolve( $flat_attachment, $flat_args );
	$flat_choice     = document_primary_choice( $flat_resolution, 100 );
	document_primary_assert( empty( $flat_choice['available'] ) && array() === document_primary_version_ids( $flat_choice ), 'Missing canonical tracks must leave the primary unavailable.' );
	document_primary_assert( array() === Free_Library_Document_Resource_Service::$batch_requests && array() === Free_Library_Document_Resource_Service::$single_requests, 'Missing canonical tracks must not start primary discovery.' );
	document_primary_assert( is_wp_error( IARF_LMS_Document_Resource_Resolver::resolve_download( $flat_attachment, $flat_args ) ), 'Missing canonical tracks must not restore flat-pin delivery.' );
}

$missing_primary_alternative_args = array_merge( $alternative_args, array( 'media_tracks' => array() ) );
document_primary_reset_calls();
document_primary_assert( array( 'route' => '/free-library/v1/downloads/version/60' ) === IARF_LMS_Document_Resource_Resolver::resolve_download( $alternative_attachment, $missing_primary_alternative_args ), 'An explicit curated alternative must remain available without a canonical primary.' );
document_primary_assert( 200 === Free_Library_Document_Resource_Service::$batch_requests[0][0]['item_id'] && 1 === count( Free_Library_Document_Resource_Service::$batch_requests[0] ), 'A fileless primary must not join curated alternative discovery.' );

foreach ( array( 0, -1, 'malformed' ) as $invalid_attachment_id ) {
	$invalid_attachment = array_merge( $base_attachment, array( 'id' => $invalid_attachment_id ) );
	document_primary_reset_calls();
	$invalid_resolution = IARF_LMS_Document_Resource_Resolver::resolve( $invalid_attachment, $base_args );
	document_primary_assert( empty( document_primary_choice( $invalid_resolution, 100 )['available'] ) && array() === Free_Library_Document_Resource_Service::$batch_requests, 'An invalid attachment identity must not restore flat primary discovery.' );
}

$unmapped_tracks     = array(
	document_primary_track( 20, 'attachment', 13, 'main', 'ready', true, array( document_primary_source( 999, 'ready', true ) ) ),
);
$unmapped_attachment = array(
	'id'               => 13,
	'library_item_id'  => 100,
	'file_version_id'  => 41,
	'document_options' => array(),
);
$unmapped_args       = array_merge( $base_args, array( 'media_tracks' => $unmapped_tracks ) );
document_primary_reset_calls();
$unmapped_resolution = IARF_LMS_Document_Resource_Resolver::resolve( $unmapped_attachment, $unmapped_args );
$unmapped_choice     = document_primary_choice( $unmapped_resolution, 100 );
document_primary_assert( array( 999 ) === Free_Library_Document_Resource_Service::$batch_requests[0][0]['version_ids'], 'An unmapped typed pin must be validated exactly, not replaced by the flat mirror.' );
document_primary_assert( is_array( $unmapped_choice ) && empty( $unmapped_choice['available'] ), 'An unmapped typed pin must remain unavailable.' );
document_primary_assert( is_wp_error( IARF_LMS_Document_Resource_Resolver::resolve_download( $unmapped_attachment, $unmapped_args ) ), 'An unmapped typed pin must fail download without unpinned discovery.' );

$batch_tracks = array(
	document_primary_track( 30, 'attachment', 11, 'main', 'ready', true, array( document_primary_source( 904, 'ready', true ) ) ),
	document_primary_track( 31, 'attachment', 12, 'main', 'ready', true, array( document_primary_source( 903, 'ready', true ) ) ),
);
$batch_args   = array_merge( $base_args, array( 'media_tracks' => $batch_tracks ) );
$batch_inputs = array(
	array(
		'id'               => 11,
		'library_item_id'  => 100,
		'file_version_id'  => 41,
		'document_options' => array(),
	),
	array(
		'id'               => 12,
		'library_item_id'  => 100,
		'file_version_id'  => 42,
		'document_options' => array(),
	),
);
document_primary_reset_calls();
$wpdb->reset_counts();
$batch_results = IARF_LMS_Document_Resource_Resolver::resolve_many( $batch_inputs, $batch_args );
document_primary_assert( 1 === count( Free_Library_Document_Resource_Service::$batch_requests ), 'Differently pinned same-item placements must share one descriptor union call.' );
document_primary_assert( array() === Free_Library_Document_Resource_Service::$single_requests, 'A healthy union result must not fan out into per-placement descriptor calls.' );
document_primary_assert( array( 503, 504 ) === Free_Library_Document_Resource_Service::$batch_requests[0][0]['version_ids'], 'The descriptor union must include the exact canonical pins from both placements.' );
document_primary_assert( array( 504 ) === document_primary_version_ids( document_primary_choice( $batch_results[0], 100 ) ), 'First placement must retain its own canonical pin.' );
document_primary_assert( array( 503 ) === document_primary_version_ids( document_primary_choice( $batch_results[1], 100 ) ), 'Second placement must retain its own canonical pin.' );
document_primary_assert( 2 === $wpdb->projection_reads && 0 === $wpdb->media_track_reads, 'Two primary placements must each read their exact copy once, without live media-track reads.' );

$isolation_tracks = array(
	document_primary_track( 40, 'attachment', 11, 'main', 'ready', true, array( document_primary_source( 904, 'ready', true ) ) ),
	document_primary_track( 41, 'attachment', 13, 'main', 'ready', true, array( document_primary_source( 999, 'ready', true ) ) ),
);
$isolation_args   = array_merge( $base_args, array( 'media_tracks' => $isolation_tracks ) );
$isolation_inputs = array(
	array(
		'id'               => 11,
		'library_item_id'  => 100,
		'file_version_id'  => 41,
		'document_options' => array(),
	),
	array(
		'id'               => 13,
		'library_item_id'  => 100,
		'file_version_id'  => 42,
		'document_options' => array(),
	),
);
document_primary_reset_calls();
$wpdb->reset_counts();
$isolation_results = IARF_LMS_Document_Resource_Resolver::resolve_many( $isolation_inputs, $isolation_args );
document_primary_assert( 1 === count( Free_Library_Document_Resource_Service::$batch_requests ), 'Pin fault isolation must begin with one union call.' );
document_primary_assert( array( 504, 999 ) === Free_Library_Document_Resource_Service::$batch_requests[0][0]['version_ids'], 'Faulted union must retain both exact placement pins.' );
document_primary_assert( 2 === count( Free_Library_Document_Resource_Service::$single_requests ), 'A failed union must isolate each distinct same-item placement pin set once.' );
document_primary_assert( array( 504 ) === Free_Library_Document_Resource_Service::$single_requests[0]['version_ids'], 'Valid placement isolation must use only its own canonical pin.' );
document_primary_assert( array( 999 ) === Free_Library_Document_Resource_Service::$single_requests[1]['version_ids'], 'Foreign typed pin isolation must keep the bad exact pin.' );
document_primary_assert( ! empty( document_primary_choice( $isolation_results[0], 100 )['available'] ), 'A valid placement must survive a sibling foreign typed pin.' );
document_primary_assert( empty( document_primary_choice( $isolation_results[1], 100 )['available'] ), 'A foreign typed pin must remain unavailable for its own placement.' );
document_primary_assert( 0 === $wpdb->media_track_reads && 0 === $wpdb->unexpected_reads, 'Isolation must not perform mutable track or extra database reads.' );

$discovery_tracks = array(
	document_primary_track( 50, 'attachment', 11, 'main', 'ready', true, array( document_primary_source( 904, 'ready', true ) ) ),
);
$discovery_args   = array_merge( $base_args, array( 'media_tracks' => $discovery_tracks ) );
$discovery_inputs = array(
	array(
		'id'               => 11,
		'library_item_id'  => 100,
		'file_version_id'  => 41,
		'document_options' => array(),
	),
	array(
		'id'               => 12,
		'library_item_id'  => 100,
		'file_version_id'  => 0,
		'document_options' => array(),
	),
);
document_primary_reset_calls();
$discovery_results = IARF_LMS_Document_Resource_Resolver::resolve_many( $discovery_inputs, $discovery_args );
document_primary_assert( 1 === count( Free_Library_Document_Resource_Service::$batch_requests ), 'Mixed pinned and unpinned placements must preserve the descriptor union.' );
document_primary_assert( array() === Free_Library_Document_Resource_Service::$single_requests, 'An unpinned primary must not start isolated discovery.' );
document_primary_assert( array( 504 ) === Free_Library_Document_Resource_Service::$batch_requests[0][0]['version_ids'], 'Only the pinned sibling may contribute to the descriptor union.' );
document_primary_assert( ! empty( document_primary_choice( $discovery_results[0], 100 )['available'] ), 'The canonical pinned sibling must remain available.' );
document_primary_assert( empty( document_primary_choice( $discovery_results[1], 100 )['available'] ) && array() === document_primary_version_ids( document_primary_choice( $discovery_results[1], 100 ) ), 'The unpinned primary must ignore shared pinned descriptors.' );

$wpdb->reader_rows = array(
	(object) array(
		'id'                => 504,
		'item_id'           => 100,
		'source_version_id' => 904,
		'source_type'       => 'media_library_id',
		'file_type'         => 'application/pdf',
		'original_filename' => 'canonical.pdf',
	),
	(object) array(
		'id'                => 601,
		'item_id'           => 100,
		'source_version_id' => 41,
		'source_type'       => 'media_library_id',
		'file_type'         => 'application/pdf',
		'original_filename' => 'flat.pdf',
	),
);
$reader_course     = (object) array(
	'id'                 => 63,
	'capabilities'       => array( 'can_view_content' => true ),
	'source_language'    => 'en',
	'requested_language' => 'en',
	'media_tracks'       => $selection_tracks,
	'course_materials'   => array(
		(object) array(
			'id'               => 11,
			'library_item_id'  => 100,
			'file_version_id'  => 41,
			'document_options' => array(),
		),
	),
	'syllabus'           => array(),
);
document_primary_reset_calls();
$wpdb->reset_counts();
IARF_LMS_Resource_Reader_Service::enrich_course( $reader_course );
$reader_material = $reader_course->course_materials[0];
$reader_primary  = document_primary_choice(
	array( 'choices' => $reader_material->document_choices ?? array() ),
	100
);
document_primary_assert( 100 === $reader_material->selected_document_item_id, 'ResourceReader must preserve the primary item identity.' );
document_primary_assert( array( 504 ) === document_primary_version_ids( $reader_primary ), 'ResourceReader must pass supplied typed main tracks through to canonical primary pinning.' );
document_primary_assert( 'https://library.example.test/reader/504' === $reader_material->reader_url, 'ResourceReader must link the exact canonical published copy instead of the conflicting flat mirror.' );
document_primary_assert( 41 === $reader_material->file_version_id, 'ResourceReader annotation must preserve the original flat compatibility mirror.' );
document_primary_assert( 1 === $wpdb->reader_reads && 1 === $wpdb->projection_reads, 'ResourceReader must make one descriptor query and one exact-copy mapping lookup.' );
document_primary_assert( 0 === $wpdb->media_track_reads && 0 === $wpdb->unexpected_reads && 0 === $wpdb->writes, 'ResourceReader must not fetch live media tracks or write database state.' );
document_primary_assert( 1 === count( Free_Library_Document_Resource_Service::$batch_requests ), 'ResourceReader must retain one batched descriptor call.' );
document_primary_assert( array() === Free_Library_Document_Resource_Service::$single_requests, 'ResourceReader must not introduce per-material descriptor calls.' );

$canonical_only_course = (object) array(
	'id'                 => 63,
	'capabilities'       => array( 'can_view_content' => true ),
	'source_language'    => 'en',
	'requested_language' => 'en',
	'media_tracks'       => $selection_tracks,
	'course_materials'   => array(
		(object) array(
			'id'               => 11,
			'library_item_id'  => 100,
			'file_version_id'  => 0,
			'document_options' => array(),
		),
	),
	'syllabus'           => array(),
);
document_primary_reset_calls();
$wpdb->reset_counts();
IARF_LMS_Resource_Reader_Service::enrich_course( $canonical_only_course );
$canonical_only_material = $canonical_only_course->course_materials[0];
$canonical_only_primary  = document_primary_choice(
	array( 'choices' => $canonical_only_material->document_choices ?? array() ),
	100
);
document_primary_assert( 'https://library.example.test/reader/504' === $canonical_only_material->reader_url, 'A canonical-only primary must receive its exact reader link when the flat mirror is zero.' );
document_primary_assert( 100 === $canonical_only_material->selected_document_item_id && array( 504 ) === document_primary_version_ids( $canonical_only_primary ), 'Canonical-only annotation must retain primary choices and the selected typed version.' );
document_primary_assert( 0 === $canonical_only_material->file_version_id, 'Canonical-only reader enrichment must preserve the zero flat mirror.' );
document_primary_assert( 1 === $wpdb->reader_reads && 1 === $wpdb->projection_reads, 'Canonical-only material must use one bounded reader query and one exact-copy lookup.' );
document_primary_assert( 0 === $wpdb->media_track_reads && 0 === $wpdb->unexpected_reads && 0 === $wpdb->writes, 'Canonical-only enrichment must not read live tracks, issue unexpected queries, or write.' );
document_primary_assert( 1 === count( Free_Library_Document_Resource_Service::$batch_requests ) && array() === Free_Library_Document_Resource_Service::$single_requests, 'Canonical-only enrichment must keep one batched descriptor call.' );

$alternative_only_course = (object) array(
	'id'                 => 63,
	'capabilities'       => array( 'can_view_content' => true ),
	'source_language'    => 'en',
	'requested_language' => 'de',
	'media_tracks'       => array(),
	'course_materials'   => array(
		(object) array(
			'id'               => 12,
			'library_item_id'  => 0,
			'file_version_id'  => 0,
			'document_options' => array(
				array(
					'library_item_id'     => 200,
					'version_ids'         => array( 60 ),
					'preferred_languages' => array( 'de' ),
					'label'               => 'Curated alternative',
					'suitability'         => 'complete',
					'scope_note'          => '',
				),
			),
		),
	),
	'syllabus'           => array(),
);
document_primary_reset_calls();
$wpdb->reset_counts();
IARF_LMS_Resource_Reader_Service::enrich_course( $alternative_only_course );
$alternative_only_material = $alternative_only_course->course_materials[0];
document_primary_assert( 0 === $wpdb->reader_reads, 'An alternative-only material must skip the primary reader SQL query.' );
document_primary_assert( 1 === count( $alternative_only_material->document_choices ?? array() ), 'Alternative-only annotation must still expose its document choice.' );
document_primary_assert( 200 === $alternative_only_material->selected_document_item_id, 'Alternative-only annotation must retain its selected Library item.' );
document_primary_assert( 1 === count( Free_Library_Document_Resource_Service::$batch_requests ) && array() === Free_Library_Document_Resource_Service::$single_requests, 'Alternative-only enrichment must use one batch descriptor and no per-item call.' );
document_primary_assert( 0 === $wpdb->media_track_reads && 0 === $wpdb->unexpected_reads && 0 === $wpdb->writes, 'Alternative-only enrichment must not read live tracks, issue unexpected queries, or write.' );

$unmapped_reader_course = (object) array(
	'id'                 => 63,
	'capabilities'       => array( 'can_view_content' => true ),
	'source_language'    => 'en',
	'requested_language' => 'en',
	'media_tracks'       => array(
		document_primary_track( 70, 'attachment', 11, 'main', 'ready', true, array( document_primary_source( 999, 'ready', true ) ) ),
	),
	'course_materials'   => array(
		(object) array(
			'id'               => 11,
			'library_item_id'  => 100,
			'file_version_id'  => 41,
			'document_options' => array(),
		),
	),
	'syllabus'           => array(),
);
document_primary_reset_calls();
$wpdb->reset_counts();
IARF_LMS_Resource_Reader_Service::enrich_course( $unmapped_reader_course );
$unmapped_reader_material = $unmapped_reader_course->course_materials[0];
document_primary_assert( ! isset( $unmapped_reader_material->reader_url ), 'An unmapped canonical pin must not fall back to a valid flat reader copy or arbitrary discovery.' );
document_primary_assert( 41 === $unmapped_reader_material->file_version_id, 'Unmapped canonical selection must preserve the flat compatibility mirror.' );
document_primary_assert( 1 === $wpdb->reader_reads && 0 === $wpdb->media_track_reads && 0 === $wpdb->unexpected_reads && 0 === $wpdb->writes, 'Unmapped canonical selection must use only the bounded reader query and no mutable reads or writes.' );

foreach ( array( 'absent', 'empty' ) as $legacy_track_state ) {
	$legacy_course = (object) array(
		'id'                 => 63,
		'capabilities'       => array( 'can_view_content' => true ),
		'source_language'    => 'en',
		'requested_language' => 'en',
		'course_materials'   => array(
			(object) array(
				'id'               => 11,
				'library_item_id'  => 100,
				'file_version_id'  => 41,
				'document_options' => array(),
			),
		),
		'syllabus'           => array(),
	);
	if ( 'empty' === $legacy_track_state ) {
		$legacy_course->media_tracks = array();
	}
	document_primary_reset_calls();
	$wpdb->reset_counts();
	IARF_LMS_Resource_Reader_Service::enrich_course( $legacy_course );
	$legacy_material = $legacy_course->course_materials[0];
	document_primary_assert( ! isset( $legacy_material->reader_url ) && empty( document_primary_choice( array( 'choices' => $legacy_material->document_choices ), 100 )['available'] ), 'Absent or empty media tracks must not restore a flat reader or primary choice.' );
	document_primary_assert( 41 === $legacy_material->file_version_id, 'Retirement must preserve the stored compatibility mirror.' );
	document_primary_assert( 0 === $wpdb->reader_reads && 0 === $wpdb->media_track_reads && 0 === $wpdb->unexpected_reads && 0 === $wpdb->writes, 'Missing canonical tracks must use no reader query or mutable reads or writes.' );
}

// Explicit owned links are Library URL versions, never an unpinned hosted
// document or a fallback to arbitrary catalogue files.
$link_url = 'https://docs.google.com/document/d/e/2PACX-test/public';
$link_entry = array(
    'item_id' => 951, 'title' => 'The Quiet Opening', 'language_codes' => array( 'en' ),
    'edition_label' => '', 'metadata_only' => false, 'contributors' => array(),
    'provenance' => array(), 'versions' => array(
        array( 'id' => 1401, 'language_codes' => array( 'en' ), 'file_type' => 'url',
            'reader_url' => '', 'download_url' => '', 'external_url' => $link_url ),
    ),
);
Free_Library_Document_Resource_Service::$extra_descriptors[951] = $link_entry;
$link = array(
    'id' => 123, 'library_item_id' => 951, 'library_sync_mode' => 'owned',
    'context' => 'link', 'url' => $link_url, 'document_options' => array(),
);
$link_args = array( 'course_source_language' => 'en', 'media_tracks' => array(), 'user_id' => 7 );
document_primary_reset_calls();
$link_resolution = IARF_LMS_Document_Resource_Resolver::resolve( $link, $link_args );
$link_choice = document_primary_choice( $link_resolution, 951 );
document_primary_assert( ! empty( $link_choice['available'] ) && ! empty( $link_choice['catalogue_only'] ) && 1401 === $link_choice['versions'][0]['id'], 'Library URL version must provide an accessible external link.' );
document_primary_assert( array( 'url' => $link_url ) === IARF_LMS_Document_Resource_Resolver::resolve_download( $link, $link_args ), 'Owned link returns the exact Library-vetted URL, not a hosted download.' );
document_primary_assert( array() === Free_Library_Document_Resource_Service::$batch_requests[0][0]['version_ids'], 'Explicit link discovery must use no invented main-file pin.' );

$link_other = $link;
$link_other['id'] = 124;
$link_other['library_item_id'] = 952;
$link_other['url'] = 'https://docs.google.com/document/d/e/2PACX-other/public';
Free_Library_Document_Resource_Service::$extra_descriptors[952] = array_merge(
    $link_entry, array(
        'item_id' => 952,
        'versions' => array( array_merge( $link_entry['versions'][0], array( 'id' => 1402, 'external_url' => $link_other['url'] ) ) ),
    )
);
document_primary_reset_calls();
$both_links = IARF_LMS_Document_Resource_Resolver::resolve_many( array( $link, $link_other ), $link_args );
document_primary_assert( 2 === count( Free_Library_Document_Resource_Service::$batch_requests[0] ) && 1 === count( Free_Library_Document_Resource_Service::$batch_requests ), 'Two owned external links use a single Library descriptor batch.' );
document_primary_assert( ! empty( $both_links[0]['choices'][0]['available'] ) && ! empty( $both_links[1]['choices'][0]['available'] ), 'Both external editions are available.' );

$course_with_link = (object) array(
    'id' => 77, 'capabilities' => array( 'can_view_content' => true ),
    'source_language' => 'en', 'requested_language' => 'en', 'media_tracks' => array(),
    'course_materials' => array(), 'syllabus' => array(
        (object) array( 'attachments' => array( (object) $link ), 'occurrences' => array() ),
    ),
);
IARF_LMS_Resource_Reader_Service::enrich_course( $course_with_link );
$projected_link = $course_with_link->syllabus[0]->attachments[0];
document_primary_assert( ! empty( $projected_link->document_choices[0]['available'] ) && $link_url === $projected_link->document_choices[0]['versions'][0]['external_url'], 'Reader enrichment forwards the stored URL/context to the canonical Library descriptor.' );

$broken_links = array(
    'missing_library_version' => array_merge( $link_entry, array( 'versions' => array() ) ),
    'wrong_destination' => array_merge( $link_entry, array( 'versions' => array( array_merge( $link_entry['versions'][0], array( 'external_url' => 'https://other.example.test/not-the-session-reference' ) ) ) ) ),
    'hosted_not_link' => array_merge( $link_entry, array( 'versions' => array( array_merge( $link_entry['versions'][0], array( 'external_url' => '', 'reader_url' => 'https://library.example.test/reader/1401' ) ) ) ) ),
);
// Extra ready Library versions cannot silently replace the exact published
// external URL, while unrelated versions do not make it unavailable.
Free_Library_Document_Resource_Service::$extra_descriptors[951] = array_merge(
    $link_entry, array( 'versions' => array(
        $link_entry['versions'][0],
        array_merge( $link_entry['versions'][0], array( 'id' => 1499, 'external_url' => 'https://example.org/other-ready-link' ) ),
    ) )
);
$other_ready = IARF_LMS_Document_Resource_Resolver::resolve( $link, $link_args );
$choice_exact = document_primary_choice( $other_ready, 951 );
document_primary_assert( ! empty( $choice_exact['available'] ) && 1 === count( $choice_exact['versions'] ) && $link_url === $choice_exact['versions'][0]['external_url'], 'Other ready versions cannot mask or replace the exact published external link.' );

Free_Library_Document_Resource_Service::$extra_descriptors[951] = array_merge(
    $link_entry, array( 'versions' => array(
        $link_entry['versions'][0],
        array_merge( $link_entry['versions'][0], array( 'id' => 1498 ) ),
    ) )
);
$duplicated = IARF_LMS_Document_Resource_Resolver::resolve( $link, $link_args );
document_primary_assert( empty( document_primary_choice( $duplicated, 951 )['available'] ), 'Duplicate same-URL versions fail closed rather than choosing arbitrarily.' );
Free_Library_Document_Resource_Service::$extra_descriptors[951] = $link_entry;

foreach ( $broken_links as $label => $bad_descriptor ) {
    Free_Library_Document_Resource_Service::$extra_descriptors[951] = $bad_descriptor;
    $bad = IARF_LMS_Document_Resource_Resolver::resolve( $link, $link_args );
    document_primary_assert( empty( document_primary_choice( $bad, 951 )['available'] ), $label . ' must fail closed.' );
    document_primary_assert( is_wp_error( IARF_LMS_Document_Resource_Resolver::resolve_download( $link, $link_args ) ), $label . ' must never produce an alternate URL.' );
}
Free_Library_Document_Resource_Service::$extra_descriptors[951] = $link_entry;
foreach ( array(
    array_merge( $link, array( 'context' => 'resource' ) ),
    array_merge( $link, array( 'library_sync_mode' => 'linked' ) ),
    array_merge( $link, array( 'url' => 'javascript:alert(1)' ) ),
    array_merge( $link, array( 'url' => 'https://example.test/wp-json/free-library/v1/downloads/version/1401' ) ),
    array_merge( $link, array( 'url' => 'https://example.test/?rest_route=%2Ffree-library%2Fv1%2Fdownloads%2Fversion%2F1401' ) ),
    array_merge( $link, array( 'url' => 'https://example.test/?rest_route=/iarf-lms/v1/courses/77/attachments/123/download' ) ),
) as $not_owned_link ) {
    document_primary_reset_calls();
    $invalid = IARF_LMS_Document_Resource_Resolver::resolve( $not_owned_link, $link_args );
    document_primary_assert( empty( document_primary_choice( $invalid, 951 )['available'] ) && array() === Free_Library_Document_Resource_Service::$batch_requests, 'Only an explicitly owned safe external link may discover a URL version.' );
}

if ( function_exists( 'proc_open' ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.proc_open_proc_open, WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- The separate local PHP process proves optional-Library compatibility without external I/O.
	$process = proc_open(
		array( PHP_BINARY, __FILE__, '--library-absence' ),
		array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		),
		$pipes
	);
	document_primary_assert( is_resource( $process ), 'Could not start the isolated Library-absence process.' );
	fclose( $pipes[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close a local subprocess pipe in this fixture.
	$child_stdout = (string) stream_get_contents( $pipes[1] );
	$child_stderr = (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close a local subprocess pipe in this fixture.
	fclose( $pipes[2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close a local subprocess pipe in this fixture.
	$child_status = proc_close( $process );
	document_primary_assert(
		0 === $child_status && str_contains( $child_stdout, 'Library-absence case passed' ),
		'Library-absence subprocess failed: ' . trim( $child_stdout . ' ' . $child_stderr )
	);
} else {
	echo "SKIP: proc_open is unavailable; separate-process Library-absence case was not run.\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed CLI test status only.
}

// A batch reads each exact projection once, however many placements pin it, and a later batch reads it again.
$memo_tracks = array();
$memo_inputs = array();
for ( $memo_index = 0; $memo_index < 10; ++$memo_index ) {
	$memo_tracks[] = document_primary_track( 300 + $memo_index, 'attachment', 200 + $memo_index, 'main', 'ready', true, array( document_primary_source( 904, 'ready', true ) ) );
	$memo_inputs[] = array( 'id' => 200 + $memo_index, 'library_item_id' => 100, 'file_version_id' => 41, 'document_options' => array() );
}
$memo_args = array_merge( $base_args, array( 'media_tracks' => $memo_tracks ) );
document_primary_reset_calls();
$wpdb->reset_counts();
$memo_results = IARF_LMS_Document_Resource_Resolver::resolve_many( $memo_inputs, $memo_args );
document_primary_assert( 1 === $wpdb->projection_reads, 'Ten placements pinning one exact copy should read its projection once per batch (read ' . $wpdb->projection_reads . ' times).' );
document_primary_assert( 10 === count( $memo_results ) && array() === array_filter( $memo_results, 'is_wp_error' ), 'Every placement pinning the shared copy should resolve.' );
$memo_choices = array_map( static function ( $result ) {
	return document_primary_version_ids( document_primary_choice( $result, 100 ) );
}, $memo_results );
document_primary_assert( 1 === count( array_unique( array_map( 'json_encode', $memo_choices ) ) ), 'Placements sharing one exact copy should all select the same version.' );
$wpdb->reset_counts();
IARF_LMS_Document_Resource_Resolver::resolve_many( array( $memo_inputs[0] ), array_merge( $base_args, array( 'media_tracks' => array( $memo_tracks[0] ) ) ) );
document_primary_assert( 1 === $wpdb->projection_reads, 'A later batch must read the projection again rather than reuse an earlier batch\'s lookup.' );

echo "LMS canonical document primary source tests passed.\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed CLI test result only.
