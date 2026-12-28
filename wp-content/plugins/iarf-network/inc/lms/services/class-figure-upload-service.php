<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-page-figures.php';
require_once __DIR__ . '/class-lms-staged-upload.php';

/**
 * Private, single-use byte staging for text figures. One upload carries one
 * image; a completed upload may place the figure in the working source text or
 * one of its translations in the same step, through the normal text save.
 *
 * Modelled on the cover upload: an expiring ticket authorises one byte PUT, an
 * add_option lock serialises start/receive/complete/cleanup, the idempotency
 * key makes a retried start return the same ticket, and a completed upload
 * replays its receipt. No client path reaches this service.
 */
final class IARF_LMS_Figure_Upload_Service {
	const MAX_BYTES       = 20971520;
	const TICKET_SECONDS  = 1800;
	const RECEIPT_SECONDS = 86400;
	const CLEANUP_HOOK    = 'iarf_lms_figure_upload_cleanup';

	const FILE_TYPES = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/svg+xml' );

	private $page_service;
	private $translation_service;
	private $check_permission;
	private $ingestor;
	private $stage_dir;
	private $staging;
	private $importer;

	/**
	 * @param IARF_LMS_Page_Service|null            $page_service        Text service.
	 * @param IARF_LMS_Page_Translation_Service|null $translation_service Translation service.
	 * @param callable|null                          $check_permission    function( int $course_id, int $page_id, ?string $language, int $actor ): bool|WP_Error
	 * @param callable|null                          $ingestor            function( string $path, array $args ): array|WP_Error
	 * @param string|null                            $stage_dir           Private staging directory (tests).
	 * @param callable|null                          $importer            function( string $path, array $args, int $actor ): array|WP_Error; defaults to IARF_Image_Import_Service.
	 */
	public function __construct( $page_service = null, $translation_service = null, $check_permission = null, $ingestor = null, $stage_dir = null, $importer = null ) {
		$this->page_service        = $page_service ?: new IARF_LMS_Page_Service();
		$this->translation_service = $translation_service ?: new IARF_LMS_Page_Translation_Service();
		$this->check_permission    = $check_permission;
		$this->ingestor            = $ingestor;
		$this->stage_dir = $stage_dir ?: IARF_LMS_Staged_Upload::default_stage_dir( 'figure' );
		$this->staging = new IARF_LMS_Staged_Upload( 'figure', $this->stage_dir );
		$this->importer            = $importer;
	}

	public static function max_bytes() {
		return class_exists( 'IARF_LMS_Cover_Upload_Service' ) ? IARF_LMS_Cover_Upload_Service::max_bytes() : self::MAX_BYTES;
	}

	private function error( $code, $status, $message, $data = array() ) {
		return new WP_Error( $code, $message, array_merge( array( 'status' => $status ), $data ) );
	}


	private function ticket( $id, $state, $token ) {
		return array(
			'upload_id'  => $id,
			'upload_url' => rest_url( 'iarf-lms/v1/courses/' . (int) $state['course_id'] . '/pages/' . (int) $state['page_id'] . '/figures/uploads/' . $id . '/bytes' ),
			'method'     => 'PUT',
			'headers'    => array(
				'X-IARF-Upload-Token' => $token,
				'Content-Type'        => (string) $state['params']['file_type'],
			),
			'expires_at' => gmdate( 'c', (int) $state['expires_at'] ),
		);
	}

	/**
	 * Effective target language of a start request (top-level language, else place.language).
	 *
	 * @param array $params Request.
	 * @return string|null|WP_Error
	 */
	private static function requested_language( array $params ) {
		$top   = array_key_exists( 'language', $params ) ? $params['language'] : null;
		$place = isset( $params['place'] ) && is_array( $params['place'] ) ? $params['place'] : array();
		$in_place = array_key_exists( 'language', $place ) ? $place['language'] : null;
		foreach ( array( $top, $in_place ) as $value ) {
			if ( null !== $value && ! is_string( $value ) ) {
				return new WP_Error( 'invalid_figure_language', 'language must be a BCP 47 string or null.', array( 'status' => 400, 'path' => '/language' ) );
			}
		}
		if ( null !== $top && null !== $in_place && $top !== $in_place ) {
			return new WP_Error( 'figure_language_mismatch', 'language and place.language must agree.', array( 'status' => 422 ) );
		}
		return null !== $top ? $top : $in_place;
	}

