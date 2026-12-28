<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/fixtures/wp/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT_K', 'OBJECT_K' );

$GLOBALS['lms_fixture_options'] = array();

class WP_Error {
	private string $code;
	private string $message;
	public function __construct( $code, $message = '' ) {
		$this->code    = (string) $code;
		$this->message = (string) $message; }
	public function get_error_code() {
		return $this->code; }
	public function get_error_message() {
		return $this->message; }
}

function is_wp_error( $value ) {
	return $value instanceof WP_Error; }
function get_option( $name, $default = false ) {
	return $GLOBALS['lms_fixture_options'][ $name ] ?? $default; }
function lms_fixture_record_option_write( string $operation, string $name ): void {
	$db = $GLOBALS['wpdb'] ?? null;
	if ( is_object( $db ) && method_exists( $db, 'record_helper_write' ) ) {
		$db->record_helper_write( $operation, $name );
	}
}
function update_option( $name, $value ) {
	$GLOBALS['lms_fixture_options'][ $name ] = $value;
	lms_fixture_record_option_write( 'option_update', (string) $name );
	return true;
}
function add_option( $name, $value ) {
	if ( ! array_key_exists( $name, $GLOBALS['lms_fixture_options'] ) ) {
		$GLOBALS['lms_fixture_options'][ $name ] = $value;
		lms_fixture_record_option_write( 'option_add', (string) $name );
	}
	return true;
}
function current_time() {
	return '2026-07-22 12:00:00'; }
