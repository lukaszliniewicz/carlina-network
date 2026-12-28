<?php
/**
 * SQL-aware owned alias retirement faults with actual paired facts/classifier.
 *
 * @package IARF_Network_Tests
 *
 * phpcs:disable WordPress.Files.FileName, Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile.MultipleFound -- One isolated acceptance harness.
 * phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Fixed paired WordPress translation helper signature.
 * phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI-only finite synthetic assertion receipts.
 * phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Disposable synthetic current connection only.
 */

declare(strict_types=1);

define( 'IARF_MARKER_FIXTURE_LIBRARY_ONLY', true );
require_once __DIR__ . '/lms_library_marker_maintenance_test.php';

/**
 * Preserve finite translated Library fixture messages.
 *
 * @param string $text Message.
 * @param string $domain Translation domain.
 * @return string
 */
function __( string $text, string $domain ): string {
	return $text;
}

$alias_library_root = getenv( 'IARF_FREE_LIBRARY_ROOT' );
if ( ! is_string( $alias_library_root ) || '' === $alias_library_root ) {
    fwrite( STDERR, "Owned alias retirement needs IARF_FREE_LIBRARY_ROOT, the Library checkout.\n" );
    exit( 1 );
}
$alias_mode         = $argv[1] ?? '';
if ( 'database_missing' !== $alias_mode ) {
	require_once $alias_library_root . '/free-library/includes/class-free-library-database.php';
}
if ( 'facts_missing' !== $alias_mode ) {
	require_once $alias_library_root . '/free-library/includes/core/class-free-library-youtube-alias-retirement.php';
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-youtube-alias-retirement-service.php';

if ( 'storage_missing' !== $alias_mode ) {
	/** Finite storage integration stand-in records successful scopes and release. */
	final class Free_Library_Media_Storage_Migration {
		/**
		 * Held scopes.
		 *
		 * @var array
		 */
		public static array $held = array();
		/**
		 * Acquisition/release events.
		 *
		 * @var array
		 */
		public static array $events = array();
		/**
		 * Acquire only the exact item and zero timeout.
		 *
		 * @param int $id Item.
		 * @param int $timeout Timeout.
		 * @return mixed Exact success or synthetic unhealthy dependency.
		 */
		public static function acquire_item_storage_lock( $id, $timeout ) {
			marker_assert( 0 === $timeout, 'Nonzero lock wait' );
			self::$events[] = array( 'acquire', $id );
			if ( ( $GLOBALS['wpdb']->options['storage_busy'] ?? 0 ) === $id ) {
				return new WP_Error( 'storage_busy', 'Finite contention' );
			}
			if ( ! empty( $GLOBALS['wpdb']->options['storage_malformed'] ) ) {
				return 1;
			}
			self::$held[] = $id;
			return true;
		}
		/**
		 * Release only a successfully acquired scope.
		 *
		 * @param int $id Item.
		 * @throws RuntimeException On the isolated synthetic release fault.
		 */
		public static function release_item_storage_lock( $id ): void {
			marker_assert( in_array( $id, self::$held, true ), 'Released unacquired storage' );
			self::$events[] = array( 'release', $id );
			self::$held     = array_values( array_diff( self::$held, array( $id ) ) );
			if ( ! empty( $GLOBALS['wpdb']->options['release_throw'] ) ) {
				throw new RuntimeException( 'Synthetic release fault' );
			}
		}
	}

}

/** Synthetic current wpdb adds native bounded census and literal alias writes. */
class IARF_YouTube_Alias_Test_DB extends wpdb {
	/**
	 * Current native SQL results.
	 *
	 * @var array
	 */
	public array $last_result = array();
	/**
	 * Native proof query records.
	 *
	 * @var array
	 */
	public array $native_reads = array();
	/**
	 * Execute actual fixed alias SQL without emulating application decisions.
	 *
	 * @param string $query Prepared statement.
	 * @return mixed Native row count/control outcome.
	 * @throws RuntimeException On a fixed synthetic native fault.
	 */
	public function query( string $query ) {
		if ( ( str_starts_with( $query, 'SELECT ' ) && ! str_starts_with( $query, 'SELECT @@' ) ) || str_starts_with( $query, 'SHOW ' ) ) {
			$prepared             = $this->consume( $query );
			$this->native_reads[] = $prepared;
			$this->last_error     = '';
			$sql                  = $prepared['sql'];
			$bindings             = $prepared['bindings'];
			$rows                 = array();
			if ( "SHOW COLUMNS FROM %i WHERE Field = 'youtube_id'" === $sql ) {
				if ( array( 'wp_free_library_items' ) !== $bindings ) {
					throw new RuntimeException( 'Unexpected alias native SHOW bindings' );
				}
				$rows = array( array( 'Field' => 'youtube_id' ) );
			} elseif ( str_starts_with( $sql, 'SELECT * FROM %i' ) ) {
				list( $table, $field, $id ) = $bindings;
				$rows                       = array_values( array_filter( $this->tables[ $table ], static fn ( array $row ): bool => isset( $row[ $field ] ) && (string) $row[ $field ] === (string) $id ) );
				$rows                       = array_slice( $rows, 0, 2 );
				if ( ! empty( $this->options['readback_wrong'] ) && $this->writes > 0 && 'wp_free_library_items' === $table && $rows ) {
					$rows[0]['youtube_id'] = 'incorrect-readback';
				}
			} elseif ( str_contains( $sql, 'INNER JOIN %i v ON v.id=s.library_version_id' ) ) {
				list( $table, $version_table, $id ) = $bindings;
				$sources                            = array_values(
					array_filter(
						$this->tables[ $table ],
						function ( array $row ) use ( $version_table, $id ): bool {
							$version = $this->tables[ $version_table ][ $row['library_version_id'] ] ?? null;
							return null !== $version && (string) $version['item_id'] === (string) $id;
						}
					)
				);
				usort( $sources, static fn ( array $left, array $right ): int => (int) $left['id'] <=> (int) $right['id'] );
				if ( str_starts_with( $sql, 'SELECT COUNT(*)' ) ) {
					$bytes = array_sum( array_map( static fn ( array $row ): int => ( is_string( $row['source_url'] ?? null ) ? strlen( $row['source_url'] ) : 0 ) + ( is_string( $row['provider_ref'] ?? null ) ? strlen( $row['provider_ref'] ) : 0 ), $sources ) );
					$rows  = array(
						array(
							'source_count' => (string) count( $sources ),
							'text_bytes'   => (string) $bytes,
						),
					);
					if ( ! empty( $this->options['source_bytes_mismatch'] ) ) {
						$rows[0]['text_bytes'] = (string) ( $bytes + 1 );
					}
					if ( ! empty( $this->options['source_quota_malformed'] ) ) {
						$rows[0]['source_count'] = true;
					}
				} else {
					$rows = array_slice( $sources, 0, 101 );
					if ( ! empty( $this->options['source_count_mismatch'] ) ) {
						array_pop( $rows );
					}
					if ( ! empty( $this->options['source_reverse'] ) ) {
						$rows = array_reverse( $rows );
					}
					if ( ! empty( $this->options['source_version_echo'] ) ) {
						$rows[0]['library_version_id'] = '999';
					}
				}
			} elseif ( str_starts_with( $sql, 'SELECT COUNT(*)' ) || str_starts_with( $sql, 'SELECT v.*' ) ) {
				list( $table, $id ) = $bindings;
				$versions           = array_values( array_filter( $this->tables[ $table ], static fn ( array $row ): bool => (string) $row['item_id'] === (string) $id ) );
				usort( $versions, static fn ( array $left, array $right ): int => (int) $left['id'] <=> (int) $right['id'] );
				if ( str_starts_with( $sql, 'SELECT COUNT(*)' ) ) {
					$bytes = array_sum( array_map( static fn ( array $row ): int => strlen( $row['source_value'] ?? '' ) + strlen( $row['source_metadata'] ?? '' ) + strlen( $row['original_filename'] ?? '' ), $versions ) );
					$rows  = array(
						array(
							'version_count' => (string) count( $versions ),
							'text_bytes'    => (string) $bytes,
						),
					);
					if ( ! empty( $this->options['quota_malformed'] ) ) {
						$rows[0]['version_count'] = true;
					}
				} else {
					foreach ( array_slice( $versions, 0, 101 ) as $version ) {
						// Deliberately approximate SQL's common insensitive collation.
						$version['__fl_eligible'] = $this->eligible( $version ) ? '1' : '0';
						$rows[]                   = $version;
					}
					if ( ! empty( $this->options['version_count_mismatch'] ) ) {
						array_pop( $rows );
					}
					if ( ! empty( $this->options['version_reverse'] ) ) {
						$rows = array_reverse( $rows );
					}
					if ( ! empty( $this->options['version_echo'] ) && $rows ) {
						$rows[0]['item_id'] = '999';
					}
				}
			} elseif ( str_starts_with( $sql, 'SELECT id, youtube_id' ) ) {
				list( $table, $id ) = $bindings;
				$item               = $this->tables[ $table ][ $id ];
				$alias              = $item['youtube_id'];
				$rows               = array(
					array(
						'id'                => $item['id'],
						'youtube_id'        => $alias,
						'__fl_legacy_valid' => null === $alias ? null : ( in_array( strtolower( trim( $alias ) ), array( '', '0', 'null', 'undefined' ), true ) ? '0' : '1' ),
					),
				);
			} elseif ( str_starts_with( $sql, 'SELECT id, item_id, source_type' ) ) {
				list( $table, $id, $alias ) = $bindings;
				foreach ( $this->tables[ $table ] as $version ) {
					if ( (string) $version['item_id'] === (string) $id && $version['source_value'] === $alias && $this->eligible( $version ) ) {
						$rows[] = array_intersect_key( $version, array_flip( array( 'id', 'item_id', 'source_type', 'source_value', 'version_role', 'readiness_status' ) ) );
						break;
					}
				}
			} else {
				throw new RuntimeException( 'Unexpected alias native query' );
			}
			$this->last_result = array_map( static fn ( array $row ): object => (object) $row, $rows );
			if ( ! empty( $this->options['native_diagnostic'] ) || ( $this->options['read_fault_after_write'] ?? -1 ) === $this->writes ) {
				$this->last_error = 'private native SQL diagnostic';
			}
			if ( ! empty( $this->options['native_throw'] ) ) {
				throw new RuntimeException( 'private native SQL throw' );
			}
			if ( ! empty( $this->options['native_shape'] ) ) {
				$this->last_result = array( array( 'malformed' => true ) );
			}
			return ! empty( $this->options['native_count'] ) ? true : count( $rows );
		}
		if ( str_starts_with( $query, 'UPDATE ' ) && str_contains( $query, 'youtube_id' ) ) {
			$prepared = $this->consume( $query );
			marker_assert( $this->transaction_open && array( 101, 102, 103 ) === Free_Library_Media_Storage_Migration::$held, 'Unowned or unlocked alias write' );
			++$this->writes;
			if ( ( $this->options['write_throw'] ?? -1 ) === $this->writes ) {
				throw new RuntimeException( 'synthetic write throw' );
			}
			if ( ( $this->options['write_false'] ?? -1 ) === $this->writes ) {
				return false;
			}
			if ( str_contains( $prepared['sql'], 'SET youtube_id = NULL' ) ) {
				list( $table, $id, $before ) = $prepared['bindings'];
				$target                      = null;
			} else {
				list( $table, $target, $id ) = $prepared['bindings'];
				$before                      = null;
			}
			$result = 0;
			if ( empty( $this->options['write_zero'] ) && $this->tables[ $table ][ $id ]['youtube_id'] === $before ) {
				$this->tables[ $table ][ $id ]['youtube_id'] = $target;
				$result                                      = 1;
			}
			if ( ( $this->options['write_diagnostic'] ?? -1 ) === $this->writes ) {
				$this->last_error = 'private write diagnostic';
			}
			if ( ! empty( $this->options['version_drift_after_write'] ) ) {
				$this->tables['wp_free_library_item_versions'][201]['original_filename'] = 'drift';
			}
			foreach ( array(
				'source' => 'wp_iarf_lms_media_sources',
				'track'  => 'wp_iarf_lms_media_tracks',
			) as $kind => $table ) {
				if ( ! empty( $this->options[ $kind . '_drift_after_write' ] ) ) {
					$this->tables[ $table ][ 'source' === $kind ? 401 : 301 ]['readiness_status'] = 'draft';
				}
			}
			return $result;
		}
		return parent::query( $query );
	}
	/**
	 * Emulate insensitive SQL flags, requiring application literal proofs.
	 *
	 * @param array $row Version.
	 * @return bool
	 */
	private function eligible( array $row ): bool {
		return 'youtube' === strtolower( $row['source_type'] ?? '' ) && in_array( strtolower( $row['version_role'] ?? '' ), array( 'main', 'dub' ), true ) && 'ready' === strtolower( $row['readiness_status'] ?? '' ) && ! in_array( strtolower( trim( $row['source_value'] ?? '' ) ), array( '', '0', 'null', 'undefined' ), true );
	}
}

/**
 * Build complete canonical reciprocal identities and unchanged version rows.
 *
 * @param array $options Fault controls.
 * @return array
 */
function alias_fixture( array $options = array() ): array {
	list( $base, $marker, $selection ) = marker_fixture();
	$marker_plan                       = marker_plan( $marker, $selection );
	$db                                = new IARF_YouTube_Alias_Test_DB( $options );
	$db->tables                        = $base->tables;
	$db->tables['wp_free_library_item_versions']  = array();
	$db->engines['wp_free_library_item_versions'] = 'InnoDB';
	foreach ( $marker_plan['rows'] as $index => $row ) {
		$id = $row['item_id'];
		$db->tables['wp_free_library_items'][ $id ]['extra_data']    = $row['after_extra_data'];
		$db->tables['wp_free_library_items'][ $id ]['youtube_id']    = 'literal-ID' . $index;
		$db->tables['wp_free_library_items'][ $id ]['date_modified'] = '2026-10-07 10:00:00';
		$db->tables['wp_free_library_item_versions'][ 201 + $index ] = array(
			'id'                => (string) ( 201 + $index ),
			'item_id'           => (string) $id,
			'source_type'       => 'youtube',
			'source_value'      => 'literal-ID' . $index,
			'version_role'      => 1 === $index ? 'dub' : 'main',
			'readiness_status'  => 'ready',
			'source_metadata'   => '{"private":"metadata"}',
			'original_filename' => null,
			'is_primary'        => '1',
			'source_version_id' => null,
			'title'             => 'Private version',
		);
	}
	if ( ! empty( $options['root_witness'] ) ) {
		$selection = marker_root_witness( $db, $selection );
		$db->tables['wp_free_library_items'][101]['extra_data'] = str_replace( array( '"lms_entity_id":0', '"lms_source_id":"0"' ), array( '"lms_entity_id":11', '"lms_source_id":11' ), $db->tables['wp_free_library_items'][101]['extra_data'] );
	}
	if ( ! empty( $options['container_witness'] ) ) {
		$selection[0]['entity_type']                              = 'source_container';
		$db->tables['wp_iarf_lms_courses'][11]['library_item_id'] = '0';
		$db->tables['wp_free_library_items'][101]                 = array_replace(
			$db->tables['wp_free_library_items'][101],
			array(
				'slug'        => 'iarf-lms-source-course-11',
				'parent_id'   => '0',
				'author_id'   => '0',
				'status'      => 'draft',
				'visibility'  => 'private',
				'is_unlisted' => '1',
				'extra_data'  => '{ "lms_media_source_container":true,"lms_course_id":11,"lms_sync_mode":"owned","managed_by":"iarf_lms_migration","unrelated":{"fraction":1.0,"empty":{}} }',
			)
		);
		$db->tables['wp_iarf_lms_media_sources']                  = array();
		$db->tables['wp_iarf_lms_media_tracks']                   = array();
		foreach ( array( 401, 402 ) as $id ) {
			$track = $id - 100;
			$db->tables['wp_iarf_lms_media_sources'][ $id ]   = array(
				'id'                 => (string) $id,
				'track_id'           => (string) $track,
				'library_version_id' => '201',
				'source_url'         => 'synthetic-source',
				'provider_ref'       => null,
				'readiness_status'   => 'ready',
			);
			$db->tables['wp_iarf_lms_media_tracks'][ $track ] = array(
				'id'               => (string) $track,
				'course_id'        => '11',
				'readiness_status' => 'ready',
			);
		}
	}
	$GLOBALS['wpdb'] = $db;
	if ( class_exists( 'Free_Library_Media_Storage_Migration', false ) ) {
		Free_Library_Media_Storage_Migration::$held   = array();
		Free_Library_Media_Storage_Migration::$events = array();
	}
	return array( $db, new IARF_LMS_Library_YouTube_Alias_Retirement_Service( $db ), $selection );
}

if ( defined( 'IARF_ALIAS_FIXTURE_LIBRARY_ONLY' ) && IARF_ALIAS_FIXTURE_LIBRARY_ONLY ) {
	return;
}

if ( '' !== $alias_mode ) {
	list( $db, $service, $selection ) = alias_fixture();
	$result                           = $service->plan( $selection, 7, 'https://example.org' );
	if ( 'cache_missing' === $alias_mode ) {
		$result = $service->apply( $result, 7 );
	}
	marker_error( $result, 'unavailable' );
	marker_assert( 0 === $db->writes && ! iarf_lifecycle_tx_has_transaction_control( $db->query_names( 'query' ) ), 'Missing dependencies controlled database' );
	echo "PASS missing alias dependency\n";
	exit( 0 );
}

$tests   = array();
$tests[] = iarf_lifecycle_tx_case(
	'exact_three_kinds_replay_inverse_and_null_noop',
	static function (): void {
		list( $db, $service, $selection ) = alias_fixture();
		$before                           = $db->tables;
		$plan                             = marker_plan( $service, array_reverse( $selection ) );
		marker_assert( 'lms_owned_youtube_alias_retirement' === $plan['family'] && 101 === $plan['rows'][0]['item_id'], 'Family/order' );
		marker_assert( ! iarf_lifecycle_tx_has_transaction_control( $db->query_names( 'query' ) ) && ! Free_Library_Media_Storage_Migration::$events, 'Plan controls/locks' );
		marker_error( $service->verify( $plan, 7 ), 'conflict' );
		marker_assert( 'applied' === $service->apply( $plan, 7 )['status'] && 5 === count( $db->admission_queries[0]['bindings'] ), 'Apply footprint' );
		$after = $before;
		foreach ( $selection as $identity ) {
			$after['wp_free_library_items'][ $identity['item_id'] ]['youtube_id'] = null;
		}
		marker_assert( $after === $db->tables && ! Free_Library_Media_Storage_Migration::$held, 'Alias-only write or leaked storage' );
		$writes = $db->writes;
		marker_assert( 'already_applied' === $service->apply( $plan, 7 )['status'] && $writes === $db->writes, 'Replay wrote' );
		marker_assert( is_array( $service->verify( $plan, 7 ) ), 'Forward verify' );
		marker_assert( 'restored' === $service->apply( $plan, 7, true )['status'] && $before === $db->tables, 'Inverse exactness' );
		marker_assert( 'already_restored' === $service->apply( $plan, 7, true )['status'], 'Inverse replay' );
		marker_assert( is_array( $service->verify( $plan, 7, true ) ), 'Inverse verify' );
		$db->tables['wp_free_library_items'][101]['youtube_id'] = null;
		unset( $db->tables['wp_free_library_item_versions'][201] );
		$noop = marker_plan( $service, $selection );
		marker_assert( null === $noop['rows'][0]['before_youtube_id'] && 2 === $service->apply( $noop, 7 )['changed_count'], 'Null noop fabricated counterpart' );
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'literal_sentinel_bare_ineligible_and_collation_debt',
	static function (): void {
		foreach ( array( '', '0', ' null ', 'UNDEFINED' ) as $alias ) {
			list( $db, $service, $selection )                       = alias_fixture();
			$db->tables['wp_free_library_items'][101]['youtube_id'] = $alias;
			marker_error( $service->plan( $selection, 7, 'https://example.org' ), 'conversion_required' );
		}
		foreach ( array(
			'source_type'      => 'YouTube',
			'version_role'     => 'MAIN',
			'readiness_status' => 'READY',
			'source_value'     => 'LITERAL-ID0',
		) as $field => $value ) {
			list( $db, $service, $selection )                           = alias_fixture();
			$db->tables['wp_free_library_item_versions'][201][ $field ] = $value;
			marker_error( $service->plan( $selection, 7, 'https://example.org' ), 'conversion_required' );
		}
		foreach ( array(
			'source_type'      => 'url',
			'version_role'     => 'caption',
			'readiness_status' => 'pending',
		) as $field => $value ) {
			list( $db, $service, $selection )                           = alias_fixture();
			$db->tables['wp_free_library_item_versions'][201][ $field ] = $value;
			marker_error( $service->plan( $selection, 7, 'https://example.org' ), 'conversion_required' );
		}
		list( $db, $service, $selection ) = alias_fixture();
		unset( $db->tables['wp_free_library_item_versions'][201] );
		marker_error( $service->plan( $selection, 7, 'https://example.org' ), 'conversion_required' );
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'schema_family_sorting_and_authority_refusal',
	static function (): void {
		list( $db, $service, $selection ) = alias_fixture();
		$plan                             = marker_plan( $service, $selection );
		foreach ( array(
			'family'    => 'lms_owned_identity_markers',
			'schema'    => '1',
			'extension' => true,
		) as $field => $value ) {
			$bad           = $plan;
			$bad[ $field ] = $value;
			marker_error( $service->apply( $bad, 7 ), 'invalid' );
		}
		foreach ( array(
			'after_youtube_id'  => 'replacement',
			'before_youtube_id' => 1,
			'versions_hash'     => str_repeat( 'A', 64 ),
			'before_extra_data' => '{}',
		) as $field => $value ) {
			$bad                      = $plan;
			$bad['rows'][0][ $field ] = $value;
			marker_error( $service->apply( $bad, 7 ), 'invalid' );
		}
		$bad         = $plan;
		$bad['rows'] = array_reverse( $bad['rows'] );
		marker_error( $service->apply( $bad, 7 ), 'invalid' );
		$bad            = $plan;
		$bad['rows'][1] = $bad['rows'][0];
		marker_error( $service->apply( $bad, 7 ), 'invalid' );
		marker_error( ( new IARF_LMS_Library_Marker_Maintenance_Service( $db ) )->apply( $plan, 7 ), 'invalid' );
		$bad                  = $plan;
		$bad['expected_home'] = 'foreign';
		marker_error( $service->apply( $bad, 7 ), 'forbidden' );
		$GLOBALS['marker_actor'] = 8;
		marker_error( $service->apply( $plan, 7 ), 'forbidden' );
		$GLOBALS['marker_actor'] = 7;
		$GLOBALS['marker_admin'] = false;
		marker_error( $service->apply( $plan, 7 ), 'forbidden' );
		$GLOBALS['marker_admin'] = true;
		$GLOBALS['wpdb']         = new wpdb();
		marker_error( $service->apply( $plan, 7 ), 'unavailable' );
		marker_assert( 0 === $db->writes && ! Free_Library_Media_Storage_Migration::$events, 'Malformed request took controls' );
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'whole_preimage_marker_course_binding_version_and_mixed_drift',
	static function (): void {
		foreach ( array( 'title', 'revision', 'date_modified', 'extra_data', 'course', 'binding', 'duplicate_binding', 'version', 'mixed' ) as $drift ) {
			list( $db, $service, $selection ) = alias_fixture();
			$plan                             = marker_plan( $service, $selection );
			if ( 'course' === $drift ) {
				$db->tables['wp_iarf_lms_courses'][11]['published_revision_id'] = '18';
			} elseif ( 'binding' === $drift ) {
				$db->tables['wp_iarf_lms_syllabus'][22]['content'] = 'drift';
			} elseif ( 'duplicate_binding' === $drift ) {
				$db->tables['wp_iarf_lms_syllabus'][99] = $db->tables['wp_iarf_lms_syllabus'][22];
			} elseif ( 'version' === $drift ) {
				$db->tables['wp_free_library_item_versions'][201]['title'] = 'drift';
			} elseif ( 'mixed' === $drift ) {
				$db->tables['wp_free_library_items'][101]['youtube_id'] = null;
			} elseif ( 'extra_data' === $drift ) {
				$db->tables['wp_free_library_items'][101]['extra_data'] = '{"lms_sync_mode":"owned","lms_source_id":11}';
			} else {
				$db->tables['wp_free_library_items'][101][ $drift ] = 'drift';
			}
			$before = $db->tables;
			marker_error( $service->apply( $plan, 7 ), 'conflict' );
			marker_assert( $before === $db->tables && 0 === $db->writes && ! Free_Library_Media_Storage_Migration::$held, 'Drift changed state or leaked locks' );
		}
		list( $db, $service, $selection ) = alias_fixture();
		$extra                            = json_decode( $db->tables['wp_free_library_items'][101]['extra_data'], true );
		$extra['lms_course_id']           = '11';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native type-preserving malformed private fixture.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native type-preserving malformed private fixture.
		$db->tables['wp_free_library_items'][101]['extra_data'] = json_encode( $extra );
		marker_error( $service->plan( $selection, 7, 'https://example.org' ), 'conflict' );
		list( $db, $service, $selection ) = alias_fixture();
		$plan                             = marker_plan( $service, $selection );
		marker_assert( is_array( $service->apply( $plan, 7 ) ), 'Replay fixture apply' );
		$db->tables['wp_free_library_item_versions'][201]['source_value'] = 'other';
		marker_error( $service->apply( $plan, 7 ), 'conflict' );
		marker_error( $service->apply( $plan, 7, true ), 'conflict' );
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'idle_before_storage_contention_and_released_scopes',
	static function (): void {
		foreach ( array( 'active', 'unknown', 'busy', 'malformed' ) as $fault ) {
			list( $db, $service, $selection ) = alias_fixture();
			$plan                             = marker_plan( $service, $selection );
			if ( 'active' === $fault ) {
				$db->transaction_open = true;
			} elseif ( 'unknown' === $fault ) {
				$db->options['autocommit_error'] = 'private unknown connection';
			} elseif ( 'busy' === $fault ) {
				$db->options['storage_busy'] = 102;
			} else {
				$db->options['storage_malformed'] = true;
			}
			marker_error( $service->apply( $plan, 7 ), 'unavailable' );
			marker_assert( 0 === $db->writes && ! Free_Library_Media_Storage_Migration::$held && ! iarf_lifecycle_tx_has_transaction_control( $db->query_names( 'query' ) ), 'Idle/lock refusal controlled transaction' );
			if ( in_array( $fault, array( 'active', 'unknown' ), true ) ) {
				marker_assert( ! Free_Library_Media_Storage_Migration::$events, 'Nonidle took storage locks' );
			}
			if ( 'busy' === $fault ) {
				marker_assert( array( array( 'acquire', 101 ), array( 'acquire', 102 ), array( 'release', 101 ) ) === Free_Library_Media_Storage_Migration::$events, 'Wrong released scopes' );
			}
		}
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'bounded_quota_and_native_count_shape_diagnostics',
	static function (): void {
		foreach ( array( '', 'container_witness' ) as $shape ) {
			foreach ( array( 'native_diagnostic', 'native_count', 'native_shape', 'native_throw', 'quota_malformed', 'version_count_mismatch', 'version_echo' ) as $fault ) {
				list( $db, $service, $selection ) = alias_fixture( '' === $shape ? array() : array( $shape => true ) );
				$db->options[ $fault ]            = true;
				marker_assert( is_wp_error( $service->plan( $selection, 7, 'https://example.org' ) ) && 0 === $db->writes, 'Native fault admitted' );
			}
			foreach ( array( 'count', 'bytes', 'ordering' ) as $fault ) {
				list( $db, $service, $selection ) = alias_fixture( '' === $shape ? array() : array( $shape => true ) );
				if ( 'bytes' === $fault ) {
					$db->tables['wp_free_library_item_versions'][201]['source_metadata'] = str_repeat( 'x', 1048577 );
				} else {
					for ( $id = 300; $id < ( 'count' === $fault ? 401 : 301 ); ++$id ) {
						$db->tables['wp_free_library_item_versions'][ $id ] = array_replace( $db->tables['wp_free_library_item_versions'][201], array( 'id' => (string) $id ) );
					}
					$db->options['version_reverse'] = 'ordering' === $fault;
				}
				marker_assert( is_wp_error( $service->plan( $selection, 7, 'https://example.org' ) ), 'Quota/order admitted' );
				if ( 'ordering' !== $fault ) {
					marker_assert( ! array_filter( $db->native_reads, static fn ( array $read ): bool => str_starts_with( $read['sql'], 'SELECT v.*' ) ), 'Full read preceded quota' );
				}
			}
		}
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'shared_start_write_readback_rollback_commit_cache_matrix',
	static function (): void {
		foreach ( array( '', 'root_witness', 'container_witness' ) as $shape ) {
			foreach ( array(
				array( 'start_throw' => true ),
				array( 'start_result' => false ),
				array( 'schema_diagnostic' => 'private diagnostic' ),
				array( 'omit' => 'free_library_item_versions' ),
				array( 'engine_overrides' => array( 'free_library_item_versions' => 'MyISAM' ) ),
				array( 'write_false' => 1 ),
				array(
					'write_false'   => 1,
					'release_throw' => true,
				),
				array( 'write_throw' => 2 ),
				array( 'write_diagnostic' => 1 ),
				array( 'write_zero' => true ),
				array( 'readback_wrong' => true ),
				array( 'read_fault_after_write' => 3 ),
				array( 'version_drift_after_write' => true ),
				array( 'start_drift' => true ),
				array( 'start_authority_drift' => true ),
			) as $options ) {
				list( $db, $service, $selection ) = alias_fixture( $options + ( '' === $shape ? array() : array( $shape => true ) ) );
				$plan                             = marker_plan( $service, $selection );
				$before                           = $db->tables;
				marker_assert( is_wp_error( $service->apply( $plan, 7 ) ) && $before === $db->tables && ! Free_Library_Media_Storage_Migration::$held && 0 === $GLOBALS['marker_cache'], 'Contained fault changed state/cache or leaked storage' );
			}
		}
		list( $db, $service, $selection ) = alias_fixture(
			array(
				'write_false'            => 1,
				'rollback_result'        => false,
				'rollback_leaves_active' => true,
			)
		);
		$plan                             = marker_plan( $service, $selection );
		marker_error( $service->apply( $plan, 7 ), 'rollback_unverified' );
		marker_assert( ! Free_Library_Media_Storage_Migration::$held, 'Rollback uncertainty leaked storage' );
		list( $db, $service, $selection ) = alias_fixture(
			array(
				'commit_result'        => false,
				'commit_unknown_state' => true,
			)
		);
		$plan                             = marker_plan( $service, $selection );
		marker_error( $service->apply( $plan, 7 ), 'commit_unknown' );
		marker_assert( 3 === $db->writes && ! Free_Library_Media_Storage_Migration::$held && 0 === $GLOBALS['marker_cache'], 'Commit uncertainty hidden or compensated' );
		list( $db, $service, $selection ) = alias_fixture();
		$plan                             = marker_plan( $service, $selection );
		$GLOBALS['marker_cache_throw']    = true;
		marker_error( $service->apply( $plan, 7 ), 'cache_pending' );
		marker_assert( 3 === $db->writes && ! Free_Library_Media_Storage_Migration::$held, 'Cache completion hid committed writes' );
	}
);

$tests[] = iarf_lifecycle_tx_case(
	'missing_database_storage_facts_cache_dependencies',
	static function (): void {
		foreach ( array( 'database_missing', 'storage_missing', 'facts_missing', 'cache_missing' ) as $fault ) {
			$output = array();
			$status = 0;
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Isolated missing-runtime fixture never accesses live data.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $fault ), $output, $status );
			marker_assert( 0 === $status, 'Missing alias dependency subprocess failed' );
		}
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'finite_witness_alias_lifecycle_preserves_metadata_and_references',
	static function (): void {
		foreach ( array( 'root_witness', 'container_witness' ) as $shape ) {
			list( $db, $service, $selection ) = alias_fixture( array( $shape => true ) );
			$before                           = $db->tables;
			if ( 'root_witness' === $shape ) {
				$ordinary                   = $selection;
				$ordinary[0]['entity_type'] = 'course';
				marker_error( $service->plan( $ordinary, 7, 'https://example.org' ), 'conflict' );
			}
			$plan = marker_plan( $service, $selection );
			marker_assert( 'applied' === $service->apply( $plan, 7 )['status'], 'Witness alias apply' );
			$after = $before;
			foreach ( $selection as $identity ) {
				$after['wp_free_library_items'][ $identity['item_id'] ]['youtube_id'] = null;
			}
			marker_assert( $after === $db->tables && ( 'container_witness' === $shape ? 7 : 5 ) === count( $db->admission_queries[0]['bindings'] ), 'Witness changed metadata/references/admission' );
			marker_assert( 'already_applied' === $service->apply( $plan, 7 )['status'] && is_array( $service->verify( $plan, 7 ) ), 'Witness replay/verify' );
			marker_assert( 'restored' === $service->apply( $plan, 7, true )['status'] && $before === $db->tables, 'Witness inverse' );
			marker_assert( 'already_restored' === $service->apply( $plan, 7, true )['status'], 'Witness inverse replay' );
			if ( 'container_witness' === $shape ) {
				$version_seen = false;
				foreach ( $db->native_reads as $read ) {
					if ( str_starts_with( $read['sql'], 'SELECT v.*' ) ) {
						$version_seen = true;
					}
					if ( str_starts_with( $read['sql'], 'SELECT s.*' ) ) {
						marker_assert( $version_seen, 'Pins preceded complete versions' );
					}
				}
			}
		}
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'container_shape_privacy_metadata_primary_claim_and_pin_refusal',
	static function (): void {
		foreach ( array( 'slug', 'parent_id', 'author_id', 'status', 'visibility', 'is_unlisted', 'lms_mode', 'course_string', 'flag', 'manager', 'sync', 'entity_marker', 'json', 'primary', 'missing_track', 'foreign_track', 'missing_version', 'foreign_version', 'zero', 'count', 'bytes', 'rawtype', 'source_id', 'track_id', 'source_quota_malformed', 'source_bytes_mismatch', 'source_count_mismatch', 'source_reverse', 'source_version_echo', 'native_diagnostic', 'native_count', 'native_shape', 'native_throw', 'quota_malformed', 'version_count_mismatch', 'version_echo' ) as $fault ) {
			list( $db, $service, $selection ) = alias_fixture( array( 'container_witness' => true ) );
			if ( in_array( $fault, array( 'slug', 'parent_id', 'author_id', 'status', 'visibility', 'is_unlisted', 'lms_mode' ), true ) ) {
				$db->tables['wp_free_library_items'][101][ $fault ] = 'wrong';
			} elseif ( in_array( $fault, array( 'course_string', 'flag', 'manager', 'sync', 'entity_marker', 'json' ), true ) ) {
				$raw = &$db->tables['wp_free_library_items'][101]['extra_data'];
				$raw = match ( $fault ) {
					'course_string' => str_replace( '"lms_course_id":11', '"lms_course_id":"11"', $raw ),
					'flag' => str_replace( ':true', ':1', $raw ),
					'manager' => str_replace( 'iarf_lms_migration', 'other', $raw ),
					'sync' => str_replace( 'owned', 'linked', $raw ),
					'entity_marker' => str_replace( '"lms_course_id":11', '"lms_course_id":11,"lms_entity_id":null', $raw ),
					'json' => str_replace( '"lms_course_id":11', '"lms_course_id":11,"lms_course_id":11', $raw ),
				};
				unset( $raw );
			} elseif ( 'primary' === $fault ) {
				$db->tables['wp_iarf_lms_courses'][11]['library_item_id'] = '101';
			} elseif ( 'missing_track' === $fault ) {
				unset( $db->tables['wp_iarf_lms_media_tracks'][301] );
			} elseif ( 'foreign_track' === $fault ) {
				$db->tables['wp_iarf_lms_media_tracks'][301]['course_id'] = '99';
			} elseif ( 'missing_version' === $fault ) {
				unset( $db->tables['wp_free_library_item_versions'][201] );
			} elseif ( 'foreign_version' === $fault ) {
				$db->tables['wp_free_library_item_versions'][201]['item_id'] = '999';
			} elseif ( 'zero' === $fault ) {
				$db->tables['wp_iarf_lms_media_sources'] = array();
			} elseif ( 'count' === $fault ) {
				for ( $id = 500; $id < 601; ++$id ) {
					$db->tables['wp_iarf_lms_media_sources'][ $id ] = array_replace( $db->tables['wp_iarf_lms_media_sources'][401], array( 'id' => (string) $id ) );
				}
			} elseif ( 'bytes' === $fault ) {
				$db->tables['wp_iarf_lms_media_sources'][401]['provider_ref'] = str_repeat( 'x', 1048577 );
			} elseif ( in_array( $fault, array( 'rawtype', 'source_id', 'track_id' ), true ) ) {
				$key = array(
					'rawtype'   => 'provider_ref',
					'source_id' => 'id',
					'track_id'  => 'track_id',
				)[ $fault ];
				$db->tables['wp_iarf_lms_media_sources'][401][ $key ] = 'rawtype' === $fault ? 7 : '01';
			} else {
				$db->options[ $fault ] = true;
			}
			marker_assert( is_wp_error( $service->plan( $selection, 7, 'https://example.org' ) ) && 0 === $db->writes, 'Container admitted: ' . $fault );
			if ( in_array( $fault, array( 'zero', 'count', 'bytes' ), true ) ) {
				marker_assert( ! array_filter( $db->native_reads, static fn ( array $read ): bool => str_starts_with( $read['sql'], 'SELECT s.*' ) ), 'Source full read preceded quota' );
			}
		}
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'container_source_track_drift_before_write_and_readback_rollback',
	static function (): void {
		foreach ( array( 'source', 'track' ) as $kind ) {
			foreach ( array( false, true ) as $during_write ) {
				list( $db, $service, $selection ) = alias_fixture( array( 'container_witness' => true ) );
				$plan                             = marker_plan( $service, $selection );
				$table                            = 'source' === $kind ? 'wp_iarf_lms_media_sources' : 'wp_iarf_lms_media_tracks';
				$id                               = 'source' === $kind ? 401 : 301;
				if ( $during_write ) {
					$db->options[ $kind . '_drift_after_write' ] = true;
				} else {
					$db->tables[ $table ][ $id ]['readiness_status'] = 'draft';
				}
				$before = $db->tables;
				marker_error( $service->apply( $plan, 7 ), 'conflict' );
				marker_assert( $before === $db->tables && ( $during_write ? 3 : 0 ) === $db->writes && 0 === $GLOBALS['marker_cache'] && ! Free_Library_Media_Storage_Migration::$held, 'Pin drift escaped rollback' );
			}
		}
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'container_source_and_track_engine_admission_before_writes',
	static function (): void {
		foreach ( array( 'iarf_lms_media_sources', 'iarf_lms_media_tracks' ) as $table ) {
			foreach ( array( 'absent', 'myisam' ) as $fault ) {
				$options                          = 'absent' === $fault ? array( 'omit' => $table ) : array( 'engine_overrides' => array( $table => 'MyISAM' ) );
				list( $db, $service, $selection ) = alias_fixture( $options + array( 'container_witness' => true ) );
				$plan                             = marker_plan( $service, $selection );
				$before                           = $db->tables;
				marker_error( $service->apply( $plan, 7 ), 'unavailable' );
				marker_assert( 0 === $db->writes && 0 === $GLOBALS['marker_cache'] && $before === $db->tables && ! Free_Library_Media_Storage_Migration::$held, 'Container engine refusal wrote/cache/leaked storage' );
				marker_assert( 7 === count( $db->admission_queries[0]['bindings'] ) && ! iarf_lifecycle_tx_has_transaction_control( $db->query_names( 'query' ) ), 'Container footprint not admitted before transaction' );
			}
		}
	}
);
$failed  = array_filter( $tests, static fn ( array $test ): bool => ! $test['passed'] );
// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Isolated CLI assertion receipt, without raw rows.
echo json_encode(
	array(
		'passed' => count( $tests ) - count( $failed ),
		'failed' => count( $failed ),
		'tests'  => $tests,
	),
	JSON_PRETTY_PRINT
) . PHP_EOL;
exit( $failed ? 1 : 0 );
