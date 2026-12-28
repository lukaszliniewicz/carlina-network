<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-language-registry.php';
require_once __DIR__ . '/class-resource-upload-operation-store.php';

/**
 * Coordinates creation of a new LMS resource and its first Library upload.
 * Provider tickets remain in this private journal and are returned only to
 * the authorized owner while the operation is uploading.
 */
final class IARF_LMS_Resource_Upload_Service {
	const MAX_FILE_BYTES = 104857600;
	const MAX_DESCRIPTION_BYTES = 65536;
		const MISSING_CANCEL_AFTER_SECONDS = 900;

	private $callbacks;
	private $store;
	/** The last journal read or saved by the operation running under the lock. */
	private $last_journal = null;

	public function __construct( array $callbacks, $store = null ) {
		$this->callbacks = $callbacks;
		$this->store     = null === $store ? new IARF_LMS_Resource_Upload_Operation_Store() : $store;
	}

	/**
	 * Create the new material and allocate its first upload ticket.
	 *
	 * @param int   $course_id Course identity.
	 * @param int   $actor_id  Current actor identity.
	 * @param array $input     Resource and file declarations.
	 * @return array|WP_Error
	 */
	public function prepare( int $course_id, int $actor_id, array $input ) {
		$authorized = $this->authorize( $course_id, $actor_id );
		if ( is_wp_error( $authorized ) ) return $authorized;

		$prepared = $this->validate_prepare_input( $input );
		if ( is_wp_error( $prepared ) ) return $prepared;

		$operation_id = $this->operation_id( $actor_id, $course_id, $prepared['idempotency_key'] );
		return $this->locked( $operation_id, function () use ( $course_id, $actor_id, $prepared, $operation_id ) {
			$journal = $this->store_get( $operation_id );
			if ( is_wp_error( $journal ) ) return $journal;

			$payload_hash = $this->hash_payload( $prepared['payload'] );
			$replay = false;
			if ( null === $journal ) {
				$journal = [
					'schema_version' => 1,
					'operation_id' => $operation_id,
					'actor_id' => $actor_id,
					'course_id' => $course_id,
					'payload_hash' => $payload_hash,
					'payload' => $prepared['payload'],
					'file_declarations' => $prepared['file_declarations'],
					'expected_revision' => $prepared['payload']['expected_revision'],
					'create_child_key' => 'resource-upload:' . $operation_id . ':create',
					'detach_child_key' => 'resource-upload:' . $operation_id . ':detach',
					'phase' => 'intent_saved',
					'resource_id' => 0,
					'resource_revision' => 0,
					'content_revision' => 0,
					'library_version_id' => 0,
					'readiness' => 'pending',
					'created_at' => time(),
				];
				$saved = $this->store_set( $operation_id, $journal );
				if ( is_wp_error( $saved ) ) return $saved;
			} else {
				$replay = true;
				$owner = $this->assert_owner( $journal, $actor_id, $course_id, $operation_id );
				if ( is_wp_error( $owner ) ) return $owner;
				if ( ! hash_equals( (string) ( $journal['payload_hash'] ?? '' ), $payload_hash ) ) {
					return $this->error( 'resource_upload_idempotency_conflict', 409, 'This Idempotency-Key was already used with different resource or file details.' );
				}
			}

			$phase = (string) ( $journal['phase'] ?? '' );
			if ( 'completed' === $phase || 'canceled' === $phase || 'canceling' === $phase || 'finalizing' === $phase || 'reconciliation_required' === $phase ) {
				return $this->operation_response( $journal, true, true );
			}
			if ( 'allocating' === $phase ) {
				$journal['phase']                 = 'reconciliation_required';
				$journal['resume_phase']           = 'allocating';
				$journal['reconciliation_reason'] = 'start_outcome_unknown';
				$saved                            = $this->store_set( $operation_id, $journal );
				if ( is_wp_error( $saved ) ) return $saved;
				return $this->operation_response( $journal, true, true );
			}

			if ( 'intent_saved' === $phase ) {
				$journal['phase'] = 'creating';
				$saved           = $this->store_set( $operation_id, $journal );
				if ( is_wp_error( $saved ) ) return $saved;
				$phase = 'creating';
			}

			if ( 'creating' === $phase ) {
				$fresh = $this->authorize( $course_id, $actor_id );
				if ( is_wp_error( $fresh ) ) return $fresh;
				$created = $this->invoke( 'create', [ $course_id, $this->create_body( $journal ) ] );
				if ( is_wp_error( $created ) ) {
					if ( $this->refused_before_effect( $created ) ) {
						$journal['phase'] = 'intent_saved';
						$saved            = $this->store_set( $operation_id, $journal );
						if ( is_wp_error( $saved ) ) return $saved;
					}
					return $this->callback_error( $created, 'create', 'prepare' );
				}
				$created = $this->validate_create_result( $created );
				if ( is_wp_error( $created ) ) {
					return $this->error( 'resource_upload_create_reconciliation_required', 503, 'The resource creation result needs reconciliation.', [ 'operation_id' => $operation_id, 'phase' => 'creating', 'next_action' => 'prepare' ] );
				}
				$journal['resource_id']       = $created['resource_id'];
				$journal['resource_revision'] = $created['content_revision'];
				$journal['content_revision']  = $created['content_revision'];
				if ( isset( $created['syllabus_revision_before'], $created['syllabus_revision_after'] ) ) {
					$journal['syllabus_revision_before'] = $created['syllabus_revision_before'];
					$journal['syllabus_revision_after']  = $created['syllabus_revision_after'];
				}
				$journal['phase']             = 'resource_saved';
				$saved                        = $this->store_set( $operation_id, $journal );
				if ( is_wp_error( $saved ) ) return $saved;
				$phase = 'resource_saved';
			}

			if ( 'resource_saved' === $phase ) {
				$fresh = $this->authorize( $course_id, $actor_id );
				if ( is_wp_error( $fresh ) ) return $fresh;
				$journal['phase'] = 'allocating';
				$journal['reconciliation_reason'] = 'start_outcome_unknown';
				$saved           = $this->store_set( $operation_id, $journal );
				if ( is_wp_error( $saved ) ) return $saved;
				$started = $this->invoke( 'start', [ $course_id, (int) $journal['resource_id'], $this->start_body( $journal ) ] );
				if ( is_wp_error( $started ) ) {
					if ( $this->refused_before_effect( $started ) ) {
						$journal['phase'] = 'resource_saved';
						unset( $journal['reconciliation_reason'] );
						$saved = $this->store_set( $operation_id, $journal );
						if ( is_wp_error( $saved ) ) return $saved;
						return $this->with_open_operation( $this->callback_error( $started, 'start', 'prepare' ), $journal );
					}
					$journal['phase']                 = 'reconciliation_required';
					$journal['resume_phase']           = 'allocating';
					$journal['reconciliation_reason'] = 'start_outcome_unknown';
					$saved                            = $this->store_set( $operation_id, $journal );
					if ( is_wp_error( $saved ) ) return $saved;
					return $this->error( 'resource_upload_reconciliation_required', 503, 'Upload allocation needs inspection before it can continue.', [ 'operation_id' => $operation_id, 'resource_id' => (int) $journal['resource_id'], 'phase' => 'reconciliation_required', 'next_action' => 'inspect' ] );
				}
				$ticket = $this->validate_start_result( $started, $journal );
				if ( is_wp_error( $ticket ) ) {
					$journal['phase']                 = 'reconciliation_required';
					$journal['resume_phase']           = 'allocating';
					$journal['reconciliation_reason'] = 'start_result_invalid';
					$saved                            = $this->store_set( $operation_id, $journal );
					if ( is_wp_error( $saved ) ) return $saved;
					return $this->error( 'resource_upload_reconciliation_required', 503, 'Upload allocation returned an invalid identity and needs inspection.', [ 'operation_id' => $operation_id, 'resource_id' => (int) $journal['resource_id'], 'phase' => 'reconciliation_required', 'next_action' => 'inspect' ] );
				}
				$journal['ticket']             = $ticket['ticket'];
				$journal['library_version_id'] = $ticket['library_version_id'];
				$journal['media_track']        = $ticket['media_track'];
				$journal['content_revision']   = $ticket['content_revision'];
				$journal['readiness']          = $ticket['readiness'];
				$journal['phase']              = 'uploading';
				unset( $journal['resume_phase'], $journal['reconciliation_reason'] );
				$saved = $this->store_set( $operation_id, $journal );
				if ( is_wp_error( $saved ) ) return $saved;
			}

			return $this->operation_response( $journal, $replay, true );
		} );
	}

