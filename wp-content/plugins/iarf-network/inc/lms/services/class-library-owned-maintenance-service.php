<?php
/**
 * Private, bounded reconciliation of reciprocal owned LMS identity markers.
 *
 * Plans contain private raw metadata and are never delivery/job authority.
 *
 * @package IARF_Network
 *
 * phpcs:disable WordPress.Files.FileName -- Required existing LMS service path naming.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-course-lifecycle-transaction.php';

/** Two fixed maintenance families; no source/publication or provider execution. */
final class IARF_LMS_Library_Owned_Maintenance_Service {
	/**
	 * Current connection.
	 *
	 * @var wpdb
	 */
	private $database;

	/**
	 * Use the current WordPress connection.
	 *
	 * @param wpdb $database Current WordPress connection.
	 * @param bool $aliases Fixed factory family.
	 */
	private function __construct( wpdb $database, bool $aliases ) {
		$this->database = $database;
		$this->aliases  = $aliases;
	}

	/**
	 * Fixed factory-selected family.
	 *
	 * @var bool
	 */
	private bool $aliases;

	/**
	 * Construct the fixed marker family.
	 *
	 * @param wpdb $database Current connection.
	 * @return self
	 */
	public static function markers( wpdb $database ): self {
		return new self( $database, false );
	}

	/**
	 * Construct the fixed alias family.
	 *
	 * @param wpdb $database Current connection.
	 * @return self
	 */
	public static function youtube_aliases( wpdb $database ): self {
		return new self( $database, true );
	}

	/**
	 * Fixed manifest family.
	 *
	 * @return string
	 */
	private function family(): string {
		return $this->aliases ? 'lms_owned_youtube_alias_retirement' : 'lms_owned_identity_markers';
	}

	/**
	 * Fixed mutable field.
	 *
	 * @return string
	 */
	private function field(): string {
		return $this->aliases ? 'youtube_id' : 'extra_data';
	}

