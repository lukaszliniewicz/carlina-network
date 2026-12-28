<?php
declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( string $code, string $message = '', $data = null ) {
		$this->code = $code;
		$this->message = $message;
		$this->data = $data;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-language-registry.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-session-delivery-preflight.php';

function preflight_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS session delivery preflight failed: {$message}\n" );
		exit( 1 );
	}
}

function preflight_error( $result, string $code, int $status, string $message ): void {
	preflight_assert( is_wp_error( $result ), $message . ' (expected WP_Error)' );
	preflight_assert( $code === $result->get_error_code(), $message . ' (wrong code)' );
	preflight_assert( $status === ( $result->get_error_data()['status'] ?? null ), $message . ' (wrong status)' );
}

function preflight_track( string $role, string $language, string $timeline = 'original', string $readiness = 'ready', array $sources = [], string $dub_mode = '' ): array {
	$track = [
		'entity_type' => 'syllabus',
		'entity_id' => 10,
		'role' => $role,
		'language_code' => $language,
		'timeline_group' => $timeline,
		'readiness_status' => $readiness,
		'sources' => $sources,
	];
	if ( '' !== $dub_mode ) $track['dub_mode'] = $dub_mode;
	return $track;
}

function preflight_context( array $overrides = [] ): array {
	$parent_hash = str_repeat( 'a', 64 );
	$occurrence_hash = str_repeat( 'b', 64 );
	$context = [
		'course' => [ 'id' => 41, 'content_revision' => 12, 'source_language' => 'en', 'access_mode' => 'members', 'published_revision_id' => 0 ],
		'syllabus' => [
			[ 'id' => 10, 'parent_id' => 0, 'title' => 'Session title', 'description' => 'Session description' ],
			[ 'id' => 11, 'parent_id' => 10, 'title' => 'Occurrence title', 'description' => 'Occurrence description' ],
		],
		'languages' => [
			[ 'language' => 'en', 'source' => true, 'delivery_level' => 'text', 'completion_percent' => 100 ],
			[ 'language' => 'de', 'source' => false, 'delivery_level' => 'dubbed', 'completion_percent' => 63 ],
		],
		'source_entities' => [
			[ 'entity_type' => 'syllabus', 'entity_id' => 10, 'source_hash' => $parent_hash ],
			[ 'entity_type' => 'syllabus', 'entity_id' => 11, 'source_hash' => $occurrence_hash ],
		],
		'localizations' => [
			[ 'entity_type' => 'syllabus', 'entity_id' => 10, 'language' => 'de', 'source_hash' => $parent_hash, 'status' => 'approved', 'is_stale' => false, 'title' => 'Sitzung', 'description' => 'Beschreibung' ],
			[ 'entity_type' => 'syllabus', 'entity_id' => 11, 'language' => 'de', 'source_hash' => $occurrence_hash, 'status' => 'approved', 'is_stale' => false, 'title' => 'Termin', 'description' => 'Beschreibung' ],
		],
		'media_tracks' => [
			preflight_track( 'main', 'en', 'original', 'ready', [ [ 'id' => 1, 'provider' => 'drive', 'provider_ref' => 'main-1', 'readiness_status' => 'ready' ] ] ),
			preflight_track( 'dub', 'de', 'original', 'ready', [ [ 'id' => 2, 'provider' => 'drive', 'provider_ref' => 'dub-1', 'readiness_status' => 'ready' ] ], 'separate_video' ),
		],
	];
	return array_replace( $context, $overrides );
}

function preflight_manifest( array $overrides = [] ): array {
	$manifest = [
		'expected_revision' => 12,
		'syllabus_id' => 11,
		'files' => [
			[ 'key' => 'doc-1', 'file_name' => 'book.pdf', 'file_type' => 'application/pdf', 'file_size' => 1048576, 'role' => 'document', 'language' => 'de', 'sha256' => strtoupper( str_repeat( 'c', 64 ) ) ],
			[ 'key' => 'main-1', 'file_name' => 'session.mp4', 'file_type' => 'video/mp4', 'file_size' => 5000000, 'role' => 'main', 'language' => 'en', 'duration_ms' => 10000, 'timeline_group' => 'original' ],
			[ 'key' => 'caption-1', 'file_name' => 'session.vtt', 'file_type' => 'text/vtt', 'file_size' => 1000, 'role' => 'subtitle', 'language' => 'de', 'cue_end_ms' => 9000 ],
			[ 'key' => 'dub-1', 'file_name' => 'session-dub.mp4', 'file_type' => 'video/mp4', 'file_size' => 3000000, 'role' => 'dub', 'language' => 'de', 'timeline_group' => 'original', 'dub_mode' => 'separate_video', 'duration_ms' => 10000 ],
		],
	];
	return array_replace( $manifest, $overrides );
}

