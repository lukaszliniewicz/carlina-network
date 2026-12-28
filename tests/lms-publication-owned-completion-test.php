<?php
/**
 * Shared owned producer fault protocol using the actual publication service.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

define( 'IARF_PUBLICATION_GUARD_LIBRARY_ONLY', true );
require_once __DIR__ . '/lms_publication_transaction_guard_test.php';

/**
 * Run the candidate publication request against the shared SQL-aware business fixture.
 *
 * @param array  $settings Fixed fixture descriptors.
 * @return array Operation result, bound database, and business preimage.
 */
function publication_owned_run( array $settings = array() ): array {
	$db     = transaction_guard_new_db(
		'owned_completion',
		array_merge(
			array(
				'start_result'      => 0,
				'library_sync_mode' => 'linked',
			),
			$settings
		)
	);
	$before = $db->owned_state();
	$writer = new IARF_LMS_Publication_Service();
	$result = $writer->request_publication( 5, 2, 7 );
	return array( $result, $db, $before );
}

/**
 * Assert one finite failure, transaction effect, and detached-effect boundary.
 *
 * @param string $operation Fixed producer family.
 * @param string $name Descriptor label.
 * @param array  $protocol Fixed fault and expected outcome.
 * @return void
 */
function publication_owned_fault( string $operation, string $name, array $protocol ): void {
	list( $result, $db, $before ) = publication_owned_run( $protocol['settings'] );
	$family                       = 'publication_request';
	$code                         = $protocol['code'] ?? $family . ( 'rollback' === $protocol['outcome'] ? '_rollback_failed' : '_failed' );
	transaction_guard_expect_error( $result, $code, $protocol['status'], null, $operation . ':' . $name, $db );
	transaction_guard_assert( false === strpos( $result->get_error_message(), 'Private fixture' ), $name . ': exposed internal diagnostic text', $db );
	$data      = $result->get_error_data();
	$rollbacks = transaction_guard_transaction_events( $db, 'ROLLBACK' );
	$commits   = transaction_guard_transaction_events( $db, 'COMMIT' );
	transaction_guard_assert( array() === $GLOBALS['publication_transaction_scheduled'] && array() === $GLOBALS['publication_transaction_actions'], $name . ': detached success effects ran', $db );
	if ( 'commit' === $protocol['outcome'] ) {
		transaction_guard_assert(
			array(
				'status'                  => 503,
				'retryable'               => false,
				'outcome'                 => 'unknown',
				'reconciliation_required' => true,
			) === $data,
			$name . ': uncertain commit data differs',
			$db
		);
		transaction_guard_assert( count( $commits ) === ( $protocol['commit_count'] ?? 1 ) && array() === $rollbacks && $before !== $db->owned_state(), $name . ': uncertain completion was compensated or lost durable/pending writes', $db );
	} elseif ( 'rollback' === $protocol['outcome'] ) {
		$expected = array(
			'status'                  => 503,
			'retryable'               => false,
			'outcome'                 => 'unknown',
			'reconciliation_required' => true,
			'original_error'          => $family . '_failed',
		);
		transaction_guard_assert( $expected === $data && count( $rollbacks ) === ( $protocol['rollback_count'] ?? 0 ) && array() === $commits, $name . ': unknown abort data/control differs', $db );
		transaction_guard_assert( ( $protocol['restored'] ?? false ) ? $before === $db->owned_state() : $before !== $db->owned_state(), $name . ': rollback durability differs', $db );
	} elseif ( 'start' === $protocol['outcome'] ) {
		transaction_guard_assert(
			array(
				'status'    => 503,
				'retryable' => true,
			) === $data && 1 === count( $rollbacks ) && $before === $db->owned_state() && 0 === $db->owned_mutations,
			$name . ': failed start continued or lost verified cleanup',
			$db
		);
	} elseif ( 'schema' === $protocol['outcome'] ) {
		transaction_guard_assert( 'course_transaction_schema_unavailable' === $result->get_error_code() && array() === $commits && array() === $rollbacks && array() === transaction_guard_transaction_events( $db, 'START TRANSACTION' ) && $before === $db->owned_state(), $name . ': schema refusal performed controls/writes', $db );
	} else {
		transaction_guard_assert( 1 === count( $rollbacks ) && array() === $commits && $before === $db->owned_state() && false === $db->transaction_open, $name . ': verified abort failed to restore its business preimage', $db );
	}
}