	/**
	 * Prepare a private read-only preimage.
	 *
	 * @param array  $selection Exact reciprocal identities.
	 * @param int    $actor_id Explicit current administrator.
	 * @param string $expected_home Exact current home option.
	 * @return array|WP_Error
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	public function plan( array $selection, int $actor_id, string $expected_home ): array|WP_Error {
		try {
			$this->authorize( $actor_id, $expected_home );
			$selection = $this->selection( $selection );
			$rows      = array();
			foreach ( $selection as $identity ) {
				$item             = $this->item( $identity['item_id'], false );
				$evidence         = $this->binding( $identity, $actor_id, false );
				$field            = $this->field();
				$versions         = $this->aliases ? $this->alias_evidence( $item, $identity, false, $item['youtube_id'] ?? null ) : null;
				$after            = $this->aliases ? null : $this->patch( $item, $identity );
				$target           = $item;
				$target[ $field ] = $after;
				$row              = array_merge(
					$identity,
					array(
						'before_' . $field => $item[ $field ],
						'after_' . $field  => $after,
						'before_item_hash' => $this->row_hash( $item ),
						'after_item_hash'  => $this->row_hash( $target ),
						'course_hash'      => $evidence['course_hash'],
						'binding_hash'     => $evidence['binding_hash'],
					)
				);
				if ( $this->aliases ) {
					$row['versions_hash'] = $versions;
				}
				$rows[] = $row;
			}
			return array(
				'schema'        => 1,
				'family'        => $this->family(),
				'actor_id'      => $actor_id,
				'expected_home' => $expected_home,
				'rows'          => $rows,
			);
		} catch ( Throwable $error ) {
			return $this->failure( $error );
		}
	}

	/**
	 * Apply or exactly restore a preimage under an owned transaction.
	 *
	 * @param array $plan Private plan.
	 * @param int   $actor_id Explicit current administrator.
	 * @param bool  $inverse Restore exact before bytes.
	 * @return array|WP_Error
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	public function apply( array $plan, int $actor_id, bool $inverse = false ): array|WP_Error {
		$transaction = null;
		$owned       = false;
		$storage     = array();
		try {
			$this->authorize_plan( $plan, $actor_id );
			$this->validate_plan( $plan );
			$this->require_cache();
			$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $this->database );
			if ( $this->aliases ) {
				if ( is_wp_error( $transaction->require_idle() ) ) {
					return $this->error( 'unavailable' );
				}
				$acquire = $this->required_callable( array( 'Free_Library_Media_Storage_Migration', 'acquire_item_storage_lock' ) );
				foreach ( $plan['rows'] as $row ) {
					if ( true !== $acquire( $row['item_id'], 0 ) ) {
						throw new RuntimeException( 'unavailable' );
					}
					$storage[] = $row['item_id'];
				}
			}
			$operation = $this->aliases ? 'retire_library_owned_youtube_aliases' : 'reconcile_library_owned_markers';
			if ( $this->aliases && is_array( $plan['rows'] ) && in_array( 'source_container', array_column( $plan['rows'], 'entity_type' ), true ) ) {
				$operation = 'retire_library_owned_source_container_aliases';
			}
			$started = $transaction->start( $operation );
			if ( is_wp_error( $started ) ) {
				$data = $started->get_error_data();
				if ( is_array( $data ) && ! empty( $data['reconciliation_required'] ) ) {
					return $this->error( 'rollback_unverified' );
				}
				return $this->error( 'unavailable' );
			}
			$owned = true;
			$items = array();
			foreach ( $plan['rows'] as $row ) {
				$items[ $row['item_id'] ] = $this->item( $row['item_id'], true );
			}
			$course_ids = array_values( array_unique( array_column( $plan['rows'], 'course_id' ) ) );
			sort( $course_ids, SORT_NUMERIC );
			foreach ( $course_ids as $course_id ) {
				$this->one( 'iarf_lms_courses', 'id', $course_id, true );
			}
			$this->authorize_plan( $plan, $actor_id );
			$state   = null;
			$changed = 0;
			foreach ( $plan['rows'] as $row ) {
				$item_state = $this->prove( $items[ $row['item_id'] ], $row, $actor_id, true );
				if ( $row[ 'before_' . $this->field() ] !== $row[ 'after_' . $this->field() ] ) {
					++$changed;
					if ( null !== $state && $state !== $item_state ) {
						throw new RuntimeException( 'conflict' );
					}
					$state = $item_state;
				}
			}
			$desired = $inverse ? 'before' : 'after';
			$replay  = null === $state || $desired === $state;
			if ( ! $replay ) {
				foreach ( $plan['rows'] as $row ) {
					$preimage = $inverse ? $row[ 'after_' . $this->field() ] : $row[ 'before_' . $this->field() ];
					$target   = $inverse ? $row[ 'before_' . $this->field() ] : $row[ 'after_' . $this->field() ];
					if ( $preimage === $target ) {
						continue;
					}
					if ( $this->aliases ) {
						$sql = null === $target
							? $this->prepare( 'UPDATE %i SET youtube_id = NULL WHERE id = %d AND BINARY youtube_id = BINARY %s', array( $this->table( 'free_library_items' ), $row['item_id'], $preimage ) )
							: $this->prepare( 'UPDATE %i SET youtube_id = %s WHERE id = %d AND youtube_id IS NULL', array( $this->table( 'free_library_items' ), $target, $row['item_id'] ) );
					} else {
						$sql = $this->prepare( 'UPDATE %i SET extra_data = %s WHERE id = %d AND BINARY extra_data = BINARY %s', array( $this->table( 'free_library_items' ), $target, $row['item_id'], $preimage ) );
					}
					$this->database->last_error = '';
					$result                     = $this->aliases ? $this->native_query( $sql ) : $this->database->query( $sql );
					if ( ! is_int( $result ) || $result < 0 || ! $this->clean_diagnostic() ) {
						throw new RuntimeException( 'unavailable' );
					}
				}
			}
			foreach ( $plan['rows'] as $row ) {
				$current = $this->item( $row['item_id'], true );
				if ( $desired !== $this->prove( $current, $row, $actor_id, true ) && $row[ 'before_' . $this->field() ] !== $row[ 'after_' . $this->field() ] ) {
					throw new RuntimeException( 'conflict' );
				}
			}
			if ( ! $transaction->commit() ) {
				$owned = false;
				$idle  = $transaction->require_idle();
				if ( is_wp_error( $idle ) && 'course_transaction_active' === $idle->get_error_code() ) {
					if ( ! $transaction->rollback() ) {
						return $this->error( 'rollback_unverified' );
					}
				}
				return $this->error( 'commit_unknown' );
			}
			$owned = false;
			try {
				$refresh_cache = $this->required_callable( 'free_library_bump_public_cache_version' );
				$refresh_cache();
			} catch ( Throwable $error ) {
				return $this->error( 'cache_pending' );
			}
			return $this->summary( $inverse ? ( $replay ? 'already_restored' : 'restored' ) : ( $replay ? 'already_applied' : 'applied' ), count( $plan['rows'] ), $changed, true, true );
		} catch ( Throwable $error ) {
			if ( $owned && null !== $transaction && ! $transaction->rollback() ) {
				return $this->error( 'rollback_unverified' );
			}
			return $this->failure( $error );
		} finally {
			foreach ( array_reverse( $storage ) as $item_id ) {
				try {
					$release = $this->required_callable( array( 'Free_Library_Media_Storage_Migration', 'release_item_storage_lock' ) );
					$release( $item_id );
				} catch ( Throwable $error ) {
					// The reviewed Library release API is void/best-effort; never replace commit evidence.
					continue;
				}
			}
		}
	}

	/**
	 * Observe exact desired state; never issue transaction controls or cache writes.
	 *
	 * @param array $plan Private plan.
	 * @param int   $actor_id Explicit current administrator.
	 * @param bool  $inverse Observe before state.
	 * @return array|WP_Error
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	public function verify( array $plan, int $actor_id, bool $inverse = false ): array|WP_Error {
		try {
			$this->authorize_plan( $plan, $actor_id );
			$this->validate_plan( $plan );
			$changed = 0;
			foreach ( $plan['rows'] as $row ) {
				$state = $this->prove( $this->item( $row['item_id'], false ), $row, $actor_id, false );
				if ( $row[ 'before_' . $this->field() ] !== $row[ 'after_' . $this->field() ] ) {
					++$changed;
					if ( ( $inverse ? 'before' : 'after' ) !== $state ) {
						throw new RuntimeException( 'conflict' );
					}
				}
			}
			return $this->summary( $inverse ? 'already_restored' : 'already_applied', count( $plan['rows'] ), $changed, false, false );
		} catch ( Throwable $error ) {
			return $this->failure( $error );
		}
	}

	/**
	 * Reprove the explicit current principal and installation.
	 *
	 * @param int    $actor Actor.
	 * @param string $home Expected installation.
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	private function authorize( int $actor, string $home ): void {
		if ( $actor < 1 || get_current_user_id() !== $actor || true !== current_user_can( 'manage_options' ) || '' === $home || get_option( 'home' ) !== $home ) {
			throw new RuntimeException( 'forbidden' );
		}
		if ( $this->aliases ) {
			$this->require_alias_dependencies();
		}
		if ( ! $this->callable_available( array( 'IARF_LMS_Access_Policy', 'can_manage' ) ) || ! $this->callable_available( array( 'Free_Library_LMS_Projection_Classifier', 'classify' ) ) ) {
			throw new RuntimeException( 'unavailable' );
		}
	}

	/**
	 * Bind the plan to the current explicit principal.
	 *
	 * @param array $plan Plan.
	 * @param int   $actor Actor.
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	private function authorize_plan( array $plan, int $actor ): void {
		if ( ! isset( $plan['expected_home'], $plan['actor_id'] ) || ! is_string( $plan['expected_home'] ) || $plan['actor_id'] !== $actor ) {
			throw new RuntimeException( 'forbidden' );
		}
		$this->authorize( $actor, $plan['expected_home'] );
	}

	/**
	 * Reject unexpected or missing schema keys.
	 *
	 * @param array $value Input.
	 * @param array $keys Fixed keys.
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	private function keys( array $value, array $keys ): void {
		$actual = array_keys( $value );
		sort( $actual );
		sort( $keys );
		if ( $actual !== $keys ) {
			throw new RuntimeException( 'invalid' );
		}
	}

	/**
	 * Validate and sort a bounded reciprocal identity selection.
	 *
	 * @param array $selection Identities.
	 * @return array Validated sorted identities.
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	private function selection( array $selection ): array {
		if ( ! $selection || count( $selection ) > 32 || array_keys( $selection ) !== range( 0, count( $selection ) - 1 ) ) {
			throw new RuntimeException( 'invalid' );
		}
		$seen = array();
		foreach ( $selection as $row ) {
			if ( ! is_array( $row ) ) {
				throw new RuntimeException( 'invalid' );
			}
			$this->keys( $row, array( 'item_id', 'course_id', 'entity_type', 'entity_id' ) );
			foreach ( array( 'item_id', 'course_id', 'entity_id' ) as $key ) {
				if ( ! is_int( $row[ $key ] ) || $row[ $key ] < 1 ) {
					throw new RuntimeException( 'invalid' );
				}
			}
			if ( ! in_array( $row['entity_type'], $this->aliases ? array( 'course', 'syllabus', 'attachment', 'course_root_alias', 'source_container' ) : array( 'course', 'syllabus', 'attachment', 'course_root_alias' ), true ) || isset( $seen[ $row['item_id'] ] ) || ( in_array( $row['entity_type'], array( 'course', 'course_root_alias', 'source_container' ), true ) && $row['entity_id'] !== $row['course_id'] ) ) {
				throw new RuntimeException( 'invalid' );
			}
			$seen[ $row['item_id'] ] = true;
		}
		usort(
			$selection,
			static function ( array $left, array $right ): int {
				return $left['item_id'] <=> $right['item_id'];
			}
		);
		return $selection;
	}

	/**
	 * Validate the exact private plan schema and digests.
	 *
	 * @param array $plan Exact finite plan.
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	private function validate_plan( array $plan ): void {
		$this->keys( $plan, array( 'schema', 'family', 'actor_id', 'expected_home', 'rows' ) );
		if ( 1 !== $plan['schema'] || $this->family() !== $plan['family'] || ! is_int( $plan['actor_id'] ) || ! is_array( $plan['rows'] ) ) {
			throw new RuntimeException( 'invalid' );
		}
		$identities = array();
		foreach ( $plan['rows'] as $row ) {
			if ( ! is_array( $row ) ) {
				throw new RuntimeException( 'invalid' );
			}
			$keys = array( 'item_id', 'course_id', 'entity_type', 'entity_id', 'before_' . $this->field(), 'after_' . $this->field(), 'before_item_hash', 'after_item_hash', 'course_hash', 'binding_hash' );
			if ( $this->aliases ) {
				$keys[] = 'versions_hash';
			}
			$this->keys( $row, $keys );
			foreach ( $this->aliases ? array( 'before_item_hash', 'after_item_hash', 'course_hash', 'binding_hash', 'versions_hash' ) : array( 'before_item_hash', 'after_item_hash', 'course_hash', 'binding_hash' ) as $key ) {
				if ( ! is_string( $row[ $key ] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $row[ $key ] ) ) {
					throw new RuntimeException( 'invalid' );
				}
			}
			if ( $this->aliases ? ( ( null !== $row['before_youtube_id'] && ! is_string( $row['before_youtube_id'] ) ) || null !== $row['after_youtube_id'] ) : ( ! is_string( $row['before_extra_data'] ) || ! is_string( $row['after_extra_data'] ) ) ) {
				throw new RuntimeException( 'invalid' );
			}
			$identities[] = array_intersect_key( $row, array_flip( array( 'item_id', 'course_id', 'entity_type', 'entity_id' ) ) );
		}
		if ( $identities !== $this->selection( $identities ) || array_keys( $plan['rows'] ) !== range( 0, count( $plan['rows'] ) - 1 ) ) {
			throw new RuntimeException( 'invalid' );
		}
	}

	/**
	 * Build one canonical prefixed table identifier.
	 *
	 * @param string $suffix Fixed table suffix.
	 * @return string
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	private function table( string $suffix ): string {
		$properties = get_object_vars( $this->database );
		$prefix     = $properties['prefix'] ?? null;
		if ( ! is_string( $prefix ) || 1 !== preg_match( '/^[a-zA-Z0-9_]+$/D', $prefix ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		return $prefix . $suffix;
	}

	/**
	 * Prepare fixed SQL and reject database diagnostics.
	 *
	 * @param string $sql Fixed SQL.
	 * @param array  $values Typed bindings.
	 * @return string
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	private function prepare( string $sql, array $values ): string {
		$this->database->last_error = '';
		$query                      = $this->database->prepare( $sql, $values );
		if ( ! is_string( $query ) || '' === $query || ! $this->clean_diagnostic() ) {
			throw new RuntimeException( 'unavailable' );
		}
		return $query;
	}

	/**
	 * Read at most two full SQL rows with optional current locks.
	 *
	 * @param string $suffix Table.
	 * @param string $field Fixed field.
	 * @param int    $id ID.
	 * @param bool   $lock Lock.
	 * @return list<array<array-key, mixed>>
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	private function read( string $suffix, string $field, int $id, bool $lock ): array {
		if ( $this->aliases ) {
			return $this->native_rows( 'SELECT * FROM %i WHERE %i = %d LIMIT 2' . ( $lock ? ' FOR UPDATE' : '' ), array( $this->table( $suffix ), $field, $id ), 2 );
		}
		$query                      = $this->prepare( 'SELECT * FROM %i WHERE %i = %d LIMIT 2' . ( $lock ? ' FOR UPDATE' : '' ), array( $this->table( $suffix ), $field, $id ) );
		$this->database->last_error = '';
		$rows                       = $this->database->get_results( $query, ARRAY_A );
		if ( ! is_array( $rows ) || ! $this->clean_diagnostic() || count( $rows ) > 2 ) {
			throw new RuntimeException( 'unavailable' );
		}
		foreach ( $rows as $key => $row ) {
			$rows[ $key ] = $this->raw_row( $row );
		}
		return $rows;
	}

	/**
	 * Require exactly one current SQL row with the echoed ID.
	 *
	 * @param string $suffix Table.
	 * @param string $field Field.
	 * @param int    $id ID.
	 * @param bool   $lock Lock.
	 * @return array<array-key, mixed>
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	private function one( string $suffix, string $field, int $id, bool $lock ): array {
		$rows = $this->read( $suffix, $field, $id, $lock );
		if ( 1 !== count( $rows ) || $this->positive_id( $rows[0]['id'] ?? null ) !== $id ) {
			throw new RuntimeException( 'conflict' );
		}
		return $rows[0];
	}

	/**
	 * Load one exact current Library item.
	 *
	 * @param int  $id Item.
	 * @param bool $lock Lock.
	 * @return array
	 */
	private function item( int $id, bool $lock ): array {
		return $this->one( 'free_library_items', 'id', $id, $lock );
	}

