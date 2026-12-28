<?php
/**
 * Current canonical references retained by a publication persistence owner.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../../class-database-transaction-control.php';

/** Identity and explicit document membership proof, without a delivery grant. */
final class IARF_LMS_Publication_Reference_Admission {
	/**
	 * Caller-owned database connection.
	 *
	 * @var wpdb
	 */
	private object $database;

	/**
	 * Bind the caller's exact database connection.
	 *
	 * @param wpdb $database Caller-owned database connection.
	 */
	public function __construct( $database ) {
		$this->database = $database;
	}

	/**
	 * Keep shared current locks until the caller completes its transaction.
	 *
	 * Provider-only media need no Library installation. Staged media versions may
	 * be unattached; only an explicit document pin requires its stated item owner.
	 * This does not change the separate published-snapshot retention census.
	 *
	 * @param array<string,mixed> $snapshot Actual prepared schema-2 snapshot.
	 * @return true|WP_Error
	 */
	public function retain( array $snapshot ): true|WP_Error {
		$items    = array();
		$versions = array();
		$owners   = array();
		if ( ! $this->collect( $snapshot, $items, $versions, $owners ) ) {
			return self::unavailable();
		}
		if ( empty( $items ) && empty( $versions ) ) {
			return true;
		}
		ksort( $items, SORT_NUMERIC );
		ksort( $versions, SORT_NUMERIC );
		try {
			$control = new IARF_Database_Transaction_Control( $this->database );
			if ( true !== $control->transaction_state() ) {
				return self::unavailable();
			}
			foreach ( array(
				'free_library_items'         => $items,
				'free_library_item_versions' => $versions,
			) as $suffix => $ids ) {
				if ( empty( $ids ) ) {
					continue;
				}
				$table  = $this->database->prefix . $suffix;
				$schema = $this->read( 'SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table );
				if ( ! is_array( $schema ) || array_keys( $schema ) !== array( 'TABLE_NAME', 'ENGINE' ) || $table !== $schema['TABLE_NAME'] || 'InnoDB' !== $schema['ENGINE'] ) {
					return self::unavailable();
				}
			}
			foreach ( $items as $id ) {
				$row = $this->read( 'SELECT id FROM %i WHERE id=%d LOCK IN SHARE MODE', $this->database->prefix . 'free_library_items', $id );
				if ( null === $row ) {
					return self::changed();
				}
				if ( array_keys( $row ) !== array( 'id' ) || self::unsigned_integer( $row['id'] ) !== $id ) {
					return self::unavailable();
				}
			}
			foreach ( $versions as $id ) {
				$row = $this->read( 'SELECT id,item_id FROM %i WHERE id=%d LOCK IN SHARE MODE', $this->database->prefix . 'free_library_item_versions', $id );
				if ( null === $row ) {
					return self::changed();
				}
				if ( array_keys( $row ) !== array( 'id', 'item_id' ) || self::unsigned_integer( $row['id'] ) !== $id ) {
					return self::unavailable();
				}
				$owner = null === $row['item_id'] ? 0 : self::unsigned_integer( $row['item_id'] );
				if ( null === $owner ) {
					return self::unavailable();
				}
				foreach ( $owners[ $id ] ?? array() as $expected => $required ) {
					if ( $owner !== $expected ) {
						return self::changed();
					}
				}
			}
		} catch ( Throwable $error ) {
			return self::unavailable();
		}
		return true;
	}

	/**
	 * Collect only the current snapshot builder's reference-bearing shapes.
	 *
	 * @param array<string,mixed>        $snapshot Prepared snapshot.
	 * @param array<int,int>             $items Deduplicated item identities.
	 * @param array<int,int>             $versions Deduplicated version identities.
	 * @param array<int,array<int,true>> $owners Explicit document memberships.
	 * @return bool Whether the envelope and all present identities are valid.
	 */
	private function collect( array $snapshot, array &$items, array &$versions, array &$owners ): bool {
		if ( 2 !== ( $snapshot['schema'] ?? null ) || ! is_array( $snapshot['course'] ?? null ) ) {
			return false;
		}
		$rows = array( $snapshot['course'] );
		foreach ( array( 'syllabus', 'attachments', 'media_tracks' ) as $section ) {
			if ( ! is_array( $snapshot[ $section ] ?? null ) || ! array_is_list( $snapshot[ $section ] ) ) {
				return false;
			}
			foreach ( $snapshot[ $section ] as $row ) {
				if ( ! is_array( $row ) ) {
					return false;
				}
				$rows[] = $row;
				if ( 'media_tracks' === $section ) {
					if ( ! is_array( $row['sources'] ?? null ) || ! array_is_list( $row['sources'] ) ) {
						return false;
					}
					foreach ( $row['sources'] as $source ) {
						if ( ! is_array( $source ) ) {
							return false;
						}
						$rows[] = $source;
					}
				}
			}
		}
		foreach ( $rows as $row ) {
			foreach ( array( 'library_item_id', 'library_version_id' ) as $field ) {
				if ( ! array_key_exists( $field, $row ) || null === $row[ $field ] ) {
					continue;
				}
				$id = self::unsigned_integer( $row[ $field ] );
				if ( null === $id ) {
					return false;
				}
				if ( $id > 0 ) {
					if ( 'library_item_id' === $field ) {
						$items[ $id ] = $id;
					} else {
						$versions[ $id ] = $id;
					}
				}
			}
			if ( ! array_key_exists( 'document_options', $row ) || null === $row['document_options'] ) {
				continue;
			}
			$options = $row['document_options'];
			if ( is_string( $options ) ) {
				$options = json_decode( $options, true );
			}
			if ( ! is_array( $options ) || ! array_is_list( $options ) ) {
				return false;
			}
			foreach ( $options as $option ) {
				if ( ! is_array( $option ) || ! is_array( $option['version_ids'] ?? null ) || ! array_is_list( $option['version_ids'] ) ) {
					return false;
				}
				$item = self::unsigned_integer( $option['library_item_id'] ?? null );
				if ( null === $item || $item < 1 ) {
					return false;
				}
				$items[ $item ] = $item;
				foreach ( $option['version_ids'] as $candidate ) {
					$id = self::unsigned_integer( $candidate );
					if ( null === $id || $id < 1 ) {
						return false;
					}
					$versions[ $id ]        = $id;
					$owners[ $id ][ $item ] = true;
				}
			}
		}
		return true;
	}

	/**
	 * Read one native-shaped current row and distinguish failure from absence.
	 *
	 * @param string     $template Fixed SQL template.
	 * @param int|string ...$bindings Canonical scalar bindings.
	 * @return array<string,mixed>|null
	 * @throws RuntimeException On unavailable or malformed database evidence.
	 */
	private function read( string $template, int|string ...$bindings ): ?array {
		$this->database->last_error = '';
		$sql                        = $this->database->prepare( $template, ...$bindings );
		if ( ! is_string( $sql ) || '' === $sql || '' !== $this->driver_error() ) {
			throw new RuntimeException( 'Unavailable publication reference preparation.' );
		}
		$row   = $this->driver_row( $sql );
		$count = $this->driver_count();
		if ( '' !== $this->driver_error() || ! is_int( $count ) || ( null === $row ? 0 !== $count : ( ! is_array( $row ) || 1 !== $count ) ) ) {
			throw new RuntimeException( 'Unavailable publication reference read.' );
		}
		return $row;
	}

	/**
	 * Read a mutable driver row before trusting its declared envelope.
	 *
	 * @phpstan-impure
	 * @param string $sql Prepared current read.
	 * @return mixed
	 */
	private function driver_row( string $sql ): mixed {
		return $this->database->get_row( $sql, ARRAY_A );
	}

	/**
	 * Read the mutable native count before trusting its declared scalar.
	 *
	 * @return mixed
	 */
	private function driver_count(): mixed {
		return $this->database->num_rows;
	}

	/**
	 * Read the mutable diagnostic after each operation.
	 *
	 * @return mixed
	 */
	private function driver_error(): mixed {
		return $this->database->last_error;
	}

	/**
	 * Accept only complete nonnegative decimal driver scalars without overflow.
	 *
	 * @param mixed $value Candidate identity.
	 * @return int|null
	 */
	private static function unsigned_integer( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^\d+$/D', $value ) ) {
			return null;
		}
		$digits = ltrim( $value, '0' );
		$limit  = (string) PHP_INT_MAX;
		if ( strlen( $digits ) > strlen( $limit ) || ( strlen( $digits ) === strlen( $limit ) && strcmp( $digits, $limit ) > 0 ) ) {
			return null;
		}
		return (int) $value;
	}

	/**
	 * Produce a finite drift failure without reference details.
	 *
	 * @return WP_Error
	 */
	private static function changed(): WP_Error {
		return new WP_Error( 'publication_library_reference_changed', 'Publication Library references changed.', array( 'status' => 409 ) );
	}

	/**
	 * Produce a finite proof failure without reference details.
	 *
	 * @return WP_Error
	 */
	private static function unavailable(): WP_Error {
		return new WP_Error( 'publication_library_reference_unavailable', 'Publication Library references are unavailable.', array( 'status' => 503 ) );
	}
}