$protocols = array(
	'schema_missing'            => array(
		'settings' => array( 'publication_probe_options' => array( 'omit' => 'iarf_lms_course_revisions' ) ),
		'outcome'  => 'schema',
		'code'     => 'course_transaction_schema_unavailable',
		'status'   => 503,
	),
	'schema_myisam'             => array(
		'settings' => array( 'publication_probe_options' => array( 'engine_overrides' => array( 'iarf_lms_courses' => 'MyISAM' ) ) ),
		'outcome'  => 'schema',
		'code'     => 'course_transaction_schema_unavailable',
		'status'   => 503,
	),
	'schema_duplicate'          => array(
		'settings' => array( 'publication_probe_options' => array( 'duplicate' => true ) ),
		'outcome'  => 'schema',
		'code'     => 'course_transaction_schema_unavailable',
		'status'   => 503,
	),
	'schema_malformed'          => array(
		'settings' => array( 'publication_probe_options' => array( 'array_rows' => true ) ),
		'outcome'  => 'schema',
		'code'     => 'course_transaction_schema_unavailable',
		'status'   => 503,
	),
	'start_false_unopened'      => array(
		'settings' => array( 'publication_probe_options' => array( 'start_result' => false ) ),
		'outcome'  => 'start',
		'status'   => 503,
	),
	'start_false_opened'        => array(
		'settings' => array(
			'publication_probe_options' => array(
				'start_result' => false,
				'start_opens'  => true,
			),
		),
		'outcome'  => 'start',
		'status'   => 503,
	),
	'start_throw_opened'        => array(
		'settings' => array(
			'publication_probe_options' => array(
				'start_throw' => true,
				'start_opens' => true,
			),
		),
		'outcome'  => 'start',
		'status'   => 503,
	),
	'owned_state_dropped'       => array(
		'settings' => array( 'owned_faults' => array( 'loss_stage' => 'insert' ) ),
		'outcome'  => 'rollback',
		'status'   => 503,
	),
	'owned_state_unknown'       => array(
		'settings' => array(
			'owned_faults' => array(
				'loss_stage'    => 'insert',
				'unknown_state' => true,
			),
		),
		'outcome'  => 'rollback',
		'status'   => 503,
	),
	'completion_state_dropped'  => array(
		'settings'     => array( 'owned_faults' => array( 'loss_stage' => 'course_readback' ) ),
		'outcome'      => 'commit',
		'commit_count' => 0,
		'status'       => 503,
	),
	'completion_state_unknown'  => array(
		'settings'     => array(
			'owned_faults' => array(
				'loss_stage'    => 'course_readback',
				'unknown_state' => true,
			),
		),
		'outcome'      => 'commit',
		'commit_count' => 0,
		'status'       => 503,
	),
	'rollback_false_active'     => array(
		'settings'       => array(
			'owned_faults'              => array( 'update_result' => 0 ),
			'publication_probe_options' => array( 'rollback_result' => false ),
		),
		'outcome'        => 'rollback',
		'rollback_count' => 1,
		'status'         => 503,
	),
	'rollback_false_closed'     => array(
		'settings'       => array(
			'owned_faults'              => array( 'update_result' => 0 ),
			'publication_probe_options' => array(
				'rollback_result'         => false,
				'rollback_false_but_idle' => true,
			),
		),
		'outcome'        => 'rollback',
		'rollback_count' => 1,
		'restored'       => true,
		'status'         => 503,
	),
	'rollback_throw_closed'     => array(
		'settings'       => array(
			'owned_faults'              => array( 'update_result' => 0 ),
			'publication_probe_options' => array( 'rollback_throw' => true ),
		),
		'outcome'        => 'rollback',
		'rollback_count' => 1,
		'restored'       => true,
		'status'         => 503,
	),
	'commit_false_durable'      => array(
		'settings' => array( 'publication_probe_options' => array( 'commit_result' => false ) ),
		'outcome'  => 'commit',
		'status'   => 503,
	),
	'commit_throw_durable'      => array(
		'settings' => array( 'publication_probe_options' => array( 'commit_throw' => true ) ),
		'outcome'  => 'commit',
		'status'   => 503,
	),
	'commit_ack_lost'           => array(
		'settings' => array( 'publication_probe_options' => array( 'commit_result' => null ) ),
		'outcome'  => 'commit',
		'status'   => 503,
	),
	'commit_diagnostic_durable' => array(
		'settings' => array( 'publication_probe_options' => array( 'commit_diagnostic' => true ) ),
		'outcome'  => 'commit',
		'status'   => 503,
	),
);
foreach ( array( 'insert', 'update' ) as $write ) {
	foreach ( array( false, 0, true, '1' ) as $index => $result ) {
		$protocols[ $write . '_' . get_debug_type( $result ) . '_' . $index ] = array(
			'settings' => array( 'owned_faults' => array( $write . '_result' => $result ) ),
			'outcome'  => 'abort',
			'status'   => 500,
		);
	}
	foreach ( array( 'diagnostic', 'throw' ) as $failure ) {
		$protocols[ $write . '_' . $failure ] = array(
			'settings' => array( 'owned_faults' => array( $write . '_' . $failure => true ) ),
			'outcome'  => 'abort',
			'status'   => 500,
		);
	}
}
foreach ( array( 'course_lock', 'revision_lookup', 'revision_readback', 'course_readback' ) as $stage ) {
	foreach ( array(
		'false'        => array( 'row_result' => false ),
		'zero'         => array( 'row_result' => 0 ),
		'boolean'      => array( 'row_result' => true ),
		'string'       => array( 'row_result' => 'row' ),
		'count_bool'   => array( 'row_count' => true ),
		'count_string' => array( 'row_count' => '1' ),
		'malformed'    => array( 'row_result' => array( 'id' => 5 ) ),
		'diagnostic'   => array( 'row_diagnostic' => true ),
		'throw'        => array( 'row_throw' => true ),
	) as $failure => $descriptor ) {
		$protocols[ $stage . '_' . $failure ] = array(
			'settings' => array( 'owned_faults' => array_merge( array( 'row_stage' => $stage ), $descriptor ) ),
			'outcome'  => 'abort',
			'status'   => 500,
		);
	}
}
foreach ( array( 'candidate' ) as $operation ) {
	list( $result, $db ) = publication_owned_run();
	transaction_guard_assert( is_array( $result ), $operation . ': healthy native-zero controls failed', $db );
	$starts  = transaction_guard_transaction_events( $db, 'START TRANSACTION' );
	$commits = transaction_guard_transaction_events( $db, 'COMMIT' );
	transaction_guard_assert( 1 === count( $starts ) && 0 === $starts[0]['result'] && 1 === count( $commits ) && 0 === $commits[0]['result'] && 'COMMIT AND NO CHAIN NO RELEASE' === $commits[0]['detail'] && false === $db->transaction_open, $operation . ': healthy completion lacked exact zero/no-chain/idle proof', $db );
	transaction_guard_assert( 1 === count( $GLOBALS['publication_transaction_scheduled'] ), $operation . ': healthy completion effects/counter differ', $db );
	$expected_tables = array( 'wp_iarf_lms_courses', 'wp_iarf_lms_course_revisions', 'wp_iarf_lms_sync_jobs' );
	// The course-text tables (texts, versions, translations) and the section set
	// (sections, unit settings, heading translations) are independent optional
	// sets, admitted after the required footprint.
	$structure_tables = array( 'wp_iarf_lms_page_translations', 'wp_iarf_lms_pages', 'wp_iarf_lms_page_versions', 'wp_iarf_lms_sections', 'wp_iarf_lms_unit_settings', 'wp_iarf_lms_section_translations' );
	transaction_guard_assert( array_merge( $expected_tables, $structure_tables ) === $db->publication_admission_evidence()[0]['bindings'], $operation . ': actual owner admitted a different finite footprint', $db );
	foreach ( $expected_tables as $table ) {
		publication_owned_fault(
			$operation,
			'required_table_missing_' . $table,
			array(
				'settings' => array( 'publication_probe_options' => array( 'omit' => $table ) ),
				'outcome'  => 'schema',
				'code'     => 'course_transaction_schema_unavailable',
				'status'   => 503,
			)
		);
		publication_owned_fault(
			$operation,
			'required_table_myisam_' . $table,
			array(
				'settings' => array( 'publication_probe_options' => array( 'engine_overrides' => array( $table => 'MyISAM' ) ) ),
				'outcome'  => 'schema',
				'code'     => 'course_transaction_schema_unavailable',
				'status'   => 503,
			)
		);
	}
	foreach ( $protocols as $name => $protocol ) {
		publication_owned_fault( $operation, $name, $protocol );
	}
}

