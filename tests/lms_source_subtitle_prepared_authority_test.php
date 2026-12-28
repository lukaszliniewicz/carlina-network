<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName -- Repository standalone test naming and WordPress host doubles.
/**
 * Exact prepared source-subtitle authorization with bounded wpdb-shaped rows.
 *
 * @package IARFNetworkTests
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone WordPress host doubles accompany the strict database fixture.
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

/** Return the synthetic request principal for this standalone test. */
function get_current_user_id(): int {
	return $GLOBALS['prepared_authority_actor'];
}

/** Normalize the fixture's WordPress-compatible ID.
 *
 * @param mixed $value Synthetic WordPress-compatible ID.
 * @return int Normalized absolute ID.
 */
function absint( $value ): int {
	return abs( (int) $value );
}

/** Normalize a fixture WordPress key.
 *
 * @param mixed $value Synthetic WordPress key.
 * @return string Normalized key.
 */
function sanitize_key( $value ): string {
	return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) );
}

/** Minimal canonical-language normalizer for the finite fixture values. */
final class IARF_LMS_Localization_Service {
	/** Normalize one synthetic language code.
	 *
	 * @param mixed $language Synthetic language code.
	 * @return string Normalized language.
	 */
	public static function normalize_language( $language ): string {
		return strtolower( trim( str_replace( '_', '-', (string) $language ) ) );
	}
}

/** Explicit manager-policy double; grant paths never consult it. */
final class IARF_LMS_Access_Policy {
	/** Check only the manager state selected by the fixture.
	 *
	 * @param mixed $course Synthetic locked course row.
	 * @param mixed $actor_user_id Explicit request principal.
	 * @return bool Whether the principal currently manages the course.
	 */
	public static function can_manage( $course, $actor_user_id, $lock_staff = false ): bool {
		$database = $GLOBALS['wpdb'] ?? null;
		if ( $database instanceof LMS_Prepared_Authority_DB ) {
			++$database->manager_calls;
			$database->manager_arguments = array( $course, $actor_user_id, $lock_staff );
			if ( 'manager-query-error' === $database->scenario ) {
				$database->last_error = 'synthetic policy lookup failure';
			}
			return $database->manager;
		}
		return false;
	}
}

/** Source-subtitle capability normalizer used by the existing policy owner. */
final class IARF_LMS_Translation_Invitation_Service {
	public const CAPABILITY_SOURCE_SUBTITLES = 'source_subtitles';

	/** Normalize the one capability used by this authority fixture.
	 *
	 * @param mixed $capabilities Stored capability JSON result.
	 * @return array<int,string> Normalized capability names.
	 */
	public static function normalize_capabilities( $capabilities ): array {
		$capabilities = is_array( $capabilities ) ? $capabilities : array();
		if ( ! empty( $capabilities['source_subtitles'] ) || in_array( 'source_subtitles', $capabilities, true ) ) {
			return array( 'source_subtitles' );
		}
		return array();
	}
}

/** Strict read-only current-database fixture for the finite authority method. */
final class LMS_Prepared_Authority_DB {
	/** Prefix for the synthetic WordPress tables.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';
	/** Last synthetic SQL diagnostic.
	 *
	 * @var string
	 */
	public string $last_error = '';
	/** Current synthetic physical connection.
	 *
	 * @var object|null
	 */
	public ?object $dbh;
	/** Whether this fixture has suppressed query errors.
	 *
	 * @var bool
	 */
	public bool $suppressed = false;
	/** Caller-owned transaction sentinel that the operation must preserve.
	 *
	 * @var bool
	 */
	public bool $caller_transaction_active = true;
	/** Number of bounded current-database reads.
	 *
	 * @var int
	 */
	public int $reads = 0;
	/** Number of explicit manager-policy rechecks.
	 *
	 * @var int
	 */
	public int $manager_calls = 0;
	/** Number of forbidden SQL control or mutation calls.
	 *
	 * @var int
	 */
	public int $forbidden_calls = 0;
	/** Number of reads on a replacement connection.
	 *
	 * @var int
	 */
	public int $replacement_reads = 0;
	/** Arguments supplied to manager policy.
	 *
	 * @var array<int,mixed>
	 */
	public array $manager_arguments = array();
	/** Read families exercised by the case.
	 *
	 * @var array<int,string>
	 */
	public array $read_types = array();
	/** Prepared SQL consumed by the fixture.
	 *
	 * @var array<int,string>
	 */
	public array $queries = array();
	/** Current case identifier.
	 *
	 * @var string
	 */
	public string $scenario;
	/** Whether the actor is still a current course manager.
	 *
	 * @var bool
	 */
	public bool $manager = true;
	/** Raw prepared audit row returned by the fixture.
	 *
	 * @var array<string,string|null>
	 */
	public array $audit;
	/** Raw course row returned by the fixture.
	 *
	 * @var array<string,string|null>
	 */
	public array $course;
	/** Raw track/source join row returned by the fixture.
	 *
	 * @var array<string,string|null>
	 */
	public array $source;
	/** Raw syllabus or attachment relationship row.
	 *
	 * @var array<string,string|null>
	 */
	public array $entity;
	/** Raw saved invitation row.
	 *
	 * @var array<string,string|null>
	 */
	public array $invite;
	/** Raw saved grant row.
	 *
	 * @var array<string,string|null>
	 */
	public array $grant;
	/** Whether the target language is in the synthetic enabled registry.
	 *
	 * @var bool
	 */
	public bool $target_enabled = true;
	/** Whether this instance represents an unused replacement connection.
	 *
	 * @var bool
	 */
	private bool $replacement;