function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags ); }
function sanitize_key( $value ) {
	return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function sanitize_text_field( $value ) {
	return trim( (string) $value ); }
function esc_url_raw( $value ) {
	return trim( (string) $value ); }

class WP_CLI {
	public static array $successes = array();
	public static function add_command() {}
	public static function line() {}
	public static function warning() {}
	public static function success( $message ) {
		self::$successes[] = (string) $message; }
	public static function error( $message ) {
		throw new RuntimeException( (string) $message ); }
}

class LMS_Direct_Upgrade_DB {
	public string $prefix                      = 'wp_';
	public string $last_error                  = '';
	public int $insert_id                      = 0;
	public array $queries                      = array();
	public array $columns                      = array();
	public array $sessionColumnOverrides       = array();
	public array $sessionFitColumnOverrides    = array();
	public array $sessionLayoutColumnOverrides = array();
	public array $headerColumnOverrides        = array();
	public array $headerFitColumnOverrides     = array();
	public array $keys                         = array();
	public array $events                       = array();
	public array $transaction_controls         = array();
	public array $helper_writes                = array();
	public array $transaction_snapshot_history = array();
	private array $courseRows                  = array();
	private array $languages                   = array();
	private array $transaction_faults          = array();
	private ?array $transaction_snapshot       = null;
	private int $nextId                        = 10;
	private bool $omitSubtitleDrafts;
	private bool $omitCoverColumn;

	public function __construct( string $version, bool $omitSubtitleDrafts = false, bool $omitCoverColumn = false ) {
		$this->omitSubtitleDrafts = $omitSubtitleDrafts;
		$this->omitCoverColumn    = $omitCoverColumn;
		$course                   = array(
			'id',
			'slug',
			'title',
			'description',
			'type',
			'status',
			'instructor_id',
			'manager_user_id',
			'bp_group_id',
			'requires_enrollment',
			'access_mode',
			'image_url',
			'timezone',
			'library_item_id',
			'library_sync_mode',
			'show_in_library',
			'public_preview',
			'created_at',
			'updated_at',
		);
		if ( version_compare( $version, '1.10.0', '>=' ) ) {
			$course = array_merge( $course, array( 'source_language', 'content_revision', 'published_revision_id', 'publication_state', 'sync_state' ) );
		}
		$this->columns = array(
			'wp_iarf_lms_courses'               => $course,
			'wp_iarf_lms_course_contributors'   => array( 'id', 'course_id', 'library_author_id', 'role', 'display_name', 'sort_order' ),
			'wp_iarf_lms_syllabus'              => array(
				'id',
				'course_id',
				'parent_id',
				'slug',
				'library_item_id',
				'title',
				'sort_order',
				'calendar_event_id',
				'library_sync_mode',
				'file_version_id',
				'subtitle_version_id',
				'gdrive_file_id',
				'subtitle_gdrive_id',
				'subtitle_language',
				'is_encrypted',
				'original_filename',
				'youtube_id',
				'zoom_mode',
				'zoom_meeting_id',
				'zoom_join_url',
				'zoom_passcode',
				'recording_url',
				'description',
				'duration_minutes',
				'publish_to_calendar',
				'reminder_sent',
				'start_date',
			),
			'wp_iarf_lms_syllabus_contributors' => array( 'id', 'course_id', 'syllabus_id', 'library_author_id', 'role', 'display_name', 'sort_order' ),
			'wp_iarf_lms_enrollment'            => array( 'id', 'user_id', 'course_id', 'status', 'progress', 'date_enrolled' ),
			'wp_iarf_lms_attachments'           => array(
				'id',
				'course_id',
				'syllabus_id',
				'library_item_id',
				'library_sync_mode',
				'file_version_id',
				'sort_order',
				'gdrive_file_id',
				'is_encrypted',
				'original_filename',
				'url',
				'context',
				'custom_title',
				'description',
			),
			// Dev rollout installs/migrates Library 1.7 before either LMS
			// direct-upgrade path is exercised.
			'wp_free_library_items'             => array(
				'id',
				'parent_id',
				'language_code',
				'content_revision',
				'title',
				'slug',
				'description',
				'author_id',
				'status',
				'is_unlisted',
				'post_to_activity',
				'access_level',
				'lms_mode',
				'extra_data',
				'visibility',
				'date_created',
				'date_modified',
			),
			'wp_free_library_item_versions'     => array(
				'id',
				'item_id',
				'author_id',
				'file_type',
				'source_type',
				'source_value',
				'is_encrypted',
				'original_filename',
				'language_code',
				'variant_label',
				'version_role',
				'is_primary',
				'timeline_group',
				'source_version_id',
				'source_metadata',
				'readiness_status',
				'playback_compatible',
				'provider_managed',
				'source_hash',
				'date_created',
			),
		);
		if ( '1.11.0' === $version ) {
			$this->columns['wp_iarf_lms_sync_jobs'] = array(
				'id',
				'course_id',
				'revision_id',
				'job_type',
				'job_order',
				'job_status',
				'idempotency_key',
				'payload',
				'before_state',
				'attempts',
				'next_attempt_at',
				'locked_at',
				'started_at',
				'last_error',
				'created_at',
				'updated_at',
				'completed_at',
				'duration_ms',
			);
		}
		$this->courseRows[1] = array(
			'id'                    => 1,
			'title'                 => 'Fixture course',
			'status'                => 'draft',
			'source_language'       => 'en',
			'content_revision'      => 1,
			'published_revision_id' => 0,
			'publication_state'     => 'draft',
			'sync_state'            => 'idle',
		);
	}

	public function get_charset_collate() {
		return 'DEFAULT CHARACTER SET utf8mb4'; }
	public function esc_like( $value ) {
		return addcslashes( (string) $value, '_%\\' ); }

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		foreach ( $args as $arg ) {
			if ( preg_match( '/%[ds]/', $query, $match ) ) {
				$replacement = '%d' === $match[0] ? (string) (int) $arg : "'" . addslashes( (string) $arg ) . "'";
				$query       = preg_replace( '/%[ds]/', $replacement, $query, 1 );
			}
		}
		return $query;
	}

	public function get_var( $sql ) {
		$this->begin( $sql );
		if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $sql, $match ) ) {
			// Every core table is in this database, except the subtitle drafts where a case leaves them out.
			return isset( $this->columns[ $match[1] ] ) || ( 'wp_iarf_lms_subtitle_drafts' !== $match[1] && in_array( $match[1], IARF_LMS_DB_Installer::table_names(), true ) ) ? $match[1] : null;
		}
		if ( preg_match( "/SHOW COLUMNS FROM ([^ ]+) LIKE '([^']+)'/", $sql, $match ) ) {
			return in_array( $match[2], $this->columns[ trim( $match[1], '`' ) ] ?? array(), true ) ? $match[2] : null;
		}
		if ( false !== strpos( $sql, 'SELECT id FROM wp_iarf_content_languages WHERE language_code' ) && preg_match( "/language_code = '([^']+)'/", $sql, $match ) ) {
			return $this->languages[ $match[1] ]['id'] ?? null;
		}
		if ( false !== stripos( $sql, 'COUNT(' ) ) {
			return 0;
		}
		return null;
	}

	public function get_col( $sql, $column = 0 ) {
		unset( $column );
		$this->begin( $sql );
		if ( preg_match( '/SHOW COLUMNS FROM `([^`]+)`/', $sql, $match ) ) {
			return $this->columns[ $match[1] ] ?? array();
		}
		if ( false !== strpos( $sql, 'SELECT source_language FROM wp_iarf_lms_courses' ) ) {
			return array_column( $this->courseRows, 'source_language' );
		}
		return array();
	}

	public function get_results( $sql, $output = null ) {
		$this->begin( $sql );
		if ( $this->last_error ) {
			return null;
		}
		if ( preg_match( '/SHOW COLUMNS FROM `([^`]+)`$/', $sql, $match ) ) {
			$rows = array();
			foreach ( $this->columns[ $match[1] ] ?? array() as $field ) {
				if ( 'recording_plan' === $field ) $rows[] = array( 'Field' => $field, 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => 'wp_iarf_lms_courses' === $match[1] ? 'unspecified' : 'inherit', 'Extra' => '' );
				elseif ( 'reading_starts' === $field ) $rows[] = array( 'Field' => $field, 'Type' => 'longtext', 'Null' => 'YES', 'Default' => null );
				elseif ( 'recipient_user_id' === $field ) $rows[] = array( 'Field' => $field, 'Type' => 'bigint(20)', 'Null' => 'YES', 'Default' => null );
				elseif ( 'access_until' === $field ) $rows[] = array( 'Field' => $field, 'Type' => 'datetime', 'Null' => 'YES', 'Default' => null );
				elseif ( 'reviewed_via' === $field ) $rows[] = array( 'Field' => $field, 'Type' => 'varchar(20)', 'Null' => 'YES', 'Default' => null );
				elseif ( 'cover_mode' === $field ) $rows[] = array( 'Field' => $field, 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => 'fixed' );
				elseif ( 'header_layout' === $field && 'wp_iarf_lms_syllabus' === $match[1] ) $rows[] = array_merge( array( 'Field' => $field, 'Type' => 'varchar(20)', 'Null' => 'YES', 'Default' => null ), $this->sessionLayoutColumnOverrides );
				elseif ( 'header_layout' === $field ) $rows[] = array_merge( array( 'Field' => $field, 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => 'immersive' ), $this->headerColumnOverrides );
				elseif ( 'header_image_fit' === $field ) $rows[] = array_merge( array( 'Field' => $field, 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => 'contain' ), $this->headerFitColumnOverrides );
				elseif ( 'image_attachment_id' === $field ) $rows[] = array_merge( array( 'Field' => $field, 'Type' => 'bigint(20)', 'Null' => 'NO', 'Default' => '0' ), $this->sessionColumnOverrides );
				elseif ( 'image_fit' === $field ) $rows[] = array_merge( array( 'Field' => $field, 'Type' => 'varchar(20)', 'Null' => 'YES', 'Default' => null ), $this->sessionFitColumnOverrides );
				elseif ( in_array( $field, array( 'image_position_x', 'image_position_y' ), true ) ) $rows[] = array( 'Field' => $field, 'Type' => 'decimal(5,2)', 'Null' => 'NO', 'Default' => '50.00' );
			}
			return $rows;
		}
		if ( preg_match( '/SHOW INDEX FROM `([^`]+)`/', $sql, $match ) ) {
			$rows = array();
			foreach ( $this->keys[ $match[1] ] ?? array() as $key_name ) {
				$rows[] = array( 'Key_name' => $key_name );
			}
			return $rows;
		}
		if ( false !== strpos( $sql, 'SELECT id,source_language FROM wp_iarf_lms_courses' ) ) {
			return array_values( $this->courseRows );
		}
		if ( false !== strpos( $sql, 'FROM wp_iarf_lms_courses' ) && false !== strpos( $sql, 'ORDER BY' ) && OBJECT_K === $output ) {
			$rows = array();
			foreach ( $this->courseRows as $id => $row ) {
				$rows[ $id ] = (object) $row;
			}
			return $rows;
		}
		return array();
	}

	public function get_row( $sql, $output = null ) {
		$rows = $this->get_results( $sql, $output );
		return $rows ? reset( $rows ) : null;
	}

	public function query( $sql ) {
		$operation = strtoupper( trim( (string) $sql ) );
		if ( in_array( $operation, array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), true ) ) {
			return $this->transaction_control( $operation, (string) $sql );
		}
		$this->begin( $sql );
		if ( preg_match( '/^(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', trim( (string) $sql ) ) ) {
			$this->record_helper_write( 'query', trim( (string) $sql ) );
		}
		return $this->last_error ? false : 0;
	}

	public function insert( $table, $data ) {
		$this->last_error = '';
		$this->record_helper_write( 'insert', (string) $table );
		if ( 'wp_iarf_content_languages' === $table ) {
			$code = (string) $data['language_code'];
			if ( isset( $this->languages[ $code ] ) ) {
				$this->insert_id = (int) $this->languages[ $code ]['id'];
				return 0; }
			$data['id']               = $this->nextId++;
			$this->languages[ $code ] = $data;
			$this->insert_id          = (int) $data['id'];
			return 1;
		}
		$this->insert_id = $this->nextId++;
		return 1;
	}

	public function update( $table, $data = array(), $where = array() ) {
		$this->last_error = '';
		$this->record_helper_write( 'update', (string) $table );
		if ( 'wp_iarf_lms_courses' === $table && isset( $where['id'] ) ) {
			$id = (int) $where['id'];
			if ( isset( $this->courseRows[ $id ] ) ) {
				$before                  = $this->courseRows[ $id ];
				$this->courseRows[ $id ] = array_merge( $this->courseRows[ $id ], $data );
				return $before === $this->courseRows[ $id ] ? 0 : 1;
			}
		}
		return 0;
	}

	public function delete( $table = '', $where = array() ) {
		unset( $where );
		$this->last_error = '';
		$this->record_helper_write( 'delete', (string) $table );
		return 0;
	}

	public function inject_transaction_fault( string $operation, string $type, string $message ): void {
		$operation = strtoupper( trim( $operation ) );
		if ( ! in_array( $operation, array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), true ) ) {
			throw new InvalidArgumentException( 'Unsupported transaction control.' );
		}
		if ( ! in_array( $type, array( 'false', 'error', 'throw' ), true ) ) {
			throw new InvalidArgumentException( 'Unsupported transaction fault type.' );
		}
		$this->transaction_faults[ $operation ] = array(
			'type'    => $type,
			'message' => $message,
		);
	}

	public function set_course_source_language( int $id, string $language ): void {
		if ( isset( $this->courseRows[ $id ] ) ) {
			$this->courseRows[ $id ]['source_language'] = $language;
		}
	}

	public function state_snapshot(): array {
		return array(
			'course_rows'        => $this->courseRows,
			'language_rows'      => $this->languages,
			'fixture_wp_options' => $GLOBALS['lms_fixture_options'],
			'next_id'            => $this->nextId,
		);
	}

	public function has_transaction_snapshot(): bool {
		return null !== $this->transaction_snapshot;
	}

	public function reset_observed_operations(): void {
		$this->events                       = array();
		$this->transaction_controls         = array();
		$this->helper_writes                = array();
		$this->transaction_snapshot_history = array();
	}

	public function record_helper_write( string $operation, string $target ): void {
		$event                 = array(
			'event'     => 'helper_write',
			'operation' => $operation,
			'target'    => $target,
		);
		$this->helper_writes[] = $event;
		$this->events[]        = $event;
	}

	public function applyDdl( string $sql ): void {
		if ( ! preg_match( '/CREATE TABLE\s+([^\s(]+)\s*\((.*)\)\s*(?:ENGINE=[^\s]+\s+)?DEFAULT CHARACTER SET/s', $sql, $match ) ) {
			return;
		}
		$table = trim( $match[1], '`' );
		if ( $this->omitSubtitleDrafts && 'wp_iarf_lms_subtitle_drafts' === $table ) {
			return;
		}
		$found = $this->columns[ $table ] ?? array();
		$keys  = $this->keys[ $table ] ?? array();
		foreach ( preg_split( '/\r?\n/', $match[2] ) as $line ) {
			$line = trim( $line, " \t\r\n," );
			if ( '' === $line ) {
				continue;
			}
			if ( preg_match( '/^(?:UNIQUE KEY|KEY)\s+`?([A-Za-z0-9_]+)`?/i', $line, $key ) ) {
				$keys[] = $key[1];
				continue; }
			if ( preg_match( '/^PRIMARY KEY/i', $line ) ) {
				$keys[] = 'PRIMARY';
				continue; }
			if ( preg_match( '/^(?:PRIMARY|UNIQUE|KEY|CONSTRAINT)\b/i', $line ) ) {
				continue;
			}
			if ( preg_match( '/^`?([A-Za-z0-9_]+)`?\s+/', $line, $column ) ) {
				$found[] = $column[1];
			}
		}
		$this->columns[ $table ] = array_values( array_unique( $found ) );
		$this->keys[ $table ]    = array_values( array_unique( $keys ) );
		if ( $this->omitCoverColumn && 'wp_iarf_lms_courses' === $table ) {
			$this->columns[ $table ] = array_values( array_diff( $this->columns[ $table ], array( 'image_position_y' ) ) );
		}
		if ( 'wp_iarf_lms_courses' === $table ) {
			foreach ( $this->courseRows as &$row ) {
				$row += array(
					'recording_plan'        => 'unspecified',
					'source_language'       => 'en',
					'content_revision'      => 1,
					'published_revision_id' => 0,
					'publication_state'     => 'draft',
					'sync_state'            => 'idle',
				);
			}
			unset( $row );
		}
	}

	public function rowCounts(): array {
		return array(
			'courses'   => count( $this->courseRows ),
			'languages' => count( $this->languages ),
		);
	}

	public function hasColumn( string $table, string $column ): bool {
		return in_array( $column, $this->columns[ $table ] ?? array(), true );
	}

	private function transaction_control( string $operation, string $sql ) {
		$this->begin( $sql );
		$state_before = $this->state_snapshot();
		$fault        = $this->transaction_faults[ $operation ] ?? null;
		unset( $this->transaction_faults[ $operation ] );

		if ( $fault ) {
			if ( 'false' === $fault['type'] ) {
				$this->last_error = '';
				$this->record_transaction_control( $operation, 'false', false, '', $state_before );
				return false;
			}
			if ( 'error' === $fault['type'] ) {
				$this->last_error = $fault['message'];
				$this->record_transaction_control( $operation, 'error', 0, $this->last_error, $state_before );
				return 0;
			}
			$this->last_error = '';
			$this->record_transaction_control( $operation, 'throw', 'throw', '', $state_before, $fault['message'] );
			throw new RuntimeException( 'Synthetic transaction-control exception.' );
		}

		if ( 'START TRANSACTION' === $operation ) {
			$this->transaction_snapshot           = $state_before;
			$this->transaction_snapshot_history[] = array(
				'operation' => $operation,
				'state'     => $state_before,
			);
		} elseif ( 'ROLLBACK' === $operation ) {
			if ( null !== $this->transaction_snapshot ) {
				$this->restore_state( $this->transaction_snapshot );
			}
			$this->transaction_snapshot = null;
		} elseif ( 'COMMIT' === $operation ) {
			$this->transaction_snapshot = null;
		}
		$this->record_transaction_control( $operation, 'success', 0, '', $state_before );
		return 0;
	}

	private function record_transaction_control( string $operation, string $status, $return_value, string $diagnostic, array $state_before, string $exception = '' ): void {
		$event = array(
			'event'                          => 'transaction_control',
			'operation'                      => $operation,
			'status'                         => $status,
			'return'                         => $return_value,
			'last_error'                     => $diagnostic,
			'exception'                      => $exception,
			'helper_write_count'             => count( $this->helper_writes ),
			'snapshot_pending_after_control' => null !== $this->transaction_snapshot,
			'state_before_control'           => $state_before,
		);
		if ( 'success' === $status && 'ROLLBACK' === $operation ) {
			$event['state_after_control'] = $this->state_snapshot();
		}
		$this->transaction_controls[] = $event;
		$this->events[]               = $event;
	}

	private function restore_state( array $snapshot ): void {
		$this->courseRows               = $snapshot['course_rows'];
		$this->languages                = $snapshot['language_rows'];
		$this->nextId                   = $snapshot['next_id'];
		$GLOBALS['lms_fixture_options'] = $snapshot['fixture_wp_options'];
	}

	private function begin( string $sql ): void {
		$this->last_error = '';
		$this->queries[]  = $sql;
		if ( false !== strpos( $sql, 'wp_iarf_lms_courses' ) && false !== strpos( $sql, 'source_language' ) && ! in_array( 'source_language', $this->columns['wp_iarf_lms_courses'] ?? array(), true ) ) {
			$this->last_error = 'Unknown column source_language';
		}
	}
}

