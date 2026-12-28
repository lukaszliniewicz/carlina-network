<?php

declare(strict_types=1);


// Whether a picture's small versions are ready is read from their rows. A page of the feed opens no original and asks
// the job queue nothing, and looking at a picture that waits, or that could not be made, does not queue it again. The
// job that makes the small versions is the only place that reads an original and checks its bytes.

require __DIR__ . '/fixtures/media_readiness_backend.php';

const PICTURE_PROFILES = [ 'thumbnail', 'medium', 'large', 'card', 'email' ];

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = '' ) {
		unset( $domain );
		return $text;
	}
}

/**
 * A JPEG whose header states a size and which has no picture data after it: the size can be read from the header,
 * and nothing can be decoded.
 */
function readiness_oversize_jpeg( int $width, int $height ): string {
	return "\xFF\xD8" . "\xFF\xC0" . pack( 'n', 17 ) . "\x08" . pack( 'n', $height ) . pack( 'n', $width )
		. "\x03" . "\x01\x22\x00" . "\x02\x11\x01" . "\x03\x11\x01" . "\xFF\xD9";
}

/** A real picture, so that the job reads its size from the header as it does for a stored picture. */
function readiness_jpeg( int $id ): string {
	$picture = imagecreatetruecolor( 40, 30 );
	imagefill( $picture, 0, 0, imagecolorallocate( $picture, $id % 256, 80, 160 ) );
	ob_start();
	imagejpeg( $picture, null, 90 );
	return (string) ob_get_clean();
}

function get_post_meta( $id, $key, $single = false ) {
	return $GLOBALS['readiness_meta'][ (int) $id ][ $key ] ?? '';
}

function update_post_meta( $id, $key, $value ): bool {
	$GLOBALS['readiness_meta'][ (int) $id ][ $key ] = is_array( $value ) ? $value : (string) $value;
	return true;
}

function delete_post_meta( $id, $key ): bool {
	unset( $GLOBALS['readiness_meta'][ (int) $id ][ $key ] );
	return true;
}

function get_post( $id ): object {
	return (object) [ 'ID' => (int) $id, 'post_type' => 'attachment', 'post_title' => 'Photo', 'post_excerpt' => '', 'post_author' => READINESS_OWNER ];
}

function get_post_type( $id ): string {
	return 'attachment';
}

function get_post_mime_type( $id ): string {
	return 'image/jpeg';
}

function get_post_field( $field, $id ): int {
	return READINESS_OWNER;
}

function get_attached_file( $id ): string {
	return 'counted://uploads/photo-' . (int) $id . '.jpg';
}

function wp_attachment_is_image( $id ): bool {
	return true;
}

function wp_get_attachment_metadata( $id ): array {
	return [ 'width' => 48, 'height' => 32 ];
}

/** WordPress asks the plugin's filter for the address of a protected picture. */
function wp_get_attachment_image_src( $id, $size ) {
	return IARF_Media_Derivative_Service::filter_attachment_image_src( false, $id, $size );
}

require_once $readiness_services . 'class-media-derivative-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-network-media-image-helper.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-media-image-normaliser.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-media-picture-limits.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/activity-uploads.php';

/**
 * A picture as its upload and its job leave it: the original only in the private store, five small versions with their
 * rows and their files in the work folder. $change names what is different.
 */