	/** Initialize one complete finite raw-row scenario.
	 *
	 * @param string $scenario Prepared authority case name.
	 * @param bool   $replacement Whether this is an unused replacement connection.
	 */
	public function __construct( string $scenario, bool $replacement = false ) {
		$this->scenario    = $scenario;
		$this->replacement = $replacement;
		$this->dbh         = new stdClass();
		$this->audit       = array(
			'id'                        => '77',
			'actor_user_id'             => '8',
			'library_revision_key'      => 'source-revision-key-0001',
			'state'                     => 'prepared',
			'course_id'                 => '41',
			'track_id'                  => '53',
			'media_source_id'           => '89',
			'library_item_id'           => '0',
			'predecessor_version_id'    => '444',
			'expected_content_revision' => '12',
			'source_language_code'      => 'en',
			'target_language_code'      => 'de',
			'timeline_group'            => 'main',
			'expected_source_hash'      => str_repeat( 'a', 64 ),
			'grant_id'                  => '0',
			'invite_id'                 => '0',
		);
		$this->course      = array(
			'id'               => '41',
			'content_revision' => '12',
			'source_language'  => 'en',
		);
		$this->source      = array(
			'track_id'           => '53',
			'course_id'          => '41',
			'entity_type'        => 'course',
			'entity_id'          => '41',
			'role'               => 'subtitle',
			'language_code'      => 'en',
			'timeline_group'     => 'main',
			'track_status'       => 'ready',
			'source_id'          => '89',
			'library_version_id' => '444',
			'is_default'         => '1',
			'source_status'      => 'processing',
			'source_hash'        => str_repeat( 'a', 64 ),
		);
		$this->entity      = array(
			'id'        => '56',
			'course_id' => '41',
		);
		$this->invite      = array(
			'id'                 => '9',
			'course_id'          => '41',
			'language_code'      => 'de',
			'status'             => 'claimed',
			'claimed_by_user_id' => '8',
			'revoked_at'         => null,
		);
		$this->grant       = array(
			'id'                => '3',
			'invite_id'         => '9',
			'course_id'         => '41',
			'language_code'     => 'de',
			'user_id'           => '8',
			'capabilities_json' => '["source_subtitles"]',
			'revoked_at'        => null,
		);
		$this->configure_scenario();
	}