function dbDelta( $sql ) {
	$GLOBALS['wpdb']->applyDdl( (string) $sql ); }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/class-lms-migration-command.php';

function migration_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS direct-upgrade fixture failed: {$message}\n" );
		exit( 1 ); }
}

function reconciliation_control_assert( array &$failures, bool $condition, string $message ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
}

function prepare_reconciliation_control_case( $command, ReflectionMethod $audit ): array {
	$GLOBALS['lms_fixture_options'] = array(
		'iarf_lms_db_version'                         => '1.13.7',
		'iarf_lms_localization_migration_pending'     => '1',
		'free_library_localization_migration_pending' => 'no',
		'fixture_snapshot_marker'                     => 'before reconciliation',
	);
	$GLOBALS['wpdb']                = new LMS_Direct_Upgrade_DB( '1.13.7' );
	$db                             = $GLOBALS['wpdb'];
	$upgraded                       = IARF_LMS_DB_Installer::complete_controlled_upgrade();
	migration_assert( true === $upgraded, 'control-fault fixture controlled DDL failed' );
	$installed = $audit->invoke( $command, false, null );
	migration_assert( ! empty( $installed['schema']['ready'] ) && empty( $installed['audit_errors'] ), 'control-fault fixture schema did not become auditable' );
	$db->set_course_source_language( 1, 'EN' );
	$before = $db->state_snapshot();
	$db->reset_observed_operations();
	return array( $db, $installed, $before );
}

