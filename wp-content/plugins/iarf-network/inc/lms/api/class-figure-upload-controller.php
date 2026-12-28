<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../services/class-figure-upload-service.php';
require_once __DIR__ . '/class-lms-request-params.php';

/**
 * Route-facing staged image transfer for text figures (namespace iarf-lms/v1).
 *
 * The byte PUT is authorised by its single-use token alone; start and complete
 * are authorised by the text's own checks: a course editor, or a translator
 * assigned to the language the upload names (top-level `language` or
 * `place.language`).
 */
final class IARF_LMS_Figure_Upload_Controller {
	private $service;

	/**
	 * @param IARF_LMS_Figure_Upload_Service|null $service Upload service.
	 */
	public function __construct( $service = null ) {
		$this->service = $service instanceof IARF_LMS_Figure_Upload_Service
			? $service
			: new IARF_LMS_Figure_Upload_Service( null, null, array( $this, 'authorize' ) );
	}

	/** @return array */
	public static function start_schema() {
		$place = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'alt', 'expected_revision' ),
			'properties'           => array(
				'language'          => array( 'type' => array( 'string', 'null' ), 'maxLength' => 35, 'description' => 'Target language; absent or null places in the source text.' ),
				'after_heading'     => array( 'type' => 'string', 'pattern' => '^[A-Za-z][A-Za-z0-9_-]{0,79}$', 'description' => 'Heading id; the figure is inserted immediately after that heading element.' ),
				'at_end'            => array( 'type' => 'boolean', 'enum' => array( true ), 'description' => 'Insert the figure at the end of the body.' ),
				'alt'               => array( 'type' => 'string', 'maxLength' => 500, 'description' => 'Alt text (may be empty; the image_without_alt check is advisory).' ),
				'caption'           => array( 'type' => 'string', 'description' => 'Plain-text caption; omitted or empty means no figcaption.' ),
				'width'             => array( 'type' => 'string', 'enum' => IARF_LMS_Page_Figures::WIDTHS, 'default' => 'text' ),
				'expected_revision' => array( 'type' => 'integer', 'minimum' => 1 ),
			),
			'oneOf'                => array(
				array( 'required' => array( 'after_heading' ), 'not' => array( 'required' => array( 'at_end' ) ) ),
				array( 'required' => array( 'at_end' ), 'not' => array( 'required' => array( 'after_heading' ) ) ),
			),
		);
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'file_name', 'file_type', 'file_size', 'idempotency_key' ),
			'properties'           => array(
				'file_name'       => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => 'A nonblank basename without path separators.' ),
				'file_type'       => array( 'type' => 'string', 'enum' => IARF_LMS_Figure_Upload_Service::FILE_TYPES ),
				'file_size'       => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => IARF_LMS_Figure_Upload_Service::max_bytes() ),
				'checksum_sha256' => array( 'type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$' ),
				'idempotency_key' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 128, 'pattern' => '^[A-Za-z0-9._:-]{1,128}$' ),
				'language'        => array( 'type' => array( 'string', 'null' ), 'maxLength' => 35, 'description' => 'Target language this upload is for, when it is not the source text. Must equal place.language when both are sent.' ),
				'place'           => $place,
			),
		);
	}

	/** @return array */
	public static function complete_schema() {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'upload_id' ),
			'properties'           => array(
				'upload_id'         => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ),
				'expected_revision' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Retry a placement refused for a stale revision (409 course_revision_conflict) with the current revision.' ),
			),
		);
	}

	/**
	 * The start/complete permission: a text editor, or a translator of the
	 * language the upload names.
	 *
	 * @param int         $course_id Course ID.
	 * @param int         $page_id   Text ID.
	 * @param string|null $language  Target language.
	 * @param int         $actor     Actor.
	 * @return true|WP_Error
	 */
	public function authorize( $course_id, $page_id, $language, $actor ) {
		unset( $page_id );
		$course_id = (int) $course_id;
		$actor     = (int) $actor;
		if ( $course_id < 1 || $actor < 1 ) return new WP_Error( 'forbidden', 'Access denied.', array( 'status' => 403 ) );
		if ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ) return true;
		$course = class_exists( 'IARF_LMS_Access_Policy' ) ? IARF_LMS_Access_Policy::course( $course_id ) : null;
		if ( $course && IARF_LMS_Access_Policy::can_manage( $course, $actor ) ) return true;
		if ( is_string( $language ) && '' !== trim( $language ) && class_exists( 'IARF_LMS_Page_Translation_Service' ) ) {
			$allowed = ( new IARF_LMS_Page_Translation_Service() )->allowed_translation_languages( $course_id, $actor );
			if ( null === $allowed ) return true;
			$normalised = class_exists( 'IARF_LMS_Localization_Service' )
				? IARF_LMS_Localization_Service::normalize_language( $language )
				: strtolower( trim( $language ) );
			if ( in_array( $normalised, (array) $allowed, true ) ) return true;
		}
		return new WP_Error( 'forbidden', 'Access denied.', array( 'status' => 403 ) );
	}

	/** @param WP_REST_Request $request Request. @return true|WP_Error */
	public function check_permission( $request ) {
		return $this->authorize(
			(int) ( $request['id'] ?? 0 ),
			(int) ( $request['page_id'] ?? 0 ),
			$this->requested_language( $this->params( $request ) ),
			(int) get_current_user_id()
		);
	}

	/**
	 * Completion names only a ticket, so its route checks that the actor may
	 * work on the course at all (a translator may complete their own ticket);
	 * the service then checks the actor against the ticket's frozen language.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function check_complete_permission( $request ) {
		$course_id = (int) ( $request['id'] ?? 0 );
		$actor     = (int) get_current_user_id();
		if ( $course_id < 1 || $actor < 1 ) return new WP_Error( 'forbidden', 'Access denied.', array( 'status' => 403 ) );
		if ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ) return true;
		$course = class_exists( 'IARF_LMS_Access_Policy' ) ? IARF_LMS_Access_Policy::course( $course_id ) : null;
		if ( $course && IARF_LMS_Access_Policy::can_manage( $course, $actor ) ) return true;
		if ( class_exists( 'IARF_LMS_Access_Policy' ) && IARF_LMS_Access_Policy::can_work_with_course_id( $course_id, $actor ) ) return true;
		if ( class_exists( 'IARF_LMS_Page_Translation_Service' ) ) {
			$allowed = ( new IARF_LMS_Page_Translation_Service() )->allowed_translation_languages( $course_id, $actor );
			if ( is_array( $allowed ) && array() !== $allowed ) return true;
		}
		return new WP_Error( 'forbidden', 'Access denied.', array( 'status' => 403 ) );
	}

	/** @param WP_REST_Request $request Request. @return WP_REST_Response|WP_Error */
	public function start( $request ) {
		$result = $this->service->start( (int) $request['id'], (int) $request['page_id'], $this->params( $request ), (int) get_current_user_id() );
		if ( is_wp_error( $result ) ) return $result;
		$response = rest_ensure_response( $result );
		$response->set_status( 201 );
		return $response;
	}

	/** @param WP_REST_Request $request Request. @return WP_REST_Response|WP_Error */
	public function receive( $request ) {
		// The single-use bearer token is the sole authority for the byte PUT.
		$result = $this->service->receive(
			(int) ( $request['id'] ?? 0 ),
			(int) ( $request['page_id'] ?? 0 ),
			(string) ( $request['upload_id'] ?? '' ),
			(string) ( $request->get_header( 'x-iarf-upload-token' ) ?? '' ),
			$request->get_body(),
			(string) ( $request->get_header( 'content-type' ) ?? '' )
		);
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/** @param WP_REST_Request $request Request. @return WP_REST_Response|WP_Error */
	public function complete( $request ) {
		$params = $this->params( $request );
		unset( $params['id'], $params['page_id'] );
		$result = $this->service->complete( (int) $request['id'], (int) $request['page_id'], $params, (int) get_current_user_id() );
		if ( is_wp_error( $result ) ) return $result;
		if ( is_array( $result ) && class_exists( 'IARF_LMS_Draft_Status' ) ) $result['draft_status'] = IARF_LMS_Draft_Status::for_course( (int) $request['id'] );
		return rest_ensure_response( $result );
	}

	/**
	 * @param array $params Request fields.
	 * @return string|null
	 */
	private function requested_language( array $params ) {
		$language = array_key_exists( 'language', $params ) ? $params['language'] : null;
		if ( null !== $language && is_string( $language ) && '' !== trim( $language ) ) return $language;
		$place = isset( $params['place'] ) && is_array( $params['place'] ) ? $params['place'] : array();
		$in_place = $place['language'] ?? null;
		return is_string( $in_place ) && '' !== trim( $in_place ) ? $in_place : null;
	}

	/**
	 * Query, body and JSON fields, keeping the difference between absent and null.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	private function params( $request ) {
		return IARF_LMS_Request_Params::from_request( $request );
	}
}