	/** Configure only the finite source/audit cells exercised by one case. */
	private function configure_scenario(): void {
		if ( 'manager-positive-item' === $this->scenario ) {
			$this->audit['library_item_id'] = '101';
		}
		if ( 'manager-source-language-exception' === $this->scenario ) {
			$this->audit['target_language_code'] = 'en';
		}
		if ( 'manager-lost' === $this->scenario ) {
			$this->manager = false;
		}
		if ( str_starts_with( $this->scenario, 'grant-' ) || 'invite-revoked' === $this->scenario ) {
			$this->manager            = false;
			$this->audit['grant_id']  = '3';
			$this->audit['invite_id'] = '9';
		}
		if ( 'grant-allow' === $this->scenario ) {
			$this->source['entity_type'] = 'course';
		}
		if ( 'grant-revoked' === $this->scenario ) {
			$this->grant['revoked_at'] = '2026-10-30 12:00:00';
		}
		if ( 'invite-revoked' === $this->scenario ) {
			$this->invite['revoked_at'] = '2026-10-30 12:00:00';
		}
		if ( 'grant-missing-capability' === $this->scenario ) {
			$this->grant['capabilities_json'] = '["localizations"]';
		}
		if ( 'grant-wrong-user' === $this->scenario ) {
			$this->grant['user_id'] = '99';
		}
		if ( 'grant-wrong-course' === $this->scenario ) {
			$this->grant['course_id'] = '42';
		}
		if ( 'grant-wrong-target' === $this->scenario ) {
			$this->grant['language_code'] = 'fr';
		}
		if ( 'grant-wrong-invite-target' === $this->scenario ) {
			$this->invite['language_code'] = 'fr';
		}
		if ( 'grant-wrong-id' === $this->scenario ) {
			$this->grant['id'] = '4';
		}
		if ( 'grant-access-ended' === $this->scenario || 'grant-access-open' === $this->scenario ) {
			$this->invite['access_until'] = 'grant-access-ended' === $this->scenario ? '2020-01-01 00:00:00' : '2999-01-01 00:00:00';
		}
		if ( 'grant-wrong-saved-invite' === $this->scenario ) {
			$this->invite['id'] = '10';
		}
		if ( 'grant-missing-target' === $this->scenario ) {
			$this->target_enabled = false;
		}
		if ( 'context-source-pointer' === $this->scenario ) {
			$this->source['library_version_id'] = '445';
		}
		if ( 'context-source-hash' === $this->scenario ) {
			$this->source['source_hash'] = str_repeat( 'b', 64 );
		}
		if ( 'context-source-status' === $this->scenario ) {
			$this->source['source_status'] = 'ready';
		}
		if ( 'context-track-status' === $this->scenario ) {
			$this->source['track_status'] = 'processing';
		}
		if ( 'context-nondefault' === $this->scenario ) {
			$this->source['is_default'] = '0';
		}
		if ( 'context-source-language' === $this->scenario ) {
			$this->source['language_code'] = 'de';
		}
		if ( 'context-timeline' === $this->scenario ) {
			$this->source['timeline_group'] = 'alternate';
		}
		if ( 'context-track-id' === $this->scenario ) {
			$this->source['track_id'] = '54';
		}
		if ( 'context-source-id' === $this->scenario ) {
			$this->source['source_id'] = '90';
		}
		if ( 'context-course-revision' === $this->scenario ) {
			$this->course['content_revision'] = '13';
		}
		if ( 'context-course-language' === $this->scenario ) {
			$this->course['source_language'] = 'fr';
		}
		if ( 'context-course-entity-mismatch' === $this->scenario ) {
			$this->source['entity_id'] = '42';
		}
		if ( 'context-syllabus' === $this->scenario || 'context-attachment' === $this->scenario || 'context-entity-missing' === $this->scenario ) {
			$this->source['entity_type'] = 'context-attachment' === $this->scenario ? 'attachment' : 'syllabus';
			$this->source['entity_id']   = '56';
		}
		if ( 'context-entity-missing' === $this->scenario ) {
			$this->entity = array();
		}
		if ( 'audit-missing' === $this->scenario ) {
			$this->audit = array();
		}
		if ( 'audit-actor-mismatch' === $this->scenario ) {
			$this->audit['actor_user_id'] = '99';
		}
		if ( 'audit-key-mismatch' === $this->scenario ) {
			$this->audit['library_revision_key'] = 'another-revision-key-0001';
		}
		if ( 'audit-not-prepared' === $this->scenario ) {
			$this->audit['state'] = 'committed';
		}
		if ( 'audit-id-mismatch' === $this->scenario ) {
			$this->audit['id'] = '78';
		}
		if ( 'malformed-native-cell' === $this->scenario ) {
			$this->audit['actor_user_id'] = 8;
		}
	}

	/** Change synthetic SQL error suppression.
	 *
	 * @param bool $suppress Whether errors should be suppressed.
	 * @return bool Prior suppression state.
	 */
	public function suppress_errors( $suppress = true ): bool {
		$previous         = $this->suppressed;
		$this->suppressed = (bool) $suppress;
		return $previous;
	}