// Current insert/job readbacks must echo every supplied field and canonical scalar.
foreach ( array( 'candidate' ) as $operation ) {
	foreach ( array(
		'payload'          => 'changed',
		'checksum'         => 'changed',
		'course_id'        => '05',
		'content_revision' => true,
		'id'               => '0901',
	) as $field => $value ) {
		publication_owned_fault(
			$operation,
			'revision_readback_' . $field,
			array(
				'settings' => array(
					'owned_faults' => array(
						'row_stage' => 'revision_readback',
						'row_field' => $field,
						'row_value' => $value,
					),
				),
				'outcome'  => 'abort',
				'status'   => 500,
			)
		);
	}
	foreach ( array(
		'prepare_result' => false,
		'prepare_throw'  => true,
	) as $field => $value ) {
		publication_owned_fault(
			$operation,
			$field,
			array(
				'settings' => array( 'owned_faults' => array( $field => $value ) ),
				'outcome'  => 'abort',
				'status'   => 500,
			)
		);
	}
}
foreach ( array(
	'idempotency_key' => 'changed',
	'job_order'       => '00',
	'payload'         => 'changed',
	'before_state'    => null,
	'next_attempt_at' => 'changed',
	'revision_id'     => 999,
) as $field => $value ) {
	publication_owned_fault(
		'candidate',
		'job_readback_' . $field,
		array(
			'settings' => array(
				'owned_faults' => array(
					'row_stage' => 'job_readback',
					'row_field' => $field,
					'row_value' => $value,
				),
			),
			'outcome'  => 'abort',
			'status'   => 500,
		)
	);
}
$db                                      = transaction_guard_new_db( 'post_preflight_active', array( 'start_result' => 0 ) );
IARF_Course_Service::$preflight_callback = static function () use ( $db ): void {
	$db->transaction_open = true;
};
$result                                  = ( new IARF_LMS_Publication_Service() )->request_publication( 5, 2, 7 );
transaction_guard_expect_error( $result, 'course_transaction_active', 409, false, 'post-preflight caller transaction', $db );
transaction_guard_assert( array() === transaction_guard_transaction_events( $db, 'START TRANSACTION' ) && array() === transaction_guard_transaction_events( $db, 'ROLLBACK' ) && array() === $db->inserts && $db->transaction_open, 'post-preflight active proof controlled a caller transaction', $db );
$db                                      = transaction_guard_new_db( 'post_preflight_rebind', array( 'start_result' => 0 ) );
$other                                   = null;
IARF_Course_Service::$preflight_callback = static function () use ( &$other ): void {
	$other = transaction_guard_new_db( 'replacement_connection' );
};
$result                                  = ( new IARF_LMS_Publication_Service() )->request_publication( 5, 2, 7 );
transaction_guard_expect_error( $result, 'publication_request_failed', 503, false, 'post-preflight connection rebind', $db );
transaction_guard_assert( array() === transaction_guard_transaction_events( $db, 'START TRANSACTION' ) && array() === $db->inserts && array() === $other->inserts && array() === $other->updates, 'post-preflight connection rebound owned persistence', $db );

