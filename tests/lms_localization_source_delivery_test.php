<?php
declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

final class IARF_Localization_Source_Delivery_Test_Error {
}

function is_wp_error( $value ): bool { return $value instanceof IARF_Localization_Source_Delivery_Test_Error; }
function sanitize_key( $value ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
function get_option( $name, $default = false ) {
	if ( 'iarf_lms_localized_public_canary_course_ids' === $name ) return [];
	if ( 'iarf_lms_localized_public_reads_enabled' === $name ) return '0';
	return $default;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';

function assert_source_delivery( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS source-delivery reporting failed: {$message}\n" );
		exit( 1 );
	}
}

function source_delivery_rows( array $tracks ): array {
	$languages = [
		[ 'language' => 'en', 'delivery_level' => 'text', 'completion_percent' => 100, 'source' => true ],
		[ 'language' => 'de', 'delivery_level' => 'text', 'completion_percent' => 37, 'source' => false ],
	];
	$syllabus = [ [ 'id' => 12, 'title' => 'Source session', 'description' => 'Source summary' ] ];
	$localizations = [ [
		'entity_type' => 'syllabus',
		'entity_id' => 12,
		'language' => 'de',
		'status' => 'approved',
		'is_stale' => false,
		'title' => 'German session',
		'description' => 'German summary',
	] ];
	return ( new IARF_LMS_Localization_Service() )->add_learning_content_coverage( 41, $languages, true, $localizations, $syllabus, $tracks );
}

function restricted_source_delivery( array $tracks ): array {
	$course = (object) [
		'id' => 41,
		'source_language' => 'en',
		'capabilities' => [ 'can_view_content' => true ],
		'content_revision' => 8,
		'published_revision_id' => 0,
		'_iarf_published_media_tracks' => $tracks,
	];
	return ( new IARF_LMS_Localization_Service() )->enrich_course_response( $course )->available_languages[0] ?? [];
}

$main = [
	'entity_type' => 'syllabus',
	'entity_id' => 12,
	'role' => 'main',
	'language_code' => 'en',
	'timeline_group' => 'original',
	'readiness_status' => 'ready',
	'sources' => [ [ 'readiness_status' => 'ready', 'provider' => 'drive' ] ],
];
$source_subtitle = [
	'entity_type' => 'syllabus',
	'entity_id' => 12,
	'role' => 'subtitle',
	'language_code' => 'en',
	'timeline_group' => 'original',
	'readiness_status' => 'ready',
	'sources' => [ [ 'readiness_status' => 'ready', 'provider' => 'drive' ] ],
];

$with_source_captions = source_delivery_rows( [ $main, $source_subtitle ] );
$source = $with_source_captions[0] ?? [];
$target = $with_source_captions[1] ?? [];
assert_source_delivery( true === ( $source['subtitles'] ?? null ) && 'subtitled' === ( $source['available_delivery_level'] ?? '' ), 'ready source-language captions were not reported as source delivery' );
assert_source_delivery( true === ( $source['audio'] ?? null ), 'source audio availability changed when captions were added' );
assert_source_delivery( 100 === ( $source['text_completion_percent'] ?? null ) && 100 === ( $source['completion_percent'] ?? null ), 'source text completion alias changed source progress' );
assert_source_delivery( false === ( $target['subtitles'] ?? null ) && false === ( $target['audio'] ?? null ), 'source captions fabricated target-language subtitles or a dub' );
assert_source_delivery( 'text' === ( $target['available_delivery_level'] ?? '' ), 'source captions fabricated target-language delivery coverage' );
assert_source_delivery( 37 === ( $target['text_completion_percent'] ?? null ) && 37 === ( $target['completion_percent'] ?? null ), 'target text percentage was not returned separately from media delivery' );

$without_source_captions = source_delivery_rows( [ $main ] );
$source_without = $without_source_captions[0] ?? [];
assert_source_delivery( false === ( $source_without['subtitles'] ?? null ) && 'text' === ( $source_without['available_delivery_level'] ?? '' ), 'source delivery claimed captions when no ready source subtitle existed' );
assert_source_delivery( 100 === ( $source_without['text_completion_percent'] ?? null ), 'source text completion changed when source captions were absent' );

$unready_source_subtitle = $source_subtitle;
$unready_source_subtitle['readiness_status'] = 'draft';
$unready_source_subtitle['sources'][0]['readiness_status'] = 'draft';
$with_unready_source_captions = source_delivery_rows( [ $main, $unready_source_subtitle ] );
$source_with_unready = $with_unready_source_captions[0] ?? [];
assert_source_delivery( false === ( $source_with_unready['subtitles'] ?? null ) && 'text' === ( $source_with_unready['available_delivery_level'] ?? '' ), 'unready source captions were reported as available delivery' );

$restricted_with_captions = restricted_source_delivery( [ $main, $source_subtitle ] );
assert_source_delivery( true === ( $restricted_with_captions['subtitles'] ?? null ) && 'subtitled' === ( $restricted_with_captions['available_delivery_level'] ?? '' ), 'restricted source-language response omitted ready source captions' );
$restricted_without_captions = restricted_source_delivery( [ $main ] );
assert_source_delivery( false === ( $restricted_without_captions['subtitles'] ?? null ) && 'text' === ( $restricted_without_captions['available_delivery_level'] ?? '' ), 'restricted source-language response fabricated captions' );

echo "LMS source-delivery reporting test passed.\n";