	/** Expand only the WordPress placeholders used by this method.
	 *
	 * @param string $query Prepared SQL template.
	 * @param mixed  ...$arguments SQL binding values.
	 * @return string Prepared SQL.
	 * @throws RuntimeException When fixture bindings do not match the SQL.
	 */
	public function prepare( string $query, ...$arguments ): string {
		$bindings = 1 === count( $arguments ) && is_array( $arguments[0] ) ? $arguments[0] : $arguments;
		$index    = 0;
		$prepared = preg_replace_callback(
			'/%([ids])/',
			static function ( array $placeholder ) use ( $bindings, &$index ): string {
				if ( ! array_key_exists( $index, $bindings ) ) {
					throw new RuntimeException( 'Fixture binding is missing.' );
				}
					$value = (string) $bindings[ $index++ ];
				if ( 'i' === $placeholder[1] ) {
					return '`' . str_replace( '`', '``', $value ) . '`';
				}
				if ( 'd' === $placeholder[1] ) {
					return (string) (int) $value;
				}
					return "'" . str_replace( "'", "''", $value ) . "'";
			},
			$query
		);
		if ( ! is_string( $prepared ) || count( $bindings ) !== $index ) {
			throw new RuntimeException( 'Fixture binding shape is invalid.' );
		}
		return $prepared;
	}

	/** Return a scripted row set for one bounded SELECT.
	 *
	 * @param string $query Prepared bounded SELECT.
	 * @param mixed  $output Requested wpdb output shape.
	 * @return array<int,array<string,mixed>> Raw database rows.
	 * @throws RuntimeException For SQL outside the accepted read contract.
	 */
	public function get_results( string $query, $output = null ): array {
		++$this->reads;
		if ( $this->replacement ) {
			++$this->replacement_reads;
		}
		if ( ARRAY_A !== $output ) {
			throw new RuntimeException( 'The service must request ARRAY_A rows.' );
		}
		$is_engine = str_starts_with( $query, 'SELECT TABLE_NAME AS table_name,ENGINE AS engine FROM information_schema.TABLES ' );
		$is_schema_probe = str_contains( $query, 'information_schema.COLUMNS' );
		if ( ! $is_engine && ! $is_schema_probe && ! str_ends_with( $query, ' FOR UPDATE' ) ) {
			throw new RuntimeException( 'Every current relationship read must retain FOR UPDATE.' );
		}
		if ( $is_engine && str_contains( $query, ' FOR UPDATE' ) ) {
			throw new RuntimeException( 'The information_schema engine census is the sole unlocked read.' );
		}
		$this->queries[]    = $query;
		$type               = $this->query_type( $query, $is_engine );
		$this->read_types[] = $type;
		$this->last_error   = '';
		if ( in_array( $this->scenario, array( 'query-error', 'query-throw' ), true ) && 1 === $this->reads ) {
			if ( 'query-throw' === $this->scenario ) {
				throw new RuntimeException( 'synthetic read exception' );
			}
			$this->last_error = 'synthetic SQL error';
		}
		$rows = $this->rows_for( $type );
		if ( 'global-drift' === $this->scenario && 1 === $this->reads ) {
			$GLOBALS['prepared_authority_replacement'] = new self( 'replacement', true );
			$GLOBALS['wpdb']                           = $GLOBALS['prepared_authority_replacement']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate concurrent connection replacement inside a read callback.
		} elseif ( 'driver-drift' === $this->scenario && 1 === $this->reads ) {
			$this->dbh = new stdClass();
		} elseif ( 'prefix-drift' === $this->scenario && 1 === $this->reads ) {
			$this->prefix = 'replacement_';
		} elseif ( 'principal-drift' === $this->scenario && 1 === $this->reads ) {
			$GLOBALS['prepared_authority_actor'] = 99;
		}
		return $rows;
	}