$db       = transaction_guard_new_db( 'original_revision_error', array( 'start_result' => 0 ) );
$original = new WP_Error(
	'course_revision_conflict',
	'The existing exact revision refusal.',
	array(
		'status'           => 409,
		'content_revision' => 2,
	)
);
IARF_LMS_Localization_Service::$owned_revision_error = $original;
$result = ( new IARF_LMS_Publication_Service() )->request_publication( 5, 2, 7 );
transaction_guard_assert( $original === $result && 1 === count( transaction_guard_transaction_events( $db, 'ROLLBACK' ) ) && array() === $db->inserts, 'owned request replaced or reclassified the existing revision refusal', $db );

foreach ( array( 'actor', 'policy', 'ambient_actor' ) as $denial ) {
	$db = transaction_guard_new_db( 'denied_actor', array( 'start_result' => 0 ) );
	if ( 'policy' === $denial ) {
		IARF_LMS_Access_Policy::$allow = false;
	} elseif ( 'ambient_actor' === $denial ) {
		IARF_LMS_Access_Policy::$change_actor = true;
	}
	$result = ( new IARF_LMS_Publication_Service() )->request_publication( 5, 2, 'actor' === $denial ? 8 : 7 );
	transaction_guard_expect_error( $result, 'policy' === $denial ? 'rest_forbidden' : 'publication_actor_mismatch', 403, null, 'request ' . $denial . ' denial', $db );
	transaction_guard_assert( array() === $db->inserts && array() === $db->updates && array() === $GLOBALS['publication_transaction_scheduled'], 'request denial performed mutations/effects', $db );
}
// Integration refuses a missing current pin before any course lock or write.
foreach ( array( 'candidate' ) as $operation ) {
	list( $result, $db, $before ) = publication_owned_run( array( 'owned_faults' => array( 'missing_library_item' => true ) ) );
	transaction_guard_expect_error( $result, 'publication_library_reference_changed', 409, null, $operation . ':missing current pin', $db );
	$course_locks = array_filter( $db->events, static fn( array $event ): bool => 'get_row' === $event['method'] && is_string( $event['detail'] ) && str_contains( $event['detail'], 'iarf_lms_courses' ) && str_contains( $event['detail'], 'FOR UPDATE' ) );
	transaction_guard_assert( array() === $course_locks && $before === $db->owned_state() && 1 === count( transaction_guard_transaction_events( $db, 'ROLLBACK' ) ) && array() === $db->inserts && array() === $db->updates, 'missing current pin reached a course lock/write or lost the verified abort', $db );
	foreach ( array( 'manager_user_id', 'instructor_id', 'show_in_library', 'library_item_id' ) as $field ) {
		publication_owned_fault(
			$operation,
			'course_consumed_field_' . $field,
			array(
				'settings' => array(
					'owned_faults' => array(
						'row_stage' => 'course_lock',
						'row_field' => $field,
						'row_value' => 'malformed',
					),
				),
				'outcome'  => 'abort',
				'status'   => 500,
			)
		);
	}
	publication_owned_fault(
		$operation,
		'empty_preparation',
		array(
			'settings' => array( 'owned_faults' => array( 'prepare_result' => '' ) ),
			'outcome'  => 'abort',
			'status'   => 500,
		)
	);
}
transaction_guard_request_start_false();
transaction_guard_candidate_create_success();
echo 'Publication owned completion: shared protocols passed.' . PHP_EOL;
