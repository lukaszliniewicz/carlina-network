<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-visibility.php';

/**
 * Validates and writes one member's profile field visibility levels.
 */
final class IARF_Profile_Visibility_Writer {
	private const LOCK_WAIT_SECONDS = 5;

	/**
	 * Check the submitted levels before anything is written.
	 *
	 * @param array<string, array{field:array, field_id:int, input:mixed}> $mapped Resolved visibility input.
	 * @return array<string, array{field_id:int, level:string}>|WP_Error
	 */
	public function prepare( int $owner_id, array $mapped ): array|WP_Error {
		$roles = [];
		foreach ( $mapped as $entry ) {
			$semantic_role = $entry['field']['semantic_role'] ?? null;
			$roles[ $entry['field_id'] ] = is_string( $semantic_role ) ? $semantic_role : null;
		}
		$metadata = IARF_Profile_Visibility::metadata( $roles, $owner_id, $owner_id );
		if ( null === $metadata ) {
			return $this->unavailable();
		}

		$errors = [];
		$levels = [];
		foreach ( $mapped as $field_key => $entry ) {
			$state = $metadata[ $entry['field_id'] ] ?? null;
			// The profile no longer shows an archived field, so its member could not see what they reopen.
			if ( true !== ( $state['can_change'] ?? null ) || false !== ( $entry['field']['policy']['archived'] ?? null ) ) {
				$errors[ $field_key ] = IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
			} elseif ( ! is_string( $entry['input'] ) || ! in_array( $entry['input'], $state['choices'], true ) ) {
				$errors[ $field_key ] = IARF_Profile_Value_Errors::VISIBILITY_INVALID;
			} else {
				$levels[ $field_key ] = [ 'field_id' => $entry['field_id'], 'level' => $entry['input'] ];
			}
		}
		if ( [] !== $errors ) {
			return new WP_Error(
				'profile_values_invalid',
				__( 'One or more profile values are invalid.', 'iarf-network' ),
				IARF_Profile_Value_Errors::data( $errors )
			);
		}
		return $levels;
	}

	/**
	 * Store the levels around the values: looser ones only once every value is
	 * stored, all others first. A failure at any point then leaves nothing more
	 * open than the member asked for.
	 *
	 * A member's levels share one row that BuddyPress reads and writes whole, so
	 * two saves at once would undo each other. The lock keeps them apart.
	 *
	 * @param array<string, array{field_id:int, level:string}> $levels From prepare().
	 * @param array<string, mixed> $result The report, to which this adds `visibility`.
	 * @param callable(): (bool|WP_Error) $write_values
	 * @return bool|WP_Error False when something in the report was not stored.
	 */
	public function store_around( int $owner_id, array $levels, array &$result, callable $write_values ): bool|WP_Error {
		if ( ! $this->lock( $owner_id ) ) {
			return $this->unavailable();
		}
		try {
			$this->forget( $owner_id );
			$first = [];
			$last = [];
			foreach ( $levels as $field_key => $entry ) {
				$current = IARF_Profile_Visibility::strictness( IARF_Profile_Visibility::level( $owner_id, $entry['field_id'] ) );
				if ( null === $current ) {
					return $this->unavailable();
				}
				if ( IARF_Profile_Visibility::strictness( $entry['level'] ) < $current ) $last[ $field_key ] = $entry;
				else $first[ $field_key ] = $entry;
			}
			$result['visibility'] = [ 'persisted' => [], 'failed' => [], 'pending' => array_keys( $first + $last ) ];
			if ( ! $this->store( $owner_id, $first, $result ) ) {
				return false;
			}
			$stored = $write_values();
			return true === $stored ? $this->store( $owner_id, $last, $result ) : $stored;
		} finally {
			$this->unlock( $owner_id );
		}
	}

	/**
	 * @param array<string, array{field_id:int, level:string}> $levels
	 * @param array<string, mixed> $result
	 */
	private function store( int $owner_id, array $levels, array &$result ): bool {
		foreach ( $levels as $field_key => $entry ) {
			array_shift( $result['visibility']['pending'] );
			if ( ! $this->write( $owner_id, $entry['field_id'], $entry['level'] ) ) {
				$result['visibility']['failed'][] = $field_key;
				$result = [ 'success' => false, 'status' => 'partial_failure', 'recoverable' => true ] + $result;
				return false;
			}
			$result['visibility']['persisted'][] = $field_key;
		}
		return true;
	}

	/**
	 * Write one level. BuddyPress's setter answers false for "unchanged" as well
	 * as for "failed", so what is stored afterwards decides. It also starts from
	 * the cached list, hence the clearing before it and not only after.
	 */
	private function write( int $owner_id, int $field_id, string $level ): bool {
		try {
			$this->forget( $owner_id );
			xprofile_set_field_visibility_level( $field_id, $owner_id, $level );
			$this->forget( $owner_id );
			return ( IARF_Profile_Visibility::stored_levels( $owner_id )[ $field_id ] ?? null ) === $level;
		} catch ( Throwable $error ) {
			return false;
		}
	}

	private function forget( int $owner_id ): void {
		wp_cache_delete( $owner_id, 'user_meta' );
	}

	private function lock( int $owner_id ): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $this->lock_name( $owner_id ), self::LOCK_WAIT_SECONDS ) );
	}

	private function unlock( int $owner_id ): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->lock_name( $owner_id ) ) );
	}

	/** Lock names are shared by the whole database server, so this one names the installation too. */
	private function lock_name( int $owner_id ): string {
		global $wpdb;
		return 'profile_visibility_' . substr( hash( 'sha256', implode( '|', [ constant( 'DB_NAME' ), $wpdb->prefix, $owner_id ] ) ), 0, 40 );
	}

	private function unavailable(): WP_Error {
		return new WP_Error( 'profile_values_unavailable', __( 'Profile values are unavailable. Please try again.', 'iarf-network' ), [ 'status' => 503 ] );
	}
}
