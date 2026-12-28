<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
// These guards are fixtures of a Library-linked course on the live site, so the Library is declared present.
if ( ! class_exists( 'Free_Library', false ) ) {
	require_once __DIR__ . '/stubs/free_library_stub.php';
}
require_once __DIR__ . '/lms_course_lifecycle_transaction_test.php';
require_once __DIR__ . '/fixtures/lms-publication-admission-probe.php';

final class WP_Error {
    private string $code;
    private string $message;
    private $data;
    public function __construct( string $code = '', string $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error; }
// Course structure (texts) is off in this test: the gate reads an option that is absent.
if ( ! function_exists( 'get_option' ) ) { function get_option( $name, $default = false ) { return $default; } }
if ( ! function_exists( 'absint' ) ) { function absint( $value ) { return abs( (int) $value ); } }
function current_time( string $type = 'mysql', bool $gmt = false ): string {
	return '2026-10-03 12:00:00'; }
function wp_json_encode( $value, int $options = 0 ): string|false {
	return json_encode( $value, $options ); }
function sanitize_key( $value ): string {
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function get_current_user_id(): int {
	return (int) ( $GLOBALS['publication_actor'] ?? 7 ); }
function wp_set_current_user( int $user_id ): void {}
function do_action( ...$arguments ): void { $GLOBALS['publication_transaction_actions'][] = $arguments; }
function as_has_scheduled_action( string $hook, array $args, string $group ): bool { return false; }
function as_schedule_single_action( int $timestamp, string $hook, array $args, string $group, bool $unique = false ): int {
    $schedule = compact( 'timestamp', 'hook', 'args', 'group', 'unique' );
    $GLOBALS['publication_transaction_scheduled'][] = $schedule;
    $GLOBALS['publication_transaction_timeline'][] = [ 'kind' => 'schedule', 'detail' => $schedule ];
    return 1;
}
function wp_next_scheduled( string $hook, array $args = [] ): bool { return false; }
function wp_schedule_single_event( int $timestamp, string $hook, array $args ): void {
    $schedule = compact( 'timestamp', 'hook', 'args' );
    $GLOBALS['publication_transaction_scheduled'][] = $schedule;
    $GLOBALS['publication_transaction_timeline'][] = [ 'kind' => 'schedule', 'detail' => $schedule ];
}

if ( ! class_exists( 'wpdb' ) ) {
	/**
	 * Minimal database type stub for this isolated CLI fixture.
	 *
	 * The stub provides the required type only and opens no database connection.
	 */
	class wpdb {} // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, PEAR.NamingConventions.ValidClassName.StartWithCapital -- Use the canonical WordPress core type required by the production helper.
}

final class IARF_LMS_Localization_Service {
	public static array $revision_checks          = array();
	/** @var WP_Error|null Exact existing revision refusal for owned reproof. */
	public static ?WP_Error $owned_revision_error = null;
	public function assert_expected_revision( $course_id, $expected_revision, $for_update = false ) {
		self::$revision_checks[] = array( (int) $course_id, (int) $expected_revision, (bool) $for_update );
		if ( $for_update && null !== self::$owned_revision_error ) {
			return self::$owned_revision_error;
		}
		return true;
	}
	public function get_course_languages( $course_id, $include_working = false, ?array $prefetched_media_tracks = null ) {
		return array(
			array(
				'language'        => 'en',
				'source'          => true,
				'workflow_status' => 'published',
			),
		);
	}
	public function get_source_entities( $course_id ) {
		return array(); }
	public function get_localizations( $course_id, $languages = array(), $include_working = false ) {
		return array(); }
	public function get_media_tracks( $course_id, $include_hidden = false ) {
		return array(); }
	public function add_learning_content_coverage( $course_id, array $languages, $include_working = false, $localizations = array(), $syllabus = array(), $tracks = array() ) {
		return $languages;
	}
	public static function normalize_language( $language ): string {
		return strtolower( trim( (string) $language ) ); }
}

/** Record explicit-principal admission using fixed policy fault decisions. */
final class IARF_LMS_Access_Policy {
	public static bool $allow        = true;
	/** @var bool Inject principal drift while evaluating policy. */
	public static bool $change_actor = false;
	/**
	 * Record the locked course and explicit principal supplied by the producer.
	 *
	 * @param object $course Locked course.
	 * @param int    $actor Explicit principal.
	 * @return bool Fixed admission decision.
	 */
	public static function can_manage( $course, $actor ): bool {
		$GLOBALS['publication_policy_input'] = array( $course, $actor );
		if ( self::$change_actor ) {
			$GLOBALS['publication_actor'] = 8;
		}
		return self::$allow;
	}
}

final class IARF_LMS_Contributor_Service {
    public function get_for_course( $course_id ) { return []; }
    public function get_for_syllabus_ids( $course_id, array $syllabus_ids ) { return []; }
}

final class IARF_Course_Service {
	public static $validation_result    = true;
	public static int $validation_calls = 0;
	public static int $activity_resyncs = 0;
	/** @var callable|null Optional drift injected after preflight. */
	public static $preflight_callback   = null;
	public function validate_publication_integrations( $course_id, array $snapshot, $zoom_policy ) {
		++self::$validation_calls;
		$GLOBALS['publication_transaction_timeline'][] = array( 'kind' => 'integration_preflight' );
		if ( is_callable( self::$preflight_callback ) ) {
			call_user_func( self::$preflight_callback );
		}
		return self::$validation_result;
	}
	public function resync_publication_activity( $course_id ) {
		++self::$activity_resyncs;
		return true; }
}

final class IARF_LMS_Metrics_Service {
    public static array $records = [];
    public static function elapsed_ms( float $started_at ): int { return 1; }
    public static function record( string $name, int $duration_ms, int $course_id, array $dimensions = [] ): void {
        self::$records[] = compact( 'name', 'duration_ms', 'course_id', 'dimensions' );
    }
}

/** SQL-aware publication database double; it opens no real connection. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The isolated CLI fixture needs its production-facing type and collaborating test doubles.
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- CLI fixture collaborators share one file.
/** Model the publication database and its transaction fault controls. */
final class IARF_Transaction_Guard_Test_DB extends wpdb {
    // phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
	use IARF_Publication_Admission_Probe;

	public string $prefix                = 'wp_';
	public string $last_error            = '';
	public int $insert_id                = 901;
	public int $next_generated_insert_id = 901;
	public bool|int $start_result        = false;
	public array $commit_results         = array();
	public int $default_commit_result    = 0;
	public $insert_result                = 1;
	public array $insert_results         = array();
	public array $insert_ids             = array();
	public array $write_attempts         = array();
	public array $update_results         = array();
	public array $revision_rows          = array();
	public array $job_rows               = array();
	public ?array $race_revision         = null;
	public array $race_jobs              = array();
	public array $course_overrides       = array();
	public bool $apply_retry_updates      = false;
	public int $heartbeat_result         = 1;
	public string $mode                  = '';
	public string $library_sync_mode     = 'owned';
	public bool $missing_locked_course   = false;
	public int $existing_revision_id     = 0;
	public string $locked_revision_state = 'candidate';
	public string $active_token          = 'active-lease';
	public int $worker_job_id            = 44;
	public int $heartbeat_calls          = 0;
	public array $events                 = array();
	public array $updates                = array();
	public array $inserts                = array();
	public object $worker_job;
	public object $worker_revision;
	public object $worker_course;
	public array $published_snapshot      = array();
	/** @var array Finite checked-write and current-read fault descriptors. */
	public array $owned_faults            = array();
	/** @var array Current values first exposed under the course lock. */
	public array $locked_course_overrides = array();
	/** @var int Successful owned business write count. */
	public int $owned_mutations           = 0;

    public function __construct() {
        $payload = wp_json_encode( [ 'course' => [ 'id' => 5, 'title' => 'Transaction guard fixture' ] ] );
        $this->worker_job = (object) [
            'id' => 44,
            'course_id' => 5,
            'revision_id' => 9,
            'job_type' => 'calendar_zoom',
            'job_order' => 1,
            'job_status' => 'queued',
            'attempts' => 5,
            'next_attempt_at' => null,
            'payload' => null,
        ];
        $this->worker_revision = (object) [
            'id' => 9,
            'course_id' => 5,
            'content_revision' => 2,
            'revision_state' => 'candidate',
            'author_user_id' => 7,
            'payload' => $payload,
            'checksum' => hash( 'sha256', $payload ),
        ];
        $this->worker_course = (object) [ 'id' => 5, 'content_revision' => 2, 'published_revision_id' => 77 ];
        $this->published_snapshot = [ 'course' => [ 'id' => 5, 'title' => 'Last published' ], 'schema' => 2 ];
    }

    private function log( string $method, $detail = null, $result = null ): void {
        $this->events[] = [ 'method' => $method, 'detail' => $detail, 'result' => $result ];
        $GLOBALS['publication_transaction_timeline'][] = [ 'kind' => 'db', 'method' => $method, 'detail' => $detail ];
    }

	public function prepare( string $query, ...$arguments ) {
		if ( false !== strpos( $query, 'FOR UPDATE' ) && ! empty( $this->owned_faults['prepare_throw'] ) ) {
			throw new RuntimeException( 'Private fixture prepare detail.' );
		}
		if ( false !== strpos( $query, 'FOR UPDATE' ) && array_key_exists( 'prepare_result', $this->owned_faults ) ) {
			return $this->owned_faults['prepare_result'];
		}
		if ( false !== strpos( $query, '%i' ) || false !== strpos( $query, 'information_schema.TABLES' ) ) {
			return $this->publication_probe_call( 'prepare', $query, ...$arguments );
		}
        foreach ( $arguments as $argument ) {
            $query = (string) preg_replace_callback( '/%[dfs]/', static function ( array $match ) use ( $argument ): string {
                if ( '%d' === $match[0] ) return (string) (int) $argument;
                if ( '%f' === $match[0] ) return (string) (float) $argument;
                return "'" . str_replace( "'", "''", (string) $argument ) . "'";
            }, $query, 1 );
        }
        return $query;
    }

    public function query( string $query ) {
		if ( preg_match( '/^(?:SAVEPOINT|RELEASE SAVEPOINT) `?iarf_course_lifecycle_probe_[a-f0-9]+`?$/', $query ) ) {
			return $this->publication_probe_call( 'query', $query );
		}
		if ( in_array( $query, array( 'START TRANSACTION', 'COMMIT AND NO CHAIN NO RELEASE', 'ROLLBACK AND NO CHAIN NO RELEASE' ), true ) ) {
			$result = 'START TRANSACTION' === $query ? $this->start_result : ( 'COMMIT AND NO CHAIN NO RELEASE' === $query ? ( count( $this->commit_results ) ? array_shift( $this->commit_results ) : $this->default_commit_result ) : 0 );
			try {
				$result = $this->publication_control_call( $query, $result );
				return $result;
			} finally {
				$this->log( 'query', $query, $result );
			}
		}
		if ( 'COMMIT' === $query ) {
			$result = count( $this->commit_results ) ? array_shift( $this->commit_results ) : $this->default_commit_result;
			$this->log( 'query', $query, $result );
			return $result;
		}
		if ( 'ROLLBACK' === $query ) {
			$this->log( 'query', $query, 1 );
			return 1;
		}
		$this->log( 'query', $query, null );
		if ( false !== strpos( $query, "SET job_status = 'running', lease_token =" ) ) {
			if ( preg_match( "/lease_token = '([^']+)'/", $query, $matches ) ) {
				$this->active_token = $matches[1];
			}
			return 1;
		}
		if ( false !== strpos( $query, 'SET locked_at = UTC_TIMESTAMP()' ) ) {
			++$this->heartbeat_calls;
			return $this->heartbeat_result;
		}
		return 1;
	}

	private function course_object(): object {
		return (object) array(
			'id'                    => 5,
			'status'                => 'published',
			'content_revision'      => 2,
			'published_revision_id' => 'withdraw' === $this->mode ? 77 : 0,
			'publication_state'     => 'published',
			'sync_state'            => 'idle',
			'source_language'       => 'en',
			'manager_user_id'       => 7,
			'instructor_id'         => 7,
			'show_in_library'       => 1,
			'library_sync_mode'     => $this->library_sync_mode,
			'library_item_id'       => 88,
		);
	}

    private function current_course_values(): array {
        return array_merge( (array) $this->course_object(), $this->course_overrides );
    }

    private function row_for_output( array $row, $output ) {
        return ARRAY_A === $output ? $row : (object) $row;
    }

    public function get_row( string $query, $output = null ) {
		if ( 'SHOW ERRORS LIMIT 1' === $query ) {
			return $this->publication_probe_call( 'get_row', $query, $output );
		}
		$query            = str_replace( '`', '', $query );
		$this->last_error = '';
		$result           = null;
		if ( false !== strpos( $query, 'information_schema.TABLES' ) ) {
			$result = array(
				'TABLE_NAME' => 'wp_free_library_items',
				'ENGINE'     => 'InnoDB',
			);
		} elseif ( false !== strpos( $query, 'FROM wp_free_library_items WHERE id=88 LOCK IN SHARE MODE' ) ) {
			$result = ! empty( $this->owned_faults['missing_library_item'] ) ? null : array( 'id' => '88' );
		} elseif ( false !== strpos( $query, 'FOR UPDATE' ) && preg_match( '/FROM wp_iarf_lms_sync_jobs WHERE id = (\d+)/', $query, $m ) ) {
			foreach ( $this->job_rows as $rows ) {
				foreach ( $rows as $job ) {
					if ( (int) $m[1] === (int) $job['id'] ) {
										$result = $this->row_for_output( $job, $output );
					}
				}
			}
		} elseif ( false !== strpos( $query, 'FOR UPDATE' ) && preg_match( '/FROM wp_iarf_lms_course_revisions WHERE id = (\d+)/', $query, $m ) ) {
			if ( isset( $this->revision_rows[ (int) $m[1] ] ) ) {
				$result = $this->row_for_output( $this->revision_rows[ (int) $m[1] ], $output );
			}
		} elseif ( 1 === preg_match( '/FROM wp_iarf_lms_sync_jobs WHERE id = 44(?:\s|$)/', $query ) ) {
			$result = clone $this->worker_job;
		} elseif ( 1 === preg_match( '/FROM wp_iarf_lms_course_revisions WHERE id = 9(?:\s|$)/', $query ) ) {
			$result = clone $this->worker_revision;
		} elseif ( false !== strpos( $query, 'job_type = \'promote\'' ) ) {
			$result = null;
		} elseif ( false !== strpos( $query, 'FROM wp_iarf_lms_course_revisions' ) ) {
			if ( ( 'review_replay' === $this->mode || false !== strpos( $query, 'FOR UPDATE' ) ) && preg_match( '/WHERE course_id = (\d+) AND content_revision = (\d+)/', $query, $m ) && 'publication_race' !== $this->mode ) {
				foreach ( $this->revision_rows as $revision ) {
					if ( (int) $revision['course_id'] === (int) $m[1] && (int) $revision['content_revision'] === (int) $m[2] ) {
						$result = $this->row_for_output( $revision, $output );
					}
				}
			} elseif ( 'publication_race' === $this->mode && false !== strpos( $query, 'FOR UPDATE' ) && is_array( $this->race_revision ) ) {
				$result = $this->row_for_output( $this->race_revision, $output );
			} elseif ( preg_match( '/WHERE id = (\d+) AND course_id = (\d+)/', $query, $matches ) ) {
				$revision_id = (int) $matches[1];
				$result      = 'publication_race' === $this->mode && is_array( $this->race_revision ) && $revision_id === (int) $this->race_revision['id']
					? $this->race_revision
					: ( $this->revision_rows[ $revision_id ] ?? null );
				if ( is_array( $result ) ) {
					$result = $this->row_for_output( $result, $output );
				}
			}
		} elseif ( false !== strpos( $query, 'FROM wp_iarf_lms_courses' ) ) {
			if ( false !== strpos( $query, 'FOR UPDATE' ) && $this->missing_locked_course ) {
				$result = null;
			} elseif ( 'worker' === $this->mode ) {
				$result = clone $this->worker_course;
			} else {
				$course = $this->current_course_values();
				if ( false !== strpos( $query, 'FOR UPDATE' ) ) {
					$course = array_merge( $course, $this->locked_course_overrides );
				}
				if ( 'request_locked_course_missing_positive' === $this->mode && false !== strpos( $query, 'FOR UPDATE' ) ) {
					$result = null;
				} elseif ( false !== strpos( $query, 'SELECT id,content_revision,published_revision_id,status' ) ) {
					$result = $this->row_for_output( array_intersect_key( $course, array_flip( array( 'id', 'content_revision', 'published_revision_id', 'status' ) ) ), $output );
				} elseif ( false !== strpos( $query, 'SELECT content_revision,published_revision_id,status' ) ) {
					$result = $this->row_for_output( array_intersect_key( $course, array_flip( array( 'content_revision', 'published_revision_id', 'status' ) ) ), $output );
				} elseif ( false !== strpos( $query, 'SELECT content_revision, publication_state, sync_state, published_revision_id' ) ) {
					$result = $this->row_for_output( array_intersect_key( $course, array_flip( array( 'content_revision', 'publication_state', 'sync_state', 'published_revision_id' ) ) ), $output );
				} elseif ( false !== strpos( $query, 'published_revision_id' ) && false === strpos( $query, 'SELECT *' ) ) {
					$result = $this->row_for_output( array( 'published_revision_id' => $course['published_revision_id'] ), $output );
				} else {
					$result = $this->row_for_output( $course, $output );
				}
			}
		}
		$this->num_rows = null === $result ? 0 : 1;
		if ( false !== strpos( $query, 'FOR UPDATE' ) ) {
			$stage = false !== strpos( $query, 'iarf_lms_courses' ) ? ( $this->owned_mutations > 0 ? 'course_readback' : 'course_lock' ) : ( false !== strpos( $query, 'iarf_lms_sync_jobs' ) ? 'job_readback' : ( false !== strpos( $query, 'WHERE id = ' ) ? 'revision_readback' : 'revision_lookup' ) );
			if ( ( $this->owned_faults['row_stage'] ?? '' ) === $stage ) {
				if ( ! empty( $this->owned_faults['row_throw'] ) ) {
					throw new RuntimeException( 'Private fixture read detail.' );
				}
				if ( array_key_exists( 'row_result', $this->owned_faults ) ) {
					$result = $this->owned_faults['row_result'];
				}
				if ( isset( $this->owned_faults['row_field'] ) && is_array( $result ) ) {
					$result[ $this->owned_faults['row_field'] ] = $this->owned_faults['row_value'];
				}
				if ( array_key_exists( 'row_count', $this->owned_faults ) ) {
					$this->num_rows = $this->owned_faults['row_count'];
				}
				if ( ! empty( $this->owned_faults['row_diagnostic'] ) ) {
					$this->last_error = 'Private fixture row diagnostic.';
				}
			}
			if ( ( $this->owned_faults['loss_stage'] ?? '' ) === $stage ) {
				$this->lose_owned_state();
			}
		}
		$this->log( 'get_row', $query, is_object( $result ) ? clone $result : $result );
		return $result;
	}

    public function get_var( string $query ) {
		if ( 'SELECT @@session.autocommit' === $query ) {
			return $this->publication_probe_call( 'get_var', $query );
		}
        $result = 0;
        if ( false !== strpos( $query, 'SELECT r.payload' ) ) {
            $result = wp_json_encode( $this->published_snapshot );
        } elseif ( false !== strpos( $query, 'SHOW TABLES LIKE' ) ) {
            $result = 'wp_free_library_lms_projection_revisions';
        } elseif ( false !== strpos( $query, 'job_type = \'caption_publish\'' ) ) {
            $result = 0;
        } elseif ( false !== strpos( $query, 'SELECT id FROM wp_iarf_lms_course_revisions WHERE course_id = 5 AND content_revision' ) ) {
            $result = $this->existing_revision_id;
        } elseif ( false !== strpos( $query, 'FOR UPDATE' ) && false !== strpos( $query, 'job_status = \'running\'' ) ) {
            $result = false !== strpos( $query, "lease_token = '{$this->active_token}'" ) ? $this->worker_job_id : 0;
        } elseif ( false !== strpos( $query, 'revision_state FROM wp_iarf_lms_course_revisions' ) ) {
            $result = $this->locked_revision_state;
        } elseif ( false !== strpos( $query, 'published_revision_id FROM wp_iarf_lms_courses' ) ) {
            $result = 77;
        }
        $this->log( 'get_var', $query, $result );
        return $result;
    }

    public function get_col( string $query ) {
        $result = false !== strpos( $query, 'SELECT id FROM wp_iarf_lms_courses WHERE status' ) ? [ 5 ] : [];
        $this->log( 'get_col', $query, $result );
        return $result;
    }

	public function get_results( string $query, $output = null ) {
		if ( false !== strpos( $query, 'information_schema.TABLES' ) ) {
			return $this->publication_probe_call( 'get_results', $query, $output );
		}
		$query  = str_replace( '`', '', $query );
		$result = array();
		if ( false !== strpos( $query, 'FROM wp_iarf_lms_sync_jobs WHERE revision_id =' ) ) {
			preg_match( '/WHERE revision_id = (\d+)/', $query, $matches );
			$revision_id = (int) ( $matches[1] ?? 0 );
			$result      = 'publication_race' === $this->mode && is_array( $this->race_revision ) && $revision_id === (int) $this->race_revision['id']
				? $this->race_jobs
				: ( $this->job_rows[ $revision_id ] ?? array() );
		}
		$this->log( 'get_results', $query, $result );
		return $result;
	}

	public function insert( string $table, array $data ) {
		$this->last_error = '';
		$result           = array_key_exists( 'insert_result', $this->owned_faults ) ? $this->owned_faults['insert_result'] : ( count( $this->insert_results ) ? array_shift( $this->insert_results ) : $this->insert_result );
		$this->inserts[]  = compact( 'table', 'data' );
		if ( false !== $result ) {
			$this->insert_id = count( $this->insert_ids ) ? (int) array_shift( $this->insert_ids ) : $this->next_generated_insert_id++;
			if ( 'wp_iarf_lms_course_revisions' === $table ) {
				$this->revision_rows[ $this->insert_id ] = array_merge(
					array(
						'id'              => $this->insert_id,
						'created_at'      => current_time( 'mysql', true ),
						'published_at'    => null,
						'failure_code'    => '',
						'failure_message' => null,
					),
					$data
				);
			} elseif ( 'wp_iarf_lms_sync_jobs' === $table ) {
				$job = array_merge(
					array(
						'id'           => $this->insert_id,
						'attempts'     => 0,
						'last_error'   => null,
						'completed_at' => null,
					),
					$data
				);
				$this->job_rows[ (int) $data['revision_id'] ][] = $job;
			}
		}
		++$this->owned_mutations;
		if ( ! empty( $this->owned_faults['insert_diagnostic'] ) ) {
			$this->last_error = 'Private fixture insert diagnostic.';
		}
		if ( ( $this->owned_faults['loss_stage'] ?? '' ) === 'insert' ) {
			$this->lose_owned_state();
		}
		if ( ! empty( $this->owned_faults['insert_throw'] ) ) {
			throw new RuntimeException( 'Private fixture insert detail.' );
		}
		$this->write_attempts[] = array(
			'operation' => 'insert',
			'table'     => $table,
			'data'      => $data,
			'result'    => $result,
		);
		$this->log(
			'insert',
			array(
				'table' => $table,
				'data'  => $data,
			),
			$result
		);
		return $result;
	}

	public function update( string $table, array $data, array $where ) {
		$this->last_error       = '';
		$result                 = array_key_exists( 'update_result', $this->owned_faults ) ? $this->owned_faults['update_result'] : ( count( $this->update_results ) ? array_shift( $this->update_results ) : 1 );
		$this->updates[]        = compact( 'table', 'data', 'where' );
		$this->write_attempts[] = array(
			'operation' => 'update',
			'table'     => $table,
			'data'      => $data,
			'where'     => $where,
			'result'    => $result,
		);
		if ( 1 === (int) $result && 'wp_iarf_lms_courses' === $table ) {
			$this->course_overrides = array_merge( $this->course_overrides, $data );
		}
        if ( $this->apply_retry_updates && 1 === $result ) {
            if ( 'wp_iarf_lms_course_revisions' === $table ) {
                $id = (int) $where['id'];
                $this->revision_rows[$id] = array_merge( $this->revision_rows[$id], $data );
            } elseif ( 'wp_iarf_lms_sync_jobs' === $table ) {
                foreach ( $this->job_rows as &$rows ) foreach ( $rows as &$job ) {
                    if ( (int) $job['id'] === (int) $where['id'] ) $job = array_merge( $job, $data );
                }
                unset( $job, $rows );
            }
        }
		++$this->owned_mutations;
		if ( ! empty( $this->owned_faults['update_diagnostic'] ) ) {
			$this->last_error = 'Private fixture update diagnostic.';
		}
		if ( ! empty( $this->owned_faults['update_throw'] ) ) {
			throw new RuntimeException( 'Private fixture update detail.' );
		}
		$this->log( 'update', end( $this->updates ), $result );
		return $result;
	}
	/** Inject a dropped or unknown SQL state after the selected operation. */
	private function lose_owned_state(): void {
		if ( ! empty( $this->owned_faults['unknown_state'] ) ) {
			$this->publication_probe_options['autocommit'] = 0;
		} else {
			$this->transaction_open = false;
		}
	}

	/** @return string Exact business census for rollback comparisons. */

	public function owned_state(): string {
		return (string) wp_json_encode( array( $this->course_overrides, $this->revision_rows, $this->job_rows ), JSON_THROW_ON_ERROR );
	}
}

function transaction_guard_fail( string $message, ?IARF_Transaction_Guard_Test_DB $db = null ): void {
    $suffix = $db ? ' events=' . json_encode( $db->events ) : '';
    fwrite( STDERR, "LMS publication transaction guard test failed: {$message}{$suffix}\n" );
    exit( 1 );
}

/** The write stamp is checked separately: it must be the UTC time of the write; the other columns must match exactly. */
function transaction_guard_without_stamp( array $updates ): array {
    foreach ( $updates as $i => $update ) unset( $updates[ $i ]['data']['updated_at'] );
    return $updates;
}

function transaction_guard_stamped_utc( array $updates ): bool {
    if ( [] === $updates ) return false;
    foreach ( $updates as $update ) {
        $stamp = $update['data']['updated_at'] ?? null;
        if ( ! is_string( $stamp ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $stamp ) || abs( strtotime( $stamp . ' UTC' ) - time() ) > 120 ) return false;
    }
    return true;
}

function transaction_guard_assert( bool $condition, string $message, ?IARF_Transaction_Guard_Test_DB $db = null ): void {
    if ( ! $condition ) transaction_guard_fail( $message, $db );
}

function transaction_guard_expect_error( $result, string $code, int $status, ?bool $retryable, string $case, IARF_Transaction_Guard_Test_DB $db ): void {
    $actual = is_wp_error( $result ) ? [ 'code' => $result->get_error_code(), 'data' => $result->get_error_data(), 'message' => $result->get_error_message() ] : [ 'type' => get_debug_type( $result ) ];
    $data = is_wp_error( $result ) ? $result->get_error_data() : null;
    $status_matches = 0 === $status ? null === $data : ( is_array( $data ) && $status === (int) ( $data['status'] ?? 0 ) );
    $matches = is_wp_error( $result ) && $code === $result->get_error_code() && $status_matches;
    if ( null !== $retryable ) $matches = $matches && $retryable === ( $data['retryable'] ?? null );
    if ( ! $matches ) transaction_guard_fail( "{$case} returned an unexpected result: " . json_encode( $actual ), $db );
    transaction_guard_assert( '' !== $result->get_error_message(), "{$case} returned an empty failure message.", $db );
}

function transaction_guard_new_db( string $mode, array $settings = array() ): IARF_Transaction_Guard_Test_DB {
	$db       = new IARF_Transaction_Guard_Test_DB();
	$db->mode = $mode;
	foreach ( $settings as $key => $value ) {
		$db->$key = $value;
	}
	$GLOBALS['wpdb']                                     = $db;
	$GLOBALS['publication_actor']                        = 7;
	IARF_LMS_Access_Policy::$allow                       = true;
	IARF_LMS_Access_Policy::$change_actor                = false;
	IARF_LMS_Localization_Service::$revision_checks      = array();
	IARF_LMS_Localization_Service::$owned_revision_error = null;
	IARF_Course_Service::$validation_result              = true;
	IARF_Course_Service::$validation_calls               = 0;
	IARF_Course_Service::$activity_resyncs               = 0;
	IARF_Course_Service::$preflight_callback             = null;
	IARF_LMS_Metrics_Service::$records                   = array();
	$GLOBALS['publication_transaction_actions']          = array();
	$GLOBALS['publication_transaction_scheduled']        = array();
	$GLOBALS['publication_transaction_timeline']         = array();
	return $db;
}

function transaction_guard_start_false( IARF_Transaction_Guard_Test_DB $db, string $case ): void {
	$starts = array_values(
		array_filter(
			$db->events,
			static function ( array $event ): bool {
				return 'query' === $event['method'] && 'START TRANSACTION' === $event['detail'];
			}
		)
	);
	transaction_guard_assert( 1 === count( $starts ) && false === $starts[0]['result'], "{$case} did not reach exactly one false START TRANSACTION.", $db );
	$last_event    = end( $db->events );
	$expected_last = str_starts_with( $case, 'request' ) ? 'ROLLBACK AND NO CHAIN NO RELEASE' : 'START TRANSACTION';
	transaction_guard_assert( 'query' === $last_event['method'] && $expected_last === $last_event['detail'], "{$case} performed a database operation after the failed START TRANSACTION.", $db );
}

$service_path = getenv( 'IARF_PUBLICATION_SERVICE_PATH' );
if ( ! is_string( $service_path ) || '' === $service_path ) {
    $service_path = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';
}
require_once $service_path;

function transaction_guard_invoke_private( IARF_LMS_Publication_Service $service, string $method, array $arguments ) {
    $reflection = new ReflectionMethod( $service, $method );
    return $reflection->invokeArgs( $service, $arguments );
}

function transaction_guard_transaction_events( IARF_Transaction_Guard_Test_DB $db, string $statement ): array {
	return array_values(
		array_filter(
			$db->events,
			static function ( array $event ) use ( $statement ): bool {
				return 'query' === $event['method'] && ( $statement === $event['detail'] || ( in_array( $statement, array( 'COMMIT', 'ROLLBACK' ), true ) && $statement . ' AND NO CHAIN NO RELEASE' === $event['detail'] ) );
			}
		)
	);
}

function transaction_guard_assert_no_actions( string $case, IARF_Transaction_Guard_Test_DB $db ): void {
    transaction_guard_assert( [] === $GLOBALS['publication_transaction_actions'], "{$case} emitted a publication action.", $db );
    transaction_guard_assert( [] === $GLOBALS['publication_transaction_scheduled'], "{$case} scheduled work.", $db );
}

function transaction_guard_expected_snapshot( string $library_mode = 'linked' ): array {
	return array(
		'schema'                 => 2,
		'course'                 => array(
			'id'                    => 5,
			'status'                => 'published',
			'content_revision'      => 2,
			'published_revision_id' => 0,
			'publication_state'     => 'published',
			'sync_state'            => 'idle',
			'source_language'       => 'en',
			'manager_user_id'       => 7,
			'instructor_id'         => 7,
			'show_in_library'       => 1,
			'library_sync_mode'     => $library_mode,
			'library_item_id'       => 88,
			// Self-paced progression (P10): every snapshot names how its units open.
			'units_open'            => 'all',
			// The per-course hour-before reminder (P1c), off unless a course turns it on.
			'hour_before_reminder'  => 0,
		),
		'syllabus'               => array(),
		'attachments'            => array(),
		'course_relationships'   => array(),
		'syllabus_relationships' => array(),
		'languages'              => array(
			array(
				'language'        => 'en',
				'source'          => true,
				'workflow_status' => 'published',
				'status'          => 'published',
			),
		),
		'localizations'          => array(),
		'media_tracks'           => array(),
		'learning_operations'    => null,
		'calendar_image_intents' => array(),
		'document_validation'    => array( 'warnings' => array() ),
		'translation_workflow'   => array(
			'working_languages'         => array(
				array(
					'language'           => 'en',
					'status'             => 'published',
					'completion_percent' => 0,
					'delivery_level'     => 'text',
				),
			),
			'carried_forward_languages' => array(),
		),
	);
}

function transaction_guard_find_timeline_index( array $timeline, callable $predicate ): ?int {
    foreach ( $timeline as $index => $event ) {
        if ( $predicate( $event ) ) return $index;
    }
    return null;
}

function transaction_guard_request_start_false(): void {
    $db = transaction_guard_new_db( 'request', [ 'insert_result' => false ] );
    $service = new IARF_LMS_Publication_Service();
    $result = $service->request_publication( 5, 2, 7 );
    transaction_guard_expect_error( $result, 'publication_request_failed', 503, true, 'request start false', $db );
    transaction_guard_start_false( $db, 'request start false' );
    transaction_guard_assert( 1 === IARF_Course_Service::$validation_calls, 'Request did not complete the real snapshot and bounded integration preflight before START.', $db );
    $preflight_index = null;
    $start_index = null;
    $builder_reads = [];
    foreach ( $GLOBALS['publication_transaction_timeline'] as $index => $event ) {
        if ( 'integration_preflight' === $event['kind'] ) $preflight_index = $index;
        if ( 'db' !== $event['kind'] ) continue;
        if ( 'query' === $event['method'] && 'START TRANSACTION' === $event['detail'] ) $start_index = $index;
        if ( 'get_results' === $event['method'] && is_string( $event['detail'] )
            && ( false !== strpos( $event['detail'], 'FROM wp_iarf_lms_syllabus ' ) || false !== strpos( $event['detail'], 'FROM wp_iarf_lms_attachments ' ) ) ) {
            $builder_reads[] = $index;
        }
    }
    transaction_guard_assert( null !== $preflight_index && null !== $start_index && $preflight_index < $start_index, 'Request did not complete integration preflight before START.', $db );
    transaction_guard_assert( 2 === count( $builder_reads ) && $builder_reads[0] < $start_index && $builder_reads[1] < $start_index, 'Request did not read the real syllabus and attachment inputs before START.', $db );
    transaction_guard_assert( [] === $db->updates && [] === $db->inserts, 'Request wrote candidate state after failed START.', $db );
    transaction_guard_assert_no_actions( 'request start false', $db );
}

function transaction_guard_request_start_zero_late_rollback(): void {
    $db = transaction_guard_new_db( 'request_locked_course_missing_positive', [ 'start_result' => 0, 'missing_locked_course' => true ] );
    $result = ( new IARF_LMS_Publication_Service() )->request_publication( 5, 2, 7 );
    transaction_guard_expect_error( $result, 'course_not_found', 404, null, 'request acquired start then locked course disappeared', $db );
    transaction_guard_assert( 1 === count( transaction_guard_transaction_events( $db, 'START TRANSACTION' ) ), 'Request did not accept integer zero as a successful START.', $db );
    transaction_guard_assert( 1 === count( transaction_guard_transaction_events( $db, 'ROLLBACK' ) ), 'Request did not roll back after a post-START missing course.', $db );
    transaction_guard_assert( [] === $db->inserts && [] === $db->updates, 'Request mutated candidate state after its locked course disappeared.', $db );
    transaction_guard_assert_no_actions( 'request acquired start then locked course disappeared', $db );
}

// Withdrawal START and missing-lock cases now run in lms_publication_withdrawal_boundary_test.php
// against the admitted database-only owner; unrelated saga cases remain below.

function transaction_guard_fail_revision_start_false(): void {
    $db = transaction_guard_new_db( 'fail_start_false' );
    $revision = clone $db->worker_revision;
    $result = transaction_guard_invoke_private( new IARF_LMS_Publication_Service(), 'fail_revision', [ $revision, 'fixture_failure', 'Fixture failure', 44, 'active-lease' ] );
    transaction_guard_expect_error( $result, 'publication_failure_state_failed', 503, true, 'fail_revision start false', $db );
    transaction_guard_start_false( $db, 'fail_revision start false' );
    transaction_guard_assert( 3 === $db->heartbeat_calls, 'fail_revision did not run the existing lease guards before its failed START.', $db );
    transaction_guard_assert( [] === $db->updates && [] === $db->inserts, 'fail_revision wrote terminal state after failed START.', $db );
    transaction_guard_assert_no_actions( 'fail_revision start false', $db );
}

function transaction_guard_cancel_stale_start_false(): void {
    $db = transaction_guard_new_db( 'cancel_start_false' );
    $revision = clone $db->worker_revision;
    $result = transaction_guard_invoke_private( new IARF_LMS_Publication_Service(), 'cancel_stale_revision', [ $revision, 'A newer draft superseded this candidate.', 44, 'active-lease' ] );
    transaction_guard_expect_error( $result, 'publication_stale_state_failed', 503, true, 'cancel_stale_revision start false', $db );
    transaction_guard_start_false( $db, 'cancel_stale_revision start false' );
    transaction_guard_assert( 3 === $db->heartbeat_calls, 'cancel_stale_revision did not run the existing lease guards before its failed START.', $db );
    transaction_guard_assert( [] === $db->updates && [] === $db->inserts, 'cancel_stale_revision wrote stale state after failed START.', $db );
    transaction_guard_assert_no_actions( 'cancel_stale_revision start false', $db );
}

function transaction_guard_fail_revision_non_candidate_commit_false(): void {
    $db = transaction_guard_new_db( 'fail_non_candidate_commit_false', [ 'start_result' => 0, 'commit_results' => [ false ], 'locked_revision_state' => 'published' ] );
    $revision = clone $db->worker_revision;
    $result = transaction_guard_invoke_private( new IARF_LMS_Publication_Service(), 'fail_revision', [ $revision, 'fixture_failure', 'Fixture failure', 44, 'active-lease' ] );
    transaction_guard_expect_error( $result, 'publication_failure_state_failed', 500, null, 'fail_revision noncandidate COMMIT false', $db );
    $commits = transaction_guard_transaction_events( $db, 'COMMIT' );
    transaction_guard_assert( 1 === count( $commits ) && false === $commits[0]['result'], 'fail_revision did not reach the configured noncandidate false COMMIT.', $db );
    transaction_guard_assert( 1 === count( transaction_guard_transaction_events( $db, 'ROLLBACK' ) ), 'fail_revision noncandidate COMMIT failure did not roll back.', $db );
    transaction_guard_assert( [] === $db->updates && [] === $db->inserts, 'fail_revision mutated terminal state for a noncandidate revision.', $db );
    transaction_guard_assert_no_actions( 'fail_revision noncandidate COMMIT false', $db );
}

function transaction_guard_worker_terminal_failure_start_false(): void {
    $validation_error = new WP_Error( 'calendar_validation_failed', 'Calendar validation failed.', [ 'retryable' => false ] );
    $db = transaction_guard_new_db( 'worker', [ 'start_result' => false ] );
    IARF_Course_Service::$validation_result = $validation_error;
    ( new IARF_LMS_Publication_Service() )->process_job( 44 );
    transaction_guard_start_false( $db, 'worker terminal fail_revision start false' );
    transaction_guard_assert( 1 === IARF_Course_Service::$validation_calls, 'Worker fixture did not reach its real calendar integration validation failure.', $db );
    $job_updates = array_values( array_filter( $db->updates, static function ( array $update ): bool {
        return 'wp_iarf_lms_sync_jobs' === $update['table'];
    } ) );
    transaction_guard_assert( [] === $job_updates, 'Worker finalized or dead-lettered the job after fail_revision START failed.', $db );
    transaction_guard_assert( [] === $GLOBALS['publication_transaction_scheduled'], 'Worker scheduled a retry after fail_revision START failed.', $db );
    transaction_guard_assert( [] === $GLOBALS['publication_transaction_actions'] && [] === IARF_LMS_Metrics_Service::$records, 'Worker emitted terminal publication actions or metrics after fail_revision START failed.', $db );
}

function transaction_guard_candidate_create_success(): void {
    $db = transaction_guard_new_db( 'candidate_create_success', [
        'start_result' => 0,
        'default_commit_result' => 0,
        'library_sync_mode' => 'linked',
        'insert_results' => [ 1, 1, 1, 1, 1 ],
        'insert_ids' => [ 501, 601, 602, 603, 604 ],
        'update_results' => [ 1 ],
    ] );
    $result = ( new IARF_LMS_Publication_Service() )->request_publication( 5, 2, 7 );
    transaction_guard_assert( is_array( $result ), 'Successful candidate request did not return its real publication status.', $db );

    $revision_attempts = array_values( array_filter( $db->write_attempts, static function ( array $write ): bool {
        return 'insert' === $write['operation'] && 'wp_iarf_lms_course_revisions' === $write['table'];
    } ) );
    transaction_guard_assert( 1 === count( $revision_attempts ), 'Candidate request did not attempt exactly one immutable revision insert.', $db );
    $revision_data = $revision_attempts[0]['data'];
    $snapshot = json_decode( (string) $revision_data['payload'], true );
    transaction_guard_assert( is_array( $snapshot ), 'Candidate request did not persist a JSON snapshot.', $db );
    $requested_at = (string) ( $snapshot['publication_options']['requested_at'] ?? '' );
    transaction_guard_assert( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $requested_at ), 'Candidate snapshot has an unexpected request timestamp.', $db );
    $expected_snapshot = transaction_guard_expected_snapshot( 'linked' );
    $expected_snapshot['publication_options'] = [
        'zoom_policy' => 'required',
        'caption_delivery_policy' => 'primary',
        'reviewed_scope_checksum' => null,
        'review_token' => null,
        'notification_policy' => [ 'announcements' => 'default', 'reminders' => 'inherit' ],
        'notification_receipt' => [ 'announcements' => [ 'status' => 'eligible' ], 'reminders' => [ 'status' => 'eligible' ] ],
        'preflight' => true,
        'requested_at' => $requested_at,
        'acknowledged_published_translation_removal' => false,
        'published_translation_removal_count' => 0,
    ];
    $expected_payload = wp_json_encode( $expected_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    transaction_guard_assert( $expected_payload === $revision_data['payload'], 'Candidate revision payload differed from the literal representative snapshot.', $db );
    $created_at = (string) ( $revision_data['created_at'] ?? '' );
    transaction_guard_assert( '' !== $created_at && abs( strtotime( $created_at . ' UTC' ) - time() ) <= 120, 'Candidate revision row does not carry the UTC time of the request.', $db );
    unset( $revision_data['created_at'] );
    transaction_guard_assert( [
        'course_id' => 5,
        'content_revision' => 2,
        'revision_state' => 'candidate',
        'payload' => $expected_payload,
        'checksum' => hash( 'sha256', (string) $expected_payload ),
        'author_user_id' => 7,
    ] === $revision_data, 'Candidate revision row did not preserve its exact payload, checksum, author, and state.', $db );

    $job_types = [ 'library_stage', 'media_validate', 'caption_publish', 'promote' ];
    $job_inserts = array_values( array_filter( $db->write_attempts, static function ( array $write ): bool {
        return 'insert' === $write['operation'] && 'wp_iarf_lms_sync_jobs' === $write['table'];
    } ) );
    transaction_guard_assert( count( $job_types ) === count( $job_inserts ), 'Candidate request did not queue exactly the four required job types for a linked Library item.', $db );
    $expected_before_state = wp_json_encode( [ 'status' => 'published', 'published_revision_id' => 0, 'publication_state' => 'published', 'sync_state' => 'idle' ] );
    foreach ( $job_types as $order => $job_type ) {
        $job_id = 601 + $order;
        $expected_job = [
            'course_id' => 5,
            'revision_id' => 501,
            'job_type' => $job_type,
            'job_order' => $order,
            'job_status' => 'queued',
            'idempotency_key' => hash( 'sha256', implode( '|', [ 5, 501, 2, $job_type ] ) ),
            'payload' => wp_json_encode( [ 'content_revision' => 2, 'zoom_policy' => 'required' ] ),
            'before_state' => $expected_before_state,
            'next_attempt_at' => '2026-10-03 12:00:00',
        ];
        $job_data = $job_inserts[$order]['data'];
        foreach ( [ 'created_at', 'updated_at' ] as $stamp ) {
            transaction_guard_assert( abs( (int) strtotime( ( $job_data[ $stamp ] ?? '1970-01-01' ) . ' UTC' ) - time() ) <= 120, "Candidate job {$job_type} does not carry the UTC time in {$stamp}.", $db );
            unset( $job_data[ $stamp ] );
        }
        transaction_guard_assert( $expected_job === $job_data, "Candidate job {$job_type} row or order differed from the expected contract.", $db );
        transaction_guard_assert( $job_id === (int) $db->job_rows[501][$order]['id'], "Candidate job {$job_type} was not assigned its staged unique ID.", $db );
    }

	transaction_guard_assert(
		array(
			array(
				'table' => 'wp_iarf_lms_courses',
				'data'  => array(
					'publication_state' => 'candidate',
					'sync_state'        => 'queued',
				),
				'where' => array(
					'id'               => 5,
					'content_revision' => 2,
				),
			),
		) === transaction_guard_without_stamp( $db->updates ) && transaction_guard_stamped_utc( $db->updates ),
		'Candidate request did not apply the expected course compare-and-set.',
		$db
	);
	$starts  = transaction_guard_transaction_events( $db, 'START TRANSACTION' );
	$commits = transaction_guard_transaction_events( $db, 'COMMIT' );
	transaction_guard_assert( 1 === count( $starts ) && 0 === $starts[0]['result'], 'Candidate creation did not accept integer-zero START.', $db );
	transaction_guard_assert( 1 === count( $commits ) && 0 === $commits[0]['result'] && array() === transaction_guard_transaction_events( $db, 'ROLLBACK' ), 'Candidate creation did not accept integer-zero COMMIT exactly once.', $db );
	transaction_guard_assert( 1 === count( $GLOBALS['publication_transaction_scheduled'] ), 'Candidate creation did not schedule exactly one initial job.', $db );
	$scheduled = $GLOBALS['publication_transaction_scheduled'][0];
	transaction_guard_assert(
		array(
			'hook'   => 'iarf_lms_process_sync_job',
			'args'   => array( 'job_id' => 601 ),
			'group'  => 'iarf-lms-publication',
			'unique' => false,
		) === array_intersect_key( $scheduled, array_flip( array( 'hook', 'args', 'group', 'unique' ) ) ),
		'Candidate creation scheduled something other than its first ordered job.',
		$db
	);
	$commit_index   = transaction_guard_find_timeline_index(
		$GLOBALS['publication_transaction_timeline'],
		static function ( array $event ): bool {
			return 'db' === $event['kind'] && 'query' === $event['method'] && in_array( $event['detail'], array( 'COMMIT', 'COMMIT AND NO CHAIN NO RELEASE' ), true );
		}
	);
	$schedule_index = transaction_guard_find_timeline_index(
		$GLOBALS['publication_transaction_timeline'],
		static function ( array $event ): bool {
			return 'schedule' === $event['kind'];
		}
	);
	$status_index   = transaction_guard_find_timeline_index(
		$GLOBALS['publication_transaction_timeline'],
		static function ( array $event ): bool {
			return 'db' === $event['kind'] && 'get_row' === $event['method'] && is_string( $event['detail'] ) && false !== strpos( $event['detail'], 'SELECT id, course_id, content_revision, revision_state, checksum, payload' );
		}
	);
	transaction_guard_assert( null !== $commit_index && null !== $schedule_index && null !== $status_index && $commit_index < $schedule_index && $schedule_index < $status_index, 'Initial job scheduling did not occur after COMMIT and before reading its response status.', $db );

    transaction_guard_assert( 202 === (int) ( $result['http_status'] ?? 0 ) && 501 === (int) ( $result['revision_id'] ?? 0 ) && true === ( $result['current'] ?? false ) && 'candidate' === ( $result['revision_state'] ?? '' ), 'Candidate creation did not return its current 202 candidate status.', $db );
    transaction_guard_assert( 'required' === ( $result['zoom_policy'] ?? '' ) && [ true ] === ( $result['preflight'] ?? null ), 'Candidate response did not retain the selected Zoom policy and preflight result.', $db );
    transaction_guard_assert( [ 601, 602, 603, 604 ] === array_map( static function ( array $job ): int { return (int) $job['id']; }, $result['required_jobs'] ?? [] ), 'Candidate response did not read back the persisted required job IDs in order.', $db );
}

function transaction_guard_candidate_revision_insert_false(): void {
    $db = transaction_guard_new_db( 'candidate_revision_insert_false', [
        'start_result' => 0,
        'library_sync_mode' => 'linked',
        'insert_results' => [ false ],
    ] );
    $result = ( new IARF_LMS_Publication_Service() )->request_publication( 5, 2, 7 );
    transaction_guard_expect_error( $result, 'publication_request_failed', 500, null, 'candidate revision insert false', $db );
    transaction_guard_assert( 1 === count( transaction_guard_transaction_events( $db, 'ROLLBACK' ) ) && [] === transaction_guard_transaction_events( $db, 'COMMIT' ), 'Candidate revision insert failure did not roll back before commit.', $db );
    transaction_guard_assert( 1 === count( $db->write_attempts ) && 'wp_iarf_lms_course_revisions' === $db->write_attempts[0]['table'] && false === $db->write_attempts[0]['result'], 'Candidate revision insert failure did not reach its configured row result.', $db );
    transaction_guard_assert( [] === array_filter( $db->write_attempts, static function ( array $write ): bool { return 'wp_iarf_lms_sync_jobs' === $write['table']; } ) && [] === $db->updates && [] === $GLOBALS['publication_transaction_scheduled'], 'Candidate revision insert failure wrote jobs/course state or scheduled work.', $db );
}

function transaction_guard_candidate_middle_job_insert_false(): void {
	$db     = transaction_guard_new_db(
		'candidate_middle_job_insert_false',
		array(
			'start_result'      => 0,
			'library_sync_mode' => 'linked',
			'insert_results'    => array( 1, 1, false ),
			'insert_ids'        => array( 501, 601 ),
		)
	);
	$result = ( new IARF_LMS_Publication_Service() )->request_publication( 5, 2, 7 );
	transaction_guard_expect_error( $result, 'publication_request_failed', 500, null, 'candidate middle job insert false', $db );
	transaction_guard_assert( 1 === count( transaction_guard_transaction_events( $db, 'ROLLBACK' ) ) && array() === transaction_guard_transaction_events( $db, 'COMMIT' ), 'Middle job insert failure did not roll back before commit.', $db );
	transaction_guard_assert( 3 === count( $db->write_attempts ) && 0 === count( $db->job_rows[501] ?? array() ), 'Middle job insert failure did not follow one successful candidate revision and one successful first job.', $db );
	transaction_guard_assert( 'library_stage' === $db->write_attempts[1]['data']['job_type'] && false === $db->write_attempts[2]['result'] && 'media_validate' === $db->write_attempts[2]['data']['job_type'], 'Middle job insert failure did not occur at the second required job.', $db );
	transaction_guard_assert( array() === $db->updates && array() === $GLOBALS['publication_transaction_scheduled'], 'Middle job insert failure updated the course or scheduled work.', $db );
}

function transaction_guard_candidate_course_update_zero(): void {
    $db = transaction_guard_new_db( 'candidate_course_update_zero', [
        'start_result' => 0,
        'library_sync_mode' => 'linked',
        'insert_results' => [ 1, 1, 1, 1, 1 ],
        'insert_ids' => [ 501, 601, 602, 603, 604 ],
        'update_results' => [ 0 ],
    ] );
    $result = ( new IARF_LMS_Publication_Service() )->request_publication( 5, 2, 7 );
    transaction_guard_expect_error( $result, 'publication_request_failed', 500, null, 'candidate course update zero', $db );
    transaction_guard_assert( 1 === count( transaction_guard_transaction_events( $db, 'ROLLBACK' ) ) && [] === transaction_guard_transaction_events( $db, 'COMMIT' ), 'Candidate course update zero did not roll back before commit.', $db );
    transaction_guard_assert( 6 === count( $db->write_attempts ) && 0 === $db->write_attempts[5]['result'] && 'wp_iarf_lms_courses' === $db->write_attempts[5]['table'], 'Candidate course update did not reach its explicitly staged zero-row result after all inserts.', $db );
    transaction_guard_assert( [] === $GLOBALS['publication_transaction_scheduled'], 'Candidate course update zero scheduled work.', $db );
}

function transaction_guard_candidate_commit_false(): void {
	$db     = transaction_guard_new_db(
		'candidate_commit_false',
		array(
			'start_result'      => 0,
			'library_sync_mode' => 'linked',
			'insert_results'    => array( 1, 1, 1, 1, 1 ),
			'insert_ids'        => array( 501, 601, 602, 603, 604 ),
			'update_results'    => array( 1 ),
			'commit_results'    => array( false ),
		)
	);
	$result = ( new IARF_LMS_Publication_Service() )->request_publication( 5, 2, 7 );
	transaction_guard_expect_error( $result, 'publication_request_failed', 503, false, 'candidate commit false', $db );
	$commits = transaction_guard_transaction_events( $db, 'COMMIT' );
	transaction_guard_assert( 1 === count( $commits ) && false === $commits[0]['result'] && 0 === count( transaction_guard_transaction_events( $db, 'ROLLBACK' ) ), 'Candidate false COMMIT rolled back after its completion attempt.', $db );
	transaction_guard_assert( 6 === count( $db->write_attempts ) && 'candidate' === $db->updates[0]['data']['publication_state'] && 1 === $db->write_attempts[5]['result'], 'Candidate false COMMIT did not follow attempted revision/job/course writes.', $db );
	transaction_guard_assert( array() === $GLOBALS['publication_transaction_scheduled'], 'Candidate false COMMIT scheduled work.', $db );
}

function transaction_guard_candidate_creation_race(): void {
	$winner_payload = wp_json_encode(
		array(
			'schema'              => 2,
			'publication_options' => array(
				'zoom_policy' => 'defer',
				'preflight'   => true,
			),
		)
	);
	$winner         = array(
		'id'               => 711,
		'author_user_id'   => 7,
		'course_id'        => 5,
		'content_revision' => 2,
		'revision_state'   => 'candidate',
		'checksum'         => hash( 'sha256', (string) $winner_payload ),
		'payload'          => $winner_payload,
		'failure_code'     => '',
		'failure_message'  => null,
		'created_at'       => '2026-10-03 11:59:00',
		'published_at'     => null,
	);
	$db             = transaction_guard_new_db(
		'publication_race',
		array(
			'start_result'         => 0,
			'existing_revision_id' => 711,
			'race_revision'        => $winner,
			'race_jobs'            => array(
				array(
					'id'              => 712,
					'job_type'        => 'media_validate',
					'job_order'       => 0,
					'job_status'      => 'queued',
					'attempts'        => 0,
					'next_attempt_at' => '2026-10-03 12:00:00',
					'last_error'      => null,
					'completed_at'    => null,
				),
			),
			'course_overrides'     => array(
				'publication_state' => 'candidate',
				'sync_state'        => 'queued',
			),
		)
	);
	$result         = ( new IARF_LMS_Publication_Service() )->request_publication( 5, 2, 7 );
	transaction_guard_assert( is_array( $result ), 'Creation race did not adopt the locked winner through the real publication status reader.', $db );
	transaction_guard_assert( 711 === (int) ( $result['revision_id'] ?? 0 ) && 'candidate' === ( $result['revision_state'] ?? '' ) && true === ( $result['current'] ?? false ), 'Creation race did not return the winner as the current candidate.', $db );
	transaction_guard_assert( ! array_key_exists( 'http_status', $result ), 'Creation race incorrectly returned a new-request 202 status.', $db );
	transaction_guard_assert(
		array( 712 ) === array_map(
			static function ( array $job ): int {
				return (int) $job['id'];
			},
			$result['required_jobs'] ?? array()
		),
		'Creation race did not read back the winner job ID.',
		$db
	);
	$race_reads = array_values(
		array_filter(
			$db->events,
			static function ( array $event ): bool {
				return 'get_row' === $event['method'] && is_string( $event['detail'] ) && false !== strpos( $event['detail'], 'FROM wp_iarf_lms_course_revisions WHERE course_id = 5 AND content_revision = 2 LIMIT 1' );
			}
		)
	);
	transaction_guard_assert( 2 === count( $race_reads ) && false === strpos( $race_reads[0]['detail'], 'FOR UPDATE' ) && null === $race_reads[0]['result'] && false !== strpos( $race_reads[1]['detail'], 'FOR UPDATE' ) && is_array( $race_reads[1]['result'] ) && 711 === (int) $race_reads[1]['result']['id'], 'Creation race did not stage an absent preflight row followed by the locked winner row.', $db );
	transaction_guard_assert( array() === $db->inserts && array() === $db->updates && array() === $GLOBALS['publication_transaction_scheduled'], 'Creation race wrote a duplicate candidate/course row or scheduled a duplicate job.', $db );
	transaction_guard_assert( 1 === count( transaction_guard_transaction_events( $db, 'ROLLBACK' ) ) && array() === transaction_guard_transaction_events( $db, 'COMMIT' ), 'Creation race did not roll back its losing transaction.', $db );
}

$transaction_guard_cases = array(
	'request_start_false'                      => 'transaction_guard_request_start_false',
	'request_start_zero_late_rollback'         => 'transaction_guard_request_start_zero_late_rollback',
	'fail_revision_start_false'                => 'transaction_guard_fail_revision_start_false',
	'cancel_stale_start_false'                 => 'transaction_guard_cancel_stale_start_false',
	'fail_revision_non_candidate_commit_false' => 'transaction_guard_fail_revision_non_candidate_commit_false',
	'worker_terminal_failure_start_false'      => 'transaction_guard_worker_terminal_failure_start_false',
	'candidate_create_success'                 => 'transaction_guard_candidate_create_success',
	'candidate_revision_insert_false'          => 'transaction_guard_candidate_revision_insert_false',
	'candidate_middle_job_insert_false'        => 'transaction_guard_candidate_middle_job_insert_false',
	'candidate_course_update_zero'             => 'transaction_guard_candidate_course_update_zero',
	'candidate_commit_false'                   => 'transaction_guard_candidate_commit_false',
	'candidate_creation_race'                  => 'transaction_guard_candidate_creation_race',
);
if ( defined( 'IARF_PUBLICATION_GUARD_LIBRARY_ONLY' ) ) {
	return;
}
$selected_case = $argv[1] ?? 'all';
if ( 'all' === $selected_case ) {
    foreach ( $transaction_guard_cases as $case => $run ) $run();
} elseif ( isset( $transaction_guard_cases[$selected_case] ) ) {
    $transaction_guard_cases[$selected_case]();
} else {
    transaction_guard_fail( "Unknown case '{$selected_case}'. Available cases: " . implode( ', ', array_keys( $transaction_guard_cases ) ) );
}
fwrite( STDOUT, "LMS publication transaction guard test passed: {$selected_case}\n" );