function picture( int $id, array $change = [] ): void {
	$is = $change + [
		'status'    => 'ready',
		'stored'    => true,
		'local'     => false,
		'original'  => readiness_jpeg( $id ),
		'made_from' => null,
		'rows'      => PICTURE_PROFILES,
		'files'     => PICTURE_PROFILES,
		'record'    => true,
	];
	$checksum = hash( 'sha256', $is['original'] );
	$generation = null === $is['made_from'] ? 1 : 2;
	$identity = 'stored:' . ( null === $is['made_from'] ? $checksum : hash( 'sha256', $is['made_from'] ) ) . ':1';
	if ( $is['local'] || ! $is['stored'] ) {
		file_put_contents( readiness_dir( 'uploads' ) . '/photo-' . $id . '.jpg', $is['original'] );
		$identity = IARF_Network_Media_Image_Helper::build_fingerprint( get_attached_file( $id ) );
	}

	$object_id = 0;
	if ( $is['stored'] ) {
		file_put_contents( $GLOBALS['readiness_store']->file( 'objects/' . $id . '/original' ), $is['original'] );
		$GLOBALS['wpdb']->insert( 'wp_iarf_media_objects', [
			'uuid'                 => sprintf( '%08d-0000-4000-8000-000000000000', $id ),
			'legacy_attachment_id' => $id,
			'owner_user_id'        => READINESS_OWNER,
			'kind'                 => 'app_media',
			'original_name'        => 'Photo.jpg',
			'mime_type'            => 'image/jpeg',
			'bytes'                => strlen( $is['original'] ),
			'checksum_sha256'      => $checksum,
			'storage_driver'       => 'encrypted_local',
			'storage_key'          => 'objects/' . $id . '/original',
			'encryption_key_id'    => 'key-1',
			'state'                => 'ready',
			'source_generation'    => $generation,
			'metadata'             => '{}',
		] );
		$object_id = $GLOBALS['wpdb']->insert_id;
		$GLOBALS['wpdb']->insert( 'wp_iarf_media_references', [ 'object_id' => $object_id, 'reference_type' => 'attachment', 'reference_id' => $id, 'visibility' => 'members', 'owner_user_id' => READINESS_OWNER ] );
	}

	$profiles = [];
	foreach ( PICTURE_PROFILES as $profile ) {
		$bytes = 'small-' . $profile . '-of-' . $id;
		$file = 'work/app-media/attachment-' . $id;
		$profiles[ $profile ] = [ 'profile' => $profile, 'path' => 'counted://' . $file . '/' . $profile . '.webp', 'width' => 30, 'height' => 20, 'mime_type' => 'image/webp', 'bytes' => strlen( $bytes ) ];
		if ( in_array( $profile, $is['files'], true ) ) {
			file_put_contents( readiness_dir( $file ) . '/' . $profile . '.webp', $bytes );
		}
		if ( $object_id > 0 && in_array( $profile, $is['rows'], true ) ) {
			$key = 'objects/' . $id . '/' . $profile;
			file_put_contents( $GLOBALS['readiness_store']->file( $key ), $bytes );
			$GLOBALS['wpdb']->insert( 'wp_iarf_media_variants', [ 'object_id' => $object_id, 'profile' => $profile, 'source_generation' => 1, 'mime_type' => 'image/webp', 'width' => 30, 'height' => 20, 'bytes' => strlen( $bytes ), 'checksum_sha256' => hash( 'sha256', $bytes ), 'storage_driver' => 'encrypted_local', 'storage_key' => $key, 'encryption_key_id' => 'key-1', 'state' => 'ready' ] );
		}
	}

	$GLOBALS['readiness_jobs'] = [];
	$GLOBALS['readiness_meta'][ $id ] = array_filter( [
		'_iarf_app_media'                            => '1',
		'_iarf_protected_source_quarantined'         => $is['stored'] ? '1' : '',
		'_wp_attached_file'                          => ( $is['stored'] ? '' : 'iarf-app-media/' ) . 'photo-' . $id . '.jpg',
		IARF_NETWORK_MEDIA_VISIBILITY_META           => 'members',
		IARF_Media_Derivative_Service::META_STATUS   => $is['status'],
		IARF_Media_Derivative_Service::META_UPDATED  => '1700000000',
		IARF_Media_Derivative_Service::META_REGISTRY => $is['record'] ? [
			'attachment_id' => $id,
			'visibility'    => 'members',
			'fingerprint'   => md5( $identity . '|profile-schema:5' ),
			'updated_at'    => '2026-12-01 10:00:00',
			'source'        => [ 'path' => '/tmp/decrypted-copy.jpg', 'mime' => 'image/jpeg' ],
			'profiles'      => $profiles,
		] : '',
	] );
}

/** One look at a picture, as a page of the feed takes it. */
function look( int $id ): array {
	return (array) iarf_prepare_activity_attachment( $id );
}

/** The address of a small version in the work folder, as a page opened earlier still has it. */
function work_address( int $id, string $profile ): string {
	return rest_url( 'iarf/v1/media/' . $id . '/derivative/' . $profile );
}

/** What the site answers at an address a page was given: "sent", or the code of its refusal. */
function answer( ?string $url ): string {
	parse_str( (string) parse_url( (string) $url, PHP_URL_QUERY ), $query );
	$parts = explode( '/', substr( (string) parse_url( (string) $url, PHP_URL_PATH ), strlen( '/wp-json/iarf/v1/' ) ) );
	try {
		$response = 'assets' === $parts[0]
			? IARF_Media_Delivery_Service::serve( new WP_REST_Request( $query + [ 'uuid' => $parts[1], 'profile' => $parts[2] ] ) )
			: IARF_Media_Derivative_Service::serve_derivative_route( new WP_REST_Request( $query + [ 'id' => $parts[1], 'profile' => $parts[3] ] ) );
	} catch ( Readiness_Delivered ) {
		return 'sent';
	}
	return $response->get_error_code();
}

