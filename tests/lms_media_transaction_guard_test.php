<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
define( 'ARRAY_A', 'ARRAY_A' );

define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
require_once __DIR__ . '/lms_course_lifecycle_transaction_test.php';
/** Return the current fixture WordPress principal. */
function get_current_user_id(): int {
	return (int) ( $GLOBALS['media_guard_current_user_id'] ?? 7 );
}
/**
 * Model management authority for the fixture actor.
 *
 * @param string $capability Requested capability.
 * @param mixed  ...$arguments Capability object arguments.
 * @return bool Whether the actor has management authority.
 */
function current_user_can( $capability, ...$arguments ): bool {
	$GLOBALS['media_guard_capability_arguments'] = $arguments;
	return 'manage_options' === $capability && in_array( get_current_user_id(), $GLOBALS['media_guard_admin_users'] ?? array(), true );
}
/**
 * Model management authority for an explicitly supplied fixture principal.
 *
 * @param int    $user_id Explicit WordPress principal.
 * @param string $capability Requested capability.
 * @param mixed  ...$arguments Capability object arguments.
 * @return bool Whether the principal has management authority.
 */
function user_can( $user_id, $capability, ...$arguments ): bool {
	$GLOBALS['media_guard_capability_reads'][] = array( $capability, $arguments, (int) $user_id );
	return 'manage_options' === $capability && in_array( (int) $user_id, $GLOBALS['media_guard_admin_users'] ?? array(), true );
}
/**
 * Model current LMS approval status.
 *
 * @param int    $user_id Explicit WordPress principal.
 * @param string $key Metadata key.
 * @param bool   $single Whether a single value is requested.
 * @return mixed Fixture metadata value.
 */
function get_user_meta( $user_id, $key = '', $single = false ) {
	return $single && 'iarf_approval_status' === $key ? ( $GLOBALS['media_guard_approval_status'][ (int) $user_id ] ?? 'approved' ) : '';
}
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_list_pluck( $list, $field ): array {
    return array_map( static function ( $row ) use ( $field ) { return is_array( $row ) ? ( $row[$field] ?? null ) : ( $row->$field ?? null ); }, $list );
}
function esc_url_raw( $value ): string { return trim( (string) $value ); }
if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * Provide the WordPress JSON wrapper for this isolated fixture.
	 *
	 * @param mixed $data Value to encode.
	 * @param int   $options Encoding options.
	 * @param int   $depth Maximum encoding depth.
	 * @return string|false Encoded JSON or false on failure.
	 * @throws JsonException When encoding fails with JSON_THROW_ON_ERROR.
	 */
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The isolated fixture has no WordPress runtime.
		return json_encode( $data, $options, $depth );
	}
}
function do_action( ...$args ): void {
    $db = $GLOBALS['wpdb'] ?? null;
    if ( ! $db instanceof IARF_LMS_Media_Transaction_Guard_Test_DB || 'iarf_lms_course_revision_advanced' !== ( $args[0] ?? '' ) ) return;
    $db->hooks[] = [ 'args' => $args, 'transaction_open' => $db->transaction_open, 'state' => $db->state() ];
    $db->events[] = 'hook';
    if ( $db->throw_on_hook ) throw new RuntimeException( 'Media revision listener failed after commit.' );
}

