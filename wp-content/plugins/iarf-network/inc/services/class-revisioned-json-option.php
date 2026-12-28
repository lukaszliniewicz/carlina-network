<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Compare-and-swap repository for non-secret, non-autoloaded settings. */
final class IARF_Revisioned_JSON_Option {
	public function read( string $name ): array|WP_Error {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! preg_match( '/\Aiarf_[a-z0-9_]{1,100}\z/D', $name ) || ! preg_match( '/\A[A-Za-z0-9_]+\z/D', $wpdb->options ?? '' ) ) { return $this->unavailable(); }
		return $this->quiet( $wpdb, function() use ( $wpdb, $name ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
			if ( ! empty( $wpdb->last_error ) || ( null !== $row && ( ! is_object( $row ) || ! is_string( $row->option_value ?? null ) ) ) ) { return $this->unavailable(); }
			$raw = null === $row ? null : $row->option_value;
			return [ 'raw' => $raw, 'revision' => hash( 'sha256', $name . '|' . ( null === $raw ? 'absent' : 'exists|' . $raw ) ) ];
		} );
	}

	public function write( string $name, string $expected_revision, array $value ): array|WP_Error {
		global $wpdb;
		$before = $this->read( $name );
		if ( is_wp_error( $before ) ) { return $before; }
		if ( ! hash_equals( $before['revision'], $expected_revision ) ) { return $this->conflict(); }
		$raw = wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $raw ) || strlen( $raw ) > 32768 ) { return $this->unavailable(); }
		if ( $raw === $before['raw'] ) { return $before; }
		$changed = $this->quiet( $wpdb, function() use ( $wpdb, $name, $raw, $before ) {
			$query = null === $before['raw']
				? $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')", $name, $raw )
				: $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value=%s,autoload='no' WHERE option_name=%s AND BINARY option_value=BINARY %s", $raw, $name, $before['raw'] );
			$result = $wpdb->query( $query );
			return false === $result || ! empty( $wpdb->last_error ) ? $this->unavailable() : $result;
		} );
		if ( is_wp_error( $changed ) ) { return $changed; }
		if ( 1 !== $changed ) { return $this->conflict(); }
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$after = $this->read( $name );
		return is_wp_error( $after ) || $after['raw'] !== $raw ? $this->unavailable() : $after;
	}

	private function quiet( object $database, callable $operation ): mixed {
		$suppressed = is_callable( [ $database, 'suppress_errors' ] );
		$previous = $suppressed ? $database->suppress_errors( true ) : null;
		try { return $operation(); }
		catch ( Throwable $error ) { return $this->unavailable(); }
		finally { if ( $suppressed ) { $database->suppress_errors( $previous ); } }
	}
	private function conflict(): WP_Error { return new WP_Error( 'registration_settings_conflict', 'Settings changed. Reload before saving.', [ 'status' => 409 ] ); }
	private function unavailable(): WP_Error { return new WP_Error( 'registration_settings_unavailable', 'Registration settings are unavailable.', [ 'status' => 503 ] ); }
}
