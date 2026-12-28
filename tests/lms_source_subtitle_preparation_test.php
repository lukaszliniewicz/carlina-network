<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName -- Repository standalone test naming and WP host doubles.
/**
 * Public source-subtitle preparation boundary with strict, local-only doubles.
 *
 * @package IARFNetworkTests
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone WordPress host doubles accompany the strict database fixture.
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'FREE_LIBRARY_VERSION', '1.7.17' );

/** Counters for unchanged request normalization and lazy host salt derivation. */
final class IARF_Preparation_Host {
	/**
	 * Normalization entries witnessed by the filename sanitizer.
	 *
	 * @var int
	 */
	public static int $normalizations = 0;
	/**
	 * Salt schemes requested by the real request key derivation.
	 *
	 * @var array
	 */
	public static array $salt_schemes = array();
	/**
	 * Lazily initialized synthetic host secrets.
	 *
	 * @var array
	 */
	public static array $salts = array();
	/**
	 * Synthetic first-time host secret writes.
	 *
	 * @var int
	 */
	public static int $lazy_writes = 0;
}

/** Standalone host or database test double. */
final class WP_Error {
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @param string $code Synthetic fixture input.
	 * @param string $message Synthetic fixture input.
	 * @param array  $data Synthetic fixture input.
	 * @return mixed Modeled fixture result.
	 */
	public function __construct( private string $code, private string $message = '', private array $data = array() ) {}
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @return mixed Modeled fixture result.
	 */
	public function get_error_code(): string {
		return $this->code; }
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @return mixed Modeled fixture result.
	 */
	public function get_error_message(): string {
		return $this->message; }
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @return mixed Modeled fixture result.
	 */
	public function get_error_data(): array {
		return $this->data; }
}
/**
 * Model the finite standalone fixture operation.
 *
 * @param mixed $value Synthetic fixture input.
 * @return mixed Modeled fixture result.
 */
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error; }
/**
 * Model the finite standalone fixture operation.
 *
 * @param mixed $value Synthetic fixture input.
 * @return mixed Modeled fixture result.
 */
function absint( $value ): int {
	return abs( (int) $value ); }
/**
 * Model the finite standalone fixture operation.
 *
 * @param mixed $value Synthetic fixture input.
 * @return mixed Modeled fixture result.
 */
function sanitize_file_name( $value ): string {
	++IARF_Preparation_Host::$normalizations;
	return basename( (string) $value ); }
/**
 * Model the finite standalone fixture operation.
 *
 * @param mixed $value Synthetic fixture input.
 * @return mixed Modeled fixture result.
 */
function sanitize_key( $value ): string {
	return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ); }
/**
 * Model the finite standalone fixture operation.
 *
 * @param mixed $value Synthetic fixture input.
 * @param mixed $options Synthetic fixture input.
 * @return mixed Modeled fixture result.
 */
function wp_json_encode( $value, $options = 0 ): string {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Model WordPress JSON encoding without loading a host.
	return json_encode( $value, $options );
}
/**
 * Model the finite standalone fixture operation.
 *
 * @param mixed $scheme Synthetic fixture input.
 * @return mixed Modeled fixture result.
 */
function wp_salt( $scheme = 'auth' ): string {
	IARF_Preparation_Host::$salt_schemes[] = $scheme;
	if ( ! isset( IARF_Preparation_Host::$salts[ $scheme ] ) ) {
		++IARF_Preparation_Host::$lazy_writes;
		IARF_Preparation_Host::$salts[ $scheme ] = 'local-preparation-test-' . $scheme;
	}
	return IARF_Preparation_Host::$salts[ $scheme ];
}
/**
 * Model the finite standalone fixture operation.
 *
 * @param mixed $type Synthetic fixture input.
 * @param mixed $gmt Synthetic fixture input.
 * @return mixed Modeled fixture result.
 */
function current_time( $type, $gmt = false ): string {
	unset( $type, $gmt );
	return '2026-10-05 12:00:00'; }
/**
 * Model the finite standalone fixture operation.
 *
 * @param mixed $name Synthetic fixture input.
 * @param mixed $fallback Synthetic fixture input.
 * @return mixed Modeled fixture result.
 */
function get_option( $name, $fallback = false ) {
	return 'free_library_version' === $name ? '1.7.17' : $fallback; }
/** Standalone host or database test double. */
final class IARF_LMS_Localization_Service {
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @param mixed $language Synthetic fixture input.
	 * @return mixed Modeled fixture result.
	 */
	public static function normalize_language( $language ): string {
		return strtolower( trim( (string) $language ) ); }
}
/** Standalone host or database test double. */
final class IARF_LMS_Access_Policy {
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @param mixed $course_id Synthetic fixture input.
	 * @param mixed $actor_user_id Synthetic fixture input.
	 * @return mixed Modeled fixture result.
	 */
	public static function can_manage_course_id( $course_id, $actor_user_id ): bool {
		return 91 === $course_id && 29 === $actor_user_id; }
}
/** Standalone host or database test double. */
final class IARF_LMS_Translation_Invitation_Service {
	public const CAPABILITY_SOURCE_SUBTITLES = 'source_subtitles';
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @param mixed ...$arguments Synthetic fixture input.
	 * @return mixed Modeled fixture result.
	 */
	public function active_grant_for_capability( ...$arguments ) {
		unset( $arguments );
		return false; }
}
/** Standalone host or database test double. */
final class Free_Library_Media_Service {
	/**
	 * Captured internal calls to the same-process Library revision primitive.
	 *
	 * @var array
	 */
	public static array $requests = array();
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public static int $writes = 0;
	/**
	 * Exact v2 contract returned by the valid fixture ABI.
	 *
	 * @var int
	 */
	public static int $contract_version = 2;
	/**
	 * Advertise the fixture's exact same-process contract.
	 *
	 * @return int Modeled contract version.
	 */
	public static function lms_source_subtitle_revision_contract_version(): int {
		return self::$contract_version;
	}
	/**
	 * Model the narrow facade constructor.
	 *
	 * @param bool $initialize_storage Whether constructor storage initialization is enabled.
	 * @return void
	 */
	public function __construct( $initialize_storage = true ) {
		unset( $initialize_storage );
	}
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @param mixed $request Synthetic fixture input.
	 * @throws RuntimeException On a forbidden fixture path.
	 * @return mixed Modeled fixture result.
	 */
	public function replace_lms_source_subtitle_revision( $request ) {
		self::$requests[] = $request;
		++self::$writes;
		return new WP_Error( 'library_write_not_fixture_owned', 'The preparation fixture does not execute Library writes.', array( 'status' => 503 ) );
	}
}