/** Whether the site sends every picture the feed was given for one attachment. */
function all_sent( array $shown ): bool {
	return [ 'sent' ] === array_values( array_unique( array_map( 'answer', [ $shown['url'], $shown['card_url'], $shown['thumbnail'], $shown['viewer_url'] ] ) ) );
}

function status_of( int $id ): string {
	return (string) get_post_meta( $id, IARF_Media_Derivative_Service::META_STATUS, true );
}

function add_job( int $id ): void {
	$GLOBALS['readiness_jobs'][] = [ IARF_Media_Job_Dispatcher::MEDIA_DERIVATIVE_HOOK, [ $id ] ];
}

// A page of the feed with a dozen stored photos.
$page = range( 101, 112 );
array_map( 'picture', $page );
$shown = [];
$feed = readiness_cost( static function () use ( $page, &$shown ): void {
	$shown = array_map( 'look', $page );
} );
readiness_check( 0 === $feed['store_copies'] && 0 === $feed['bytes_read'], sprintf( 'a page of the feed takes %d originals out of the store and reads %d bytes to see whether small versions are ready', $feed['store_copies'], $feed['bytes_read'] ) );
readiness_check( 0 === $feed['job_lookups'], sprintf( 'a page of the feed asks the job queue %d times', $feed['job_lookups'] ) );
readiness_check( 0 === $feed['db_writes'] && [] === $GLOBALS['readiness_jobs'], 'a page of ready pictures writes something or queues a job' );
readiness_check( [ PICTURE_PROFILES ] === array_values( array_unique( array_column( $shown, 'derivative_profiles' ), SORT_REGULAR ) ) && [ 'ready' ] === array_values( array_unique( array_column( $shown, 'derivative_status' ) ) ), 'a ready picture is not shown with its small versions' );
readiness_check( ! in_array( false, array_map( 'all_sent', $shown ), true ), 'the site refuses an address it gave out for a ready picture' );

// The stored small versions are what is sent, so the files in the work folder are not needed for them.
picture( 121, [ 'files' => [] ] );
$shown = look( 121 );
readiness_check( PICTURE_PROFILES === $shown['derivative_profiles'] && all_sent( $shown ), 'a picture with stored small versions is not shown with them once its work files are gone' );
readiness_check( [] === $GLOBALS['readiness_jobs'] && 'ready' === status_of( 121 ), 'a picture with stored small versions is made again because its work files are gone' );

// The original was replaced. Its rows are of the earlier one, which the asset route does not send.
picture( 122, [ 'made_from' => 'the original before this one' ] );
$shown = look( 122 );
readiness_check( all_sent( $shown ), 'a page is given small versions of a replaced original, which the site refuses to send' );
readiness_check( 1 === count( $GLOBALS['readiness_jobs'] ) && 'queued' === status_of( 122 ), 'a replaced original is not queued for new small versions' );
$again = readiness_cost( static fn() => look( 122 ) );
readiness_check( 0 === $again['job_lookups'] + $again['jobs_scheduled'] + $again['db_writes'] + $again['store_copies'], 'a second look at a queued picture does the work again' );

// Small versions made before the original was stored have files and no rows. They are shown while the job stores them.
picture( 123, [ 'rows' => [] ] );
$shown = look( 123 );
readiness_check( PICTURE_PROFILES === $shown['derivative_profiles'] && all_sent( $shown ), 'small versions without a row are no longer shown from their files' );
readiness_check( 1 === count( $GLOBALS['readiness_jobs'] ), 'small versions without a row are taken for ready, so they are never stored' );
if ( $GLOBALS['readiness_jobs'] ) {
	readiness_run_job();
}
$shown = look( 123 );
readiness_check( str_contains( $shown['url'], '/assets/' ) && all_sent( $shown ) && [] === $GLOBALS['readiness_jobs'] && 'ready' === status_of( 123 ), 'the job does not store the small versions that had no row' );