function invoke_reconciliation_captured( ReflectionMethod $reconcile, $command, array $drive_audit ): array {
	try {
		return array(
			'result' => $reconcile->invoke( $command, $drive_audit ),
			'thrown' => null,
		);
	} catch ( Throwable $error ) {
		return array(
			'result' => null,
			'thrown' => $error,
		);
	}
}

function has_finite_reconciliation_error( array $attempt ): bool {
	$error = $attempt['result'] ?? null;
	return null === ( $attempt['thrown'] ?? null )
		&& is_wp_error( $error )
		&& 'lms_reconciliation_failed' === $error->get_error_code()
		&& '' !== $error->get_error_message()
		&& strlen( $error->get_error_message() ) <= 512;
}

function summarize_reconciliation_controls( array $controls ): string {
	$summary = array();
	foreach ( $controls as $control ) {
		$summary[] = implode(
			':',
			array(
				$control['operation'] ?? '?',
				$control['status'] ?? '?',
				(string) ( $control['return'] ?? '?' ),
				'writes=' . ( $control['helper_write_count'] ?? '?' ),
				'error=' . ( $control['last_error'] ?? '' ),
			)
		);
	}
	return implode( ',', $summary );
}

$command    = new IARF_LMS_Migration_Command();
$reflection = new ReflectionClass( $command );
$audit      = $reflection->getMethod( 'audit' );
$audit->setAccessible( true );
$reconcile = $reflection->getMethod( 'apply_reconciliation' );
$reconcile->setAccessible( true );
$blocking = $reflection->getMethod( 'blocking_issues' );
$blocking->setAccessible( true );

