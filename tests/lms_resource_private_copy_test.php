<?php
/** Atomic private-copy writer checks using the existing isolated draft database. */
declare(strict_types=1);
require __DIR__ . '/lms_resource_draft_writer_test.php';

final class Free_Library_Course_Resource_Copy_Service {
    public static string $fault = '';
    public static int $copies = 0;
    public static function describe_source( $item_id, array $pins = array() ) {
        global $wpdb;
        $item = $wpdb->library_items[ $item_id ] ?? array();
        if ( 55 !== ( $item['author_id'] ?? null ) || 'private' !== ( $item['visibility'] ?? null ) ) return new WP_Error( 'private_source_forbidden', '', array( 'status' => 403 ) );
        return array( 'item_id' => $item_id, 'content_access' => 'private', 'versions' => array( array( 'id' => 950, 'file_type' => 'pdf' ) ) );
    }
    public static function stage_copy( int $course_id, int $resource_id, int $source_item_id, int $source_version_id ) {
        global $wpdb;
        resource_writer_check( $wpdb->transaction_open && isset( $wpdb->attachments[ $resource_id ] ), 'copy service called outside the transaction or before the exact relationship exists' );
        resource_writer_check( empty( $wpdb->attachments[ $resource_id ]['reading_starts'] ), 'original source selection was persisted before the staged pin exists' );
        ++self::$copies;
        $version = $wpdb->library_versions[ $source_version_id ];
        $version['id'] = 951;
        $version['item_id'] = 0;
        $version['author_id'] = 55;
        $version['provider_managed'] = 0;
        $version['source_version_id'] = $source_version_id;
        $claim = array( 'contract_version' => 1, 'course_id' => $course_id, 'resource_id' => $resource_id, 'source_item_id' => $source_item_id, 'source_version_id' => $source_version_id, 'actor_id' => 55, 'source_fingerprint' => str_repeat( 'c', 64 ) );
        if ( 'claim' === self::$fault ) $claim['resource_id']++;
        if ( 'claim_fingerprint' === self::$fault ) $claim['source_fingerprint'] = str_repeat( 'e', 64 );
        if ( 'claim_type' === self::$fault ) $claim['actor_id'] = '55';
        if ( 'lineage' === self::$fault ) $version['source_version_id'] = 999;
        if ( 'storage' === self::$fault ) $version['source_value'] = 'unrelated-object';
        if ( 'managed' === self::$fault ) $version['provider_managed'] = 1;
        if ( 'attached' === self::$fault ) $version['item_id'] = $source_item_id;
        $version['source_metadata'] = json_encode( array( 'lms_resource_copy_claim' => $claim ) );
        $wpdb->library_versions[951] = $version;
        if ( 'error' === self::$fault ) return new WP_Error( 'copy_failed', '', array( 'status' => 503 ) );
        return array( 'version_id' => 'receipt_type' === self::$fault ? '951' : 951 );
    }
}
if ( '--incompatible-toc' === ( $argv[1] ?? '' ) ) {
    final class Free_Library_Version_TOC_Service {
        public static string $fault = '';
        public function canonicalize_entries( array $entries ): array { return $entries; }
    }
} elseif ( '--missing-toc' !== ( $argv[1] ?? '' ) ) {
    final class Free_Library_Version_TOC_Service {
        public static string $fault = '';
        public static array $fingerprint_versions = array();
        public function __construct() {
            if ( '--throwing-toc-constructor' === ( $GLOBALS['argv'][1] ?? '' ) ) throw new RuntimeException( 'synthetic canonical TOC construction failure' );
        }
        public function source_fingerprint( $version ) {
            self::$fingerprint_versions[] = $version;
            if ( 'throws' === self::$fault ) throw new RuntimeException( 'synthetic canonical fingerprint error' );
            return 'malformed' === self::$fault ? 'bad-fingerprint' : str_repeat( 'c', 64 );
        }
        public function canonicalize_entries( array $entries ): array { return $entries; }
    }
}