final class IARF_LMS_Media_Transaction_Guard_Test_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';

	/**
	 * Native row count for the most recent fixture row read.
	 *
	 * @var int
	 */
	public $num_rows = 0;

	/**
	 * Shared SQL-aware transaction probe.
	 *
	 * @var IARF_Course_Lifecycle_Transaction_Test_DB
	 */
	public IARF_Course_Lifecycle_Transaction_Test_DB $transaction_probe;
	/**
	 * Configured shared-probe fault options.
	 *
	 * @var array
	 */
	public array $transaction_probe_options = array();

    public int $insert_id = 0;
    public array $courses = [];
	/**
	 * Course-language rows keyed by test fixture order.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $course_languages = array();
    public array $tracks = [];
    public array $sources = [];
    public array $syllabus = [];
    public array $attachments = [];
    public array $versions = [];
    public array $events = [];
    public array $prepared = [];
    public array $selects = [];
    public array $hooks = [];
    public array $faults = [];
    public bool $transaction_open = false;
    public bool $throw_on_hook = false;
    public int $track_list_reads = 0;
	/**
	 * Number of configured target-language lookups.
	 *
	 * @var int
	 */
	public int $course_language_reads = 0;
	/**
	 * Number of source-language lookups.
	 *
	 * @var int
	 */
	public int $source_language_reads = 0;
	/**
	 * Number of canonical source-subtitle joined reads.
	 *
	 * @var int
	 */
	public int $canonical_source_subtitle_reads = 0;
	/**
	 * Number of projected source-hash backfills.
	 *
	 * @var int
	 */
	public int $source_hash_backfills    = 0;
    public int $revision_locks = 0;
    public int $next_track_id = 32;
    private ?array $transaction_snapshot = null;
	/**
	 * Exact flat entity rows at owned transaction entry.
	 *
	 * @var array|null
	 */
	public ?array $flat_preimage = null;

    public function __construct() {
		$this->transaction_probe = new IARF_Course_Lifecycle_Transaction_Test_DB();
		$this->transaction_probe->engines['wp_free_library_item_versions'] = 'InnoDB';

		$this->courses     = array(
			9  => array(
				'id'                    => 9,
				'source_language'       => 'en',
				'manager_user_id'       => 7,
				'instructor_id'         => 99,
				'content_revision'      => 8,
				'status'                => 'published',
				'published_revision_id' => 41,
				'publication_state'     => 'published',
				'sync_state'            => 'idle',
			),
			10 => array(
				'id'                    => 10,
				'source_language'       => 'fr',
				'manager_user_id'       => 98,
				'instructor_id'         => 99,
				'content_revision'      => 3,
				'status'                => 'published',
				'published_revision_id' => 7,
				'publication_state'     => 'published',
				'sync_state'            => 'idle',
			),
		);
        $this->syllabus = [ 2 => [
            'id' => 2, 'course_id' => 9, 'parent_id' => 0, 'sort_order' => 1,
            'file_version_id' => 88, 'youtube_id' => 'legacy-youtube', 'gdrive_file_id' => 'legacy-drive',
            'subtitle_version_id' => 99, 'subtitle_gdrive_id' => 'legacy-subtitle-drive', 'subtitle_language' => 'pl',
        ] ];
        $this->attachments = [ 101 => [
            'id' => 101, 'course_id' => 9, 'syllabus_id' => 2, 'sort_order' => 1,
            'file_version_id' => 88, 'gdrive_file_id' => 'legacy-attachment-drive',
            'is_encrypted' => 0, 'original_filename' => 'Legacy original.pdf',
        ] ];
		$this->versions    = array(
			11 => array(
				'id'                  => 11,
				'item_id'             => 0,
				'author_id'           => 7,
				'version_role'        => 'main',
				'language_code'       => 'en',
				'timeline_group'      => 'original',
				'source_version_id'   => 0,
				'readiness_status'    => 'ready',
				'provider_managed'    => 1,
				'source_hash'         => str_repeat( 'a', 64 ),
				'source_type'         => 'local_file',
				'source_value'        => 'canonical-library-11',
				'playback_compatible' => 0,
				'file_type'           => 'pdf',
				'is_encrypted'        => 1,
				'original_filename'   => 'Encrypted source.pdf',
			),
		);
        $this->tracks = [
            31 => $this->track_row( 31, 9, 'syllabus', 2, 'main', 'en', 'Old label' ),
            71 => $this->track_row( 71, 10, 'syllabus', 902, 'main', 'fr', 'Foreign track' ),
        ];
        $this->sources = [
            41 => $this->source_row( 41, 31, 11 ),
            44 => $this->source_row( 44, 71, 44 ),
        ];
    }

    private function track_row( int $id, int $course_id, string $type, int $entity_id, string $role, string $language, string $label ): array {
        return [ 'id' => $id, 'course_id' => $course_id, 'entity_type' => $type, 'entity_id' => $entity_id, 'role' => $role,
            'dub_mode' => '', 'language_code' => $language, 'timeline_group' => 'original', 'label' => $label,
            'readiness_status' => 'ready', 'is_default' => 1, 'sort_order' => 0, 'source_hash' => '', 'announce_on_publish' => 1 ];
    }

    private function source_row( int $id, int $track_id, int $version_id ): array {
        return [ 'id' => $id, 'track_id' => $track_id, 'provider' => 'library', 'provider_ref' => 'library-' . $version_id,
            'library_version_id' => $version_id, 'source_url' => '', 'readiness_status' => 'ready', 'provider_managed' => 1,
            'source_hash' => '', 'is_default' => 1 ];
    }

    public function state(): string {
		return (string) wp_json_encode(
			array(
				$this->courses,
				$this->course_languages,
				$this->tracks,
				$this->sources,
				$this->versions,
				$this->syllabus,
				$this->attachments,
				$this->next_track_id,
			),
			JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION
		);
    }

	/**
	 * Prepare business SQL or forward an identifier-based probe with fault support.
	 *
	 * @param string $query SQL format.
	 * @param mixed  ...$args Bindings.
	 * @return mixed Prepared SQL or the configured shared-probe fault.
	 * @throws RuntimeException When a business SQL format has mismatched bindings.
	 */
	public function prepare( string $query, ...$args ) {
		if ( false !== strpos( $query, '%i' ) || false !== strpos( $query, 'information_schema.TABLES' ) ) {
			$this->sync_state_to_probe();
			$prepared = $this->transaction_probe->prepare( $query, ...$args );
			$this->sync_state_from_probe();
			return $prepared;
		}
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = array_values( $args[0] );
		}
		preg_match_all( '/%[ds]/', $query, $matches );
		if ( count( $matches[0] ) !== count( $args ) ) {
			throw new RuntimeException( 'Prepared SQL placeholder/binding count mismatch.' );
		}
		$this->prepared[] = array(
			'sql'      => $this->normalize_sql( $query ),
			'bindings' => array_values( $args ),
		);
		$index            = 0;
		return (string) preg_replace_callback(
			'/%[ds]/',
			static function ( array $captures ) use ( &$index, $args ): string {
				$value = $args[ $index++ ];
				return '%d' === $captures[0] ? (string) (int) $value : "'" . str_replace( "'", "''", (string) $value ) . "'";
			},
			$query
		);
	}

	/**
	 * Apply only the finite fixture SQL protocol.
	 *
	 * @param string $query Prepared SQL.
	 * @return int|bool Shared control or synthetic business result.
	 * @throws RuntimeException On an unknown protocol statement.
	 */
	public function query( string $query ) {
		if ( preg_match( '/^(?:SAVEPOINT|RELEASE SAVEPOINT)\b/i', trim( $query ) ) ) {
			$this->sync_state_to_probe();
			$result = $this->transaction_probe->query( $query );
			$this->sync_state_from_probe();
			return $result;
		}
		$query            = $this->normalize_sql( $query );
		$this->last_error = '';
		if ( 1 === preg_match( "/^UPDATE wp_iarf_lms_media_sources SET updated_at = CASE WHEN source_hash = '([^']*)' THEN updated_at ELSE UTC_TIMESTAMP\\(\\) END, source_hash = '([^']*)' WHERE id = (\\d+) AND track_id = (\\d+) AND library_version_id = (\\d+) AND readiness_status = 'ready'$/", $this->normalize_sql( $query ), $m ) ) {
			// Canonical projection: the stamp moves only when the projected hash changes; the returned count is the fence.
			$id = (int) $m[3];
			$this->events[] = 'backfill:source-hash:' . $id;
			++$this->source_hash_backfills;
			if ( ! isset( $this->sources[ $id ] ) || (int) $this->sources[ $id ]['track_id'] !== (int) $m[4] || (int) $this->sources[ $id ]['library_version_id'] !== (int) $m[5] || 'ready' !== ( $this->sources[ $id ]['readiness_status'] ?? '' ) ) {
				return 0;
			}
			$before = $this->sources[ $id ];
			$this->sources[ $id ]['source_hash'] = $m[2];
			if ( (string) $before['source_hash'] !== $m[2] ) $this->sources[ $id ]['updated_at'] = gmdate( 'Y-m-d H:i:s' );
			$affected       = $before === $this->sources[ $id ] ? 0 : 1;
			$this->events[] = 'backfill:source-hash:' . $id . ':' . $affected;
			return $affected;
		}
		if ( in_array( strtoupper( $query ), array( 'START TRANSACTION', 'COMMIT AND NO CHAIN NO RELEASE', 'ROLLBACK AND NO CHAIN NO RELEASE' ), true ) ) {
			$event          = 'START TRANSACTION' === $query ? 'start' : ( 'COMMIT AND NO CHAIN NO RELEASE' === $query ? 'commit' : 'rollback' );
			$this->events[] = $event;
			$this->sync_state_to_probe();
			if ( ! array_key_exists( $event . '_result', $this->transaction_probe->options ) ) {
				$this->transaction_probe->options[ $event . '_result' ] = ! empty( $this->faults['zero_transactions'] ) ? 0 : 1;
			}
			if ( ! empty( $this->faults['start'] ) ) {
				$this->transaction_probe->options['start_result'] = false;
			}
			if ( ! empty( $this->faults['commit'] ) ) {
				$this->transaction_probe->options['commit_result']       = false;
				$this->transaction_probe->options['commit_stays_active'] = true;
			}
			$was_open = $this->transaction_open;
			try {
				return $this->transaction_probe->query( $query );
			} finally {
				$this->sync_state_from_probe();
				if ( 'start' === $event && ! $was_open && $this->transaction_open ) {
					$this->flat_preimage        = array( $this->syllabus, $this->attachments );
					$this->transaction_snapshot = array(
						$this->courses,
						$this->course_languages,
						$this->tracks,
						$this->sources,
						$this->versions,
						$this->syllabus,
						$this->attachments,
						$this->next_track_id,
					);
				} elseif ( 'commit' === $event && $was_open && ! $this->transaction_open ) {
					$this->transaction_snapshot = null;
				} elseif ( 'rollback' === $event && $was_open && ! $this->transaction_open ) {
					if ( null !== $this->transaction_snapshot ) {
						$this->restore( $this->transaction_snapshot );
					}
					$this->transaction_snapshot = null;
				}
			}
		}
		if ( false !== stripos( $query, 'UPDATE wp_iarf_lms_courses SET content_revision' ) ) {
			$this->events[] = 'revision';
			if ( ! empty( $this->faults['business_throw'] ) ) {
				throw new RuntimeException( 'Configured post-mutation business exception.' );
			}
			if ( ! empty( $this->faults['revision'] ) ) {
				return false;
			}
			$id = $this->first_int( $query, '/WHERE id\s*=\s*(\d+)/i' );
			if ( ! isset( $this->courses[ $id ] ) ) {
				return false;
			}
			++$this->courses[ $id ]['content_revision'];
			$this->courses[ $id ]['sync_state']        = 'dirty';
			$this->courses[ $id ]['publication_state'] = 'published';
			return 1;
		}
		throw new RuntimeException( 'Media fixture rejected an unknown query.' );
	}

    public function get_row( string $query, $output = null ) {
		if ( 'SHOW ERRORS LIMIT 1' === $query ) {
			$this->sync_state_to_probe();
			$result = $this->transaction_probe->get_row( $query, $output );
			$this->sync_state_from_probe();
			return $result;
		}
        $table = $this->record_select( $query, 'get_row' );
        if ( 'wp_iarf_lms_courses' === $table ) {
            $ids = $this->all_ints( $query, '/\bid\s*=\s*(\d+)/i' );
            foreach ( $this->courses as $row ) if ( $this->same_ids( $ids, (int) $row['id'] ) ) {
				return $this->record_row( null === $output ? (object) $row : $row );
            }
			return $this->record_row( null );
        }
		if ( 'wp_iarf_lms_media_tracks' === $table && str_starts_with( $this->normalize_sql( $query ), 'SELECT * FROM ' ) && false !== stripos( $query, 'FOR UPDATE' ) ) {
			$id             = $this->first_int( $query, '/\bid\s*=\s*(\d+)/i' );
			$this->events[] = 'lock:track:' . $id;
			if ( ! $this->transaction_open ) {
				throw new RuntimeException( 'Existing media track lock escaped the save transaction.' );
			}
			if ( 'sql_error' === ( $this->faults['locked_track_read'] ?? null ) ) {
				$this->last_error = 'simulated existing media track read error';
				return $this->record_row( null );
			}
			if ( 'throw' === ( $this->faults['locked_track_read'] ?? null ) ) {
				throw new RuntimeException( 'simulated existing media track read exception' );
			}
			foreach ( $this->tracks as $row ) {
				if ( $this->track_matches( $query, $row ) ) {
					if ( 'malformed_id' === ( $this->faults['locked_track_read'] ?? null ) ) {
						return $this->record_row( array_replace( $row, array( 'id' => $id + 1 ) ) );
					}
					if ( 'nonpositive_id' === ( $this->faults['locked_track_read'] ?? null ) ) {
						return $this->record_row( array_replace( $row, array( 'id' => 0 ) ) );
					}
					if ( 'malformed_role' === ( $this->faults['locked_track_read'] ?? null ) ) {
						return $this->record_row( array_replace( $row, array( 'id' => $id, 'role' => array( $row['role'] ) ) ) );
					}
					if ( 'empty_role' === ( $this->faults['locked_track_read'] ?? null ) ) {
						return $this->record_row( array_replace( $row, array( 'id' => $id, 'role' => '' ) ) );
					}
					return $this->record_row( null === $output ? (object) $row : $row );
				}
			}
			return $this->record_row( null );
		}
		if ( 'wp_iarf_lms_media_tracks' === $table && false !== stripos( $query, 'INNER JOIN wp_iarf_lms_media_sources' ) ) {
			$this->assert_canonical_source_subtitle_lookup( $query );
			++$this->canonical_source_subtitle_reads;
			if ( ! $this->transaction_open ) {
				throw new RuntimeException( 'Canonical source subtitle read escaped the save transaction.' );
			}
			$row = $this->canonical_source_subtitle_row();
			if ( ! empty( $this->faults['canonical_source_subtitle_read'] ) ) {
				$this->last_error = 'simulated canonical source subtitle read error';
				if ( 'null' === $this->faults['canonical_source_subtitle_read'] ) {
					return null;
				}
				if ( 'row' !== $this->faults['canonical_source_subtitle_read'] ) {
					throw new RuntimeException( 'Unknown canonical source subtitle read fault.' );
				}
			}
			return $this->record_row( $row );
		}
		if ( 'wp_iarf_lms_media_tracks' === $table ) {
			foreach ( $this->tracks as $row ) {
				if ( $this->track_matches( $query, $row ) ) {
					return $this->record_row( null === $output ? (object) $row : $row );
				}
			}
			return $this->record_row( null );
		}
		if ( 'wp_iarf_lms_syllabus' === $table ) {
			$this->events[] = 'read:syllabus:' . $this->first_int( $query, '/\bid\s*=\s*(\d+)/i' );

			foreach ( $this->syllabus as $row ) {
				if ( $this->row_matches( $query, $row ) ) {
					return $this->record_row( $row );
				}
			}
			return $this->record_row( null );
		}
		if ( 'wp_iarf_lms_attachments' === $table ) {
			foreach ( $this->attachments as $row ) {
				if ( $this->row_matches( $query, $row ) ) {
					return $this->record_row( $row );
				}
			}
			return $this->record_row( null );
		}
		if ( 'wp_free_library_item_versions' === $table ) {
			$id  = $this->first_int( $query, '/\bid\s*=\s*(\d+)/i' );
			$sql = $this->normalize_sql( $query );
			if ( preg_match( '/^SELECT id,item_id FROM /i', $sql ) ) {
				$this->events[] = 'read:media-adoption-version:' . $id . ':discovery';
				if ( ! $this->transaction_open ) {
					throw new RuntimeException( 'Media adoption version discovery escaped the save transaction.' );
				}
				if ( ! empty( $this->faults['canonical_version_read'] ) ) {
					$this->last_error = 'simulated canonical version discovery error';
					return $this->record_row( null );
				}
				if ( ! isset( $this->versions[ $id ] ) ) {
					return $this->record_row( null );
				}
				return $this->record_row(
					array(
						'id'      => $this->versions[ $id ]['id'],
						'item_id' => $this->versions[ $id ]['item_id'],
					)
				);
			}
			if ( preg_match( '/^SELECT \* FROM .* LOCK IN SHARE MODE$/i', $sql ) ) {
				$this->events[] = 'read:media-adoption-version:' . $id . ':lock';
				if ( ! $this->transaction_open ) {
					throw new RuntimeException( 'Media adoption version lock escaped the save transaction.' );
				}
				if ( ! empty( $this->faults['canonical_version_read'] ) ) {
					$this->last_error = 'simulated canonical version locking read error';
					return $this->record_row( null );
				}
				return $this->record_row( $this->versions[ $id ] ?? null );
			}

			return $this->record_row( $this->versions[ $id ] ?? null );
		}
        throw new RuntimeException( 'Media fixture rejected unknown row read: ' . $table );
    }

	/**
	 * Read the shared engine census or synthetic media rows.
	 *
	 * @param string $query Prepared SQL.
	 * @param mixed  $output Requested result format.
	 * @return array Finite fixture rows.
	 * @throws RuntimeException On an unknown result table.
	 */
	public function get_results( string $query, $output = null ): array {
		if ( false !== strpos( $query, 'information_schema.TABLES' ) ) {
			$this->sync_state_to_probe();
			$result = $this->transaction_probe->get_results( $query, $output );
			$this->sync_state_from_probe();
			return $result;
		}
		$table = $this->record_select( $query, 'get_results' );
		if ( 'wp_iarf_lms_media_tracks' === $table ) {
			++$this->track_list_reads;
			$this->events[] = 'track-list:' . $this->track_list_reads;
			if ( ! empty( $this->faults['saved_tracks_throw'] ) ) {
				throw new RuntimeException( 'Configured post-save track read exception.' );
			}
			if ( ! empty( $this->faults['saved_track_missing'] ) ) {
				return array();
			}
			if ( ! empty( $this->faults['saved_tracks_read'] ) ) {
				$this->last_error = 'simulated saved media track list read error';
				return array();
			}
			$rows = array_values(
				array_filter(
					$this->tracks,
					function ( array $row ) use ( $query ): bool {
						if ( ! preg_match( '/t\.course_id\s*=\s*(\d+)/i', $query, $match ) || (int) $row['course_id'] !== (int) $match[1] ) {
							return false;
						}
						if ( false !== strpos( $query, "t.readiness_status = 'ready'" ) && 'ready' !== $row['readiness_status'] ) {
							return false;
						}
						return $this->entity_exists( $row );
					}
				)
			);
			usort( $rows, static fn( array $a, array $b ): int => array( $a['entity_type'], $a['entity_id'], -$a['is_default'], $a['sort_order'], $a['id'] ) <=> array( $b['entity_type'], $b['entity_id'], -$b['is_default'], $b['sort_order'], $b['id'] ) );
			return $rows;
		}
		if ( 'wp_iarf_lms_media_sources' === $table ) {
			$this->events[] = 'sources-list';
			if ( ! empty( $this->faults['saved_sources_throw'] ) ) {
				throw new RuntimeException( 'Configured post-save source read exception.' );
			}
			if ( ! empty( $this->faults['saved_sources_dirty'] ) ) {
				$this->last_error = 'simulated dirty saved source read';
			}
			if ( ! empty( $this->faults['saved_sources_read'] ) ) {
				$this->last_error = 'simulated media source list read error';
				return array(); }
			$ids  = $this->in_ids( $query, 'track_id' );
			$rows = array_values( array_filter( $this->sources, static fn( array $row ): bool => in_array( (int) $row['track_id'], $ids, true ) && ( false === strpos( $query, "readiness_status = 'ready'" ) || 'ready' === $row['readiness_status'] ) ) );
			usort( $rows, static fn( array $a, array $b ): int => array( -$a['is_default'], $a['id'] ) <=> array( -$b['is_default'], $b['id'] ) );
			return $rows;
		}
		if ( 'wp_iarf_lms_localizations' === $table ) {
			return array();
		}
		throw new RuntimeException( 'Media fixture rejected an unknown result read.' );
	}

    public function get_var( string $query ) {
		if ( 'SELECT @@session.autocommit' === $query ) {
			$this->sync_state_to_probe();
			$result = $this->transaction_probe->get_var( $query );
			$this->sync_state_from_probe();
			return $result;
		}
        $table = $this->record_select( $query, 'get_var' );
        if ( 'wp_iarf_lms_courses' === $table ) {
            $id = $this->first_int( $query, '/\bid\s*=\s*(\d+)/i' );
			if ( false !== stripos( $query, 'source_language' ) ) {
				++$this->source_language_reads;
				if ( 9 === $id && 2 === $this->source_language_reads && ! empty( $this->faults['canonical_helper_source_language_read'] ) ) {
					$this->last_error = 'simulated canonical helper source language read error';
					if ( 'null' === $this->faults['canonical_helper_source_language_read'] ) {
						return null;
					}
					if ( 'valid' !== $this->faults['canonical_helper_source_language_read'] ) {
						throw new RuntimeException( 'Unknown canonical helper source language fault.' );
					}
				}
				return $this->courses[ $id ]['source_language'] ?? null;
			}
            if ( false !== stripos( $query, 'content_revision' ) ) return $this->courses[$id]['content_revision'] ?? null;
            if ( false !== stripos( $query, 'COUNT(*)' ) ) return isset( $this->courses[$id] ) ? 1 : 0;
        }
		if ( 'wp_iarf_lms_course_languages' === $table ) {
			if ( ! preg_match( "/^SELECT COUNT\\(\\*\\) FROM wp_iarf_lms_course_languages WHERE course_id = (\\d+) AND language_code = '([^']+)'$/i", $this->normalize_sql( $query ), $match ) ) {
				throw new RuntimeException( 'Media fixture rejected an unknown course-language read.' );
			}
			++$this->course_language_reads;
			$course_id = (int) $match[1];
			$language  = $match[2];
			return count( array_filter( $this->course_languages, static fn( array $row ): bool => (int) $row['course_id'] === $course_id && $row['language_code'] === $language ) );
		}
        if ( 'wp_iarf_lms_syllabus' === $table || 'wp_iarf_lms_attachments' === $table ) {
            $rows = 'wp_iarf_lms_syllabus' === $table ? $this->syllabus : $this->attachments;
            foreach ( $rows as $row ) if ( $this->row_matches( $query, $row ) ) return 1;
            return 0;
        }
        if ( 'wp_iarf_lms_media_sources' === $table ) {
            $track_id = $this->first_int( $query, '/track_id\s*=\s*(\d+)/i' );
            $rows = array_filter( $this->sources, static fn( array $row ): bool => (int) $row['track_id'] === $track_id && ( false === strpos( $query, "readiness_status = 'ready'" ) || 'ready' === $row['readiness_status'] ) );
            return false !== stripos( $query, 'COUNT(*)' ) ? count( $rows ) : ( $rows ? (int) reset( $rows )['id'] : 0 );
        }
        if ( 'wp_iarf_lms_media_tracks' === $table ) {
            if ( false !== stripos( $query, 'COUNT(*)' ) ) {
                $count = count( array_filter( $this->tracks, fn( array $row ): bool => $this->track_matches( $query, $row ) ) );
                return $count;
            }
            foreach ( $this->tracks as $row ) if ( $this->track_matches( $query, $row ) ) return (int) $row['id'];
            return 0;
        }
        throw new RuntimeException( 'Media fixture rejected unknown scalar read: ' . $table . ' ' . $query );
    }

	/**
	 * Forward WordPress error-suppression calls to the shared transaction probe.
	 *
	 * @param bool $suppress Whether database errors should be suppressed.
	 * @return bool The previous suppression state.
	 */
	public function suppress_errors( $suppress = true ): bool {
		$this->sync_state_to_probe();
		$result = $this->transaction_probe->suppress_errors( $suppress );
		$this->sync_state_from_probe();
		return $result;
	}

	/**
	 * Copy connection state into the SQL-aware transaction probe.
	 *
	 * @return void
	 */
	private function sync_state_to_probe(): void {
		$this->transaction_probe->options          = $this->transaction_probe_options;
		$this->transaction_probe->autocommit       = $this->transaction_probe_options['autocommit'] ?? 1;
		$this->transaction_probe->transaction_open = $this->transaction_open;
		$this->transaction_probe->last_error       = $this->last_error;
	}

	/**
	 * Copy connection state from the SQL-aware transaction probe into the wrapper.
	 *
	 * @return void
	 */
	private function sync_state_from_probe(): void {
		$this->transaction_open = $this->transaction_probe->transaction_open;
		$this->last_error       = (string) $this->transaction_probe->last_error;
	}

    public function update( string $table, array $data, array $where ) {
        $table = $this->clean_table( $table );
		if ( 'wp_iarf_lms_media_sources' === $table ) {
			if ( array( 'source_hash' ) !== array_keys( $data ) || array( 'id', 'track_id', 'library_version_id', 'readiness_status' ) !== array_keys( $where ) || ! preg_match( '/^[a-f0-9]{64}$/', (string) $data['source_hash'] ) ) {
				throw new RuntimeException( 'Media fixture rejected an unscoped source hash backfill.' );
			}
			$id             = (int) $where['id'];
			$this->events[] = 'backfill:source-hash:' . $id;
			++$this->source_hash_backfills;
			if ( ! isset( $this->sources[ $id ] ) || (int) $this->sources[ $id ]['track_id'] !== (int) $where['track_id'] || (int) $this->sources[ $id ]['library_version_id'] !== (int) $where['library_version_id'] || $this->sources[ $id ]['readiness_status'] !== $where['readiness_status'] ) {
				return 0;
			}
			$before               = $this->sources[ $id ];
			$this->sources[ $id ] = array_merge( $before, $data );
			$affected             = $before === $this->sources[ $id ] ? 0 : 1;
			$this->events[]       = 'backfill:source-hash:' . $id . ':' . $affected;
			return $affected;
		}
        if ( 'wp_iarf_lms_media_tracks' === $table ) {
            $id = (int) ( $where['id'] ?? 0 );
            $this->events[] = 'update:track:' . $id;
            if ( ! empty( $this->faults['track_update'] ) ) return false;
            if ( ! isset( $this->tracks[$id] ) || (int) $this->tracks[$id]['course_id'] !== (int) ( $where['course_id'] ?? 0 ) ) return false;
            $before = $this->tracks[$id];
            $this->tracks[$id] = array_merge( $before, $data );
            $affected = $before === $this->tracks[$id] ? 0 : 1;
            $this->events[] = 'update:track:' . $id . ':' . $affected;
            return $affected;
        }
		if ( in_array( $table, array( 'wp_iarf_lms_syllabus', 'wp_iarf_lms_attachments' ), true ) ) {
			$this->events[] = 'forbidden-flat-write';
			throw new RuntimeException( 'Canonical media writes must preserve flat entity rows.' );
		}
        throw new RuntimeException( 'Media fixture rejected update: ' . $table );
    }

    public function insert( string $table, array $data ) {
        $table = $this->clean_table( $table );
		if ( 'wp_iarf_lms_media_sources' === $table ) {
			$this->events[] = 'insert:source';
			if ( ! empty( $this->faults['source_insert'] ) ) {
				return false;
			}
			$id                   = $this->sources ? max( array_keys( $this->sources ) ) + 1 : 1;
			$data['id']           = $id;
			$this->sources[ $id ] = $data;
			$this->insert_id      = $id;
			return 1;
		}
        if ( 'wp_iarf_lms_media_tracks' !== $table ) throw new RuntimeException( 'Media fixture rejected insert: ' . $table );
        $this->events[] = 'insert:track';
        if ( ! empty( $this->faults['track_insert'] ) ) return false;
        $id = $this->next_track_id++;
        $data['id'] = $id;
        $this->tracks[$id] = $data;
        $this->insert_id = $id;
        return 1;
    }

    public function delete( string $table, array $where ) {
        $table = $this->clean_table( $table );
        if ( 'wp_iarf_lms_media_sources' === $table ) {
            $track_id = (int) ( $where['track_id'] ?? 0 );
            $this->events[] = 'delete:sources:' . $track_id;
            if ( ! empty( $this->faults['source_delete'] ) ) return false;
            $found = 0;
            foreach ( $this->sources as $id => $row ) if ( (int) $row['track_id'] === $track_id ) { unset( $this->sources[$id] ); $found++; }
            $this->events[] = 'delete:sources:' . $track_id . ':' . $found;
            return $found;
        }
        if ( 'wp_iarf_lms_media_tracks' === $table ) {
            $id = (int) ( $where['id'] ?? 0 );
            $this->events[] = 'delete:track:' . $id;
            if ( ! empty( $this->faults['track_delete'] ) ) return false;
            if ( ! isset( $this->tracks[$id] ) || (int) $this->tracks[$id]['course_id'] !== (int) ( $where['course_id'] ?? 0 ) ) return 0;
            unset( $this->tracks[$id] );
            return 1;
        }
        throw new RuntimeException( 'Media fixture rejected delete: ' . $table );
    }

	/**
	 * Record the table used by an expected fixture read.
	 *
	 * @param string $query Prepared SQL.
	 * @param string $method Read method.
	 * @return string Selected table name.
	 * @throws RuntimeException For unrecognized SQL.
	 */
	private function record_select( string $query, string $method ): string {
		$this->last_error = '';
		if ( ! preg_match( '/\bFROM\s+`?([a-z0-9_]+)`?/i', $query, $match ) ) {
			throw new RuntimeException( 'Unrecognized fixture read.' );
		}
        $table = strtolower( $match[1] );
        $this->selects[] = [ 'method' => $method, 'table' => $table, 'sql' => $this->normalize_sql( $query ) ];
        if ( false !== stripos( $query, 'FOR UPDATE' ) ) $this->revision_locks++;
		return $table;
	}

	/**
	 * Record the native row count returned by this SQL fixture.
	 *
	 * @param mixed $row Native row or null.
	 * @return mixed Unchanged row result.
	 */
	private function record_row( $row ) {
		$this->num_rows = null === $row ? 0 : 1;
		return $row;
	}

	/**
	 * Verify the exact locking query used for the canonical source subtitle.
	 *
	 * @param string $query Prepared SQL query to verify.
	 * @return void
	 * @throws RuntimeException When the prepared query differs from the canonical lookup.
	 */
	private function assert_canonical_source_subtitle_lookup( string $query ): void {
		$expected = $this->normalize_sql(
			implode(
				' ',
				array(
					'SELECT s.id AS source_id,s.track_id,s.library_version_id,s.source_hash AS projected_source_hash,v.source_hash AS canonical_source_hash',
					'FROM wp_iarf_lms_media_tracks t',
					'INNER JOIN wp_iarf_lms_media_sources s ON s.track_id=t.id',
					'INNER JOIN wp_free_library_item_versions v ON v.id=s.library_version_id',
					'WHERE t.course_id=%d AND t.entity_type=%s AND t.entity_id=%d',
					"AND t.role='subtitle' AND t.language_code=%s AND t.timeline_group=%s",
					"AND t.readiness_status='ready' AND s.is_default=1 AND s.readiness_status='ready'",
					"AND v.version_role='subtitle' AND v.language_code=%s AND v.timeline_group=%s",
					"AND v.readiness_status='ready' AND v.source_type='local_file'",
					'AND v.provider_managed=1 AND v.playback_compatible=1',
					'LIMIT 1 FOR UPDATE',
				)
			)
		);
		$prepared = $this->prepared ? end( $this->prepared ) : null;
		if ( ! is_array( $prepared ) || $expected !== $prepared['sql'] || array( 9, 'course', 9, 'en', 'original', 'en', 'original' ) !== $prepared['bindings'] || false === stripos( $query, 'LIMIT 1 FOR UPDATE' ) ) {
			throw new RuntimeException( 'Media fixture rejected an unexpected canonical source subtitle lookup.' );
		}
	}

	/**
	 * Resolve a source subtitle row only when every canonical identity field matches.
	 *
	 * @return array<string, int|string>|null The canonical projected and version hashes.
	 */
	private function canonical_source_subtitle_row(): ?array {
		foreach ( $this->tracks as $track ) {
			if ( 9 !== (int) $track['course_id'] || 'course' !== $track['entity_type'] || 9 !== (int) $track['entity_id'] || 'subtitle' !== $track['role'] || 'en' !== $track['language_code'] || 'original' !== $track['timeline_group'] || 'ready' !== $track['readiness_status'] ) {
				continue;
			}
			foreach ( $this->sources as $source ) {
				if ( (int) $source['track_id'] !== (int) $track['id'] || 1 !== (int) $source['is_default'] || 'ready' !== $source['readiness_status'] ) {
					continue;
				}
				$version_id = (int) $source['library_version_id'];
				if ( ! isset( $this->versions[ $version_id ] ) ) {
					continue;
				}
				$version = $this->versions[ $version_id ];
				if ( 'subtitle' !== $version['version_role'] || 'en' !== $version['language_code'] || 'original' !== $version['timeline_group'] || 'ready' !== $version['readiness_status'] || 'local_file' !== $version['source_type'] || 1 !== (int) $version['provider_managed'] || 1 !== (int) $version['playback_compatible'] ) {
					continue;
				}
				return array(
					'source_id'             => (int) $source['id'],
					'track_id'              => (int) $track['id'],
					'library_version_id'    => $version_id,
					'projected_source_hash' => (string) $source['source_hash'],
					'canonical_source_hash' => (string) $version['source_hash'],
				);
			}
		}
		return null;
	}

    private function entity_exists( array $track ): bool {
        $type = $track['entity_type']; $id = (int) $track['entity_id']; $course = (int) $track['course_id'];
        if ( 'course' === $type ) return $id === $course && isset( $this->courses[$course] );
        if ( 'syllabus' === $type ) return isset( $this->syllabus[$id] ) && (int) $this->syllabus[$id]['course_id'] === $course;
        if ( 'attachment' === $type ) return isset( $this->attachments[$id] ) && (int) $this->attachments[$id]['course_id'] === $course;
        return false;
    }

    private function row_matches( string $query, array $row ): bool {
        $ids = $this->all_ints( $query, '/\bid\s*=\s*(\d+)/i' );
        if ( $ids && ! $this->same_ids( $ids, (int) $row['id'] ) ) return false;
        if ( preg_match( '/course_id\s*=\s*(\d+)/i', $query, $m ) && (int) $row['course_id'] !== (int) $m[1] ) return false;
        return true;
    }

    private function track_matches( string $query, array $row ): bool {
        foreach ( [ 'course_id' => 'course_id', 'entity_id' => 'entity_id' ] as $field => $key ) if ( preg_match( '/' . $field . '\s*=\s*(\d+)/i', $query, $m ) && (int) $row[$key] !== (int) $m[1] ) return false;
        foreach ( [ 'entity_type', 'role', 'language_code', 'timeline_group' ] as $field ) if ( preg_match( '/' . $field . "\\s*=\\s*'([^']*)'/i", $query, $m ) && (string) $row[$field] !== $m[1] ) return false;
        if ( preg_match( '/\bid\s*=\s*(\d+)/i', $query, $m ) && (int) $row['id'] !== (int) $m[1] ) return false;
        if ( preg_match( '/\bid\s*<>\s*(\d+)/i', $query, $m ) && (int) $row['id'] === (int) $m[1] ) return false;
        return true;
    }

    private function in_ids( string $query, string $column ): array {
        if ( ! preg_match( '/' . preg_quote( $column, '/' ) . '\s+IN\s*\(([^)]*)\)/i', $query, $m ) || '' === trim( $m[1] ) ) return [];
        return array_map( 'intval', explode( ',', $m[1] ) );
    }

    private function all_ints( string $query, string $pattern ): array { preg_match_all( $pattern, $query, $m ); return array_map( 'intval', $m[1] ?? [] ); }
    private function first_int( string $query, string $pattern ): int { return preg_match( $pattern, $query, $m ) ? (int) $m[1] : 0; }
    private function same_ids( array $ids, int $expected ): bool { return (bool) $ids && 0 === count( array_filter( $ids, static fn( int $id ): bool => $id !== $expected ) ); }
    private function clean_table( string $table ): string { return strtolower( preg_replace( '/[^a-z0-9_]/i', '', $table ) ); }
    private function normalize_sql( string $query ): string { return (string) preg_replace( '/\s+/', ' ', trim( $query ) ); }

	/**
	 * Restore all mutable fixture state from a transaction snapshot.
	 *
	 * @param array $snapshot Full database state captured at transaction start.
	 * @return void
	 */
	private function restore( array $snapshot ): void {
		[ $this->courses, $this->course_languages, $this->tracks, $this->sources, $this->versions, $this->syllabus, $this->attachments, $this->next_track_id ] = $snapshot;
	}
}