	/** Inspect one owner's operation and, when known, its exact Library version. */
	public function inspect( int $course_id, int $actor_id, $operation_id ) {
		$authorized = $this->authorize( $course_id, $actor_id );
		if ( is_wp_error( $authorized ) ) return $authorized;
		$operation_id = $this->validate_operation_id( $operation_id );
		if ( is_wp_error( $operation_id ) ) return $operation_id;

		return $this->locked( $operation_id, function () use ( $course_id, $actor_id, $operation_id ) {
			$journal = $this->store_get( $operation_id );
			if ( is_wp_error( $journal ) ) return $journal;
			if ( null === $journal ) return $this->not_found();
			$owner = $this->assert_owner( $journal, $actor_id, $course_id, $operation_id );
			if ( is_wp_error( $owner ) ) return $owner;

			$phase = (string) ( $journal['phase'] ?? '' );
			if ( 'allocating' === $phase ) {
				$journal['phase'] = 'reconciliation_required';
				$journal['resume_phase'] = 'allocating';
				$journal['reconciliation_reason'] = 'start_outcome_unknown';
				$saved = $this->store_set( $operation_id, $journal );
				if ( is_wp_error( $saved ) ) return $saved;
			} elseif ( 'finalizing' === $phase && empty( $journal['reconciliation_reason'] ) ) {
				$journal['reconciliation_reason'] = 'completion_outcome_unknown';
				$saved = $this->store_set( $operation_id, $journal );
				if ( is_wp_error( $saved ) ) return $saved;
			} elseif ( 'reconciliation_required' === $phase && 'finalizing' === ( $journal['resume_phase'] ?? '' ) && empty( $journal['reconciliation_reason'] ) ) {
				$journal['reconciliation_reason'] = 'completion_outcome_unknown';
				$saved = $this->store_set( $operation_id, $journal );
				if ( is_wp_error( $saved ) ) return $saved;
			}

			$version_id = (int) ( $journal['library_version_id'] ?? 0 );
			if ( $version_id < 1 ) return $this->operation_response( $journal, true, true );

			$fresh = $this->authorize( $course_id, $actor_id );
			if ( is_wp_error( $fresh ) ) return $fresh;
			$observed = $this->invoke( 'inspect', [ $course_id, (int) $journal['resource_id'], $version_id ] );
			if ( is_wp_error( $observed ) ) return $this->callback_error( $observed, 'inspect', 'inspect' );
			$observed = $this->validate_inspection( $observed, $version_id );
			if ( is_wp_error( $observed ) ) return $observed;

			$journal['readiness']          = $observed['readiness'];
			$journal['observed_revision']  = $observed['content_revision'];
			$journal['observed_track_ready'] = $observed['track_ready'];
			$journal['observed_published'] = $observed['published'];
			$journal['observed_exists']    = $observed['exists'];
			$journal = $this->note_version_read( $journal, $observed['exists'], time() );
			$saved                         = $this->store_set( $operation_id, $journal );
			if ( is_wp_error( $saved ) ) return $saved;
			return $this->operation_response( $journal, true, true );
		} );
	}

	/** Complete the exact version allocated by prepare. */
	public function complete( int $course_id, int $actor_id, $operation_id, array $input ) {
		$authorized = $this->authorize( $course_id, $actor_id );
		if ( is_wp_error( $authorized ) ) return $authorized;
		$operation_id = $this->validate_operation_id( $operation_id );
		if ( is_wp_error( $operation_id ) ) return $operation_id;
		$request = $this->validate_action_input( $input, 'complete' );
		if ( is_wp_error( $request ) ) return $request;

		return $this->locked( $operation_id, function () use ( $course_id, $actor_id, $operation_id, $request ) {
			$journal = $this->store_get( $operation_id );
			if ( is_wp_error( $journal ) ) return $journal;
			if ( null === $journal ) return $this->not_found();
			$owner = $this->assert_owner( $journal, $actor_id, $course_id, $operation_id );
			if ( is_wp_error( $owner ) ) return $owner;

			$completion_key_hash = hash( 'sha256', $request['idempotency_key'] );
			$completion_hash     = $this->hash_payload( [ 'expected_revision' => $request['expected_revision'] ] );
			$phase               = (string) ( $journal['phase'] ?? '' );
			if ( 'completed' === $phase ) {
				if ( ! $this->same_action( $journal, 'completion', $completion_key_hash, $completion_hash ) ) {
					return $this->error( 'resource_upload_completion_conflict', 409, 'The completed operation can only be replayed with the original completion key and input.' );
				}
				return $this->completion_response( $journal, true );
			}
			if ( 'canceled' === $phase ) return $this->error( 'resource_upload_canceled', 409, 'A canceled upload cannot be completed.' );

			$initial = 'uploading' === $phase;
			$resume  = 'reconciliation_required' === $phase ? (string) ( $journal['resume_phase'] ?? '' ) : $phase;
			if ( ! $initial && 'finalizing' !== $resume ) {
				return $this->error( 'resource_upload_not_completable', 409, 'The upload operation is not ready for completion.', [ 'phase' => $phase, 'next_action' => $this->next_action( $journal ) ] );
			}

			if ( $initial ) {
				$observed = $this->inspect_version( $journal, $course_id, $actor_id );
				if ( is_wp_error( $observed ) ) return $observed;
				$guard = $this->validate_completion_inspection( $observed, $request['expected_revision'] );
				if ( is_wp_error( $guard ) ) return $guard;
				if ( 'failed' === $observed['readiness'] ) return $this->refuse_failed_version( $journal );
				$journal['phase']                     = 'finalizing';
				$journal['completion_key_hash']       = $completion_key_hash;
				$journal['completion_payload_hash']   = $completion_hash;
				$journal['completion_request_revision'] = $request['expected_revision'];
				$journal['completion_effect_revision']  = $request['expected_revision'];
				$journal['reconciliation_reason'] = 'completion_outcome_unknown';
				$saved                               = $this->store_set( $operation_id, $journal );
				if ( is_wp_error( $saved ) ) return $saved;
			} elseif ( ! $this->same_action( $journal, 'completion', $completion_key_hash, $completion_hash ) ) {
				return $this->error( 'resource_upload_completion_conflict', 409, 'Completion is pending reconciliation; retry with the original completion key and input.' );
			} else {
				$observed = $this->inspect_version( $journal, $course_id, $actor_id );
				if ( is_wp_error( $observed ) ) return $this->reconciliation_error( $journal, 'completion_inspection_failed', $observed );
			}

			$journal = $this->note_version_read( $journal, $observed['exists'], time() );
			if ( ! $observed['exists'] ) {
				$journal['observed_exists'] = false;
				return $this->mark_reconciliation( $journal, 'version_missing', 'The allocated Library version is not visible yet.' );
			}
			if ( $observed['published'] ) return $this->save_completed_receipt( $journal, $observed['content_revision'], ! $initial );

			if ( $initial ) {
				if ( 'ready' === $observed['readiness'] && $observed['track_ready'] ) {
					return $this->save_completed_receipt( $journal, $observed['content_revision'], false );
				}
				return $this->run_completion_effect( $journal, $course_id, $actor_id, $observed, false );
			}

			if ( 'ready' === $observed['readiness'] && $observed['track_ready'] ) {
				return $this->save_completed_receipt( $journal, $observed['content_revision'], true );
			}
			if ( 'failed' === $observed['readiness'] ) return $this->refuse_failed_version( $journal );
			if ( 'processing' === $observed['readiness'] ) {
				return $this->mark_reconciliation( $journal, 'processing_incomplete', 'The exact Library version is still processing; inspect it again before retrying.' );
			}
			$journal['completion_effect_revision'] = $observed['content_revision'];
			$saved = $this->store_set( $operation_id, $journal );
			if ( is_wp_error( $saved ) ) return $saved;
			return $this->run_completion_effect( $journal, $course_id, $actor_id, $observed, true );
		} );
	}