final class Free_Library_Version_Navigation_Service {
    public static string $fault = '';
    public static array $calls = array();
    public function resolve_selection( $version_id, $entry, $revision, $fingerprint, $course_id ) {
        self::$calls[] = array( 'resolve', $version_id, $course_id );
        if ( 'resolve' === self::$fault || ( 'staged_resolve' === self::$fault && 951 === $version_id ) || ( 950 === $version_id && str_repeat( 'c', 64 ) !== $fingerprint ) ) return new WP_Error( 'stale_selection', '', array( 'status' => 409 ) );
        $epub = 'application/epub+zip' === $GLOBALS['wpdb']->library_versions[ $version_id ]['file_type'];
        return array( 'version_id' => $version_id, 'toc_entry_id' => $entry, 'toc_revision' => $revision, 'source_fingerprint' => $fingerprint, 'label' => 'Chapter', 'source_kind' => $epub ? 'epub3_nav' : 'pdf_outline', 'target' => $epub ? array( 'type' => 'epub', 'href' => 'Text/chapter.xhtml#section' ) : array( 'type' => 'pdf', 'page' => 14 ) );
    }
    public function rebind_selection( array $selection, $version_id, $course_id ) {
        self::$calls[] = array( 'rebind', $selection['version_id'], $version_id, $course_id );
        global $wpdb;
        resource_writer_check( in_array( $version_id, array_column( $wpdb->media_sources, 'library_version_id' ), true ), 'selection rebound before the staged source pin exists' );
        if ( 'rebind' === self::$fault ) return new WP_Error( 'rebind_failed', '', array( 'status' => 409 ) );
        $selection['version_id'] = $version_id;
        $selection['source_fingerprint'] = str_repeat( 'd', 64 );
        return $selection;
    }
}
function private_copy_db(): Resource_Draft_Memory_DB {
    $db = resource_writer_database();
    $db->library_items[701]['author_id'] = 55;
    $db->library_items[701]['visibility'] = 'private';
    $db->library_versions[950]['is_encrypted'] = 1;
    $db->library_versions[950]['original_filename'] = 'source.pdf';
    $GLOBALS['private_copy_fail_selection_save'] = false;
    Free_Library_Course_Resource_Copy_Service::$copies = 0;
    Free_Library_Course_Resource_Copy_Service::$fault = '';
    if ( class_exists( 'Free_Library_Version_TOC_Service' ) ) Free_Library_Version_TOC_Service::$fault = '';
    Free_Library_Version_Navigation_Service::$fault = '';
    Free_Library_Version_Navigation_Service::$calls = array();
    return $db;
}
$private_fields = array( 'title' => 'Private course copy', 'private_library_item_id' => 701, 'library_version_id' => 950, 'library_item_id' => 0, 'library_sync_mode' => 'owned' );
$pin = array( 'version_id' => 950, 'toc_entry_id' => 'toc_' . str_repeat( 'a', 24 ), 'toc_revision' => str_repeat( 'b', 64 ), 'source_fingerprint' => str_repeat( 'c', 64 ) );