function preflight_recut_context( bool $with_ready_dub = true ): array {
	$tracks = [ preflight_track( 'main', 'en', 'original', 'ready', [ [ 'id' => 1, 'provider' => 'drive', 'provider_ref' => 'main-1', 'readiness_status' => 'ready' ] ] ) ];
	if ( $with_ready_dub ) $tracks[] = preflight_track( 'dub', 'de', 'recut', 'ready', [ [ 'id' => 2, 'provider' => 'drive', 'provider_ref' => 'dub-recut', 'readiness_status' => 'ready' ] ], 'separate_video' );
	return preflight_context( [ 'media_tracks' => $tracks ] );
}

function preflight_recut_manifest( array $files ): array {
	return [ 'expected_revision' => 12, 'syllabus_id' => 11, 'files' => $files ];
}

$valid = IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), preflight_manifest() );
preflight_assert( is_array( $valid ) && true === $valid['ready_to_upload'], 'valid PDF, source main, caption and dub declarations were blocked from upload' );
preflight_assert( true === $valid['ready_to_publish'] && 'session_delivery' === $valid['scope'] && 'whole_course' === $valid['publication_scope'], 'selected-session readiness scope or actual ready evidence is wrong' );
preflight_assert( 'current_ready_tracks' === $valid['readiness_basis'] && true === $valid['asset_receipts_required'], 'readiness basis or receipt requirement is missing' );
preflight_assert( 11 === $valid['requested_syllabus_id'] && 10 === $valid['media_owner_id'] && true === $valid['media_inherited_by_occurrences'], 'occurrence did not resolve media ownership to its parent' );
preflight_assert( true === $valid['requested_occurrence_uses_parent_media'] && true === $valid['source_main_coverage']['ready_somewhere'] && [ 'original' ] === array_keys( $valid['source_main_coverage']['timelines'] ), 'source main coverage or occurrence-media use was not reported' );
preflight_assert( 11 === $valid['files'][0]['placement_syllabus_id'] && 10 === $valid['files'][1]['media_owner_id'], 'document placement and inherited media owner were conflated' );
preflight_assert( strtoupper( str_repeat( 'c', 64 ) ) === $valid['files'][0]['sha256'], 'declared checksum formatting was not preserved exactly' );
preflight_assert( 104857600 === $valid['files'][0]['constraints']['max_file_size_bytes'] && 2097152 === $valid['files'][2]['constraints']['max_file_size_bytes'], 'known document or subtitle size constraints are wrong' );
preflight_assert( ! isset( $valid['files'][1]['constraints']['max_file_size_bytes'] ) && in_array( 'provider_validation_required', array_column( $valid['warnings'], 'code' ), true ), 'unknown media limits were invented or provider validation was not reported' );
$de = null;
foreach ( $valid['languages'] as $language ) if ( 'de' === $language['language'] ) $de = $language;
preflight_assert( 63 === $de['completion_percent'] && 63 === $de['text_completion_percent'], 'course text completion was not reported independently for the requested language' );
preflight_assert( false === $de['selected_session']['timelines']['original']['dub']['ready'] || 1 === $de['selected_session']['timelines']['original']['dub']['ready_track_count'], 'actual ready dub track count is missing' );
preflight_assert( true === $de['selected_session']['timelines']['original']['subtitle']['planned'] && true === $de['selected_session']['timelines']['original']['dub']['ready'], 'planned caption and ready dub coverage were conflated' );
preflight_assert( ! isset( $valid['files'][0]['local_path'] ) && ! isset( $valid['files'][0]['url'] ), 'file response exposed a path or URL' );

$parent_request_manifest = preflight_manifest();
$parent_request_manifest['syllabus_id'] = 10;
$parent_request = IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), $parent_request_manifest );
preflight_assert( true === $parent_request['media_inherited_by_occurrences'] && false === $parent_request['requested_occurrence_uses_parent_media'], 'a direct parent request lost occurrence inheritance or was marked as an occurrence' );

