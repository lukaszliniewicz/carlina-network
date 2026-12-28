<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Narrow Network authority for resolving a WordPress user to a Library author.
 *
 * This contract deliberately does not expose LMS records or grant course
 * access. It only answers whether an explicit actor may request the existing
 * Library identity operation for a new or existing course.
 */
final class IARF_LMS_Library_Author_Identity_Gateway {
	public const CONTRACT_VERSION = 1;

	public static function contract_version() {
		return self::CONTRACT_VERSION;
	}

	/**
	 * The identity gateway is usable only when the mutable LMS authority and the
	 * two policy entry points it relies on are present and healthy.
	 *
	 * @return array{contract_version:int,ready:bool}
	 */
	public static function readiness() {
		try {
			if ( ! class_exists( 'IARF_LMS_Library_Authoring_Gateway' )
				|| ! is_callable( array( 'IARF_LMS_Library_Authoring_Gateway', 'contract_version' ) )
				|| ! is_callable( array( 'IARF_LMS_Library_Authoring_Gateway', 'readiness' ) )
				|| ! class_exists( 'IARF_LMS_Access_Policy' )
				|| ! is_callable( array( 'IARF_LMS_Access_Policy', 'can_manage_course_id' ) )
				|| ! function_exists( 'iarf_user_can_manage_lms_courses' ) ) {
				return self::readiness_result( false );
			}

			$authoring_version = call_user_func( array( 'IARF_LMS_Library_Authoring_Gateway', 'contract_version' ) );
			if ( ! is_int( $authoring_version ) || self::CONTRACT_VERSION !== $authoring_version ) {
				return self::readiness_result( false );
			}
			$authoring_readiness = call_user_func( array( 'IARF_LMS_Library_Authoring_Gateway', 'readiness' ) );
			if ( ! is_array( $authoring_readiness ) || true !== ( $authoring_readiness['ready'] ?? null ) ) {
				return self::readiness_result( false );
			}
			return self::readiness_result( true );
		} catch ( Throwable $error ) {
			return self::readiness_result( false );
		}
	}

	/**
	 * Authorize one explicit actor and course context.
	 *
	 * @param mixed $course_id Zero for a new course, otherwise an existing ID.
	 * @param mixed $actor_id WordPress user ID performing the operation.
	 * @return array{contract_version:int,decision:string,course_id:int,actor_id:int}
	 */
	public static function authorize( $course_id, $actor_id ) {
		$course_id = self::integer_value( $course_id );
		$actor_id  = self::integer_value( $actor_id );
		if ( null === $course_id || null === $actor_id ) {
			return self::result( 'unavailable', null === $course_id ? 0 : $course_id, null === $actor_id ? 0 : $actor_id );
		}
		if ( $course_id < 0 || $actor_id < 1 ) return self::result( 'deny', $course_id, $actor_id );

		if ( ! self::readiness()['ready'] ) return self::result( 'unavailable', $course_id, $actor_id );

		try {
			if ( ! function_exists( 'get_userdata' ) || ! get_userdata( $actor_id ) ) {
				return self::result( 'deny', $course_id, $actor_id );
			}
			$allowed = 0 === $course_id
				? iarf_user_can_manage_lms_courses( $actor_id )
				: IARF_LMS_Access_Policy::can_manage_course_id( $course_id, $actor_id );
			return self::result( $allowed ? 'allow' : 'deny', $course_id, $actor_id );
		} catch ( Throwable $error ) {
			return self::result( 'unavailable', $course_id, $actor_id );
		}
	}

	private static function readiness_result( $ready ) {
		return array(
			'contract_version' => self::CONTRACT_VERSION,
			'ready' => (bool) $ready,
		);
	}

	private static function result( $decision, $course_id, $actor_id ) {
		return array(
			'contract_version' => self::CONTRACT_VERSION,
			'decision' => $decision,
			'course_id' => (int) $course_id,
			'actor_id' => (int) $actor_id,
		);
	}

	private static function integer_value( $value ) {
		if ( is_int( $value ) ) return $value;
		if ( is_string( $value ) && preg_match( '/^-?[0-9]+$/D', trim( $value ) ) ) return (int) $value;
		return null;
	}
}
