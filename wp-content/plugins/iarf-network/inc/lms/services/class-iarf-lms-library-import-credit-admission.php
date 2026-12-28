<?php
/**
 * Checked ordered author-credit admission for initial Library imports.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-contributor-classification-admission.php';

/** Retain consumed credits and transaction-local canonical profile inputs. */
final class IARF_LMS_Library_Import_Credit_Admission {
	/**
	 * Lock known consumed profiles before type/item locks in the owned transaction.
	 *
	 * @param array<string,mixed> $root Prepared root DTO.
	 * @param string              $authors_table Canonical author table.
	 * @param callable():WP_Error $unavailable Finite unavailable failure.
	 * @param callable():WP_Error $changed Finite changed failure.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function lock_prepared( array $root, string $authors_table, callable $unavailable, callable $changed ) {
		global $wpdb;

		$descriptors = array();
		$author_ids  = array();
		$visit       = static function ( $node, bool $is_root ) use ( &$visit, &$descriptors, &$author_ids ): bool {
			if ( ! is_array( $node ) || null === self::unsigned_integer( $node['id'] ?? null ) || (int) $node['id'] < 1 ) {
				return false;
			}
			$authors = array_key_exists( 'authors', $node ) ? $node['authors'] : array();
			if ( ! is_array( $authors ) ) {
				return false;
			}
			$credits = array();
			foreach ( $authors as $index => $author ) {
				if ( ! is_int( $index ) || $index < 0 || ! is_array( $author ) ) {
					return false;
				}
				$author_id = self::unsigned_integer( $author['id'] ?? $author['author_id'] ?? null );
				$role      = $author['role'] ?? 'instructor';
				$display   = $author['display_name'] ?? '';
				if ( null === $author_id || ! is_string( $role ) || ! is_string( $display ) ) {
					return false;
				}
				$role = sanitize_key( $role );
				if ( 0 === $author_id ) {
					continue;
				}
				$author_ids[ $author_id ] = $author_id;
				if ( ! $is_root && 'organiser' === $role ) {
					continue;
				}
				$credits[] = array(
					'author_id'    => $author_id,
					'role'         => $role,
					'display_name' => sanitize_text_field( $display ),
					'index'        => $index,
				);
			}
			$descriptors[] = array(
				'item_id' => (int) $node['id'],
				'root'    => $is_root,
				'credits' => $credits,
			);
			$children      = $node['structure'] ?? array();
			if ( ! is_array( $children ) ) {
				return false;
			}
			foreach ( $children as $child ) {
				if ( ! $visit( $child, false ) ) {
					return false;
				}
			}
			return true;
		};
		if ( ! $visit( $root, true ) ) {
			return $unavailable();
		}
		ksort( $author_ids, SORT_NUMERIC );
		$names = array();
		$profiles = array();
		foreach ( $author_ids as $author_id ) {
			try {
				$wpdb->last_error = '';
				$row              = $wpdb->get_row(
					$wpdb->prepare( 'SELECT id, name, author_type, entity_type, network_user_id, slug, bio, override_bio, photo_path, override_photo FROM %i WHERE id=%d LOCK IN SHARE MODE', $authors_table, $author_id ),
					ARRAY_A
				);
				$query_error      = self::read_query_error( $wpdb );
			} catch ( Throwable $error ) {
				return $unavailable();
			}
			if ( '' !== $query_error ) {
				return $unavailable();
			}
			if ( null === $row ) {
				return $changed();
			}
			if ( ! is_array( $row ) || self::unsigned_integer( $row['id'] ?? null ) !== $author_id || ! isset( $row['name'] ) || ! is_string( $row['name'] ) ) {
				return $unavailable();
			}
			$profile = IARF_LMS_Contributor_Classification_Admission::required_profile( $row, $author_id );
			if ( null === $profile ) {
				return $unavailable();
			}
			$names[ $author_id ] = $row['name'];
			$profiles[ $author_id ] = $profile;
		}
		return array(
			'descriptors' => $descriptors,
			'names'       => $names,
			'profiles'    => $profiles,
		);
	}

	/**
	 * Admit complete ordered credits before ordinary policy reads or LMS writes.
	 *
	 * A successful shared current read is the item's admission point. Added rows
	 * under READ COMMITTED may be later edits; this is not a latest-at-commit claim.
	 * Existing item-first author-target writers may invert the profile-first order.
	 * Checked failures remain finite unavailable results, without automatic retry.
	 *
	 * @param array<string,mixed> $context Prepared descriptors and locked names.
	 * @param string              $relationships_table Canonical relationship table.
	 * @param callable():WP_Error $unavailable Finite unavailable failure.
	 * @param callable():WP_Error $changed Finite changed failure.
	 * @return true|WP_Error
	 */
	public static function admit_membership( array $context, string $relationships_table, callable $unavailable, callable $changed ) {
		global $wpdb;

		$by_item = array();
		foreach ( $context['descriptors'] as $descriptor ) {
			$by_item[ $descriptor['item_id'] ][] = $descriptor;
		}
		ksort( $by_item, SORT_NUMERIC );
		foreach ( $by_item as $item_id => $descriptors ) {
			try {
				$wpdb->last_error = '';
				$rows             = $wpdb->get_results(
					$wpdb->prepare( 'SELECT id, item_id, author_id, author_role, display_name, sort_order FROM %i WHERE item_id=%d ORDER BY sort_order ASC, id ASC LOCK IN SHARE MODE', $relationships_table, $item_id ),
					ARRAY_A
				);
				$query_error      = self::read_query_error( $wpdb );
			} catch ( Throwable $error ) {
				return $unavailable();
			}
			if ( '' !== $query_error || ! is_array( $rows ) || ! array_is_list( $rows ) ) {
				return $unavailable();
			}
			$seen           = array();
			$previous_order = null;
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					return $unavailable();
				}
				$relationship_id = self::unsigned_integer( $row['id'] ?? null );
				$owner_id        = self::unsigned_integer( $row['item_id'] ?? null );
				$author_id       = self::unsigned_integer( $row['author_id'] ?? null );
				$sort_order      = self::signed_integer( $row['sort_order'] ?? null );
				if ( null === $relationship_id || $relationship_id < 1 || isset( $seen[ $relationship_id ] )
					|| $owner_id !== $item_id || null === $author_id || $author_id < 1 || null === $sort_order
					|| ! isset( $row['author_role'] ) || ! is_string( $row['author_role'] )
					|| ! array_key_exists( 'display_name', $row ) || ( null !== $row['display_name'] && ! is_string( $row['display_name'] ) ) ) {
					return $unavailable();
				}
				$order = array( $sort_order, $relationship_id );
				if ( null !== $previous_order && $order <= $previous_order ) {
					return $unavailable();
				}
				$previous_order           = $order;
				$seen[ $relationship_id ] = true;
			}
			foreach ( $descriptors as $descriptor ) {
				$credits = array();
				foreach ( $rows as $index => $row ) {
					$author_id = (int) $row['author_id'];
					$role      = sanitize_key( $row['author_role'] );
					if ( ! $descriptor['root'] && 'organiser' === $role ) {
						continue;
					}
					if ( ! array_key_exists( $author_id, $context['names'] ) ) {
						return $changed();
					}
					if ( $descriptor['root'] ) {
						$display = ! empty( $row['display_name'] ) ? $row['display_name'] : ( ! empty( $context['names'][ $author_id ] ) ? $context['names'][ $author_id ] : '' );
						$display = sanitize_text_field( stripslashes( $display ) );
					} else {
						$role    = sanitize_key( sanitize_key( $row['author_role'] ) );
						$display = sanitize_text_field( sanitize_text_field( $row['display_name'] ?? '' ) );
					}
					$credits[] = array(
						'author_id'    => $author_id,
						'role'         => $role,
						'display_name' => $display,
						'index'        => $index,
					);
				}
				if ( $credits !== self::expected_credits( $descriptor, $context['names'] ) ) {
					return $changed();
				}
			}
		}
		return true;
	}

	/**
	 * The prepared credits as the stored rows are read. The Library's edit
	 * response gives a root credit's own override, null or empty when the
	 * credit has none (Library d0773b47), while the stored side falls back to
	 * the locked canonical name; an empty prepared root display takes the same
	 * fallback, so an unchanged credit without an override compares equal.
	 * Only the comparison changes: the import still writes the prepared value.
	 *
	 * @param array<string,mixed> $descriptor Prepared item descriptor.
	 * @param array<int,string>   $names      Locked canonical names.
	 * @return array<int,array<string,mixed>>
	 */
	private static function expected_credits( array $descriptor, array $names ): array {
		$credits = $descriptor['credits'];
		if ( ! $descriptor['root'] ) {
			return $credits;
		}
		foreach ( $credits as $position => $credit ) {
			if ( empty( $credit['display_name'] ) ) {
				$name = $names[ $credit['author_id'] ] ?? '';
				$credits[ $position ]['display_name'] = sanitize_text_field( stripslashes( ! empty( $name ) ? $name : '' ) );
			}
		}
		return $credits;
	}

	/**
	 * Parse only unsigned integer representations, without lossy casts.
	 *
	 * @param mixed $value Candidate scalar.
	 * @return int|null Parsed value or malformed proof.
	 */
	private static function unsigned_integer( $value ): ?int {
		if ( is_string( $value ) && str_starts_with( $value, '-' ) ) {
			return null;
		}
		$parsed = self::signed_integer( $value );
		return null !== $parsed && $parsed >= 0 ? $parsed : null;
	}

	/**
	 * Preserve the signed sort-order representation supported by the schema.
	 *
	 * @param mixed $value Candidate scalar.
	 * @return int|null Parsed value or malformed proof.
	 */
	private static function signed_integer( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^-?\d+$/D', $value ) ) {
			return null;
		}
		$negative = str_starts_with( $value, '-' );
		$digits   = ltrim( $negative ? substr( $value, 1 ) : $value, '0' );
		$limit    = $negative ? substr( (string) PHP_INT_MIN, 1 ) : (string) PHP_INT_MAX;
		if ( strlen( $digits ) > strlen( $limit ) || ( strlen( $digits ) === strlen( $limit ) && strcmp( $digits, $limit ) > 0 ) ) {
			return null;
		}
		return (int) $value;
	}

	/**
	 * Capture the immediate diagnostic through a strict scalar boundary.
	 *
	 * @param wpdb $database Current import connection.
	 * @return string Current query diagnostic.
	 */
	private static function read_query_error( wpdb $database ): string {
		return $database->last_error;
	}
}