preflight_error( IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), preflight_manifest( [ 'expected_revision' => 11 ] ) ), 'course_revision_conflict', 409, 'stale revision' );
preflight_error( IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), preflight_manifest( [ 'syllabus_id' => 99 ] ) ), 'session_delivery_syllabus_not_found', 404, 'foreign syllabus destination' );
preflight_error( IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), preflight_manifest( [ 'unexpected' => true ] ) ), 'session_delivery_unknown_field', 400, 'unknown manifest key' );
preflight_error( IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), preflight_manifest( [ 'files' => [] ] ) ), 'session_delivery_invalid_files', 400, 'empty manifest' );
preflight_error( IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), preflight_manifest( [ 'files' => [ array_replace( preflight_manifest()['files'][0], [ 'unexpected' => true ] ) ] ] ) ), 'session_delivery_unknown_file_field', 400, 'unknown file key' );
preflight_error( IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), preflight_manifest( [ 'files' => [ array_replace( preflight_manifest()['files'][0], [ 'sha256' => 'sha256:' . str_repeat( 'c', 64 ) ] ) ] ] ) ), 'session_delivery_invalid_sha256', 400, 'prefixed checksum' );

$unsafe_manifest = [ 'expected_revision' => 12, 'syllabus_id' => 11, 'files' => [ [ 'key' => 'unsafe-1', 'file_name' => '../../private/book.pdf', 'file_type' => 'application/pdf', 'file_size' => 100, 'role' => 'document', 'language' => 'de' ] ] ];
$unsafe = IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), $unsafe_manifest );
preflight_assert( false === $unsafe['ready_to_upload'] && false === $unsafe['ready_to_publish'] && 'upload-01.pdf' === $unsafe['files'][0]['suggested_file_name'], 'unsafe filename was accepted, allowed publication readiness, or did not produce a safe suggestion' );
preflight_assert( ! array_key_exists( 'file_name', $unsafe['files'][0] ) && false === strpos( serialize( $unsafe ), '../../private' ), 'unsafe local path was echoed in the response' );

$unrelated_context = preflight_context();
$unrelated_context['media_tracks'][] = preflight_track( 'main', 'en', 'archive', 'draft' );
$unrelated_context['media_tracks'][] = preflight_track( 'subtitle', 'de', 'archive', 'draft' );
$unrelated_context['media_tracks'][] = preflight_track( 'dub', 'fr', 'foreign', 'draft' );
$unrelated = IARF_LMS_Session_Delivery_Preflight::inspect( $unrelated_context, preflight_manifest() );
preflight_assert( true === $unrelated['ready_to_publish'], 'unrequested existing language or timeline blocked selected delivery readiness' );
$de_timelines = [];
$source_timelines = [];
foreach ( $unrelated['languages'] as $language ) {
	if ( 'de' === $language['language'] ) $de_timelines = array_keys( $language['selected_session']['timelines'] );
	if ( 'en' === $language['language'] ) $source_timelines = array_keys( $language['selected_session']['timelines'] );
}
preflight_assert( [ 'original' ] === $de_timelines && [ 'original' ] === $source_timelines, 'unrequested existing timelines leaked into selected readiness scope' );

$recut_manifest = preflight_recut_manifest( [
	[ 'key' => 'dub-recut', 'file_name' => 'de-recut.mp4', 'file_type' => 'video/mp4', 'file_size' => 4000, 'role' => 'dub', 'language' => 'de', 'timeline_group' => 'recut', 'dub_mode' => 'separate_video', 'duration_ms' => 8000 ],
	[ 'key' => 'caption-recut', 'file_name' => 'de-recut.vtt', 'file_type' => 'text/vtt', 'file_size' => 1000, 'role' => 'subtitle', 'language' => 'de', 'timeline_group' => 'recut', 'cue_end_ms' => 7000 ],
] );
$recut_ready = IARF_LMS_Session_Delivery_Preflight::inspect( preflight_recut_context(), $recut_manifest );
$recut_de = null;
$recut_en = null;
foreach ( $recut_ready['languages'] as $language ) {
	if ( 'de' === $language['language'] ) $recut_de = $language;
	if ( 'en' === $language['language'] ) $recut_en = $language;
}
preflight_assert( true === $recut_ready['ready_to_publish'] && true === $recut_de['selected_session']['timelines']['recut']['dub']['ready'], 'ready separate-video recut was incorrectly required to have a source main on its timeline' );
preflight_assert( true === $recut_ready['source_main_coverage']['ready_somewhere'] && [ 'original' ] === array_keys( $recut_ready['source_main_coverage']['timelines'] ) && [] === array_keys( $recut_en['selected_session']['timelines'] ), 'separate-video readiness synthesized an English main timeline instead of reporting actual source coverage' );

