<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Read URL route segments for learning-operations controllers.
 *
 * WordPress merges URL, query, form and JSON parameters into one bag, and a
 * body parameter wins over the URL segment of the same name. A client that
 * sends a whole record back (its `id` included) would otherwise address a
 * different course than the route names. Route segments are therefore read
 * only from `get_url_params()`, modelled on the worship series revision
 * route helper. Genuine body and query fields keep their usual reads.
 */
trait IARF_LMS_Route_Params {

	/**
	 * Read one URL segment from the request.
	 *
	 * @param mixed  $request Request.
	 * @param string $name Segment name.
	 * @return mixed Raw segment value, or null when the segment is absent.
	 */
	private function lms_route_segment_value( $request, $name ) {
		$params = is_object( $request ) && method_exists( $request, 'get_url_params' ) ? (array) $request->get_url_params() : array();
		return $params[ $name ] ?? null;
	}

	/**
	 * Build the error for a missing or invalid URL segment.
	 *
	 * @param string $name Segment name.
	 * @return WP_Error
	 */
	private function lms_route_segment_error( $name ) {
		return new WP_Error(
			'lms_route_segment_invalid',
			'The requested item was not found in this address.',
			array(
				'status' => 400,
				'field'  => $name,
			)
		);
	}

	/**
	 * Read a positive-integer URL segment such as a course or attempt id.
	 *
	 * @param mixed  $request Request.
	 * @param string $name Segment name.
	 * @return int|WP_Error
	 */
	private function lms_route_id( $request, $name ) {
		$value = $this->lms_route_segment_value( $request, $name );
		if ( is_int( $value ) && $value > 0 ) return $value;
		if ( is_string( $value ) && ctype_digit( $value ) && (int) $value > 0 ) return (int) $value;
		return $this->lms_route_segment_error( $name );
	}

	/**
	 * Read an optional positive-integer URL segment.
	 *
	 * Returns null when the route carries no such segment (the caller then
	 * falls back to a genuine body field), an error when the segment is
	 * present but not a positive integer, and the id otherwise.
	 *
	 * @param mixed  $request Request.
	 * @param string $name Segment name.
	 * @return int|null|WP_Error
	 */
	private function lms_route_id_optional( $request, $name ) {
		if ( null === $this->lms_route_segment_value( $request, $name ) ) return null;
		return $this->lms_route_id( $request, $name );
	}

	/**
	 * Read a non-empty string URL segment such as an item uuid or public code.
	 *
	 * @param mixed  $request Request.
	 * @param string $name Segment name.
	 * @return string|WP_Error
	 */
	private function lms_route_segment( $request, $name ) {
		$value = $this->lms_route_segment_value( $request, $name );
		if ( is_string( $value ) && '' !== trim( $value ) ) return $value;
		return $this->lms_route_segment_error( $name );
	}
}