	/**
	 * Stage one upload ticket.
	 *
	 * @param int   $course_id Course ID.
	 * @param int   $page_id   Text ID.
	 * @param array $params    Request body.
	 * @param int   $actor     Uploader.
	 * @return array|WP_Error
	 */
	public function start( $course_id, $page_id, $params, $actor ) {
		$course_id = (int) $course_id;
		$page_id   = (int) $page_id;
		$actor     = (int) $actor;
		if ( $course_id < 1 || $page_id < 1 ) return $this->error( 'invalid_figure_target', 400, 'A course and a text are required.' );
		$required = array( 'file_name', 'file_type', 'file_size', 'idempotency_key' );
		$allowed  = array_merge( $required, array( 'checksum_sha256', 'place', 'language' ) );
		foreach ( $required as $field ) if ( ! array_key_exists( $field, $params ) ) return $this->error( 'missing_upload_field', 400, 'Missing upload field.', array( 'path' => '/' . $field ) );
		foreach ( array_keys( $params ) as $field ) if ( ! in_array( $field, $allowed, true ) ) return $this->error( 'unknown_upload_field', 400, 'Unknown upload field.', array( 'path' => '/' . $field ) );

		$language = self::requested_language( $params );
		if ( is_wp_error( $language ) ) return $language;
		if ( is_string( $language ) && '' === trim( $language ) ) $language = null;

		$auth = $this->authorize( $course_id, $page_id, $language, $actor );
		if ( is_wp_error( $auth ) ) return $auth;

		if ( ! is_string( $params['file_name'] ) || '' === trim( $params['file_name'] ) || strlen( $params['file_name'] ) > 255 || basename( $params['file_name'] ) !== $params['file_name'] || false !== strpbrk( $params['file_name'], "\\/" ) || preg_match( '/[\x00-\x1f]/', $params['file_name'] ) ) return $this->error( 'invalid_file_name', 400, 'Invalid file name.' );
		$file_type = is_string( $params['file_type'] ) ? strtolower( $params['file_type'] ) : '';
		if ( ! in_array( $file_type, self::FILE_TYPES, true ) ) return $this->error( 'invalid_file_type', 400, 'Unsupported image type.' );
		if ( ! is_int( $params['file_size'] ) || $params['file_size'] < 1 || $params['file_size'] > self::max_bytes() ) return $this->error( 'invalid_file_size', 413, 'Image exceeds the allowed size.', array( 'max_bytes' => self::max_bytes() ) );
		if ( ! is_string( $params['idempotency_key'] ) || ! preg_match( '/\A[A-Za-z0-9._:-]{1,128}\z/D', $params['idempotency_key'] ) ) return $this->error( 'invalid_idempotency_key', 400, 'Invalid idempotency key.' );
		if ( isset( $params['checksum_sha256'] ) && ( ! is_string( $params['checksum_sha256'] ) || ! preg_match( '/\A[a-fA-F0-9]{64}\z/D', $params['checksum_sha256'] ) ) ) return $this->error( 'invalid_checksum', 400, 'Invalid SHA-256 checksum.' );

		$place = $this->validate_place( $params['place'] ?? null );
		if ( is_wp_error( $place ) ) return $place;
		if ( null !== $place ) {
			$place_language = $place['language'] ?? null;
			if ( null !== $place_language && (string) $place_language !== (string) $language ) {
				return $this->error( 'figure_language_mismatch', 422, 'place.language and the upload language must agree.' );
			}
			// Freeze the resolved language: a translator's ticket can never fall
			// back to the source text because place.language was null.
			$place['language'] = $language;
		}

		// The text must exist and be readable to this actor, and a named heading
		// must exist in the body the figure would be inserted into.
		$current = $this->read_working( $course_id, $page_id, $language, $actor );
		if ( is_wp_error( $current ) ) return $current;
		if ( null !== $place && '' !== (string) ( $place['after_heading'] ?? '' ) ) {
			$probe = IARF_LMS_Page_Figures::insert( (string) $current['body'], '', (string) $place['after_heading'], false );
			if ( is_wp_error( $probe ) ) return $probe;
		}

		$params['file_type'] = $file_type;
		if ( isset( $params['checksum_sha256'] ) ) $params['checksum_sha256'] = strtolower( $params['checksum_sha256'] );
		$params['place']     = $place;
		$params['language']  = $language;
		$identity  = hash( 'sha256', wp_json_encode( $params ) );
		$index_key = $this->staging->index_key( array( $actor, $course_id, $page_id ), $params['idempotency_key'] );
		$id        = bin2hex( random_bytes( 32 ) );
		if ( ! add_option( $index_key, array( 'upload_id' => $id, 'identity' => $identity ), '', false ) ) {
			$index = get_option( $index_key, null );
			if ( ! is_array( $index ) || ! $this->staging->valid_id( $index['upload_id'] ?? null ) ) return $this->error( 'figure_upload_reconciliation_required', 503, 'Upload index needs reconciliation.' );
			if ( ! hash_equals( (string) ( $index['identity'] ?? '' ), $identity ) ) return $this->error( 'idempotency_conflict', 409, 'Idempotency key has different inputs.' );
			$id    = $index['upload_id'];
			$owner = $this->staging->lock( $id );
			if ( is_wp_error( $owner ) ) return $owner;
			try {
				$state = get_option( $this->staging->state_key( $id ), null );
				if ( ! is_array( $state ) || (int) ( $state['course_id'] ?? 0 ) !== $course_id || (int) ( $state['page_id'] ?? 0 ) !== $page_id || (int) ( $state['actor'] ?? 0 ) !== $actor ) return $this->error( 'figure_upload_reconciliation_required', 503, 'Upload state needs reconciliation.' );
				if ( (int) $state['expires_at'] <= time() || 'completed' === $state['phase'] ) return $this->error( 'figure_upload_expired', 410, 'Start a new upload with a new idempotency key.' );
				$token = bin2hex( random_bytes( 32 ) );
				$state['token_hash'] = hash( 'sha256', $token );
				if ( ! $this->staging->save( $id, $state ) ) return $this->error( 'figure_upload_persistence_failed', 503, 'Upload ticket could not be saved.' );
				return $this->ticket( $id, $state, $token );
			} finally { $this->staging->unlock( $id, $owner ); }
		}
		$token = bin2hex( random_bytes( 32 ) );
		$state = array( 'course_id' => $course_id, 'page_id' => $page_id, 'actor' => $actor, 'params' => $params,
			'phase' => 'started', 'token_hash' => hash( 'sha256', $token ), 'expires_at' => time() + self::TICKET_SECONDS );
		if ( ! add_option( $this->staging->state_key( $id ), $state, '', false ) ) {
			$current = get_option( $index_key, null );
			if ( is_array( $current ) && ( $current['upload_id'] ?? '' ) === $id ) delete_option( $index_key );
			return $this->error( 'figure_upload_persistence_failed', 503, 'Upload state could not be saved.' );
		}
		if ( ! $this->staging->schedule( $id, $state['expires_at'] + 60 ) ) {
			delete_option( $this->staging->state_key( $id ) );
			$index = get_option( $index_key, null );
			if ( is_array( $index ) && ( $index['upload_id'] ?? '' ) === $id ) delete_option( $index_key );
			return $this->error( 'figure_upload_schedule_failed', 503, 'Upload cleanup could not be scheduled.' );
		}
		return $this->ticket( $id, $state, $token );
	}