$no_recut_dub_context = preflight_recut_context( false );
$alternate_audio_manifest = preflight_recut_manifest( [
	[ 'key' => 'alt-audio', 'file_name' => 'de-recut.m4a', 'file_type' => 'audio/mp4', 'file_size' => 4000, 'role' => 'dub', 'language' => 'de', 'timeline_group' => 'recut', 'dub_mode' => 'alternate_audio' ],
] );
$alternate_audio = IARF_LMS_Session_Delivery_Preflight::inspect( $no_recut_dub_context, $alternate_audio_manifest );
preflight_assert( false === $alternate_audio['ready_to_publish'] && in_array( 'recut', array_column( array_filter( $alternate_audio['blockers'], static function ( array $blocker ) { return 'source_main_not_ready' === $blocker['code']; } ), 'timeline_group' ), true ), 'alternate audio was allowed without a same-timeline source main' );

$youtube_id = 'AaBbCcDdEeF';
$alternate_audio_tracks = [
	preflight_track( 'main', 'en', 'original', 'ready', [ [ 'id' => 21, 'provider' => 'youtube', 'provider_ref' => $youtube_id, 'readiness_status' => 'ready' ] ] ),
	preflight_track( 'dub', 'de', 'original', 'ready', [ [ 'id' => 22, 'provider' => 'youtube', 'provider_ref' => $youtube_id, 'readiness_status' => 'ready' ] ], 'alternate_audio' ),
];
$alternate_audio_file = [ 'key' => 'alt-original', 'file_name' => 'de-original.m4a', 'file_type' => 'audio/mp4', 'file_size' => 4000, 'role' => 'dub', 'language' => 'de', 'timeline_group' => 'original', 'dub_mode' => 'alternate_audio' ];
$alternate_audio_ready = IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context( [ 'media_tracks' => $alternate_audio_tracks ] ), preflight_recut_manifest( [ $alternate_audio_file ] ) );
preflight_assert( true === $alternate_audio_ready['ready_to_publish'], 'alternate audio with the exact same-timeline source YouTube reference was rejected' );
$alternate_audio_tracks[1]['sources'][0]['provider_ref'] = 'ZzYyXxWwVvU';
$alternate_audio_mismatch = IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context( [ 'media_tracks' => $alternate_audio_tracks ] ), preflight_recut_manifest( [ $alternate_audio_file ] ) );
preflight_assert( false === $alternate_audio_mismatch['ready_to_publish'] && in_array( 'target_media_not_ready', array_column( $alternate_audio_mismatch['blockers'], 'code' ), true ), 'alternate audio with a different source YouTube reference was counted ready' );

$subtitle_only_manifest = preflight_recut_manifest( [
	[ 'key' => 'subtitle-only', 'file_name' => 'de-recut.vtt', 'file_type' => 'text/vtt', 'file_size' => 1000, 'role' => 'subtitle', 'language' => 'de', 'timeline_group' => 'recut', 'cue_end_ms' => 7000 ],
] );
$subtitle_only = IARF_LMS_Session_Delivery_Preflight::inspect( $no_recut_dub_context, $subtitle_only_manifest );
preflight_assert( false === $subtitle_only['ready_to_publish'] && in_array( 'recut', array_column( array_filter( $subtitle_only['blockers'], static function ( array $blocker ) { return 'source_main_not_ready' === $blocker['code']; } ), 'timeline_group' ), true ), 'subtitle-only recut was allowed without a same-timeline source main' );

$missing_source_manifest = IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context( [ 'media_tracks' => [] ] ), $recut_manifest );
$entity_source_blocker = null;
foreach ( $missing_source_manifest['blockers'] as $blocker ) {
	if ( 'source_main_not_ready' === $blocker['code'] && 'entity' === ( $blocker['required_scope'] ?? '' ) ) $entity_source_blocker = $blocker;
}
preflight_assert( is_array( $entity_source_blocker ) && ! isset( $entity_source_blocker['timeline_group'] ), 'separate-video recut did not require a source main somewhere on the media owner' );