	/** Classify a prepared query against the finite fixture contract.
	 *
	 * @param string $query Prepared SQL.
	 * @param bool   $is_engine Whether this is the engine census.
	 * @return string Read family name.
	 * @throws RuntimeException For an unrecognized query.
	 */
	private function query_type( string $query, bool $is_engine ): string {
		if ( $is_engine ) {
			return 'engines';
		}
		if ( str_starts_with( $query, 'SELECT * FROM `wp_iarf_lms_source_subtitle_revisions`' ) ) {
			return 'audit';
		}
		if ( str_starts_with( $query, 'SELECT * FROM `wp_iarf_lms_courses`' ) ) {
			return 'course';
		}
		if ( str_starts_with( $query, 'SELECT t.id AS track_id' ) ) {
			return 'source';
		}
		if ( str_starts_with( $query, 'SELECT id,course_id FROM `wp_iarf_lms_syllabus`' ) ) {
			return 'entity';
		}
		if ( str_starts_with( $query, 'SELECT id,course_id FROM `wp_iarf_lms_attachments`' ) ) {
			return 'entity';
		}
		if ( str_starts_with( $query, 'SELECT cl.course_id,cl.language_code' ) ) {
			return 'languages';
		}
		if ( str_contains( $query, 'information_schema.COLUMNS' ) ) {
			return 'invite_columns';
		}
		if ( str_starts_with( $query, 'SELECT id,course_id,language_code,status,claimed_by_user_id,revoked_at' ) ) {
			return 'invite';
		}
		if ( str_starts_with( $query, 'SELECT id,invite_id,course_id,language_code,user_id,capabilities_json,revoked_at FROM `wp_iarf_lms_translation_grants`' ) ) {
			return 'grant';
		}
		throw new RuntimeException( 'Unexpected prepared SQL reached the authority fixture.' );
	}

	/** Build raw wpdb-shaped rows for one recognized read family.
	 *
	 * @param string $type Recognized query family.
	 * @return array<int,array<string,mixed>> Scripted raw wpdb rows.
	 * @throws RuntimeException When the engine query changes unexpectedly.
	 */
	private function rows_for( string $type ): array {
		if ( 'engines' === $type ) {
			$tables = array_map(
				static fn( string $suffix ): string => 'wp_' . $suffix,
				array(
					'iarf_lms_source_subtitle_revisions',
					'iarf_lms_course_staff',
					'iarf_lms_courses',
					'iarf_lms_media_tracks',
					'iarf_lms_media_sources',
					'iarf_lms_course_languages',
					'iarf_lms_translation_grants',
					'iarf_lms_translation_invites',
					'iarf_lms_syllabus',
					'iarf_lms_attachments',
					'iarf_content_languages',
				)
			);
			sort( $tables, SORT_STRING );
			$bound = array();
			preg_match_all( "/'([^']+)'/", $this->queries[ array_key_last( $this->queries ) ], $bound );
			if ( ( $bound[1] ?? array() ) !== $tables || ! str_contains( $this->queries[ array_key_last( $this->queries ) ], 'ORDER BY BINARY TABLE_NAME LIMIT 12' ) ) {
				throw new RuntimeException( 'The engine proof must bind the bytewise-sorted eleven-table footprint.' );
			}
			if ( 'missing-engine' === $this->scenario ) {
				array_pop( $tables );
			}
			$rows = array_map(
				static fn( string $table ): array => array(
					'table_name' => $table,
					'engine'     => 'InnoDB',
				),
				$tables
			);
			if ( 'non-innodb' === $this->scenario && isset( $rows[0] ) ) {
				$rows[0]['engine'] = 'MyISAM';
			}
			if ( 'malformed-engine-cell' === $this->scenario && isset( $rows[0] ) ) {
				$rows[0]['engine'] = 1;
			}
			return $rows;
		}
		if ( 'audit' === $type ) {
			return 'audit-missing' === $this->scenario ? array() : array( $this->audit );
		}
		if ( 'course' === $type ) {
			return array( $this->course );
		}
		if ( 'source' === $type ) {
			return array( $this->source );
		}
		if ( 'entity' === $type ) {
			return 'context-entity-missing' === $this->scenario ? array() : array( $this->entity );
		}
		if ( 'languages' === $type ) {
			if ( ! $this->target_enabled ) {
				return array();
			}
			return array(
				array(
					'course_id'     => '41',
					'language_code' => $this->audit['target_language_code'],
				),
			);
		}
		if ( 'invite_columns' === $type ) {
			return in_array( $this->scenario, array( 'grant-access-ended', 'grant-access-open' ), true ) ? array( array( 'column_name' => 'access_until' ) ) : array();
		}
		if ( 'invite' === $type ) {
			return array( $this->invite );
		}
		if ( 'grant' === $type ) {
			return array( $this->grant );
		}
		throw new RuntimeException( 'Unexpected fixture query family.' );
	}

	/** Reject SQL mutation or transaction control from this read-only operation.
	 *
	 * @param string $query SQL passed to wpdb::query().
	 * @throws RuntimeException Always; mutation is outside this fixture contract.
	 */
	public function query( string $query ) {
		unset( $query );
		++$this->forbidden_calls;
		throw new RuntimeException( 'The prepared authority operation must not control SQL transactions or mutate rows.' );
	}

