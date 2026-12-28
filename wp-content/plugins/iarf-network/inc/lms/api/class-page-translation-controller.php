<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../services/class-page-translation-service.php';
require_once __DIR__ . '/class-lms-request-params.php';

/**
 * REST routes for translations of course texts (namespace iarf-lms/v1).
 *
 * The permission callback decides course managers and translators assigned to
 * the language in the path; the service decides the source-language refusal,
 * the revision and body-hash guards and the publication-candidate guard.
 */
final class IARF_LMS_Page_Translation_Controller {
	/** @var IARF_LMS_Page_Translation_Service */
	private $service;

	/**
	 * @param IARF_LMS_Page_Translation_Service|null $service Translation service.
	 */
	public function __construct( $service = null ) {
		$this->service = $service instanceof IARF_LMS_Page_Translation_Service ? $service : new IARF_LMS_Page_Translation_Service();
	}

	/** Shared write arguments. @return array */
	public static function write_args() {
		return array(
			'expected_revision'   => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'content_revision from the latest course, text or translation read. Missing: 428; stale: 409 course_revision_conflict.' ),
			'dry_run'             => array( 'type' => 'boolean', 'default' => false, 'description' => 'Run every check (revision and body hash included) and return the result without writing.' ),
			'supersede_candidate' => array( 'type' => 'boolean', 'default' => false, 'description' => 'Save even though a publication is in progress; the save cancels that publication. Without it such a save answers 409 publication_candidate_active with since.' ),
		);
	}

	/** @return array */
	public static function update_args() {
		return array_merge(
			array(
				'title'              => array( 'type' => 'string', 'description' => 'Plain-text title, 1 to 200 characters. Omit to keep. Required when the translation is created.' ),
				'body'               => array( 'type' => array( 'string', 'null' ), 'description' => 'HTML in the text vocabulary (GET /courses/{id}/pages/schema). Normalised before storage with the target language for the word count; heading ids are taken from the source by position. Omit to keep.' ),
				'source_body_hash'   => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'The source page body_hash the translation was working from; required on create and whenever body is sent. A mismatch with the current source makes the row stale, which is reported, never refused.' ),
				'expected_body_hash' => array( 'type' => array( 'string', 'null' ), 'description' => 'body_hash of the existing translation; null when it has no body yet (a title-only row counts as no body). A mismatch answers 409 page_translation_changed.' ),
			),
			self::write_args()
		);
	}

	/** @return array */
	public static function delete_args() {
		return self::write_args();
	}

	/** @return array */
	public static function status_args() {
		return array_merge(
			array(
				'status' => array(
					'type'        => 'string',
					'enum'        => array( 'draft', 'in_review', 'ready' ),
					'description' => 'draft: invisible to learners, the working state (approvers always; a submitter only withdraws a text that is in_review). in_review: sent for review, still invisible to learners (needs submit rights for this language). ready: published with the next course publication, stale or not (needs approve rights for this language, otherwise 403 page_translation_approval_required; changing a ready text at all needs approve rights). A body is required for ready: an empty translation answers 422 page_translation_empty.',
				),
			),
			self::write_args()
		);
	}

	/**
	 * GET /courses/{id}/pages/{page_id}/translations
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_translations( $request ) {
		$course_id = (int) $request['id'];
		$readable  = $this->service->readable_translation_languages( $course_id, get_current_user_id() );
		return $this->respond( $this->service->list_translations( $course_id, (int) $request['page_id'], $readable, get_current_user_id() ) );
	}

	/**
	 * GET /courses/{id}/pages/{page_id}/translations/{language}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_translation( $request ) {
		return $this->respond(
			$this->service->get_translation(
				(int) $request['id'],
				(int) $request['page_id'],
				(string) $request['language'],
				get_current_user_id()
			)
		);
	}

	/**
	 * PUT /courses/{id}/pages/{page_id}/translations/{language}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_translation( $request ) {
		return $this->respond(
			$this->service->save_translation(
				(int) $request['id'],
				(int) $request['page_id'],
				(string) $request['language'],
				$this->params( $request ),
				get_current_user_id()
			)
		);
	}

	/**
	 * POST /courses/{id}/pages/{page_id}/translations/{language}/status
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function set_status( $request ) {
		$status = $request->get_param( 'status' );
		return $this->respond(
			$this->service->set_status(
				(int) $request['id'],
				(int) $request['page_id'],
				(string) $request['language'],
				is_string( $status ) ? $status : '',
				$this->params( $request ),
				get_current_user_id()
			)
		);
	}

	/**
	 * DELETE /courses/{id}/pages/{page_id}/translations/{language}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_translation( $request ) {
		return $this->respond(
			$this->service->delete_translation(
				(int) $request['id'],
				(int) $request['page_id'],
				(string) $request['language'],
				$this->params( $request ),
				get_current_user_id()
			)
		);
	}

	/**
	 * Request fields, keeping the difference between an absent key and null.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	private function params( $request ) {
		return IARF_LMS_Request_Params::from_request( $request, array( 'id', 'page_id', 'language' ), array( 'dry_run', 'supersede_candidate' ) );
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
