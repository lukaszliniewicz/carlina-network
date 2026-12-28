<?php

declare(strict_types=1);

// A picture among a meeting's files is previewed from its small versions once their rows say that they are ready, and
// from the original until then. Opening a preview asks for the small versions once. While they wait, or after they
// could not be made, opening it sends the original and does nothing else: the file is not read again, stored again or
// queued again.

require __DIR__ . '/fixtures/media_readiness_backend.php';

const PREVIEW_PROFILES = [ 'thumbnail', 'medium', 'large' ];
const PREVIEW_GROUP = 42;
const PREVIEW_MEETING = 500;

function groups_get_groupmeta( $group_id, $key, $single = false ): string {
	return 'iarf_meetings_enabled' === $key ? '1' : '';
}

function iarf_meetings_user_can_view_group( $user_id, $group_id ): bool {
	return READINESS_VIEWER === $user_id && PREVIEW_GROUP === $group_id;
}

function iarf_meetings_user_can_manage_group( $user_id, $group_id ): bool {
	return false;
}

function iarf_user_has_full_group_access( $user_id, $group_id ): bool {
	return iarf_meetings_user_can_view_group( $user_id, $group_id );
}

require_once $readiness_services . 'class-meetings-service.php';

$GLOBALS['wpdb']->exec( 'CREATE TABLE wp_iarf_group_meetings (id INTEGER PRIMARY KEY, group_id INTEGER NOT NULL, type_id INTEGER DEFAULT 0, title TEXT)' );
$GLOBALS['wpdb']->exec( 'CREATE TABLE wp_iarf_group_meeting_types (id INTEGER PRIMARY KEY, name TEXT, color TEXT, slug TEXT)' );
$GLOBALS['wpdb']->exec( "CREATE TABLE wp_iarf_group_meeting_artifacts (id INTEGER PRIMARY KEY, meeting_id INTEGER NOT NULL, group_id INTEGER NOT NULL, kind TEXT DEFAULT 'other', title TEXT NOT NULL, provider TEXT DEFAULT 'local', origin TEXT DEFAULT '', file_id TEXT DEFAULT '', file_name TEXT, mime_type TEXT DEFAULT '', url TEXT, path TEXT, size INTEGER DEFAULT 0, media_object_uuid TEXT DEFAULT '', media_job_attempt INTEGER DEFAULT 0, media_job_reason TEXT DEFAULT '', derivative_status TEXT DEFAULT '', derivative_error TEXT, derivative_registry TEXT, derivative_updated_at TEXT, shared_with_calendar INTEGER DEFAULT 0, sort_order INTEGER DEFAULT 0, created_by INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT)" );
$GLOBALS['wpdb']->insert( 'wp_iarf_group_meetings', [ 'id' => PREVIEW_MEETING, 'group_id' => PREVIEW_GROUP, 'title' => 'Weekly meeting' ] );

/**
 * A photo uploaded to a meeting, as the upload and its job leave it: the file in the meeting's folder, its copy in the
 * private store, three small versions with rows and work files. $change names what is different.
 */