/** Strict SQL double; receipt read deliberately fails after observing idle. */
final class LMS_Source_Subtitle_Preparation_DB {
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public string $prefix = 'wp_';
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public string $last_error = '';
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public int $insert_id = 7001;
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public bool $active = false;
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public bool $suppressed = false;
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public array $audit = array();
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public array $events = array();
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public array $engines = array();
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public array $admitted = array();
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public array $caller_sentinel = array();
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public array $receipt_states = array();
	public int $legacy_demotions = 0;
	/**
	 * Selected Library version fields and deliberately unselected legacy lineage metadata.
	 *
	 * @var array
	 */
	public array $version_shape = array(
		'item_id'          => 101,
		'is_primary'       => 0,
		'provider_managed' => 1,
		'source_metadata'  => array(
			'lms_upload_claim' => array(
				'course_id'      => 91,
				'track_id'       => 53,
				'language_code'  => 'en',
				'timeline_group' => 'main',
			),
		),
	);
	/**
	 * Whether the synthetic immutable receipt lookup reports a database failure.
	 *
	 * @var bool
	 */
	public bool $receipt_read_fails = true;
	/**
	 * Count exact Network source readiness fences.
	 *
	 * @var int
	 */
	public int $source_fences = 0;
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public int $unexpected = 0;
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public int $writes = 0;
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public string $commit_fault = '';
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public string $rollback_fault = '';
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public string $start_fault = '';
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public string $body_fault = '';
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	public bool $unknown = false;
	/**
	 * Inject a borrowed state only at preparation admission.
	 *
	 * @var string
	 */
	public string $prepare_entry_state = '';
	/**
	 * Count state probes before the preparation boundary.
	 *
	 * @var int
	 */
	private int $state_probes = 0;
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	private array $pending = array();
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	private array $snapshot = array();
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	private ?int $diagnostic = null;
	/**
	 * Synthetic fixture state.
	 *
	 * @var mixed
	 */
	private ?string $savepoint = null;

	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @return mixed Modeled fixture result.
	 */
	public function __construct() {
		foreach ( self::footprint() as $suffix ) {
			$this->engines[ $this->prefix . $suffix ] = 'InnoDB';
		}
	}
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @return mixed Modeled fixture result.
	 */
	public static function footprint(): array {
		return array( 'iarf_lms_courses', 'iarf_lms_media_tracks', 'iarf_lms_media_sources', 'iarf_lms_source_subtitle_revisions', 'free_library_item_versions' );
	}
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @throws RuntimeException On a forbidden fixture path.
	 * @return mixed Modeled fixture result.
	 */
	private function reject(): never {
		++$this->unexpected;
		throw new RuntimeException( 'Unexpected fixture database operation.' );
	}
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @param mixed $suppress Synthetic fixture input.
	 * @return mixed Modeled fixture result.
	 */
	public function suppress_errors( $suppress = true ): bool {
		$previous         = $this->suppressed;
		$this->suppressed = $suppress;
		return $previous;
	}
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @param string $sql Synthetic fixture input.
	 * @param mixed  ...$arguments Synthetic fixture input.
	 * @throws RuntimeException On a forbidden fixture path.
	 * @return mixed Modeled fixture result.
	 */
	public function prepare( string $sql, ...$arguments ): string {
		if ( $this->pending ) {
			$this->reject();
		}
		$bindings = 1 === count( $arguments ) && is_array( $arguments[0] ) ? $arguments[0] : $arguments;
		$index    = 0;
		$prepared = preg_replace_callback(
			'/%([ids])/',
			static function ( $placeholder ) use ( $bindings, &$index ): string {
				if ( ! array_key_exists( $index, $bindings ) ) {
					throw new RuntimeException( 'Missing binding.' );
				}
				$value = $bindings[ $index++ ];
				if ( 'd' === $placeholder[1] ) {
					return (string) (int) $value;
				}
				if ( 'i' === $placeholder[1] ) {
					return '`' . str_replace( '`', '``', (string) $value ) . '`';
				}
				return "'" . str_replace( "'", "''", (string) $value ) . "'";
			},
			$sql
		);
		if ( ! is_string( $prepared ) || count( $bindings ) !== $index ) {
			$this->reject();
		}
		$this->pending = array( preg_replace( '/\s+/', ' ', trim( $sql ) ), $bindings, $prepared );
		return $prepared;
	}
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @param string $sql Synthetic fixture input.
	 * @return mixed Modeled fixture result.
	 */
	private function consume( string $sql ): array {
		if ( $this->pending && str_starts_with( $this->pending[0], 'SELECT t.id AS track_id,t.course_id,' ) && $this->pending[2] . ' FOR UPDATE' === $sql ) {
			$this->pending[0] .= ' FOR UPDATE';
			$this->pending[2]  = $sql;
		}
		if ( ! $this->pending || $this->pending[2] !== $sql ) {
			$this->reject();
		}
		$pending       = $this->pending;
		$this->pending = array();
		return $pending;
	}
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @param string $sql Synthetic fixture input.
	 * @return mixed Modeled fixture result.
	 */
	public function get_var( string $sql ) {
		$this->last_error = '';
		if ( 'SELECT @@session.autocommit' === $sql ) {
			++$this->state_probes;
			if ( 2 === $this->state_probes ) {
				if ( 'active' === $this->prepare_entry_state ) {
					$this->active = true;
				}
				if ( 'unknown' === $this->prepare_entry_state ) {
					$this->unknown = true;
				}
			}
			return $this->unknown ? null : 1;
		}
		list( $template, $bindings ) = $this->consume( $sql );
		if ( 'SHOW TABLES LIKE %s' === $template && in_array( $bindings[0], array( 'wp_free_library_lms_subtitle_revisions', 'wp_iarf_lms_source_subtitle_revisions' ), true ) ) {
			return $bindings[0];
		}
		if ( 'SELECT source_language FROM wp_iarf_lms_courses WHERE id=%d' === $template && array( 91 ) === $bindings ) {
			return 'en';
		}
		if ( 'SELECT COUNT(*) FROM wp_iarf_lms_course_languages cl INNER JOIN wp_iarf_content_languages registry ON registry.language_code=cl.language_code AND registry.enabled=1 WHERE cl.course_id=%d AND cl.language_code=%s' === $template && array( 91, 'en' ) === $bindings ) {
			return 1;
		}
		$this->reject();
	}
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @param string $sql Synthetic fixture input.
	 * @return mixed Modeled fixture result.
	 */
	public function get_results( string $sql ): array {
		list( $template, $bindings ) = $this->consume( $sql );
		$expected                    = 'SELECT TABLE_NAME AS table_name, ENGINE AS table_engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s, %s, %s)';
		if ( $expected !== $template ) {
			$this->reject();
		}
		$this->admitted = $bindings;
		$rows           = array();
		foreach ( $bindings as $table ) {
			if ( isset( $this->engines[ $table ] ) ) {
				$rows[] = (object) array(
					'table_name'   => $table,
					'table_engine' => $this->engines[ $table ],
				);
			}
		}
		$this->last_error = '';
		return $rows;
	}
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @param string $sql Synthetic fixture input.
	 * @param mixed  $output Synthetic fixture input.
	 * @throws RuntimeException On a forbidden fixture path.
	 * @return mixed Modeled fixture result.
	 */
	public function get_row( string $sql, $output = null ) {
		$this->last_error = '';
		if ( 'SHOW ERRORS LIMIT 1' === $sql ) {
			if ( ! $this->suppressed || ARRAY_A !== $output || 1305 !== $this->diagnostic ) {
				$this->reject();
			}
			return array( 'Code' => $this->diagnostic );
		}
		list( $template, $bindings ) = $this->consume( $sql );
		if ( 'SELECT * FROM wp_iarf_lms_source_subtitle_revisions WHERE actor_user_id = %d AND idempotency_key_hash = %s FOR UPDATE' === $template ) {
			if ( ! $this->active || 2 !== count( $bindings ) || ! in_array( $bindings[0], array( 29, 30 ), true ) ) {
				$this->reject();
			}
			if ( 'throw' === $this->body_fault ) {
				throw new RuntimeException( 'Synthetic owned read exception.' );
			}
			return $this->audit ? $this->audit : null;
		}
		if ( 'SELECT id,source_language,content_revision FROM wp_iarf_lms_courses WHERE id = %d FOR UPDATE' === $template && array( 91 ) === $bindings && $this->active ) {
			return array(
				'id'               => 91,
				'source_language'  => 'en',
				'content_revision' => 12,
			);
		}
		$source_query = 'SELECT t.id AS track_id,t.course_id,t.entity_type,t.entity_id,t.role,t.language_code,t.timeline_group,t.readiness_status AS track_readiness_status, s.id AS media_source_id,s.library_version_id,s.readiness_status AS source_readiness_status,s.is_default, v.item_id,v.source_hash AS library_source_hash,v.language_code AS version_language_code,v.timeline_group AS version_timeline_group, v.version_role,v.readiness_status AS version_readiness_status,v.source_type,v.file_type,v.is_encrypted,v.playback_compatible FROM wp_iarf_lms_media_tracks t INNER JOIN wp_iarf_lms_media_sources s ON s.track_id=t.id INNER JOIN wp_free_library_item_versions v ON v.id=s.library_version_id WHERE t.course_id=%d AND t.id=%d AND s.id=%d';
		// source_row() appends FOR UPDATE after wpdb preparation.
		if ( $template === $source_query . ' FOR UPDATE' && array( 91, 53, 89 ) === $bindings && $this->active ) {
			return $this->source();
		}
		if ( 'SELECT item_id,predecessor_version_id,successor_version_id,expected_source_hash,new_source_hash,language_code,timeline_group,revision_key FROM wp_free_library_lms_subtitle_revisions WHERE revision_key=%s' === $template && array( $this->audit['library_revision_key'] ) === $bindings ) {
			$this->receipt_states[] = $this->active;
			if ( $this->receipt_read_fails ) {
				$this->last_error = 'Synthetic receipt read failure.';
			}
			return null;
		}
		$this->reject();
	}
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @return mixed Modeled fixture result.
	 */
	private function source(): array {
		return array(
			'track_id'                 => 53,
			'course_id'                => 91,
			'entity_type'              => 'course',
			'entity_id'                => 91,
			'role'                     => 'subtitle',
			'language_code'            => 'en',
			'timeline_group'           => 'main',
			'track_readiness_status'   => 'ready',
			'media_source_id'          => 89,
			'library_version_id'       => 444,
			'source_readiness_status'  => 'ready',
			'is_default'               => 1,
			'item_id'                  => (int) $this->version_shape['item_id'],
			'library_source_hash'      => str_repeat( 'a', 64 ),
			'version_language_code'    => 'en',
			'version_timeline_group'   => 'main',
			'version_role'             => 'subtitle',
			'version_readiness_status' => 'ready',
			'source_type'              => 'local_file',
			'file_type'                => 'text/vtt',
			'is_encrypted'             => 0,
			'playback_compatible'      => 1,
		);
	}
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @param string $sql Synthetic fixture input.
	 * @throws RuntimeException On a forbidden fixture path.
	 * @return mixed Modeled fixture result.
	 */
	public function query( string $sql ) {
		$this->last_error = '';
		if ( preg_match( '/^(SAVEPOINT|RELEASE SAVEPOINT) `(iarf_course_lifecycle_probe_[a-f0-9]{32})`$/D', $sql, $matches ) ) {
			$this->consume( $sql );
			if ( ! $this->suppressed ) {
				$this->reject();
			}
			if ( 'SAVEPOINT' === $matches[1] ) {
				$this->savepoint = $matches[2];
				return 0; }
			if ( $this->savepoint !== $matches[2] ) {
				$this->reject();
			}
			$this->savepoint = null;
			if ( $this->active ) {
				return 0;
			}
			$this->diagnostic = 1305;
			$this->last_error = 'Synthetic missing savepoint.';
			return false;
		}
		if ( in_array( $sql, array( 'START TRANSACTION', 'COMMIT AND NO CHAIN NO RELEASE', 'ROLLBACK AND NO CHAIN NO RELEASE' ), true ) ) {
			$this->events[] = $sql;
			$fault          = 'START TRANSACTION' === $sql ? $this->start_fault : ( 'COMMIT AND NO CHAIN NO RELEASE' === $sql ? $this->commit_fault : $this->rollback_fault );
			if ( 'throw' === $fault ) {
				throw new RuntimeException( 'Synthetic control exception.' );
			}
			if ( 'false' === $fault ) {
				$this->last_error = 'Synthetic control failure.';
				return false; }
			if ( 'START TRANSACTION' === $sql ) {
				if ( $this->active ) {
					$this->reject();
				}
				$this->snapshot = $this->audit;
				$this->active   = true;
			} else {
				$was_active   = $this->active;
				$this->active = false;
				if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $sql && $was_active ) {
					$this->audit = $this->snapshot;
				}
			}
			if ( 'diagnostic' === $fault ) {
				$this->last_error = 'Synthetic nonempty control diagnostic.';
			}
			return 0;
		}
		list( $template, $bindings ) = $this->consume( $sql );
		if ( ! $this->active ) {
			$this->reject();
		}
		if ( "UPDATE wp_iarf_lms_media_tracks SET updated_at = CASE WHEN readiness_status='draft' THEN updated_at ELSE UTC_TIMESTAMP() END, readiness_status='draft' WHERE course_id=%d AND entity_type=%s AND entity_id=%d AND role='subtitle' AND language_code<>%s AND timeline_group=%s AND (source_hash='' OR CHAR_LENGTH(source_hash)<>64)" === $template && array( 91, 'course', 91, 'en', 'main' ) === $bindings ) {
			++$this->legacy_demotions;
			++$this->writes;
			return 0; }
		if ( "UPDATE wp_iarf_lms_media_sources SET updated_at = UTC_TIMESTAMP(), readiness_status = 'processing', source_hash = %s WHERE id = %d AND track_id = %d AND library_version_id = %d AND readiness_status = 'ready'" === $template && array( str_repeat( 'a', 64 ), 89, 53, 444 ) === $bindings ) {
			++$this->source_fences;
			++$this->writes;
			return 1; }
		$this->reject();
	}
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @param string $table Synthetic fixture input.
	 * @param array  $row Synthetic fixture input.
	 * @return mixed Modeled fixture result.
	 */
	public function insert( string $table, array $row ): int {
		if ( 'wp_iarf_lms_source_subtitle_revisions' !== $table || ! $this->active || $this->audit ) {
			$this->reject();
		}
		$this->audit = $row + array( 'id' => $this->insert_id );
		++$this->writes;
		return 1;
	}
	/**
	 * Model the finite standalone fixture operation.
	 *
	 * @param string $table Synthetic fixture input.
	 * @param array  $data Synthetic fixture input.
	 * @param array  $where Synthetic fixture input.
	 * @return mixed Modeled fixture result.
	 */
	public function update( string $table, array $data, array $where ): int {
		if ( 'wp_iarf_lms_source_subtitle_revisions' !== $table || array_keys( $data ) !== array( 'failure_code' ) || array(
			'id'    => 7001,
			'state' => 'prepared',
		) !== $where || $this->active ) {
			$this->reject();
		}
		$this->audit = array_merge( $this->audit, $data );
		++$this->writes;
		return 1;
	}
}