	/**
	 * Validate `place`, returning the normalised placement or null.
	 *
	 * @param mixed $place Submitted place.
	 * @return array|null|WP_Error
	 */
	private function validate_place( $place ) {
		if ( null === $place ) return null;
		if ( ! is_array( $place ) ) return $this->error( 'invalid_figure_place', 400, 'place must be an object or null.', array( 'path' => '/place' ) );
		$allowed = array( 'language', 'after_heading', 'at_end', 'alt', 'caption', 'width', 'expected_revision' );
		foreach ( array_keys( $place ) as $field ) if ( ! in_array( $field, $allowed, true ) ) return $this->error( 'unknown_place_field', 400, 'Unknown place field.', array( 'path' => '/place/' . $field ) );
		if ( array_key_exists( 'language', $place ) && null !== $place['language'] && ! is_string( $place['language'] ) ) return $this->error( 'invalid_figure_language', 400, 'place.language must be a BCP 47 string or null.', array( 'path' => '/place/language' ) );
		$after = array_key_exists( 'after_heading', $place ) ? $place['after_heading'] : null;
		$at_end = true === ( $place['at_end'] ?? false );
		if ( null !== $after && ( ! is_string( $after ) || ! preg_match( '/\A[A-Za-z][A-Za-z0-9_-]{0,79}\z/D', $after ) ) ) return $this->error( 'invalid_figure_place', 400, 'after_heading must be a heading id.', array( 'path' => '/place/after_heading' ) );
		if ( ( null === $after ) === ( false === $at_end ) ) return $this->error( 'invalid_figure_place', 400, 'Send exactly one of after_heading or at_end: true.', array( 'path' => '/place' ) );
		if ( ! array_key_exists( 'alt', $place ) || ! is_string( $place['alt'] ) ) return $this->error( 'invalid_figure_alt', 422, 'place.alt is required and must be a string.', array( 'path' => '/place/alt' ) );
		$alt_length = function_exists( 'mb_strlen' ) ? mb_strlen( $place['alt'], 'UTF-8' ) : strlen( $place['alt'] );
		if ( $alt_length > 500 ) return $this->error( 'invalid_figure_alt', 422, 'place.alt may be at most 500 characters.', array( 'path' => '/place/alt', 'max_length' => 500 ) );
		if ( array_key_exists( 'caption', $place ) && null !== $place['caption'] && ! is_string( $place['caption'] ) ) return $this->error( 'invalid_figure_caption', 422, 'place.caption must be a string.', array( 'path' => '/place/caption' ) );
		if ( array_key_exists( 'width', $place ) && ! in_array( $place['width'], IARF_LMS_Page_Figures::WIDTHS, true ) ) return $this->error( 'invalid_figure_width', 422, 'place.width must be text, wide or small.', array( 'path' => '/place/width' ) );
		if ( ! array_key_exists( 'expected_revision', $place ) || ! is_int( $place['expected_revision'] ) || $place['expected_revision'] < 1 ) return $this->error( 'expected_revision_required', 428, 'A positive expected_revision is required to place a figure.', array( 'path' => '/place/expected_revision' ) );
		return array(
			'language'          => $place['language'] ?? null,
			'after_heading'     => null === $after ? '' : $after,
			'at_end'            => $at_end,
			'alt'               => $place['alt'],
			'caption'           => (string) ( $place['caption'] ?? '' ),
			'width'             => (string) ( $place['width'] ?? 'text' ),
			'expected_revision' => (int) $place['expected_revision'],
		);
	}