function meeting_photo( int $id, array $change = [] ): void {
	$is = $change + [ 'status' => 'ready', 'generation' => 1, 'made' => true, 'rows' => true, 'files' => true ];
	$photo = readiness_photo( $id % 200 );
	$path = 'counted://meetings/photo-' . $id . '.jpg';
	file_put_contents( readiness_dir( 'meetings' ) . '/photo-' . $id . '.jpg', $photo );
	$copy = IARF_Media_Picture_Copy::prepare( $path );
	$stored = (string) file_get_contents( $copy->path() );

	$uuid = sprintf( '%08d-0000-4000-8000-000000000000', $id );
	$key = IARF_Media_Storage_Manager::object_key( $uuid, 'original', $is['generation'] );
	file_put_contents( $GLOBALS['readiness_store']->file( $key ), $stored );
	$GLOBALS['wpdb']->insert( 'wp_iarf_media_objects', [ 'uuid' => $uuid, 'owner_user_id' => READINESS_OWNER, 'kind' => 'meeting_artifact', 'original_name' => 'photo.jpg', 'mime_type' => 'image/jpeg', 'bytes' => strlen( $stored ), 'checksum_sha256' => hash( 'sha256', $stored ), 'storage_driver' => 'encrypted_local', 'storage_key' => $key, 'encryption_key_id' => 'key-1', 'state' => 'ready', 'source_generation' => $is['generation'], 'metadata' => '{}' ] );
	$object_id = $GLOBALS['wpdb']->insert_id;
	$GLOBALS['wpdb']->insert( 'wp_iarf_media_references', [ 'object_id' => $object_id, 'reference_type' => 'meeting_artifact', 'reference_id' => $id, 'reference_sub_id' => PREVIEW_MEETING, 'role' => 'attachment', 'visibility' => 'group_private', 'owner_user_id' => READINESS_OWNER, 'group_id' => PREVIEW_GROUP ] );

	$profiles = [];
	foreach ( $is['made'] ? PREVIEW_PROFILES : [] as $profile ) {
		$bytes = 'preview-' . $profile . '-of-' . $id;
		$folder = 'work/meeting-artifacts/artifact-' . $id;
		$profiles[ $profile ] = [ 'profile' => $profile, 'path' => 'counted://' . $folder . '/' . $profile . '.webp', 'width' => 30, 'height' => 20, 'mime_type' => 'image/webp', 'bytes' => strlen( $bytes ) ];
		if ( $is['files'] ) {
			file_put_contents( readiness_dir( $folder ) . '/' . $profile . '.webp', $bytes );
		}
		if ( $is['rows'] ) {
			$variant_key = 'objects/' . $id . '/' . $profile;
			file_put_contents( $GLOBALS['readiness_store']->file( $variant_key ), $bytes );
			$GLOBALS['wpdb']->insert( 'wp_iarf_media_variants', [ 'object_id' => $object_id, 'profile' => $profile, 'source_generation' => 1, 'mime_type' => 'image/webp', 'width' => 30, 'height' => 20, 'bytes' => strlen( $bytes ), 'checksum_sha256' => hash( 'sha256', $bytes ), 'storage_driver' => 'encrypted_local', 'storage_key' => $variant_key, 'encryption_key_id' => 'key-1', 'state' => 'ready' ] );
		}
	}

	$GLOBALS['readiness_jobs'] = [];
	$GLOBALS['wpdb']->insert( 'wp_iarf_group_meeting_artifacts', [
		'id'                  => $id,
		'meeting_id'          => PREVIEW_MEETING,
		'group_id'            => PREVIEW_GROUP,
		'title'               => 'Photo of the whiteboard',
		'origin'              => 'uploaded_local',
		'file_name'           => 'photo.jpg',
		'mime_type'           => 'image/jpeg',
		'path'                => $path,
		'size'                => strlen( $photo ),
		'media_object_uuid'   => $uuid,
		'derivative_status'   => $is['status'],
		'derivative_registry' => $profiles ? json_encode( [ 'artifact_id' => $id, 'fingerprint' => IARF_Network_Media_Image_Helper::build_fingerprint( $path ), 'updated_at' => '2026-12-01 10:00:00', 'source' => [ 'path' => $path, 'mime' => 'image/jpeg' ], 'profiles' => $profiles ] ) : null,
		'created_by'          => READINESS_OWNER,
		'created_at'          => '2026-12-01 09:00:00',
		'updated_at'          => '2026-12-01 09:00:00',
	] );
}

function photo_row( int $id ): object {
	return $GLOBALS['wpdb']->get_row( 'SELECT * FROM wp_iarf_group_meeting_artifacts WHERE id = ' . $id );
}

/** The photo as the list of a meeting's files gives it. */
function listed( int $id ): array {
	return ( new IARF_Meetings_Service() )->get_artifact_payload( photo_row( $id ) );
}

/** Opens a preview, and says which file it sends: "original", "small", or the code of a refusal. */
function open_preview( int $id, string $profile = 'thumbnail' ): string {
	$sent = '';
	set_error_handler( static fn(): bool => true );
	try {
		$answer = ( new IARF_Meetings_Service() )->preview_local_artifact( PREVIEW_GROUP, PREVIEW_MEETING, $id, $profile );
		$sent = $answer->get_error_code();
	} catch ( Readiness_Delivered $delivered ) {
		foreach ( $delivered->getTrace() as $frame ) {
			if ( 'serve_artifact_file' === ( $frame['function'] ?? '' ) ) {
				$sent = str_ends_with( (string) $frame['args'][0], '.webp' ) ? 'small' : 'original';
			}
		}
	} finally {
		restore_error_handler();
	}
	return $sent;
}

