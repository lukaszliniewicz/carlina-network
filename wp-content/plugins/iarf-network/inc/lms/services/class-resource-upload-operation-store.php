<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Persist private upload-operation journals outside the autoloaded options set. */
final class IARF_LMS_Resource_Upload_Operation_Store {
	const OPTION_PREFIX = 'iarf_lms_resource_upload_';
	const LOCK_PREFIX = 'iarf_ru_';

	/**
	 * Read one private operation journal.
	 *
	 * @param string $operation_id SHA-256 operation identity.
	 * @return array|null|WP_Error
	 */
	public function get( $operation_id ) {
		try {
			if ( ! function_exists( 'get_option' ) ) return $this->unavailable();
			global $wpdb;
			if ( is_object( $wpdb ) && property_exists( $wpdb, 'last_error' ) ) $wpdb->last_error = '';
			$value = get_option( $this->option_name( $operation_id ), null );
			if ( is_object( $wpdb ) && ! empty( $wpdb->last_error ) ) return $this->unavailable();
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
		if ( null === $value || false === $value ) return null;
		if ( ! is_array( $value ) ) return new WP_Error( 'resource_upload_journal_corrupt', 'The private upload journal is invalid.', [ 'status' => 503 ] );
		return $value;
	}

	/** Save one private operation journal with autoload disabled. */
	public function set( $operation_id, array $value ) {
		try {
			if ( ! function_exists( 'get_option' ) || ! function_exists( 'add_option' ) || ! function_exists( 'update_option' ) ) return $this->unavailable();
			global $wpdb;
			if ( is_object( $wpdb ) && property_exists( $wpdb, 'last_error' ) ) $wpdb->last_error = '';
			$name = $this->option_name( $operation_id );
			if ( ! add_option( $name, $value, '', false ) ) {
				if ( is_object( $wpdb ) && ! empty( $wpdb->last_error ) ) return $this->unavailable();
				if ( is_object( $wpdb ) && property_exists( $wpdb, 'last_error' ) ) $wpdb->last_error = '';
				$updated = update_option( $name, $value, false );
				if ( is_object( $wpdb ) && ! empty( $wpdb->last_error ) ) return $this->unavailable();
				if ( false === $updated && $value !== get_option( $name, null ) ) return $this->unavailable();
			}
			return true;
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
	}

	/** Acquire a non-blocking, per-operation database advisory lock. */
	public function acquire( $operation_id ) {
		try {
			global $wpdb;
			if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) return $this->unavailable();
			$wpdb->last_error = '';
			$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $this->lock_name( $operation_id ) ) );
			if ( ! empty( $wpdb->last_error ) || null === $locked ) return $this->unavailable();
			return 1 === (int) $locked;
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
	}

	/** Release the lock on the same request connection that acquired it. */
	public function release( $operation_id ) {
		try {
			global $wpdb;
			if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) return $this->unavailable();
			$wpdb->last_error = '';
			$released = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->lock_name( $operation_id ) ) );
			if ( ! empty( $wpdb->last_error ) || 1 !== (int) $released ) return $this->unavailable();
			return true;
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
	}

	private function option_name( $operation_id ) {
		return self::OPTION_PREFIX . (string) $operation_id;
	}

	private function lock_name( $operation_id ) {
		return self::LOCK_PREFIX . substr( (string) $operation_id, 0, 48 );
	}

	private function unavailable() {
		return new WP_Error( 'resource_upload_journal_unavailable', 'The private upload journal is unavailable.', [ 'status' => 503 ] );
	}
}