	/**
	 * The working body a figure would be placed into, read through the text read.
	 *
	 * @param int         $course_id Course ID.
	 * @param int         $page_id   Text ID.
	 * @param string|null $language  Target language, null for the source.
	 * @param int         $actor     Reader.
	 * @return array{body:string,body_hash:string,translation_source_hash?:string}|WP_Error
	 */
	private function read_working( $course_id, $page_id, $language, $actor ) {
		if ( null === $language ) {
			$page = $this->page_service->get_page( $course_id, $page_id, $actor, '', 'working_draft' );
			return is_wp_error( $page ) ? $page : array( 'body' => (string) $page['body'], 'body_hash' => (string) $page['body_hash'] );
		}
		$translation = $this->translation_service->get_translation( $course_id, $page_id, $language );
		if ( is_wp_error( $translation ) ) return $translation;
		return array(
			'body'             => (string) ( $translation['body'] ?? '' ),
			'body_hash'        => (string) ( $translation['body_hash'] ?? '' ),
			// The row's own stored basis, not the current source hash: a stale
			// translation must stay stale after a figure is placed in it.
			'translation_source_hash' => (string) ( $translation['source_body_hash'] ?? '' ),
		);
	}

	/**
	 * @param int         $course_id Course ID.
	 * @param int         $page_id   Text ID.
	 * @param ?string     $language  Target language.
	 * @param int         $actor     Actor.
	 * @return true|WP_Error
	 */
	private function authorize( $course_id, $page_id, $language, $actor ) {
		if ( ! is_callable( $this->check_permission ) ) return $this->error( 'forbidden', 403, 'Access denied.' );
		$result = call_user_func( $this->check_permission, (int) $course_id, (int) $page_id, $language, (int) $actor );
		if ( is_wp_error( $result ) ) return $result;
		return true === $result ? true : $this->error( 'forbidden', 403, 'Access denied.' );
	}