foreach ( array( '1.9.0', '1.10.0', '1.11.0', '1.13.7' ) as $fromVersion ) {
	$GLOBALS['lms_fixture_options'] = array(
		'iarf_lms_db_version'                         => $fromVersion,
		'iarf_lms_localization_migration_pending'     => '1',
		'free_library_localization_migration_pending' => 'no',
	);
	$GLOBALS['wpdb']                = new LMS_Direct_Upgrade_DB( $fromVersion );

	$before = $audit->invoke( $command, false, null );
	migration_assert( empty( $before['audit_errors'] ), "{$fromVersion} preflight queried a column absent from its deployed shape" );
	migration_assert( empty( $before['schema']['ready'] ), "{$fromVersion} unexpectedly reports additive LMS schema before upgrade" );

	$upgraded = IARF_LMS_DB_Installer::complete_controlled_upgrade();
	$migration_detail = is_wp_error( $upgraded ) ? ' (' . $upgraded->get_error_code() . ': ' . $upgraded->get_error_message() . ')' : '';
	migration_assert( true === $upgraded, "{$fromVersion} controlled DDL failed{$migration_detail}" );
	migration_assert( $GLOBALS['wpdb']->hasColumn( 'wp_iarf_lms_courses', 'image_position_x' ) && $GLOBALS['wpdb']->hasColumn( 'wp_iarf_lms_courses', 'image_position_y' ), "{$fromVersion} upgrade did not add both cover-position columns" );
	migration_assert( $GLOBALS['wpdb']->hasColumn( 'wp_iarf_lms_courses', 'header_layout' ), "{$fromVersion} upgrade did not add header layout" );
	migration_assert( $GLOBALS['wpdb']->hasColumn( 'wp_iarf_lms_syllabus', 'image_fit' ), "{$fromVersion} upgrade did not add per-session image fit" );
	migration_assert( $GLOBALS['wpdb']->hasColumn( 'wp_iarf_lms_syllabus', 'header_layout' ), "{$fromVersion} upgrade did not add per-session header layout" );
	migration_assert( '1.14.3' === get_option( 'iarf_lms_session_cover_schema_version' ), "{$fromVersion} upgrade did not stamp session-cover marker 1.14.3" );
	migration_assert( $GLOBALS['wpdb']->hasColumn( 'wp_iarf_lms_courses', 'recording_plan' ) && $GLOBALS['wpdb']->hasColumn( 'wp_iarf_lms_syllabus', 'recording_plan' ), "{$fromVersion} upgrade did not add both recording-plan columns" );
	migration_assert( '1.14.5' === get_option( 'iarf_lms_recording_plan_schema_version' ), "{$fromVersion} upgrade did not stamp independent recording-plan scope" );
	migration_assert( '1.14.0' === get_option( 'iarf_lms_db_version' ), "{$fromVersion} upgrade changed the pinned base schema marker" );
	migration_assert( ! array_key_exists( 'iarf_lms_recording_plan_initialization', $GLOBALS['lms_fixture_options'] ) && ! array_key_exists( 'iarf_lms_recording_plan_legacy_defaults', $GLOBALS['lms_fixture_options'] ), "{$fromVersion} full upgrade implicitly initialized the IARF baseline" );
	migration_assert( $GLOBALS['wpdb']->hasColumn( 'wp_iarf_lms_sync_jobs', 'lease_token' ), "{$fromVersion} upgrade did not add the worker lease fence" );
	$installed = $audit->invoke( $command, false, $before['gdrive'] );
	migration_assert( ! empty( $installed['schema']['ready'] ) && empty( $installed['audit_errors'] ), "{$fromVersion} additive schema did not become auditable" );

	$countsBefore = $GLOBALS['wpdb']->rowCounts();
	$first        = $reconcile->invoke( $command, $installed['gdrive'] );
	migration_assert( ! is_wp_error( $first ), "{$fromVersion} reconciliation failed" );
	$countsAfterFirst = $GLOBALS['wpdb']->rowCounts();
	$second           = $reconcile->invoke( $command, $installed['gdrive'] );
	migration_assert( ! is_wp_error( $second ), "{$fromVersion} repeat reconciliation failed" );
	migration_assert( $countsAfterFirst === $GLOBALS['wpdb']->rowCounts(), "{$fromVersion} repeat reconciliation changed row counts" );
	migration_assert( $countsBefore['courses'] === $countsAfterFirst['courses'], "{$fromVersion} upgrade changed the course row count" );

	update_option( 'iarf_lms_localization_migration_pending', '0' );
	$verified = $audit->invoke( $command, false, $installed['gdrive'] );
	$issues   = $blocking->invoke( $command, $verified, true, false );
	migration_assert( array() === $issues, "{$fromVersion} verify remained blocked: " . implode( '; ', $issues ) );
	$command->verify( array(), array() );
}

