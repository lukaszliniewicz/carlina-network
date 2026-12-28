<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- The established autoloader removes the class prefix when resolving service filenames.
/**
 * Checked discovery and creation of a group's Library collection.
 *
 * @package IARFNetwork
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Keep unavailable discovery distinct from an empty collection list. */
final class IARF_Group_Library_Enrollment {
	/** This finite operation needs no persistent service instance. */
	private function __construct() {}

	/**
	 * Resolve existing membership before submitting one possible creation.
	 *
	 * @param int $group_id Exact group identity.
	 * @param int $actor_id Explicit principal captured by the settings caller.
	 * @return int|WP_Error Existing/created collection or an incomplete outcome.
	 */
	public static function ensure( int $group_id, int $actor_id ): int|WP_Error {
		$submitted = false;
		try {
			if ( $group_id <= 0 || ! self::current( $actor_id ) || ! function_exists( 'groups_get_group' ) ) {
				return self::failure();
			}
			$request = new WP_REST_Request( 'GET', '/free-library/v1/collections' );
			$request->set_param( 'bp_group_id', $group_id );
			$request->set_param( 'per_page', 100 );
			$response = rest_do_request( $request );
			if ( ! self::current( $actor_id ) || 200 !== $response->get_status() || $response->is_error() ) {
				return self::failure();
			}
			$rows = $response->get_data();
			if ( ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) > 100 ) {
				return self::failure();
			}
			$ids = array();
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					return self::failure();
				}
				$id = self::identity( $row['id'] ?? null );
				if ( false === $id || self::identity( $row['bp_group_id'] ?? null ) !== $group_id || isset( $ids[ $id ] ) ) {
					return self::failure();
				}
				$ids[ $id ] = true;
			}
			if ( array() !== $ids ) {
				return array_key_first( $ids );
			}

			$group = get_object_vars( groups_get_group( array( 'group_id' => $group_id ) ) );
			if ( ! self::current( $actor_id ) || self::identity( $group['id'] ?? null ) !== $group_id || ! is_string( $group['name'] ?? null ) ) {
				return self::failure();
			}
			$name = sanitize_text_field( $group['name'] );
			if ( '' === trim( $name ) || ! self::current( $actor_id ) ) {
				return self::failure();
			}
			$request = new WP_REST_Request( 'POST', '/free-library/v1/collections' );
			foreach (
				array(
					'title'        => $name . ' Library',
					'description'  => sprintf( 'Private resources for members of %s.', $name ),
					'bp_group_id'  => $group_id,
					'visibility'   => 'private',
					'display_mode' => 'items',
				) as $key => $value
			) {
				$request->set_param( $key, $value );
			}
			$submitted = true;
			$response  = rest_do_request( $request );
			if ( ! self::current( $actor_id ) ) {
				return self::failure( true );
			}
			$data = $response->get_data();
			if ( 201 === $response->get_status() && ! $response->is_error() && is_array( $data ) && is_int( $data['id'] ?? null ) && $data['id'] > 0 && self::identity( $data['bp_group_id'] ?? null ) === $group_id && ! array_key_exists( 'code', $data ) && ! array_key_exists( 'transaction_outcome', $data ) ) {
				return $data['id'];
			}
			if ( 500 === $response->get_status() && is_array( $data ) && in_array( $data['code'] ?? null, array( 'collection_creation_committed_cache_failed', 'collection_creation_committed_read_failed' ), true ) && is_array( $data['data'] ?? null ) ) {
				$receipt = $data['data'];
				$keys    = array_keys( $receipt );
				sort( $keys );
				if ( array( 'creation_committed', 'id', 'status' ) === $keys && 500 === $receipt['status'] && true === $receipt['creation_committed'] && is_int( $receipt['id'] ) && $receipt['id'] > 0 ) {
					return new WP_Error(
						$data['code'],
						__( 'The Library collection was created, but its follow-up is incomplete. Refresh the group before another change.', 'iarf-network' ),
						$receipt
					);
				}
			}
			return self::failure( true );
		} catch ( Throwable $error ) {
			return self::failure( $submitted );
		}
	}

	/**
	 * Require the same authenticated principal after host callbacks.
	 *
	 * @param int $actor_id Captured principal.
	 * @return bool
	 * @phpstan-impure Host REST/provider callbacks may replace the current user.
	 */
	private static function current( int $actor_id ): bool {
		return $actor_id > 0 && get_current_user_id() === $actor_id;
	}

	/**
	 * Admit positive native IDs and canonical database integer strings.
	 *
	 * @param mixed $value Untrusted response identity.
	 * @return int|false
	 */
	private static function identity( mixed $value ): int|false {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : false;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[1-9][0-9]*$/D', $value ) ) {
			return false;
		}
		$max = (string) PHP_INT_MAX;
		return strlen( $value ) < strlen( $max ) || ( strlen( $value ) === strlen( $max ) && strcmp( $value, $max ) <= 0 ) ? (int) $value : false;
	}

	/**
	 * Report partial settings uncertainty without claiming a settings rollback.
	 *
	 * @param bool $submitted Whether creation may already have been submitted.
	 * @return WP_Error
	 */
	private static function failure( bool $submitted = false ): WP_Error {
		return new WP_Error(
			$submitted ? 'group_library_creation_unverified' : 'group_library_unavailable',
			$submitted
				? __( 'Group settings may have changed, but Library collection creation could not be confirmed. Refresh the group before trying again.', 'iarf-network' )
				: __( 'Group settings may have changed, but the Library collection could not be checked. Refresh the group before trying again.', 'iarf-network' ),
			array( 'status' => $submitted ? 500 : 503 )
		);
	}
}