	/**
	 * Accept the uploaded bytes for one ticket.
	 *
	 * @param int    $course_id   Course ID.
	 * @param int    $page_id     Text ID.
	 * @param string $upload_id   Ticket.
	 * @param string $token       Bearer token.
	 * @param mixed  $bytes       Raw body.
	 * @param string $content_type Content-Type header.
	 * @return array|WP_Error
	 */
	public function receive( $course_id, $page_id, $upload_id, $token, $bytes, $content_type ) {
		if ( ! $this->staging->valid_id( $upload_id ) ) return $this->error( 'figure_upload_not_found', 404, 'Upload not found.' );
		if ( ! preg_match( '/\A[a-f0-9]{64}\z/D', $token ) ) return $this->error( 'invalid_upload_token', 403, 'Invalid upload token.' );
		$owner = $this->staging->lock( $upload_id );
		if ( is_wp_error( $owner ) ) return $owner;
		try {
			$state = get_option( $this->staging->state_key( $upload_id ), null );
			if ( ! is_array( $state ) || (int) $state['course_id'] !== (int) $course_id || (int) $state['page_id'] !== (int) $page_id ) return $this->error( 'figure_upload_not_found', 404, 'Upload not found.' );
			if ( ! hash_equals( (string) $state['token_hash'], hash( 'sha256', $token ) ) ) return $this->error( 'invalid_upload_token', 403, 'Invalid upload token.' );
			if ( (int) $state['expires_at'] <= time() ) return $this->error( 'figure_upload_expired', 410, 'Upload ticket expired.' );
			if ( 'received' === $state['phase'] ) {
				if ( is_string( $bytes ) && hash_equals( (string) ( $state['source_checksum_sha256'] ?? '' ), hash( 'sha256', $bytes ) ) ) {
					$path = $this->staging->path( $upload_id );
					if ( ! is_file( $path ) || is_link( $path ) || ! hash_equals( (string) $state['source_checksum_sha256'], (string) hash_file( 'sha256', $path ) ) ) {
						return $this->error( 'figure_upload_reconciliation_required', 503, 'Staged image needs reconciliation.', array( 'reconciliation_required' => true, 'upload_id' => $upload_id ) );
					}
					return array( 'upload_id' => $upload_id, 'received' => true, 'source_checksum_sha256' => $state['source_checksum_sha256'] );
				}
				return $this->error( 'upload_bytes_conflict', 409, 'Different upload bytes were already accepted.' );
			}
			if ( 'started' !== $state['phase'] ) return $this->error( 'upload_bytes_conflict', 409, 'Upload bytes were already accepted or completion started.' );
			if ( ! is_string( $bytes ) || '' === $bytes || strlen( $bytes ) > self::max_bytes() || strlen( $bytes ) !== (int) $state['params']['file_size'] ) return $this->error( 'invalid_upload_size', 413, 'Uploaded byte count does not match.' );
			$declared = (string) $state['params']['file_type'];
			if ( strtolower( trim( explode( ';', $content_type )[0] ) ) !== $declared ) return $this->error( 'upload_mime_mismatch', 415, 'Content type does not match the ticket.' );
			$submitted = hash( 'sha256', $bytes );
			if ( isset( $state['params']['checksum_sha256'] ) && ! hash_equals( (string) $state['params']['checksum_sha256'], $submitted ) ) return $this->error( 'upload_checksum_mismatch', 409, 'Image checksum does not match.' );
			$width  = 0;
			$height = 0;
			if ( 'image/svg+xml' === $declared ) {
				if ( ! class_exists( 'IARF_Network_Media_SVG_Helper' ) ) return $this->error( 'figure_svg_rejected', 422, 'The SVG sanitiser is unavailable.', array( 'reason' => 'svg_sanitizer_unavailable' ) );
				$clean = IARF_Network_Media_SVG_Helper::sanitize_string( $bytes );
				if ( is_wp_error( $clean ) ) return $this->error( 'figure_svg_rejected', 422, $clean->get_error_message(), array( 'reason' => $clean->get_error_code() ) );
				$bytes  = (string) $clean['svg'];
				$width  = max( 0, (int) ( $clean['width'] ?? 0 ) );
				$height = max( 0, (int) ( $clean['height'] ?? 0 ) );
			} else {
				$detected = function_exists( 'getimagesizefromstring' ) ? @getimagesizefromstring( $bytes ) : false;
				if ( ! is_array( $detected ) || $detected['mime'] !== $declared ) return $this->error( 'upload_mime_mismatch', 415, 'Image bytes do not match the declared type.' );
				$width  = max( 0, (int) $detected[0] );
				$height = max( 0, (int) $detected[1] );
			}
			$checksum = hash( 'sha256', $bytes );
			$staged = $this->staging->stage( $upload_id, $bytes );
			if ( null !== $staged ) return $this->error( 'figure_upload_storage_failed', 503, 'unavailable' === $staged ? 'Private upload staging is unavailable.' : 'Uploaded bytes could not be staged.' );
			$path = $this->staging->path( $upload_id );
			$state['phase']                  = 'received';
			$state['source_checksum_sha256'] = $submitted;
			$state['staged_checksum_sha256'] = $checksum;
			$state['bytes']                  = strlen( $bytes );
			$state['width']                  = $width;
			$state['height']                 = $height;
			if ( ! $this->staging->save( $upload_id, $state ) ) { @unlink( $path ); return $this->error( 'figure_upload_persistence_failed', 503, 'Uploaded bytes could not be recorded.' ); }
			return array( 'upload_id' => $upload_id, 'received' => true, 'source_checksum_sha256' => $submitted );
		} finally { $this->staging->unlock( $upload_id, $owner ); }
	}