function media_guard_assert( bool $condition, string $message ): void { if ( ! $condition ) throw new RuntimeException( $message ); }
function media_guard_new_db(): IARF_LMS_Media_Transaction_Guard_Test_DB {
    $db = new IARF_LMS_Media_Transaction_Guard_Test_DB();
    $GLOBALS['wpdb'] = $db;
    $GLOBALS['media_guard_current_db'] = $db;
    return $db;
}
function media_guard_attachment_db(): IARF_LMS_Media_Transaction_Guard_Test_DB {
    $db = media_guard_new_db();
    $db->tracks[61] = array_replace( $db->tracks[31], [ 'id' => 61, 'entity_type' => 'attachment', 'entity_id' => 101 ] );
    $db->sources[61] = array_replace( $db->sources[41], [ 'id' => 61, 'track_id' => 61 ] );
    return $db;
}

/**
 * Build a seeded target-subtitle fixture with a canonical source version.
 *
 * @param string $projected_source_hash Optional projected hash to exercise backfill.
 * @return IARF_LMS_Media_Transaction_Guard_Test_DB Seeded database fixture.
 */
function media_guard_target_subtitle_db( string $projected_source_hash = '' ): IARF_LMS_Media_Transaction_Guard_Test_DB {
	$db                   = media_guard_new_db();
	$canonical_hash       = str_repeat( 'c', 64 );
	$db->course_languages = array(
		array(
			'course_id'     => 9,
			'language_code' => 'pl',
		),
	);
	$db->versions[51]     = array(
		'id'                  => 51,
		'version_role'        => 'subtitle',
		'language_code'       => 'en',
		'timeline_group'      => 'original',
		'source_version_id'   => 0,
		'readiness_status'    => 'ready',
		'provider_managed'    => 1,
		'source_hash'         => $canonical_hash,
		'source_type'         => 'local_file',
		'source_value'        => 'canonical-source-subtitle-51',
		'playback_compatible' => 1,
		'file_type'           => 'vtt',
		'is_encrypted'        => 0,
		'original_filename'   => 'Source.en.vtt',
	);
	$db->tracks[81]       = array_replace(
		$db->tracks[31],
		array(
			'id'               => 81,
			'entity_type'      => 'course',
			'entity_id'        => 9,
			'role'             => 'subtitle',
			'language_code'    => 'en',
			'timeline_group'   => 'original',
			'label'            => 'Canonical source subtitle',
			'readiness_status' => 'ready',
			'is_default'       => 1,
			'source_hash'      => $canonical_hash,
		)
	);
	$db->sources[51]      = array_replace(
		$db->sources[41],
		array(
			'id'                 => 51,
			'track_id'           => 81,
			'library_version_id' => 51,
			'readiness_status'   => 'ready',
			'provider_managed'   => 1,
			'source_hash'        => '' !== $projected_source_hash ? $projected_source_hash : $canonical_hash,
			'is_default'         => 1,
		)
	);
	$db->tracks[82]       = array_replace(
		$db->tracks[31],
		array(
			'id'               => 82,
			'entity_type'      => 'course',
			'entity_id'        => 9,
			'role'             => 'subtitle',
			'language_code'    => 'pl',
			'timeline_group'   => 'original',
			'label'            => 'Target subtitle',
			'readiness_status' => 'draft',
			'is_default'       => 0,
			'source_hash'      => str_repeat( 'f', 64 ),
		)
	);
	return $db;
}
function media_guard_state( IARF_LMS_Media_Transaction_Guard_Test_DB $db ): string { return $db->state(); }
function media_guard_save_params( array $overrides = [] ): array {
    return array_merge( [ 'entity_type' => 'syllabus', 'entity_id' => 2, 'role' => 'main', 'language' => 'en', 'timeline_group' => 'original',
        'label' => 'Changed label', 'readiness_status' => 'ready', 'is_default' => 1, 'sort_order' => 0, 'expected_revision' => 8 ], $overrides );
}
/**
 * Build explicit canonical attachment-source save parameters.
 *
 * @return array Save parameters for attachment main track 61.
 */