	/** Cancel only a draft relationship whose exact version is not ready/published. */
	public function cancel( int $course_id, int $actor_id, $operation_id, array $input ) {
		$authorized = $this->authorize( $course_id, $actor_id );
		if ( is_wp_error( $authorized ) ) return $authorized;
		$operation_id = $this->validate_operation_id( $operation_id );
		if ( is_wp_error( $operation_id ) ) return $operation_id;
		$request = $this->validate_action_input( $input, 'cancel' );
		if ( is_wp_error( $request ) ) return $request;

		return $this->locked( $operation_id, function () use ( $course_id, $actor_id, $operation_id, $request ) {
			$journal = $this->store_get( $operation_id );
			if ( is_wp_error( $journal ) ) return $journal;
			if ( null === $journal ) return $this->not_found();
			$owner = $this->assert_owner( $journal, $actor_id, $course_id, $operation_id );
			if ( is_wp_error( $owner ) ) return $owner;

			$phase = (string) ( $journal['phase'] ?? '' );
			$retrying_cancel = 'canceling' === $phase;
			$state = 'reconciliation_required' === $phase ? (string) ( $journal['resume_phase'] ?? '' ) : $phase;
			$cancel_key_hash = hash( 'sha256', $request['idempotency_key'] );
			$cancel_payload_hash = $this->hash_payload( [ 'expected_revision' => $request['expected_revision'] ] );
			if ( 'completed' === $phase ) return $this->error( 'resource_upload_already_completed', 409, 'A completed upload cannot be canceled.', [ 'reason' => 'completed' ] );
			if ( 'canceled' === $phase ) {
				if ( ! $this->same_action( $journal, 'cancellation', $cancel_key_hash, $cancel_payload_hash ) ) return $this->error( 'resource_upload_cancellation_conflict', 409, 'The canceled operation can only be replayed with the original cancellation key and input.' );
				return $this->operation_response( $journal, true, false );
			}
			if ( 'creating' === $phase || ( 'reconciliation_required' === $phase && 'creating' === ( $journal['resume_phase'] ?? '' ) ) ) {
				return $this->error( 'resource_upload_create_ambiguous', 409, 'Resource creation needs reconciliation before this operation can be canceled.', [ 'reason' => 'create_outcome_unknown', 'next_action' => 'prepare' ] );
			}
			if ( ! in_array( $state, [ 'intent_saved', 'resource_saved', 'allocating', 'uploading', 'finalizing', 'canceling' ], true ) ) {
				return $this->error( 'resource_upload_not_cancelable', 409, 'This upload operation cannot be canceled in its current phase.', [ 'phase' => $phase ] );
			}

			if ( 'intent_saved' === $phase ) {
				if ( $request['expected_revision'] !== (int) $journal['expected_revision'] ) return $this->revision_conflict( (int) $journal['expected_revision'] );
				$journal['phase'] = 'canceled';
				$journal['content_revision'] = $request['expected_revision'];
				$journal['observed_revision'] = $request['expected_revision'];
				$journal['cancellation_key_hash'] = $cancel_key_hash;
				$journal['cancellation_payload_hash'] = $cancel_payload_hash;
				$journal['cancellation_receipt'] = $this->cancellation_receipt( $journal, $request['expected_revision'] );
				$saved = $this->store_set( $operation_id, $journal );
				if ( is_wp_error( $saved ) ) return $saved;
				return $this->operation_response( $journal, false, false );
			}

			if ( in_array( $state, [ 'uploading', 'finalizing' ], true ) ) {
				$observed = $this->inspect_version( $journal, $course_id, $actor_id );
				if ( is_wp_error( $observed ) ) return $observed;
				$identity = $this->validate_inspection( $observed, (int) $journal['library_version_id'] );
				if ( is_wp_error( $identity ) ) return $identity;
				if ( ! $observed['exists'] ) {
					$journal = $this->note_version_read( $journal, false, time() );
					if ( ! $this->missing_cancel_open( $journal, time() ) ) {
						$saved = $this->store_set( $operation_id, $journal );
						if ( is_wp_error( $saved ) ) return $saved;
						return $this->error( 'resource_upload_version_missing', 409, 'The allocated Library version is not visible yet. Cancellation opens after it has stayed missing for fifteen minutes.', [ 'next_action' => 'inspect', 'cancel_available_at' => $this->missing_cancel_available_at( $journal ) ] );
					}
				}
				if ( $observed['published'] ) return $this->error( 'resource_upload_published', 409, 'A published version cannot be canceled.', [ 'reason' => 'published' ] );
				if ( 'ready' === $observed['readiness'] || $observed['track_ready'] ) return $this->error( 'resource_upload_ready', 409, 'A ready Library version cannot be canceled.', [ 'reason' => 'ready' ] );
				if ( ! in_array( $observed['readiness'], [ 'pending', 'processing', 'failed' ], true ) ) return $this->error( 'resource_upload_not_pending', 409, 'Only a pending upload can be canceled.', [ 'reason' => $observed['readiness'] ] );
				if ( $request['expected_revision'] !== $observed['content_revision'] ) return $this->revision_conflict( $observed['content_revision'] );
			}

			if ( ! $retrying_cancel ) {
				$journal['cancel_restore'] = [ 'phase' => $phase, 'resume_phase' => $journal['resume_phase'] ?? null, 'reconciliation_reason' => $journal['reconciliation_reason'] ?? null ];
			}
			$journal['phase'] = 'canceling';
			$journal['cancellation_key_hash'] = $cancel_key_hash;
			$journal['cancellation_payload_hash'] = $cancel_payload_hash;
			$journal['cancellation_effect_revision'] = $request['expected_revision'];
			$journal['reconciliation_reason'] = 'cancellation_outcome_unknown';
			$saved = $this->store_set( $operation_id, $journal );
			if ( is_wp_error( $saved ) ) return $saved;

			if ( (int) $journal['resource_id'] > 0 ) {
				if ( (int) $journal['library_version_id'] > 0 ) {
					$observed = $this->inspect_version( $journal, $course_id, $actor_id );
					if ( is_wp_error( $observed ) ) return $retrying_cancel ? $this->reconciliation_error( $journal, 'cancel_inspection_failed', $observed ) : $this->restore_before_cancel( $journal, $observed );
					if ( ! $observed['exists'] ) {
						$journal = $this->note_version_read( $journal, false, time() );
						if ( ! $retrying_cancel && ! $this->missing_cancel_open( $journal, time() ) ) return $this->restore_before_cancel( $journal, $this->error( 'resource_upload_version_missing', 409, 'The allocated Library version is not visible yet. Cancellation opens after it has stayed missing for fifteen minutes.', [ 'next_action' => 'inspect', 'cancel_available_at' => $this->missing_cancel_available_at( $journal ) ] ) );
					} else {
						$journal = $this->note_version_read( $journal, true, time() );
						if ( $observed['published'] ) return $this->restore_before_cancel( $journal, $this->error( 'resource_upload_published', 409, 'A published version cannot be canceled.', [ 'reason' => 'published' ] ) );
						if ( 'ready' === $observed['readiness'] || $observed['track_ready'] ) return $this->restore_before_cancel( $journal, $this->error( 'resource_upload_ready', 409, 'A ready Library version cannot be canceled.', [ 'reason' => 'ready' ] ) );
						if ( ! $retrying_cancel && $request['expected_revision'] !== $observed['content_revision'] ) return $this->restore_before_cancel( $journal, $this->revision_conflict( $observed['content_revision'] ) );
					}
				}
				$fresh = $this->authorize( $course_id, $actor_id );
				if ( is_wp_error( $fresh ) ) return $fresh;
				$effect_revision = (int) ( $journal['cancellation_effect_revision'] ?? $request['expected_revision'] );
				$detached = $this->invoke( 'detach', [ $course_id, (int) $journal['resource_id'], [
					'expected_revision' => $effect_revision,
					'idempotency_key' => (string) $journal['detach_child_key'],
					'resource_upload_id' => $operation_id,
				] ] );
				if ( is_wp_error( $detached ) && 'resource_not_found' === $detached->get_error_code() ) {
					// Somebody has already removed the draft resource: nothing is left to detach.
					$detached = [ 'resource_id' => (int) $journal['resource_id'], 'content_revision' => $effect_revision ];
				}
				if ( is_wp_error( $detached ) ) {
					if ( ! $retrying_cancel && $this->refused_before_effect( $detached ) ) return $this->restore_before_cancel( $journal, $this->callback_error( $detached, 'detach', 'cancel' ) );
					return $this->reconciliation_error( $journal, 'detach_outcome_unknown', $detached );
				}
				$detached_resource_id = is_array( $detached ) ? $this->positive_integer( $detached['resource_id'] ?? 0 ) : 0;
				$detached_revision = is_array( $detached ) ? $this->positive_integer( $detached['content_revision'] ?? 0 ) : 0;
				if ( $detached_resource_id !== (int) $journal['resource_id'] || $detached_revision < 1 ) {
					$cause = $this->error( 'resource_upload_detach_result_invalid', 502, 'The draft relationship removal did not confirm its resource identity.' );
					return $this->reconciliation_error( $journal, 'detach_result_invalid', $cause );
				}
				$revision = $detached_revision;
				$tokens   = $this->syllabus_tokens_from( $detached );
				if ( null !== $tokens ) {
					$journal['syllabus_revision_before'] = $tokens[0];
					$journal['syllabus_revision_after']  = $tokens[1];
				}
			} else {
				$revision = $request['expected_revision'];
			}

			$journal['phase'] = 'canceled';
			$journal['content_revision'] = $revision;
			$journal['observed_revision'] = $revision;
			$journal['observed_exists'] = false;
			$journal['cancellation_receipt'] = $this->cancellation_receipt( $journal, $revision );
			unset( $journal['reconciliation_reason'], $journal['cancel_restore'], $journal['missing_first_at'] );
			$saved = $this->store_set( $operation_id, $journal );
			if ( is_wp_error( $saved ) ) return $saved;
			return $this->operation_response( $journal, false, false );
		} );
	}

