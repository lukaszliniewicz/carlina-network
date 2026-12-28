<?php
/** Private Library source admission for explicit course copies. */
if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_LMS_Library_Private_Resource_Admission {
	/** Validate the create-only intent without coercing identifiers. */
	public static function validate_request( string $operation, array $fields ) {
		if ( ! array_key_exists( 'private_library_item_id', $fields ) ) return true;
		if ( 'create' !== $operation || ! is_int( $fields['private_library_item_id'] ) || $fields['private_library_item_id'] < 1
			|| ! is_int( $fields['library_version_id'] ?? null ) || $fields['library_version_id'] < 1
			|| 0 !== ( $fields['library_item_id'] ?? null ) || 'owned' !== ( $fields['library_sync_mode'] ?? null )
			|| ( array_key_exists( 'url', $fields ) && '' !== $fields['url'] )
			|| ( array_key_exists( 'document_options', $fields ) && array() !== $fields['document_options'] ) ) {
			return self::error( 'invalid_private_library_copy', 'A private Library copy requires create, an exact source version, owned mode, and Library item zero without a URL or document alternatives.', 400 );
		}
		return true;
	}

	/** Library alone admits independently owned private ready source documents. */
	public static function describe( $item_id, array $version_ids = array() ) {
		if ( ! is_int( $item_id ) || $item_id < 1 ) return self::error( 'invalid_private_library_item_id', 'A positive private Library item ID is required.', 400 );
		foreach ( $version_ids as $version_id ) {
			if ( ! is_int( $version_id ) || $version_id < 1 ) return self::error( 'invalid_library_version_id', 'An exact positive Library version ID is required.', 400 );
		}
		try {
			if ( ! self::available() ) return self::unavailable();
			$result = call_user_func( array( 'Free_Library_Course_Resource_Copy_Service', 'describe_source' ), $item_id, $version_ids );
		} catch ( Throwable $error ) {
			return self::unavailable();
		}
		if ( is_wp_error( $result ) ) return $result;
		if ( ! is_array( $result ) || $item_id !== ( $result['item_id'] ?? null ) || 'private' !== ( $result['content_access'] ?? null )
			|| ! is_array( $result['versions'] ?? null ) || ! $result['versions'] || array_values( $result['versions'] ) !== $result['versions'] ) return self::unavailable();
		$ids = array();
		foreach ( $result['versions'] as $version ) {
			if ( ! is_array( $version ) || ! is_int( $version['id'] ?? null ) || $version['id'] < 1 || isset( $ids[ $version['id'] ] ) ) return self::unavailable();
			$ids[ $version['id'] ] = true;
		}
		if ( $version_ids && ( count( $ids ) !== count( $version_ids ) || array_diff( $version_ids, array_keys( $ids ) ) ) ) return self::unavailable();
		return $result;
	}

	/** Borrow the caller's transaction; never fall back to a link or upload. */
	public static function stage_copy( int $course_id, int $resource_id, int $item_id, int $version_id ) {
		try {
			if ( ! self::available() ) return self::unavailable();
			$result = call_user_func( array( 'Free_Library_Course_Resource_Copy_Service', 'stage_copy' ), $course_id, $resource_id, $item_id, $version_id );
		} catch ( Throwable $error ) {
			return self::unavailable();
		}
		if ( is_wp_error( $result ) ) return $result;
		if ( ! is_array( $result ) || array( 'version_id' ) !== array_keys( $result ) || ! is_int( $result['version_id'] ) || $result['version_id'] < 1 || $version_id === $result['version_id'] ) return self::unavailable();
		return $result['version_id'];
	}

	private static function available(): bool {
		$service = 'Free_Library_Course_Resource_Copy_Service';
		if ( ! class_exists( $service ) ) return false;
		foreach ( array( 'describe_source' => 2, 'stage_copy' => 4 ) as $method => $arguments ) {
			if ( ! is_callable( array( $service, $method ) ) ) return false;
			$reflection = new ReflectionMethod( $service, $method );
			if ( ! $reflection->isPublic() || ! $reflection->isStatic() || $reflection->getNumberOfRequiredParameters() > $arguments || ( ! $reflection->isVariadic() && $reflection->getNumberOfParameters() < $arguments ) ) return false;
		}
		return true;
	}
	private static function unavailable(): WP_Error {
		return self::error( 'library_private_resource_unavailable', 'The Library private resource copy authority is unavailable or incompatible.', 503 );
	}
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