/** What the site answers at an address the list gave: "sent", or the code of its refusal. */
function answer( string $url ): string {
	parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
	$parts = explode( '/', substr( (string) parse_url( $url, PHP_URL_PATH ), strlen( '/wp-json/iarf/v1/' ) ) );
	if ( 'assets' !== $parts[0] ) {
		return in_array( open_preview( (int) $parts[5], $parts[7] ), [ 'original', 'small' ], true ) ? 'sent' : 'refused';
	}
	try {
		return IARF_Media_Delivery_Service::serve( new WP_REST_Request( $query + [ 'uuid' => $parts[1], 'profile' => $parts[2] ] ) )->get_error_code();
	} catch ( Readiness_Delivered ) {
		return 'sent';
	}
}

ini_set( 'zend.exception_ignore_args', '0' );

// Three members open the preview of a photo whose small versions wait, or could not be made.
$repeated = [];
foreach ( [ 601 => 'failed', 602 => 'queued', 603 => 'retrying' ] as $id => $status ) {
	meeting_photo( $id, [ 'status' => $status, 'made' => false ] );
	if ( 'failed' !== $status ) {
		$GLOBALS['readiness_jobs'][] = [ IARF_Media_Job_Dispatcher::MEETING_ARTIFACT_HOOK, [ $id ] ];
	}
	$before = [ photo_row( $id ), $GLOBALS['readiness_jobs'] ];
	$sent = [];
	$cost = readiness_cost( static function () use ( $id, &$sent ): void {
		$sent = [ open_preview( $id ), open_preview( $id ), open_preview( $id, 'large' ) ];
	} );
	$repeated[ $status ] = $cost;
	readiness_check( [ 'original', 'original', 'original' ] === $sent, 'a photo that is ' . $status . ' is not previewed from its original' );
	readiness_check( $before == [ photo_row( $id ), $GLOBALS['readiness_jobs'] ], sprintf( 'opening a preview changes a photo that is %s to %s', $status, photo_row( $id )->derivative_status ) );
	readiness_check( 0 === $cost['bytes_read'] + $cost['store_writes'] + $cost['db_writes'] + $cost['job_lookups'] + $cost['option_reads'], sprintf( 'opening the preview of a photo that is %s three times reads %d bytes, stores %d files, writes to the database %d times and asks the queue %d times', $status, $cost['bytes_read'], $cost['store_writes'], $cost['db_writes'], $cost['job_lookups'] ) );
}

// A photo nobody asked for yet is asked for once. It is stored already, so it is not stored a second time.
meeting_photo( 611, [ 'status' => '', 'made' => false ] );
$first = readiness_cost( static fn() => open_preview( 611 ) );
readiness_check( 1 === count( $GLOBALS['readiness_jobs'] ) && 'queued' === photo_row( 611 )->derivative_status, 'the first look at a preview does not ask for the small versions' );
readiness_check( 0 === $first['store_writes'], 'the first look at a preview stores the original again' );
$second = readiness_cost( static fn() => open_preview( 611 ) );
readiness_check( 0 === $second['bytes_read'] + $second['store_writes'] + $second['db_writes'] + $second['job_lookups'], 'the second look at a preview does the work of the first again' );
readiness_run_job();
$photo = listed( 611 );
readiness_check( 'ready' === $photo['preview_status'] && PREVIEW_PROFILES === $photo['preview_profiles'] && str_contains( $photo['preview_url'], '/assets/' ), 'the job does not make the previews ready' );

// The list reads the rows. It looks for no file in the work folder and asks the queue nothing.
$list = range( 621, 626 );
array_map( 'meeting_photo', $list );
$photos = [];
$listing = readiness_cost( static function () use ( $list, &$photos ): void {
	$photos = array_map( 'listed', $list );
} );
readiness_check( [ 'ready' ] === array_values( array_unique( array_column( $photos, 'preview_status' ) ) ), 'a photo with stored small versions is not listed as ready' );
readiness_check( 0 === $listing['job_lookups'] + $listing['option_reads'], sprintf( 'a list of %d photos asks the queue %d times and reads %d options', count( $list ), $listing['job_lookups'], $listing['option_reads'] ) );
readiness_check( 'small' === open_preview( 621 ) && [] === $GLOBALS['readiness_jobs'], 'the preview route does not send the small version of a ready photo' );

// Stored small versions are ready without their work files. The old preview address asks for the files once.
meeting_photo( 631, [ 'files' => false ] );
$photo = listed( 631 );
readiness_check( 'ready' === $photo['preview_status'] && PREVIEW_PROFILES === $photo['preview_profiles'] && 'sent' === answer( $photo['preview_url'] ), 'stored small versions are not ready once their work files are gone' );
readiness_check( 'original' === open_preview( 631 ) && 1 === count( $GLOBALS['readiness_jobs'] ), 'the preview address does not ask for a missing work file' );
$again = readiness_cost( static fn() => open_preview( 631 ) );
readiness_check( 0 === $again['bytes_read'] + $again['db_writes'] + $again['job_lookups'], 'a missing work file is asked for again at every look' );