$undeclared_manifest = preflight_manifest();
$undeclared_manifest['files'][3]['language'] = 'fr';
$undeclared = IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), $undeclared_manifest );
preflight_assert( false === $undeclared['ready_to_upload'] && false === $undeclared['ready_to_publish'] && in_array( 'target_language_not_declared', array_column( $undeclared['blockers'], 'code' ), true ), 'undeclared target language did not block upload and publication readiness' );

$unapproved_context = preflight_context();
$unapproved_context['localizations'][0]['status'] = 'draft';
$unapproved = IARF_LMS_Session_Delivery_Preflight::inspect( $unapproved_context, preflight_manifest() );
$metadata_blocker = null;
foreach ( $unapproved['blockers'] as $blocker ) if ( 'translation_metadata_incomplete' === $blocker['code'] && 10 === $blocker['entity_id'] ) $metadata_blocker = $blocker;
preflight_assert( is_array( $metadata_blocker ) && in_array( 'not_approved', $metadata_blocker['reasons'], true ), 'unapproved parent metadata was not a publication blocker for the exact media owner' );

$missing_metadata_context = preflight_context();
$missing_metadata_context['localizations'] = [ $missing_metadata_context['localizations'][1] ];
$missing_metadata = IARF_LMS_Session_Delivery_Preflight::inspect( $missing_metadata_context, preflight_manifest() );
$missing_metadata_blocker = null;
foreach ( $missing_metadata['blockers'] as $blocker ) if ( 'translation_metadata_incomplete' === $blocker['code'] && 10 === $blocker['entity_id'] ) $missing_metadata_blocker = $blocker;
preflight_assert( is_array( $missing_metadata_blocker ) && in_array( 'localization_missing', $missing_metadata_blocker['reasons'], true ), 'missing approved metadata was not a publication blocker for the exact media owner' );

$stale_metadata_context = preflight_context();
$stale_metadata_context['localizations'][0]['source_hash'] = str_repeat( 'd', 64 );
$stale_metadata = IARF_LMS_Session_Delivery_Preflight::inspect( $stale_metadata_context, preflight_manifest() );
$stale_metadata_blocker = null;
foreach ( $stale_metadata['blockers'] as $blocker ) if ( 'translation_metadata_incomplete' === $blocker['code'] && 10 === $blocker['entity_id'] ) $stale_metadata_blocker = $blocker;
preflight_assert( is_array( $stale_metadata_blocker ) && in_array( 'source_hash_mismatch', $stale_metadata_blocker['reasons'], true ), 'metadata with a stale source hash was treated as current' );

$over_limit_manifest = [ 'expected_revision' => 12, 'syllabus_id' => 11, 'files' => [ array_replace( preflight_manifest()['files'][0], [ 'file_size' => 104857601 ] ) ] ];
$over_limit = IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), $over_limit_manifest );
preflight_assert( false === $over_limit['ready_to_upload'] && in_array( 'file_size_limit_exceeded', array_column( $over_limit['blockers'], 'code' ), true ), 'document size above the known limit was accepted' );

$planned_context = preflight_context();
$planned_context['media_tracks'] = [ preflight_track( 'main', 'en', 'original', 'ready', [ [ 'id' => 1, 'provider' => 'drive', 'provider_ref' => 'main-1', 'readiness_status' => 'ready' ] ] ) ];
$planned_manifest = preflight_manifest();
$planned = IARF_LMS_Session_Delivery_Preflight::inspect( $planned_context, $planned_manifest );
$planned_de = null;
foreach ( $planned['languages'] as $language ) if ( 'de' === $language['language'] ) $planned_de = $language;
preflight_assert( false === $planned['ready_to_publish'] && false === $planned_de['selected_session']['timelines']['original']['dub']['ready'] && true === $planned_de['selected_session']['timelines']['original']['dub']['planned'], 'a planned dub was counted as ready for publication' );

$unqualified_manifest = preflight_manifest();
unset( $unqualified_manifest['files'][3]['dub_mode'] );
$unqualified = IARF_LMS_Session_Delivery_Preflight::inspect( $planned_context, $unqualified_manifest );
$unqualified_de = null;
foreach ( $unqualified['languages'] as $language ) if ( 'de' === $language['language'] ) $unqualified_de = $language;
preflight_assert( false === $unqualified_de['selected_session']['timelines']['original']['dub']['planned'] && in_array( 'planned_dub_not_qualified', array_column( $unqualified['warnings'], 'code' ), true ), 'subtitle or unqualified dub declaration fabricated planned dub coverage' );

