<?php
/** Exact copied-resource read scope using the existing isolated gateway host. */
declare(strict_types=1);
require __DIR__ . '/lms_resource_copy_gateway_test.php';

final class Copy_Read_Gateway_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public bool $translator = false;
    public bool $fail_generic = false;
    public bool $fail_resource = false;
    public array $queries = array();
    public $after_resource = null;
    public array $attachments = array( 200 => array( 'id' => 200, 'course_id' => 5, 'library_sync_mode' => 'owned', 'library_item_id' => 0 ), 201 => array( 'id' => 201, 'course_id' => 5, 'library_sync_mode' => 'owned', 'library_item_id' => 701 ) );
    public array $tracks = array( 1 => array( 'id' => 1, 'course_id' => 5, 'entity_id' => 200, 'entity_type' => 'attachment', 'role' => 'main', 'readiness_status' => 'ready' ) );
    public array $sources = array( 3 => array( 'id' => 3, 'track_id' => 1, 'library_version_id' => 951, 'readiness_status' => 'ready' ) );
    public function prepare( $query, ...$arguments ): string {
        $index = 0;
        return preg_replace_callback( '/%([sdi])/', static function( $match ) use ( $arguments, &$index ) {
            $value = $arguments[ $index++ ];
            if ( 'd' === $match[1] ) return (string) (int) $value;
            if ( 'i' === $match[1] ) return '`' . $value . '`';
            return "'" . str_replace( "'", "''", $value ) . "'";
        }, $query );
    }
    public function get_row( $query ) {
        $this->queries[] = $query;
        $this->last_error = '';
        $generic = str_contains( $query, 'AS translator_assigned' );
        if ( $generic ) {
            if ( $this->fail_generic ) { $this->last_error = 'synthetic generic read failure'; return null; }
            preg_match( '/t.course_id = ([0-9]+) AND s.library_version_id = ([0-9]+)/', $query, $matches );
        } else {
            if ( is_callable( $this->after_resource ) ) call_user_func( $this->after_resource );
            if ( $this->fail_resource ) { $this->last_error = 'synthetic exact resource failure'; return null; }
            preg_match( "/a.course_id=([0-9]+) AND a.id=([0-9]+) AND s.library_version_id=([0-9]+) AND t.role='main'/", $query, $matches );
        }
        copy_gateway_check( ! empty( $matches ), 'unexpected copy-read membership SQL' );
        $rows = array();
        foreach ( $this->sources as $source ) {
            $track = $this->tracks[ $source['track_id'] ] ?? null;
            if ( ! $track || $track['course_id'] !== (int) $matches[1] || $source['library_version_id'] !== (int) $matches[ $generic ? 2 : 3 ] ) continue;
            $row = array( 'course_id' => $track['course_id'], 'library_version_id' => $source['library_version_id'], 'source_status' => $source['readiness_status'], 'track_status' => $track['readiness_status'], 'translator_assigned' => $this->translator ? 1 : 0 );
            if ( ! $generic ) {
                $attachment = $this->attachments[ (int) $matches[2] ] ?? null;
                if ( ! $attachment || $attachment['course_id'] !== $track['course_id'] || $track['entity_id'] !== $attachment['id'] || 'attachment' !== $track['entity_type'] || 'main' !== $track['role'] ) continue;
                $row += array( 'resource_id' => $attachment['id'], 'library_sync_mode' => $attachment['library_sync_mode'], 'track_id' => $track['id'], 'track_course_id' => $track['course_id'], 'entity_id' => $track['entity_id'], 'entity_type' => $track['entity_type'], 'role' => $track['role'], 'source_id' => $source['id'] );
            }
            $rows[] = $row;
        }
        usort( $rows, static function( $left, $right ) { return (int) ( 'ready' !== $left['track_status'] || 'ready' !== $left['source_status'] ) <=> (int) ( 'ready' !== $right['track_status'] || 'ready' !== $right['source_status'] ); } );
        return $rows ? (object) $rows[0] : null;
    }
}
function copy_read_reset(): Copy_Read_Gateway_DB {
    copy_gateway_reset();
    $GLOBALS['wpdb'] = new Copy_Read_Gateway_DB();
    return $GLOBALS['wpdb'];
}
function copy_read_result( string $decision, string $reason, int $course_id = 5, int $resource_id = 200, int $version_id = 951, ?int $actor_id = null ): void {
    $result = IARF_LMS_Library_Authoring_Gateway::authorize_resource_copy_read( $course_id, $resource_id, $version_id, $actor_id );
    copy_gateway_check( array( 'decision' => $decision, 'reason' => $reason, 'course_id' => $course_id, 'resource_id' => $resource_id, 'library_version_id' => $version_id, 'contract_version' => 1 ) === $result, 'copy-read exact envelope mismatch: ' . json_encode( $result ) );
}
$db = copy_read_reset();
copy_read_result( 'allow', 'manager_allowed' );
$db->attachments[200]['library_item_id'] = 701;
copy_read_result( 'allow', 'manager_allowed' );
$db = copy_read_reset();
$GLOBALS['copy_gateway_actor'] = 0;
copy_read_result( 'allow', 'manager_allowed', 5, 200, 951, 7 );
copy_gateway_check( 0 === get_current_user_id(), 'explicit manager actor changed the anonymous ambient actor' );
copy_gateway_check( isset( $db->queries[0] ) && str_contains( $db->queries[0], 'assignment.translator_user_id = 7' ), 'manager working-source SQL did not use the selected actor' );
$db = copy_read_reset();
IARF_LMS_Access_Policy::$manage = false;
$db->translator = true;
copy_read_result( 'allow', 'translator_assigned' );
$db->translator = false;
copy_read_result( 'deny', 'translator_not_assigned' );
$db = copy_read_reset();
$GLOBALS['copy_gateway_actor'] = 0;
IARF_LMS_Access_Policy::$manage = false;
$db->translator = true;
copy_read_result( 'allow', 'translator_assigned', 5, 200, 951, 7 );
copy_gateway_check( 0 === get_current_user_id(), 'explicit translator actor changed the anonymous ambient actor' );
copy_gateway_check( isset( $db->queries[0] ) && str_contains( $db->queries[0], 'assignment.translator_user_id = 7' ), 'translator assignment SQL did not use the selected actor' );
$db->translator = false;
copy_read_result( 'deny', 'translator_not_assigned', 5, 200, 951, 7 );
$db = copy_read_reset();
$GLOBALS['copy_gateway_actor'] = 8;
copy_read_result( 'deny', 'invalid_request', 5, 200, 951, 7 );
copy_gateway_check( array() === $db->queries, 'mismatched authenticated actor reached the database' );
$db = copy_read_reset();
copy_read_result( 'deny', 'invalid_request', 5, 200, 951, 0 );
copy_read_result( 'deny', 'invalid_request', 5, 200, 951, -1 );
$GLOBALS['copy_gateway_actor'] = 0;
copy_read_result( 'deny', 'invalid_request' );
$GLOBALS['copy_gateway_actor'] = -1;
copy_read_result( 'deny', 'invalid_request', 5, 200, 951, 7 );
foreach ( array( 'removed', 'other_resource', 'wrong_entity', 'wrong_role', 'foreign_attachment', 'linked', 'unready_track', 'unready_source' ) as $fault ) {
    $db = copy_read_reset();
    if ( 'removed' === $fault ) unset( $db->attachments[200] );
    elseif ( 'other_resource' === $fault ) $db->tracks[1]['entity_id'] = 201;
    elseif ( 'wrong_entity' === $fault ) $db->tracks[1]['entity_type'] = 'syllabus';
    elseif ( 'wrong_role' === $fault ) $db->tracks[1]['role'] = 'transcript';
    elseif ( 'foreign_attachment' === $fault ) $db->attachments[200]['course_id'] = 6;
    elseif ( 'linked' === $fault ) $db->attachments[200]['library_sync_mode'] = 'linked';
    else {
        if ( 'unready_track' === $fault ) $db->tracks[1]['readiness_status'] = 'processing';
        else $db->sources[3]['readiness_status'] = 'processing';
        $db->tracks[2] = array_replace( $db->tracks[1], array( 'id' => 2, 'entity_id' => 201, 'readiness_status' => 'ready' ) );
        $db->sources[4] = array_replace( $db->sources[3], array( 'id' => 4, 'track_id' => 2, 'readiness_status' => 'ready' ) );
    }
    $generic = IARF_LMS_Library_Authoring_Gateway::authorize_working_media_read( 5, 951 );
    copy_gateway_check( 'allow' === $generic['decision'], 'orphan/scope fixture must remain generically readable: ' . $fault );
    copy_read_result( 'deny', 'linked' === $fault ? 'resource_not_owned' : ( str_starts_with( $fault, 'unready' ) ? 'working_source_unready' : 'resource_not_found' ) );
}
$db = copy_read_reset();
copy_read_result( 'deny', 'working_source_not_found', 6 );
copy_read_result( 'deny', 'resource_not_found', 5, 201 );
copy_read_result( 'deny', 'working_source_not_found', 5, 200, 952 );
copy_read_result( 'deny', 'invalid_request', 5, 0 );
$db = copy_read_reset();
IARF_LMS_Access_Policy::$missing = true;
copy_read_result( 'deny', 'course_not_found' );
$db = copy_read_reset();
$db->fail_generic = true;
copy_read_result( 'unavailable', 'working_source_lookup_failed' );
$db = copy_read_reset();
$db->fail_resource = true;
copy_read_result( 'unavailable', 'resource_lookup_failed' );
foreach ( array( 'manage_driver', 'manage_actor', 'lookup_driver', 'lookup_actor', 'manage_actor_ambient_zero', 'lookup_actor_ambient_zero' ) as $fault ) {
    $db = copy_read_reset();
    $ambient_zero = str_ends_with( $fault, 'ambient_zero' );
    if ( $ambient_zero ) $GLOBALS['copy_gateway_actor'] = 0;
    $swapped = new Copy_Read_Gateway_DB();
    $callback = static function() use ( $fault, $swapped ): void {
        if ( str_contains( $fault, 'driver' ) ) $GLOBALS['wpdb'] = $swapped;
        else $GLOBALS['copy_gateway_actor'] = 8;
    };
    if ( str_starts_with( $fault, 'manage' ) ) IARF_LMS_Access_Policy::$after_manage = $callback;
    else $db->after_resource = $callback;
    copy_read_result( 'unavailable', 'authorization_failed', 5, 200, 951, $ambient_zero ? 7 : null );
    $exact_queries = array_filter( $db->queries, static function( $query ) { return str_contains( $query, 'a.id AS resource_id' ); } );
    copy_gateway_check( ( str_starts_with( $fault, 'manage' ) ? 0 : 1 ) === count( $exact_queries ), 'exact copied-resource lookup ran after management context drift' );
}
foreach ( array( 'incompatible', 'schema_unready', 'migration_pending', 'degraded' ) as $status ) {
    copy_read_reset();
    ( new ReflectionProperty( IARF_LMS_Library_Authoring_Gateway::class, 'readiness_cache' ) )->setValue( null, array( 'ready' => false, 'status' => $status ) );
    copy_read_result( 'unavailable', $status );
}
fwrite( STDOUT, "PASS: exact copied-resource read scope, orphan rejection and current authority\n" );