function media_guard_canonical_source_params(): array {
	return media_guard_save_params(
		array(
			'entity_type' => 'attachment',
			'entity_id'   => 101,
			'label'       => 'Canonical attachment main',
			'sources'     => array(
				array(
					'provider'           => 'library',
					'library_version_id' => 11,
					'readiness_status'   => 'ready',
					'is_default'         => 1,
					'provider_managed'   => 0,
					'source_hash'        => str_repeat( 'b', 64 ),
					'source_url'         => 'https://example.invalid/form-preview',
				),
			),
		)
	);
}
/**
 * Build explicit target-subtitle save parameters.
 *
 * @return array<string, int|string> Save parameters for target track 82.
 */
function media_guard_target_subtitle_params(): array {
	return media_guard_save_params(
		array(
			'entity_type'      => 'course',
			'entity_id'        => 9,
			'role'             => 'subtitle',
			'language'         => 'pl',
			'timeline_group'   => 'original',
			'label'            => 'Target subtitle',
			'readiness_status' => 'draft',
			'is_default'       => 0,
			'source_hash'      => str_repeat( 'f', 64 ),
		)
	);
}
function media_guard_assert_hook( IARF_LMS_Media_Transaction_Guard_Test_DB $db, int $revision = 9 ): void {
    media_guard_assert( 1 === count( $db->hooks ), 'expected exactly one revision hook' );
    media_guard_assert( [ 'iarf_lms_course_revision_advanced', 9, $revision ] === $db->hooks[0]['args'], 'revision hook arguments differed' );
    media_guard_assert( false === $db->hooks[0]['transaction_open'] && $db->courses[9]['content_revision'] === $revision && $db->hooks[0]['state'] === $db->state(), 'hook did not observe committed state after transaction close' );
    media_guard_assert( 41 === $db->courses[9]['published_revision_id'] && 'published' === $db->courses[9]['publication_state'] && 'dirty' === $db->courses[9]['sync_state'], 'revision write changed publication pointer/state unexpectedly' );
    media_guard_assert( [ 'commit', 'hook' ] === array_slice( $db->events, -2 ), 'hook was not ordered after commit' );
}
function media_guard_assert_rollback( IARF_LMS_Media_Transaction_Guard_Test_DB $db, string $before, string $message ): void {
    media_guard_assert( $before === $db->state(), $message . ': database state was not restored' );
    media_guard_assert( ! $db->transaction_open && [] === $db->hooks && 'rollback' === end( $db->events ), $message . ': rollback/hook order was incorrect' );
}
function media_guard_assert_error( $result, string $code, int $status, string $case ): void {
    media_guard_assert( is_wp_error( $result ) && $code === $result->get_error_code() && $status === ( $result->get_error_data()['status'] ?? null ), $case . ': returned error/code/status differed' );
}
/**
 * Assert a refused operation attempted no persistent writes.
 *
 * @param IARF_LMS_Media_Transaction_Guard_Test_DB $db Fixture database.
 * @param string                                   $case_name Case name for failure output.
 * @return void
 */
function media_guard_assert_no_persistent_writes( IARF_LMS_Media_Transaction_Guard_Test_DB $db, string $case_name ): void {
	$writes = array_filter(
		$db->events,
		static fn( string $event ): bool => 1 === preg_match( '/^(?:update:|insert:|delete:|revision$)/', $event )
	);
	media_guard_assert( array() === array_values( $writes ), $case_name . ': refused operation attempted persistent DML' );
}
/**
 * Assert read counts for one target-subtitle save.
 *
 * @param IARF_LMS_Media_Transaction_Guard_Test_DB $db Fixture database.
 * @param int                                      $joined_reads Expected canonical join reads.
 * @param int                                      $language_reads Expected source-language reads.
 * @param int                                      $case_language_reads Expected target-language reads.
 * @param string                                   $case_name Case name for failure output.
 * @return void
 */
function media_guard_assert_target_subtitle_reads( IARF_LMS_Media_Transaction_Guard_Test_DB $db, int $joined_reads, int $language_reads, int $case_language_reads, string $case_name ): void {
	media_guard_assert( $case_language_reads === $db->course_language_reads, $case_name . ': target-language lookup count differed' );
	media_guard_assert( $language_reads === $db->source_language_reads, $case_name . ': source-language reads did not isolate the helper read' );
	media_guard_assert( $joined_reads === $db->canonical_source_subtitle_reads, $case_name . ': canonical joined source read count differed' );
}

/**
 * Assert the database event log has no source-row insert or delete.
 *
 * @param IARF_LMS_Media_Transaction_Guard_Test_DB $db Fixture database.
 * @param string                                   $case_name Case name for failure output.
 * @return void
 */
function media_guard_assert_no_target_subtitle_source_writes( IARF_LMS_Media_Transaction_Guard_Test_DB $db, string $case_name ): void {
	$source_write_events = array_filter( $db->events, static fn( string $event ): bool => str_starts_with( $event, 'insert:source' ) || str_starts_with( $event, 'delete:sources' ) );
	media_guard_assert( array() === array_values( $source_write_events ), $case_name . ': target subtitle save attempted a source-row insert or delete' );
}

/**
 * Assert a missing or failed canonical source subtitle read rolls the save back.
 *
 * @param IARF_LMS_Media_Transaction_Guard_Test_DB $db Fixture database.
 * @param string                                   $before Full fixture state before the save.
 * @param mixed                                    $result Service result.
 * @param string                                   $code Expected finite error code.
 * @param int                                      $status Expected HTTP status.
 * @param int                                      $joined_reads Expected canonical join reads.
 * @param string                                   $case_name Case name for failure output.
 * @return void
 */
function media_guard_assert_target_subtitle_failure( IARF_LMS_Media_Transaction_Guard_Test_DB $db, string $before, $result, string $code, int $status, int $joined_reads, string $case_name ): void {
	media_guard_assert_error( $result, $code, $status, $case_name );
	media_guard_assert( is_wp_error( $result ) && array( 'status' => $status ) === $result->get_error_data(), $case_name . ': returned error data included more than the finite status' );
	media_guard_assert_rollback( $db, $before, $case_name );
	media_guard_assert_target_subtitle_reads( $db, $joined_reads, 2, 1, $case_name );
	media_guard_assert( array( 'start', 'lock:track:82', 'rollback' ) === $db->events, $case_name . ': failure did not stop after one track lock and rollback without DML' );
	media_guard_assert( 0 === $db->source_hash_backfills && array() === $db->hooks, $case_name . ': failure backfilled a source hash or advanced a hook' );
	media_guard_assert_no_target_subtitle_source_writes( $db, $case_name );
}

/**
 * Assert a successful target-subtitle save used the canonical source hash.
 *
 * @param IARF_LMS_Media_Transaction_Guard_Test_DB $db Fixture database.
 * @param mixed                                    $result Service result.
 * @param string                                   $expected_source_hash Canonical source hash.
 * @param int                                      $expected_backfills Expected projected hash repairs.
 * @param string                                   $case_name Case name for failure output.
 * @return void
 */
function media_guard_assert_target_subtitle_healthy( IARF_LMS_Media_Transaction_Guard_Test_DB $db, $result, string $expected_source_hash, int $expected_backfills, string $case_name ): void {
	media_guard_assert( ! is_wp_error( $result ) && 9 === $result['content_revision'] && 82 === $result['media_track']['id'], $case_name . ': target subtitle save or course revision failed' );
	media_guard_assert( $expected_source_hash === $db->tracks[82]['source_hash'] && $expected_source_hash === $result['media_track']['source_hash'], $case_name . ': target track did not receive the canonical server-derived source hash' );
	media_guard_assert_target_subtitle_reads( $db, 1, 3, 2, $case_name );
	media_guard_assert( $expected_backfills === $db->source_hash_backfills, $case_name . ': canonical projected source hash backfill count differed' );
	media_guard_assert( $expected_source_hash === $db->sources[51]['source_hash'], $case_name . ': canonical source row hash was not preserved/backfilled' );
	media_guard_assert_no_target_subtitle_source_writes( $db, $case_name );
	media_guard_assert_hook( $db );
}

