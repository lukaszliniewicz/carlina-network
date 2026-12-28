<?php
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
class WP_Error { public function __construct( ...$args ) {} }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';
function check_publication_diff( $condition, $message ) { if ( ! $condition ) { fwrite( STDERR, $message . "\n" ); exit( 1 ); } }

$service = new IARF_LMS_Publication_Service();
$class = new ReflectionClass( $service );
$normalize = $class->getMethod( 'normalize_preview_value' );
$diff = $class->getMethod( 'diff_preview_values' );
$old_hash = str_repeat( 'a', 64 );
$new_hash = str_repeat( 'b', 64 );
$published = [
    'course' => [ 'id' => 5, 'title' => 'Original course', 'description' => 'Source', 'content_revision' => 2, 'updated_at' => 'old' ],
    'media_tracks' => [ [ 'id' => 30, 'entity_type' => 'syllabus', 'entity_id' => 9, 'timeline_group' => 'camera-a', 'is_default' => true,
        'sources' => [ [ 'id' => 40, 'library_version_id' => 50, 'source_hash' => $old_hash, 'is_default' => true ] ] ] ],
    'localizations' => [ [ 'id' => 70, 'entity_type' => 'syllabus', 'entity_id' => 9, 'language' => 'de', 'title' => 'Alt', 'workflow_status' => 'published' ] ],
    'translation_workflow' => [ 'working_languages' => [ [ 'language' => 'de', 'status' => 'published' ] ] ],
    'attachments' => [ [ 'id' => 80, 'custom_title' => 'Slides' ] ],
];
$candidate = $published;
$candidate['course']['content_revision'] = 3;
$candidate['course']['updated_at'] = 'new';
$candidate['media_tracks'][0]['sources'][0]['is_default'] = false;
$candidate['media_tracks'][0]['sources'][] = [ 'id' => 41, 'library_version_id' => 51, 'source_hash' => $new_hash, 'is_default' => true ];

function preview_diff_case( $service, $normalize, $diff, $published, $candidate ) {
    $changes = [ 'media' => [], 'text' => [], 'localization_workflow' => [], 'other' => [] ];
    $unchanged = [ 'media' => 0, 'text' => 0, 'localization_workflow' => 0, 'other' => 0 ];
    $before = $normalize->invoke( $service, $published );
    $after = $normalize->invoke( $service, $candidate );
    $diff->invokeArgs( $service, [ $before, $after, '', &$changes, &$unchanged, false ] );
    return [ $changes, $unchanged ];
}
list( $changes, $unchanged ) = preview_diff_case( $service, $normalize, $diff, $published, $candidate );
check_publication_diff( count( $changes['media'] ) > 0 && [] === $changes['text'] && [] === $changes['localization_workflow'] && [] === $changes['other'], 'subtitle-only candidate gained unrelated changes' );
check_publication_diff( array_sum( $unchanged ) > 0, 'unchanged field counts disappeared' );
$media_paths = array_column( $changes['media'], 'path' );
check_publication_diff( count( array_filter( $media_paths, static function ( $path ) { return false !== strpos( $path, 'id:30.sources.id:41.library_version_id' ); } ) ) === 1, 'new exact track/source/version identity missing' );

$candidate['course']['title'] = 'Revised course';
$candidate['localizations'][0]['title'] = 'Neu';
$candidate['localizations'][0]['workflow_status'] = 'published';
$candidate['translation_workflow']['working_languages'][0]['status'] = 'approved';
$candidate['attachments'][0]['custom_title'] = 'New slides';
list( $mixed, $unchanged ) = preview_diff_case( $service, $normalize, $diff, $published, $candidate );
check_publication_diff( count( $mixed['media'] ) > 0 && count( $mixed['text'] ) >= 3 && count( $mixed['localization_workflow'] ) > 0, 'mixed title/localization changes were hidden' );
$title_change = array_values( array_filter( $mixed['text'], static function ( $row ) { return 'course.title' === $row['path']; } ) )[0] ?? null;
check_publication_diff( $title_change && $title_change['after']['sha256'] === hash( 'sha256', 'Revised course' ) && ! isset( $title_change['after']['value'] ), 'text digest leaked values or changed hash' );
// A biography hidden since the last publication must not come back through the comparison, however short.
$with_biography = $without_biography = $published;
$with_biography['course_relationships'] = [ 'contributors' => [ [ 'library_author_id' => 7, 'role' => 'instructor', 'name' => 'Old name', 'bio' => 'Hidden text' ] ], 'organisers' => [] ];
$without_biography['course_relationships'] = [ 'contributors' => [ [ 'library_author_id' => 7, 'role' => 'instructor', 'name' => 'New name', 'bio' => '' ] ], 'organisers' => [] ];
list( $people_changes ) = preview_diff_case( $service, $normalize, $diff, $with_biography, $without_biography );
$people_json = (string) json_encode( $people_changes );
check_publication_diff( ! str_contains( $people_json, 'Hidden text' ) && str_contains( $people_json, '.bio' ) && str_contains( $people_json, 'New name' ), 'comparison printed a biography or lost the change' );
$typed_candidate = $published;
$typed_candidate['course']['id'] = '5';
$typed_candidate['media_tracks'][0]['id'] = '30';
$typed_candidate['media_tracks'][0]['is_default'] = '1';
$typed_candidate['media_tracks'][0]['sources'][0]['library_version_id'] = '50';
$published['course']['image_attachment_id'] = 81;
$published['course']['catalogue_image_attachment_id'] = 82;
$published['course']['image_position_x'] = 50.25;
$published['course']['image_position_y'] = 25.5;
// Whole-number positions decode as integers after the immutable JSON round trip.
$published['course']['catalogue_image_position_x'] = 10;
$published['course']['catalogue_image_position_y'] = 90;
$typed_candidate['course']['image_attachment_id'] = '81';
$typed_candidate['course']['catalogue_image_attachment_id'] = '82';
$typed_candidate['course']['image_position_x'] = '50.25';
$typed_candidate['course']['image_position_y'] = '25.50';
$typed_candidate['course']['catalogue_image_position_x'] = '10.00';
$typed_candidate['course']['catalogue_image_position_y'] = '90';
list( $typed_changes ) = preview_diff_case( $service, $normalize, $diff, $published, $typed_candidate );
check_publication_diff( 0 === array_sum( array_map( 'count', $typed_changes ) ), 'Declared numeric/boolean representation changes appeared as draft edits.' );
$typed_candidate['course']['title'] = '5';
list( $text_changes ) = preview_diff_case( $service, $normalize, $diff, $published, $typed_candidate );
check_publication_diff( 1 === count( $text_changes['text'] ), 'Actual text content was incorrectly normalized.' );
echo "LMS publication preview diff test passed.\n";