	/** Reject every other wpdb call not in the bounded query interface.
	 *
	 * @param string           $method Unexpected wpdb method name.
	 * @param array<int,mixed> $arguments Unexpected method arguments.
	 * @throws RuntimeException Always; unknown database calls are outside the contract.
	 */
	public function __call( string $method, array $arguments ) {
		unset( $method, $arguments );
		++$this->forbidden_calls;
		throw new RuntimeException( 'Unexpected wpdb call.' );
	}
}

/** Trap provider HTTP access during the authority-only operation.
 *
 * @param mixed $url Provider URL that must never be used here.
 * @throws RuntimeException Always; provider I/O is outside the contract.
 */
function wp_remote_get( $url ) {
	unset( $url );
	++$GLOBALS['prepared_authority_provider_calls'];
	throw new RuntimeException( 'Provider I/O is forbidden in the prepared authority operation.' );
}

/** Run one prepared authority case against a fresh synthetic database.
 *
 * @param string $scenario Case identifier.
 * @param int    $revision_id Prepared audit ID.
 * @param string $revision_key Exact Library revision key.
 * @param int    $actor Explicit WordPress principal.
 * @return array{response:array<string,mixed>,database:?LMS_Prepared_Authority_DB} Result and original connection.
 */
function prepared_authority_run( string $scenario, int $revision_id = 77, string $revision_key = 'source-revision-key-0001', int $actor = 8 ): array {
	$GLOBALS['prepared_authority_actor']          = 'ambient-mismatch' === $scenario ? 99 : $actor;
	$GLOBALS['prepared_authority_provider_calls'] = 0;
	$GLOBALS['prepared_authority_replacement']    = null;
	if ( 'missing-database' === $scenario ) {
		$GLOBALS['wpdb'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone missing-host fixture.
		$database        = null;
	} else {
		$database = new LMS_Prepared_Authority_DB( $scenario );
		if ( 'missing-driver' === $scenario ) {
			$database->dbh = null;
		}
		$GLOBALS['wpdb'] = $database; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone database fixture only.
	}
	$service  = new IARF_LMS_Source_Subtitle_Revision_Service();
	$response = $service->authorize_prepared_revision( $revision_id, $revision_key, $actor );
	return array(
		'response' => $response,
		'database' => $database,
	);
}

/** Assert one finite prepared authority fixture expectation.
 *
 * @param bool   $condition Whether the expectation passed.
 * @param string $message Failure message shown to the local operator.
 */
function prepared_authority_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Prepared source-subtitle authority failed: {$message}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI fixture reports local assertion failures.
		exit( 1 );
	}
}

/** Assert the finite Network response and absence of provider locators.
 *
 * @param array<string,mixed> $response Network authority response.
 * @param string              $scenario Case identifier.
 */