function media_guard_assert_scope( IARF_LMS_Media_Transaction_Guard_Test_DB $db ): void {
	media_guard_assert( ! in_array( 'forbidden-flat-write', $db->events, true ), 'canonical save/delete attempted flat entity DML' );
	if ( null !== $db->flat_preimage ) {
		media_guard_assert( array( $db->syllabus, $db->attachments ) === $db->flat_preimage, 'canonical save/delete changed a flat entity preimage' );
	}

    foreach ( $db->prepared as $prepared ) {
        $sql = $prepared['sql'];
        $bindings = $prepared['bindings'];
		if ( str_contains( $sql, 'FROM wp_iarf_lms_course_languages' ) ) {
			media_guard_assert( 'SELECT COUNT(*) FROM wp_iarf_lms_course_languages WHERE course_id = %d AND language_code = %s' === $sql && array( 9, 'pl' ) === $bindings, 'target-language read lost its owning-course/language binding' );
		} elseif ( str_starts_with( $sql, 'UPDATE wp_iarf_lms_courses SET content_revision' ) ) {
            media_guard_assert( [ 'dirty', 9 ] === $bindings && str_ends_with( $sql, 'WHERE id = %d' ), 'revision update lost its course/value bindings' );
        } elseif ( str_contains( $sql, 'FROM wp_iarf_lms_courses' ) ) {
            media_guard_assert( [ 9 ] === $bindings && 1 === preg_match( '/WHERE id\s*=\s*%d/', $sql ), 'course read lost its owning-course binding' );
		} elseif ( str_contains( $sql, 'INNER JOIN wp_iarf_lms_media_sources s ON s.track_id=t.id' ) && str_contains( $sql, 'INNER JOIN wp_free_library_item_versions v ON v.id=s.library_version_id' ) ) {
			$expected = implode(
				' ',
				array(
					'SELECT s.id AS source_id,s.track_id,s.library_version_id,s.source_hash AS projected_source_hash,v.source_hash AS canonical_source_hash',
					'FROM wp_iarf_lms_media_tracks t',
					'INNER JOIN wp_iarf_lms_media_sources s ON s.track_id=t.id',
					'INNER JOIN wp_free_library_item_versions v ON v.id=s.library_version_id',
					'WHERE t.course_id=%d AND t.entity_type=%s AND t.entity_id=%d',
					"AND t.role='subtitle' AND t.language_code=%s AND t.timeline_group=%s",
					"AND t.readiness_status='ready' AND s.is_default=1 AND s.readiness_status='ready'",
					"AND v.version_role='subtitle' AND v.language_code=%s AND v.timeline_group=%s",
					"AND v.readiness_status='ready' AND v.source_type='local_file'",
					'AND v.provider_managed=1 AND v.playback_compatible=1',
					'LIMIT 1 FOR UPDATE',
				)
			);
			media_guard_assert( $expected === $sql && array( 9, 'course', 9, 'en', 'original', 'en', 'original' ) === $bindings, 'canonical source subtitle lookup lost its exact identity, readiness, or locking contract' );
        } elseif ( str_starts_with( $sql, 'SELECT t.* FROM wp_iarf_lms_media_tracks t' ) ) {
            media_guard_assert( [ 9 ] === $bindings && str_contains( $sql, 'WHERE t.course_id = %d' ), 'track list lost its owning-course binding' );
        } elseif ( str_contains( $sql, 'FROM wp_iarf_lms_media_sources WHERE track_id IN' ) ) {
			media_guard_assert( array() !== $bindings && array() === array_diff( $bindings, array( 31, 32, 61, 81, 82 ) ) && str_contains( $sql, 'WHERE track_id IN (' ), 'source list escaped its selected track IDs' );
        } elseif ( str_contains( $sql, 'FROM wp_iarf_lms_media_sources WHERE track_id = %d' ) ) {
            media_guard_assert( in_array( $bindings, [ [ 31 ], [ 61 ] ], true ), 'ready-source read lost its selected track binding' );
        } elseif ( str_starts_with( $sql, 'SELECT id FROM wp_iarf_lms_media_tracks' ) ) {
			$logical_track_matches = str_contains( $sql, 'WHERE course_id = %d AND entity_type = %s AND entity_id = %d' ) && in_array(
				$bindings,
				array(
					array( 9, 'syllabus', 2, 'main', 'en', 'original', 31 ),
					array( 9, 'syllabus', 2, 'dub', 'en', 'original', 31 ),
					array( 9, 'syllabus', 2, 'transcript', 'en', 'original', 31 ),
					array( 9, 'attachment', 101, 'main', 'en', 'original', 61 ),
					array( 9, 'course', 9, 'main', 'en', 'original' ),
					array( 9, 'course', 9, 'main', 'en', 'original', 31 ),
					array( 9, 'course', 9, 'main', 'en', 'original', 99 ),
					array( 9, 'course', 9, 'subtitle', 'pl', 'original', 82 ),
				),
				true
			);
			media_guard_assert(
				$logical_track_matches,
				'logical-track read lost its entity/course/role/language/timeline bindings'
			);
		} elseif ( str_starts_with( $sql, 'SELECT * FROM wp_iarf_lms_media_tracks' ) && str_ends_with( $sql, 'FOR UPDATE' ) ) {
			$lock_matches = 'SELECT * FROM wp_iarf_lms_media_tracks WHERE id = %d AND course_id = %d FOR UPDATE' === $sql
				&& in_array( $bindings[0] ?? null, array( 31, 61, 71, 82, 99 ), true )
				&& 9 === ( $bindings[1] ?? null )
				&& 2 === count( $bindings );
			media_guard_assert( $lock_matches, 'existing track preimage lock lost its exact id, owning course, or row-lock contract' );
        } elseif ( str_contains( $sql, 'FROM wp_iarf_lms_media_tracks WHERE id = %d AND course_id = %d' ) ) {
			media_guard_assert( 9 === ( $bindings[1] ?? null ) && in_array( $bindings[0] ?? null, array( 31, 61, 71, 82, 99 ), true ) && 2 === count( $bindings ), 'pointed-track read lost its owning-course binding' );
        } elseif ( str_contains( $sql, 'FROM wp_iarf_lms_syllabus' ) ) {
            media_guard_assert( [ 2, 9 ] === $bindings && str_contains( $sql, 'WHERE id = %d AND course_id = %d' ), 'syllabus read lost its owning-course/identity bindings' );
        } elseif ( str_contains( $sql, 'FROM wp_iarf_lms_attachments' ) ) {
            media_guard_assert( [ 101, 9 ] === $bindings && str_contains( $sql, 'WHERE id = %d AND course_id = %d' ), 'attachment read lost its owning-course/identity bindings' );
        } elseif ( str_contains( $sql, 'FROM wp_free_library_item_versions' ) ) {
            media_guard_assert( [ 11 ] === $bindings && str_contains( $sql, 'WHERE id = %d' ), 'version read lost its selected version binding' );
        } elseif ( str_contains( $sql, 'FROM wp_iarf_lms_localizations WHERE course_id = %d' ) ) {
            media_guard_assert( [ 9 ] === $bindings, 'staleness read lost its owning-course binding' );
        } elseif ( str_contains( $sql, "FROM wp_iarf_lms_media_tracks WHERE course_id = %d AND entity_type = 'attachment' AND role = 'translated_document'" ) ) {
            media_guard_assert( [ 9 ] === $bindings, 'translated document read lost its owning-course binding' );
        } elseif ( str_starts_with( $sql, 'UPDATE wp_iarf_lms_media_sources SET updated_at = CASE WHEN source_hash = %s' ) ) {
            media_guard_assert( 5 === count( $bindings ) && $bindings[0] === $bindings[1] && 64 === strlen( (string) $bindings[0] ), 'canonical projection lost its hash binding' );
        } else {
            throw new RuntimeException( 'Unexpected prepared statement: ' . $sql );
        }
    }
}

$service_path = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';
$selected_case = null;
$report_path = null;
foreach ( array_slice( $argv ?? [], 1 ) as $argument ) {
    if ( str_starts_with( $argument, '--service=' ) ) $service_path = substr( $argument, strlen( '--service=' ) );
    elseif ( str_starts_with( $argument, '--case=' ) ) $selected_case = substr( $argument, strlen( '--case=' ) );
    elseif ( str_starts_with( $argument, '--report=' ) ) $report_path = substr( $argument, strlen( '--report=' ) );
}
require_once $service_path;

