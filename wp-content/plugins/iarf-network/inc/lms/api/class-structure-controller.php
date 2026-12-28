<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../services/class-section-service.php';
require_once __DIR__ . '/class-lms-request-params.php';

/**
 * REST routes for course sections and their heading translations
 * (namespace iarf-lms/v1).
 *
 * The structure save is a manager route; the heading-translation read and save
 * decide course managers and translators assigned to the language in the path,
 * exactly as the text translations do. The service decides the source-language
 * refusal, the revision guard and the publication-candidate guard.
 */
final class IARF_LMS_Structure_Controller {
	/** @var IARF_LMS_Section_Service */
	private $service;

	/**
	 * @param IARF_LMS_Section_Service|null $service Section service.
	 */
	public function __construct( $service = null ) {
		$this->service = $service instanceof IARF_LMS_Section_Service ? $service : new IARF_LMS_Section_Service();
	}

	/** Shared write arguments. @return array */
	public static function write_args() {
		return array(
			'expected_revision'   => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'content_revision from the latest course, syllabus or structure read. Missing: 428; stale: 409 course_revision_conflict.' ),
			'dry_run'             => array( 'type' => 'boolean', 'default' => false, 'description' => 'Run every check and return the structure it would produce without writing. Never refused for a publication in progress.' ),
			'supersede_candidate' => array( 'type' => 'boolean', 'default' => false, 'description' => 'Save even though a publication is in progress; the save cancels that publication. Without it such a save answers 409 publication_candidate_active with since.' ),
		);
	}

	/** @return array */
	public static function structure_args() {
		return array_merge(
			array(
				'sections'   => array(
					'type'        => 'array',
					'description' => 'The complete section list. An entry with id updates that section; without one it creates a section. A section of the course left out is deleted with its heading translations; [] removes every section. Titles and descriptions are plain text.',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'id'          => array( 'type' => 'integer', 'minimum' => 1 ),
							'title'       => array( 'type' => 'string' ),
							'description' => array( 'type' => 'string' ),
							'unit_ids'    => array( 'type' => 'array', 'items' => array( 'type' => 'integer', 'minimum' => 1 ) ),
						),
					),
				),
				'no_meeting' => array(
					'type'        => 'array',
					'items'       => array( 'type' => 'integer', 'minimum' => 1 ),
					'description' => 'Replaces the whole "no live meeting" list. Omit to keep it. The mark counts only while the unit has no date, slot or Zoom meeting; the server stores the mark and never removes the unit.',
				),
				'expected_structure_revision' => array(
					'type'        => 'string',
					'pattern'     => '^[a-f0-9]{64}$',
					'description' => 'Optional structure token from the structure read the save was built on. When sent and stale, the save is refused 409 structure_revision_conflict instead of overwriting sections changed elsewhere. Omit to keep the content-revision fence only.',
				),
				'available_at' => array(
					'type'        => 'array',
					'description' => 'Replaces the whole unit release-date list. Omit to keep the stored dates. Each entry names one top-level unit of this course with at as an ISO-8601 UTC instant, or null for no release date; units left out have none. Times are stored in UTC.',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'syllabus_id' => array( 'type' => 'integer', 'minimum' => 1 ),
							'at'          => array( 'type' => array( 'string', 'null' ) ),
						),
					),
				),
			),
			self::write_args()
		);
	}

	/** @return array */
	public static function translation_args() {
		return array_merge(
			array(
				'sections' => array(
					'type'        => 'array',
					'description' => 'Only the listed sections change. title null deletes that heading translation; a new one is draft unless status says otherwise.',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'id'          => array( 'type' => 'integer', 'minimum' => 1 ),
							'title'       => array( 'type' => array( 'string', 'null' ) ),
							'description' => array( 'type' => 'string' ),
							'status'      => array( 'type' => 'string', 'enum' => array( 'draft', 'ready' ) ),
						),
					),
				),
			),
			self::write_args()
		);
	}

	/**
	 * GET /courses/{id}/structure
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_structure( $request ) {
		return $this->respond( $this->service->read_structure( (int) $request['id'] ) );
	}

	/**
	 * GET /courses/{id}/structure/translations?language=xx
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_translations( $request ) {
		$course_id = (int) $request['id'];
		$readable  = ( new IARF_LMS_Page_Translation_Service() )->readable_translation_languages( $course_id, get_current_user_id() );
		$listed = $this->service->list_translations( $course_id, (string) ( $request->get_param( 'language' ) ?? '' ), $readable, get_current_user_id() );
		if ( is_wp_error( $listed ) ) return $this->respond( $listed );
		// The texts' statuses ride along: one read for the outline, not one per text.
		$page_ids        = array_map( 'absint', explode( ',', (string) ( $request->get_param( 'page_ids' ) ?? '' ) ) );
		$listed['texts'] = ( new IARF_LMS_Page_Translation_Service() )->list_text_statuses( $course_id, (string) ( $request->get_param( 'language' ) ?? '' ), $page_ids, $readable, get_current_user_id() );
		return $this->respond( $listed );
	}

	/**
	 * PUT /courses/{id}/structure
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_structure( $request ) {
		return $this->respond( $this->service->save_structure( (int) $request['id'], $this->params( $request ), get_current_user_id() ) );
	}

	/**
	 * PUT /courses/{id}/structure/translations/{language}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_translations( $request ) {
		$course_id = (int) $request['id'];
		$allowed   = ( new IARF_LMS_Page_Translation_Service() )->allowed_translation_languages( $course_id, get_current_user_id() );
		return $this->respond(
			$this->service->save_translations(
				$course_id,
				(string) $request['language'],
				$this->params( $request ),
				get_current_user_id(),
				$allowed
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
		return IARF_LMS_Request_Params::from_request( $request, array( 'id', 'language' ), array( 'dry_run', 'supersede_candidate' ) );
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