	/**
	 * Validate a native or canonical SQL/metadata positive ID.
	 *
	 * @param mixed $value Database or metadata ID.
	 * @return int
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	private function positive_id( $value ): int {
		if ( is_int( $value ) && $value > 0 ) {
			return $value;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]*$/D', $value ) && (string) (int) $value === $value ) {
			return (int) $value;
		}
		throw new RuntimeException( 'conflict' );
	}

	/**
	 * Hash sorted raw SQL fields without scalar or null coercion.
	 *
	 * @param array $row Raw SQL fields.
	 * @return string
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	private function row_hash( array $row ): string {
		foreach ( $row as $key => $value ) {
			if ( ! is_string( $key ) || ( null !== $value && ! is_scalar( $value ) ) ) {
				throw new RuntimeException( 'unavailable' );
			}
		}
		ksort( $row, SORT_STRING );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Throwing native JSON must reject invalid raw SQL/metadata, without WordPress sanitation retries.
		return hash( 'sha256', json_encode( $row, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION ) );
	}

	/**
	 * Load and authorize the unique reciprocal owned binding.
	 *
	 * @param array $identity Tuple.
	 * @param int   $actor Actor.
	 * @param bool  $lock Current locking reads.
	 * @return array
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	private function binding( array $identity, int $actor, bool $lock ): array {
		$course = $this->one( 'iarf_lms_courses', 'id', $identity['course_id'], $lock );
		if ( true !== IARF_LMS_Access_Policy::can_manage( (object) $course, $actor ) ) {
			throw new RuntimeException( 'forbidden' );
		}
		$claims = array();
		foreach ( array(
			'course'     => 'iarf_lms_courses',
			'syllabus'   => 'iarf_lms_syllabus',
			'attachment' => 'iarf_lms_attachments',
		) as $type => $table ) {
			foreach ( $this->read( $table, 'library_item_id', $identity['item_id'], $lock ) as $claim ) {
				$claims[] = array(
					'type' => $type,
					'row'  => $claim,
				);
			}
		}
		if ( 'source_container' === $identity['entity_type'] ) {
			if ( ! $this->aliases || $claims ) {
				throw new RuntimeException( 'conflict' );
			}
			$versions = $this->versions( $this->positive_id( $identity['item_id'] ), $lock );
			return array(
				'course_hash'  => $this->row_hash( $course ),
				'binding_hash' => $this->container_pins( $identity, $versions, $lock ),
			);
		}
		if ( 'course_root_alias' === $identity['entity_type'] ) {
			if ( 2 !== count( $claims ) || 'course' !== $claims[0]['type'] || 'syllabus' !== $claims[1]['type'] ) {
				throw new RuntimeException( 'conflict' );
			}
			$root = $claims[0]['row'];
			$unit = $claims[1]['row'];
			if ( 'owned' !== ( $root['library_sync_mode'] ?? null ) || 'owned' !== ( $unit['library_sync_mode'] ?? null ) || $this->positive_id( $root['id'] ?? null ) !== $identity['course_id'] || $this->positive_id( $root['library_item_id'] ?? null ) !== $identity['item_id'] || $this->positive_id( $unit['course_id'] ?? null ) !== $identity['course_id'] || $this->positive_id( $unit['library_item_id'] ?? null ) !== $identity['item_id'] || ! in_array( $unit['parent_id'] ?? null, array( 0, '0' ), true ) ) {
				throw new RuntimeException( 'conflict' );
			}
			$this->positive_id( $unit['id'] ?? null );
			return array(
				'course_hash'  => $this->row_hash( $course ),
				'binding_hash' => $this->witness_hash( 'course_root_alias_v1', array( $this->row_hash( $root ), $this->row_hash( $unit ) ) ),
			);
		}
		if ( 1 !== count( $claims ) ) {
			throw new RuntimeException( 'conflict' );
		}
		$binding = $claims[0]['row'];
		if ( $claims[0]['type'] !== $identity['entity_type'] || 'owned' !== ( $binding['library_sync_mode'] ?? null ) || $this->positive_id( $binding['library_item_id'] ?? null ) !== $identity['item_id'] || $this->positive_id( $binding['id'] ?? null ) !== $identity['entity_id'] || $this->positive_id( 'course' === $identity['entity_type'] ? ( $binding['id'] ?? null ) : ( $binding['course_id'] ?? null ) ) !== $identity['course_id'] ) {
			throw new RuntimeException( 'conflict' );
		}
		return array(
			'course_hash'  => $this->row_hash( $course ),
			'binding_hash' => $this->row_hash( $binding ),
		);
	}

	/**
	 * Complete only compatible top-level identity markers.
	 *
	 * @param array $item Item.
	 * @param array $identity Tuple.
	 * @return string Allowed metadata only.
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	private function patch( array $item, array $identity ): string {
		$raw   = $item['extra_data'] ?? null;
		$extra = $this->metadata( $item );
		if ( ! is_string( $raw ) ) {
			throw new RuntimeException( 'conflict' );
		}
		if ( 'course_root_alias' === $identity['entity_type'] ) {
			if ( $this->positive_id( $extra->lms_course_id ?? null ) !== $identity['course_id'] || 'course' !== ( $extra->lms_entity_type ?? null ) || 'owned' !== ( $extra->lms_sync_mode ?? null ) ) {
				throw new RuntimeException( 'conflict' );
			}
			$identity['entity_type'] = 'course';
		}
		$classify       = $this->required_callable( array( 'Free_Library_LMS_Projection_Classifier', 'classify' ) );
		$classification = $classify( $item );
		if ( ! is_array( $classification ) || ! is_string( $classification['kind'] ?? null ) || ! is_string( $classification['reason'] ?? null ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		$kind = $classification['kind'];
		if ( 'owned' !== $kind ) {
			$legacy_course_id_missing = 'ambiguous' === $kind
				&& 'missing_lms_course_id' === $classification['reason']
				&& 'owned' === ( $extra->lms_sync_mode ?? null )
				&& $this->positive_id( $extra->lms_source_id ?? null ) === $identity['entity_id'];
			$legacy_sync_mode_missing = 'ambiguous' === $kind
				&& 'missing_lms_sync_mode' === $classification['reason']
				&& in_array( $identity['entity_type'], array( 'course', 'syllabus', 'attachment' ), true )
				&& $this->positive_id( $extra->lms_course_id ?? null ) === $identity['course_id'];
			if ( ! $legacy_course_id_missing && ! $legacy_sync_mode_missing ) {
				throw new RuntimeException( 'conflict' );
			}
		}
		$markers   = array(
			'lms_course_id'   => $identity['course_id'],
			'lms_entity_type' => $identity['entity_type'],
			'lms_entity_id'   => $identity['entity_id'],
			'lms_source_id'   => $identity['entity_id'],
			'lms_sync_mode'   => 'owned',
		);
		$canonical = true;
		foreach ( $markers as $key => $expected ) {
			$value = $extra->$key ?? null;
			if ( null !== $value && '' !== $value && ! ( is_int( $expected ) && in_array( $value, array( 0, '0' ), true ) ) ) {
				if ( is_int( $expected ) ) {
					if ( $this->positive_id( $value ) !== $expected ) {
						throw new RuntimeException( 'conflict' );
					}
				} elseif ( $value !== $expected ) {
					throw new RuntimeException( 'conflict' );
				}
			}
			$canonical   = $canonical && property_exists( $extra, $key ) && $value === $expected;
			$extra->$key = $expected;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Throwing native JSON must reject invalid raw SQL/metadata, without WordPress sanitation retries.
		return $canonical ? $raw : json_encode( $extra, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION );
	}

	/**
	 * Decode an exact LMS metadata object without losing lexical facts.
	 *
	 * @param array<array-key, mixed> $item Full item.
	 * @return stdClass Exact object.
	 * @throws RuntimeException On malformed metadata or structural mode.
	 */
	private function metadata( array $item ): stdClass {
		$raw = $item['extra_data'] ?? null;
		if ( ! is_string( $raw ) || ! in_array( $item['lms_mode'] ?? null, array( 1, '1' ), true ) ) {
			throw new RuntimeException( 'conflict' );
		}
		$extra = json_decode( $raw, false, 512, JSON_THROW_ON_ERROR );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Throwing lexical roundtrip preserves private native metadata types.
		if ( ! $extra instanceof stdClass || $this->json_tokens( $raw ) !== $this->json_tokens( json_encode( $extra, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION ) ) ) {
			throw new RuntimeException( 'conflict' );
		}
		return $extra;
	}