$cases = [];
$cases['save_healthy_update'] = static function (): void {
    $db = media_guard_new_db();
    $service = new IARF_LMS_Localization_Service();
    $result = $service->save_media_track( 9, 31, media_guard_save_params( [ 'label' => 'New label' ] ) );
    media_guard_assert( ! is_wp_error( $result ) && 9 === $result['content_revision'] && 'New label' === $db->tracks[31]['label'], 'healthy save did not update its track and revision' );
	media_guard_assert( 31 === $result['media_track']['id'] && 11 === $result['media_track']['sources'][0]['library_version_id'], 'main save lost canonical track/source readback' );
    media_guard_assert( isset( $db->sources[41], $db->tracks[71], $db->sources[44] ) && 3 === $db->courses[10]['content_revision'], 'main save changed a source or foreign-course row' );
    media_guard_assert_hook( $db );
};
$cases['save_sparse_update_preserves_ready_default_metadata_and_sources'] = static function (): void {
	$db = media_guard_new_db();
	$db->tracks[31] = array_replace(
		$db->tracks[31],
		array(
			'label'               => 'Original main label',
			'sort_order'          => 12,
			'source_hash'         => str_repeat( 'a', 64 ),
			'announce_on_publish' => 0,
		)
	);
	$before_track   = $db->tracks[31];
	$before_sources = $db->sources;
	$result         = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 31, array( 'language' => 'en', 'expected_revision' => 8 ) );

	media_guard_assert( ! is_wp_error( $result ) && 9 === $result['content_revision'], 'sparse language update failed or advanced the wrong revision' );
	media_guard_assert( $before_track === $db->tracks[31], 'sparse language update overwrote omitted track metadata' );
	media_guard_assert( 'ready' === $db->tracks[31]['readiness_status'] && 1 === $db->tracks[31]['is_default'] && 'main' === $db->tracks[31]['role'], 'sparse update lost ready/default main state' );
	media_guard_assert( $before_sources === $db->sources, 'sparse update changed existing source membership' );
	media_guard_assert( array() === array_filter( $db->events, static fn( string $event ): bool => str_starts_with( $event, 'delete:sources:' ) || str_starts_with( $event, 'insert:source' ) ), 'sources omission attempted source-row writes' );
	media_guard_assert( 1 === count( array_filter( $db->events, static fn( string $event ): bool => 'revision' === $event ) ), 'sparse update did not advance the course revision exactly once' );
	media_guard_assert_hook( $db );
};
$cases['save_label_only_sparse_update_keeps_identity'] = static function (): void {
	$db         = media_guard_new_db();
	$before     = $db->tracks[31];
	$result     = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 31, array( 'label' => 'Label only edit', 'expected_revision' => 8 ) );

	media_guard_assert( ! is_wp_error( $result ) && 9 === $result['content_revision'], 'label-only update was refused or returned the wrong revision' );
	media_guard_assert( 'Label only edit' === $db->tracks[31]['label'], 'label-only update did not save the supplied label' );
	foreach ( array( 'entity_type', 'entity_id', 'role', 'dub_mode', 'language_code', 'timeline_group', 'readiness_status', 'is_default', 'sort_order', 'source_hash', 'announce_on_publish' ) as $field ) {
		media_guard_assert( $before[ $field ] === $db->tracks[31][ $field ], 'label-only update changed omitted field: ' . $field );
	}
	media_guard_assert_hook( $db );
};
$cases['save_sparse_update_honors_language_code_alias'] = static function (): void {
	$db     = media_guard_new_db();
	$result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 31, array( 'language_code' => 'en', 'expected_revision' => 8 ) );
	media_guard_assert( ! is_wp_error( $result ) && 'en' === $db->tracks[31]['language_code'] && 9 === $result['content_revision'], 'language_code alias did not normalize an omitted-identity update' );
	media_guard_assert_hook( $db );
};
$cases['save_update_preserves_supported_identity_changes'] = static function (): void {
	$db     = media_guard_new_db();
	$result = ( new IARF_LMS_Localization_Service() )->save_media_track(
		9,
		31,
		array( 'entity_type' => 'course', 'entity_id' => 9, 'expected_revision' => 8 )
	);
	media_guard_assert( ! is_wp_error( $result ) && 'course' === $db->tracks[31]['entity_type'] && 9 === $db->tracks[31]['entity_id'], 'valid explicit entity identity change was newly prohibited' );
	media_guard_assert_hook( $db );
};
$cases['save_update_entity_validation_occurs_under_track_lock'] = static function (): void {
	$db     = media_guard_new_db();
	$before = media_guard_state( $db );
	$result = ( new IARF_LMS_Localization_Service() )->save_media_track(
		9,
		31,
		array( 'entity_type' => 'invalid', 'expected_revision' => 8 )
	);
	media_guard_assert_error( $result, 'invalid_localization_entity', 400, 'save_update_entity_validation_occurs_under_track_lock' );
	media_guard_assert_rollback( $db, $before, 'save_update_entity_validation_occurs_under_track_lock' );
	media_guard_assert( array( 'start', 'lock:track:31', 'rollback' ) === $db->events, 'invalid update entity was checked before the full existing-row lock' );
	media_guard_assert_no_persistent_writes( $db, 'save_update_entity_validation_occurs_under_track_lock' );
};
$cases['save_sparse_explicit_clear_and_zero_values'] = static function (): void {
	$db = media_guard_new_db();
	$db->tracks[31]['label']      = 'Clear this label';
	$db->tracks[31]['is_default'] = 1;
	$db->tracks[31]['sort_order'] = 9;
	$before_sources = $db->sources;
	$result = ( new IARF_LMS_Localization_Service() )->save_media_track(
		9,
		31,
		array(
			'label'           => '',
			'is_default'      => false,
			'sort_order'      => 0,
			'expected_revision' => 8,
		)
	);
	media_guard_assert( ! is_wp_error( $result ) && '' === $db->tracks[31]['label'] && 0 === $db->tracks[31]['is_default'] && 0 === $db->tracks[31]['sort_order'], 'explicit empty/false/zero metadata was treated as omitted' );
	media_guard_assert( $before_sources === $db->sources, 'explicit metadata update changed omitted source membership' );
	media_guard_assert_hook( $db );
};
$cases['retired_role_preflight_and_new_track_refused']  = static function (): void {
	$db      = media_guard_new_db();
	$service = new IARF_LMS_Localization_Service();
	$before  = media_guard_state( $db );
	$context = $service->assert_media_upload_context( 9, 'syllabus', 2, 'translated_document', 'en', 'original', 8 );
	media_guard_assert_error( $context, 'invalid_media_role', 400, 'retired_role_preflight_and_new_track_refused preflight' );
	$result = $service->save_media_track( 9, 0, media_guard_save_params( array( 'role' => 'translated_document' ) ) );
	media_guard_assert_error( $result, 'invalid_media_role', 400, 'retired_role_preflight_and_new_track_refused new track' );
	media_guard_assert( media_guard_state( $db ) === $before && array() === $db->events, 'retired_role_preflight_and_new_track_refused: preflight or new-track refusal changed state or started a transaction' );
	media_guard_assert_no_persistent_writes( $db, 'retired_role_preflight_and_new_track_refused' );
};
$cases['save_legacy_stored_role_refused_after_lock']    = static function (): void {
	$db = media_guard_new_db();

	$db->tracks[31]['role'] = 'translated_document';

	$before = media_guard_state( $db );
	$result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 31, media_guard_save_params() );
	media_guard_assert_error( $result, 'invalid_media_role', 400, 'save_legacy_stored_role_refused_after_lock' );
	media_guard_assert_rollback( $db, $before, 'save_legacy_stored_role_refused_after_lock' );
	media_guard_assert( array( 'start', 'lock:track:31', 'rollback' ) === $db->events, 'legacy stored role was refused before its exact lock or after another operation' );
	media_guard_assert( 8 === $db->courses[9]['content_revision'] && 88 === $db->syllabus[2]['file_version_id'] && 88 === $db->attachments[101]['file_version_id'], 'legacy stored role refusal changed revision or original attachment pins' );
	media_guard_assert_no_persistent_writes( $db, 'save_legacy_stored_role_refused_after_lock' );
};
$cases['save_attachment_main_checks_translations_stale'] = static function (): void {
	$db      = media_guard_attachment_db();
	$service = new class() extends IARF_LMS_Localization_Service {
		public array $stale_checks = array();
		public function mark_stale_translations( $course_id ) {
			$this->stale_checks[] = (int) $course_id;
			return 0;
		}
	};
	$result = $service->save_media_track( 9, 61, media_guard_canonical_source_params() );
	media_guard_assert( ! is_wp_error( $result ) && 9 === $result['content_revision'], 'attachment main save failed before its staleness check' );
	media_guard_assert( array( 9 ) === $service->stale_checks, 'a saved attachment main track did not check its translations for staleness' );
	$db       = media_guard_new_db();
	$syllabus = new class() extends IARF_LMS_Localization_Service {
		public array $stale_checks = array();
		public function mark_stale_translations( $course_id ) {
			$this->stale_checks[] = (int) $course_id;
			return 0;
		}
	};
	$syllabus_result = $syllabus->save_media_track( 9, 31, media_guard_save_params( array( 'label' => 'Changed label' ) ) );
	media_guard_assert( ! is_wp_error( $syllabus_result ), 'syllabus track save failed' );
	media_guard_assert( array() === $syllabus->stale_checks, 'a syllabus track save checked attachment translations for staleness' );
};
$cases['save_locked_track_read_sql_failure']            = static function (): void {
	$db = media_guard_new_db();

	$db->faults['locked_track_read'] = 'sql_error';

	$before = media_guard_state( $db );
	$result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 31, media_guard_save_params() );
	media_guard_assert_error( $result, 'media_track_read_failed', 503, 'save_locked_track_read_sql_failure' );
	media_guard_assert( 'Could not read media track.' === $result->get_error_message(), 'save_locked_track_read_sql_failure: finite read error message differed' );
	media_guard_assert_rollback( $db, $before, 'save_locked_track_read_sql_failure' );
	media_guard_assert( array( 'start', 'lock:track:31', 'rollback' ) === $db->events, 'save_locked_track_read_sql_failure: failed read continued beyond rollback' );
	media_guard_assert_no_persistent_writes( $db, 'save_locked_track_read_sql_failure' );
};
$cases['save_locked_track_read_exception']              = static function (): void {
	$db = media_guard_new_db();

	$db->faults['locked_track_read'] = 'throw';

	$before = media_guard_state( $db );
	$result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 31, media_guard_save_params() );
	media_guard_assert_error( $result, 'media_track_read_failed', 503, 'save_locked_track_read_exception' );
	media_guard_assert( 'Could not read media track.' === $result->get_error_message(), 'save_locked_track_read_exception: finite read error message differed' );
	media_guard_assert_rollback( $db, $before, 'save_locked_track_read_exception' );
	media_guard_assert( array( 'start', 'lock:track:31', 'rollback' ) === $db->events, 'save_locked_track_read_exception: failed read continued beyond rollback' );
	media_guard_assert_no_persistent_writes( $db, 'save_locked_track_read_exception' );
};
$cases['save_locked_track_wrong_id_is_malformed']       = static function (): void {
	foreach ( array( 'malformed_id', 'nonpositive_id' ) as $read_fault ) {
		$db = media_guard_new_db();

		$db->faults['locked_track_read'] = $read_fault;

		$before = media_guard_state( $db );
		$result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 31, media_guard_save_params() );
		$case   = 'save_locked_track_wrong_id_is_malformed/' . $read_fault;
		media_guard_assert_error( $result, 'media_track_read_failed', 503, $case );
		media_guard_assert( 'Could not read media track.' === $result->get_error_message(), $case . ': finite read error message differed' );
		media_guard_assert_rollback( $db, $before, $case );
		media_guard_assert_no_persistent_writes( $db, $case );
	}
};
$cases['save_locked_track_nonstring_role_is_malformed'] = static function (): void {
	$db = media_guard_new_db();

	$db->faults['locked_track_read'] = 'malformed_role';

	$before = media_guard_state( $db );
	$result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 31, media_guard_save_params() );
	media_guard_assert_error( $result, 'media_track_read_failed', 503, 'save_locked_track_nonstring_role_is_malformed' );
	media_guard_assert( 'Could not read media track.' === $result->get_error_message(), 'save_locked_track_nonstring_role_is_malformed: finite read error message differed' );
	media_guard_assert_rollback( $db, $before, 'save_locked_track_nonstring_role_is_malformed' );
	media_guard_assert_no_persistent_writes( $db, 'save_locked_track_nonstring_role_is_malformed' );
};
$cases['save_locked_track_empty_role_is_malformed']     = static function (): void {
	$db = media_guard_new_db();

	$db->faults['locked_track_read'] = 'empty_role';

	$before = media_guard_state( $db );
	$result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 31, media_guard_save_params() );
	media_guard_assert_error( $result, 'media_track_read_failed', 503, 'save_locked_track_empty_role_is_malformed' );
	media_guard_assert( 'Could not read media track.' === $result->get_error_message(), 'save_locked_track_empty_role_is_malformed: finite read error message differed' );
	media_guard_assert_rollback( $db, $before, 'save_locked_track_empty_role_is_malformed' );
	media_guard_assert_no_persistent_writes( $db, 'save_locked_track_empty_role_is_malformed' );
};
$cases['save_locked_track_missing_remains_not_found']   = static function (): void {
	$db = media_guard_new_db();

	$before = media_guard_state( $db );
	$result = ( new IARF_LMS_Localization_Service() )->save_media_track(
		9,
		99,
		media_guard_save_params(
			array(
				'entity_type' => 'course',
				'entity_id'   => 9,
			)
		)
	);
	media_guard_assert_error( $result, 'media_track_not_found', 404, 'save_locked_track_missing_remains_not_found' );
	media_guard_assert_rollback( $db, $before, 'save_locked_track_missing_remains_not_found' );
	media_guard_assert( array( 'start', 'lock:track:99', 'rollback' ) === $db->events, 'save_locked_track_missing_remains_not_found: clean absence did not stop after lock' );
	media_guard_assert_no_persistent_writes( $db, 'save_locked_track_missing_remains_not_found' );
};
$cases['save_foreign_course_track_remains_not_found'] = static function (): void {
	$db     = media_guard_new_db();
	$before = media_guard_state( $db );
	$result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 71, array( 'label' => 'Foreign edit', 'expected_revision' => 8 ) );
	media_guard_assert_error( $result, 'media_track_not_found', 404, 'save_foreign_course_track_remains_not_found' );
	media_guard_assert_rollback( $db, $before, 'save_foreign_course_track_remains_not_found' );
	media_guard_assert( array( 'start', 'lock:track:71', 'rollback' ) === $db->events, 'foreign-course row was not scoped by the owning course before refusal' );
	media_guard_assert_no_persistent_writes( $db, 'save_foreign_course_track_remains_not_found' );
};
$cases['save_missing_or_stale_expected_revision_rolls_back'] = static function (): void {
	foreach ( array( 'missing', 'stale' ) as $revision_case ) {
		$db = media_guard_new_db();
		$params = array( 'label' => 'Must not write' );
		if ( 'missing' === $revision_case ) {
			$expected_code   = 'expected_revision_required';
			$expected_status = 428;
		} else {
			$params['expected_revision'] = 7;
			$expected_code   = 'course_revision_conflict';
			$expected_status = 409;
		}
		$before = media_guard_state( $db );
		$result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 31, $params );
		$case   = 'save_missing_or_stale_expected_revision_rolls_back/' . $revision_case;
		media_guard_assert_error( $result, $expected_code, $expected_status, $case );
		media_guard_assert_rollback( $db, $before, $case );
		media_guard_assert( ! in_array( 'lock:track:31', $db->events, true ), $case . ': existing track was read before revision authorization' );
		media_guard_assert_no_persistent_writes( $db, $case );
	}
};
$cases['save_supported_dub_track_role']                 = static function (): void {
	$db = media_guard_new_db();

	$db->tracks[31]['role']     = 'dub';
	$db->tracks[31]['dub_mode'] = 'separate_video';

	$result = ( new IARF_LMS_Localization_Service() )->save_media_track(
		9,
		31,
		media_guard_save_params(
			array(
				'role'     => 'dub',
				'dub_mode' => 'separate_video',
				'label'    => 'Dub edit',
			)
		)
	);
	media_guard_assert( ! is_wp_error( $result ) && 'Dub edit' === $db->tracks[31]['label'] && 'dub' === $db->tracks[31]['role'], 'supported dub role did not permit an existing edit' );
	media_guard_assert_hook( $db );
};
$cases['save_supported_transcript_track_role']          = static function (): void {
	$db = media_guard_new_db();

	$db->tracks[31]['role'] = 'transcript';

	$result = ( new IARF_LMS_Localization_Service() )->save_media_track(
		9,
		31,
		media_guard_save_params(
			array(
				'role'  => 'transcript',
				'label' => 'Transcript edit',
			)
		)
	);
	media_guard_assert( ! is_wp_error( $result ) && 'Transcript edit' === $db->tracks[31]['label'] && 'transcript' === $db->tracks[31]['role'], 'supported transcript role did not permit an existing edit' );
	media_guard_assert_hook( $db );
};
$cases['save_draft_insert'] = static function (): void {
    $db = media_guard_new_db();
    $result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 0, media_guard_save_params( [ 'entity_type' => 'course', 'entity_id' => 9, 'readiness_status' => 'draft' ] ) );
    media_guard_assert( ! is_wp_error( $result ) && isset( $db->tracks[32] ) && 'draft' === $db->tracks[32]['readiness_status'] && [] === array_filter( $db->sources, static fn( array $row ): bool => 32 === (int) $row['track_id'] ), 'draft track insert unexpectedly required or created sources' );
    media_guard_assert( [] === array_filter( $db->events, static fn( string $event ): bool => str_starts_with( $event, 'update:syllabus:' ) || str_starts_with( $event, 'update:attachment:' ) ), 'course entity wrote a compatibility mirror' );
    media_guard_assert_hook( $db );
};
$cases['save_zero_affected_update'] = static function (): void {
    $db = media_guard_new_db();
    $db->syllabus[2] = array_merge( $db->syllabus[2], [ 'file_version_id' => 11, 'youtube_id' => null, 'gdrive_file_id' => null ] );
    $before_track = $db->tracks[31];
    $result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 31, media_guard_save_params( [ 'label' => 'Old label' ] ) );
    media_guard_assert( ! is_wp_error( $result ) && 9 === $result['content_revision'] && 31 === $result['media_track']['id'], 'zero-affected save returned an error' );
    media_guard_assert( $before_track === $db->tracks[31] && in_array( 'update:track:31:0', $db->events, true ), 'track update was not a genuine zero-affected update' );
    media_guard_assert_hook( $db );
};

function media_guard_save_failure( string $name, string $fault, string $code, int $status, string $operation = '' ): Closure {
	return static function () use ( $name, $fault, $code, $status, $operation ): void {
		$db                   = media_guard_new_db();
		$db->faults[ $fault ] = true;
		$before               = media_guard_state( $db );
		$params               = media_guard_save_params();
		if ( in_array( $fault, array( 'source_delete', 'saved_tracks_read', 'saved_track_missing', 'saved_tracks_throw', 'saved_sources_read', 'saved_sources_throw', 'saved_sources_dirty' ), true ) ) {
			$params['sources']          = array();
			$params['readiness_status'] = 'draft'; }
		if ( 'track_insert' === $fault ) {
			$result = ( new IARF_LMS_Localization_Service() )->save_media_track(
				9,
				0,
				media_guard_save_params(
					array(
						'entity_type'      => 'course',
						'entity_id'        => 9,
						'readiness_status' => 'draft',
					)
				)
			);
		} else {
			$result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 31, $params );
		}
		media_guard_assert_error( $result, $code, $status, $name );
		if ( 'start' !== $fault && 'commit' !== $fault ) {
			media_guard_assert_rollback( $db, $before, $name );
		} elseif ( 'commit' === $fault ) {
			media_guard_assert( $before !== $db->state() && $db->transaction_open && array() === $db->hooks && ! in_array( 'rollback', $db->events, true ), $name . ': uncertain commit was compensated or lost pending writes' );
		} else {
			media_guard_assert( $before === $db->state() && ! $db->transaction_open && array() === $db->hooks && array( 'start', 'rollback' ) === $db->events, $name . ': failed acquisition changed state or continued' );
		}
		if ( '' !== $operation ) {
			media_guard_assert( in_array( $operation, $db->events, true ), $name . ': expected failing operation was not attempted' );
		}
		if ( 'start' === $fault ) {
			media_guard_assert( 0 === $db->revision_locks && array( 'start', 'rollback' ) === $db->events, $name . ': failed start locked or rolled back' );
		}
	};
}
$cases['save_start_failure']                  = media_guard_save_failure( 'save_start_failure', 'start', 'media_track_transaction_failed', 503 );
$cases['save_commit_failure']                 = media_guard_save_failure( 'save_commit_failure', 'commit', 'media_track_commit_failed', 503, 'commit' );
$cases['save_revision_failure']               = media_guard_save_failure( 'save_revision_failure', 'revision', 'course_revision_failed', 500, 'revision' );
$cases['save_track_update_failure']           = media_guard_save_failure( 'save_track_update_failure', 'track_update', 'media_track_save_failed', 500, 'update:track:31' );
$cases['save_track_insert_failure']           = media_guard_save_failure( 'save_track_insert_failure', 'track_insert', 'media_track_save_failed', 500, 'insert:track' );
$cases['save_readback_failure']               = media_guard_save_failure( 'save_readback_failure', 'saved_tracks_read', 'media_track_read_failed', 503, 'track-list:1' );
$cases['save_readback_track_missing']         = media_guard_save_failure( 'save_readback_track_missing', 'saved_track_missing', 'media_track_save_failed', 500, 'track-list:1' );
$cases['save_readback_sources_failure']       = media_guard_save_failure( 'save_readback_sources_failure', 'saved_sources_read', 'media_track_read_failed', 503, 'sources-list' );
$cases['save_readback_sources_dirty']         = media_guard_save_failure( 'save_readback_sources_dirty', 'saved_sources_dirty', 'media_track_read_failed', 503, 'sources-list' );
$cases['save_readback_tracks_throw']          = media_guard_save_failure( 'save_readback_tracks_throw', 'saved_tracks_throw', 'media_track_save_failed', 500, 'track-list:1' );
$cases['save_readback_sources_throw']         = media_guard_save_failure( 'save_readback_sources_throw', 'saved_sources_throw', 'media_track_save_failed', 500, 'sources-list' );
$cases['save_sources_replace_delete_failure'] = media_guard_save_failure( 'save_sources_replace_delete_failure', 'source_delete', 'media_source_save_failed', 500, 'delete:sources:31' );
$cases['save_zero_transactions'] = static function (): void {
    $db = media_guard_new_db(); $db->faults['zero_transactions'] = true;
    $result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 31, media_guard_save_params() );
    media_guard_assert( ! is_wp_error( $result ) && 9 === $result['content_revision'], 'zero START/COMMIT results were treated as failure' );
    media_guard_assert_hook( $db );
};
$cases['save_hook_exception'] = static function (): void {
    $db = media_guard_new_db(); $db->throw_on_hook = true;
    $before = media_guard_state( $db ); $thrown = false;
    try { ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 31, media_guard_save_params() ); }
    catch ( RuntimeException $error ) { $thrown = 'Media revision listener failed after commit.' === $error->getMessage(); }
    media_guard_assert( $thrown && 9 === $db->courses[9]['content_revision'] && 'Changed label' === $db->tracks[31]['label'] && $before !== media_guard_state( $db ), 'post-commit listener exception lost committed save state' );
    media_guard_assert( 0 === count( array_filter( $db->events, static fn( string $event ): bool => 'rollback' === $event ) ) && 1 === count( $db->hooks ) && false === $db->hooks[0]['transaction_open'], 'post-commit listener exception caused rollback or repeat' );
};