if ( in_array( $argv[1] ?? '', array( '--missing-toc', '--incompatible-toc', '--throwing-toc-constructor' ), true ) ) {
    $db = private_copy_db();
    $result = $writer->mutate_resource( 5, 'create', 0, 0, $private_fields, 8 );
    resource_writer_check( is_wp_error( $result ) && 503 === $result->get_error_data()['status'] && ! isset( $db->library_versions[951] ), 'missing/incompatible/throwing canonical fingerprint authority did not roll back copy' );
    fwrite( STDOUT, "PASS: unavailable canonical fingerprint authority fails closed\n" );
    exit;
}
resource_writer_check( ! ( new ReflectionMethod( Free_Library_Version_TOC_Service::class, 'source_fingerprint' ) )->isStatic(), 'canonical TOC fingerprint fixture must expose the actual instance method' );
$db = private_copy_db();
$original = $db->library_versions[950];
$result = $writer->mutate_resource( 5, 'create', 0, 0, $private_fields + array( 'reading_starts' => array( $pin ) ), 8 );
resource_writer_check( ! is_wp_error( $result ), 'private-copy create failed: ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
resource_writer_check( $original === end( Free_Library_Version_TOC_Service::$fingerprint_versions ), 'canonical fingerprint authority did not receive the locked original version' );
resource_writer_check( 1 === Free_Library_Course_Resource_Copy_Service::$copies && 9 === $db->content_revision && $original === $db->library_versions[950], 'copy changed original or did not advance once' );
$selections = json_decode( $result['resource']['reading_starts'], true );
resource_writer_check( 951 === $selections[0]['version_id'] && str_repeat( 'd', 64 ) === $selections[0]['source_fingerprint'] && 14 === $selections[0]['target']['page'], 'original selection was not canonically rebound and read back' );
resource_writer_check( array( 'library_item', 'library_version', 'course_revision' ) === array_slice( $db->binding_lock_order, 0, 3 ), 'private source locks did not precede the revision lock' );
resource_writer_check( array( 'resolve', 950, 5 ) === Free_Library_Version_Navigation_Service::$calls[0] && array( 'rebind', 950, 951, 5 ) === Free_Library_Version_Navigation_Service::$calls[1], 'original pin was not revalidated before canonical rebind' );

foreach ( array( array( null, 'en', 'en' ), array( '', 'en', 'en' ), array( 'und', 'en', 'en' ), array( 'pl', 'en', 'pl' ), array( null, null, 'und' ) ) as list( $file_language, $item_language, $expected_language ) ) {
    $db = private_copy_db();
    $db->library_items[701]['language_code'] = $item_language;
    $db->library_versions[950]['language_code'] = $file_language;
    $source_before = array( $db->library_items[701], $db->library_versions[950] );
    $result = $writer->mutate_resource( 5, 'create', 0, 0, $private_fields, 8 );
    resource_writer_check( ! is_wp_error( $result ), 'copy with undeclared document language failed' );
    $tracks = array_values( array_filter( $db->tracks, static function( array $track ) use ( $result ): bool { return 'attachment' === $track['entity_type'] && $result['resource_id'] === $track['entity_id'] && 'main' === $track['role']; } ) );
    resource_writer_check( 1 === count( $tracks ) && $expected_language === $tracks[0]['language_code'], 'copy did not prefer the document language then inherit the locked item language' );
    resource_writer_check( $source_before === array( $db->library_items[701], $db->library_versions[950] ) && $file_language === $db->library_versions[951]['language_code'], 'language inheritance mutated the private source or staged version metadata' );
}

foreach ( array( 'error', 'receipt_type', 'claim', 'claim_type', 'claim_fingerprint', 'fingerprint_malformed', 'fingerprint_throws', 'storage', 'lineage', 'managed', 'attached', 'source', 'resolve', 'staged_resolve', 'rebind', 'selection_save', 'selection_readback', 'receipt', 'readback' ) as $fault ) {
    $db = private_copy_db();
    $before = array( $db->attachments, $db->library_versions, $db->tracks, $db->media_sources );
    if ( 'fingerprint_malformed' === $fault ) Free_Library_Version_TOC_Service::$fault = 'malformed';
    elseif ( 'fingerprint_throws' === $fault ) Free_Library_Version_TOC_Service::$fault = 'throws';
    elseif ( 'source' === $fault ) $db->fail_binding_source_insert = true;
    elseif ( 'selection_save' === $fault ) $GLOBALS['private_copy_fail_selection_save'] = true;
    elseif ( 'selection_readback' === $fault ) $db->fail_readback_on = 2;
    elseif ( 'readback' === $fault ) $db->fail_binding_source_readback = true;
    elseif ( in_array( $fault, array( 'resolve', 'staged_resolve', 'rebind' ), true ) ) Free_Library_Version_Navigation_Service::$fault = $fault;
    else Free_Library_Course_Resource_Copy_Service::$fault = $fault;
    $result = $writer->mutate_resource( 5, 'create', 0, 0, $private_fields + array( 'reading_starts' => array( $pin ) ), 8, static function( $response ) use ( $fault, $db ) {
        $db->receipts[1] = $response;
        return 'receipt' !== $fault;
    } );
    resource_writer_check( is_wp_error( $result ) && true === ( $result->get_error_data()['resource_effects_absent'] ?? false ), $fault . ' did not fail with verified rollback' );
    resource_writer_check( $before === array( $db->attachments, $db->library_versions, $db->tracks, $db->media_sources ) && array() === $db->receipts && 8 === $db->content_revision, $fault . ' left copied rows, pins, revision or receipt' );
}
foreach ( array( 77, 99 ) as $foreign_owner ) {
    $db = private_copy_db();
    $db->library_items[701]['author_id'] = $foreign_owner;
    $result = $writer->mutate_resource( 5, 'create', 0, 0, $private_fields, 8 );
    resource_writer_check( is_wp_error( $result ) && 403 === $result->get_error_data()['status'] && 0 === Free_Library_Course_Resource_Copy_Service::$copies, 'administrator read authority admitted another owner source' );
}
foreach ( array( array( 'library_sync_mode' => 'linked' ), array( 'url' => 'https://example.org/source' ), array( 'private_library_item_id' => '701' ), array( 'library_version_id' => '950' ), array( 'library_item_id' => 701 ), array( 'document_options' => array( array( 'library_item_id' => 701 ) ) ), array( 'reading_starts' => array( array_replace( $pin, array( 'version_id' => 999 ) ) ) ), array( 'reading_starts' => array( $pin, array_replace( $pin, array( 'version_id' => 999 ) ) ) ) ) as $invalid ) {
    $db = private_copy_db();
    $result = $writer->mutate_resource( 5, 'create', 0, 0, array_replace( $private_fields, $invalid ), 8 );
    resource_writer_check( is_wp_error( $result ) && 0 === Free_Library_Course_Resource_Copy_Service::$copies && 8 === $db->content_revision, 'incompatible private intent was accepted' );
}
foreach ( array( 'update', 'detach' ) as $operation ) {
    $db = private_copy_db();
    $result = $writer->mutate_resource( 5, $operation, 101, 10, $private_fields, 8 );
    resource_writer_check( is_wp_error( $result ) && 0 === Free_Library_Course_Resource_Copy_Service::$copies, 'private copy was not create-only' );
}
$db = private_copy_db();
$result = $writer->mutate_resource( 5, 'create', 0, 0, $private_fields, 7 );
resource_writer_check( is_wp_error( $result ) && 'course_revision_conflict' === $result->get_error_code() && 0 === Free_Library_Course_Resource_Copy_Service::$copies, 'stale revision created a copy' );


$db = private_copy_db();
$db->library_versions[950]['file_type'] = 'application/epub+zip';
$db->library_versions[950]['original_filename'] = 'source.epub';
$result = $writer->mutate_resource( 5, 'create', 0, 0, $private_fields + array( 'reading_starts' => array( $pin ) ), 8 );
resource_writer_check( ! is_wp_error( $result ), 'EPUB private copy failed' );
$epub_selection = json_decode( $result['resource']['reading_starts'], true )[0];
resource_writer_check( 951 === $epub_selection['version_id'] && 'epub3_nav' === $epub_selection['source_kind'] && array( 'type' => 'epub', 'href' => 'Text/chapter.xhtml#section' ) === $epub_selection['target'], 'EPUB exact target/kind did not survive canonical staged rebind' );
$db = private_copy_db();
$result = $writer->mutate_resource( 5, 'create', 0, 0, $private_fields + array( 'reading_starts' => array( array_replace( $pin, array( 'source_fingerprint' => str_repeat( 'e', 64 ) ) ) ) ), 8 );
resource_writer_check( is_wp_error( $result ) && 'stale_selection' === $result->get_error_code() && ! isset( $db->library_versions[951] ) && 8 === $db->content_revision, 'stale original chapter silently fell back or retained the copy' );

$db = private_copy_db();
foreach ( array( 'source_hash', 'original_filename', 'language_code' ) as $nullable ) $db->library_versions[950][ $nullable ] = null;
$result = $writer->mutate_resource( 5, 'create', 0, 0, $private_fields, 8 );
resource_writer_check( ! is_wp_error( $result ) && null === $db->library_versions[951]['source_hash'] && null === $db->library_versions[951]['original_filename'], 'valid nullable original identity was rejected or rewritten' );
$db = private_copy_db();
$GLOBALS['resource_writer_manage'] = false;
$result = $writer->mutate_resource( 5, 'create', 0, 0, $private_fields, 8 );
$GLOBALS['resource_writer_manage'] = true;
resource_writer_check( is_wp_error( $result ) && 403 === $result->get_error_data()['status'] && 0 === Free_Library_Course_Resource_Copy_Service::$copies, 'source owner without current management created a course copy' );
fwrite( STDOUT, "PASS: atomic private-copy writer contract (isolated doubles)\n" );