/**
 * Model the finite standalone fixture operation.
 *
 * @param bool   $condition Synthetic fixture input.
 * @param string $message Synthetic fixture input.
 * @throws RuntimeException On a forbidden fixture path.
 * @return mixed Modeled fixture result.
 */
function preparation_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI synthetic assertion with no HTML consumer.
		throw new RuntimeException( $message );
	}
}

/**
 * Prove malformed or unavailable same-process Library ABI shapes fail before database admission.
 *
 * @param string $service_path Fixed local source-subtitle service path.
 * @return void
 */
function preparation_check_library_abi_variants( string $service_path ): void {
	$replace_method = 'public function replace_lms_source_subtitle_revision( $request ) { $GLOBALS["library_write_attempts"]++; return null; }';
	$valid_version  = 'public static function lms_source_subtitle_revision_contract_version(): int { return 2; }';
	$cases          = array(
		'missing_class'          => '',
		'missing_version_method' => 'class Free_Library_Media_Service { ' . $replace_method . ' }',
		'missing_replace_method' => 'class Free_Library_Media_Service { ' . $valid_version . ' }',
		'old_version'            => 'class Free_Library_Media_Service { public static function lms_source_subtitle_revision_contract_version(): int { return 1; } ' . $replace_method . ' }',
		'string_version'         => 'class Free_Library_Media_Service { public static function lms_source_subtitle_revision_contract_version(): string { return "2"; } ' . $replace_method . ' }',
		'boolean_version'        => 'class Free_Library_Media_Service { public static function lms_source_subtitle_revision_contract_version(): bool { return true; } ' . $replace_method . ' }',
		'throwing_version'       => 'class Free_Library_Media_Service { public static function lms_source_subtitle_revision_contract_version(): int { throw new RuntimeException( "Synthetic ABI failure." ); } ' . $replace_method . ' }',
		'private_version'        => 'class Free_Library_Media_Service { private static function lms_source_subtitle_revision_contract_version(): int { return 2; } ' . $replace_method . ' }',
		'instance_version'       => 'class Free_Library_Media_Service { public function lms_source_subtitle_revision_contract_version(): int { return 2; } ' . $replace_method . ' }',
		'arity_version'          => 'class Free_Library_Media_Service { public static function lms_source_subtitle_revision_contract_version( $extra ): int { return 2; } ' . $replace_method . ' }',
		'private_replace_method' => 'class Free_Library_Media_Service { ' . $valid_version . ' private function replace_lms_source_subtitle_revision( $request ) { $GLOBALS["library_write_attempts"]++; return null; } }',
		'static_replace_method'  => 'class Free_Library_Media_Service { ' . $valid_version . ' public static function replace_lms_source_subtitle_revision( $request ) { $GLOBALS["library_write_attempts"]++; return null; } }',
		'zero_arity_replace'     => 'class Free_Library_Media_Service { ' . $valid_version . ' public function replace_lms_source_subtitle_revision() { $GLOBALS["library_write_attempts"]++; return null; } }',
		'extra_arity_replace'    => 'class Free_Library_Media_Service { ' . $valid_version . ' public function replace_lms_source_subtitle_revision( $request, $extra = null ) { $GLOBALS["library_write_attempts"]++; return null; } }',
	);
	$program        = <<<'PHP'
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'FREE_LIBRARY_VERSION', '1.7.17' );
$GLOBALS['library_write_attempts'] = 0;
class WP_Error {
	public function __construct( private string $code, private string $message = '', private array $data = array() ) {}
	public function get_error_code(): string { return $this->code; }
}
function get_option( $name, $fallback = false ) { return 'free_library_version' === $name ? '1.7.17' : $fallback; }
class LMS_Source_Subtitle_ABI_DB {
	public string $prefix = 'wp_';
	public int $reads = 0;
	public function prepare( $query, $table ) { return $table; }
	public function get_var( $query ) { ++$this->reads; return $query; }
}
$GLOBALS['wpdb'] = new LMS_Source_Subtitle_ABI_DB();
$class_definition = $argv[1] ?? '';
if ( '' !== $class_definition ) { eval( $class_definition ); }
require $argv[2];
$result = IARF_LMS_Source_Subtitle_Revision_Service::availability();
$code = $result instanceof WP_Error ? $result->get_error_code() : 'available';
echo json_encode( array( $code, $GLOBALS['wpdb']->reads, $GLOBALS['library_write_attempts'] ) );
PHP;
	foreach ( $cases as $name => $class_definition ) {
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Spawn only fixed local PHP code and ABI variants without a shell or external I/O.
		$process = proc_open( array( PHP_BINARY, '-r', $program, $class_definition, $service_path ), $descriptors, $pipes, dirname( $service_path ) );
		preparation_check( is_resource( $process ), $name . ': ABI subprocess could not start.' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close this fixture-owned child pipe.
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close this fixture-owned child pipe.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close this fixture-owned child pipe.
		fclose( $pipes[2] );
		$status = proc_close( $process );
		$result = is_string( $stdout ) ? json_decode( trim( $stdout ), true ) : null;
		preparation_check(
			0 === $status && is_array( $result ) && array( 'source_subtitles_not_available', 0, 0 ) === $result,
			$name . ': unavailable ABI must fail before database admission or Library write.' . ( '' !== (string) $stderr ? ' Child process failed.' : '' )
		);
	}
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-source-subtitle-revision-service.php';

preparation_check_library_abi_variants( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-source-subtitle-revision-service.php' );

$scratch_vtt = tempnam( sys_get_temp_dir(), 'iarf-prepare-' );
preparation_check( is_string( $scratch_vtt ), 'Scratch VTT creation failed.' );
try {
	$vtt = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nLocal source subtitle: café.\n";
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write only the unique local scratch fixture.
	preparation_check( strlen( $vtt ) === file_put_contents( $scratch_vtt, $vtt ), 'Scratch VTT write failed.' );
	$input      = array(
		'target_language'             => 'en',
		'track_id'                    => 53,
		'source_id'                   => 89,
		'expected_revision'           => 12,
		'expected_library_version_id' => 444,
		'expected_source_hash'        => str_repeat( 'a', 64 ),
		'idempotency_key'             => 'preparation-test:20261005-0001',
	);
	$file       = array(
		'error'    => UPLOAD_ERR_OK,
		'name'     => 'source.vtt',
		'tmp_name' => $scratch_vtt,
		'type'     => 'text/vtt',
		'size'     => strlen( $vtt ),
	);
	$service    = new IARF_LMS_Source_Subtitle_Revision_Service();
	$normalizer = new ReflectionMethod( $service, 'normalize_request' );
	$normalizer->setAccessible( true );
	$normalized = $normalizer->invoke( $service, 91, $input, $file, 29 );
	preparation_check( is_array( $normalized ), 'Real request normalization failed.' );
	$expected_request_hash = hash(
		'sha256',
		wp_json_encode(
			array(
				'course_id'                   => 91,
				'target_language'             => 'en',
				'track_id'                    => 53,
				'source_id'                   => 89,
				'expected_revision'           => 12,
				'expected_library_version_id' => 444,
				'expected_source_hash'        => str_repeat( 'a', 64 ),
				'file_hash'                   => hash_file( 'sha256', $scratch_vtt ),
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		)
	);
	preparation_check( $expected_request_hash === $normalized['request_hash'], 'Legacy request fingerprint remains derived only from the unchanged REST input and file.' );
	preparation_check( hash_file( 'sha256', $scratch_vtt ) === $normalized['file']['sha256'], 'The request fingerprint uses the exact bounded upload bytes already validated.' );
	preparation_check( ! array_key_exists( 'prepared_revision_id', $input ), 'Prepared revision identity remains internal to the Library hand-off.' );
	$oversize_path = tempnam( sys_get_temp_dir(), 'iarf-caption-cap-' );
	preparation_check( is_string( $oversize_path ), 'Oversize fixture input could not be created.' );
	try {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Bounded synthetic input proves admission before any journal write.
		preparation_check( 2097153 === file_put_contents( $oversize_path, str_repeat( 'a', 2097153 ) ), 'Oversize fixture input was not written completely.' );
		$oversize_file             = $file;
		$oversize_file['tmp_name'] = $oversize_path;
		$oversize_file['size']     = 2097153;
		$oversize_result           = $normalizer->invoke( $service, 91, $input, $oversize_file, 29 );
		preparation_check( is_wp_error( $oversize_result ) && 'source_subtitle_upload_size_invalid' === $oversize_result->get_error_code() && 413 === $oversize_result->get_error_data()['status'] && 0 === Free_Library_Media_Service::$writes, 'Network rejects input above the canonical two-MiB ceiling before a Library hand-off.' );
	} finally {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the fixture-owned temporary input.
		unlink( $oversize_path );
	}
	$seed  = array(
		'id'                        => 7001,
		'course_id'                 => 91,
		'track_id'                  => 53,
		'media_source_id'           => 89,
		'target_language_code'      => 'en',
		'source_language_code'      => 'en',
		'timeline_group'            => 'main',
		'library_item_id'           => 101,
		'predecessor_version_id'    => 444,
		'expected_source_hash'      => str_repeat( 'a', 64 ),
		'expected_content_revision' => 12,
		'idempotency_key_hash'      => $normalized['idempotency_hash'],
		'request_hash'              => $normalized['request_hash'],
		'library_revision_key'      => $normalized['library_revision_key'],
		'actor_user_id'             => 29,
		'grant_id'                  => 0,
		'invite_id'                 => 0,
		'state'                     => 'prepared',
		'prepared_at'               => '2026-10-05 12:00:00',
	);
	$cases = array( 'fresh', 'replay', 'replay_cancelled', 'active', 'unknown', 'conflict', 'body_throw', 'start_false', 'start_throw', 'start_diagnostic', 'intermediate_active', 'intermediate_unknown' );
	foreach ( array( 'fresh', 'replay', 'replay_committed', 'replay_failed', 'replay_cancelled' ) as $route ) {
		foreach ( array( 'false', 'throw', 'diagnostic' ) as $fault ) {
			$cases[] = $route . '_commit_' . $fault;
		}
	}
	foreach ( array( 'missing', 'MyISAM' ) as $fault ) {
		foreach ( LMS_Source_Subtitle_Preparation_DB::footprint() as $suffix ) {
			$cases[] = $fault . ':' . $suffix;
		}
	}
	foreach ( $cases as $case ) {
		IARF_Preparation_Host::$normalizations = 0;
		IARF_Preparation_Host::$salt_schemes   = array();
		IARF_Preparation_Host::$salts          = array();
		IARF_Preparation_Host::$lazy_writes    = 0;
		Free_Library_Media_Service::$requests  = array();
		Free_Library_Media_Service::$writes    = 0;
		$db                                    = new LMS_Source_Subtitle_Preparation_DB();
		if ( 'fresh' !== $case && ! str_starts_with( $case, 'fresh_commit_' ) ) {
			$db->audit = $seed;
		}
		if ( preg_match( '/^replay_(committed|failed|cancelled)_commit_/', $case, $state_match ) ) {
			$db->audit['state'] = $state_match[1];
		}
		if ( 'replay_cancelled' === $case ) {
			$db->audit['state'] = 'cancelled';
		}
		if ( str_contains( $case, '_commit_' ) ) {
			$db->commit_fault = explode( '_commit_', $case )[1];
		}
		if ( str_starts_with( $case, 'start_' ) ) {
			$db->start_fault = substr( $case, 6 );
		}
		if ( 'active' === $case ) {
			$db->active          = true;
			$db->caller_sentinel = array(
				'id'    => 6501,
				'value' => 'caller staged work',
			); }
		if ( str_starts_with( $case, 'intermediate_' ) ) {
			$db->prepare_entry_state = substr( $case, 13 );
		}
		if ( 'unknown' === $case ) {
			$db->unknown = true;
		}
		if ( 'conflict' === $case ) {
			$db->audit['request_hash'] = str_repeat( 'b', 64 );
			$db->rollback_fault        = 'false'; }
		if ( 'body_throw' === $case ) {
			$db->body_fault = 'throw';
		}
		if ( str_contains( $case, ':' ) ) {
			list( $fault, $suffix ) = explode( ':', $case );
			if ( 'missing' === $fault ) {
				unset( $db->engines[ 'wp_' . $suffix ] );
			} else {
				$db->engines[ 'wp_' . $suffix ] = $fault;
			}
		}
		$expected_committed_audit = $db->audit ? $db->audit : $seed;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Inject the standalone database double.
		$GLOBALS['wpdb'] = $db;
		$result          = $service->replace( 91, $input, $file, 29 );
		preparation_check( is_wp_error( $result ) && 0 === $db->unexpected && 0 === Free_Library_Media_Service::$writes && ! $db->suppressed, $case . ': finite expected path and suppression restoration required.' );
		$code = $result->get_error_code();
		preparation_check( 0 === $db->legacy_demotions, $case . ': a source revision the Library did not commit demoted legacy translated captions.' );
		if ( in_array( $case, array( 'active', 'unknown' ), true ) ) {
			preparation_check( 0 === IARF_Preparation_Host::$normalizations && array() === IARF_Preparation_Host::$salt_schemes && 0 === IARF_Preparation_Host::$lazy_writes, $case . ': entry refusal must precede normalization and lazy salt writes.' );
		} else {
			preparation_check( 1 === IARF_Preparation_Host::$normalizations && array( 'iarf_lms_source_subtitle_revision' ) === IARF_Preparation_Host::$salt_schemes && 1 === IARF_Preparation_Host::$lazy_writes, $case . ': unchanged normalization derives the unchanged scheme exactly once on idle.' );
		}

		if ( in_array( $case, array( 'fresh', 'replay' ), true ) ) {
			preparation_check( 'source_subtitle_reconciliation_pending' === $code && array( false ) === $db->receipt_states && ! $db->active, $case . ': receipt boundary must be idle.' );
			preparation_check( array() === array_diff_assoc( $seed, array_diff_key( $db->audit, array( 'failure_code' => true ) ) ) && count( $seed ) === count( array_diff_key( $db->audit, array( 'failure_code' => true ) ) ), $case . ': exact audit values preserved.' );
		} else {
			preparation_check( array() === $db->receipt_states, $case . ': receipt boundary forbidden.' );
			if ( 'replay_cancelled' === $case ) {
				preparation_check( 'source_subtitle_previously_cancelled' === $code && 409 === $result->get_error_data()['status'] && 0 === $db->writes, 'A cancelled replay must answer 409 so the corrected file is submitted with a new key.' );
			}
			if ( str_contains( $case, '_commit_' ) ) {
				preparation_check( 'source_subtitle_prepare_commit_failed' === $code && 500 === $result->get_error_data()['status'] && ! $db->active && in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $db->events, true ), $case . ': failed commit must abort.' );
				if ( 'diagnostic' === $db->commit_fault ) {
					preparation_check( array() === array_diff_assoc( $expected_committed_audit, $db->audit ) && count( $expected_committed_audit ) === count( $db->audit ), $case . ': rollback on idle must preserve the already committed journal despite the checked error.' );
				}
			}
			if ( 'active' === $case ) {
				preparation_check(
					'course_transaction_active' === $code && $db->active && array() === $db->events && array(
						'id'    => 6501,
						'value' => 'caller staged work',
					) === $db->caller_sentinel && 0 === $db->writes,
					'Caller ownership retained.'
				);
			}
			if ( 'unknown' === $case ) {
				preparation_check( 'course_transaction_state_unknown' === $code && array() === $db->events && 0 === $db->writes, 'Unknown state must refuse.' );
			}
			if ( str_starts_with( $case, 'intermediate_' ) ) {
				$expected_code = 'intermediate_active' === $case ? 'course_transaction_active' : 'course_transaction_state_unknown';
				preparation_check( $expected_code === $code && array() === $db->events && array() === $db->admitted && 0 === $db->writes, $case . ': preparation must independently refuse intermediate borrowed state.' );
			}
			if ( 'body_throw' === $case ) {
				preparation_check( 'source_subtitle_prepare_failed' === $code && ! $db->active, 'Owned exception must abort.' );
			}
			if ( str_starts_with( $case, 'start_' ) ) {
				preparation_check(
					'source_subtitle_prepare_transaction_failed' === $code && array(
						'status'    => 503,
						'retryable' => true,
					) === $result->get_error_data() && ! $db->active && 0 === $db->writes,
					'Start cleanup metadata retained.'
				);
			}
			if ( 'conflict' === $case ) {
				preparation_check(
					'source_subtitle_prepare_rollback_failed' === $code && array(
						'status'                  => 503,
						'retryable'               => false,
						'rollback_failed'         => true,
						'reconciliation_required' => true,
					) === $result->get_error_data() && $db->active,
					'Failed rollback requires reconciliation.'
				);
			}
			if ( str_contains( $case, ':' ) ) {
				preparation_check( 'course_transaction_schema_unavailable' === $code && array() === $db->events && 0 === $db->writes, $case . ': schema admission must precede START and DML.' );
			}
		}
		if ( $db->admitted ) {
			preparation_check( array_map( static fn( $suffix ) => 'wp_' . $suffix, LMS_Source_Subtitle_Preparation_DB::footprint() ) === $db->admitted, 'Exact five-table footprint required.' );
		}
	}
	$source_admission_shapes = array(
		'itemless_no_claim'                       => array(
			'item_id'          => 0,
			'is_primary'       => 0,
			'provider_managed' => 0,
			'source_metadata'  => array(),
		),
		'borrowed_nonprimary_no_claim'            => array(
			'item_id'          => 101,
			'is_primary'       => 0,
			'provider_managed' => 0,
			'source_metadata'  => array( 'reference_version_id' => 808 ),
		),
		'borrowed_nonprimary_stale_claim_ignored' => array(
			'item_id'          => 0,
			'is_primary'       => 0,
			'provider_managed' => 1,
			'source_metadata'  => array(
				'lms_upload_claim' => array(
					'course_id'      => 999,
					'track_id'       => 999,
					'language_code'  => 'pl',
					'timeline_group' => 'unrelated',
				),
			),
		),
	);
	foreach ( $source_admission_shapes as $shape_name => $version_shape ) {
		IARF_Preparation_Host::$normalizations = 0;
		IARF_Preparation_Host::$salt_schemes   = array();
		IARF_Preparation_Host::$salts          = array();
		IARF_Preparation_Host::$lazy_writes    = 0;
		Free_Library_Media_Service::$requests  = array();
		Free_Library_Media_Service::$writes    = 0;
		$db                                    = new LMS_Source_Subtitle_Preparation_DB();
		$db->receipt_read_fails                = false;
		$db->version_shape                     = $version_shape;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Inject the standalone database double.
		$GLOBALS['wpdb'] = $db;
		$result          = $service->replace( 91, $input, $file, 29 );
		preparation_check(
			is_wp_error( $result ) && 'source_subtitle_reconciliation_pending' === $result->get_error_code()
			&& 0 === $db->unexpected && ! $db->active && array( false, false ) === $db->receipt_states,
			$shape_name . ': a prepared source reaches the Library hand-off and remains pending on its synthetic ambiguous result.'
		);
		preparation_check(
			'prepared' === $db->audit['state'] && (int) $version_shape['item_id'] === (int) $db->audit['library_item_id']
			&& $normalized['request_hash'] === $db->audit['request_hash'] && 1 === $db->source_fences,
			$shape_name . ': item and non-authority metadata do not weaken the exact ready source fence or legacy journal fingerprint.'
		);
		preparation_check(
			1 === Free_Library_Media_Service::$writes && 1 === count( Free_Library_Media_Service::$requests )
			&& Free_Library_Media_Service::$requests[0]['prepared_revision_id'] === (int) $db->audit['id']
			&& Free_Library_Media_Service::$requests[0]['item_id'] === (int) $version_shape['item_id']
			&& Free_Library_Media_Service::$requests[0]['revision_key'] === $db->audit['library_revision_key'],
			$shape_name . ': only the internal prepared revision id is added to the same-process Library request.'
		);
	}
	$db          = new LMS_Source_Subtitle_Preparation_DB();
	$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
	preparation_check( true === $transaction->require_idle() && true === $transaction->require_idle() && array() === $db->events && array() === $db->admitted && 0 === $db->writes, 'Passive idle probes must admit no tables or controls.' );
	preparation_check( true === $transaction->start( 'prepare_source_subtitle' ) && $transaction->rollback(), 'Passive idle proof must not consume owned start.' );
	$controls = $db->events;
	preparation_check( is_wp_error( $transaction->start( 'prepare_source_subtitle' ) ) && $controls === $db->events, 'Owned start must retain one-shot behavior after idle proof.' );
	$db = new LMS_Source_Subtitle_Preparation_DB();
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Inject the standalone database double.
	$GLOBALS['wpdb'] = $db;
	$invalid         = $file;
	$invalid['type'] = 'application/octet-stream';
	preparation_check( 'source_subtitle_upload_invalid' === $service->replace( 91, $input, $invalid, 29 )->get_error_code() && array() === $db->events, 'Public upload validation retained.' );
	preparation_check( 'source_subtitle_grant_required' === $service->replace( 91, $input, $file, 30 )->get_error_code() && array() === $db->events && 0 === $db->unexpected, 'Public actor authorization retained.' );
	echo 'Source subtitle preparation tests passed: ' . count( $cases ) . " transaction cases plus public normalization/authorization.\n";
} finally {
	if ( is_string( $scratch_vtt ) && is_file( $scratch_vtt ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test's unique local scratch fixture.
		unlink( $scratch_vtt );
	}
}