// SHOW COLUMNS may omit integer display width. Keep the signed identity and
// DEFAULT 0 requirements while allowing that equivalent physical spelling.
$GLOBALS['lms_fixture_options'] = array( 'iarf_lms_db_version' => '1.13.7' );
$GLOBALS['wpdb'] = new LMS_Direct_Upgrade_DB( '1.13.7' );
$GLOBALS['wpdb']->sessionColumnOverrides = array( 'Type' => 'bigint' );
$widthless = IARF_LMS_DB_Installer::complete_controlled_upgrade();
migration_assert( true === $widthless && '1.14.3' === get_option( 'iarf_lms_session_cover_schema_version' ), 'signed bigint without display width must verify and stamp session cover marker' );

$GLOBALS['lms_fixture_options'] = array( 'iarf_lms_db_version' => '1.13.7' );
$GLOBALS['wpdb'] = new LMS_Direct_Upgrade_DB( '1.13.7' );
$GLOBALS['wpdb']->sessionColumnOverrides = array( 'Default' => null );
$missing_default = IARF_LMS_DB_Installer::complete_controlled_upgrade();
migration_assert( is_wp_error( $missing_default ) && 'session_cover_schema_incomplete' === $missing_default->get_error_code(), 'missing session image DEFAULT 0 must fail controlled upgrade' );
migration_assert( ! array_key_exists( 'iarf_lms_session_cover_schema_version', $GLOBALS['lms_fixture_options'] ), 'missing session image default must not stamp marker' );

$GLOBALS['lms_fixture_options'] = array( 'iarf_lms_db_version' => '1.13.7' );
$GLOBALS['wpdb'] = new LMS_Direct_Upgrade_DB( '1.13.7' );
$GLOBALS['wpdb']->headerColumnOverrides = array( 'Default' => 'split' );
$wrong_header_default = IARF_LMS_DB_Installer::complete_controlled_upgrade();
migration_assert( is_wp_error( $wrong_header_default ) && 'session_cover_schema_incomplete' === $wrong_header_default->get_error_code(), 'wrong header layout default must fail controlled upgrade' );
migration_assert( ! array_key_exists( 'iarf_lms_session_cover_schema_version', $GLOBALS['lms_fixture_options'] ), 'wrong header layout default must not stamp marker' );

foreach ( array(
	array( 'Type' => 'varchar(10)' ),
	array( 'Null' => 'NO' ),
	array( 'Default' => 'contain' ),
) as $fit_override ) {
	$GLOBALS['lms_fixture_options'] = array( 'iarf_lms_db_version' => '1.13.7' );
	$GLOBALS['wpdb'] = new LMS_Direct_Upgrade_DB( '1.13.7' );
	$GLOBALS['wpdb']->sessionFitColumnOverrides = $fit_override;
	$bad_session_fit = IARF_LMS_DB_Installer::complete_controlled_upgrade();
	migration_assert( is_wp_error( $bad_session_fit ) && 'session_cover_schema_incomplete' === $bad_session_fit->get_error_code(), 'invalid nullable session image_fit shape must fail controlled upgrade' );
	migration_assert( ! array_key_exists( 'iarf_lms_session_cover_schema_version', $GLOBALS['lms_fixture_options'] ), 'invalid nullable session image_fit must not stamp marker' );
}

foreach ( array(
	array( 'Type' => 'varchar(10)' ),
	array( 'Null' => 'NO' ),
	array( 'Default' => 'immersive' ),
) as $layout_override ) {
	$GLOBALS['lms_fixture_options'] = array( 'iarf_lms_db_version' => '1.13.7' );
	$GLOBALS['wpdb'] = new LMS_Direct_Upgrade_DB( '1.13.7' );
	$GLOBALS['wpdb']->sessionLayoutColumnOverrides = $layout_override;
	$bad_session_layout = IARF_LMS_DB_Installer::complete_controlled_upgrade();
	migration_assert( is_wp_error( $bad_session_layout ) && 'session_cover_schema_incomplete' === $bad_session_layout->get_error_code(), 'invalid nullable session header_layout shape must fail controlled upgrade' );
	migration_assert( ! array_key_exists( 'iarf_lms_session_cover_schema_version', $GLOBALS['lms_fixture_options'] ), 'invalid nullable session header_layout must not stamp marker' );
}

$GLOBALS['lms_fixture_options'] = array(
	'iarf_lms_db_version'                     => '1.13.7',
	'iarf_lms_localization_migration_pending' => '1',
);
$GLOBALS['wpdb']                = new LMS_Direct_Upgrade_DB( '1.13.7', true );
$incomplete                     = IARF_LMS_DB_Installer::complete_controlled_upgrade();
migration_assert( is_wp_error( $incomplete ) && 'lms_tables_missing' === $incomplete->get_error_code() && str_contains( $incomplete->get_error_message(), 'wp_iarf_lms_subtitle_drafts' ), 'controlled upgrade must fail when subtitle draft DDL is incomplete' );
migration_assert( ! array_key_exists( 'iarf_lms_subtitle_drafts_schema_version', $GLOBALS['lms_fixture_options'] ), 'incomplete subtitle schema must not stamp its readiness marker' );
migration_assert( '1' === $GLOBALS['lms_fixture_options']['iarf_lms_localization_migration_pending'], 'incomplete subtitle schema must keep localization migration pending' );