	/**
	 * Reprove the migration container without rewriting its metadata.
	 *
	 * @param array<array-key, mixed> $item Full item.
	 * @param array<array-key, mixed> $identity Selected witness.
	 * @return void
	 * @throws RuntimeException On any incompatible item or marker fact.
	 */
	private function container( array $item, array $identity ): void {
		$extra     = $this->metadata( $item );
		$course_id = $this->positive_id( $identity['course_id'] ?? null );
		if ( ! in_array( $item['slug'] ?? null, array( 'iarf-lms-source-course-' . $course_id ), true ) || ! in_array( $item['parent_id'] ?? null, array( 0, '0' ), true ) || ! in_array( $item['author_id'] ?? null, array( 0, '0' ), true ) || 'draft' !== ( $item['status'] ?? null ) || 'private' !== ( $item['visibility'] ?? null ) || ! in_array( $item['is_unlisted'] ?? null, array( 1, '1' ), true ) || true !== ( $extra->lms_media_source_container ?? null ) || ! in_array( $extra->lms_course_id ?? null, array( $course_id ), true ) || 'owned' !== ( $extra->lms_sync_mode ?? null ) || 'iarf_lms_migration' !== ( $extra->managed_by ?? null ) ) {
			throw new RuntimeException( 'conflict' );
		}
		foreach ( array( 'lms_entity_type', 'lms_entity_id', 'lms_source_id' ) as $key ) {
			if ( property_exists( $extra, $key ) ) {
				throw new RuntimeException( 'conflict' );
			}
		}
	}

