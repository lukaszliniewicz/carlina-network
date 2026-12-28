<?php
/**
 * Canonical syllabus identities, German delivery and snapshot guards.
 *
 * @package IARF_Network_Tests
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

class WP_Error {
    private $code; private $message; private $data;
    public function __construct( $code = '', $message = '', $data = [] ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return (string) $value; }
function wp_list_pluck( $list, $field ) {
    $out = [];
    foreach ( (array) $list as $row ) { $row = (array) $row; $out[] = $row[$field] ?? null; }
    return $out;
}

function hotfix_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "German backend hotfix test failed: {$message}\n" ); exit( 1 ); }
}

/** Fake wpdb serving canonical media reads while capturing forbidden flat updates. */
final class Hotfix_Mirror_DB {
    public $prefix = 'wp_';
    public $tracks = [];
    public $sources = [];
    public $syllabus_row = [];
    public $last_update = null;
    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        foreach ( $args as $arg ) {
            $replacement = is_int( $arg ) || is_float( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
            $query = preg_replace( '/%[dsf]/', $replacement, $query, 1 );
        }
        return $query;
    }
    public function get_results( $query, $output = ARRAY_A ) {
        unset( $output );
        if ( false !== strpos( (string) $query, 'iarf_lms_media_tracks' ) ) return $this->tracks;
        if ( false !== strpos( (string) $query, 'iarf_lms_media_sources' ) ) return $this->sources;
        return [];
    }
    public function get_row( $query, $output = ARRAY_A ) {
        unset( $output );
        if ( false !== strpos( (string) $query, 'iarf_lms_syllabus' ) ) return $this->syllabus_row;
        return null;
    }
    public function get_var( $query ) { return null; }
    public function update( $table, $data, $where ) {
        $this->last_update = [ 'table' => $table, 'data' => $data, 'where' => $where ];
        return 1;
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';

$service = new IARF_LMS_Media_Variant_Writer(
    new IARF_LMS_Localization_Workflow( new IARF_LMS_Language_Registry(), new IARF_LMS_Translation_Source_Reader(), new IARF_LMS_Course_Revision_Store() ),
    new IARF_LMS_Course_Revision_Store(),
	new IARF_LMS_Media_Track_Reader()
);
$reader  = new IARF_LMS_Media_Track_Reader();
hotfix_assert( ! method_exists( $service, 'project_legacy_media' ), 'canonical writer still exposes the retired mirror projector' );

function hotfix_track( int $id, string $role, string $lang, string $timeline ): array {
    return [
        'id' => $id, 'course_id' => 63, 'entity_type' => 'syllabus', 'entity_id' => 10,
        'role' => $role, 'language_code' => $lang, 'timeline_group' => $timeline,
        'is_default' => true, 'sort_order' => 0, 'readiness_status' => 'ready',
    ];
}
function hotfix_source( int $id, int $track_id, int $version, string $provider = 'library', string $ref = '' ): array {
    return [
        'id' => $id, 'track_id' => $track_id, 'library_version_id' => $version,
        'provider' => $provider, 'provider_ref' => $ref ?: (string) $version,
        'readiness_status' => 'ready', 'is_default' => 1, 'provider_managed' => 1,
        'source_url' => '',
    ];
}
/**
 * Read a canonical media snapshot and preserve every flat syllabus field.
 *
 * @param object $service Canonical writer whose projector is retired.
 * @param object $reader Canonical media reader.
 * @param array  $tracks Logical tracks after the operation.
 * @param array  $sources Canonical sources after the operation.
 * @param array  $syllabus_row Legacy preimage.
 * @param array  $focus Historical operation identity.
 * @return array Canonical tracks keyed by ID.
 */
function hotfix_run_canonical( $service, $reader, array $tracks, array $sources, array $syllabus_row, $focus ): array {
	unset( $focus );
	$db               = new Hotfix_Mirror_DB();
	$db->tracks       = $tracks;
	$db->sources      = $sources;
	$db->syllabus_row = $syllabus_row;
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Own the isolated canonical media database double.
	$GLOBALS['wpdb'] = $db;
	$canonical       = $reader->get_media_tracks( 63, true );
	hotfix_assert( ! method_exists( $service, 'project_legacy_media' ) && null === $db->last_update && $syllabus_row === $db->syllabus_row, 'canonical media read changed flat syllabus fields' );
	$result = array();
	foreach ( $canonical as $track ) {
		$result[ $track['id'] ] = $track;
	}
	return $result;
}

// 1. Deleting DE retains the exact canonical EN subtitle.
$data = hotfix_run_canonical(
	$service,
	$reader,
    [ hotfix_track( 11, 'subtitle', 'en', 'original' ) ],
    [ hotfix_source( 101, 11, 101 ) ],
    [ 'file_version_id' => 0, 'youtube_id' => null, 'gdrive_file_id' => null, 'subtitle_version_id' => 101, 'subtitle_gdrive_id' => null, 'subtitle_language' => 'en' ],
    [ 'id' => 12, 'role' => 'subtitle', 'language_code' => 'de', 'timeline_group' => 'original', 'entity_type' => 'syllabus', 'entity_id' => 10 ]
);
hotfix_assert( array( 11 ) === array_keys( $data ) && 'en' === $data[11]['language_code'] && 101 === $data[11]['sources'][0]['library_version_id'], 'deleting DE must retain the exact canonical EN subtitle' );

// 2. Deleting EN leaves DE under its own canonical identity.
$data = hotfix_run_canonical(
	$service,
	$reader,
    [ hotfix_track( 12, 'subtitle', 'de', 'original' ) ],
    [ hotfix_source( 102, 12, 102 ) ],
    [ 'file_version_id' => 0, 'youtube_id' => null, 'gdrive_file_id' => null, 'subtitle_version_id' => 101, 'subtitle_gdrive_id' => null, 'subtitle_language' => 'en' ],
    [ 'id' => 11, 'role' => 'subtitle', 'language_code' => 'en', 'timeline_group' => 'original', 'entity_type' => 'syllabus', 'entity_id' => 10 ]
);
hotfix_assert( array( 12 ) === array_keys( $data ) && 'de' === $data[12]['language_code'] && 102 === $data[12]['sources'][0]['library_version_id'], 'deleting EN must retain DE under its own canonical identity' );

// 3. Reuploading the same language/timeline selects the exact new canonical.
$data = hotfix_run_canonical(
	$service,
	$reader,
    [ hotfix_track( 13, 'subtitle', 'de', 'original' ) ],
    [ hotfix_source( 103, 13, 103 ) ],
    [ 'file_version_id' => 0, 'youtube_id' => null, 'gdrive_file_id' => null, 'subtitle_version_id' => 0, 'subtitle_gdrive_id' => null, 'subtitle_language' => null ],
    [ 'id' => 13, 'role' => 'subtitle', 'language_code' => 'de', 'timeline_group' => 'original', 'entity_type' => 'syllabus', 'entity_id' => 10 ]
);
hotfix_assert( array( 13 ) === array_keys( $data ) && 'de' === $data[13]['language_code'] && 103 === $data[13]['sources'][0]['library_version_id'], 'reuploaded DE lost its exact canonical source' );

// 4. Deleting video leaves both canonical subtitle identities.
$data = hotfix_run_canonical(
	$service,
	$reader,
    [ hotfix_track( 21, 'subtitle', 'en', 'original' ), hotfix_track( 22, 'subtitle', 'de', 'original' ) ],
    [ hotfix_source( 201, 21, 101 ), hotfix_source( 202, 22, 102 ) ],
    [ 'file_version_id' => 201, 'youtube_id' => null, 'gdrive_file_id' => null, 'subtitle_version_id' => 101, 'subtitle_gdrive_id' => null, 'subtitle_language' => 'en' ],
    [ 'id' => 30, 'role' => 'main', 'language_code' => 'en', 'timeline_group' => 'original', 'entity_type' => 'syllabus', 'entity_id' => 10 ]
);
hotfix_assert( array( 21, 22 ) === array_keys( $data ) && 'subtitle' === $data[21]['role'] && 'subtitle' === $data[22]['role'] && 101 === $data[21]['sources'][0]['library_version_id'] && 102 === $data[22]['sources'][0]['library_version_id'], 'deleted video must leave both canonical subtitle identities' );

// 5. Same-timeline reupload exposes the new canonical source and retained subtitles.
$data = hotfix_run_canonical(
	$service,
	$reader,
    [ hotfix_track( 31, 'main', 'en', 'original' ), hotfix_track( 21, 'subtitle', 'en', 'original' ) ],
    [ hotfix_source( 301, 31, 202 ), hotfix_source( 201, 21, 101 ) ],
    [ 'file_version_id' => 0, 'youtube_id' => null, 'gdrive_file_id' => null, 'subtitle_version_id' => 101, 'subtitle_gdrive_id' => null, 'subtitle_language' => 'en' ],
    [ 'id' => 31, 'role' => 'main', 'language_code' => 'en', 'timeline_group' => 'original', 'entity_type' => 'syllabus', 'entity_id' => 10 ]
);
hotfix_assert( 'original' === $data[31]['timeline_group'] && 202 === $data[31]['sources'][0]['library_version_id'] && 101 === $data[21]['sources'][0]['library_version_id'], 'same-timeline reupload must retain canonical video and subtitle sources' );

// 6. A different-timeline video retains independent canonical identities.
$data = hotfix_run_canonical(
	$service,
	$reader,
    [ hotfix_track( 30, 'main', 'en', 'original' ), hotfix_track( 32, 'main', 'en', 'recut' ) ],
    [ hotfix_source( 301, 30, 201 ), hotfix_source( 302, 32, 203 ) ],
    [ 'file_version_id' => 201, 'youtube_id' => null, 'gdrive_file_id' => null, 'subtitle_version_id' => 0, 'subtitle_gdrive_id' => null, 'subtitle_language' => null ],
    [ 'id' => 32, 'role' => 'main', 'language_code' => 'en', 'timeline_group' => 'recut', 'entity_type' => 'syllabus', 'entity_id' => 10 ]
);
hotfix_assert( 'original' === $data[30]['timeline_group'] && 'recut' === $data[32]['timeline_group'] && 201 === $data[30]['sources'][0]['library_version_id'] && 203 === $data[32]['sources'][0]['library_version_id'], 'recut video must retain independent canonical timeline identities' );

// 7. German dub and English main retain distinct canonical roles.
$data = hotfix_run_canonical(
	$service,
	$reader,
    [ hotfix_track( 30, 'main', 'en', 'original' ), hotfix_track( 33, 'dub', 'de', 'original' ) ],
    [ hotfix_source( 301, 30, 201 ), hotfix_source( 303, 33, 204 ) ],
    [ 'file_version_id' => 201, 'subtitle_version_id' => 101, 'subtitle_language' => 'en' ],
    [ 'id' => 33, 'role' => 'dub', 'language_code' => 'de', 'timeline_group' => 'original' ]
);
hotfix_assert( 'main' === $data[30]['role'] && 'en' === $data[30]['language_code'] && 201 === $data[30]['sources'][0]['library_version_id'] && 'dub' === $data[33]['role'] && 'de' === $data[33]['language_code'] && 204 === $data[33]['sources'][0]['library_version_id'], 'dub update must preserve distinct canonical roles and languages' );

// 8. Removing English main must not silently substitute the retained German dub.
$data = hotfix_run_canonical(
	$service,
	$reader,
    [ hotfix_track( 33, 'dub', 'de', 'original' ) ],
    [ hotfix_source( 303, 33, 204 ) ],
    [ 'file_version_id' => 201, 'subtitle_version_id' => 101, 'subtitle_language' => 'en' ],
    [ 'id' => 30, 'role' => 'main', 'language_code' => 'en', 'timeline_group' => 'original' ]
);
hotfix_assert( array( 33 ) === array_keys( $data ) && 'dub' === $data[33]['role'] && 'de' === $data[33]['language_code'], 'removing main must leave the retained dub under its own role and language' );

// 9. Same-language recuts retain independent canonical subtitle timelines.
$data = hotfix_run_canonical(
	$service,
	$reader,
    [ hotfix_track( 12, 'subtitle', 'de', 'original' ), hotfix_track( 14, 'subtitle', 'de', 'recut' ) ],
    [ hotfix_source( 102, 12, 102 ), hotfix_source( 104, 14, 104 ) ],
    [ 'file_version_id' => 201, 'subtitle_version_id' => 102, 'subtitle_language' => 'de' ],
    [ 'id' => 14, 'role' => 'subtitle', 'language_code' => 'de', 'timeline_group' => 'recut' ]
);
hotfix_assert( 'original' === $data[12]['timeline_group'] && 'recut' === $data[14]['timeline_group'] && 102 === $data[12]['sources'][0]['library_version_id'] && 104 === $data[14]['sources'][0]['library_version_id'], 'same-language recut must retain both canonical subtitle timelines' );

// 10. German registry/delivery/publication gates stay ordinary (static contract).
$root = dirname( __DIR__ );
$installer = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php' );
$localization_workflow = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-workflow.php' );
$publication = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php' );
hotfix_assert( str_contains( $installer, "[ 'de', 'German', 'Deutsch', 'ltr', 'de', 0 ]" ), 'DE registry seed with ltr/youtube de is required' );
hotfix_assert( IARF_LMS_Localization_Service::DELIVERY_LEVELS === [ 'text', 'subtitled', 'dubbed' ], 'text/subtitled/dubbed delivery levels are required' );
hotfix_assert( 'de' === IARF_LMS_Localization_Service::normalize_language( 'ge' ) && 'de' === IARF_LMS_Localization_Service::normalize_language( 'german' ), 'legacy ge/german aliases must normalize to de' );
hotfix_assert( str_contains( $publication, "'has_translated_session'" ) && str_contains( $publication, "'translation_no_learner_ready_session'" ), 'DE publication still requires a learner-ready translated session' );
hotfix_assert( str_contains( $publication, "'stale_target_subtitle_candidate'" ) && str_contains( $publication, "'unbound_target_subtitle_candidate'" ), 'stale/unbound target bindings must block publication' );
hotfix_assert( str_contains( $localization_workflow, "'publication_request_required'" ) && str_contains( $localization_workflow, 'Publication requires a course publication request' ), 'text translation must not bypass the course publication gate' );

echo "German backend media-lifecycle hotfix test passed.\n";