$GLOBALS['lms_fixture_options'] = array( 'iarf_lms_db_version' => '1.13.7' );
$GLOBALS['wpdb']                = new LMS_Direct_Upgrade_DB( '1.13.7', false, true );
$incomplete                     = IARF_LMS_DB_Installer::complete_controlled_upgrade();
migration_assert( is_wp_error( $incomplete ) && 'cover_position_schema_incomplete' === $incomplete->get_error_code(), 'a partial cover-column upgrade must fail closed' );
migration_assert( '1.13.7' === get_option( 'iarf_lms_db_version' ), 'incomplete cover schema must not stamp the new DB version' );
migration_assert( '1' === get_option( 'iarf_lms_localization_migration_pending' ), 'incomplete cover schema must keep migration pending' );

$control_failures    = array();
$control_diagnostics = array();

// The option store above is a fixture-only in-process fake. Restoring it is
// not evidence that a native options table or object cache rolls back with SQL.
foreach ( array( 'false', 'error', 'throw' ) as $fault_type ) {
	[ $db, $installed, $before ] = prepare_reconciliation_control_case( $command, $audit );
	$db->inject_transaction_fault( 'START TRANSACTION', $fault_type, "synthetic START {$fault_type} fault" );
	$attempt               = invoke_reconciliation_captured( $reconcile, $command, $installed['gdrive'] );
	$case                  = "START {$fault_type}";
	$state                 = $db->state_snapshot();
	$control_diagnostics[] = $case . ': controls=' . summarize_reconciliation_controls( $db->transaction_controls ) . '; helper_writes=' . count( $db->helper_writes ) . '; result=' . ( is_wp_error( $attempt['result'] ?? null ) ? $attempt['result']->get_error_code() : get_debug_type( $attempt['result'] ) ) . '; thrown=' . ( $attempt['thrown'] instanceof Throwable ? $attempt['thrown']->getMessage() : 'none' ) . '; state_languages=' . count( $state['language_rows'] ) . '; course_language=' . ( $state['course_rows'][1]['source_language'] ?? '' );
	reconciliation_control_assert( $control_failures, has_finite_reconciliation_error( $attempt ), "{$case} must return a finite lms_reconciliation_failed WP_Error" );
	reconciliation_control_assert( $control_failures, array() === $db->helper_writes, "{$case} must perform no helper writes" );
	reconciliation_control_assert( $control_failures, array( 'START TRANSACTION' ) === array_column( $db->transaction_controls, 'operation' ), "{$case} must not COMMIT or ROLLBACK before acquiring the transaction" );
	reconciliation_control_assert( $control_failures, $before === $db->state_snapshot(), "{$case} must leave the fixture state unchanged" );
	reconciliation_control_assert( $control_failures, ! $db->has_transaction_snapshot(), "{$case} must not capture a transaction snapshot" );
}

foreach ( array( 'false', 'error', 'throw' ) as $fault_type ) {
	[ $db, $installed, $before ] = prepare_reconciliation_control_case( $command, $audit );
	$db->inject_transaction_fault( 'COMMIT', $fault_type, "synthetic COMMIT {$fault_type} fault" );
	$attempt               = invoke_reconciliation_captured( $reconcile, $command, $installed['gdrive'] );
	$case                  = "COMMIT {$fault_type}";
	$controls              = $db->transaction_controls;
	$commit                = $controls[1] ?? array();
	$rollback              = $controls[2] ?? array();
	$control_diagnostics[] = $case . ': controls=' . summarize_reconciliation_controls( $controls ) . '; helper_writes=' . count( $db->helper_writes ) . '; result=' . ( is_wp_error( $attempt['result'] ?? null ) ? $attempt['result']->get_error_code() : get_debug_type( $attempt['result'] ) ) . '; thrown=' . ( $attempt['thrown'] instanceof Throwable ? $attempt['thrown']->getMessage() : 'none' );
	reconciliation_control_assert( $control_failures, has_finite_reconciliation_error( $attempt ), "{$case} must return a finite lms_reconciliation_failed WP_Error" );
	reconciliation_control_assert( $control_failures, array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ) === array_column( $controls, 'operation' ), "{$case} must attempt its owned ROLLBACK" );
	reconciliation_control_assert( $control_failures, 'success' === ( $rollback['status'] ?? null ), "{$case} must complete the best-effort ROLLBACK" );
	reconciliation_control_assert( $control_failures, (int) ( $commit['helper_write_count'] ?? 0 ) > 0, "{$case} must fault after reconciliation helper writes" );
	reconciliation_control_assert( $control_failures, ! empty( $commit['state_before_control']['language_rows'] ), "{$case} must have seeded missing language rows before COMMIT" );
	reconciliation_control_assert( $control_failures, 'EN' !== ( $commit['state_before_control']['course_rows'][1]['source_language'] ?? '' ), "{$case} must have normalized the seeded legacy course language before COMMIT" );
	reconciliation_control_assert( $control_failures, ( $commit['state_before_control']['fixture_wp_options'] ?? array() ) !== ( $before['fixture_wp_options'] ?? array() ), "{$case} must change fixture options before COMMIT" );
	reconciliation_control_assert( $control_failures, $before === $db->state_snapshot(), "{$case} successful fixture ROLLBACK must restore rows and fake options" );
	reconciliation_control_assert( $control_failures, ! $db->has_transaction_snapshot(), "{$case} successful fixture ROLLBACK must clear its snapshot" );
}

