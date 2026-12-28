<?php
/**
 * Fixed promotion ownership, retention and completion fault matrix.
 *
 * @package IARF_Network
 */

declare(strict_types=1);
require_once __DIR__ . '/fixtures/lms-publication-promotion-probe.php';

/**
 * Run the shared fixed matrix or one retained legacy boundary slice.
 *
 * @param string $slice Selected fixed boundary slice.
 * @return void
 */
function promotion_matrix( string $slice = 'all' ): void {
	if ( in_array( $slice, array( 'all', 'preflight' ), true ) ) {
		foreach ( array(
			'active'  => array( 'active' => true ),
			'unknown' => array( 'unknown' => true ),
		) as $name => $fault ) {
			foreach ( array( false, true ) as $worker ) {
				list( $result, $db, $before ) = promotion_run( $fault, $worker );
				promotion_expect( $worker ? null === $result : is_wp_error( $result ), $name . ': entry refusal' );
				promotion_expect( array() === $db->events && 0 === $db->starts && wp_json_encode( array( $db->courses, $db->revisions, $db->jobs ) ) === $before, $name . ': entry business effects' );
			}
		}
		foreach ( array(
			'author-zero'            => array( 'author' => 0 ),
			'ambient-mismatch'       => array( 'ambient' => 8 ),
			'revoked'                => array( 'deny' => true ),
			'policy-principal-drift' => array( 'policy_actor_drift' => true ),
		) as $name => $fault ) {
			list( $result, $db ) = promotion_run( $fault );
			promotion_expect( is_wp_error( $result ) && 'publication_forbidden' === $result->get_error_code(), $name . ': explicit principal' );
			promotion_expect( ! in_array( 'captions-activated', $db->events, true ) && ! in_array( 'integrations-reconciled', $db->events, true ) && ! $db->transaction_open, $name . ': provider reached before authorization' );
		}
		foreach ( array(
			'start'       => array(
				'start_phase'   => 1,
				'start_options' => array( 'start_result' => false ),
			),
			'locked-read' => array( 'locked_course_error' => true ),
		) as $name => $fault ) {
			list( $result, $db ) = promotion_run( $fault );
			promotion_expect( is_wp_error( $result ) && 'publication_candidate_preflight_failed' === $result->get_error_code(), $name . ': preflight finite refusal' );
			promotion_expect( ! in_array( 'integrations-reconciled', $db->events, true ) && 0 === $db->commits && ! $db->transaction_open, $name . ': preflight reached provider' );
		}
		foreach ( array(
			'start'          => array(
				'start_phase'   => 1,
				'start_options' => array( 'start_result' => false ),
			),
			'course-read'    => array( 'locked_course_error' => true ),
			'candidate-read' => array( 'locked_candidate_error' => true ),
		) as $name => $fault ) {
			list( $result, $db ) = promotion_run( $fault, true );
			promotion_expect( null === $result && 'failed' === $db->jobs[44]['job_status'] && null !== $db->jobs[44]['next_attempt_at'], $name . ': public worker retained retryability' );
			promotion_expect( 1 === count( array_filter( $GLOBALS['promotion_events'], static fn( $event ) => 'scheduled' === $event ) ), $name . ': retry transport was not scheduled exactly once' );
			promotion_expect( 'candidate' === $db->revisions[9]['revision_state'] && 'candidate' === $db->courses[5]['publication_state'] && ! in_array( 'integrations-reconciled', $db->events, true ) && ! in_array( 'captions-compensated', $db->events, true ), $name . ': public worker terminalized or compensated a preflight refusal' );
		}
	}
	if ( in_array( $slice, array( 'all', 'final' ), true ) ) {
		foreach ( array( 'library_youtube_conversion_required', 'library_youtube_retirement_unavailable' ) as $code ) {
			foreach ( array( false, true ) as $history ) {
				list( $result, $db, $before ) = promotion_run(
					array(
						'library'       => true,
						'library_error' => $code,
						'first_attempt' => true,
						'history'       => $history,
						'ambient'       => 0,
					),
					true
				);
				$preimage                     = json_decode( $before, true );
				$terminal                     = 'library_youtube_conversion_required' === $code;
				$job                          = $db->jobs[44];
				promotion_expect( null === $result && 1 === $job['attempts'] && null === $job['lease_token'] && null === $job['locked_at'], $code . ': first worker attempt released its lease' );
				promotion_expect( ( $terminal ? 'dead_letter' : 'failed' ) === $job['job_status'] && str_starts_with( $job['last_error'], '[' . $code . '] ' ), $code . ': persisted actionable job failure' );
				promotion_expect( $terminal ? null === $job['next_attempt_at'] && ! empty( $job['completed_at'] ) : strtotime( $job['next_attempt_at'] . ' UTC' ) > time(), $code . ': retry timing' );
				promotion_expect( ( $terminal ? 0 : 1 ) === count( array_keys( $GLOBALS['promotion_events'], 'scheduled', true ) ), $code . ': automatic retry transport' );
				promotion_expect( ( $terminal ? 'failed' : 'candidate' ) === $db->revisions[9]['revision_state'] && ( $terminal ? $code : '' ) === $db->revisions[9]['failure_code'], $code . ': candidate failure state' );
				promotion_expect( ( $terminal ? ( $history ? 'published' : 'draft' ) : 'candidate' ) === $db->courses[5]['publication_state'] && ( $terminal ? 'sync_failed' : 'running' ) === $db->courses[5]['sync_state'], $code . ': course failure state' );
				promotion_expect( $preimage[0][5]['published_revision_id'] === $db->courses[5]['published_revision_id'] && $preimage[1][9]['payload'] === $db->revisions[9]['payload'] && $preimage[1][9]['checksum'] === $db->revisions[9]['checksum'], $code . ': retained publication pointer and immutable candidate' );
				promotion_expect( ! $history || $preimage[1][8] === $db->revisions[8], $code . ': retained published history' );
				promotion_expect( 1 === count( array_keys( $db->events, 'library-promoted', true ) ) && ! in_array( 'captions-finalized', $db->events, true ) && ! in_array( 'activity', $db->events, true ) && ! $db->transaction_open && 0 === $GLOBALS['promotion_actor'], $code . ': no completion effects and restored worker principal' );
			}
		}
		foreach ( array(
			array(),
			array( 'library' => true ),
			array( 'history' => true ),
			array(
				'history'        => true,
				'previous_state' => 'superseded',
			),
		) as $fault ) {
			list( $result, $db, $before ) = promotion_run( $fault );
			promotion_expect( true === $result && 2 === $db->starts && 2 === $db->commits && false === $db->transaction_open, 'healthy owned completion' );
			promotion_expect( 'published' === $db->revisions[9]['revision_state'] && hash( 'sha256', $db->revisions[9]['payload'] ) === $db->revisions[9]['checksum'] && 9 === $db->courses[5]['published_revision_id'], 'healthy immutable payload and pointer' );
			promotion_expect( in_array( 'captions-finalized', $db->events, true ) && in_array( 'activity', $db->events, true ), 'healthy postcommit effects' );
			$starts         = array_keys( $db->events, 'query:START TRANSACTION', true );
			$commits        = array_keys( $db->events, 'query:COMMIT AND NO CHAIN NO RELEASE', true );
			$mapping        = array_search( 'integration-mapped', $db->events, true );
			$revision_write = array_search( 'write:wp_iarf_lms_course_revisions', $db->events, true );
			$pointer_write  = array_search( 'write:wp_iarf_lms_courses', $db->events, true );
			$finalized      = array_search( 'captions-finalized', $db->events, true );
			promotion_expect( $commits[0] < array_search( 'captions-activated', $db->events, true ) && array_search( 'integrations-reconciled', $db->events, true ) < $starts[1] && $starts[1] < $mapping && $mapping < $revision_write && $revision_write < $pointer_write && $pointer_write < $commits[1] && $commits[1] < $finalized, 'healthy preparation, lock, mutation, pointer, commit and cleanup order' );
			if ( ! empty( $fault['library'] ) ) {
				promotion_expect( $mapping < array_search( 'library-promoted', $db->events, true ) && array_search( 'library-promoted', $db->events, true ) < $revision_write, 'healthy borrowed projection order' );
			}

			if ( ! empty( $fault['history'] ) ) {
				$prior                   = json_decode( $before, true )[1][8];
				$prior['revision_state'] = 'superseded';
				promotion_expect( $prior === $db->revisions[8], 'prior immutable history preserved' );
			}
		}
		list( $result, $db, $before ) = promotion_run( array( 'finalized_snapshot' => true ) );
		$preimage = json_decode( $before, true );
		$candidate = json_decode( $preimage[1][9]['payload'], true );
		$finalized = json_decode( $db->revisions[9]['payload'], true );
		$activity_snapshot = null;
		foreach ( $GLOBALS['promotion_arguments'] as $entry ) {
			if ( 'resync_publication_activity' === ( $entry[0] ?? '' ) && 2 === count( (array) ( $entry[1] ?? array() ) ) ) {
				$activity_snapshot = $entry[1][1] ?? null;
				break;
			}
		}
		$expected_receipt = array(
			'announcements' => array( 'status' => 'queued' ),
			'reminders'     => array( 'status' => 'queued', 'count' => 2 ),
		);
		promotion_expect( true === $result && hash( 'sha256', $db->revisions[9]['payload'] ) === $db->revisions[9]['checksum'], 'finalized integration snapshot persisted with a valid checksum' );
		promotion_expect( 700 === $candidate['syllabus'][0]['calendar_event_id'] && 991 === $finalized['syllabus'][0]['calendar_event_id'], 'finalized fixture changed the Calendar event identity after candidate capture' );
		promotion_expect( is_array( $activity_snapshot ) && $activity_snapshot === $finalized, 'normal post-commit activity received the finalized snapshot rather than the candidate payload' );
		promotion_expect( $expected_receipt === $finalized['publication_options']['notification_receipt'] && $expected_receipt === $activity_snapshot['publication_options']['notification_receipt'], 'normal post-commit activity received the finalized notification receipt' );
		$failures = array(
			'final-start'              => array(
				'start_phase'   => 2,
				'start_options' => array( 'start_result' => false ),
			),
			'final-stale'              => array( 'stale_final' => true ),
			'final-actor'              => array( 'author_final' => true ),
			'final-revoked'            => array( 'deny_final' => true ),
			'final-checksum'           => array( 'checksum_final' => true ),
			'revision-zero'            => array( 'revision_zero' => true ),
			'revision-readback'        => array( 'revision_readback' => true ),
			'pointer-zero'             => array( 'pointer_zero' => true ),
			'pointer-readback'         => array( 'pointer_readback' => true ),
			'mapping-refusal'          => array( 'mapping_refusal' => true ),
			'mapping-diagnostic'       => array( 'mapping_diagnostic' => true ),
			'base-missing'             => array(
				'schema_phase' => 2,
				'omit'         => 'wp_iarf_lms_syllabus',
			),
			'library-nontransactional' => array(
				'library'      => true,
				'schema_phase' => 2,
				'myisam'       => 'wp_free_library_item_versions',
			),
		);
		foreach ( $failures as $name => $fault ) {
			list( $result, $db, $before ) = promotion_run( $fault );
			promotion_expect( is_wp_error( $result ) && ! ( $result->get_error_data()['reconciliation_required'] ?? false ), $name . ': verified abort' );
			promotion_expect( false === $db->transaction_open && wp_json_encode( array( $db->courses, $db->revisions, $db->jobs ) ) === $before, $name . ': aborted business state' );
			$integration = array_search( 'integrations-compensated', $db->events, true );
			$caption     = array_search( 'captions-compensated', $db->events, true );
			promotion_expect( false !== $integration && false !== $caption && $integration < $caption, $name . ': provider compensation order' );
		}
		list( $result, $db ) = promotion_run( array( 'lease_final' => true ) );
		promotion_expect( is_wp_error( $result ) && 'publication_job_lease_lost' === $result->get_error_code() && ! in_array( 'integrations-compensated', $db->events, true ), 'locked exact lease' );
		foreach ( array( 'missing_pin', 'foreign_pin', 'pin_engine' ) as $fault ) {
			list( $result, $db ) = promotion_run(
				array(
					'pin'  => true,
					$fault => true,
				)
			);
			promotion_expect( is_wp_error( $result ) && ( 'pin_engine' === $fault ? 'publication_library_reference_unavailable' : 'publication_library_reference_changed' ) === $result->get_error_code(), $fault . ': reference refusal' );
			$final = array_slice( $db->events, array_search( 'query:START TRANSACTION', $db->events, true ) + 1 );
			$final = array_slice( $final, array_search( 'query:START TRANSACTION', $final, true ) + 1 );
			promotion_expect( ! array_filter( $final, static fn( $event ) => str_starts_with( $event, 'read:' ) && str_contains( $event, 'FOR UPDATE' ) ), $fault . ': course/job/revision locked before pin proof' );
		}
		list( $result, $db ) = promotion_run( array( 'pin' => true ) );
		promotion_expect( true === $result && ! in_array( 'library-promoted', $db->events, true ) && count( array_filter( $db->events, static fn( $event ) => str_contains( $event, 'LOCK IN SHARE MODE' ) ) ) === 2, 'no-stage full snapshot retention' );
	}
	if ( in_array( $slice, array( 'all', 'completion' ), true ) ) {
		foreach ( array( 1, 2 ) as $phase ) {
			foreach ( array(
				'commit_result'     => false,
				'commit_throw'      => true,
				'commit_result_ack' => false,
			) as $name => $value ) {
				$options             = 'commit_result_ack' === $name ? array(
					'commit_result' => false,
					'commit_closes' => true,
				) : array( $name => $value );
				list( $result, $db ) = promotion_run(
					array(
						'commit_phase'   => $phase,
						'commit_options' => $options,
					)
				);
				$code                = 1 === $phase ? 'publication_candidate_preflight_failed' : 'publication_promotion_failed';
				promotion_expect(
					is_wp_error( $result ) && $code === $result->get_error_code() && array(
						'status'                  => 503,
						'retryable'               => false,
						'outcome'                 => 'unknown',
						'reconciliation_required' => true,
					) === $result->get_error_data(),
					$name . ': completion unknown'
				);
				$after = array_slice( $db->events, array_search( 'query:COMMIT AND NO CHAIN NO RELEASE', $db->events, true ) + 1 );
				if ( 2 === $phase ) {
					$after = array_slice( $after, array_search( 'query:COMMIT AND NO CHAIN NO RELEASE', $after, true ) + 1 );
				}
				promotion_expect( array() === $after && array() === $GLOBALS['promotion_events'], $name . ': effects after attempted completion' );
			}
		}
		foreach ( array( 'binding_drift', 'transaction_loss', 'transaction_unknown' ) as $fault ) {
			list( $result, $db ) = promotion_run( array( $fault => true ) );
			promotion_expect( is_wp_error( $result ) && ! in_array( 'integrations-compensated', $db->events, true ) && ! in_array( 'captions-compensated', $db->events, true ), $fault . ': unknown containment' );
			if ( 'binding_drift' === $fault ) {
				promotion_expect( false === $db->transaction_open && 0 === $GLOBALS['wpdb']->starts, 'rollback used replacement global' );
			}
		}
		foreach ( array( array( 'rollback_result' => false ), array( 'rollback_throw' => true ) ) as $options ) {
			list( $result, $db ) = promotion_run(
				array(
					'mapping_refusal'  => true,
					'rollback_options' => $options,
				)
			);
			promotion_expect( is_wp_error( $result ) && ( $result->get_error_data()['reconciliation_required'] ?? false ) && ! in_array( 'integrations-compensated', $db->events, true ), 'unverified rollback containment' );
		}
		foreach ( array(
			array( 'count_error' => true ),
			array( 'count_throw' => true ),
			array( 'count_shape' => '00' ),
		) as $fault ) {
			list( $result, $db ) = promotion_run( $fault );
			promotion_expect( is_wp_error( $result ) && ( $result->get_error_data()['reconciliation_required'] ?? false ) && 1 === $db->starts, 'unchecked footprint downgrade' );
		}
		foreach ( array( 1, 2 ) as $phase ) {
			list( $result, $db ) = promotion_run(
				array(
					'commit_phase'   => $phase,
					'commit_options' => array(
						'commit_result' => false,
						'commit_closes' => true,
					),
					'ambient'        => 17,
				),
				true
			);
			$last_commit         = array_key_last( array_filter( $db->events, static fn( $event ) => 'query:COMMIT AND NO CHAIN NO RELEASE' === $event ) );
			promotion_expect( null === $result && 17 === get_current_user_id() && array() === array_slice( $db->events, $last_commit + 1 ) && array() === $GLOBALS['promotion_events'], 'public worker reconciliation containment/principal restore' );
		}
	}
	if ( in_array( $slice, array( 'all', 'outbox' ), true ) ) {
		foreach ( array( 'outbox_false', 'outbox_readback' ) as $fault ) {
			list( $result, $db, $before ) = promotion_run(
				array(
					'library'  => true,
					'deferred' => true,
					$fault     => true,
				)
			);
			promotion_expect( is_wp_error( $result ) && 'caption_sync_queue_failed' === $result->get_error_code() && wp_json_encode( array( $db->courses, $db->revisions, $db->jobs ) ) === $before, $fault . ': required owned outbox' );
		}
		list( $result, $db ) = promotion_run(
			array(
				'library'  => true,
				'deferred' => true,
			)
		);
		promotion_expect( true === $result && 'caption_sync_deferred' === $db->jobs[90]['job_type'] && 9 === $db->jobs[90]['revision_id'] && in_array( 'scheduled', $GLOBALS['promotion_events'], true ), 'healthy exact deferred outbox' );
	}
}

promotion_matrix( defined( 'IARF_PROMOTION_MATRIX_SLICE' ) ? IARF_PROMOTION_MATRIX_SLICE : 'all' );
echo "LMS publication promotion completion test passed.\n";
