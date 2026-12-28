<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The fields of an LMS request, read the same way by the page, structure and figure controllers.
 *
 * WordPress keeps the query, body and JSON fields apart. A later source wins over an earlier one,
 * as it always has. Route segments are dropped after merging, so a field of the same name cannot
 * stand in for them.
 */
final class IARF_LMS_Request_Params {

	/**
	 * @param object            $request REST request.
	 * @param array<int,string> $route_keys Route segments to drop from the fields.
	 * @param array<int,string> $boolean_keys Fields read as booleans, false when absent.
	 * @return array<string,mixed>
	 */
	public static function from_request( $request, array $route_keys = array(), array $boolean_keys = array() ): array {
		$params = array();
		foreach ( array( (array) $request->get_query_params(), (array) $request->get_body_params(), (array) $request->get_json_params() ) as $source ) {
			foreach ( $source as $key => $value ) {
				$params[ (string) $key ] = $value;
			}
		}
		foreach ( $route_keys as $key ) {
			unset( $params[ $key ] );
		}
		foreach ( $boolean_keys as $flag ) {
			$value           = $params[ $flag ] ?? false;
			$params[ $flag ] = function_exists( 'rest_sanitize_boolean' ) ? rest_sanitize_boolean( $value ) : filter_var( $value, FILTER_VALIDATE_BOOLEAN );
		}
		return $params;
	}
}