foreach ( array( 'false', 'error', 'throw' ) as $fault_type ) {
	[ $db, $installed ] = prepare_reconciliation_control_case( $command, $audit );
	$db->inject_transaction_fault( 'COMMIT', 'throw', 'synthetic COMMIT throw before rollback fault' );
	$db->inject_transaction_fault( 'ROLLBACK', $fault_type, "synthetic ROLLBACK {$fault_type} fault" );
	$attempt               = invoke_reconciliation_captured( $reconcile, $command, $installed['gdrive'] );
	$case                  = "ROLLBACK {$fault_type}";
	$controls              = $db->transaction_controls;
	$rollback              = $controls[2] ?? array();
	$attempt_error         = $attempt['result'] ?? null;
	$control_diagnostics[] = $case . ': controls=' . summarize_reconciliation_controls( $controls ) . '; helper_writes=' . count( $db->helper_writes ) . '; result=' . ( is_wp_error( $attempt_error ) ? $attempt_error->get_error_code() . ':' . $attempt_error->get_error_message() : get_debug_type( $attempt_error ) ) . '; thrown=' . ( $attempt['thrown'] instanceof Throwable ? $attempt['thrown']->getMessage() : 'none' );
	reconciliation_control_assert( $control_failures, null === ( $attempt['thrown'] ?? null ), "{$case} must not escape as a PHP exception" );
	reconciliation_control_assert( $control_failures, is_wp_error( $attempt_error ) && 'lms_reconciliation_failed' === $attempt_error->get_error_code(), "{$case} must remain a lms_reconciliation_failed WP_Error" );
	reconciliation_control_assert( $control_failures, is_wp_error( $attempt_error ) && 'Could not confirm the LMS reconciliation rollback. Migration remains pending.' === $attempt_error->get_error_message(), "{$case} must return the bounded rollback-failure message" );
	reconciliation_control_assert( $control_failures, array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ) === array_column( $controls, 'operation' ), "{$case} must attempt exactly one owned ROLLBACK" );
	reconciliation_control_assert( $control_failures, $fault_type === ( $rollback['status'] ?? null ), "{$case} fault must be recorded by the transaction-control fake" );
	reconciliation_control_assert( $control_failures, ! empty( $rollback['snapshot_pending_after_control'] ) && $db->has_transaction_snapshot(), "{$case} must leave the failed fake rollback snapshot pending" );
}

[ $db, $installed ]    = prepare_reconciliation_control_case( $command, $audit );
$clean                 = invoke_reconciliation_captured( $reconcile, $command, $installed['gdrive'] );
$clean_result          = $clean['result'] ?? null;
$clean_controls        = $db->transaction_controls;
$control_diagnostics[] = 'clean-zero: controls=' . summarize_reconciliation_controls( $clean_controls ) . '; helper_writes=' . count( $db->helper_writes ) . '; result=' . ( is_wp_error( $clean_result ) ? $clean_result->get_error_code() . ':' . $clean_result->get_error_message() : get_debug_type( $clean_result ) );
reconciliation_control_assert( $control_failures, null === ( $clean['thrown'] ?? null ) && ! is_wp_error( $clean_result ), 'clean numeric-zero START and COMMIT controls must succeed' );
reconciliation_control_assert( $control_failures, array( 'START TRANSACTION', 'COMMIT' ) === array_column( $clean_controls, 'operation' ), 'clean numeric-zero controls must complete START then COMMIT' );
reconciliation_control_assert( $control_failures, 0 === ( $clean_controls[0]['return'] ?? null ) && 0 === ( $clean_controls[1]['return'] ?? null ), 'clean transaction controls must accept numeric zero returns' );
reconciliation_control_assert( $control_failures, '' === ( $clean_controls[0]['last_error'] ?? null ) && '' === ( $clean_controls[1]['last_error'] ?? null ), 'clean transaction controls must have no fresh diagnostics' );
reconciliation_control_assert( $control_failures, is_array( $clean_result ) && 1 === ( $clean_result['languages_normalized'] ?? null ) && isset( $clean_result['quarantined'] ), 'clean success must retain the reconciliation result and counters' );
reconciliation_control_assert( $control_failures, ! $db->has_transaction_snapshot(), 'successful fixture COMMIT must clear its snapshot' );

[ $db, $installed ]    = prepare_reconciliation_control_case( $command, $audit );
$db->last_error        = 'stale diagnostic before START';
$stale                 = invoke_reconciliation_captured( $reconcile, $command, $installed['gdrive'] );
$stale_controls        = $db->transaction_controls;
$control_diagnostics[] = 'stale-before-start: controls=' . summarize_reconciliation_controls( $stale_controls ) . '; helper_writes=' . count( $db->helper_writes ) . '; result=' . ( is_wp_error( $stale['result'] ?? null ) ? $stale['result']->get_error_code() . ':' . $stale['result']->get_error_message() : get_debug_type( $stale['result'] ?? null ) );
reconciliation_control_assert( $control_failures, null === ( $stale['thrown'] ?? null ) && ! is_wp_error( $stale['result'] ?? null ), 'stale pre-START diagnostics must not reject a clean reconciliation' );
reconciliation_control_assert( $control_failures, array( 'START TRANSACTION', 'COMMIT' ) === array_column( $stale_controls, 'operation' ), 'stale pre-START diagnostics must still allow a clean transaction' );
reconciliation_control_assert( $control_failures, '' === ( $stale_controls[0]['last_error'] ?? null ), 'the clean START event must contain no stale diagnostic' );

if ( $control_failures ) {
	migration_assert(
		false,
		"LMS reconciliation transaction-control contract failures:\n- "
		. implode( "\n- ", $control_failures )
		. "\nDETAIL " . implode( "\nDETAIL ", $control_diagnostics )
	);
}

echo "LMS direct-upgrade, partial-DDL, and reconciliation transaction-control fixtures passed.\n";