	/**
	 * Ingest the staged image, add the working reference, and place it when asked.
	 *
	 * @param int   $course_id Course ID.
	 * @param int   $page_id   Text ID.
	 * @param array $params    { upload_id, expected_revision? }
	 * @param int   $actor     Actor.
	 * @return array|WP_Error
	 */
	public function complete( $course_id, $page_id, array $params, $actor ) {
		$course_id = (int) $course_id;
		$page_id   = (int) $page_id;
		$actor     = (int) $actor;
		$upload_id = isset( $params['upload_id'] ) && is_string( $params['upload_id'] ) ? $params['upload_id'] : '';
		if ( ! $this->staging->valid_id( $upload_id ) ) return $this->error( 'figure_upload_not_found', 404, 'Upload not found.' );
		$owner = $this->staging->lock( $upload_id );
		if ( is_wp_error( $owner ) ) return $owner;
		try {
			$state = get_option( $this->staging->state_key( $upload_id ), null );
			if ( ! is_array( $state ) || (int) $state['course_id'] !== $course_id || (int) $state['page_id'] !== $page_id || (int) $state['actor'] !== $actor ) return $this->error( 'figure_upload_not_found', 404, 'Upload not found.' );
			if ( 'completed' === $state['phase'] && isset( $state['receipt'] ) ) return $state['receipt'];
			if ( 'completed' === $state['phase'] ) return $this->error( 'figure_upload_reconciliation_required', 503, 'Completion receipt needs reconciliation.', array( 'reconciliation_required' => true, 'upload_id' => $upload_id ) );
			if ( 'failed' === $state['phase'] && isset( $state['failure'] ) ) {
				// The importer refused the source (too large, too many frames,
				// no re-encoder): replay its own code and status, not a 503.
				$failure = (array) $state['failure'];
				$data    = (array) ( $failure['data'] ?? array() );
				if ( ! isset( $data['status'] ) ) {
					$data['status'] = (int) ( $failure['status'] ?? 0 );
				}
				$data['upload_id'] = $upload_id;
				$data['retryable'] = false;
				return new WP_Error( (string) ( $failure['code'] ?? 'figure_upload_failed' ), (string) ( $failure['message'] ?? 'The image was refused.' ), $data );
			}
			if ( 'importing' === $state['phase'] || 'reconciliation' === $state['phase'] ) return $this->error( 'figure_upload_reconciliation_required', 503, 'Upload completion needs reconciliation.', array_merge(
				(array) ( $state['reconciliation'] ?? array() ),
				array( 'retryable' => false, 'reconciliation_required' => true, 'upload_id' => $upload_id, 'course_id' => $course_id )
			) );
			if ( (int) $state['expires_at'] <= time() ) return $this->error( 'figure_upload_expired', 410, 'Upload expired.' );
			if ( 'received' !== $state['phase'] ) return $this->error( 'figure_upload_incomplete', 409, 'Upload bytes have not been accepted.' );
			$place = $state['params']['place'] ?? null;
			if ( null !== $place && (string) ( $place['language'] ?? '' ) !== (string) ( $state['params']['language'] ?? '' ) ) {
				return $this->error( 'figure_language_mismatch', 422, 'The ticket target and its language disagree.' );
			}
			$auth = $this->authorize( $course_id, $page_id, $state['params']['language'] ?? null, $actor );
			if ( is_wp_error( $auth ) ) return $auth;
			$path = $this->staging->path( $upload_id );
			if ( ! is_file( $path ) || is_link( $path ) || filesize( $path ) !== (int) ( $state['bytes'] ?? $state['params']['file_size'] ) ) return $this->error( 'figure_upload_reconciliation_required', 503, 'Staged image is missing or changed.', array( 'reconciliation_required' => true, 'upload_id' => $upload_id ) );
			$bytes = file_get_contents( $path );
			if ( false === $bytes || ! hash_equals( (string) ( $state['staged_checksum_sha256'] ?? $state['source_checksum_sha256'] ), hash( 'sha256', $bytes ) ) ) return $this->error( 'figure_upload_reconciliation_required', 503, 'Staged image is missing or changed.', array( 'reconciliation_required' => true, 'upload_id' => $upload_id ) );

			$attachment_id = (int) ( $state['attachment_id'] ?? 0 );
			if ( $attachment_id < 1 ) {
				$state['phase'] = 'importing';
				if ( ! $this->staging->save( $upload_id, $state ) ) return $this->error( 'figure_upload_persistence_failed', 503, 'Completion could not be reserved.' );
				try {
					if ( 'image/svg+xml' === (string) $state['params']['file_type'] ) {
						// The staged bytes are already the sanitised SVG: ingest them
						// and verify the staged checksum, never the submitted one.
						$args = array(
							'filename'         => (string) $state['params']['file_name'],
							'mime_type'        => 'image/svg+xml',
							'title'            => (string) $state['params']['file_name'],
							'caption'          => (string) ( $place['caption'] ?? '' ),
							'alt_text'         => (string) ( $place['alt'] ?? '' ),
							'owner_user_id'    => $actor,
							'kind'             => 'app_media',
							'usage'            => 'lms_page_figure',
							'visibility'       => 'user_private',
							'reference_type'   => IARF_LMS_Page_Figures::REFERENCE_TYPE,
							'reference_id'     => $course_id,
							'reference_sub_id' => 0,
							'role'             => IARF_LMS_Page_Figures::WORKING_ROLE,
							'width'            => (int) ( $state['width'] ?? 0 ),
							'height'           => (int) ( $state['height'] ?? 0 ),
							'checksum_sha256'  => (string) ( $state['staged_checksum_sha256'] ?? $state['source_checksum_sha256'] ),
						);
						$result = is_callable( $this->ingestor )
							? call_user_func( $this->ingestor, $path, $args )
							: IARF_Protected_Media_Ingest_Service::ingest_file( $path, $args );
					} else {
						// Rasters take the cover path: validate, cap, orient,
						// strip metadata and re-encode before the bytes are stored.
						$result = $this->import_raster( $path, $upload_id, $state, $place, $course_id, $actor );
					}
				} catch ( Throwable $error ) {
					$result = $this->error( 'figure_upload_import_exception', 503, 'Image import needs reconciliation.' );
				}
				if ( is_wp_error( $result ) ) {
					$data   = (array) $result->get_error_data();
					$status = (int) ( $data['status'] ?? 0 );
					if ( $status >= 400 && $status < 500 ) {
						// A refusal before any attachment exists is the caller's
						// answer, not an unknown outcome: the ticket is failed,
						// replays the same error, and is swept at expiry.
						$state['phase']   = 'failed';
						$state['failure'] = array(
							'code'    => $result->get_error_code(),
							'status'  => $status,
							'message' => $result->get_error_message(),
							'data'    => array_intersect_key( $data, array_flip( array( 'path', 'reason', 'max_bytes', 'max_dimension', 'max_pixels', 'max_frames', 'width', 'height', 'frames' ) ) ),
						);
						$this->staging->save( $upload_id, $state );
						$data['upload_id'] = $upload_id;
						$data['retryable'] = false;
						return new WP_Error( $result->get_error_code(), $result->get_error_message(), $data );
					}
					$state['phase']          = 'reconciliation';
					$context                 = array_intersect_key( $data, array_flip( array( 'status', 'reason' ) ) );
					$state['reconciliation'] = array_merge( $context, array( 'source_code' => $result->get_error_code(), 'upload_id' => $upload_id ) );
					$this->staging->save( $upload_id, $state );
					return $this->error( 'figure_upload_reconciliation_required', 503, 'Image import needs reconciliation.', $state['reconciliation'] );
				}
				$attachment_id = (int) ( $result['attachment_id'] ?? 0 );
				if ( $attachment_id < 1 ) {
					$state['phase'] = 'reconciliation';
					$this->staging->save( $upload_id, $state );
					return $this->error( 'figure_upload_reconciliation_required', 503, 'Image import result needs reconciliation.', array( 'reconciliation_required' => true, 'upload_id' => $upload_id ) );
				}
				$state['attachment_id'] = $attachment_id;
				$state['processed_checksum_sha256'] = (string) ( $result['processed_checksum_sha256'] ?? ( $state['staged_checksum_sha256'] ?? '' ) );
				$state['phase']         = 'received';
				if ( ! $this->staging->save( $upload_id, $state ) ) return $this->error( 'figure_upload_reconciliation_required', 503, 'Import result could not be saved.', array( 'reconciliation_required' => true, 'upload_id' => $upload_id, 'attachment_id' => $attachment_id ) );
			}

			$placed = null;
			if ( null !== $place ) {
				$expected = array_key_exists( 'expected_revision', $params ) ? (int) $params['expected_revision'] : (int) $place['expected_revision'];
				$current  = $this->read_working( $course_id, $page_id, $place['language'] ?? null, $actor );
				if ( is_wp_error( $current ) ) return $this->placement_error( $upload_id, $state, $current );
				$markup = IARF_LMS_Page_Figures::markup( $attachment_id, (string) $place['alt'], (string) $place['caption'], (string) $place['width'] );
				$body   = IARF_LMS_Page_Figures::insert( (string) $current['body'], $markup, (string) $place['after_heading'], (bool) $place['at_end'] );
				if ( is_wp_error( $body ) ) return $this->placement_error( $upload_id, $state, $body );
				if ( null === ( $place['language'] ?? null ) ) {
					$saved = $this->page_service->save_page( $course_id, $page_id, array(
						'body'               => $body,
						'expected_revision'  => $expected,
						'expected_body_hash' => (string) $current['body_hash'],
					), $actor );
					$language = null;
				} else {
					$saved = $this->translation_service->save_translation( $course_id, $page_id, (string) $place['language'], array(
						'body'               => $body,
						'expected_revision'  => $expected,
						'expected_body_hash' => (string) $current['body_hash'],
						'source_body_hash'   => (string) ( $current['translation_source_hash'] ?? '' ),
					), $actor );
					$language = (string) $place['language'];
				}
				if ( is_wp_error( $saved ) ) return $this->placement_error( $upload_id, $state, $saved );
				$placed = array(
					'language'         => $language,
					'page_id'          => $page_id,
					'content_revision' => (int) ( $saved['content_revision'] ?? 0 ),
					'body_hash'        => (string) ( $saved['body_hash'] ?? '' ),
				);
			}

			$delivery = IARF_LMS_Page_Figures::delivery( $attachment_id, $actor );
			$receipt  = array(
				'success'       => true,
				'upload_id'     => $upload_id,
				'attachment_id' => $attachment_id,
				'media_kind'    => ( 'diagram' === ( $delivery['media_kind'] ?? '' ) ) ? 'diagram' : 'image',
				'width'         => (int) ( $delivery['width'] ?? ( $state['width'] ?? 0 ) ),
				'height'        => (int) ( $delivery['height'] ?? ( $state['height'] ?? 0 ) ),
				'preview'       => array(
					'src'      => (string) ( $delivery['src'] ?? '' ),
					'full_src' => (string) ( $delivery['full_src'] ?? '' ),
				),
				'source_checksum_sha256'    => (string) ( $state['source_checksum_sha256'] ?? '' ),
				'processed_checksum_sha256' => (string) ( $state['processed_checksum_sha256'] ?? '' ),
				'placed'        => $placed,
			);
			$state['receipt']            = $receipt;
			$state['phase']              = 'completed';
			$state['receipt_expires_at'] = time() + self::RECEIPT_SECONDS;
			if ( ! $this->staging->save( $upload_id, $state ) ) return $this->error( 'figure_upload_reconciliation_required', 503, 'Completion receipt could not be saved.', array( 'reconciliation_required' => true, 'upload_id' => $upload_id, 'attachment_id' => $attachment_id ) );
			@unlink( $path );
			$this->staging->schedule( $upload_id, $state['receipt_expires_at'] + 60 );
			return $receipt;
		} finally { $this->staging->unlock( $upload_id, $owner ); }
	}