// Looking at a picture that waits, or that could not be made, changes nothing: neither the feed nor an old address.
foreach ( [ 131 => 'failed', 132 => 'queued', 133 => 'retrying' ] as $id => $status ) {
	picture( $id, [ 'status' => $status, 'made_from' => 'the original before this one', 'files' => [] ] );
	if ( 'failed' !== $status ) {
		add_job( $id );
	}
	$jobs = $GLOBALS['readiness_jobs'];
	$meta = $GLOBALS['readiness_meta'][ $id ];
	$looks = readiness_cost( static function () use ( $id ): void {
		look( $id );
		answer( work_address( $id, 'medium' ) );
		answer( work_address( $id, 'medium' ) );
	} );
	readiness_check( $jobs === $GLOBALS['readiness_jobs'] && $meta === $GLOBALS['readiness_meta'][ $id ], sprintf( 'looking at a picture that is %s changes it to %s with %d jobs', $status, status_of( $id ), count( $GLOBALS['readiness_jobs'] ) ) );
	readiness_check( 0 === $looks['store_copies'] + $looks['bytes_read'] + $looks['job_lookups'] + $looks['db_writes'], sprintf( 'looking at a picture that is %s takes %d originals out of the store and asks the job queue %d times', $status, $looks['store_copies'], $looks['job_lookups'] ) );
}

// An old address may ask for a small version once, if there is one of that name.
picture( 141, [ 'original' => readiness_photo( 120 ), 'files' => array_diff( PICTURE_PROFILES, [ 'card' ] ) ] );
readiness_check( 'derivative_not_ready' === answer( work_address( 141, 'poster' ) ) && [] === $GLOBALS['readiness_jobs'], 'asking for a small version that no picture has queues a job' );
readiness_check( 'sent' === answer( work_address( 141, 'medium' ) ), 'a file that is there is refused because another one is not' );
readiness_check( 'derivative_not_ready' === answer( work_address( 141, 'card' ) ) && 1 === count( $GLOBALS['readiness_jobs'] ), 'a missing file of a ready picture is not asked for' );
$again = readiness_cost( static fn() => answer( work_address( 141, 'card' ) ) );
readiness_check( 0 === $again['store_copies'] + $again['job_lookups'] + $again['db_writes'], 'a missing file that is already asked for is asked for again' );
readiness_run_job();
readiness_check( 'sent' === answer( work_address( 141, 'card' ) ) && 'ready' === status_of( 141 ), 'the job does not bring a missing file back' );

// The page is open while the job is still storing: the picture must not be left waiting for a job that is over.
picture( 142, [ 'status' => 'queued', 'original' => readiness_photo( 90 ), 'record' => false, 'rows' => [], 'files' => [] ] );
add_job( 142 );
$GLOBALS['readiness_store']->on_put = static fn() => look( 142 );
readiness_run_job();
$GLOBALS['readiness_store']->on_put = null;
$shown = look( 142 );
readiness_check( 'ready' === status_of( 142 ) && [] === $GLOBALS['readiness_jobs'], 'a look during the job leaves the picture ' . status_of( 142 ) );
readiness_check( PICTURE_PROFILES === $shown['derivative_profiles'] && all_sent( $shown ), 'the job does not make a new picture ready' );

// The job reads the original and refuses a damaged one. After its last attempt no look brings it back.
picture( 143, [ 'status' => 'queued', 'original' => readiness_photo( 60 ), 'record' => false, 'rows' => [], 'files' => [] ] );
file_put_contents( $GLOBALS['readiness_store']->file( 'objects/143/original' ), 'damaged' );
add_job( 143 );
for ( $runs = 0; $runs < 10 && $GLOBALS['readiness_jobs']; $runs++ ) {
	readiness_run_job();
	look( 143 );
	answer( work_address( 143, 'medium' ) );
}
readiness_check( IARF_Media_Job_Dispatcher::MAX_ATTEMPTS === $runs && 'failed' === status_of( 143 ), sprintf( 'a damaged original is tried %d times and ends %s', $runs, status_of( 143 ) ) );
readiness_check( str_contains( (string) get_post_meta( 143, IARF_Media_Derivative_Service::META_ERROR, true ), 'checksum' ), 'the job does not say that the bytes of the original are wrong' );

