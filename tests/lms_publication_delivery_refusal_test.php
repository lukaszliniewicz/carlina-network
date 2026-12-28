<?php
/**
 * A candidate whose media cannot be delivered is refused when it is requested, and the refusal names the file.
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/lms-publication-lifecycle-database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

/** Call one private validator of the publisher with its real arguments. */
function delivery_refusal_call( object $object, string $method, array $arguments ): mixed {
	return ( new ReflectionMethod( $object, $method ) )->invokeArgs( $object, $arguments );
}

$db = new Publication_Lifecycle_Database();
$GLOBALS['wpdb'] = $db;
wp_set_current_user( 7 );
lifecycle_seed( $db );
$service = new IARF_LMS_Publication_Service();

// A session video whose source is a generated download address, not a stored file.
$download = 'https://www.example.org/wp-json/iarf-lms/v1/courses/5/syllabus/31/download/media';
$GLOBALS['lifecycle_media_tracks'] = array( array(
	'role'             => 'video',
	'entity_type'      => 'syllabus',
	'entity_id'        => 31,
	'language_code'    => 'en',
	'timeline_group'   => 'original',
	'readiness_status' => 'ready',
	'sources'          => array( array( 'library_version_id' => 0, 'provider' => 'url', 'readiness_status' => 'ready', 'source_url' => $download ) ),
) );
$refused = $service->request_publication( 5, 2, 7 );
lifecycle_check( is_wp_error( $refused ) && 'derived_media_delivery_url' === $refused->get_error_code(), 'the request was not refused for a generated download address' );
lifecycle_check( 409 === (int) ( $refused->get_error_data()['status'] ?? 0 ), 'the refusal did not carry status 409' );
lifecycle_check( 0 === (int) $db->get_var( 'SELECT COUNT(*) FROM wp_iarf_lms_course_revisions' ) && 0 === (int) $db->get_var( 'SELECT COUNT(*) FROM wp_iarf_lms_sync_jobs' ), 'the refused request wrote a candidate or jobs' );
unset( $GLOBALS['lifecycle_media_tracks'] );

// The refusals name the Library file the track is built from, in the sentence and in its parameters.
$versions = array( 9001 => array( 'source_type' => 'url', 'source_value' => $download, 'original_filename' => 'session-one.mp4' ) );
$video    = array( 'role' => 'video', 'entity_type' => 'syllabus', 'entity_id' => 31, 'language_code' => 'en', 'timeline_group' => 'original', 'readiness_status' => 'ready', 'sources' => array( array( 'library_version_id' => 9001, 'provider' => 'library', 'readiness_status' => 'ready' ) ) );
$named    = delivery_refusal_call( $service, 'validate_durable_media_sources', array( array( $video ), $versions ) );
lifecycle_check( is_wp_error( $named ) && 'derived_media_delivery_url' === $named->get_error_code(), 'a Library file with a generated download address was accepted' );
lifecycle_check( str_contains( $named->get_error_message(), 'session-one.mp4' ) && 'session-one.mp4' === ( $named->get_error_data()['params']['file'] ?? '' ), 'the download refusal does not name its file' );

$subtitle = array( 'role' => 'subtitle', 'entity_type' => 'syllabus', 'entity_id' => 31, 'language_code' => 'hi', 'timeline_group' => 'original', 'source_hash' => '', 'sources' => array( array( 'library_version_id' => 9001, 'provider' => 'library', 'readiness_status' => 'ready', 'source_hash' => str_repeat( 'a', 64 ) ) ) );
$unbound  = delivery_refusal_call( $service, 'validate_source_subtitle_bindings', array( array( $subtitle ), 'en', $versions ) );
lifecycle_check( is_wp_error( $unbound ) && 'unbound_target_subtitle_candidate' === $unbound->get_error_code(), 'a subtitle without its source-cue binding was accepted' );
lifecycle_check( str_contains( $unbound->get_error_message(), 'session-one.mp4' ) && 'session-one.mp4' === ( $unbound->get_error_data()['params']['file'] ?? '' ), 'the unbound subtitle refusal does not name its file' );

$subtitle['source_hash'] = str_repeat( 'b', 64 );
$stale                   = delivery_refusal_call( $service, 'validate_source_subtitle_bindings', array( array( $subtitle ), 'en', $versions ) );
lifecycle_check( is_wp_error( $stale ) && 'stale_target_subtitle_candidate' === $stale->get_error_code(), 'a subtitle bound to superseded cues was accepted' );
lifecycle_check( str_contains( $stale->get_error_message(), 'session-one.mp4' ) && 'session-one.mp4' === ( $stale->get_error_data()['params']['file'] ?? '' ), 'the stale subtitle refusal does not name its file' );

// The refusals speak to the author: they name the file, say what happened and what to do, with no internal terms.
$generated_track = array( 'role' => 'video', 'entity_type' => 'syllabus', 'entity_id' => 31, 'language_code' => 'en', 'timeline_group' => 'original', 'readiness_status' => 'ready', 'sources' => array( array( 'library_version_id' => 0, 'provider' => 'url', 'readiness_status' => 'ready', 'source_url' => $download ) ) );
$unnamed_subtitle = array_merge( $subtitle, array( 'source_hash' => '' ) );
$unnamed = array(
	delivery_refusal_call( $service, 'validate_durable_media_sources', array( array( $generated_track ), array() ) ),
	delivery_refusal_call( $service, 'validate_source_subtitle_bindings', array( array( $unnamed_subtitle ), 'en', array() ) ),
	delivery_refusal_call( $service, 'validate_source_subtitle_bindings', array( array( $subtitle ), 'en', array() ) ),
);
$sentences = array(
	array( $named, 'Upload the file itself before publishing.' ),
	array( $unbound, 'Import them again before publishing.' ),
	array( $stale, 'Open them, review them and save them before publishing.' ),
	array( $unnamed[0], 'Upload the file itself before publishing.' ),
	array( $unnamed[1], 'Import them again before publishing.' ),
	array( $unnamed[2], 'Open them, review them and save them before publishing.' ),
);
foreach ( $sentences as $case ) {
	lifecycle_check( is_wp_error( $case[0] ) && str_contains( $case[0]->get_error_message(), $case[1] ), 'a refusal does not say what the author must do: ' . $case[1] );
	foreach ( array( 'source-cue', 'binding', 'superseded', 'download address', 'canonical', 'cue' ) as $internal ) {
		lifecycle_check( ! str_contains( $case[0]->get_error_message(), $internal ), 'a refusal uses the internal term "' . $internal . '"' );
	}
}

// None of these can heal by a retry, so no job may spend its attempts on them.
foreach ( array( 'derived_media_delivery_url', 'unbound_target_subtitle_candidate', 'stale_target_subtitle_candidate' ) as $code ) {
	lifecycle_check( false === delivery_refusal_call( $service, 'publication_error_is_retryable', array( $code, array() ) ), $code . ' would be retried' );
}

echo "LMS publication delivery refusal test passed.\n";