// Rows of an earlier original: the asset route refuses them, so the list must not give their addresses.
meeting_photo( 641, [ 'generation' => 2 ] );
$photo = listed( 641 );
readiness_check( 'ready' !== $photo['preview_status'], 'small versions of an earlier original are listed as ready' );
readiness_check( 'sent' === answer( $photo['preview_thumbnail_url'] ) && 'sent' === answer( $photo['preview_url'] ), 'the list gives preview addresses that the site refuses' );

// Small versions that were made and not stored have files and no rows. They are sent, and the job stores them.
meeting_photo( 642, [ 'rows' => false ] );
readiness_check( 'small' === open_preview( 642 ), 'a small version without a row is no longer sent from its file' );
readiness_check( 1 === count( $GLOBALS['readiness_jobs'] ), 'small versions without a row are taken for ready, so they are never stored' );
if ( $GLOBALS['readiness_jobs'] ) {
	readiness_run_job();
}
$photo = listed( 642 );
readiness_check( 'ready' === $photo['preview_status'] && str_contains( $photo['preview_url'], '/assets/' ) && 'sent' === answer( $photo['preview_url'] ), 'the job does not store the small versions that had no row' );
meeting_photo( 643, [ 'rows' => false, 'status' => 'failed' ] );
readiness_check( 'small' === open_preview( 643 ) && [] === $GLOBALS['readiness_jobs'], 'a small version that could not be stored is not sent from its file' );

// The file was replaced. What is left of the earlier one is not sent for it.
meeting_photo( 644 );
file_put_contents( readiness_dir( 'meetings' ) . '/photo-644.jpg', readiness_photo( 250 ) . 'replaced' );
clearstatcache();
readiness_check( 'original' === open_preview( 644 ) && 1 === count( $GLOBALS['readiness_jobs'] ), 'the small version of an earlier file is sent for the file that replaced it' );
readiness_run_job();
readiness_check( 'small' === open_preview( 644 ) && 'sent' === answer( listed( 644 )['preview_url'] ) && [] === $GLOBALS['readiness_jobs'], 'a replaced file does not get its own small versions' );

// The command tells a preview that is waited for from one whose job is lost, and tries one again that could not be made.
$audit = static fn( int $id, array $args = [] ): array => IARF_Meeting_Artifact_Media_Service::audit_meeting_artifacts( [ 'artifact_id' => $id ] + $args )['sample'][0];
meeting_photo( 651, [ 'status' => 'queued', 'made' => false ] );
$lost = $audit( 651 );
$GLOBALS['readiness_jobs'][] = [ IARF_Media_Job_Dispatcher::MEETING_ARTIFACT_HOOK, [ 651 ] ];
$waiting = $audit( 651 );
readiness_check( [ 'queued', false, 'queued', true ] === [ $lost['status'], $lost['queued'], $waiting['status'], $waiting['queued'] ], 'the command does not show that the job of a queued preview is lost' );
meeting_photo( 652, [ 'status' => 'failed', 'made' => false ] );
readiness_check( 'failed' === $audit( 652 )['status'] && [] === $GLOBALS['readiness_jobs'], 'listing a preview that could not be made queues it' );
$tried = $audit( 652, [ 'write' => true, 'status_filter' => 'failed' ] );
readiness_check( [ 'queued', true ] === [ $tried['status'], $tried['queued'] ] && 'queued' === photo_row( 652 )->derivative_status, 'the command does not try a preview again that could not be made' );

$line = static fn( string $what, array $cost ): string => sprintf(
	'%s: %d bytes of the original read, %d files stored, %d database writes, %d database reads, %d job lookups, %d option reads, %d files looked for.',
	$what,
	$cost['bytes_read'],
	$cost['store_writes'],
	$cost['db_writes'],
	$cost['db_reads'],
	$cost['job_lookups'],
	$cost['option_reads'],
	$cost['files_looked_for']
);
readiness_finish( 'Meeting preview queue', [
	$line( 'Three looks at a preview that could not be made', $repeated['failed'] ),
	$line( 'Three looks at a preview that is queued', $repeated['queued'] ),
	$line( 'A list of six ready photos', $listing ),
] );