	private function validate_prepare_input( array $input ) {
		$allowed = [ 'title', 'description', 'syllabus_id', 'file_name', 'file_type', 'file_size', 'expected_sha256', 'language', 'expected_revision', 'idempotency_key' ];
		foreach ( array_keys( $input ) as $key ) if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) return $this->error( 'resource_upload_unknown_field', 400, 'Unknown resource upload field.' );
		foreach ( [ 'title', 'syllabus_id', 'file_name', 'file_type', 'file_size', 'expected_revision', 'idempotency_key' ] as $key ) {
			if ( ! array_key_exists( $key, $input ) ) return $this->error( 'resource_upload_field_required', 400, 'A required resource upload field is missing.', [ 'field' => $key ] );
		}
		if ( ! is_string( $input['title'] ) || 1 !== preg_match( '//u', $input['title'] ) ) return $this->error( 'resource_upload_invalid_title', 400, 'title must be valid UTF-8 text.' );
		$title = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $input['title'] ) : trim( strip_tags( $input['title'] ) );
		if ( '' === trim( $title ) || $this->string_length( $title ) > 500 ) return $this->error( 'resource_upload_invalid_title', 400, 'title must be non-empty and at most 500 characters.' );
		if ( ! is_int( $input['syllabus_id'] ) || $input['syllabus_id'] < 0 ) return $this->error( 'resource_upload_invalid_syllabus_id', 400, 'syllabus_id must be a non-negative integer.' );
		$description = '';
		if ( array_key_exists( 'description', $input ) ) {
			if ( ! is_string( $input['description'] ) || 1 !== preg_match( '//u', $input['description'] ) ) return $this->error( 'resource_upload_invalid_description', 400, 'description must be valid UTF-8 text.' );
			if ( strlen( $input['description'] ) > self::MAX_DESCRIPTION_BYTES ) return $this->error( 'resource_upload_invalid_description', 400, 'description exceeds the 65536-byte limit.' );
			$description = function_exists( 'wp_kses_post' ) ? wp_kses_post( $input['description'] ) : strip_tags( $input['description'] );
			if ( strlen( $description ) > self::MAX_DESCRIPTION_BYTES ) return $this->error( 'resource_upload_invalid_description', 400, 'description exceeds the 65536-byte limit.' );
		}
		if ( ! is_string( $input['file_name'] ) || ! $this->valid_file_name( $input['file_name'] ) ) return $this->error( 'resource_upload_invalid_file_name', 400, 'file_name must be a safe basename.' );
		if ( ! is_string( $input['file_type'] ) || ! $this->valid_file_type( $input['file_name'], $input['file_type'] ) ) return $this->error( 'resource_upload_invalid_file_type', 400, 'file_type must match a PDF or EPUB filename.' );
		if ( ! is_int( $input['file_size'] ) || $input['file_size'] < 1 || $input['file_size'] > self::MAX_FILE_BYTES ) return $this->error( 'resource_upload_invalid_file_size', 400, 'file_size must be a positive integer no greater than 100 MiB.' );
		$sha256 = null;
		if ( array_key_exists( 'expected_sha256', $input ) ) {
			if ( ! is_string( $input['expected_sha256'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/i', $input['expected_sha256'] ) ) return $this->error( 'resource_upload_invalid_sha256', 400, 'expected_sha256 must contain 64 hexadecimal characters.' );
			$sha256 = strtolower( $input['expected_sha256'] );
		}
		$language = 'en';
		if ( array_key_exists( 'language', $input ) ) {
			if ( ! is_string( $input['language'] ) || '' === trim( $input['language'] ) || ! class_exists( 'IARF_LMS_Language_Registry' ) ) return $this->error( 'resource_upload_invalid_language', 400, 'language must be a valid bounded language tag.' );
			$language = IARF_LMS_Language_Registry::normalize_language( $input['language'] );
			if ( ! is_string( $language ) || '' === $language || 'und' === $language || strlen( $language ) > 35 ) return $this->error( 'resource_upload_invalid_language', 400, 'language must be a valid bounded language tag.' );
		}
		if ( ! is_int( $input['expected_revision'] ) || $input['expected_revision'] < 1 ) return $this->error( 'resource_upload_revision_required', 400, 'expected_revision must be a positive integer.' );
		if ( ! is_string( $input['idempotency_key'] ) || ! preg_match( '/\A[A-Za-z0-9_.:-]{16,128}\z/', $input['idempotency_key'] ) ) return $this->error( 'resource_upload_idempotency_key_invalid', 400, 'idempotency_key must be 16 to 128 allowed characters.' );

		$payload = [
			'title' => $title,
			'description' => $description,
			'syllabus_id' => $input['syllabus_id'],
			'file_name' => $input['file_name'],
			'file_type' => $input['file_type'],
			'file_size' => $input['file_size'],
			'expected_sha256' => $sha256,
			'language' => $language,
			'expected_revision' => $input['expected_revision'],
		];
		$file_declarations = [
			'file_name' => $payload['file_name'],
			'file_type' => $payload['file_type'],
			'file_size' => $payload['file_size'],
		];
		if ( null !== $payload['expected_sha256'] ) $file_declarations['expected_sha256'] = $payload['expected_sha256'];
		return [
			'payload' => $payload,
			'file_declarations' => $file_declarations,
			'idempotency_key' => $input['idempotency_key'],
		];
	}

	private function validate_action_input( array $input, $action ) {
		foreach ( array_keys( $input ) as $key ) if ( ! is_string( $key ) || ! in_array( $key, [ 'expected_revision', 'idempotency_key' ], true ) ) return $this->error( 'resource_upload_unknown_field', 400, 'Unknown ' . $action . ' field.' );
		if ( ! array_key_exists( 'expected_revision', $input ) || ! is_int( $input['expected_revision'] ) || $input['expected_revision'] < 1 ) return $this->error( 'resource_upload_revision_required', 400, 'expected_revision must be a positive integer.' );
		if ( ! array_key_exists( 'idempotency_key', $input ) || ! is_string( $input['idempotency_key'] ) || ! preg_match( '/\A[A-Za-z0-9_.:-]{16,128}\z/', $input['idempotency_key'] ) ) return $this->error( 'resource_upload_idempotency_key_invalid', 400, 'idempotency_key must be 16 to 128 allowed characters.' );
		return [ 'expected_revision' => $input['expected_revision'], 'idempotency_key' => $input['idempotency_key'] ];
	}

	private function validate_create_result( $result ) {
		if ( ! is_array( $result ) || ! is_array( $result['resource'] ?? null ) ) return $this->error( 'resource_upload_create_result_invalid', 502, 'Resource creation returned an invalid identity.' );
		$resource_id = $this->positive_integer( $result['resource']['id'] ?? 0 );
		$revision    = $this->positive_integer( $result['content_revision'] ?? 0 );
		if ( $resource_id < 1 || $revision < 1 ) return $this->error( 'resource_upload_create_result_invalid', 502, 'Resource creation returned an invalid identity.' );
		$validated = [ 'resource_id' => $resource_id, 'content_revision' => $revision ];
		$tokens = $this->syllabus_tokens_from( $result );
		if ( null !== $tokens ) {
			$validated['syllabus_revision_before'] = $tokens[0];
			$validated['syllabus_revision_after']  = $tokens[1];
		}
		return $validated;
	}

	/**
	 * The syllabus token pair of a resource write result, when the writer
	 * returned both halves as 64-character hex tokens.
	 *
	 * @param mixed $result Write result.
	 * @return array{0:string,1:string}|null
	 */
	private function syllabus_tokens_from( $result ) {
		if ( ! is_array( $result ) ) return null;
		$before = $result['syllabus_revision_before'] ?? null;
		$after  = $result['syllabus_revision_after'] ?? null;
		if ( ! is_string( $before ) || ! is_string( $after ) ) return null;
		if ( 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $before ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $after ) ) return null;
		return [ $before, $after ];
	}

	/**
	 * Add the journal's syllabus token pair to a response when it has one.
	 *
	 * @param array $journal  Operation journal.
	 * @param array $response Response being built.
	 * @return array
	 */
	private function with_syllabus_tokens( array $journal, array $response ) {
		$tokens = $this->syllabus_tokens_from( $journal );
		if ( null !== $tokens ) {
			$response['syllabus_revision_before'] = $tokens[0];
			$response['syllabus_revision_after']  = $tokens[1];
		}
		return $response;
	}

	private function validate_start_result( $result, array $journal ) {
		if ( ! is_array( $result ) ) return $this->error( 'resource_upload_start_result_invalid', 502, 'Upload allocation returned an invalid ticket.' );
		$version_id = $this->positive_integer( $result['library_version_id'] ?? 0 );
		$revision   = $this->positive_integer( $result['content_revision'] ?? 0 );
		$url        = $result['upload_url'] ?? null;
		$track      = $result['media_track'] ?? null;
		if ( $version_id < 1 || $revision < 1 || ! $this->valid_https_url( $url ) || ! is_array( $track ) ) return $this->error( 'resource_upload_start_result_invalid', 502, 'Upload allocation returned an invalid ticket.' );
		if ( $this->positive_integer( $track['id'] ?? 0 ) < 1
			|| 'attachment' !== (string) ( $track['entity_type'] ?? '' )
			|| $this->positive_integer( $track['entity_id'] ?? 0 ) !== (int) $journal['resource_id']
			|| 'main' !== (string) ( $track['role'] ?? '' )
			|| (string) ( $track['language_code'] ?? $track['language'] ?? '' ) !== (string) $journal['payload']['language']
			|| 'original' !== (string) ( $track['timeline_group'] ?? '' ) ) {
			return $this->error( 'resource_upload_start_identity_mismatch', 409, 'Upload allocation returned a different typed media track.' );
		}
		$matching_sources = [];
		foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
			$source = (array) $source;
			if ( $this->positive_integer( $source['library_version_id'] ?? 0 ) === $version_id ) $matching_sources[] = $source;
		}
		if ( 1 !== count( $matching_sources ) || $this->positive_integer( $matching_sources[0]['id'] ?? 0 ) < 1 ) return $this->error( 'resource_upload_start_source_mismatch', 409, 'Upload allocation did not return one exact media source identity.' );
		$readiness = (string) ( $matching_sources[0]['readiness_status'] ?? 'processing' );
		if ( ! in_array( $readiness, [ 'pending', 'ready', 'processing', 'failed' ], true ) ) return $this->error( 'resource_upload_start_result_invalid', 502, 'Upload allocation returned an invalid readiness state.' );
		if ( isset( $result['staged_file_id'] ) && $this->positive_integer( $result['staged_file_id'] ) !== $version_id ) return $this->error( 'resource_upload_start_version_mismatch', 409, 'Upload allocation returned a different staged version.' );
		if ( isset( $result['gdrive_id'] ) && ( ! is_string( $result['gdrive_id'] ) || '' === trim( $result['gdrive_id'] ) || strlen( $result['gdrive_id'] ) > 255 ) ) return $this->error( 'resource_upload_start_result_invalid', 502, 'Upload allocation returned an invalid provider ticket.' );
		$ticket_keys = [ 'upload_url', 'upload_headers', 'upload_method', 'maximum_chunk_bytes', 'expires_at', 'gdrive_id', 'staged_file_id', 'library_version_id', 'media_track', 'library_version', 'content_revision', 'expected_sha256', 'original_sha256', 'canonical_sha256', 'previews', 'thumbnail_path', 'thumbnail_url', 'idempotent_replay' ];
		$ticket      = [];
		foreach ( $ticket_keys as $key ) if ( array_key_exists( $key, $result ) ) $ticket[ $key ] = $result[ $key ];
		$ticket['upload_url']          = (string) $url;
		$ticket['library_version_id'] = $version_id;
		$ticket['media_track']        = $track;
		$ticket['content_revision']   = $revision;
		return [
			'ticket' => $ticket,
			'library_version_id' => $version_id,
			'media_track' => $track,
			'content_revision' => $revision,
			'readiness' => $readiness,
		];
	}

	private function validate_inspection( $result, $version_id ) {
		if ( ! is_array( $result ) || ! array_key_exists( 'exists', $result ) || ! is_bool( $result['exists'] ) ) return $this->error( 'resource_upload_inspection_invalid', 502, 'Upload inspection returned an invalid result.' );
		if ( ! $result['exists'] ) {
			return [ 'exists' => false, 'library_version_id' => 0, 'readiness' => 'pending', 'track_ready' => false, 'content_revision' => $this->positive_integer( $result['content_revision'] ?? 0 ), 'published' => false ];
		}
		$observed_id = $this->positive_integer( $result['library_version_id'] ?? 0 );
		if ( $observed_id < 1 || $observed_id !== (int) $version_id ) return $this->error( 'resource_upload_version_identity_changed', 409, 'Inspection returned a different Library version.', [ 'expected_library_version_id' => (int) $version_id ] );
		$readiness = $result['readiness'] ?? null;
		if ( ! is_string( $readiness ) || ! in_array( $readiness, [ 'pending', 'ready', 'processing', 'failed' ], true ) || ! array_key_exists( 'track_ready', $result ) || ! is_bool( $result['track_ready'] ) ) return $this->error( 'resource_upload_inspection_invalid', 502, 'Upload inspection returned an invalid readiness result.' );
		$revision = $this->positive_integer( $result['content_revision'] ?? 0 );
		if ( $revision < 1 ) return $this->error( 'resource_upload_inspection_invalid', 502, 'Upload inspection returned an invalid course revision.' );
		if ( array_key_exists( 'published', $result ) && ! is_bool( $result['published'] ) ) return $this->error( 'resource_upload_inspection_invalid', 502, 'Upload inspection returned an invalid publication state.' );
		return [
			'exists' => true,
			'library_version_id' => $observed_id,
			'readiness' => $readiness,
			'track_ready' => $result['track_ready'],
			'content_revision' => $revision,
			'published' => (bool) ( $result['published'] ?? false ),
		];
	}

	private function validate_completion_inspection( array $observed, $expected_revision ) {
		if ( ! $observed['exists'] ) return $this->error( 'resource_upload_version_missing', 409, 'The allocated Library version is not available for completion.', [ 'next_action' => 'inspect' ] );
		if ( (int) $expected_revision !== (int) $observed['content_revision'] ) return $this->revision_conflict( $observed['content_revision'] );
		return true;
	}

	private function inspect_version( array $journal, $course_id, $actor_id ) {
		$fresh = $this->authorize( $course_id, $actor_id );
		if ( is_wp_error( $fresh ) ) return $fresh;
		$observed = $this->invoke( 'inspect', [ $course_id, (int) $journal['resource_id'], (int) $journal['library_version_id'] ] );
		if ( is_wp_error( $observed ) ) return $observed;
		return $this->validate_inspection( $observed, (int) $journal['library_version_id'] );
	}

	private function run_completion_effect( array $journal, $course_id, $actor_id, array $preflight, $retry ) {
		$fresh = $this->authorize( $course_id, $actor_id );
		if ( is_wp_error( $fresh ) ) return $fresh;
		$body = $this->complete_body( $journal, (int) $journal['completion_effect_revision'] );
		$result = $this->invoke( 'complete', [ $course_id, (int) $journal['resource_id'], $body ] );
		if ( is_wp_error( $result ) ) return $this->reconciliation_error( $journal, 'completion_outcome_unknown', $result );
		if ( ! is_array( $result ) || $this->positive_integer( $result['library_version_id'] ?? 0 ) !== (int) $journal['library_version_id'] ) {
			return $this->mark_reconciliation( $journal, 'completion_version_mismatch', 'The completion result did not confirm the allocated Library version.' );
		}
		$fresh = $this->authorize( $course_id, $actor_id );
		if ( is_wp_error( $fresh ) ) return $this->reconciliation_error( $journal, 'post_completion_authorization_changed', $fresh );
		$observed = $this->invoke( 'inspect', [ $course_id, (int) $journal['resource_id'], (int) $journal['library_version_id'] ] );
		if ( is_wp_error( $observed ) ) return $this->reconciliation_error( $journal, 'post_completion_inspection_failed', $observed );
		$observed = $this->validate_inspection( $observed, (int) $journal['library_version_id'] );
		if ( is_wp_error( $observed ) ) return $observed;
		$journal = $this->note_version_read( $journal, $observed['exists'], time() );
		if ( ! $observed['exists'] ) return $this->mark_reconciliation( $journal, 'version_missing', 'The completed Library version is not visible yet.' );
		if ( $observed['published'] ) return $this->save_completed_receipt( $journal, $observed['content_revision'], $retry );
		if ( 'ready' === $observed['readiness'] && $observed['track_ready'] ) return $this->save_completed_receipt( $journal, $observed['content_revision'], $retry );
		$journal['readiness'] = $observed['readiness'];
		$journal['observed_revision'] = $observed['content_revision'];
		$journal['observed_track_ready'] = $observed['track_ready'];
		$saved = $this->store_set( (string) $journal['operation_id'], $journal );
		if ( is_wp_error( $saved ) ) return $saved;
		return $this->error( 'resource_upload_reconciliation_required', 409, 'The exact Library version is not ready on its course track yet.', [ 'operation_id' => (string) $journal['operation_id'], 'phase' => 'finalizing', 'readiness' => $observed['readiness'], 'track_ready' => $observed['track_ready'], 'next_action' => 'inspect' ] );
	}

	private function save_completed_receipt( array $journal, $revision, $replay ) {
		$receipt = [
			'operation_id' => (string) $journal['operation_id'],
			'resource_id' => (int) $journal['resource_id'],
			'library_version_id' => (int) $journal['library_version_id'],
			'content_revision' => (int) $revision,
			'readiness' => 'ready',
			'track_ready' => true,
		];
		$journal['phase'] = 'completed';
		$journal['content_revision'] = (int) $revision;
		$journal['readiness'] = 'ready';
		$journal['completion_receipt'] = $receipt;
		unset( $journal['resume_phase'], $journal['reconciliation_reason'] );
		$saved = $this->store_set( (string) $journal['operation_id'], $journal );
		if ( is_wp_error( $saved ) ) return $saved;
		return $this->completion_response( $journal, $replay );
	}

	private function completion_response( array $journal, $replay ) {
		return $this->with_syllabus_tokens( $journal, [
			'operation_id' => (string) $journal['operation_id'],
			'phase' => 'completed',
			'resource_id' => (int) $journal['resource_id'],
			'library_version_id' => (int) $journal['library_version_id'],
			'content_revision' => (int) ( $journal['content_revision'] ?? 0 ),
			'readiness' => 'ready',
			'track_ready' => true,
			'receipt' => (array) ( $journal['completion_receipt'] ?? [] ),
			'idempotency_replay' => (bool) $replay,
		] + $this->exits( $journal ) );
	}

	private function cancellation_receipt( array $journal, $revision ) {
		return [
			'operation_id' => (string) $journal['operation_id'],
			'resource_id' => (int) ( $journal['resource_id'] ?? 0 ),
			'content_revision' => (int) $revision,
			'phase' => 'canceled',
			'provider_bytes_preserved' => true,
		];
	}

	private function create_body( array $journal ) {
		return [
			'title' => (string) $journal['payload']['title'],
			'description' => (string) $journal['payload']['description'],
			'syllabus_id' => (int) $journal['payload']['syllabus_id'],
			'library_sync_mode' => 'owned',
			'expected_revision' => (int) $journal['expected_revision'],
			'idempotency_key' => (string) $journal['create_child_key'],
		];
	}

	private function start_body( array $journal ) {
		$body = [
			'entity_type' => 'attachment',
			'entity_id' => (int) $journal['resource_id'],
			'role' => 'main',
			'timeline_group' => 'original',
			'language' => (string) $journal['payload']['language'],
			'file_name' => (string) $journal['file_declarations']['file_name'],
			'file_type' => (string) $journal['file_declarations']['file_type'],
			'file_size' => (int) $journal['file_declarations']['file_size'],
			'expected_revision' => (int) $journal['resource_revision'],
			'resource_upload_id' => (string) $journal['operation_id'],
		];
		if ( isset( $journal['file_declarations']['expected_sha256'] ) ) $body['expected_sha256'] = (string) $journal['file_declarations']['expected_sha256'];
		return $body;
	}

	private function complete_body( array $journal, $revision ) {
		$ticket = (array) ( $journal['ticket'] ?? [] );
		$body = $ticket + (array) $journal['file_declarations'];
		$body['entity_type'] = 'attachment';
		$body['entity_id'] = (int) $journal['resource_id'];
		$body['role'] = 'main';
		$body['timeline_group'] = 'original';
		$body['language'] = (string) $journal['payload']['language'];
		$body['resource_upload_id'] = (string) $journal['operation_id'];
		$body['expected_revision'] = (int) $revision;
		$body['library_version_id'] = (int) $journal['library_version_id'];
		if ( isset( $ticket['staged_file_id'] ) ) $body['staged_file_id'] = (int) $ticket['staged_file_id'];
		return $body;
	}

	private function operation_response( array $journal, $replay, $include_ticket ) {
		$phase = (string) ( $journal['phase'] ?? 'reconciliation_required' );
		$revision = (int) ( $journal['observed_revision'] ?? $journal['content_revision'] ?? 0 );
		$response = [
			'operation_id' => (string) ( $journal['operation_id'] ?? '' ),
			'phase' => $phase,
			'resource_id' => (int) ( $journal['resource_id'] ?? 0 ),
			'library_version_id' => (int) ( $journal['library_version_id'] ?? 0 ),
			'content_revision' => $revision,
			'readiness' => (string) ( $journal['readiness'] ?? 'pending' ),
			'next_action' => $this->next_action( $journal ),
			'idempotency_replay' => (bool) $replay,
		];
		if ( isset( $journal['reconciliation_reason'] ) ) $response['reconciliation_reason'] = (string) $journal['reconciliation_reason'];
		foreach ( [ 'file_name', 'file_type', 'file_size' ] as $field ) $response[ $field ] = $journal['file_declarations'][ $field ];
		$response['language'] = (string) $journal['payload']['language'];
		if ( isset( $journal['file_declarations']['expected_sha256'] ) ) $response['expected_sha256'] = (string) $journal['file_declarations']['expected_sha256'];
		$response['resource'] = [
			'id' => (int) ( $journal['resource_id'] ?? 0 ),
			'title' => (string) $journal['payload']['title'],
			'description' => (string) $journal['payload']['description'],
			'syllabus_id' => (int) $journal['payload']['syllabus_id'],
			'library_item_id' => 0,
			'library_sync_mode' => 'owned',
			'document_options' => [],
		];
		if ( $include_ticket && 'uploading' === $phase && isset( $journal['ticket']['upload_url'] ) ) {
			$response['upload_url'] = (string) $journal['ticket']['upload_url'];
			foreach ( array( 'upload_headers', 'upload_method', 'maximum_chunk_bytes', 'expires_at' ) as $field ) {
				if ( array_key_exists( $field, $journal['ticket'] ) ) {
					$response[ $field ] = $journal['ticket'][ $field ];
				}
			}
		}
		if ( 'completed' === $phase && isset( $journal['completion_receipt'] ) ) {
			$response['receipt'] = $journal['completion_receipt'];
		}
		if ( 'canceled' === $phase && isset( $journal['cancellation_receipt'] ) ) {
			$response['receipt'] = $journal['cancellation_receipt'];
		}
		return $this->with_syllabus_tokens( $journal, $response + $this->exits( $journal ) );
	}

	private function next_action( array $journal ) {
		$phase = (string) ( $journal['phase'] ?? '' );
		if ( 'intent_saved' === $phase || 'creating' === $phase || 'resource_saved' === $phase ) return 'prepare';
		if ( 'allocating' === $phase ) return 'inspect';
		if ( 'uploading' === $phase ) return 'complete';
		if ( 'finalizing' === $phase || 'reconciliation_required' === $phase ) return 'inspect';
		if ( 'canceling' === $phase ) return 'cancel';
		return 'none';
	}

	/**
	 * What a person may do from the stored state: repeat the next action, or cancel.
	 *
	 * @param array $journal Operation journal.
	 * @return array{can_retry:bool,can_cancel:bool}
	 */
	private function exits( array $journal ) {
		$phase        = (string) ( $journal['phase'] ?? '' );
		$state        = 'reconciliation_required' === $phase ? (string) ( $journal['resume_phase'] ?? '' ) : $phase;
		$readiness    = (string) ( $journal['readiness'] ?? 'pending' );
		$version_open = in_array( $readiness, [ 'pending', 'processing', 'failed' ], true ) && false !== ( $journal['observed_exists'] ?? true );
		switch ( $state ) {
			case 'intent_saved':
			case 'resource_saved':
				return [ 'can_retry' => true, 'can_cancel' => true ];
			case 'creating':
				return [ 'can_retry' => true, 'can_cancel' => false ];
			case 'allocating':
				return [ 'can_retry' => false, 'can_cancel' => true ];
			case 'canceling':
				return [ 'can_retry' => true, 'can_cancel' => true ];
			case 'uploading':
			case 'finalizing':
				return [ 'can_retry' => 'failed' !== $readiness, 'can_cancel' => $version_open || $this->missing_cancel_open( $journal, time() ) ];
			default:
				return [ 'can_retry' => false, 'can_cancel' => false ];
		}
	}

	/** A version that failed processing cannot be completed; the answer offers cancel only. */
	private function refuse_failed_version( array $journal ) {
		$journal['readiness']             = 'failed';
		$journal['reconciliation_reason'] = 'processing_failed';
		$saved                            = $this->store_set( (string) $journal['operation_id'], $journal );
		if ( is_wp_error( $saved ) ) return $saved;
		return $this->error( 'resource_upload_processing_failed', 409, 'The exact Library version failed processing; cancel this upload to replace the file.', [ 'reason' => 'processing_failed', 'next_action' => 'cancel' ] );
	}

	/** Attach the stored state's exits to a refusal, keeping the detail the refusal already carries. */
	private function with_exits( WP_Error $error, array $journal ) {
		$data = $error->get_error_data();
		return new WP_Error( $error->get_error_code(), $error->get_error_message(), ( is_array( $data ) ? $data : [] ) + [ 'phase' => (string) ( $journal['phase'] ?? '' ) ] + $this->exits( $journal ) );
	}

	private function same_action( array $journal, $kind, $key_hash, $payload_hash ) {
		return isset( $journal[ $kind . '_key_hash' ], $journal[ $kind . '_payload_hash'] )
			&& hash_equals( (string) $journal[ $kind . '_key_hash' ], (string) $key_hash )
			&& hash_equals( (string) $journal[ $kind . '_payload_hash' ], (string) $payload_hash );
	}

	/**
	 * Record one look at the allocated version. Cancellation opens only when a
	 * look still finds the version missing at least fifteen minutes after the
	 * first missing look. A look that finds the version keeps no such record.
	 */
	private function note_version_read( array $journal, $exists, $now ) {
		if ( $exists ) {
			unset( $journal['missing_first_at'] );
			return $journal;
		}
		$journal['missing_first_at'] = (int) ( $journal['missing_first_at'] ?? $now );
		return $journal;
	}

	/** Whether the version has stayed missing for the cancellation window since its first missing look. */
	private function missing_cancel_open( array $journal, $now ) {
		return isset( $journal['missing_first_at'] ) && $now - (int) $journal['missing_first_at'] >= self::MISSING_CANCEL_AFTER_SECONDS;
	}

	private function missing_cancel_available_at( array $journal ) {
		return gmdate( 'c', (int) ( $journal['missing_first_at'] ?? time() ) + self::MISSING_CANCEL_AFTER_SECONDS );
	}

	private function mark_reconciliation( array $journal, $reason, $message ) {
		$journal['phase'] = 'reconciliation_required';
		$journal['resume_phase'] = 'finalizing';
		$journal['reconciliation_reason'] = (string) $reason;
		$saved = $this->store_set( (string) $journal['operation_id'], $journal );
		if ( is_wp_error( $saved ) ) return $saved;
		return $this->error( 'resource_upload_reconciliation_required', 409, $message, [ 'operation_id' => (string) $journal['operation_id'], 'phase' => 'reconciliation_required', 'reason' => (string) $reason, 'next_action' => 'inspect' ] );
	}

	private function reconciliation_error( array $journal, $reason, $cause ) {
		$journal['reconciliation_reason'] = (string) $reason;
		$saved = $this->store_set( (string) $journal['operation_id'], $journal );
		if ( is_wp_error( $saved ) ) return $saved;
		$message = 'The upload operation needs inspection before it can continue.';
		$code = 'resource_upload_reconciliation_required';
		$data = [ 'operation_id' => (string) $journal['operation_id'], 'phase' => (string) $journal['phase'], 'reason' => (string) $reason, 'next_action' => 'inspect' ];
		if ( is_wp_error( $cause ) ) {
			$cause_data = $cause->get_error_data();
			if ( is_array( $cause_data ) && isset( $cause_data['status'] ) && in_array( (int) $cause_data['status'], [ 400, 401, 403, 404, 409, 422, 429, 500, 502, 503 ], true ) ) $data['status'] = (int) $cause_data['status'];
		}
		return $this->error( $code, (int) ( $data['status'] ?? 503 ), $message, $data );
	}

	private function callback_error( $cause, $callback, $next_action ) {
		$status = 502;
		if ( is_wp_error( $cause ) ) {
			$data = $cause->get_error_data();
			if ( 'course_revision_conflict' === $cause->get_error_code() && is_array( $data ) && (int) ( $data['content_revision'] ?? 0 ) > 0 ) {
				return $this->revision_conflict( (int) $data['content_revision'] );
			}
			if ( is_array( $data ) && isset( $data['status'] ) && (int) $data['status'] >= 400 && (int) $data['status'] <= 599 ) $status = (int) $data['status'];
		}
		return $this->error( 'resource_upload_' . $callback . '_failed', $status, 'The ' . $callback . ' operation did not complete.', [ 'next_action' => $next_action ] );
	}

	/**
	 * A refusal that leaves a draft resource behind names its operation, so that the
	 * person can try again with it or cancel it, and the next file starts no second one.
	 */
	private function with_open_operation( WP_Error $refusal, array $journal ) {
		$data = $refusal->get_error_data();
		return new WP_Error( $refusal->get_error_code(), $refusal->get_error_message(), array_merge( is_array( $data ) ? $data : [], [
			'operation_id' => (string) $journal['operation_id'],
			'resource_id'  => (int) $journal['resource_id'],
			'phase'        => 'resource_saved',
			'can_retry'    => true,
			'can_cancel'   => true,
		] ) );
	}

	/**
	 * Return a canceling operation to the phase it was in before the cancel, after a
	 * refusal that proves the draft relationship was not removed.
	 */
	private function restore_before_cancel( array $journal, $refusal ) {
		$before = is_array( $journal['cancel_restore'] ?? null ) ? $journal['cancel_restore'] : [ 'phase' => (int) ( $journal['library_version_id'] ?? 0 ) > 0 ? 'uploading' : 'resource_saved' ];
		$journal['phase'] = (string) $before['phase'];
		foreach ( [ 'resume_phase', 'reconciliation_reason' ] as $field ) {
			if ( isset( $before[ $field ] ) ) {
				$journal[ $field ] = (string) $before[ $field ];
			} else {
				unset( $journal[ $field ] );
			}
		}
		unset( $journal['cancel_restore'], $journal['cancellation_key_hash'], $journal['cancellation_payload_hash'], $journal['cancellation_effect_revision'] );
		$saved = $this->store_set( (string) $journal['operation_id'], $journal );
		if ( is_wp_error( $saved ) ) return $saved;
		return $refusal;
	}

	/**
	 * Whether a callback refused before it could allocate anything: a client error,
	 * a missing configuration, or a call that never reached the callback.
	 */
	private function refused_before_effect( WP_Error $cause ) {
		$data   = $cause->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
		if ( $status >= 400 && $status < 500 ) return true;
		$code = $cause->get_error_code();
		return 'resource_upload_callback_unavailable' === $code || 1 === preg_match( '/(?:^|_)(?:not_configured|unconfigured)$/', $code );
	}

	private function revision_conflict( $current_revision ) {
		return $this->error( 'course_revision_conflict', 409, 'The course changed. Reload and retry with its current revision.', [ 'current_revision' => (int) $current_revision ] );
	}

	private function validate_operation_id( $operation_id ) {
		if ( ! is_string( $operation_id ) || ! preg_match( '/\A[a-f0-9]{64}\z/i', $operation_id ) ) return $this->error( 'resource_upload_operation_id_invalid', 400, 'operation_id must be a SHA-256 identifier.' );
		return strtolower( $operation_id );
	}

	private function assert_owner( array $journal, $actor_id, $course_id, $operation_id ) {
		if ( ! isset( $journal['operation_id'], $journal['actor_id'], $journal['course_id'] )
			|| ! hash_equals( (string) $journal['operation_id'], (string) $operation_id )
			|| (int) $journal['actor_id'] !== (int) $actor_id
			|| (int) $journal['course_id'] !== (int) $course_id ) return $this->not_found();
		return true;
	}

	private function not_found() {
		return $this->error( 'resource_upload_not_found', 404, 'Upload operation not found.' );
	}

	private function authorize( $course_id, $actor_id ) {
		if ( $course_id < 1 || $actor_id < 1 ) return $this->error( 'forbidden', 403, 'Access denied.' );
		if ( ! is_callable( $this->callbacks['authorize'] ?? null ) ) return $this->error( 'resource_upload_authorization_unavailable', 503, 'Upload authorization is unavailable.' );
		$result = $this->invoke( 'authorize', [ (int) $course_id, (int) $actor_id ] );
		if ( is_wp_error( $result ) ) return $result;
		if ( true !== $result ) return $this->error( 'forbidden', 403, 'Access denied.' );
		return true;
	}

	private function invoke( $name, array $arguments ) {
		if ( ! is_callable( $this->callbacks[ $name ] ?? null ) ) return $this->error( 'resource_upload_callback_unavailable', 503, 'An upload operation is unavailable.' );
		try {
			$result = call_user_func_array( $this->callbacks[ $name ], $arguments );
		} catch ( Throwable $error ) {
			return new WP_Error( 'resource_upload_callback_threw', 'An upload operation did not return a result.', [ 'status' => 503 ] );
		}
		return $result;
	}

	/**
	 * Attach the stored journal exits to a refusal the callback returned under the lock.
	 *
	 * @param mixed $result Callback result.
	 * @return mixed
	 */
	private function attach_journal_exits( $result ) {
		if ( ! is_wp_error( $result ) || ! is_array( $this->last_journal ) ) return $result;
		return $this->with_exits( $result, $this->last_journal );
	}

	private function locked( $operation_id, callable $callback ) {
		$acquired = $this->store_acquire( $operation_id );
		if ( is_wp_error( $acquired ) ) return $acquired;
		if ( true !== $acquired ) return $this->error( 'resource_upload_busy', 503, 'This upload operation is in progress or needs reconciliation.', [ 'operation_id' => (string) $operation_id, 'next_action' => 'inspect' ] );
		$result = null;
		$this->last_journal = null;
		try {
			$result = $this->attach_journal_exits( $callback() );
		} catch ( Throwable $error ) {
			$result = $this->error( 'resource_upload_internal_error', 500, 'The upload operation could not be completed safely.' );
		} finally {
			$released = $this->store_release( $operation_id );
		}
		if ( is_wp_error( $released ) ) return $released;
		return $result;
	}

	private function store_get( $operation_id ) {
		try {
			if ( ! is_object( $this->store ) || ! method_exists( $this->store, 'get' ) ) return $this->store_error();
			$value = $this->store->get( (string) $operation_id );
		} catch ( Throwable $error ) {
			return $this->store_error();
		}
		if ( is_wp_error( $value ) ) return $value;
		if ( null === $value || false === $value ) return null;
		if ( ! is_array( $value ) ) return $this->error( 'resource_upload_journal_corrupt', 503, 'The private upload journal is invalid.' );
		$this->last_journal = $value;
		return $value;
	}

	private function store_set( $operation_id, array $value ) {
		try {
			if ( ! is_object( $this->store ) || ! method_exists( $this->store, 'set' ) ) return $this->store_error();
			$saved = $this->store->set( (string) $operation_id, $value );
			if ( is_wp_error( $saved ) ) return $saved;
			if ( true !== $saved ) return $this->store_error();
			$this->last_journal = $value;
			return true;
		} catch ( Throwable $error ) {
			return $this->store_error();
		}
	}

	private function store_acquire( $operation_id ) {
		try {
			if ( ! is_object( $this->store ) || ! method_exists( $this->store, 'acquire' ) ) return $this->store_error();
			$acquired = $this->store->acquire( (string) $operation_id );
			return is_wp_error( $acquired ) ? $acquired : ( true === $acquired );
		} catch ( Throwable $error ) {
			return $this->store_error();
		}
	}

	private function store_release( $operation_id ) {
		try {
			if ( ! is_object( $this->store ) || ! method_exists( $this->store, 'release' ) ) return $this->store_error();
			$released = $this->store->release( (string) $operation_id );
			if ( is_wp_error( $released ) ) return $released;
			return true === $released ? true : $this->store_error();
		} catch ( Throwable $error ) {
			return $this->store_error();
		}
	}

	private function operation_id( $actor_id, $course_id, $key ) { return hash( 'sha256', (int) $actor_id . '|' . (int) $course_id . '|' . (string) $key ); }
	private function hash_payload( array $payload ) { return hash( 'sha256', (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); }

	private function valid_file_name( $name ) {
		if ( '' === $name || strlen( $name ) > 255 || false !== strpos( $name, '/' ) || false !== strpos( $name, '\\' ) || false !== strpos( $name, '..' ) || 1 === preg_match( '/[\p{Cc}]/u', $name ) ) return false;
		return basename( $name ) === $name && 1 === preg_match( '//u', $name );
	}

	private function valid_file_type( $file_name, $file_type ) {
		$extension = strtolower( (string) pathinfo( $file_name, PATHINFO_EXTENSION ) );
		return ( 'pdf' === $extension && 'application/pdf' === $file_type )
			|| ( 'epub' === $extension && 'application/epub+zip' === $file_type );
	}

	private function valid_https_url( $url ) {
		if ( ! is_string( $url ) || '' === $url || ! filter_var( $url, FILTER_VALIDATE_URL ) ) return false;
		$parts = parse_url( $url );
		return is_array( $parts ) && 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) && '' !== (string) ( $parts['host'] ?? '' ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] );
	}

	private function positive_integer( $value ) {
		if ( is_int( $value ) ) return $value > 0 ? $value : 0;
		if ( is_string( $value ) && preg_match( '/\A[1-9][0-9]*\z/', $value ) && (string) (int) $value === $value ) return (int) $value;
		return 0;
	}

	private function string_length( $value ) {
		if ( function_exists( 'mb_strlen' ) ) return mb_strlen( (string) $value, 'UTF-8' );
		$count = preg_match_all( '/./us', (string) $value );
		return false === $count ? strlen( (string) $value ) : $count;
	}

	private function store_error() {
		return $this->error( 'resource_upload_journal_unavailable', 503, 'The private upload journal is unavailable.' );
	}

	private function error( $code, $status, $message, array $data = [] ) {
		return new WP_Error( (string) $code, (string) $message, array_merge( [ 'status' => (int) $status ], $data ) );
	}
}
