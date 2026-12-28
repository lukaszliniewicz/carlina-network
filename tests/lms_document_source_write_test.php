<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName -- Keep the established fixture filename.
/**
 * Held canonical document-source replacement; admission is tested separately.
 *
 * @package IARF_Network_Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed -- One isolated fixture requires colocated WordPress doubles and assertion helpers.

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );

/**
 * Normalize a synthetic provider key.
 *
 * @param mixed $value Input.
 * @return string Normalized key.
 */
function sanitize_key( $value ) {
	return strtolower( (string) $value );
}

/**
 * Preserve a synthetic text value.
 *
 * @param mixed $value Input.
 * @return string Text value.
 */
function sanitize_text_field( $value ) {
	return (string) $value;
}

/**
 * Preserve a synthetic URL.
 *
 * @param mixed $value Input.
 * @return string URL value.
 */
function esc_url_raw( $value ) {
	return (string) $value;
}

/** Minimal error double used by the real replacement helper. */
class WP_Error {
	/**
	 * Retain the helper's error fields.
	 *
	 * @param string $code Error identifier.
	 * @param string $message Error message.
	 * @param array  $data Error details.
	 */
	public function __construct( public $code, public $message = '', public $data = array() ) {}
}

/**
 * Identify the fixture error double.
 *
 * @param mixed $value Input.
 * @return bool Whether this is the local error double.
 */
function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

/** Record only the source-replacement writes; no version-fetch shortcut. */
class DocumentSourceDB {
	/**
	 * Synthetic table prefix.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';
	/**
	 * Recorded source writes.
	 *
	 * @var array
	 */
	public array $writes = array();

	/**
	 * Record removal of the prior source list.
	 *
	 * @param string $table Target table.
	 * @param array  $where Exact relationship.
	 * @return int Affected rows.
	 */
	public function delete( $table, $where ) {
		$this->writes[] = array( 'delete', $table, $where );
		return 1;
	}

	/**
	 * Record a replacement source.
	 *
	 * @param string $table Target table.
	 * @param array  $row Canonical source projection.
	 * @return int Affected rows.
	 */
	public function insert( $table, $row ) {
		$this->writes[] = array( 'insert', $table, $row );
		return 1;
	}
}

/**
 * Require a source-replacement invariant.
 *
 * @param bool   $ok Required predicate.
 * @param string $message Fixed fixture failure message.
 * @throws RuntimeException When the predicate fails.
 */
function check_document( bool $ok, string $message ): void {
	if ( ! $ok ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed local fixture diagnostics are never browser output.
		throw new RuntimeException( $message );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';

// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Own the isolated database double.
$wpdb    = new DocumentSourceDB();
$version = array(
	'id'                  => 50,
	'version_role'        => 'main',
	'language_code'       => 'en',
	'timeline_group'      => 'original',
	'readiness_status'    => 'ready',
	'source_type'         => 'google_drive',
	'source_value'        => 'verified-drive-file',
	'playback_compatible' => 0,
	'file_type'           => 'pdf',
	'original_filename'   => 'reference.pdf',
	'provider_managed'    => 0,
	'source_hash'         => str_repeat( 'a', 64 ),
	'is_encrypted'        => 1,
);
$service = new IARF_LMS_Media_Variant_Writer(
	new IARF_LMS_Localization_Workflow( new IARF_LMS_Language_Registry(), new IARF_LMS_Translation_Source_Reader(), new IARF_LMS_Course_Revision_Store() ),
	new IARF_LMS_Course_Revision_Store(),
	new IARF_LMS_Media_Track_Reader()
);
$save    = new ReflectionMethod( $service, 'replace_media_sources' );
$source  = array(
	array(
		'library_version_id' => 50,
		'readiness_status'   => 'ready',
	),
);
$stale   = 'https://example.test/wp-json/iarf-lms/v1/courses/63/attachments/118/download?_wpnonce=old';
$unheld  = $save->invoke( $service, 9, $source, 'main', 'en', 'original', 'attachment' );
check_document( is_wp_error( $unheld ) && 'library_version_not_found' === $unheld->code && array() === $wpdb->writes, 'Unheld canonical version bypassed prior admission' );

foreach ( array( 'pdf', 'pptx', 'epub' ) as $format ) {
	$wpdb->writes                 = array();
	$version['file_type']         = $format;
	$version['original_filename'] = 'resource.' . $format;
	$input                        = array(
		array(
			'library_version_id' => 50,
			'readiness_status'   => 'ready',
			'is_default'         => 1,
			'source_url'         => $stale,
		),
	);
	$result                       = $save->invoke( $service, 9, $input, 'main', 'en', 'original', 'attachment', '', array( 50 => array( 'version' => $version ) ) );
	check_document( true === $result, 'Held document source rejected as non-playable' );
	$row = $wpdb->writes[1][2];
	check_document( 50 === $row['library_version_id'] && 'google_drive' === $row['provider'] && 'verified-drive-file' === $row['provider_ref'], 'Stable canonical identity not persisted' );
	check_document( '' === $row['source_url'], 'Browser delivery URL persisted on a document source' );
	check_document( 1 === $version['is_encrypted'] && $format === $version['file_type'], 'Canonical metadata was modified' );
}

$wpdb->writes = array();
$result       = $save->invoke( $service, 9, $source, 'main', 'en', 'original', 'syllabus', '', array( 50 => array( 'version' => $version ) ) );
check_document( is_wp_error( $result ) && 'library_version_not_playable' === $result->code && array() === $wpdb->writes, 'Video playback validation weakened' );

$version['source_type']  = 'url';
$version['source_value'] = $stale;
$result                  = $save->invoke( $service, 9, $source, 'main', 'en', 'original', 'attachment', '', array( 50 => array( 'version' => $version ) ) );
check_document( is_wp_error( $result ) && 'derived_media_delivery_url' === $result->code && array() === $wpdb->writes, 'Circular canonical URL accepted or partially saved' );
$draft_input = array(
	array(
		'provider'         => 'url',
		'source_url'       => $stale,
		'readiness_status' => 'draft',
	),
);
$result      = $save->invoke( $service, 9, $draft_input, 'main', 'en', 'original', 'attachment' );
check_document( is_wp_error( $result ) && array() === $wpdb->writes, 'Draft circular URL accepted' );

$version['source_value'] = 'https://example.org/reference.pdf';
$result                  = $save->invoke( $service, 9, $source, 'main', 'en', 'original', 'attachment', '', array( 50 => array( 'version' => $version ) ) );
check_document( true === $result && 'https://example.org/reference.pdf' === $wpdb->writes[1][2]['source_url'], 'Genuine external link rejected' );

echo "LMS held document source replacement tests passed.\n";