	/**
	 * Hash a fixed witness domain and its ordered full-row digests.
	 *
	 * @param string                                        $domain Fixed witness version.
	 * @param list<string>|array{list<string>,list<string>} $hashes Ordered full-row digests.
	 * @return string Private digest.
	 */
	private function witness_hash( string $domain, array $hashes ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Domain-separated private native evidence.
		return hash( 'sha256', json_encode( array( $domain, $hashes ), JSON_THROW_ON_ERROR ) );
	}

	/**
	 * Bind all current container source pins and their selected-course tracks.
	 *
	 * Versions have already been completely admitted and locked before this read.
	 *
	 * @param array<array-key, mixed>       $identity Selected witness.
	 * @param list<array<array-key, mixed>> $versions Complete current item versions.
	 * @param bool                          $lock Current locking reads.
	 * @return string Domain-separated source and track digest.
	 * @throws RuntimeException On quota, missing ownership, drift or native failure.
	 */
	private function container_pins( array $identity, array $versions, bool $lock ): string {
		$sources = $this->table( 'iarf_lms_media_sources' );
		$table   = $this->table( 'free_library_item_versions' );
		$quota   = $this->native_rows( 'SELECT COUNT(*) AS source_count, COALESCE(SUM(COALESCE(OCTET_LENGTH(s.source_url),0)+COALESCE(OCTET_LENGTH(s.provider_ref),0)),0) AS text_bytes FROM %i s INNER JOIN %i v ON v.id=s.library_version_id WHERE v.item_id=%d' . ( $lock ? ' FOR UPDATE' : '' ), array( $sources, $table, $identity['item_id'] ), 1 );
		if ( 1 !== count( $quota ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		$keys = array_keys( $quota[0] );
		sort( $keys, SORT_STRING );
		if ( array( 'source_count', 'text_bytes' ) !== $keys ) {
			throw new RuntimeException( 'unavailable' );
		}
		$count = $this->quota_integer( $quota[0]['source_count'] );
		$bytes = $this->quota_integer( $quota[0]['text_bytes'] );
		if ( 0 === $count || $count > 100 || $bytes > 1048576 ) {
			throw new RuntimeException( 'unavailable' );
		}
		$rows = $this->native_rows( 'SELECT s.* FROM %i s INNER JOIN %i v ON v.id=s.library_version_id WHERE v.item_id=%d ORDER BY s.id ASC LIMIT 101' . ( $lock ? ' FOR UPDATE' : '' ), array( $sources, $table, $identity['item_id'] ), 101 );
		if ( count( $rows ) !== $count ) {
			throw new RuntimeException( 'conflict' );
		}
		$ids = array();
		foreach ( $versions as $version ) {
			$ids[ $this->positive_id( $version['id'] ?? null ) ] = true;
		}
		$previous     = 0;
		$actual_bytes = 0;
		$hashes       = array();
		$tracks       = array();
		foreach ( $rows as $row ) {
			$id      = $this->positive_id( $row['id'] ?? null );
			$track   = $this->positive_id( $row['track_id'] ?? null );
			$version = $this->positive_id( $row['library_version_id'] ?? null );
			if ( $id <= $previous || ! isset( $ids[ $version ] ) ) {
				throw new RuntimeException( 'conflict' );
			}
			$previous = $id;
			foreach ( array( 'source_url', 'provider_ref' ) as $key ) {
				if ( ! array_key_exists( $key, $row ) || ( null !== $row[ $key ] && ! is_string( $row[ $key ] ) ) ) {
					throw new RuntimeException( 'unavailable' );
				}
				$actual_bytes += strlen( $row[ $key ] ?? '' );
			}
			$hashes[]         = $this->row_hash( $row );
			$tracks[ $track ] = $track;
		}
		if ( $actual_bytes !== $bytes ) {
			throw new RuntimeException( 'conflict' );
		}
		ksort( $tracks, SORT_NUMERIC );
		$track_hashes = array();
		foreach ( $tracks as $id ) {
			$track = $this->one( 'iarf_lms_media_tracks', 'id', $id, $lock );
			if ( $this->positive_id( $track['course_id'] ?? null ) !== $identity['course_id'] ) {
				throw new RuntimeException( 'conflict' );
			}
			$track_hashes[] = $this->row_hash( $track );
		}
		return $this->witness_hash( 'source_container_v1', array( $hashes, $track_hashes ) );
	}

	/**
	 * Compare JSON values lexically without losing object/array identity, duplicate
	 * keys or numeric precision. Noncanonical numeric spellings fail closed.
	 *
	 * @param string $json Valid JSON.
	 * @return array Tokens with decoded string values; numbers remain exact.
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	private function json_tokens( string $json ): array {
		$tokens = array();
		$offset = 0;
		$length = strlen( $json );
		while ( $offset < $length ) {
			if ( 1 !== preg_match( '/\G\s*("(?:[^"\\\\]|\\\\.)*"|[{}\[\]:,]|true|false|null|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)\s*/s', $json, $match, 0, $offset ) ) {
				throw new RuntimeException( 'conflict' );
			}
			$token    = $match[1];
			$tokens[] = '"' === $token[0] ? array( 'string', json_decode( $token, false, 512, JSON_THROW_ON_ERROR ) ) : array( 'literal', $token );
			$offset  += strlen( $match[0] );
		}
		return $tokens;
	}

	/**
	 * Reprove item preimages, allowed metadata changes and reciprocal hashes.
	 *
	 * @param array $item Current full row.
	 * @param array $row Plan row.
	 * @param int   $actor Actor.
	 * @param bool  $lock Locking reads.
	 * @return string
	 * @throws RuntimeException On finite evidence or authority refusal.
	 */
	private function prove( array $item, array $row, int $actor, bool $lock ): string {
		$field            = $this->field();
		$before           = $item;
		$before[ $field ] = $row[ 'before_' . $field ];
		$after            = $before;
		if ( $this->aliases ) {
			$versions = $this->alias_evidence( $item, $row, $lock, $row['before_youtube_id'] );
			if ( $versions !== $row['versions_hash'] ) {
				throw new RuntimeException( 'conflict' );
			}
			$after[ $field ] = null;
		} else {
			$after[ $field ] = $this->patch( $before, $row );
		}
		if ( $after[ $field ] !== $row[ 'after_' . $field ] || $this->row_hash( $before ) !== $row['before_item_hash'] || $this->row_hash( $after ) !== $row['after_item_hash'] ) {
			throw new RuntimeException( 'conflict' );
		}
		$evidence = $this->binding( $row, $actor, $lock );
		if ( $evidence['course_hash'] !== $row['course_hash'] || $evidence['binding_hash'] !== $row['binding_hash'] ) {
			throw new RuntimeException( 'conflict' );
		}
		if ( $item === $before ) {
			return 'before';
		}
		if ( $item === $after ) {
			return 'after';
		}
		throw new RuntimeException( 'conflict' );
	}

	/**
	 * Require current paired Library facts and storage-lock dependencies.
	 *
	 * @throws RuntimeException When the paired current runtime is unavailable.
	 */
	private function require_alias_dependencies(): void {
		global $wpdb;
		if ( $wpdb !== $this->database ) {
			throw new RuntimeException( 'unavailable' );
		}
		$instance = $this->required_callable( array( 'Free_Library_Database', 'instance' ) );
		$library  = $instance();
		$tables   = $this->required_callable( array( $library, 'get_table_name' ) );
		if ( $tables( 'items' ) !== $this->table( 'free_library_items' ) || $tables( 'item_versions' ) !== $this->table( 'free_library_item_versions' ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		$this->required_callable( array( 'Free_Library_Media_Storage_Migration', 'acquire_item_storage_lock' ) );
		$this->required_callable( array( 'Free_Library_Media_Storage_Migration', 'release_item_storage_lock' ) );
		$this->required_callable( array( $this->alias_facts(), 'inspect' ) );
	}

	/**
	 * Construct only the fixed optional paired Library facts service.
	 *
	 * @return object Native current facts service.
	 * @throws RuntimeException When the actual paired class is absent.
	 */
	private function alias_facts(): object {
		if ( ! class_exists( 'Free_Library_YouTube_Alias_Retirement' ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		return new Free_Library_YouTube_Alias_Retirement();
	}

	/**
	 * Reprove canonical markers, current facts and the complete original census.
	 *
	 * @param array       $item Current full item row.
	 * @param array       $identity Exact reciprocal identity.
	 * @param bool        $lock Current locked proof.
	 * @param string|null $original Literal original alias, including inverse/replay.
	 * @return string Complete ordered version digest.
	 * @throws RuntimeException On finite unavailable, conflict or conversion debt.
	 */
	private function alias_evidence( array $item, array $identity, bool $lock, ?string $original ): string {
		$this->require_alias_dependencies();
		if ( ! array_key_exists( 'youtube_id', $item ) || ( null !== $item['youtube_id'] && ! is_string( $item['youtube_id'] ) ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		if ( 'source_container' === $identity['entity_type'] ) {
			$this->container( $item, $identity );
		} elseif ( $this->patch( $item, $identity ) !== $item['extra_data'] ) {
			throw new RuntimeException( 'conflict' );
		}
		$facts    = $this->alias_facts();
		$inspect  = $this->required_callable( array( $facts, 'inspect' ) );
		$versions = $this->versions( $identity['item_id'], $lock );
		$hashes   = array_map( array( $this, 'row_hash' ), $versions );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Ordered native type-preserving full-row digests are private evidence.
		$digest = hash( 'sha256', json_encode( $hashes, JSON_THROW_ON_ERROR ) );
		if ( isset( $identity['versions_hash'] ) && $digest !== $identity['versions_hash'] ) {
			throw new RuntimeException( 'conflict' );
		}
		$current = $inspect( $identity['item_id'], $lock );
		if ( is_wp_error( $current ) ) {
			throw new RuntimeException( 'library_youtube_conversion_required' === $current->get_error_code() ? 'conversion_required' : 'unavailable' );
		}
		if ( $current !== $item['youtube_id'] ) {
			throw new RuntimeException( 'conflict' );
		}
		if ( null !== $original ) {
			if ( in_array( strtolower( trim( $original ) ), array( '', '0', 'null', 'undefined' ), true ) ) {
				throw new RuntimeException( 'conversion_required' );
			}
			$matched = false;
			foreach ( $versions as $version ) {
				if ( in_array( $version['__fl_eligible'], array( 1, '1' ), true ) && 'youtube' === $version['source_type'] && 'ready' === $version['readiness_status'] && in_array( $version['version_role'], array( 'main', 'dub' ), true ) && $version['source_value'] === $original ) {
					$matched = true;
				}
			}
			if ( ! $matched ) {
				throw new RuntimeException( 'conversion_required' );
			}
		}
		return $digest;
	}

	/**
	 * Suppress raw SQL diagnostics while retaining native outcome evidence.
	 *
	 * @param string $query Prepared fixed SQL.
	 * @return mixed Native driver result.
	 * @throws RuntimeException On malformed diagnostic-suppression state.
	 */
	private function native_query( string $query ): mixed {
		$suppress = $this->required_callable( array( $this->database, 'suppress_errors' ) );
		$previous = $suppress( true );
		if ( ! is_bool( $previous ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		try {
			$result = $this->database->query( $query );
			if ( ! $this->clean_diagnostic() ) {
				throw new RuntimeException( 'unavailable' );
			}
			return $result;
		} finally {
			if ( ! is_bool( $suppress( $previous ) ) ) {
				throw new RuntimeException( 'unavailable' );
			}
		}
	}

	/**
	 * Read a bounded native result, checking count, rows and actual diagnostics.
	 *
	 * @param string $sql Fixed prepared SQL.
	 * @param array  $values Typed bindings.
	 * @param int    $maximum Maximum native row count.
	 * @return list<array<array-key, mixed>> Full raw rows without type coercion.
	 * @throws RuntimeException On malformed driver evidence.
	 */
	private function native_rows( string $sql, array $values, int $maximum ): array {
		$query    = $this->prepare( $sql, $values );
		$suppress = $this->required_callable( array( $this->database, 'suppress_errors' ) );
		$previous = $suppress( true );
		if ( ! is_bool( $previous ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		try {
			$this->database->last_error = '';
			$count                      = $this->database->query( $query );
			$properties                 = get_object_vars( $this->database );
			$rows                       = $properties['last_result'] ?? null;
			if ( ! is_int( $count ) || $count < 0 || $count > $maximum || ! $this->clean_diagnostic() || ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) !== $count ) {
				throw new RuntimeException( 'unavailable' );
			}
			$result = array();
			foreach ( $rows as $row ) {
				if ( ! $row instanceof stdClass || stdClass::class !== get_class( $row ) ) {
					throw new RuntimeException( 'unavailable' );
				}
				$result[] = $this->raw_row( get_object_vars( $row ) );
			}
			return $result;
		} finally {
			if ( ! is_bool( $suppress( $previous ) ) ) {
				throw new RuntimeException( 'unavailable' );
			}
		}
	}

	/**
	 * Admit bounded canonical native quota integers without coercing diagnostics.
	 *
	 * @param mixed $value Native quota field.
	 * @return int
	 * @throws RuntimeException On malformed or overflowing quota evidence.
	 */
	private function quota_integer( mixed $value ): int {
		if ( is_int( $value ) && $value >= 0 ) {
			return $value;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^(0|[1-9][0-9]*)$/D', $value ) && (string) (int) $value === $value ) {
			return (int) $value;
		}
		throw new RuntimeException( 'unavailable' );
	}

	/**
	 * Bind the complete ordered version census after checked quota admission.
	 *
	 * @param int  $item_id Exact item identity.
	 * @param bool $lock Current locked proof.
	 * @return list<array<array-key, mixed>> Full versions including native computed eligibility.
	 * @throws RuntimeException On quota, shape or native-read failure.
	 */
	private function versions( int $item_id, bool $lock ): array {
		$table = $this->table( 'free_library_item_versions' );
		$quota = $this->native_rows( 'SELECT COUNT(*) AS version_count, COALESCE(SUM(COALESCE(OCTET_LENGTH(source_value),0)+COALESCE(OCTET_LENGTH(source_metadata),0)+COALESCE(OCTET_LENGTH(original_filename),0)),0) AS text_bytes FROM %i WHERE item_id=%d' . ( $lock ? ' FOR UPDATE' : '' ), array( $table, $item_id ), 1 );
		if ( 1 !== count( $quota ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		$quota_keys = array_keys( $quota[0] );
		sort( $quota_keys, SORT_STRING );
		if ( array( 'text_bytes', 'version_count' ) !== $quota_keys ) {
			throw new RuntimeException( 'unavailable' );
		}
		$count = $this->quota_integer( $quota[0]['version_count'] );
		$bytes = $this->quota_integer( $quota[0]['text_bytes'] );
		if ( $count > 100 || $bytes > 1048576 ) {
			throw new RuntimeException( 'unavailable' );
		}
		$rows = $this->native_rows( "SELECT v.*, (source_type='youtube' AND version_role IN ('main','dub') AND readiness_status='ready' AND LOWER(TRIM(source_value)) NOT IN ('','0','null','undefined')) AS __fl_eligible FROM %i v WHERE item_id=%d ORDER BY id ASC LIMIT 101" . ( $lock ? ' FOR UPDATE' : '' ), array( $table, $item_id ), 101 );
		if ( count( $rows ) !== $count ) {
			throw new RuntimeException( 'conflict' );
		}
		$previous     = 0;
		$actual_bytes = 0;
		foreach ( $rows as $row ) {
			$id = $this->positive_id( $row['id'] ?? null );
			if ( $id <= $previous || $this->positive_id( $row['item_id'] ?? null ) !== $item_id ) {
				throw new RuntimeException( 'conflict' );
			}
			$previous = $id;
			foreach ( array( 'source_type', 'source_value', 'version_role', 'source_metadata', 'original_filename' ) as $key ) {
				if ( ! array_key_exists( $key, $row ) || ( null !== $row[ $key ] && ! is_string( $row[ $key ] ) ) ) {
					throw new RuntimeException( 'unavailable' );
				}
			}
			if ( ! is_string( $row['readiness_status'] ?? null ) || ! array_key_exists( '__fl_eligible', $row ) || ! in_array( $row['__fl_eligible'], array( null, 0, 1, '0', '1' ), true ) ) {
				throw new RuntimeException( 'unavailable' );
			}
			$actual_bytes += strlen( $row['source_value'] ?? '' ) + strlen( $row['source_metadata'] ?? '' ) + strlen( $row['original_filename'] ?? '' );
		}
		if ( $actual_bytes !== $bytes ) {
			throw new RuntimeException( 'conflict' );
		}
		return $rows;
	}

	/**
	 * Require the only permitted postcommit cache integration.
	 *
	 * @throws RuntimeException When the permitted cache integration is absent.
	 */
	private function require_cache(): void {
		if ( ! $this->callable_available( 'free_library_bump_public_cache_version' ) ) {
			throw new RuntimeException( 'unavailable' );
		}
	}

	/**
	 * Return a finite operation receipt without private row data.
	 *
	 * @param string $status Status.
	 * @param int    $selected Count.
	 * @param int    $changed Count.
	 * @param bool   $cache Cache refreshed.
	 * @param bool   $committed Owned commit.
	 * @return array
	 */
	private function summary( string $status, int $selected, int $changed, bool $cache, bool $committed ): array {
		return array(
			'status'            => $status,
			'selected_count'    => $selected,
			'changed_count'     => $changed,
			'verified_readback' => true,
			'cache_refreshed'   => $cache,
			'committed'         => $committed,
		);
	}

	/**
	 * Map an internal exception to a finite safe refusal.
	 *
	 * @param Throwable $error Internal failure.
	 * @return WP_Error
	 */
	private function failure( Throwable $error ): WP_Error {
		$codes = $this->aliases ? array( 'forbidden', 'invalid', 'conflict', 'conversion_required' ) : array( 'forbidden', 'invalid', 'conflict' );
		$code  = $error instanceof RuntimeException && in_array( $error->getMessage(), $codes, true ) ? $error->getMessage() : 'unavailable';
		return $this->error( $code );
	}

	/**
	 * Observe a callable at the optional runtime boundary.
	 *
	 * @param mixed $provider Fixed internal provider name.
	 * @return bool
	 */
	private function callable_available( $provider ): bool {
		return is_callable( $provider );
	}

	/**
	 * Hold a native-verified callable for a fixed optional runtime provider.
	 *
	 * @param mixed $provider Fixed internal provider name.
	 * @return callable
	 * @throws RuntimeException When the actual provider is unavailable.
	 */
	private function required_callable( mixed $provider ): callable {
		if ( ! is_callable( $provider ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		return $provider;
	}

	/**
	 * Read the actual public driver diagnostic, including malformed properties.
	 *
	 * @return bool
	 */
	private function clean_diagnostic(): bool {
		$properties = get_object_vars( $this->database );
		return '' === ( $properties['last_error'] ?? null );
	}

	/**
	 * Admit a raw ARRAY_A row without trusting the driver's PHPDoc shape.
	 *
	 * @param mixed $row Actual database result row.
	 * @return array<array-key, mixed>
	 * @throws RuntimeException On a malformed or unrepresentable row.
	 */
	private function raw_row( $row ): array {
		if ( ! is_array( $row ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		$this->row_hash( $row );
		return $row;
	}

	/**
	 * Construct a fixed public-safe error and finite status data.
	 *
	 * @param string $code Finite code.
	 * @return WP_Error
	 */
	private function error( string $code ): WP_Error {
		$messages = array(
			'forbidden'           => 'Marker maintenance is not authorized.',
			'invalid'             => 'The marker maintenance request is invalid.',
			'conflict'            => 'Marker maintenance evidence no longer matches.',
			'unavailable'         => 'Marker maintenance is unavailable.',
			'commit_unknown'      => 'Marker maintenance commit requires reconciliation.',
			'rollback_unverified' => 'Marker maintenance rollback could not be verified.',
			'cache_pending'       => 'Marker maintenance committed; cache refresh is pending.',
		);
		if ( $this->aliases ) {
			$messages                        = array_map( static fn ( string $message ): string => str_replace( array( 'Marker maintenance', 'marker maintenance' ), array( 'YouTube alias retirement', 'YouTube alias retirement' ), $message ), $messages );
			$messages['conversion_required'] = 'The YouTube alias requires explicit conversion.';
		}
		$statuses = array(
			'conversion_required' => 409,
			'forbidden'           => 403,
			'invalid'             => 400,
			'conflict'            => 409,
		);
		$data     = array( 'status' => $statuses[ $code ] ?? 503 );
		if ( in_array( $code, array( 'commit_unknown', 'rollback_unverified' ), true ) ) {
			$data['reconciliation_required'] = true;
			$data['committed']               = 'unknown';
		}
		if ( 'cache_pending' === $code ) {
			$data['committed'] = true;
		}
		return new WP_Error( $code, $messages[ $code ], $data );
	}
}