$overshoot_manifest = $recut_manifest;
$overshoot_manifest['files'][1]['cue_end_ms'] = 8001;
$overshoot = IARF_LMS_Session_Delivery_Preflight::inspect( preflight_recut_context(), $overshoot_manifest );
$overshoot_blockers = array_values( array_filter( $overshoot['blockers'], static function ( array $blocker ) { return 'caption_timing_overshoot' === $blocker['code']; } ) );
preflight_assert( false === $overshoot['ready_to_publish'] && true === $overshoot['ready_to_upload'] && isset( $overshoot_blockers[0]['video_file_key'] ) && 'dub-recut' === $overshoot_blockers[0]['video_file_key'], 'matching recut dub caption overshoot did not block publication only' );

$missing_dub_duration_manifest = preflight_manifest();
unset( $missing_dub_duration_manifest['files'][3]['duration_ms'] );
$missing_dub_duration = IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), $missing_dub_duration_manifest );
$dub_duration_warning = null;
foreach ( $missing_dub_duration['warnings'] as $warning ) {
	if ( 'caption_timing_evidence_missing' === $warning['code'] && 'dub-1' === ( $warning['video_file_key'] ?? '' ) ) $dub_duration_warning = $warning;
}
preflight_assert( is_array( $dub_duration_warning ) && 'duration_ms' === $dub_duration_warning['missing'], 'missing matching dub duration was not reported separately when main duration existed' );

$nonmatching_dub_manifest = preflight_manifest();
$nonmatching_dub_manifest['files'][] = [ 'key' => 'foreign-dub', 'file_name' => 'fr.mp4', 'file_type' => 'video/mp4', 'file_size' => 4000, 'role' => 'dub', 'language' => 'fr', 'timeline_group' => 'original', 'dub_mode' => 'separate_video', 'duration_ms' => 100 ];
$nonmatching_dub = IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), $nonmatching_dub_manifest );
preflight_assert( ! in_array( 'caption_timing_overshoot', array_column( $nonmatching_dub['blockers'], 'code' ), true ), 'a nonmatching-language separate video constrained caption timing' );

$main_and_dub_overshoot_manifest = preflight_manifest();
$main_and_dub_overshoot_manifest['files'][2]['cue_end_ms'] = 10001;
$main_and_dub_overshoot = IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), $main_and_dub_overshoot_manifest );
$overshoot_video_keys = array_column( array_values( array_filter( $main_and_dub_overshoot['blockers'], static function ( array $blocker ) { return 'caption_timing_overshoot' === $blocker['code']; } ) ), 'video_file_key' );
preflight_assert( in_array( 'main-1', $overshoot_video_keys, true ) && in_array( 'dub-1', $overshoot_video_keys, true ), 'caption timing did not check every same-timeline main and matching-language separate video' );

$missing_each_duration_manifest = preflight_manifest();
unset( $missing_each_duration_manifest['files'][1]['duration_ms'], $missing_each_duration_manifest['files'][3]['duration_ms'] );
$missing_each_duration = IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), $missing_each_duration_manifest );
$missing_video_keys = array_column( array_values( array_filter( $missing_each_duration['warnings'], static function ( array $warning ) { return 'caption_timing_evidence_missing' === $warning['code'] && 'duration_ms' === ( $warning['missing'] ?? '' ); } ) ), 'video_file_key' );
preflight_assert( in_array( 'main-1', $missing_video_keys, true ) && in_array( 'dub-1', $missing_video_keys, true ), 'missing duration evidence was not reported for every relevant video' );

$missing_timing_manifest = preflight_manifest();
unset( $missing_timing_manifest['files'][1]['duration_ms'], $missing_timing_manifest['files'][2]['cue_end_ms'] );
$missing_timing = IARF_LMS_Session_Delivery_Preflight::inspect( preflight_context(), $missing_timing_manifest );
preflight_assert( in_array( 'caption_timing_evidence_missing', array_column( $missing_timing['warnings'], 'code' ), true ), 'missing timing evidence was not reported as a warning' );

echo "LMS session delivery preflight tests passed.\n";