function prepared_authority_check_shape( array $response, string $scenario ): void {
	$keys = array_keys( $response );
	sort( $keys );
	$expected = array( 'contract_version', 'decision', 'identity', 'prepared_revision_id', 'reason' );
	sort( $expected );
	prepared_authority_assert( $keys === $expected, "{$scenario}: Network response has the exact five-key shape" );
	prepared_authority_assert( 1 === $response['contract_version'] && 77 === $response['prepared_revision_id'], "{$scenario}: native contract and prepared ID" );
	$encoded = json_encode( $response, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone fixture serializes a local CLI result without booting WordPress.
	prepared_authority_assert( false === strpos( $encoded, 'provider_ref' ) && false === strpos( $encoded, 'source_url' ), "{$scenario}: response does not expose provider locators" );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-source-subtitle-revision-service.php';

$expected_identity = array(
	'course_id'                 => 41,
	'track_id'                  => 53,
	'media_source_id'           => 89,
	'library_item_id'           => 0,
	'predecessor_version_id'    => 444,
	'expected_content_revision' => 12,
	'source_language_code'      => 'en',
	'target_language_code'      => 'de',
	'timeline_group'            => 'main',
	'expected_source_hash'      => str_repeat( 'a', 64 ),
	'entity_type'               => 'course',
	'entity_id'                 => 41,
);
$success_cases     = array(
	'manager-itemless-course'           => array(
		'item'      => 0,
		'entity'    => 'course',
		'entity_id' => 41,
	),
	'manager-positive-item'             => array(
		'item'      => 101,
		'entity'    => 'course',
		'entity_id' => 41,
	),
	'manager-source-language-exception' => array(
		'item'      => 0,
		'entity'    => 'course',
		'entity_id' => 41,
	),
	'grant-allow'                       => array(
		'item'      => 0,
		'entity'    => 'course',
		'entity_id' => 41,
	),
	'grant-access-open'                 => array(
		'item'      => 0,
		'entity'    => 'course',
		'entity_id' => 41,
	),
	'context-syllabus'                  => array(
		'item'      => 0,
		'entity'    => 'syllabus',
		'entity_id' => 56,
	),
	'context-attachment'                => array(
		'item'      => 0,
		'entity'    => 'attachment',
		'entity_id' => 56,
	),
);
foreach ( $success_cases as $scenario => $shape ) {
	$run      = prepared_authority_run( $scenario );
	$response = $run['response'];
	$database = $run['database'];
	prepared_authority_check_shape( $response, $scenario );
	prepared_authority_assert( 'allow' === $response['decision'] && 'prepared_source_authorized' === $response['reason'], "{$scenario}: exact prepared-source allow" );
	$expected_identity['library_item_id']      = $shape['item'];
	$expected_identity['target_language_code'] = 'manager-source-language-exception' === $scenario ? 'en' : 'de';
	$expected_identity['entity_type']          = $shape['entity'];
	$expected_identity['entity_id']            = $shape['entity_id'];
	prepared_authority_assert( $expected_identity === $response['identity'], "{$scenario}: exact twelve-field native identity" );
	prepared_authority_assert( $database instanceof LMS_Prepared_Authority_DB && false === $database->suppressed, "{$scenario}: SQL error suppression is restored" );
	prepared_authority_assert( $database->caller_transaction_active && 0 === $database->forbidden_calls, "{$scenario}: caller transaction sentinel stays unchanged" );
	prepared_authority_assert( 0 === $database->forbidden_calls && 0 === $GLOBALS['prepared_authority_provider_calls'], "{$scenario}: no SQL mutation or provider call" );
	if ( str_starts_with( $scenario, 'manager-' ) ) {
		prepared_authority_assert( 1 === $database->manager_calls && 8 === $database->manager_arguments[1] && true === $database->manager_arguments[2], "{$scenario}: explicit manager principal requires current staff authority" );
	}
	if ( 'manager-source-language-exception' === $scenario ) {
		prepared_authority_assert( ! in_array( 'languages', $database->read_types, true ) && ! in_array( 'invite', $database->read_types, true ) && ! in_array( 'grant', $database->read_types, true ), 'manager source-language target needs no target registry or grant' );
	}
	if ( 'grant-allow' === $scenario ) {
		prepared_authority_assert( in_array( 'languages', $database->read_types, true ) && in_array( 'invite', $database->read_types, true ) && in_array( 'grant', $database->read_types, true ), 'translator allow rereads enabled target and exact saved invite/grant' );
		prepared_authority_assert( 0 === $database->manager_calls, 'translator grant is independent of manager policy' );
	}
}

foreach ( array( 'grant-revoked', 'invite-revoked', 'grant-missing-capability', 'grant-wrong-user', 'grant-wrong-course', 'grant-wrong-target', 'grant-wrong-invite-target', 'grant-wrong-id', 'grant-wrong-saved-invite', 'grant-missing-target', 'grant-access-ended' ) as $scenario ) {
	$run = prepared_authority_run( $scenario );
	prepared_authority_check_shape( $run['response'], $scenario );
	prepared_authority_assert( 'deny' === $run['response']['decision'] && 'policy_denied' === $run['response']['reason'] && null === $run['response']['identity'], "{$scenario}: stale or mismatched saved grant is denied" );
}
$run = prepared_authority_run( 'manager-lost' );
prepared_authority_check_shape( $run['response'], 'manager-lost' );
prepared_authority_assert( 'deny' === $run['response']['decision'] && 'policy_denied' === $run['response']['reason'] && null === $run['response']['identity'], 'lost manager is denied when the prepared audit records grant zero' );
prepared_authority_assert( ! in_array( 'invite', $run['database']->read_types, true ) && ! in_array( 'grant', $run['database']->read_types, true ), 'a newly available grant is never adopted for the old manager audit' );

foreach ( array( 'context-source-pointer', 'context-source-hash', 'context-source-status', 'context-track-status', 'context-nondefault', 'context-source-language', 'context-timeline', 'context-track-id', 'context-source-id', 'context-course-revision', 'context-course-language', 'context-course-entity-mismatch', 'context-entity-missing' ) as $scenario ) {
	$run = prepared_authority_run( $scenario );
	prepared_authority_check_shape( $run['response'], $scenario );
	prepared_authority_assert( 'deny' === $run['response']['decision'] && 'context_changed' === $run['response']['reason'] && null === $run['response']['identity'], "{$scenario}: stale course/source/entity fence is denied" );
	if ( in_array( $scenario, array( 'context-syllabus', 'context-attachment', 'context-entity-missing' ), true ) ) {
		prepared_authority_assert( in_array( 'entity', $run['database']->read_types, true ), "{$scenario}: typed entity relationship is locked and checked" );
	}
}

foreach (
	array(
		'audit-missing'         => array( 'deny', 'revision_not_found' ),
		'audit-actor-mismatch'  => array( 'deny', 'actor_mismatch' ),
		'audit-key-mismatch'    => array( 'deny', 'context_changed' ),
		'audit-not-prepared'    => array( 'deny', 'revision_not_prepared' ),
		'audit-id-mismatch'     => array( 'unavailable', 'source_revision_lookup_failed' ),
		'malformed-native-cell' => array( 'unavailable', 'source_revision_lookup_failed' ),
		'missing-database'      => array( 'unavailable', 'source_revision_lookup_failed' ),
		'missing-driver'        => array( 'unavailable', 'source_revision_lookup_failed' ),
		'missing-engine'        => array( 'unavailable', 'schema_unready' ),
		'non-innodb'            => array( 'unavailable', 'schema_unready' ),
		'malformed-engine-cell' => array( 'unavailable', 'source_revision_lookup_failed' ),
		'query-error'           => array( 'unavailable', 'source_revision_lookup_failed' ),
		'query-throw'           => array( 'unavailable', 'source_revision_lookup_failed' ),
		'manager-query-error'   => array( 'unavailable', 'authorization_failed' ),
		'global-drift'          => array( 'unavailable', 'source_revision_lookup_failed' ),
		'driver-drift'          => array( 'unavailable', 'source_revision_lookup_failed' ),
		'prefix-drift'          => array( 'unavailable', 'source_revision_lookup_failed' ),
		'principal-drift'       => array( 'unavailable', 'source_revision_lookup_failed' ),
		'ambient-mismatch'      => array( 'deny', 'invalid_request' ),
	) as $scenario => $expected
) {
	$run = prepared_authority_run( $scenario );
	prepared_authority_check_shape( $run['response'], $scenario );
	prepared_authority_assert( $expected[0] === $run['response']['decision'] && $expected[1] === $run['response']['reason'], "{$scenario}: exact fail-closed decision/reason" );
	prepared_authority_assert( null === $run['response']['identity'], "{$scenario}: non-allow result has no identity" );
	if ( $run['database'] instanceof LMS_Prepared_Authority_DB ) {
		prepared_authority_assert( 0 === $run['database']->forbidden_calls && false === $run['database']->suppressed, "{$scenario}: no forbidden calls and restored error mode" );
	}
	if ( str_ends_with( $scenario, '-drift' ) ) {
		prepared_authority_assert( 1 === $run['database']->reads, "{$scenario}: context drift stops before another read" );
	}
	if ( 'global-drift' === $scenario ) {
		prepared_authority_assert( $GLOBALS['prepared_authority_replacement'] instanceof LMS_Prepared_Authority_DB && 0 === $GLOBALS['prepared_authority_replacement']->replacement_reads, 'global database replacement receives no query' );
	}
}

foreach ( array( 'query-error', 'query-throw', 'global-drift', 'driver-drift', 'prefix-drift', 'principal-drift' ) as $scenario ) {
	$run = prepared_authority_run( $scenario );
	if ( $run['database'] instanceof LMS_Prepared_Authority_DB ) {
		prepared_authority_assert( 1 === $run['database']->reads, "{$scenario}: no SQL follows a failed/current-context read" );
		prepared_authority_assert( $run['database']->caller_transaction_active, "{$scenario}: caller transaction remains untouched" );
	}
}

$run = prepared_authority_run( 'non-targeted-manager-language-registration' );
prepared_authority_check_shape( $run['response'], 'non-targeted-manager-language-registration' );
prepared_authority_assert( 'allow' === $run['response']['decision'] && in_array( 'languages', $run['database']->read_types, true ), 'manager can target a different language only when its course language remains enabled' );

echo "Prepared source-subtitle Network authority fixture passed.\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain CLI acceptance result.