$cases['delete_healthy'] = static function (): void {
    $db = media_guard_new_db();
    $result = ( new IARF_LMS_Localization_Service() )->delete_media_track( 9, 31, 8 );
    media_guard_assert( ! is_wp_error( $result ) && 9 === $result['content_revision'] && ! isset( $db->tracks[31], $db->sources[41] ), 'healthy delete did not remove only its track/source' );
	media_guard_assert( array( $db->syllabus, $db->attachments ) === $db->flat_preimage, 'main delete changed flat fields' );
    media_guard_assert( isset( $db->tracks[71], $db->sources[44] ) && 3 === $db->courses[10]['content_revision'], 'healthy delete changed foreign-course rows' );
    media_guard_assert_hook( $db );
};
function media_guard_delete_failure( string $name, string $fault, string $code, int $status, string $operation = '' ): Closure {
	return static function () use ( $name, $fault, $code, $status, $operation ): void {
		$db                   = media_guard_new_db();
		$db->faults[ $fault ] = true;
		$before               = media_guard_state( $db );
		$result               = ( new IARF_LMS_Localization_Service() )->delete_media_track( 9, 31, 8 );
		media_guard_assert_error( $result, $code, $status, $name );
		if ( 'start' !== $fault && 'commit' !== $fault ) {
			media_guard_assert_rollback( $db, $before, $name );
		} elseif ( 'commit' === $fault ) {
			media_guard_assert( $before !== $db->state() && $db->transaction_open && array() === $db->hooks && ! in_array( 'rollback', $db->events, true ), $name . ': uncertain commit was compensated or lost pending writes' );
		} else {
			media_guard_assert( $before === $db->state() && ! $db->transaction_open && array() === $db->hooks && array( 'start', 'rollback' ) === $db->events, $name . ': failed acquisition changed state or continued' );
		}
		if ( '' !== $operation ) {
			media_guard_assert( in_array( $operation, $db->events, true ), $name . ': expected failing operation was not attempted' );
		}
		if ( 'start' === $fault ) {
			media_guard_assert( 0 === $db->revision_locks && array( 'start', 'rollback' ) === $db->events, $name . ': failed start locked or rolled back' );
		}
		if ( in_array( $fault, array( 'source_delete', 'saved_tracks_read', 'saved_track_missing', 'saved_tracks_throw', 'saved_sources_read', 'saved_sources_throw', 'saved_sources_dirty' ), true ) ) {
			media_guard_assert( ! in_array( 'delete:track:31', $db->events, true ), $name . ': track deletion continued after source deletion failed' );
		}
	};
}
$cases['delete_start_failure'] = media_guard_delete_failure( 'delete_start_failure', 'start', 'media_track_transaction_failed', 503 );
$cases['delete_commit_failure'] = media_guard_delete_failure( 'delete_commit_failure', 'commit', 'media_track_commit_failed', 503, 'commit' );
$cases['delete_sources_failure'] = media_guard_delete_failure( 'delete_sources_failure', 'source_delete', 'media_track_delete_failed', 500, 'delete:sources:31' );
$cases['delete_track_failure'] = media_guard_delete_failure( 'delete_track_failure', 'track_delete', 'media_track_delete_failed', 500, 'delete:track:31' );
$cases['delete_revision_failure'] = media_guard_delete_failure( 'delete_revision_failure', 'revision', 'course_revision_failed', 500, 'revision' );
$cases['delete_missing_track'] = static function (): void {
    $db = media_guard_new_db(); $before = media_guard_state( $db );
    $result = ( new IARF_LMS_Localization_Service() )->delete_media_track( 9, 99, 8 );
    media_guard_assert_error( $result, 'media_track_not_found', 404, 'delete_missing_track' );
    media_guard_assert_rollback( $db, $before, 'delete_missing_track' );
};
$cases['delete_foreign_track'] = static function (): void {
    $db = media_guard_new_db(); $before = media_guard_state( $db );
    $result = ( new IARF_LMS_Localization_Service() )->delete_media_track( 9, 71, 8 );
    media_guard_assert_error( $result, 'media_track_not_found', 404, 'delete_foreign_track' );
    media_guard_assert_rollback( $db, $before, 'delete_foreign_track' );
};
$cases['delete_revision_conflict'] = static function (): void {
    $db = media_guard_new_db(); $before = media_guard_state( $db );
    $result = ( new IARF_LMS_Localization_Service() )->delete_media_track( 9, 31, 7 );
    media_guard_assert_error( $result, 'course_revision_conflict', 409, 'delete_revision_conflict' );
    media_guard_assert_rollback( $db, $before, 'delete_revision_conflict' );
};
$cases['delete_zero_sources_preserves_flat_rows'] = static function (): void {
    $db = media_guard_new_db(); unset( $db->sources[41] );
    $db->syllabus[2] = array_merge( $db->syllabus[2], [ 'file_version_id' => 0, 'youtube_id' => null, 'gdrive_file_id' => null ] );
    $result = ( new IARF_LMS_Localization_Service() )->delete_media_track( 9, 31, 8 );
	media_guard_assert( ! is_wp_error( $result ) && 9 === $result['content_revision'] && ! isset( $db->tracks[31] ), 'zero source deletion was treated as failure' );
	media_guard_assert( in_array( 'delete:sources:31:0', $db->events, true ), 'zero affected source deletion was not observed' );
    media_guard_assert_hook( $db );
};
$cases['delete_zero_transactions'] = static function (): void {
    $db = media_guard_new_db(); $db->faults['zero_transactions'] = true;
    $result = ( new IARF_LMS_Localization_Service() )->delete_media_track( 9, 31, 8 );
    media_guard_assert( ! is_wp_error( $result ) && 9 === $result['content_revision'], 'zero START/COMMIT results were treated as failure' );
    media_guard_assert_hook( $db );
};
$cases['delete_hook_exception'] = static function (): void {
    $db = media_guard_new_db(); $db->throw_on_hook = true; $thrown = false;
    try { ( new IARF_LMS_Localization_Service() )->delete_media_track( 9, 31, 8 ); }
    catch ( RuntimeException $error ) { $thrown = 'Media revision listener failed after commit.' === $error->getMessage(); }
    media_guard_assert( $thrown && 9 === $db->courses[9]['content_revision'] && ! isset( $db->tracks[31], $db->sources[41] ), 'post-commit listener exception lost committed delete state' );
    media_guard_assert( ! in_array( 'rollback', $db->events, true ) && 1 === count( $db->hooks ) && false === $db->hooks[0]['transaction_open'], 'post-commit delete listener exception caused rollback or repeat' );
};

$cases['attachment_canonical_source_current_read'] = static function (): void {
	$db                                       = media_guard_attachment_db();
	$unrelated                                = array( $db->courses[10], $db->tracks[31], $db->tracks[71], $db->sources[41], $db->sources[44], $db->syllabus );
	$before_attachment                        = $db->attachments[101];
	$before_versions                          = $db->versions;
	$result                                   = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 61, media_guard_canonical_source_params() );
	media_guard_assert(
		! is_wp_error( $result ) && 9 === $result['content_revision'] && 61 === $result['media_track']['id']
		&& 'Canonical attachment main' === $db->tracks[61]['label'],
		'current canonical source save failed or lost its selected track/revision'
	);
	$sources         = array_values( array_filter( $db->sources, static fn( array $row ): bool => 61 === (int) $row['track_id'] ) );
	$expected_source = array(
		'track_id'           => 61,
		'provider'           => 'library',
		'provider_ref'       => 'canonical-library-11',
		'library_version_id' => 11,
		'source_url'         => '',
		'readiness_status'   => 'ready',
		'provider_managed'   => 1,
		'source_hash'        => str_repeat( 'a', 64 ),
		'is_default'         => 1,
		'id'                 => 45,
	);
	media_guard_assert(
		array( $expected_source ) === array_map( static fn( array $row ): array => array_diff_key( $row, array( 'created_at' => true, 'updated_at' => true ) ), $sources ) && ! isset( $db->sources[61] )
		    && abs( strtotime( (string) ( $sources[0]['updated_at'] ?? '' ) . ' UTC' ) - time() ) < 120,
		'current canonical source did not replace the old source with exact canonical fields'
	);
	$expected_source['provider_managed'] = true;
	$expected_source['is_default']       = true;
	media_guard_assert(
		array( $expected_source ) === array_map( static fn( array $row ): array => array_diff_key( $row, array( 'created_at' => true, 'updated_at' => true ) ), $result['media_track']['sources'] ),
		'canonical source readback differed from the committed source'
	);
	media_guard_assert(
		$before_attachment === $db->attachments[101],
		'canonical source changed flat attachment metadata'
	);
	media_guard_assert(
		array( $db->courses[10], $db->tracks[31], $db->tracks[71], $db->sources[41], $db->sources[44], $db->syllabus ) === $unrelated
		&& $before_versions === $db->versions,
		'canonical source save changed unrelated or canonical rows'
	);
	media_guard_assert(
		in_array( 'read:media-adoption-version:11:discovery', $db->events, true )
		&& 1 === count( array_filter( $db->events, static fn( string $event ): bool => str_starts_with( $event, 'read:media-adoption-version:11:lock' ) ) )
		&& in_array( 'read:media-adoption-version:11:lock', $db->events, true ),
		'canonical source writer did not use the current full row after minimal discovery'
	);
	media_guard_assert(
		array_search( 'read:media-adoption-version:11:lock', $db->events, true ) < array_search( 'delete:sources:61', $db->events, true )
		&& in_array( 'insert:source', $db->events, true ),
		'current locked version read did not precede source replacement'
	);
	media_guard_assert_hook( $db );
};

/**
 * Build a canonical source lookup failure case.
 *
 * @param string $case_name  Case name for assertion messages.
 * @param bool   $read_error Whether to simulate a database read failure.
 * @return Closure The bounded rollback assertion case.
 */
function media_guard_canonical_source_failure( string $case_name, bool $read_error ): Closure {
	return static function () use ( $case_name, $read_error ): void {
		$db = media_guard_attachment_db();
		if ( $read_error ) {
			$db->faults['canonical_version_read'] = true;
		} else {
			unset( $db->versions[11] );
		}
		$before          = media_guard_state( $db );
		$before_versions = $db->versions;
		$result          = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 61, media_guard_canonical_source_params() );
		media_guard_assert_error(
			$result,
			$read_error ? 'library_media_adoption_unavailable' : 'library_version_not_found',
			$read_error ? 503 : 404,
			$case_name
		);
		media_guard_assert_rollback( $db, $before, $case_name );
		media_guard_assert(
			$before_versions === $db->versions
			&& array( 'start', 'read:media-adoption-version:11:discovery', 'rollback' ) === $db->events,
			$case_name . ': canonical discovery failed to stop source/projection/revision/commit continuation'
		);
		media_guard_assert(
			0 === $db->track_list_reads
			&& array() === array_filter( $db->selects, static fn( array $select ): bool => 'wp_iarf_lms_media_sources' === $select['table'] ),
			$case_name . ': source/projection reads continued after canonical lookup failure'
		);
	};
}
$cases['attachment_canonical_source_missing']      = media_guard_canonical_source_failure( 'attachment_canonical_source_missing', false );
$cases['attachment_canonical_source_read_failure'] = media_guard_canonical_source_failure( 'attachment_canonical_source_read_failure', true );

