<?php
/** Focused publication contracts using the real builder, finalizer and selection service. */
declare(strict_types=1);

if ( in_array( '--missing-library', $argv, true ) || in_array( '--legacy-library', $argv, true ) ) {
    define( 'ABSPATH', __DIR__ . '/' );
    class WP_Error {
        public function __construct( public string $code, public string $message = '', public array $data = [] ) {}
        public function get_error_code(): string { return $this->code; }
        public function get_error_data(): array { return $this->data; }
    }
    function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
    function sanitize_key( $value ) { return strtolower( (string) $value ); }
    if ( in_array( '--legacy-library', $argv, true ) ) {
        class Free_Library_Document_Resource_Service {}
    }
    require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-resource-publication-service.php';
    $owned = [ 'id' => 21, 'course_id' => 41, 'library_sync_mode' => 'owned', 'library_item_id' => 80 ];
    $tracks = [ [ 'entity_type' => 'attachment', 'entity_id' => 21, 'role' => 'main', 'readiness_status' => 'ready', 'sources' => [ [ 'library_version_id' => 1, 'readiness_status' => 'ready' ] ] ] ];
    $mapping = [ 'entities' => [ 'attachment' => [ 21 => 80 ] ] ];
    $empty = IARF_LMS_Resource_Publication_Service::finalize_snapshot( 41, [ $owned ], [], $mapping );
    $ready = IARF_LMS_Resource_Publication_Service::finalize_snapshot( 41, [ $owned ], $tracks, $mapping );
    $linked = $owned;
    $linked['library_sync_mode'] = 'linked';
    $reference = IARF_LMS_Resource_Publication_Service::validate_snapshot( 41, [ $linked ], [] );
    $alternative = $owned;
    $alternative['document_options'] = [ [ 'library_item_id' => 200, 'version_ids' => [ 7 ] ] ];
    $option = IARF_LMS_Resource_Publication_Service::validate_snapshot( 41, [ $alternative ], [] );
    if ( ! is_array( $empty ) || [ 'attachments', 'media_tracks' ] !== array_keys( $empty ) || [] !== $empty['media_tracks'] || 80 !== $empty['attachments'][0]['library_item_id'] || ! is_wp_error( $ready ) || 503 !== $ready->get_error_data()['status'] || ! is_wp_error( $reference ) || 503 !== $reference->get_error_data()['status'] || ! is_wp_error( $option ) || 503 !== $option->get_error_data()['status'] ) {
        throw new RuntimeException( 'Missing optional Library must retain empty metadata but refuse ready delivery and public references.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Inert CLI diagnostic.
    }
    echo "LMS resource publication optional-Library contracts passed.\n";
    exit( 0 );
}

require_once __DIR__ . '/lms_publication_snapshot_builder_test.php';
if ( ! defined( 'OBJECT_K' ) ) define( 'OBJECT_K', 'OBJECT_K' );

$resource_publication_checks = 0;
function resource_publication_check( $condition, string $message ): void {
    ++$GLOBALS['resource_publication_checks'];
    if ( ! $condition ) throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Inert CLI assertion diagnostic.
}
function resource_publication_error( $result, string $code ): bool {
    return is_wp_error( $result ) && $code === $result->get_error_code();
}
function resource_publication_row( array $changes = [] ): array {
    return array_replace( [ 'id' => 21, 'course_id' => 41, 'library_sync_mode' => 'owned', 'library_item_id' => 999, 'document_options' => null, 'reading_starts' => null ], $changes );
}
function resource_publication_start( int $version_id, string $format = 'pdf' ): array {
    return [ 'version_id' => $version_id, 'toc_entry_id' => 'toc_' . str_repeat( 'a', 24 ), 'toc_revision' => str_repeat( 'b', 64 ), 'source_fingerprint' => str_repeat( 'c', 64 ), 'label' => 'Assigned chapter', 'target' => 'pdf' === $format ? [ 'type' => 'pdf', 'page' => 14 ] : [ 'type' => 'epub', 'href' => 'chapter.xhtml#section' ], 'source_kind' => 'manual' ];
}
function resource_publication_tracks( int $source_id = 1 ): array {
    return [ [ 'id' => 51, 'course_id' => 41, 'entity_type' => 'attachment', 'entity_id' => 21, 'role' => 'main', 'readiness_status' => 'ready', 'is_default' => true, 'sources' => [ [ 'library_version_id' => $source_id, 'readiness_status' => 'ready', 'is_default' => true ] ] ] ];
}
function resource_publication_finalize( array $attachments, array $tracks = [], array $mapping = [ 21 => 80 ] ) {
    return IARF_LMS_Resource_Publication_Service::finalize_snapshot( 41, $attachments, $tracks, [ 'entities' => [ 'attachment' => $mapping ] ] );
}

$row = resource_publication_row();
resource_publication_check( [ $row ] === IARF_LMS_Resource_Publication_Service::validate_snapshot( 41, [ $row ], [] ), 'An absent reading service must allow empty selections.' );
resource_publication_check( resource_publication_error( IARF_LMS_Resource_Publication_Service::validate_snapshot( 41, [ resource_publication_row( [ 'reading_starts' => '[{}]' ] ) ], [] ), 'resource_reading_starts_unavailable' ), 'Nonempty selections require the reading service.' );
resource_publication_check( resource_publication_error( resource_publication_finalize( [ $row ], [], [] ), 'resource_publication_mapping_missing' ), 'An old nonzero item ID must never replace a missing promotion mapping.' );
resource_publication_check( 80 === resource_publication_finalize( [ $row ] )['attachments'][0]['library_item_id'], 'Owned external metadata still requires and consumes its exact receipt.' );
$link = resource_publication_row( [ 'library_item_id' => 0, 'context' => 'link', 'url' => 'https://exhibits.example.org/item/2496' ] );
$unprojected = IARF_LMS_Resource_Publication_Service::finalize_snapshot( 41, [ $link ], [], [] );
resource_publication_check( is_array( $unprojected ) && 0 === $unprojected['attachments'][0]['library_item_id'] && [] === $unprojected['media_tracks'], 'A course without a Library job must publish a plain external link without a Library identity.' );
resource_publication_check( 0 === IARF_LMS_Resource_Publication_Service::finalize_snapshot( 41, [ resource_publication_row( [ 'context' => 'link', 'url' => 'https://exhibits.example.org/item/2496' ] ) ], [], [] )['attachments'][0]['library_item_id'], 'An unprojected link must not keep a stale Library identity.' );
resource_publication_check( resource_publication_error( resource_publication_finalize( [ $link ], [], [] ), 'resource_publication_mapping_missing' ), 'A projected course must still map every owned link.' );
resource_publication_check( 80 === resource_publication_finalize( [ $link ] )['attachments'][0]['library_item_id'], 'A projected link consumes its exact receipt.' );
resource_publication_check( resource_publication_error( IARF_LMS_Resource_Publication_Service::finalize_snapshot( 41, [ resource_publication_row( [ 'library_item_id' => 0 ] ) ], [], [] ), 'resource_publication_mapping_missing' ), 'An unprojected owned material without a link still needs a mapping.' );
resource_publication_check( 0 === IARF_LMS_Resource_Publication_Service::finalize_snapshot( 41, [ resource_publication_row( [ 'library_item_id' => 0, 'context' => 'link', 'url' => 'http://exhibits.example.org/item' ] ) ], [], [] )['attachments'][0]['library_item_id'], 'HTTP links follow the same URL contract as HTTPS links.' );
resource_publication_check( resource_publication_error( IARF_LMS_Resource_Publication_Service::finalize_snapshot( 41, [ resource_publication_row( [ 'library_item_id' => 0, 'context' => 'resource', 'url' => 'https://exhibits.example.org/item' ] ) ], [], [] ), 'resource_publication_mapping_missing' ), 'Only link-context materials may skip the projection.' );
resource_publication_check( resource_publication_error( IARF_LMS_Resource_Publication_Service::finalize_snapshot( 41, [ resource_publication_row( [ 'library_item_id' => 0, 'context' => 'link', 'url' => 'https://iarf.example/wp-json/free-library/v1/downloads/version/9' ] ) ], [], [] ), 'resource_publication_mapping_missing' ), 'An internal download route is not an external link.' );
resource_publication_check( resource_publication_error( IARF_LMS_Resource_Publication_Service::finalize_snapshot( 41, [ resource_publication_row( [ 'library_item_id' => 0, 'context' => 'link', 'url' => 'https://iarf.example/?rest_route=/iarf-lms/v1/courses/4/attachments/7/download' ] ) ], [], [] ), 'resource_publication_mapping_missing' ), 'An internal download rest_route is not an external link.' );
resource_publication_check( resource_publication_error( IARF_LMS_Resource_Publication_Service::finalize_snapshot( 41, [ resource_publication_row( [ 'library_item_id' => 0, 'context' => 'link', 'url' => 'https://user:pass@exhibits.example.org/item' ] ) ], [], [] ), 'resource_publication_mapping_missing' ), 'A credentialed URL is not a plain link.' );
resource_publication_check( resource_publication_error( IARF_LMS_Resource_Publication_Service::finalize_snapshot( 41, [ $link, resource_publication_row( [ 'id' => 22, 'library_item_id' => 0 ] ) ], [], [] ), 'resource_publication_mapping_missing' ), 'A link must not let an unmapped owned material in the same course through.' );
resource_publication_check( resource_publication_error( IARF_LMS_Resource_Publication_Service::finalize_snapshot( 41, [ $link ], resource_publication_tracks(), [] ), 'resource_publication_mapping_missing' ), 'A link with a file track still needs a mapping.' );

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-resource-reading-start-service.php';

final class Free_Library_Version_Navigation_Service {
    public static array $denied = [];
    public static array $calls = [];
    public function approved_selection_path( array $selection, int $course_id = 0 ) {
        self::$calls[] = [ 'approve', $selection['version_id'], $course_id ];
        if ( isset( self::$denied[$selection['version_id']] ) ) return new WP_Error( 'reading_revoked', 'Reading revoked.', [ 'status' => 409 ] );
        return [ 'reader_path' => '/library/read/' . $selection['version_id'], 'label' => $selection['label'], 'review_required' => true ];
    }
    public function rebind_selection( array $selection, int $version_id, int $course_id = 0 ) {
        self::$calls[] = [ 'rebind', $selection['version_id'], $version_id, $course_id ];
        $selection['version_id'] = $version_id;
        $selection['reader_path'] = '/library/read/' . $version_id;
        return $selection;
    }
}

final class Resource_Publication_DB extends Publication_Builder_Test_DB {
    public array $source_ids = [ 1 ];
    public array $current_attachment_items = [ 21 => 777 ];
    public function get_results( $query, $mode = null ) {
        if ( false !== strpos( $query, 'SELECT DISTINCT s.library_version_id' ) ) return array_map( static fn( $id ) => [ 'library_version_id' => $id ], $this->source_ids );
        if ( false !== strpos( $query, 'SELECT id, library_item_id FROM' ) ) return array_map( static fn( $item_id ) => (object) [ 'library_item_id' => $item_id ], $this->current_attachment_items );
        if ( false !== strpos( $query, 'SELECT id, library_item_id, calendar_event_id' ) ) return [];
        return parent::get_results( $query, $mode );
    }
}

publication_builder_setup();
$GLOBALS['publication_builder_state']['course']['library_item_id'] = 0;
$resource_publication_db = new Resource_Publication_DB();
$GLOBALS['wpdb'] = $resource_publication_db;
$linked = resource_publication_row( [ 'library_sync_mode' => 'linked', 'library_item_id' => 200 ] );
resource_publication_check( [ 'attachments' => [ $linked ], 'media_tracks' => [] ] === resource_publication_finalize( [ $linked ], [], [] ), 'An independent linked item must not require an owned map.' );
resource_publication_check( [ 'attachments' => [ $linked ], 'media_tracks' => [] ] === resource_publication_finalize( [ $linked ], [], [ 21 => 80 ] ), 'A projection receipt must not overwrite an independent linked identity.' );
$alternatives = resource_publication_row( [ 'document_options' => [ [ 'library_item_id' => 200, 'version_ids' => [ 7, 9 ] ] ] ] );
resource_publication_check( is_array( IARF_LMS_Resource_Publication_Service::validate_snapshot( 41, [ $alternatives ], [] ) ), 'A public pinned alternative must validate.' );
$member_linked = resource_publication_row( [ 'library_sync_mode' => 'linked', 'library_item_id' => 201 ] );
Free_Library_Document_Resource_Service::$calls = [];
Free_Library_Document_Resource_Service::$linkable_calls = [];
resource_publication_check( is_array( IARF_LMS_Resource_Publication_Service::validate_snapshot( 41, [ $member_linked ], [] ) ), 'A current member-only linked item must validate for publication.' );
resource_publication_check( [ [ 201, [] ] ] === Free_Library_Document_Resource_Service::$linkable_calls && [] === Free_Library_Document_Resource_Service::$calls, 'Member-only publication admission uses only the new canonical Library authority.' );
$member_linked_track = [ [
	'id' => 61,
	'course_id' => 41,
	'entity_type' => 'attachment',
	'entity_id' => 21,
	'role' => 'main',
	'readiness_status' => 'ready',
	'is_default' => true,
	'sources' => [ [ 'library_version_id' => 202, 'readiness_status' => 'ready', 'is_default' => true ] ],
] ];
Free_Library_Document_Resource_Service::$linkable_calls = [];
resource_publication_check( is_array( IARF_LMS_Resource_Publication_Service::validate_snapshot( 41, [ $member_linked ], $member_linked_track ) ), 'A linked resource with a selected typed main source must validate using its current exact version.' );
resource_publication_check( [ [ 201, [ 202 ] ] ] === Free_Library_Document_Resource_Service::$linkable_calls, 'Linked publication admission carries the exact typed main-track version pin.' );
unset( Free_Library_Document_Resource_Service::$public_resources[200] );
foreach ( [ $linked, $alternatives ] as $revoked ) {
    resource_publication_check( resource_publication_error( IARF_LMS_Resource_Publication_Service::validate_snapshot( 41, [ $revoked ], [] ), 'public_resource_unavailable' ), 'Fresh public withdrawal must reject both linked primary and retained alternative.' );
}
Free_Library_Document_Resource_Service::$public_resources[200] = [ 7, 9 ];
$bad = resource_publication_row( [ 'reading_starts' => '{"version_id":1}' ] );
Free_Library_Document_Resource_Service::$calls = [];
resource_publication_check( resource_publication_error( IARF_LMS_Resource_Publication_Service::validate_snapshot( 41, [ $bad ], [] ), 'invalid_reading_starts' ), 'Malformed stored selections must block preflight.' );
resource_publication_check( [] === Free_Library_Document_Resource_Service::$calls, 'Malformed selections must not reach Library.' );
$state = publication_builder_default_state();
$state['attachments'][0]['reading_starts'] = $bad['reading_starts'];
publication_builder_setup( $state );
$GLOBALS['publication_builder_state']['course']['library_item_id'] = 0;
resource_publication_check( resource_publication_error( ( new IARF_LMS_Publication_Snapshot_Builder() )->build( 41 ), 'invalid_reading_starts' ), 'The actual snapshot builder must propagate malformed selections.' );
resource_publication_check( 0 === $GLOBALS['wpdb']->writes, 'Builder validation must not mutate working state.' );

$GLOBALS['wpdb'] = $resource_publication_db;
$tracks = resource_publication_tracks();
$original_tracks = $tracks;
$stored = resource_publication_start( 1 );
$row = resource_publication_row( [ 'reading_starts' => wp_json_encode( [ $stored ] ) ] );
$original = $row;
Free_Library_Document_Resource_Service::$projections = [ '41:80:1' => 101 ];
Free_Library_Version_Navigation_Service::$calls = [];
resource_publication_check( is_array( IARF_LMS_Resource_Publication_Service::validate_snapshot( 41, [ $row ], $tracks ) ) && [] === Free_Library_Version_Navigation_Service::$calls, 'Preflight must retain approved targets without resolving a changed TOC.' );
$final = resource_publication_finalize( [ $row ], $tracks );
resource_publication_check( is_array( $final ) && 101 === json_decode( $final['attachments'][0]['reading_starts'], true )[0]['version_id'], 'Stage selection must bind to the exact promoted delivery version.' );
resource_publication_check( $row === $original, 'Publication must not rewrite working stage IDs.' );
resource_publication_check( 101 === $final['media_tracks'][0]['sources'][0]['library_version_id'] && $tracks === $original_tracks, 'Published main tracks must pin the exact delivery without changing the candidate/working stage tracks.' );
resource_publication_check( [ 'attachments', 'media_tracks' ] === array_keys( $final ), 'Finalization must return the explicit compound immutable resource contract.' );
resource_publication_check( false === strpos( $final['attachments'][0]['reading_starts'], 'reader_path' ) && false === strpos( $final['attachments'][0]['reading_starts'], '/library/' ), 'Stored reading starts must not contain request delivery fields.' );
resource_publication_check( $stored['target'] === json_decode( $final['attachments'][0]['reading_starts'], true )[0]['target'], 'Cosmetic TOC edits must preserve the approved target.' );

foreach ( [ 0, -101, '101', null, [], new WP_Error( 'projection_ambiguous', 'Ambiguous delivery.', [ 'status' => 409 ] ), new WP_Error( 'projection_missing', 'Missing delivery.', [ 'status' => 409 ] ) ] as $invalid ) {
    Free_Library_Document_Resource_Service::$projections['41:80:1'] = $invalid;
    resource_publication_check( is_wp_error( resource_publication_finalize( [ resource_publication_row() ], $tracks ) ), 'Even unassigned ready owned files must refuse missing or ambiguous delivery.' );
}
Free_Library_Document_Resource_Service::$projections['41:80:1'] = 101;
$default_tracks = resource_publication_tracks();
$default_tracks[0]['sources'] = [ [ 'library_version_id' => 9999, 'readiness_status' => 'ready' ], [ 'library_version_id' => 1, 'readiness_status' => 'ready', 'is_default' => true ] ];
$default_tracks[] = [ 'entity_type' => 'attachment', 'entity_id' => 21, 'role' => 'translated_document', 'readiness_status' => 'ready', 'is_default' => true, 'sources' => [ [ 'library_version_id' => 8888, 'readiness_status' => 'ready', 'is_default' => true ] ] ];
Free_Library_Document_Resource_Service::$calls = [];
$default_final = resource_publication_finalize( [ resource_publication_row() ], $default_tracks );
resource_publication_check( is_array( $default_final ), 'Only the shared selector default main source must require the canonical delivery proof.' );
resource_publication_check( 9999 === $default_final['media_tracks'][0]['sources'][0]['library_version_id'] && 101 === $default_final['media_tracks'][0]['sources'][1]['library_version_id'] && $default_tracks[1] === $default_final['media_tracks'][1], 'Other nondefault versions and translated-document sources must remain unchanged.' );
resource_publication_check( [ [ 'projection', 80, 1, 41 ] ] === Free_Library_Document_Resource_Service::$calls, 'Publication must use the same selected source as attachment delivery.' );
resource_publication_check( resource_publication_error( resource_publication_finalize( [ resource_publication_row() ], resource_publication_tracks( 0 ) ), 'resource_publication_source_missing' ), 'A ready track with no canonical source must not bypass delivery proof.' );
Free_Library_Version_Navigation_Service::$denied[101] = true;
resource_publication_check( resource_publication_error( resource_publication_finalize( [ $row ], $tracks ), 'reading_revoked' ), 'Fresh approved-target revocation must fail finalization.' );
Free_Library_Version_Navigation_Service::$denied = [];

$other_starts = [ resource_publication_start( 1 ), resource_publication_start( 202, 'epub' ) ];
$multi = resource_publication_row( [ 'reading_starts' => wp_json_encode( $other_starts ), 'document_options' => [ [ 'library_item_id' => 201, 'version_ids' => [ 202, 203 ] ] ] ] );
Free_Library_Document_Resource_Service::$linkable_calls = [];
$final = resource_publication_finalize( [ $multi ], $tracks );
resource_publication_check( is_array( $final ) && [ 101, 202 ] === array_column( json_decode( $final['attachments'][0]['reading_starts'], true ), 'version_id' ), 'Alternative translation and EPUB selections must retain their own exact version. ' . ( is_wp_error( $final ) ? $final->get_error_code() : '' ) );
resource_publication_check( 2 === count( json_decode( $final['attachments'][0]['reading_starts'], true ) ), 'An unassigned sibling PDF must not inherit the EPUB target.' );
resource_publication_check( [ [ 201, [ 202, 203 ] ] ] === Free_Library_Document_Resource_Service::$linkable_calls, 'Member-only pinned alternatives preserve exact requested versions through publication admission.' );


// Rewire all ready aliases of the selected scalar, leaving other source versions/states/entities byte-for-byte unchanged.
$aliases = resource_publication_tracks();
$aliases[0]['provider_metadata'] = [ 'synthetic' => 'keep-track-metadata' ];
$aliases[0]['sources'][] = [ 'library_version_id' => 1, 'readiness_status' => 'ready', 'is_default' => false, 'provider_ref' => 'keep-source-metadata' ];
$aliases[0]['sources'][] = [ 'library_version_id' => 1, 'readiness_status' => 'processing', 'is_default' => false ];
$aliases[] = [ 'course_id' => 42, 'entity_type' => 'syllabus', 'entity_id' => 21, 'role' => 'main', 'readiness_status' => 'ready', 'sources' => [ [ 'library_version_id' => 1, 'readiness_status' => 'ready' ] ] ];
$aliases[] = [ 'course_id' => 41, 'entity_type' => 'attachment', 'entity_id' => 21, 'role' => 'main', 'readiness_status' => 'processing', 'sources' => [ [ 'library_version_id' => 1, 'readiness_status' => 'ready' ] ] ];
$aliases[] = [ 'course_id' => 41, 'entity_type' => 'attachment', 'entity_id' => 22, 'role' => 'main', 'readiness_status' => 'ready', 'sources' => [ [ 'library_version_id' => 1, 'readiness_status' => 'ready' ] ] ];
$alias_input = $aliases;
$alias_final = resource_publication_finalize( [ resource_publication_row() ], $aliases );
$expected_aliases = $aliases;
$expected_aliases[0]['sources'][0]['library_version_id'] = 101;
$expected_aliases[0]['sources'][1]['library_version_id'] = 101;
resource_publication_check( is_array( $alias_final ) && $expected_aliases === $alias_final['media_tracks'] && $alias_input === $aliases, 'Only ready exact-ID references in this owned main scope may change; provider metadata and all excluded tracks/sources must survive.' );

$priority_tracks = resource_publication_tracks( 9999 );
$priority_tracks[0]['is_default'] = false;
$priority_tracks[] = resource_publication_tracks()[0];
$priority_final = resource_publication_finalize( [ resource_publication_row() ], $priority_tracks );
resource_publication_check( is_array( $priority_final ) && 9999 === $priority_final['media_tracks'][0]['sources'][0]['library_version_id'] && 101 === $priority_final['media_tracks'][1]['sources'][0]['library_version_id'], 'Default-track priority must continue coming from the shared selector.' );

$linked_tracks = resource_publication_tracks( 7 );
$linked_final = resource_publication_finalize( [ $linked ], $linked_tracks, [] );
resource_publication_check( is_array( $linked_final ) && $linked_tracks === $linked_final['media_tracks'] && [ $linked ] === $linked_final['attachments'], 'Independent linked tracks and identity must remain unchanged.' );
$no_source_tracks = resource_publication_tracks();
$no_source_tracks[0]['readiness_status'] = 'processing';
$no_source_final = resource_publication_finalize( [ resource_publication_row() ], $no_source_tracks );
resource_publication_check( is_array( $no_source_final ) && $no_source_tracks === $no_source_final['media_tracks'], 'No-ready-source metadata must not acquire an invented delivery pin.' );

$unscoped_tracks = resource_publication_tracks();
unset( $unscoped_tracks[0]['course_id'] );
resource_publication_check( resource_publication_error( resource_publication_finalize( [ resource_publication_row() ], $unscoped_tracks ), 'resource_publication_source_missing' ), 'A resolved positive source without an exact same-course ready match must fail closed.' );
$partial_input = $tracks;
$partial_result = resource_publication_finalize( [ resource_publication_row(), resource_publication_row( [ 'id' => 22 ] ) ], $tracks );
resource_publication_check( resource_publication_error( $partial_result, 'resource_publication_mapping_missing' ) && $partial_input === $tracks, 'A later resource failure must expose no partial compound result or mutate earlier candidate tracks.' );

// Exercise the actual saga finalizer with a conflicting mutable draft identity.
$method = new ReflectionMethod( IARF_LMS_Publication_Service::class, 'finalize_published_snapshot' );
$method->setAccessible( true );
$service = new IARF_LMS_Publication_Service();
$snapshot = [ 'course' => [ 'id' => 41 ], 'attachments' => [ $row ], 'media_tracks' => $tracks ];
$json = wp_json_encode( $snapshot );
$revision = (object) [ 'payload' => $json, 'checksum' => hash( 'sha256', $json ) ];
$final = $method->invoke( $service, $revision, [ 'entities' => [ 'attachment' => [ 21 => 80 ] ] ] );
resource_publication_check( is_array( $final ) && 80 === $final['attachments'][0]['library_item_id'] && 101 === json_decode( $final['attachments'][0]['reading_starts'], true )[0]['version_id'], 'The actual saga must use candidate tracks and the exact receipt, never the newer draft item.' );
$stored_payload = wp_json_encode( $final, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$stored_snapshot = json_decode( $stored_payload, true );
resource_publication_check( 101 === $stored_snapshot['media_tracks'][0]['sources'][0]['library_version_id'] && 101 === json_decode( $stored_snapshot['attachments'][0]['reading_starts'], true )[0]['version_id'] && 1 === $snapshot['media_tracks'][0]['sources'][0]['library_version_id'], 'The saga payload must serialize exact delivery child IDs while its frozen candidate retains stage IDs.' );
resource_publication_check( $json === $revision->payload && hash( 'sha256', $json ) === $revision->checksum && [ 21 => 777 ] === $resource_publication_db->current_attachment_items, 'Finalization must not mutate the candidate/checksum or adopt a conflicting mutable item identity.' );
resource_publication_check( resource_publication_error( $method->invoke( $service, $revision, [ 'entities' => [ 'attachment' => [] ] ] ), 'resource_publication_mapping_missing' ), 'The saga must propagate a missing receipt before encoding success.' );
$snapshot['attachments'] = [ $linked ];
$snapshot['media_tracks'] = [];
$json = wp_json_encode( $snapshot );
$revision = (object) [ 'payload' => $json, 'checksum' => hash( 'sha256', $json ) ];
$final = $method->invoke( $service, $revision, [] );
resource_publication_check( 200 === $final['attachments'][0]['library_item_id'], 'The actual saga must retain the independent frozen linked identity.' );
resource_publication_check( 0 === $resource_publication_db->writes, 'Finalization must not mutate working or provider state.' );
echo 'LMS resource publication tests passed: ' . (int) $resource_publication_checks . " checks.\n";
