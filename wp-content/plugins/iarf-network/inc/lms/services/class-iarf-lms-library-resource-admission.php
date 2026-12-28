<?php
/**
 * Bounded admission bridge for current Library resource access.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Narrow Network boundary for current Library resource admission. */
final class IARF_LMS_Library_Resource_Admission {
	/**
	 * Ask the canonical Library authority whether an item can be linked now.
	 *
	 * @param mixed $item_id Positive Library item identifier.
	 * @param array $version_ids Exact requested version pins.
	 * @return array<string,mixed>|WP_Error Canonical descriptor or a closed admission failure.
	 */
	public static function describe( $item_id, array $version_ids = array() ) {
		if ( ! is_int( $item_id ) || $item_id < 1 ) {
			return self::error( 'library_resource_admission_invalid_item_id', 'A positive Library item ID is required for resource admission.', 400 );
		}

		$service = 'Free_Library_Document_Resource_Service';
		if ( ! class_exists( $service ) || ! is_callable( array( $service, 'describe_linkable_resource' ) ) ) {
			return self::error( 'library_resource_admission_unavailable', 'The Library resource admission authority is unavailable.', 503 );
		}

		try {
			$result = call_user_func( array( $service, 'describe_linkable_resource' ), $item_id, $version_ids );
		} catch ( Throwable $error ) {
			return self::error( 'library_resource_admission_unavailable', 'The Library resource admission authority could not check this item.', 503 );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! is_array( $result ) || ! array_key_exists( 'item_id', $result ) || $item_id !== $result['item_id']
			|| ! in_array( $result['content_access'] ?? null, array( 'public', 'members_only' ), true ) ) {
			return self::error( 'library_resource_admission_invalid', 'The Library resource admission authority returned invalid metadata.', 502 );
		}

		$versions = $result['versions'] ?? null;
		if ( ! is_array( $versions ) || array() === $versions || array_keys( $versions ) !== range( 0, count( $versions ) - 1 ) ) {
			return self::error( 'library_resource_admission_invalid', 'The Library resource admission authority returned invalid versions.', 502 );
		}
		foreach ( $versions as $version ) {
			if ( ! is_array( $version ) || ! isset( $version['id'] ) || ! is_int( $version['id'] ) || $version['id'] < 1 ) {
				return self::error( 'library_resource_admission_invalid', 'The Library resource admission authority returned invalid versions.', 502 );
			}
		}

		return $result;
	}

	/**
	 * Create a safe failure without provider or storage details.
	 *
	 * @param string $code    Stable failure code.
	 * @param string $message Safe diagnostic.
	 * @param int    $status  HTTP status.
	 * @return WP_Error Admission failure.
	 */
	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