	/**
	 * Sanitise a staged raster through the shared image importer: validate,
	 * apply the dimension, pixel and frame caps, fix orientation, strip
	 * metadata and re-encode, then ingest the processed file as a working
	 * course figure. The importer's reference policy puts the object on the
	 * course with the `text_figure_working` role.
	 *
	 * @param string     $path      Staged raw file.
	 * @param string     $upload_id Ticket ID (idempotent import key).
	 * @param array      $state     Ticket state.
	 * @param array|null $place     Frozen placement.
	 * @param int        $course_id Course ID.
	 * @param int        $actor     Uploader.
	 * @return array|WP_Error
	 */
	private function import_raster( $path, $upload_id, array $state, $place, $course_id, $actor ) {
		$bytes = file_get_contents( $path );
		if ( false === $bytes ) {
			return $this->error( 'figure_upload_storage_failed', 503, 'The staged image could not be read.' );
		}
		$params = array(
			'content_base64'  => base64_encode( $bytes ),
			'filename'        => (string) $state['params']['file_name'],
			'mime_type'       => (string) $state['params']['file_type'],
			'title'           => (string) $state['params']['file_name'],
			'caption'         => (string) ( $place['caption'] ?? '' ),
			'alt_text'        => (string) ( $place['alt'] ?? '' ),
			'owner_user_id'   => (int) $actor,
			'usage'           => 'lms_page_figure',
			'course_id'       => (int) $course_id,
			'visibility'      => 'user_private',
			'checksum_sha256' => (string) $state['source_checksum_sha256'],
			'idempotency_key' => 'figure-' . (string) $upload_id,
		);
		if ( is_callable( $this->importer ) ) {
			return call_user_func( $this->importer, $path, $params, (int) $actor );
		}
		if ( ! class_exists( 'IARF_Image_Import_Service' ) ) {
			return $this->error( 'figure_import_unavailable', 503, 'The shared image importer is unavailable.' );
		}
		return ( new IARF_Image_Import_Service() )->import( IARF_Image_Import_Service::DESTINATION_PROTECTED, $params, (int) $actor );
	}

	/**
	 * A failed placement keeps the staged upload and the imported attachment, so a
	 * retried complete with a fresh expected_revision (or after creating the
	 * translation) does not import a second one.
	 *
	 * @param string   $upload_id Ticket.
	 * @param array    $state     State.
	 * @param WP_Error $error     Save error.
	 * @return WP_Error
	 */
	private function placement_error( $upload_id, array $state, WP_Error $error ) {
		$state['phase'] = 'received';
		$this->staging->save( $upload_id, $state );
		$data = (array) $error->get_error_data();
		$data['upload_id'] = $upload_id;
		$data['retryable'] = true;
		return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
	}

	/**
	 * Delete one expired ticket (or its receipt) and its staged bytes.
	 *
	 * @param string $upload_id Ticket.
	 * @return bool|WP_Error
	 */
	public function cleanup( $upload_id ) {
		return $this->staging->sweep( $upload_id, array( 'actor', 'course_id', 'page_id' ) );
	}
}