$cases['attachment_main_save'] = static function (): void {
    $db = media_guard_attachment_db();
    $result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 61, media_guard_save_params( [ 'entity_type' => 'attachment', 'entity_id' => 101, 'label' => 'Attachment main', 'is_default' => 1 ] ) );
    media_guard_assert( ! is_wp_error( $result ) && 9 === $result['content_revision'], 'attachment main save failed' );
	media_guard_assert( 61 === $result['media_track']['id'] && 11 === $result['media_track']['sources'][0]['library_version_id'], 'attachment main save lost canonical readback' );
    media_guard_assert_hook( $db );
};
$cases['attachment_main_delete'] = static function (): void {
    $db = media_guard_attachment_db();
    $result = ( new IARF_LMS_Localization_Service() )->delete_media_track( 9, 61, 8 );
    media_guard_assert( ! is_wp_error( $result ) && ! isset( $db->tracks[61], $db->sources[61] ), 'attachment main delete failed' );
	media_guard_assert( array( $db->syllabus, $db->attachments ) === $db->flat_preimage, 'attachment main delete changed flat metadata' );
    media_guard_assert_hook( $db );
};
$cases['target_subtitle_healthy_same_canonical_hash']             = static function (): void {
	$db              = media_guard_target_subtitle_db();
	$unrelated       = array( $db->courses[10], $db->tracks[31], $db->tracks[71], $db->tracks[81], $db->sources[41], $db->sources[44], $db->syllabus, $db->attachments );
	$versions_before = $db->versions;
	$source_before   = $db->sources[51];
	$result          = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 82, media_guard_target_subtitle_params() );
	media_guard_assert_target_subtitle_healthy( $db, $result, str_repeat( 'c', 64 ), 0, 'target_subtitle_healthy_same_canonical_hash' );
	media_guard_assert( $source_before === $db->sources[51] && $versions_before === $db->versions, 'target_subtitle_healthy_same_canonical_hash: matching canonical source/version changed unexpectedly' );
	media_guard_assert( array( $db->courses[10], $db->tracks[31], $db->tracks[71], $db->tracks[81], $db->sources[41], $db->sources[44], $db->syllabus, $db->attachments ) === $unrelated, 'target_subtitle_healthy_same_canonical_hash: foreign or legacy entities changed' );
	media_guard_assert( ! in_array( 'backfill:source-hash:51:1', $db->events, true ), 'target_subtitle_healthy_same_canonical_hash: matching source hash triggered a backfill' );
};
$cases['target_subtitle_healthy_canonical_hash_backfill']         = static function (): void {
	$db              = media_guard_target_subtitle_db( str_repeat( 'd', 64 ) );
	$unrelated       = array( $db->courses[10], $db->tracks[31], $db->tracks[71], $db->tracks[81], $db->sources[41], $db->sources[44], $db->syllabus, $db->attachments );
	$versions_before = $db->versions;
	$source_before   = $db->sources[51];
	$result          = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 82, media_guard_target_subtitle_params() );
	media_guard_assert_target_subtitle_healthy( $db, $result, str_repeat( 'c', 64 ), 1, 'target_subtitle_healthy_canonical_hash_backfill' );
	media_guard_assert( array_diff_key( array_replace( $source_before, array( 'source_hash' => str_repeat( 'c', 64 ) ) ), array( 'updated_at' => true ) ) === array_diff_key( $db->sources[51], array( 'updated_at' => true ) ) && abs( strtotime( (string) ( $db->sources[51]['updated_at'] ?? '' ) . ' UTC' ) - time() ) < 120 && $versions_before === $db->versions, 'target_subtitle_healthy_canonical_hash_backfill: backfill changed more than the exact projected source hash' );
	media_guard_assert( array( $db->courses[10], $db->tracks[31], $db->tracks[71], $db->tracks[81], $db->sources[41], $db->sources[44], $db->syllabus, $db->attachments ) === $unrelated, 'target_subtitle_healthy_canonical_hash_backfill: foreign or legacy entities changed' );
	$backfill_index     = array_search( 'backfill:source-hash:51:1', $db->events, true );
	$target_write_index = array_search( 'update:track:82:1', $db->events, true );
	media_guard_assert( is_int( $backfill_index ) && is_int( $target_write_index ) && $backfill_index < $target_write_index, 'target_subtitle_healthy_canonical_hash_backfill: source hash was not repaired before the target track write' );
};
$cases['target_subtitle_undefined_source_language']               = static function (): void {
	$db                                = media_guard_target_subtitle_db();
	$db->courses[9]['source_language'] = 'und';
	$before                            = media_guard_state( $db );
	$result                            = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 82, media_guard_target_subtitle_params() );
	media_guard_assert_target_subtitle_failure( $db, $before, $result, 'canonical_source_subtitle_required', 409, 0, 'target_subtitle_undefined_source_language' );
};
$cases['target_subtitle_missing_joined_canonical_version']        = static function (): void {
	$db = media_guard_target_subtitle_db();
	unset( $db->versions[51] );
	$before = media_guard_state( $db );
	$result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 82, media_guard_target_subtitle_params() );
	media_guard_assert_target_subtitle_failure( $db, $before, $result, 'canonical_source_subtitle_required', 409, 1, 'target_subtitle_missing_joined_canonical_version' );
};
$cases['target_subtitle_helper_source_language_read_error_null']  = static function (): void {
	$db = media_guard_target_subtitle_db();
	$db->faults['canonical_helper_source_language_read'] = 'null';
	$before = media_guard_state( $db );
	$result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 82, media_guard_target_subtitle_params() );
	media_guard_assert_target_subtitle_failure( $db, $before, $result, 'media_track_course_read_failed', 503, 0, 'target_subtitle_helper_source_language_read_error_null' );
};
$cases['target_subtitle_helper_source_language_read_error_valid'] = static function (): void {
	$db = media_guard_target_subtitle_db();
	$db->faults['canonical_helper_source_language_read'] = 'valid';
	$before = media_guard_state( $db );
	$result = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 82, media_guard_target_subtitle_params() );
	media_guard_assert_target_subtitle_failure( $db, $before, $result, 'media_track_course_read_failed', 503, 0, 'target_subtitle_helper_source_language_read_error_valid' );
};
$cases['target_subtitle_joined_source_read_error_null']           = static function (): void {
	$db = media_guard_target_subtitle_db();
	$db->faults['canonical_source_subtitle_read'] = 'null';
	$before                                       = media_guard_state( $db );
	$result                                       = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 82, media_guard_target_subtitle_params() );
	media_guard_assert_target_subtitle_failure( $db, $before, $result, 'canonical_source_subtitle_read_failed', 503, 1, 'target_subtitle_joined_source_read_error_null' );
};
$cases['target_subtitle_joined_source_read_error_valid']          = static function (): void {
	$db = media_guard_target_subtitle_db();
	$db->faults['canonical_source_subtitle_read'] = 'row';
	$before                                       = media_guard_state( $db );
	$result                                       = ( new IARF_LMS_Localization_Service() )->save_media_track( 9, 82, media_guard_target_subtitle_params() );
	media_guard_assert_target_subtitle_failure( $db, $before, $result, 'canonical_source_subtitle_read_failed', 503, 1, 'target_subtitle_joined_source_read_error_valid' );
};
/**
 * Execute one actual-writer fault protocol for both public operations.
 *
 * @param string $operation Save or delete.
 * @param string $fault Finite fault label.
 * @param array  $options Shared connection faults.
 * @param string $phase Fixed control or business phase.
 * @param bool   $active Expected final SQL state.
 * @return Closure Fixed behavioral protocol.
 */
function media_guard_owned_fault( string $operation, string $fault, array $options, string $phase, bool $active ): Closure {
	return static function () use ( $operation, $fault, $options, $phase, $active ): void {
		$db                            = media_guard_new_db();
		$db->transaction_probe_options = $options;
		if ( 'rollback' === $phase ) {
			$db->faults['revision'] = true;
		}
		if ( 'business' === $phase ) {
			$db->faults['business_throw'] = true;
		}
		$before  = $db->state();
		$foreign = array( $db->courses[10], $db->tracks[71], $db->sources[44] );
		$writer  = new IARF_LMS_Localization_Service();
		$result  = 'save' === $operation ? $writer->save_media_track( 9, 31, media_guard_save_params() ) : $writer->delete_media_track( 9, 31, 8 );
		$name    = $operation . '_' . $fault;
		$code    = 'start' === $phase ? 'media_track_transaction_failed' : ( 'commit' === $phase ? 'media_track_commit_failed' : ( 'rollback' === $phase ? 'media_track_rollback_failed' : 'media_track_' . $operation . '_failed' ) );
		$status  = 'business' === $phase ? 500 : 503;
		media_guard_assert_error( $result, $code, $status, $name );
		$data = 'start' === $phase ? array(
			'status'    => 503,
			'retryable' => true,
		) : ( 'business' === $phase ? array( 'status' => 500 ) : array(
			'status'                  => 503,
			'retryable'               => false,
			'outcome'                 => 'unknown',
			'reconciliation_required' => true,
		) );
		if ( 'rollback' === $phase ) {
			$data['original_error'] = 'course_revision_failed';
		}
		media_guard_assert( $data === $result->get_error_data(), $name . ': finite error data differs' );
		$message = 'start' === $phase ? 'Could not start the media track transaction.' : ( 'commit' === $phase ? 'Could not commit the media track ' . ( 'save' === $operation ? 'update' : 'deletion' ) . '.' : ( 'rollback' === $phase ? 'Could not verify the media track rollback.' : 'Could not ' . $operation . ' media track.' ) );
		media_guard_assert( $message === $result->get_error_message(), $name . ': finite message differs' );
		media_guard_assert( $active === $db->transaction_open && array() === $db->hooks, $name . ': state proof or success hook differs' );
		media_guard_assert( array( $db->courses[10], $db->tracks[71], $db->sources[44] ) === $foreign, $name . ': foreign caller state changed' );
		$controls = array_values( array_filter( $db->transaction_probe->query_names( 'query' ), static fn( string $sql ): bool => 1 === preg_match( '/^(?:START TRANSACTION|COMMIT\b|ROLLBACK\b)/', $sql ) ) );
		if ( 'start' === $phase ) {
			media_guard_assert( array( 'START TRANSACTION', 'ROLLBACK AND NO CHAIN NO RELEASE' ) === $controls && 0 === $db->revision_locks && $before === $db->state(), $name . ': failed acquisition continued business writes' );
		} elseif ( 'commit' === $phase ) {
			media_guard_assert( array( 'START TRANSACTION', 'COMMIT AND NO CHAIN NO RELEASE' ) === $controls && $db->state() !== $before && 9 === $db->courses[9]['content_revision'], $name . ': uncertain commit was compensated or lost writes' );
			media_guard_assert( 'save' === $operation ? 'Changed label' === $db->tracks[31]['label'] : ! isset( $db->tracks[31], $db->sources[41] ), $name . ': commit lost its writer mutation' );
		} else {
			media_guard_assert( array( 'START TRANSACTION', 'ROLLBACK AND NO CHAIN NO RELEASE' ) === $controls, $name . ': abort controls differ' );
			media_guard_assert( $active ? $db->state() !== $before : $before === $db->state(), $name . ': rollback snapshot differs' );
			media_guard_assert( in_array( 'save' === $operation ? 'update:track:31:1' : 'delete:track:31', $db->events, true ), $name . ': business fault preceded the required mutation' );
		}
	};
}
$owned_faults = array(
	'start_false_unopened'          => array( array( 'start_result' => false ), 'start', false ),
	'start_false_opened'            => array(
		array(
			'start_result' => false,
			'start_opens'  => true,
		),
		'start',
		false,
	),
	'start_null_opened'             => array(
		array(
			'start_result' => null,
			'start_opens'  => true,
		),
		'start',
		false,
	),
	'start_diagnostic_opened'       => array(
		array(
			'start_diagnostic' => true,
			'start_opens'      => true,
		),
		'start',
		false,
	),
	'start_throwing_opened'         => array(
		array(
			'start_throw' => true,
			'start_opens' => true,
		),
		'start',
		false,
	),
	'commit_false_active'           => array(
		array(
			'commit_result'       => false,
			'commit_stays_active' => true,
		),
		'commit',
		true,
	),
	'commit_false_durable'          => array( array( 'commit_result' => false ), 'commit', false ),
	'commit_null_durable'           => array( array( 'commit_result' => null ), 'commit', false ),
	'commit_diagnostic_durable'     => array( array( 'commit_diagnostic' => true ), 'commit', false ),
	'commit_throwing_durable'       => array( array( 'commit_throw' => true ), 'commit', false ),
	'rollback_false_active'         => array( array( 'rollback_result' => false ), 'rollback', true ),
	'rollback_false_closed'         => array(
		array(
			'rollback_result'         => false,
			'rollback_false_but_idle' => true,
		),
		'rollback',
		false,
	),
	'rollback_throwing_closed'      => array( array( 'rollback_throw' => true ), 'rollback', false ),
	'business_throw_after_mutation' => array( array(), 'business', false ),
);
foreach ( array( 'save', 'delete' ) as $operation ) {
	foreach ( $owned_faults as $fault => $protocol ) {
		$cases[ $operation . '_' . $fault ] = media_guard_owned_fault( $operation, $fault, $protocol[0], $protocol[1], $protocol[2] );
	}
}

if ( in_array( '--list-cases', $argv ?? [], true ) ) { echo implode( "\n", array_keys( $cases ) ) . "\n"; exit( 0 ); }
if ( null !== $selected_case && ! isset( $cases[$selected_case] ) ) { fwrite( STDERR, "Unknown case: {$selected_case}\n" ); exit( 2 ); }
$run = null !== $selected_case ? [ $selected_case => $cases[$selected_case] ] : $cases;
$results = [];
foreach ( $run as $name => $case ) {
    $db = null; $GLOBALS['media_guard_current_db'] = null;
    try { $case(); media_guard_assert_scope( $GLOBALS['media_guard_current_db'] ); $passed = true; $message = ''; }
    catch ( Throwable $error ) { $passed = false; $message = $error->getMessage(); }
    $db = $GLOBALS['media_guard_current_db'] ?? null;
    $results[] = [ 'case' => $name, 'passed' => $passed, 'message' => $message,
        'events' => $db instanceof IARF_LMS_Media_Transaction_Guard_Test_DB ? $db->events : [],
        'prepared' => $db instanceof IARF_LMS_Media_Transaction_Guard_Test_DB ? $db->prepared : [],
        'selects' => $db instanceof IARF_LMS_Media_Transaction_Guard_Test_DB ? $db->selects : [],
        'hooks' => $db instanceof IARF_LMS_Media_Transaction_Guard_Test_DB ? $db->hooks : [],
        'state' => $db instanceof IARF_LMS_Media_Transaction_Guard_Test_DB ? $db->state() : null,
        'transaction_open' => $db instanceof IARF_LMS_Media_Transaction_Guard_Test_DB ? $db->transaction_open : null,
    ];
    echo ( $passed ? 'PASS ' : 'FAIL ' ) . $name . ( $passed ? '' : ': ' . $message ) . "\n";
}
if ( null !== $report_path ) {
    if ( ! str_starts_with( $report_path, '/' ) ) { fwrite( STDERR, "--report path must be absolute\n" ); exit( 2 ); }
    $written = file_put_contents( $report_path, json_encode( $results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
    if ( false === $written ) { fwrite( STDERR, "Could not write report\n" ); exit( 2 ); }
}
$failed = count( array_filter( $results, static fn( array $result ): bool => ! $result['passed'] ) );
if ( $failed ) exit( 1 );
echo "LMS media transaction guard fixture passed.\n";
