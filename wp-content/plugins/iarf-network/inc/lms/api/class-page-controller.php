<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../services/class-page-service.php';
require_once __DIR__ . '/class-lms-request-params.php';

/**
 * REST routes for course texts (namespace iarf-lms/v1).
 *
 * Writes and the working list are manager routes (the course edit permission);
 * the single-text read is public and decided by the course read's rule.
 */
final class IARF_LMS_Page_Controller {
	/** @var IARF_LMS_Page_Service */
	private $service;

	/**
	 * @param IARF_LMS_Page_Service|null $service Page service.
	 */
	public function __construct( $service = null ) {
		$this->service = $service instanceof IARF_LMS_Page_Service ? $service : new IARF_LMS_Page_Service();
	}

	/** Shared write arguments. @return array */
	public static function write_args() {
		return array(
			'expected_revision'   => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'content_revision from the latest course, syllabus or text read. Missing: 428; stale: 409 course_revision_conflict.' ),
			'dry_run'             => array( 'type' => 'boolean', 'default' => false, 'description' => 'Run every check (revision and body hash included) and return the result without writing. Never refused for a publication in progress.' ),
			'supersede_candidate' => array( 'type' => 'boolean', 'default' => false, 'description' => 'Save even though a publication is in progress; the save cancels that publication. Without it such a save answers 409 publication_candidate_active with since.' ),
		);
	}

	/** @return array */
	public static function create_args() {
		return array_merge(
			array(
				'title' => array( 'type' => 'string', 'description' => 'Plain-text title, 1 to 200 characters.' ),
				'body'  => array( 'type' => 'string', 'description' => 'HTML in the text vocabulary (GET /courses/{id}/pages/schema). Normalised before storage. In text and in addresses, write `&amp;` for & and `&lt;` for <.' ),
			),
			self::write_args()
		);
	}

	/** @return array */
	public static function update_args() {
		return array_merge(
			array(
				'title'              => array( 'type' => 'string', 'description' => 'Plain-text title, 1 to 200 characters. Omit to keep.' ),
				'body'               => array( 'type' => array( 'string', 'null' ), 'description' => 'HTML in the text vocabulary. Omit to keep. Requires expected_body_hash. In text and in addresses, write `&amp;` for & and `&lt;` for <.' ),
				'syllabus_id'        => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Move the text to the end of another unit (rescues a detached text).' ),
				'expected_body_hash' => array( 'type' => array( 'string', 'null' ), 'description' => 'body_hash from the latest read; null when the text has no body yet. Required whenever body is sent; a mismatch answers 409 page_changed.' ),
			),
			self::write_args()
		);
	}

	/** @return array */
	public static function delete_args() {
		return self::write_args();
	}

	/** @return array */
	public static function order_args() {
		return array_merge(
			array(
				'page_ids' => array(
					'type'        => 'array',
					'items'       => array( 'type' => 'integer', 'minimum' => 1 ),
					'description' => 'Every text ID of the unit, in the new order.',
				),
			),
			self::write_args()
		);
	}

	/** @return array */
	public static function read_args() {
		return array(
			'lang'     => array( 'type' => 'string', 'maxLength' => 35, 'description' => 'Requested language, as on the course read; P2 serves the course source language and reports fallback.' ),
			'language' => array( 'type' => 'string', 'maxLength' => 35, 'description' => 'Alias of lang (lang wins when both are sent).' ),
			'view'     => array( 'type' => 'string', 'description' => 'working_draft: the authorised draft preview, decided exactly as on the course read.' ),
		);
	}

	/** @return array */
	public static function list_args() {
		return array(
			'syllabus_id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Only the texts of one unit.' ),
		);
	}

	/**
	 * GET /courses/{id}/pages
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_pages( $request ) {
		return $this->respond( $this->service->list_pages( (int) $request['id'], (int) $request->get_param( 'syllabus_id' ) ) );
	}

	/**
	 * GET /courses/{id}/pages/schema
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_schema( $request ) {
		unset( $request );
		return $this->respond( $this->service->schema_document() );
	}

	/**
	 * POST /courses/{id}/syllabus/{syllabus_id}/pages
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_page( $request ) {
		$params = $this->params( $request );
		$result = $this->service->create_page( (int) $request['id'], (int) $request['syllabus_id'], $params, get_current_user_id() );
		return $this->respond( $result, empty( $params['dry_run'] ) ? 201 : 200 );
	}

	/**
	 * GET /courses/{id}/pages/{page_id}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_page( $request ) {
		return $this->respond(
			$this->service->get_page(
				(int) $request['id'],
				(int) $request['page_id'],
				get_current_user_id(),
				(string) ( $request->get_param( 'lang' ) ?? $request->get_param( 'language' ) ?? '' ),
				(string) $request->get_param( 'view' )
			)
		);
	}

	/**
	 * PUT /courses/{id}/pages/{page_id}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_page( $request ) {
		return $this->respond( $this->service->save_page( (int) $request['id'], (int) $request['page_id'], $this->params( $request ), get_current_user_id() ) );
	}

	/**
	 * DELETE /courses/{id}/pages/{page_id}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_page( $request ) {
		return $this->respond( $this->service->delete_page( (int) $request['id'], (int) $request['page_id'], $this->params( $request ), get_current_user_id() ) );
	}

	/**
	 * POST /courses/{id}/syllabus/{syllabus_id}/pages/order
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reorder_pages( $request ) {
		return $this->respond( $this->service->reorder_pages( (int) $request['id'], (int) $request['syllabus_id'], $this->params( $request ), get_current_user_id() ) );
	}

	/**
	 * Request fields, keeping the difference between an absent key and null.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	private function params( $request ) {
		return IARF_LMS_Request_Params::from_request( $request, array( 'id', 'page_id' ), array( 'dry_run', 'supersede_candidate' ) );
	}

	/**
	 * @param mixed $result Service result.
	 * @param int   $status Success status.
	 * @return WP_REST_Response|WP_Error
	 */
	private function respond( $result, $status = 200 ) {
		if ( is_wp_error( $result ) ) return $result;
		$response = rest_ensure_response( $result );
		if ( 200 !== $status ) $response->set_status( $status );
		return $response;
	}
}