// An original in uploads that was never stored has no rows. Its files answer, as before.
picture( 151, [ 'stored' => false ] );
$local = readiness_cost( static function () use ( &$shown ): void {
	$shown = look( 151 );
} );
readiness_check( 'ready' === $shown['derivative_status'] && PICTURE_PROFILES === $shown['derivative_profiles'] && 'sent' === answer( $shown['thumbnail'] ), 'a picture that is only in uploads is not shown with its small versions' );
readiness_check( 0 === $local['bytes_read'] + $local['job_lookups'] && [] === $GLOBALS['readiness_jobs'], 'a picture that is only in uploads is read or queued by a look' );
picture( 152, [ 'local' => true ] );
readiness_check( PICTURE_PROFILES === look( 152 )['derivative_profiles'] && [] === $GLOBALS['readiness_jobs'], 'a stored picture whose original is still in uploads is not ready' );

// The command that lists the pictures still tells a waiting picture from one whose job is lost, and it is the way to
// try a picture again that could not be made.
picture( 161, [ 'status' => 'queued', 'record' => false, 'rows' => [], 'files' => [] ] );
$lost = iarf_network_audit_app_media( [ 'attachment_id' => 161 ] )['sample'][0];
add_job( 161 );
$waiting = iarf_network_audit_app_media( [ 'attachment_id' => 161 ] )['sample'][0];
readiness_check( [ 'queued', false, 'queued', true ] === [ $lost['derivative_status'], $lost['queued'], $waiting['derivative_status'], $waiting['queued'] ], 'the command does not show that the job of a queued picture is lost' );
picture( 162, [ 'status' => 'failed', 'original' => readiness_photo( 30 ), 'record' => false, 'rows' => [], 'files' => [] ] );
iarf_network_audit_app_media( [ 'attachment_id' => 162, 'derivative_filter' => 'failed' ] );
readiness_check( [] === $GLOBALS['readiness_jobs'] && 'failed' === status_of( 162 ), 'listing a picture that could not be made queues it' );
iarf_network_audit_app_media( [ 'attachment_id' => 162, 'derivative_filter' => 'failed', 'write' => true ] );
readiness_check( 1 === count( $GLOBALS['readiness_jobs'] ) && 'queued' === status_of( 162 ), 'the command does not try a picture again that could not be made' );
if ( $GLOBALS['readiness_jobs'] ) {
	readiness_run_job();
}
readiness_check( PICTURE_PROFILES === look( 162 )['derivative_profiles'], 'a picture that is tried again does not get its small versions' );

// A picture whose header states a size over the limits is refused before it is decoded. The refusal is final:
// the job does not queue the picture again.
picture( 170, [ 'status' => 'queued', 'original' => readiness_oversize_jpeg( 13000, 13000 ), 'record' => false, 'rows' => [], 'files' => [] ] );
add_job( 170 );
$decode_error = null;
try {
	readiness_run_job();
} catch ( Throwable $error ) {
	$decode_error = $error->getMessage();
}
readiness_check( null === $decode_error, 'the job must refuse a picture over the size limits without decoding it: ' . (string) $decode_error );
readiness_check( [] === $GLOBALS['readiness_jobs'], 'a picture over the size limits must not be queued again' );
readiness_check( 'failed' === status_of( 170 ), 'a picture over the size limits must be marked failed' );

// WordPress may ask for a size as width and height, in its media list for instance.
picture( 180 );
$by_name = static fn( string $name ): string => (string) wp_get_attachment_image_src( 180, $name )[0];
$warnings = [];
set_error_handler( static function ( int $level, string $message ) use ( &$warnings ): bool {
	$warnings[] = $message;
	return true;
} );
foreach ( [ [ [ 60, 60 ], 'thumbnail' ], [ [ 150, 151 ], 'medium' ], [ [ 1600, 900 ], 'large' ], [ [ 2000, 100 ], 'full' ], [ [], 'full' ] ] as [ $dimensions, $expected ] ) {
	$given = (string) wp_get_attachment_image_src( 180, $dimensions )[0];
	readiness_check( $by_name( $expected ) === $given, 'a size of ' . implode( ' by ', $dimensions ) . " must be answered with the {$expected} version, not {$given}" );
}
restore_error_handler();
readiness_check( [] === $warnings, 'a size given as width and height must cause no warning: ' . implode( '; ', $warnings ) );
readiness_check( $by_name( 'thumbnail' ) !== $by_name( 'full' ), 'the versions must have addresses of their own' );

readiness_finish( 'Picture readiness from rows', [
	sprintf(
		'One page of the feed, %d stored photos: %d originals taken from the store, %d bytes read, %d files looked for, %d job lookups, %d database reads.',
		count( $page ),
		$feed['store_copies'],
		$feed['bytes_read'],
		$feed['files_looked_for'],
		$feed['job_lookups'],
		$feed['db_reads']
	),
] );
