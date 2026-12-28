<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName,Generic.Files.OneObjectStructurePerFile.MultipleFound,Universal.Files.SeparateFunctionsFromOO.Mixed -- Shared fixed test protocol deliberately declares its explicit WordPress and provider boundary stubs.
/**
 * Fixed SQL-aware promotion protocol using the real owner and state probe.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName -- This shared fixed protocol deliberately declares WordPress and provider test stubs.
define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
define( 'OBJECT_K', 'OBJECT_K' );
require_once dirname( __DIR__ ) . '/lms_course_lifecycle_transaction_test.php';
require_once __DIR__ . '/lms-publication-admission-probe.php';

/**
 * Return the fixed native time and record required WordPress inputs.
 *
 * @param string $type Fixed protocol input.
 * @param bool   $gmt Fixed protocol input.
 * @return mixed Fixed protocol result.
 */
function current_time( string $type = 'mysql', bool $gmt = false ): string {
	$GLOBALS['promotion_time_input'] = array( $type, $gmt );
	return '2026-10-06 12:00:00'; }
/**
 * Model the native WordPress JSON helper for fixed fixture data.
 *
 * @param mixed $value Fixed protocol input.
 * @param int   $flags Fixed protocol input.
 * @return mixed Fixed protocol result.
 */
function wp_json_encode( $value, int $flags = 0 ) {
	return json_encode( $value, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- This is the wp_json_encode fixture implementation.
}
/**
 * Model finite native key normalization.
 *
 * @param mixed $value Fixed protocol input.
 * @return mixed Fixed protocol result.
 */
function sanitize_key( $value ): string {
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
/** Read the actual simulated ambient principal.
 *
 * @return int Current principal.
 */
function get_current_user_id(): int {
	return $GLOBALS['promotion_actor']; }
/**
 * Switch the simulated worker principal.
 *
 * @param int $id Fixed protocol input.
 * @return mixed Fixed protocol result.
 */
function wp_set_current_user( int $id ): void {
	$GLOBALS['promotion_actor'] = $id; }
/**
 * Record detached activity transport.
 *
 * @param mixed ...$args Fixed protocol input.
 * @return mixed Fixed protocol result.
 */
function do_action( ...$args ): void {
		$GLOBALS['promotion_arguments'][] = array( __FUNCTION__, $args );
	$GLOBALS['promotion_events'][]        = 'activity-action'; }
/**
 * Model absent existing transport while recording its arguments.
 *
 * @param mixed ...$args Fixed protocol input.
 * @return mixed Fixed protocol result.
 */
function as_has_scheduled_action( ...$args ): bool {
		$GLOBALS['promotion_arguments'][] = array( __FUNCTION__, $args );
	return false; }
/**
 * Record detached transport scheduling.
 *
 * @param mixed ...$args Fixed protocol input.
 * @return mixed Fixed protocol result.
 */
function as_schedule_single_action( ...$args ): int {
		$GLOBALS['promotion_arguments'][] = array( __FUNCTION__, $args );
	$GLOBALS['promotion_events'][]        = 'scheduled';
	return 1; }

/** Fixed IARF LMS Access Policy boundary stub. */
final class IARF_LMS_Access_Policy {
	/**
	 * Evaluate the fixed explicit-principal policy protocol.
	 *
	 * @param mixed $course Fixed protocol input.
	 * @param mixed $actor Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public static function can_manage( $course, $actor ): bool {
		$db           = $GLOBALS['promotion_original'];
		$db->events[] = 'policy:' . $actor;
		if ( ! empty( $db->faults['policy_actor_drift'] ) ) {
			$GLOBALS['promotion_actor'] = 8;
		}
		return ! ( $db->faults['deny'] ?? false ) && ! ( 2 === $db->starts && ( $db->faults['deny_final'] ?? false ) );
	}
}
/** Fixed IARF LMS Metrics Service boundary stub. */
final class IARF_LMS_Metrics_Service {
	/**
	 * Return deterministic timing for worker assertions.
	 *
	 * @param mixed $time Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public static function elapsed_ms( $time ): int {
		$GLOBALS['promotion_time_input'][] = $time;
		return 1; }
	/**
	 * Record the metrics transport boundary.
	 *
	 * @param mixed ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public static function record( ...$args ): void {
		$GLOBALS['promotion_arguments'][] = array( __FUNCTION__, $args );
		$GLOBALS['promotion_events'][]    = 'metric'; }
}
/** Fixed IARF Course Service boundary stub. */
final class IARF_Course_Service {
	/**
	 * Prove detached provider reconciliation and record execution.
	 *
	 * @param mixed ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function reconcile_publication_integrations( ...$args ) {
		$GLOBALS['promotion_arguments'][] = array( __FUNCTION__, $args );
		$db                               = $GLOBALS['promotion_original'];
		promotion_expect( false === $db->transaction_open, 'provider SQL was not detached' );
		$db->events[] = 'integrations-reconciled';
		$integration_state = array(
			'syllabus' => array(),
			'zoom'     => array(),
		);
		if ( ! empty( $db->faults['finalized_snapshot'] ) ) {
			$integration_state['syllabus']['31'] = array( 'calendar_event_id' => 991 );
			$integration_state['notification_receipt'] = array(
				'announcements' => array( 'status' => 'queued' ),
				'reminders'     => array( 'status' => 'queued', 'count' => 2 ),
			);
		}
		return $integration_state;
	}
	/**
	 * Inject fixed borrowed helper failures under the actual owner.
	 *
	 * @param mixed ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function apply_publication_integration_state( ...$args ) {
		$GLOBALS['promotion_arguments'][] = array( __FUNCTION__, $args );
		$db                               = $GLOBALS['promotion_original'];
		promotion_expect( true === $db->transaction_open, 'mapping escaped owner' );
		$db->events[] = 'integration-mapped';
		if ( ! empty( $db->faults['binding_drift'] ) ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Assign the explicit disposable fixture binding.
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Assign the explicit disposable fixture binding.
			$GLOBALS['wpdb'] = new IARF_Promotion_Protocol_DB();
		}
		if ( ! empty( $db->faults['transaction_loss'] ) ) {
			$db->transaction_open = false;
		}
		if ( ! empty( $db->faults['transaction_unknown'] ) ) {
			$db->publication_probe_options['autocommit'] = 0;
		}
		if ( ! empty( $db->faults['mapping_diagnostic'] ) ) {
			$db->last_error = 'Private fixture mapping diagnostic';
		}
		return ! empty( $db->faults['mapping_refusal'] ) ? new WP_Error( 'mapping_failed', 'Mapping refused.', array( 'status' => 409 ) ) : true;
	}
	/**
	 * Model journal admission for actual provider compensation.
	 *
	 * @param mixed ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function mark_publication_integration_journal_compensating( ...$args ) {
		$GLOBALS['promotion_arguments'][] = array( __FUNCTION__, $args );
		return true; }
	/**
	 * Return finite recorded provider state for compensation.
	 *
	 * @param mixed ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function publication_integration_state_from_journal( ...$args ) {
		$GLOBALS['promotion_arguments'][] = array( __FUNCTION__, $args );
		return array(
			'syllabus' => array(),
			'zoom'     => array(),
		); }
	/**
	 * Record actual integration compensation order.
	 *
	 * @param mixed ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function compensate_publication_integrations( ...$args ) {
		$GLOBALS['promotion_arguments'][]        = array( __FUNCTION__, $args );
		$GLOBALS['promotion_original']->events[] = 'integrations-compensated';
		return true; }
	/**
	 * Model successful finite journal reset.
	 *
	 * @param mixed ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function reset_publication_integration_journal( ...$args ) {
		$GLOBALS['promotion_arguments'][] = array( __FUNCTION__, $args );
		return true; }
	/**
	 * Record detached activity convergence.
	 *
	 * @param mixed ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function resync_publication_activity( ...$args ) {
		$GLOBALS['promotion_arguments'][]        = array( __FUNCTION__, $args );
		$GLOBALS['promotion_original']->events[] = 'activity';
		return true; }
	/**
	 * Reuse the same fixed activity receipt.
	 *
	 * @param mixed ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function sync_publication_activity( ...$args ) {
		$GLOBALS['promotion_arguments'][] = array( __FUNCTION__, $args );
		return $this->resync_publication_activity(); }
}
/** Fixed Free Library LMS Projection Service boundary stub. */
final class Free_Library_LMS_Projection_Service {
	/**
	 * Record actual provider preparation.
	 *
	 * @param mixed ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function publish_staged_captions( ...$args ) {
		$GLOBALS['promotion_arguments'][]        = array( __FUNCTION__, $args );
		$GLOBALS['promotion_original']->events[] = 'captions-prepared';
		return true; }
	/**
	 * Record actual caption activation.
	 *
	 * @param mixed ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function activate_staged_captions( ...$args ) {
		$GLOBALS['promotion_arguments'][]        = array( __FUNCTION__, $args );
		$GLOBALS['promotion_original']->events[] = 'captions-activated';
		return true; }
	/**
	 * Record actual caption compensation.
	 *
	 * @param mixed ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function compensate_staged_captions( ...$args ) {
		$GLOBALS['promotion_arguments'][]        = array( __FUNCTION__, $args );
		$GLOBALS['promotion_original']->events[] = 'captions-compensated';
		return true; }
	/**
	 * Record detached postcommit caption cleanup.
	 *
	 * @param mixed ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function finalize_staged_captions( ...$args ) {
		$GLOBALS['promotion_arguments'][]        = array( __FUNCTION__, $args );
		$GLOBALS['promotion_original']->events[] = 'captions-finalized';
		return true; }
	/**
	 * Prove borrowed Library projection uses the owned transaction.
	 *
	 * @param mixed ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function promote_projection( ...$args ) {
		$GLOBALS['promotion_arguments'][] = array( __FUNCTION__, $args );
		$db                               = $GLOBALS['promotion_original'];
		promotion_expect( true === $db->transaction_open, 'projection escaped owner' );
		$db->events[] = 'library-promoted';
		if ( isset( $db->faults['library_error'] ) ) {
			$code = $db->faults['library_error'];
			return new WP_Error( $code, 'Library media admission refused.', array( 'status' => 'library_youtube_conversion_required' === $code ? 409 : 500 ) );
		}
		return array( 'entities' => array() );
	}
	/** Advertise the reviewed deferred fixture capability.
	 *
	 * @return bool Fixed supported capability.
	 */
	public function supports_deferred_captions(): bool {
		return true; }
	/**
	 * Return the fixed eligibility decision.
	 *
	 * @param mixed ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function validate_deferred_caption_delivery( ...$args ): bool {
		$GLOBALS['promotion_arguments'][] = array( __FUNCTION__, $args );
		return (bool) ( $GLOBALS['promotion_original']->faults['deferred'] ?? false ); }
}

/** One shared native business fixture, reusing the existing connection-state probe. */
final class IARF_Promotion_Protocol_DB {
	use IARF_Publication_Admission_Probe;

	/**
	 * Fixed native prefix.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';
	/**
	 * Immediate driver diagnostic.
	 *
	 * @var string
	 */
	public string $last_error = '';
	/**
	 * Native insertion identity.
	 *
	 * @var int
	 */
	public int $insert_id = 0;
	/**
	 * Actual owner START count.
	 *
	 * @var int
	 */
	public int $starts = 0;
	/**
	 * Actual owner COMMIT count.
	 *
	 * @var int
	 */
	public int $commits = 0;
	/**
	 * Fixed selected protocol faults.
	 *
	 * @var array
	 */
	public array $faults = array();
	/**
	 * Actual business event receipts.
	 *
	 * @var array
	 */
	public array $events = array();
	/**
	 * Current course rows.
	 *
	 * @var array
	 */
	public array $courses = array();
	/**
	 * Current immutable revision rows.
	 *
	 * @var array
	 */
	public array $revisions = array();
	/**
	 * Current outbox rows.
	 *
	 * @var array
	 */
	public array $jobs = array();
	/**
	 * Actual consumed engine footprints.
	 *
	 * @var array
	 */
	public array $tables = array();

	/**
	 * Create the fixed course, candidate and promote job preimage.
	 *
	 * @param array $faults Selected fixed fault descriptors.
	 */
	public function __construct( array $faults = array() ) {
		$this->faults           = $faults;
		$this->transaction_open = (bool) ( $faults['active'] ?? false );
		if ( ! empty( $faults['unknown'] ) ) {
			$this->publication_probe_options['autocommit'] = 0;
		}
		$source = array(
			'schema'              => 2,
			'course'              => array(
				'id'               => 5,
				'content_revision' => 2,
			),
			'languages'           => array(),
			'localizations'       => array(),
			'syllabus'            => array(),
			'attachments'         => array(),
			'media_tracks'        => array(),
			'publication_options' => array(),
		);
		if ( ! empty( $faults['finalized_snapshot'] ) ) {
			$source['syllabus'][] = array(
				'id'                  => 31,
				'parent_id'           => 0,
				'title'               => 'Promoted session',
				'publish_to_calendar' => true,
				'calendar_event_id'   => 700,
			);
		}
		if ( ! empty( $faults['pin'] ) ) {
			$source['course']['document_options'] = array(
				array(
					'library_item_id' => 100,
					'version_ids'     => array( 200 ),
				),
			);
		}
		$payload            = wp_json_encode( $source, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$this->courses[5]   = array(
			'id'                    => 5,
			'content_revision'      => 2,
			'published_revision_id' => 0,
			'manager_user_id'       => 7,
			'instructor_id'         => 7,
			'status'                => 'draft',
			'publication_state'     => 'candidate',
			'sync_state'            => 'running',
			'show_in_library'       => 0,
			'library_item_id'       => 0,
		);
		$this->revisions[9] = array(
			'id'               => 9,
			'course_id'        => 5,
			'content_revision' => 2,
			'author_user_id'   => $faults['author'] ?? 7,
			'revision_state'   => 'candidate',
			'payload'          => $payload,
			'checksum'         => hash( 'sha256', $payload ),
			'failure_code'     => '',
			'failure_message'  => null,
			'created_at'       => current_time(),
			'published_at'     => null,
		);
		$this->jobs[44]     = array(
			'id'              => 44,
			'course_id'       => 5,
			'revision_id'     => 9,
			'job_type'        => 'promote',
			'job_status'      => ! empty( $faults['first_attempt'] ) ? 'queued' : 'running',
			'lease_token'     => ! empty( $faults['first_attempt'] ) ? null : 'active-lease',
			'job_order'       => 3,
			'attempts'        => ! empty( $faults['first_attempt'] ) ? 0 : 1,
			'next_attempt_at' => null,
			'payload'         => null,
			'before_state'    => wp_json_encode(
				array(
					'integration_operations' => array(
						'calendar:upsert:7' => array(
							'status'      => 'completed',
							'provider_id' => 991,
						),
					),
				)
			),
		);
		if ( ! empty( $faults['history'] ) ) {
			$this->courses[5]['published_revision_id'] = 8;
			$this->revisions[8]                        = array_merge(
				$this->revisions[9],
				array(
					'id'               => 8,
					'content_revision' => 1,
					'revision_state'   => $faults['previous_state'] ?? 'published',
					'published_at'     => current_time(),
				)
			);
		}
	}

	/**
	 * Prepare native scalar identifiers without forwarding business SQL to the state probe.
	 *
	 * @param string $sql Fixed protocol input.
	 * @param mixed  ...$args Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function prepare( string $sql, ...$args ) {
		if ( str_starts_with( $sql, 'SAVEPOINT ' ) || str_starts_with( $sql, 'RELEASE SAVEPOINT ' ) ) {
			return $this->publication_probe_call( 'prepare', $sql, ...$args );
		}
		$bindings = 1 === count( $args ) && is_array( $args[0] ) ? array_values( $args[0] ) : $args;
		$index    = 0;
		return preg_replace_callback(
			'/%([ids])/',
			static function ( $matched ) use ( $bindings, &$index ) {
				$value = $bindings[ $index++ ];
				return 'd' === $matched[1] ? (string) (int) $value : ( 'i' === $matched[1] ? '`' . $value . '`' : "'" . str_replace( "'", "''", (string) $value ) . "'" );
			},
			$sql
		);
	}
	/**
	 * Execute fixed owner controls, leases and their selected fault protocols.
	 *
	 * @param string $sql Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function query( string $sql ) {
		if ( str_starts_with( $sql, 'SAVEPOINT ' ) || str_starts_with( $sql, 'RELEASE SAVEPOINT ' ) ) {
			return $this->publication_probe_call( 'query', $sql );
		}
		$this->events[] = 'query:' . $sql;
		if ( 'COMMIT' === $sql || 'ROLLBACK' === $sql ) {
			return $this->publication_control_call( $sql . ' AND NO CHAIN NO RELEASE', 0 );
		}
		if ( 'START TRANSACTION' === $sql ) {
			++$this->starts;
			$this->publication_probe_options = array_merge( $this->publication_probe_options, ( $this->faults['start_phase'] ?? 0 ) === $this->starts ? ( $this->faults['start_options'] ?? array() ) : array() );
			return $this->publication_control_call( $sql, 0 );
		}
		if ( 'COMMIT AND NO CHAIN NO RELEASE' === $sql ) {
			++$this->commits;
			$this->publication_probe_options = array_merge( $this->publication_probe_options, ( $this->faults['commit_phase'] ?? 0 ) === $this->commits ? ( $this->faults['commit_options'] ?? array() ) : array() );
			return $this->publication_control_call( $sql, 0 );
		}
		if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $sql ) {
			$this->publication_probe_options = array_merge( $this->publication_probe_options, $this->faults['rollback_options'] ?? array() );
			return $this->publication_control_call( $sql, 0 );
		}
		if ( str_contains( $sql, "SET job_status = 'running', lease_token =" ) ) {
			preg_match( "/lease_token = '([^']+)'/", $sql, $matches );
			$this->jobs[44]['lease_token'] = $matches[1];
			$this->jobs[44]['job_status']  = 'running';
			++$this->jobs[44]['attempts'];
			return 1; }
		if ( str_contains( $sql, 'SET locked_at = UTC_TIMESTAMP()' ) ) {
			return str_contains( $sql, "lease_token = '" . $this->jobs[44]['lease_token'] . "'" ) ? 1 : 0;
		}
		return 1;
	}
	/**
	 * Return exact finite native counts or selected malformed evidence.
	 *
	 * @param string $sql Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 * @throws RuntimeException On the fixed count-query fault.
	 */
	public function get_var( string $sql ) {
		if ( str_contains( $sql, 'SELECT id FROM wp_iarf_lms_sync_jobs' ) && str_contains( $sql, 'WHERE id = 44 AND' ) && str_contains( $sql, 'FOR UPDATE' ) ) {
			return str_contains( $sql, "lease_token = '" . $this->jobs[44]['lease_token'] . "'" ) && 'running' === $this->jobs[44]['job_status'] ? 44 : null;
		}
		if ( str_contains( $sql, 'SELECT revision_state FROM wp_iarf_lms_course_revisions WHERE id = 9 FOR UPDATE' ) ) {
			return $this->revisions[9]['revision_state'];
		}
		if ( 'SELECT @@session.autocommit' === $sql ) {
			return $this->publication_probe_call( 'get_var', $sql );
		}
		if ( str_contains( $sql, 'COUNT(*)' ) ) {
			if ( str_contains( $sql, "job_type = 'library_stage'" ) ) {
				if ( ! empty( $this->faults['count_throw'] ) ) {
					throw new RuntimeException( 'Private count failure.' ); }
				if ( ! empty( $this->faults['count_error'] ) ) {
					$this->last_error = 'Private count failure';
				} return $this->faults['count_shape'] ?? (int) ( $this->faults['library'] ?? false ); }
			if ( str_contains( $sql, "job_type = 'caption_publish'" ) ) {
				return 1;
			}
			if ( str_contains( $sql, 'job_order <' ) ) {
				return 0;
			}
			return 1;
		}
		if ( str_contains( $sql, 'SELECT r.payload' ) ) {
			return null;
		}
		if ( str_contains( $sql, 'GET_LOCK' ) || str_contains( $sql, 'RELEASE_LOCK' ) ) {
			return 1;
		}
		return 0;
	}
	/**
	 * Return the exact consumed engine footprint census.
	 *
	 * @param string $sql Fixed protocol input.
	 * @param mixed  $output Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function get_results( string $sql, $output = null ) {
		$GLOBALS['promotion_result_formats'][] = $output;
		if ( str_contains( $sql, 'information_schema.TABLES' ) ) {
			preg_match_all( "/'([a-z_]+)'/", $sql, $matches );
			$names          = array_filter( $matches[1], static fn( $name ) => str_starts_with( $name, 'wp_' ) );
			$this->tables[] = array_values( $names );
			$rows           = array();
			foreach ( $names as $name ) {
				if ( ( $this->faults['schema_phase'] ?? 0 ) === $this->starts + 1 && ( $this->faults['omit'] ?? '' ) === $name ) {
					continue;
				}
				$engine = ( $this->faults['schema_phase'] ?? 0 ) === $this->starts + 1 && ( $this->faults['myisam'] ?? '' ) === $name ? 'MyISAM' : 'InnoDB';
				$rows[] = (object) array(
					'table_name'   => $name,
					'table_engine' => $engine,
				);
			}
			return $rows;
		}
		return array();
	}
	/**
	 * Return native current business or reference rows and their cardinality.
	 *
	 * @param string $sql Fixed protocol input.
	 * @param mixed  $output Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function get_row( string $sql, $output = null ) {
		if ( 'SHOW ERRORS LIMIT 1' === $sql ) {
			return $this->publication_probe_call( 'get_row', $sql, $output );
		}
		$this->events[] = 'read:' . $sql;
		$row            = null;
		if ( str_contains( $sql, 'information_schema.TABLES' ) ) {
			preg_match( "/TABLE_NAME='([^']+)'/", $sql, $matches );
			$row = array(
				'TABLE_NAME' => $matches[1],
				'ENGINE'     => ! empty( $this->faults['pin_engine'] ) ? 'MyISAM' : 'InnoDB',
			);
		} elseif ( str_contains( $sql, 'LOCK IN SHARE MODE' ) ) {
			if ( ! empty( $this->faults['missing_pin'] ) ) {
				$row = null;
			} elseif ( str_contains( $sql, 'item_versions' ) ) {
				$row = array(
					'id'      => 200,
					'item_id' => ! empty( $this->faults['foreign_pin'] ) ? 101 : 100,
				);
			} else {
				$row = array( 'id' => 100 );
			}
		} elseif ( str_contains( $sql, 'iarf_lms_courses' ) ) {
			$row = $this->courses[5];
			if ( str_contains( $sql, 'FOR UPDATE' ) && 2 === $this->starts && ! empty( $this->faults['stale_final'] ) ) {
				$row['content_revision'] = 3;
			}
			if ( str_contains( $sql, 'FOR UPDATE' ) && ( $this->faults['locked_course_error'] ?? false ) ) {
				$this->last_error = 'Private locked read failure';
				$row              = null; }
			if ( str_contains( $sql, 'FOR UPDATE' ) && ( $this->faults['pointer_readback'] ?? false ) && 'published' === $row['publication_state'] ) {
				$row['published_revision_id'] = 123;
			}
		} elseif ( str_contains( $sql, 'iarf_lms_course_revisions' ) ) {
			preg_match( '/\bid = ([0-9]+)/', $sql, $matches );
			$row = $this->revisions[ (int) ( $matches[1] ?? 9 ) ] ?? null;
			if ( str_contains( $sql, 'FOR UPDATE' ) && ! empty( $this->faults['locked_candidate_error'] ) ) {
				$this->last_error = 'Private locked candidate error.';
				$row              = null; }
			if ( $row && str_contains( $sql, 'FOR UPDATE' ) && 2 === $this->starts && 9 === $row['id'] ) {
				if ( ! empty( $this->faults['author_final'] ) ) {
					$row['author_user_id'] = 8;
				}
				if ( ! empty( $this->faults['checksum_final'] ) && 'candidate' === $row['revision_state'] ) {
					$row['checksum'] = str_repeat( '0', 64 );
				}
				if ( ! empty( $this->faults['revision_readback'] ) && 'published' === $row['revision_state'] ) {
					$row['payload'] .= ' ';
				}
			}
		} elseif ( str_contains( $sql, 'iarf_lms_sync_jobs' ) ) {
			if ( str_contains( $sql, 'idempotency_key' ) ) {
				foreach ( $this->jobs as $job ) {
					if ( isset( $job['idempotency_key'] ) && str_contains( $sql, $job['idempotency_key'] ) ) {
						$row = $job;
					}
				}
			} else {
				preg_match( '/\bid = ([0-9]+)/', $sql, $matches );
				$row = $this->jobs[ (int) ( $matches[1] ?? 44 ) ] ?? null; }
			if ( $row && str_contains( $sql, 'FOR UPDATE' ) && 44 === $row['id'] && ! empty( $this->faults['lease_final'] ) ) {
				$row['lease_token'] = 'reclaimed';
			}
			if ( $row && 44 !== $row['id'] && ! empty( $this->faults['outbox_readback'] ) ) {
				$row['course_id'] = 8;
			}
		}
		$this->num_rows = null === $row ? 0 : 1;
		return null === $row ? null : ( ARRAY_A === $output ? $row : (object) $row );
	}
	/**
	 * Model the absence of older deferred jobs.
	 *
	 * @param string $sql Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function get_col( string $sql ): array {
		$GLOBALS['promotion_column_queries'][] = $sql;
		return array(); }
	/**
	 * Apply compare-and-set writes against native stored preimages.
	 *
	 * @param string              $table Fixed protocol input.
	 * @param array<string,mixed> $data Fixed protocol input.
	 * @param array<string,mixed> $where Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function update( string $table, array $data, array $where ) {
		$this->events[] = 'write:' . $table;
		$collection     = str_ends_with( $table, 'courses' ) ? 'courses' : ( str_ends_with( $table, 'course_revisions' ) ? 'revisions' : 'jobs' );
		if ( ( 'revisions' === $collection && ( $this->faults['revision_zero'] ?? false ) ) || ( 'courses' === $collection && isset( $data['published_revision_id'] ) && ( $this->faults['pointer_zero'] ?? false ) ) ) {
			return 0;
		}
		$id  = $where['id'];
		$old = $this->{$collection}[ $id ];
		foreach ( $where as $key => $value ) {
			if ( ( $old[ $key ] ?? null ) !== $value ) {
				return 0;
			}
		}
		$this->{$collection}[ $id ] = array_merge( $old, $data );
		return $old === $this->{$collection}[ $id ] ? 0 : 1;
	}
	/**
	 * Persist the exact supplied deferred outbox row or inject its refusal.
	 *
	 * @param string              $table Fixed protocol input.
	 * @param array<string,mixed> $data Fixed protocol input.
	 * @return mixed Fixed protocol result.
	 */
	public function insert( string $table, array $data ) {
		$this->events[]  = 'insert:' . $table;
		$this->insert_id = 90;
		if ( ! empty( $this->faults['outbox_false'] ) ) {
			return false;
		}
		$this->jobs[90] = array_merge( array( 'id' => 90 ), $data );
		return 1;
	}
}

/**
 * Fail the terminal-only fixed protocol with its bounded event receipt.
 *
 * @param bool   $condition Fixed protocol input.
 * @param string $message Fixed protocol input.
 * @return mixed Fixed protocol result.
 * @throws RuntimeException On failed behavioral evidence.
 */
function promotion_expect( bool $condition, string $message ): void {
	if ( ! $condition ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Terminal-only fixture failure, never rendered.
		throw new RuntimeException( $message . "\n" . wp_json_encode( $GLOBALS['promotion_original']->events ?? array(), JSON_PRETTY_PRINT ) );
	}
}
/**
 * Invoke the actual private promotion or public worker with fixed fault descriptors.
 *
 * @param array<string,mixed> $faults Fixed protocol input.
 * @param bool                $worker Fixed protocol input.
 * @return mixed Fixed protocol result.
 */
function promotion_run( array $faults = array(), bool $worker = false ): array {
	$db = new IARF_Promotion_Protocol_DB( $faults );
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Assign the explicit disposable fixture binding.
	$GLOBALS['wpdb']               = $db;
	$GLOBALS['promotion_original'] = $db;
	$GLOBALS['promotion_actor']    = $faults['ambient'] ?? 7;
	$GLOBALS['promotion_events']   = array();
	$GLOBALS['promotion_arguments'] = array();
	$before                        = wp_json_encode( array( $db->courses, $db->revisions, $db->jobs ) );
	$service                       = new IARF_LMS_Publication_Service();
	$result                        = $worker ? $service->process_job( 44 ) : ( new ReflectionMethod( $service, 'promote_revision' ) )->invoke( $service, (object) $db->courses[5], (object) $db->revisions[9], (object) $db->jobs[44], 'active-lease' );
	return array( $result, $db, $before );
}
require_once dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';
