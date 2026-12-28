<?php
/**
 * Non-destructive revision preview and verified atomic apply for one managed worship series.
 *
 * This trait is composed into IARF_Cal_REST_Events_Controller. It adds exactly two
 * staff-only routes over one existing managed series identity:
 *
 *   POST /iarf-cal/v1/worship-series/(?P<recurrence_id>rec-[a-z0-9]{1,32})/revision-preview
 *   POST /iarf-cal/v1/worship-series/(?P<recurrence_id>rec-[a-z0-9]{1,32})/revise
 *
 * The preview is read-only: it re-runs the existing canonical planner against the
 * exact checked native row set and returns the per-date actions, counts, the
 * current header revision, the planner fingerprint and one preview fingerprint
 * that binds everything the apply step depends on. It never writes, never
 * requests a lock and never returns event text, links or credentials that the
 * caller did not explicitly supply as an addition template.
 *
 * The apply step is the same computation under the site publication lock and the
 * series lock, fenced by the current header revision and the caller's preview
 * fingerprint. A stale revision or a stale fingerprint is a 409 before any write.
 * Every native change and the metadata rewrite happen in one caller-owned InnoDB
 * transaction, using the controller's existing transaction and lock helpers. The
 * committed state is verified (header identity, exact native row set, UTC times,
 * preserved fields, relation rows) before deferred projection effects run.
 *
 * Non-destructive by construction:
 *
 * - Existing event IDs and local dates are never changed or removed. A retained
 *   occurrence keeps its ID; a removed future occurrence keeps its row and its
 *   links and only moves to `trash`.
 * - A cancelled slot is never restored by a revision. A cancelled date that the
 *   replacement wants stays cancelled (`keep_cancelled`).
 * - An occurrence that already started, or whose local date precedes the
 *   revision cutoff, is frozen by the planner and is left untouched.
 * - An individually corrected occurrence keeps its corrected times
 *   (`preserve_exception`); only an occurrence that still matches its expected
 *   baseline is moved.
 * - An addition is never cloned from an arbitrary row. It is materialised only
 *   from an explicit, reviewed `new_slot_template` supplied in the request,
 *   including its reviewed `content_language`; the language is never inferred
 *   from a sibling occurrence.
 * - An overlap is judged against every protected published interval, including
 *   cancelled slots and the old interval of a row this same revision moves or
 *   cancels. There is deliberately no exclusion set and no "resurrect" path: a
 *   revision that would land on its own former or cancelled time is refused
 *   rather than reasoned about.
 * - Native recurrence hints (`recurrence_type`, `recurrence_end_type`,
 *   `recurrence_end_date`, `recurrence_occurrences`) on historical and
 *   surviving rows keep their original values. Only an added row carries the
 *   replacement rule's end hint. Readers must learn the current schedule from
 *   the header's `latest_revision`, never from those per-row hints.
 *
 * Locks and transactions are the controller's, not this trait's: publication
 * lock before series lock, then one owned InnoDB transaction, the relation
 * deferred-effect scope and the event deferred-effect scope. Deferred queues
 * are dropped or flushed only by the request that opened them; an outer
 * owner's queue is never touched. On failure the pre-write snapshot is re-read
 * after a proven rollback; on success the queues are flushed only after a
 * confirmed commit and a matching read-back. Rollback success is never
 * reported without that proof, and an unknown outcome keeps everything in
 * place and reports `recovery_required` with bounded identities; nothing is
 * retried.
 *
 * The trait relies on the composing controller for:
 * acquire_worship_publication_lock(), release_worship_publication_lock(),
 * begin_owned_series_transaction(), commit_linked_series_transaction(),
 * rollback_linked_series_transaction(), linked_series_transaction_is_idle(),
 * stored_linked_series_access_error(), public_field_room_or_secret_error(),
 * managed_relation_projection(), linked_series_storage_is_available() and
 * linked_series_storage_unavailable_error().
 *
 * Residual limits, stated plainly:
 *
 * - Only a public, approved, ungrouped, member-unrestricted, source-free, timed,
 *   non-registration single occurrence in the configured worship category can be
 *   moved or cancelled. Anything else is refused, never repaired.
 * - A proposed move is checked against every protected published interval for
 *   the same typed links, including another occurrence of this series that this
 *   same revision would move or cancel. That is deliberately conservative.
 * - The overlap check is an exact, bounded read under the locks, not a unique
 *   database constraint. It cannot make two different simultaneous revisions
 *   impossible; it makes each one see the other's committed rows.
 * - No ledger row, activity post, email or announcement is created or sent.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait IARF_Cal_Worship_Series_Revision {

	/** Canonical preview fingerprint payload version. */
	const REVISION_PREVIEW_SCHEMA = 'iarf.cal.worship-series.revision-preview.v1';

	/** Maximum native rows one managed series may retain. */
	const REVISION_MAX_ROWS = 100;

	/** One past the maximum: a full result proves the set is not complete. */
	const REVISION_ROW_LIMIT = 101;

	/** Maximum accepted event title length. */
	const REVISION_MAX_TITLE = 255;

	/** Maximum accepted sanitized description length. */
	const REVISION_MAX_DESCRIPTION = 5000;

	/** Maximum blockers reported for one preview. */
	const REVISION_MAX_BLOCKERS = 10;

	/** Whether this request owns the relation deferred-effect scope. */
	private $worship_series_revision_relation_scope = false;

	/** Whether this request owns the event deferred-effect scope. */
	private $worship_series_revision_event_scope = false;

	/**
	 * Whether a real logged-in user may preview or apply a series revision.
	 *
	 * Same scope as the managed create and restore operations: staff with
	 * edit_posts. A managed series identity is staff-only even for the actor
	 * who created one of its native rows.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function managed_series_revision_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_not_logged_in',
				__( 'You must be signed in to revise a managed worship series.', 'iarf-network' ),
				array( 'status' => function_exists( 'rest_authorization_required_code' ) ? rest_authorization_required_code() : 401 )
			);
		}
		// A revision rewrites the dates of a series that others created, so it takes the calendar's moderation capability.
		if ( ! IARF_Cal_Database::current_user_can_moderate_events() ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to revise a managed worship series.', 'iarf-network' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Closed registered arguments for the revision preview route.
	 *
	 * @return array<string,mixed>
	 */
	public function worship_series_revision_preview_args() {
		return $this->worship_series_revision_common_args();
	}

	/**
	 * Closed registered arguments for the revision apply route.
	 *
	 * @return array<string,mixed>
	 */
	public function worship_series_revision_apply_args() {
		$args                          = $this->worship_series_revision_common_args();
		$args['preview_fingerprint'] = array(
			'description' => __( 'Exact preview_fingerprint returned by .../revision-preview for this series, revision, native row state and addition template. A stale value returns 409 before any write.', 'iarf-network' ),
			'type'        => 'string',
			'required'    => true,
			'pattern'     => '^sha256:[a-f0-9]{64}$',
		);
		return $args;
	}

	/**
	 * Closed registered arguments shared by the preview and apply routes.
	 *
	 * Nested objects are closed with additionalProperties=false so WordPress
	 * refuses unknown keys before the callback. Presence of the three
	 * replacement fields and of the five required template fields is enforced by the
	 * trait's own body validation, because an argument-level `required` list
	 * would also mark the argument itself as required.
	 *
	 * @return array<string,mixed>
	 */
	public function worship_series_revision_common_args() {
		return array(
			'recurrence_id'    => array(
				'description' => __( 'Managed series identity taken from its native occurrences, e.g. rec-0123456789abcdef.', 'iarf-network' ),
				'type'        => 'string',
				'required'    => true,
				'pattern'     => '^rec-[a-z0-9]{1,32}$',
			),
			'expected_revision' => array(
				'description' => __( 'Current managed series revision read with the series. A stale value returns 409 before anything is read or written.', 'iarf-network' ),
				'type'        => 'integer',
				'minimum'     => 1,
				'required'    => true,
			),
			'effective_from'   => array(
				'description' => __( 'Inclusive local YYYY-MM-DD cutoff the replacement schedule applies from.', 'iarf-network' ),
				'type'        => 'string',
				'required'    => true,
				'pattern'     => '^\d{4}-\d{2}-\d{2}$',
			),
			'replacement'      => array(
				'description'          => __( 'Replacement canonical schedule: rule, first_start_local and first_end_local. The stored series zone is fixed and is never accepted here.', 'iarf-network' ),
				'type'                 => 'object',
				'required'             => true,
				'additionalProperties' => false,
				'properties'           => array(
					'rule'              => $this->worship_series_revision_rule_arg(),
					'first_start_local' => array(
						'description' => __( 'First replacement local start without an offset, e.g. 2027-03-07 10:00:00.', 'iarf-network' ),
						'type'        => 'string',
						'pattern'     => '^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?$',
					),
					'first_end_local'   => array(
						'description' => __( 'First replacement local end without an offset, e.g. 2027-03-07 11:00:00.', 'iarf-network' ),
						'type'        => 'string',
						'pattern'     => '^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?$',
					),
				),
			),
			'new_slot_template' => array(
				'description'          => __( 'Reviewed content for occurrences this revision adds. Required only when the replacement introduces a new date; never cloned from an existing row and never used for a native access or registration field. content_language is mandatory and is never inferred from a sibling occurrence.', 'iarf-network' ),
				'type'                 => 'object',
				'required'             => false,
				'additionalProperties' => false,
				'properties'           => array(
					'title'          => array(
						'description' => __( 'Public title of the added occurrence.', 'iarf-network' ),
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 255,
					),
					'description'    => array(
						'description' => __( 'Public description of the added occurrence. May be an empty string.', 'iarf-network' ),
						'type'        => 'string',
						'maxLength'   => 5000,
					),
					'organiser_type' => array(
						'description' => __( 'Configured organiser type slug.', 'iarf-network' ),
						'type'        => 'string',
						'minLength'   => 1,
					),
					'organiser_detail' => array(
						'description' => __( 'Optional comma-separated organiser names, stored in the native organiser_detail and organisers fields after the calendar sanitisation and the same public room or credential check as every other public field.', 'iarf-network' ),
						'type'        => 'string',
						'maxLength'   => 255,
					),
					'content_language' => array(
						'description' => __( 'Explicit language of the added occurrence as a BCP 47 tag. Required: a default is accepted only when it is stated here and echoed in the preview.', 'iarf-network' ),
						'type'        => 'string',
						'minLength'   => 2,
						'maxLength'   => 35,
						'pattern'     => '^[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*$',
					),
					'worship_links'  => array(
						'description'          => __( 'One to twenty published eligible worship offerings for the added dates.', 'iarf-network' ),
						'type'                 => 'array',
						'minItems'             => 1,
						'maxItems'             => 20,
						'items'                => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'required'             => array( 'entity_id', 'offering_id' ),
							'properties'           => array(
								'entity_id'   => array( 'type' => 'integer', 'minimum' => 1 ),
								'offering_id' => array( 'type' => 'string', 'minLength' => 1 ),
								'languages'   => array(
									'type'     => 'array',
									'maxItems' => 10,
									'items'    => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Closed canonical recurrence rule argument.
	 *
	 * The planner owns the semantics; this only bounds the accepted shape and
	 * refuses unknown keys before the callback.
	 *
	 * @return array<string,mixed>
	 */
	public function worship_series_revision_rule_arg() {
		return array(
			'description'          => __( 'Canonical recurrence rule for the replacement schedule. Unknown keys are refused.', 'iarf-network' ),
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'freq' ),
			'properties'           => array(
				'freq'          => array(
					'type' => 'string',
					'enum' => array( 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY' ),
				),
				'interval'      => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 366 ),
				'byweekday'     => array(
					'type'     => 'array',
					'minItems' => 1,
					'maxItems' => 7,
					'items'    => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 7 ),
				),
				'bymonthday'    => array(
					'type'     => 'array',
					'minItems' => 1,
					'maxItems' => 31,
					'items'    => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 31 ),
				),
				'byordinal'     => array(
					'type'     => 'array',
					'minItems' => 1,
					'maxItems' => 35,
					'items'    => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'weekday', 'ordinal' ),
						'properties'           => array(
							'weekday' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 7 ),
							'ordinal' => array( 'type' => 'integer', 'enum' => array( 1, 2, 3, 4, 5, -1 ) ),
						),
					),
				),
				'season_months' => array(
					'type'     => 'array',
					'minItems' => 1,
					'maxItems' => 12,
					'items'    => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 12 ),
				),
				'exclude_dates' => array(
					'type'     => 'array',
					'maxItems' => 100,
					'items'    => array(
						'type'    => 'string',
						'pattern' => '^\d{4}-\d{2}-\d{2}$',
					),
				),
				'count'         => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ),
				'until'         => array(
					'type'    => 'string',
					'pattern' => '^\d{4}-\d{2}-\d{2}$',
				),
			),
		);
	}

	/**
	 * Read-only revision preview for one managed series.
	 *
	 * Returns 200 with the safe per-date actions even when the revision cannot be
	 * applied yet, plus `can_apply` and one `blocker` (first of at most ten).
	 * A stale revision, an unreadable native set or an invalid request is an
	 * error instead: those are not reviewable plans.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview_managed_series_revision( $request ) {
		$permission = $this->managed_series_revision_permissions_check( $request );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		$dependencies = $this->worship_series_revision_dependencies_error();
		if ( is_wp_error( $dependencies ) ) {
			return $dependencies;
		}

		$recurrence_id = $this->worship_series_revision_route_id( $request );
		if ( is_wp_error( $recurrence_id ) ) {
			return $recurrence_id;
		}

		$body = $this->worship_series_revision_body( $request, false );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$catalogue = $this->worship_series_revision_prewarm_catalogue();
		if ( is_wp_error( $catalogue ) ) {
			return $catalogue;
		}

		$header = $this->worship_series_revision_header( $recurrence_id );
		if ( is_wp_error( $header ) ) {
			return $header;
		}

		if ( (int) $header['revision'] !== (int) $body['expected_revision'] ) {
			return $this->worship_series_revision_conflict_error( (int) $header['revision'] );
		}

		$snapshot = $this->worship_series_revision_snapshot( $recurrence_id, $header );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}

		$evaluated = $this->worship_series_revision_evaluate( $header, $snapshot, $body );
		if ( is_wp_error( $evaluated ) ) {
			return $evaluated;
		}

		$response = new WP_REST_Response(
			array(
				'recurrence_id'       => $recurrence_id,
				'revision'            => (int) $header['revision'],
				'effective_from'      => (string) $evaluated['plan']['effective_from'],
				'zone'                => (string) $evaluated['plan']['zone'],
				'fingerprint'         => (string) $evaluated['plan']['fingerprint'],
				'preview_fingerprint' => (string) $evaluated['preview_fingerprint'],
				'can_apply'           => null === $evaluated['blocker'],
				'blocker'             => $evaluated['blocker'],
				'blockers'            => $evaluated['blockers'],
				'blocker_count'       => count( $evaluated['blockers'] ),
				'counts'              => $evaluated['plan']['counts'],
				'actions'             => $this->worship_series_revision_safe_actions( $evaluated['plan']['actions'] ),
				'addition_template'   => $this->worship_series_revision_public_template( $evaluated['template'] ),
				'checked'             => array(
					'native_rows' => count( $snapshot['rows'] ),
					'relations'   => $this->worship_series_revision_relation_count( $snapshot['relations'] ),
					'complete'    => true,
				),
			),
			200
		);
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private' );
		return $response;
	}

	/**
	 * Apply one reviewed series revision atomically.
	 *
	 * Order: catalogue prewarm, publication lock, series lock, fresh header and
	 * native set, full plan and fingerprint re-computation, fingerprint fence,
	 * link and overlap re-validation, one owned transaction, one verified header
	 * rewrite, exact read-back, commit, idle read-back, deferred flush.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function apply_managed_series_revision( $request ) {
		$permission = $this->managed_series_revision_permissions_check( $request );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		$dependencies = $this->worship_series_revision_dependencies_error();
		if ( is_wp_error( $dependencies ) ) {
			return $dependencies;
		}

		$recurrence_id = $this->worship_series_revision_route_id( $request );
		if ( is_wp_error( $recurrence_id ) ) {
			return $recurrence_id;
		}

		$body = $this->worship_series_revision_body( $request, true );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		// Resolve the published catalogue before the publication lock. The lookup
		// can involve a loopback request; the request-local memo lets the link
		// validation under the lock reuse it.
		$catalogue = $this->worship_series_revision_prewarm_catalogue();
		if ( is_wp_error( $catalogue ) ) {
			return $catalogue;
		}

		// A reused controller instance must never inherit an earlier scope flag.
		$this->worship_series_revision_relation_scope = false;
		$this->worship_series_revision_event_scope    = false;

		$publication_lock = $this->acquire_worship_publication_lock();
		if ( is_wp_error( $publication_lock ) ) {
			return $publication_lock;
		}

		$series_locked    = false;
		$transaction      = null;
		$transaction_open = false;
		$changed_ids      = array();

		try {
			$lock = IARF_Cal_Worship_Query::acquire_series_lock( $recurrence_id );
			if ( is_wp_error( $lock ) ) {
				return $lock;
			}
			$series_locked = true;

			$header = $this->worship_series_revision_header( $recurrence_id );
			if ( is_wp_error( $header ) ) {
				return $header;
			}
			if ( (int) $header['revision'] !== (int) $body['expected_revision'] ) {
				return $this->worship_series_revision_conflict_error( (int) $header['revision'] );
			}

			$snapshot = $this->worship_series_revision_snapshot( $recurrence_id, $header );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}

			$evaluated = $this->worship_series_revision_evaluate( $header, $snapshot, $body );
			if ( is_wp_error( $evaluated ) ) {
				return $evaluated;
			}

			// The caller's fingerprint binds this exact plan, revision, native row
			// state, relation rows and reviewed addition template. Recompute first,
			// compare second, write third.
			if ( ! hash_equals( (string) $evaluated['preview_fingerprint'], (string) $body['preview_fingerprint'] ) ) {
				return $this->worship_series_revision_stale_preview_error();
			}
			if ( null !== $evaluated['blocker'] ) {
				return $this->worship_series_revision_blocked_error( $evaluated );
			}

			$changed_ids = $this->worship_series_revision_changed_ids( $evaluated['plan'] );

			$relation_scope = IARF_Cal_Worship_Relation::begin_deferred_relation_effects();
			if ( is_wp_error( $relation_scope ) ) {
				return $relation_scope;
			}
			$this->worship_series_revision_relation_scope = true;

			$transaction = $this->begin_owned_series_transaction(
				__( 'The series revision cannot be applied inside another database transaction.', 'iarf-network' ),
				__( 'The series revision cannot be applied atomically right now.', 'iarf-network' ),
				__( 'The series revision could not be confirmed as not started. Inspect the series before retrying.', 'iarf-network' )
			);
			if ( is_wp_error( $transaction ) ) {
				$this->worship_series_revision_discard_effects();
				return $transaction;
			}
			$transaction_open = true;

			IARF_Cal_Database::begin_deferred_event_effects();
			$this->worship_series_revision_event_scope = true;

			try {
				$written = $this->worship_series_revision_write( $header, $snapshot, $evaluated );
			} catch ( Throwable $error ) {
				$written = $this->worship_series_revision_failed_error( 'write_exception' );
			}

			if ( is_wp_error( $written ) ) {
				// The abort helper owns the rollback, its proof and the flag.
				return $this->worship_series_revision_abort(
					$transaction,
					$header,
					$snapshot,
					$recurrence_id,
					$written,
					$transaction_open
				);
			}

			// Prove the exact expected state before the commit, not only after it.
			$precommit = $this->worship_series_revision_state_is_expected( $recurrence_id, $header, $snapshot, $evaluated, $written );
			if ( true !== $precommit ) {
				return $this->worship_series_revision_abort(
					$transaction,
					$header,
					$snapshot,
					$recurrence_id,
					$this->worship_series_revision_failed_error( 'precommit_verification' ),
					$transaction_open
				);
			}

			$transaction_open = false;

			$commit = $this->commit_linked_series_transaction( $transaction );

			if ( 'rolled_back' === $commit ) {
				$this->worship_series_revision_discard_effects();
				if ( $this->worship_series_revision_state_is_original( $recurrence_id, $header, $snapshot ) ) {
					return $this->worship_series_revision_not_committed_error( false );
				}
				return $this->worship_series_revision_recovery_error( $recurrence_id, $changed_ids, 'commit_rolled_back' );
			}

			if ( 'committed' !== $commit ) {
				// An ambiguous COMMIT is never assumed. Only an idle connection plus
				// the exact expected rows may advance to deferred effects.
				$verified = false;
				if ( $this->linked_series_transaction_is_idle() ) {
					$verified = $this->worship_series_revision_state_is_expected( $recurrence_id, $header, $snapshot, $evaluated, $written );
				}
				if ( true !== $verified ) {
					$this->worship_series_revision_discard_effects();
					return $this->worship_series_revision_recovery_error( $recurrence_id, $written['event_ids'], 'commit_unverified' );
				}
				$commit = 'committed';
			}

			// A confirmed COMMIT still has to show the exact expected header,
			// native rows, preserved fields and relation rows before external
			// effects are dispatched.
			$verified = $this->worship_series_revision_state_is_expected( $recurrence_id, $header, $snapshot, $evaluated, $written );
			if ( true !== $verified ) {
				$this->worship_series_revision_discard_effects();
				return $this->worship_series_revision_recovery_error( $recurrence_id, $written['event_ids'], 'committed_state_unverified' );
			}

			$relation_failures = IARF_Cal_Worship_Relation::flush_deferred_relation_effects();
			$this->worship_series_revision_relation_scope = false;
			$event_failures = IARF_Cal_Database::flush_deferred_event_effects();
			$this->worship_series_revision_event_scope = false;

			return $this->worship_series_revision_success( $header, $evaluated, $written, $relation_failures, $event_failures );
		} catch ( Throwable $error ) {
			$rolled_back = false;
			if ( $transaction_open ) {
				$rolled_back = 'rolled_back' === $this->rollback_linked_series_transaction( $transaction );
				// Keep ownership of the connection until the rollback is proven;
				// the finally block then makes one bounded cleanup attempt.
				if ( $rolled_back ) {
					$transaction_open = false;
				}
			}
			$this->worship_series_revision_discard_effects();
			if ( $rolled_back && isset( $header, $snapshot ) && is_array( $header ) && is_array( $snapshot ) ) {
				if ( $this->worship_series_revision_state_is_original( $recurrence_id, $header, $snapshot ) ) {
					return $this->worship_series_revision_not_committed_error( true );
				}
			}
			$series_ids = is_wp_error( $changed_ids ) ? array() : (array) $changed_ids;
			return $this->worship_series_revision_recovery_error( $recurrence_id, $series_ids, 'unexpected_exception' );
		} finally {
			if ( $transaction_open ) {
				$this->rollback_linked_series_transaction( $transaction );
			}
			// Ownership-guarded and idempotent: a queue this request did not
			// open stays exactly as its owner left it.
			$this->worship_series_revision_discard_effects();
			if ( $series_locked ) {
				IARF_Cal_Worship_Query::release_series_lock( $recurrence_id );
			}
			// Release in the reverse order of acquisition.
			$this->release_worship_publication_lock();
		}
	}

	/**
	 * Roll back one failed write attempt and report exactly what survived.
	 *
	 * The caller's transaction flag stays set until the rollback is proven, so
	 * the owning request's finally block still attempts one bounded cleanup on
	 * an uncertain outcome. A rollback is never reported as successful without
	 * the original-state proof; otherwise the result is `recovery_required`.
	 *
	 * @param array{control:object,owns:bool} $transaction      Owned transaction.
	 * @param array<string,mixed>             $header           Header read before the write.
	 * @param array<string,mixed>             $snapshot         Native snapshot read before the write.
	 * @param string                          $recurrence_id    Series identity.
	 * @param WP_Error                        $failure          Original failure.
	 * @param bool                            $transaction_open Kept true until proven closed.
	 * @return WP_Error
	 */
	private function worship_series_revision_abort( $transaction, array $header, array $snapshot, $recurrence_id, $failure, &$transaction_open ) {
		$rollback = $this->rollback_linked_series_transaction( $transaction );
		$this->worship_series_revision_discard_effects();
		if ( 'rolled_back' === $rollback && $this->worship_series_revision_state_is_original( $recurrence_id, $header, $snapshot ) ) {
			$transaction_open    = false;
			$data                = (array) $failure->get_error_data();
			$data['committed']   = false;
			$data['rolled_back'] = true;
			return new WP_Error( $failure->get_error_code(), $failure->get_error_message(), $data );
		}
		return $this->worship_series_revision_recovery_error( $recurrence_id, array_keys( $snapshot['rows'] ), 'rollback_unverified' );
	}

	/**
	 * Drop only the deferred scopes this request opened.
	 *
	 * @return void
	 */
	private function worship_series_revision_discard_effects() {
		if ( $this->worship_series_revision_event_scope ) {
			IARF_Cal_Database::discard_deferred_event_effects();
			$this->worship_series_revision_event_scope = false;
		}
		if ( $this->worship_series_revision_relation_scope ) {
			IARF_Cal_Worship_Relation::discard_deferred_relation_effects();
			$this->worship_series_revision_relation_scope = false;
		}
	}

	/**
	 * Normalize the `<recurrence_id>` URL segment.
	 *
	 * The managed identity is authoritative only in the route URL. Reading it
	 * from the merged parameter bag would let a body or query parameter stand in
	 * for the route, so only `get_url_params()` is consulted.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return string|WP_Error
	 */
	private function worship_series_revision_route_id( $request ) {
		$params = method_exists( $request, 'get_url_params' ) ? (array) $request->get_url_params() : array();
		$value  = $params['recurrence_id'] ?? null;
		if ( ! is_string( $value ) || ! preg_match( '/^rec-[a-z0-9]{1,32}$/D', $value ) ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_identity_invalid',
				__( 'The managed series identity is not valid.', 'iarf-network' ),
				400,
				array( 'field' => 'recurrence_id' )
			);
		}
		return $value;
	}

	/**
	 * Read and validate the closed request body.
	 *
	 * WordPress merges JSON body parameters but does not refuse unknown keys, so
	 * the body is read from `get_json_params()` and every key is checked here.
	 * A reviewable revision is JSON only; form or query parameters are refused
	 * instead of being silently reinterpreted, and the route identity is never
	 * taken from either.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param bool            $apply   True for the apply route.
	 * @return array<string,mixed>|WP_Error
	 */
	private function worship_series_revision_body( $request, $apply ) {
		$query = method_exists( $request, 'get_query_params' ) ? (array) $request->get_query_params() : array();
		if ( array() !== $query ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_query_not_accepted',
				__( 'This operation takes no query parameters; send one JSON body and keep the series identity in the route.', 'iarf-network' ),
				400,
				array( 'fields' => array_values( array_map( 'strval', array_keys( $query ) ) ) )
			);
		}

		$raw = method_exists( $request, 'get_json_params' ) ? $request->get_json_params() : null;
		if ( ! is_array( $raw ) || array() === $raw || array_is_list( $raw ) ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_json_required',
				__( 'Send the revision as one JSON object.', 'iarf-network' ),
				400
			);
		}

		$allowed = array( 'expected_revision', 'effective_from', 'replacement', 'new_slot_template' );
		if ( $apply ) {
			$allowed[] = 'preview_fingerprint';
		}
		$unknown = array_values( array_diff( array_keys( $raw ), $allowed ) );
		if ( ! empty( $unknown ) ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_unknown_fields',
				__( 'The revision request contains fields this operation does not accept.', 'iarf-network' ),
				400,
				array( 'fields' => array_values( array_map( 'strval', $unknown ) ) )
			);
		}

		foreach ( array( 'expected_revision', 'effective_from', 'replacement' ) as $required ) {
			if ( ! array_key_exists( $required, $raw ) ) {
				return $this->worship_series_revision_error(
					'iarf_cal_worship_series_revision_field_missing',
					__( 'The revision request is incomplete.', 'iarf-network' ),
					400,
					array( 'field' => $required )
				);
			}
		}

		if ( ! is_int( $raw['expected_revision'] ) || $raw['expected_revision'] < 1 ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_invalid_revision',
				__( 'expected_revision must be the positive whole revision returned with the series.', 'iarf-network' ),
				400,
				array( 'field' => 'expected_revision' )
			);
		}

		$effective_from = $raw['effective_from'];
		if ( ! is_string( $effective_from ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $effective_from, $date ) || ! checkdate( (int) $date[2], (int) $date[3], (int) $date[1] ) ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_invalid_effective_from',
				__( 'effective_from must be a real local calendar date in YYYY-MM-DD form.', 'iarf-network' ),
				400,
				array( 'field' => 'effective_from' )
			);
		}

		$replacement = $raw['replacement'];
		if ( ! is_array( $replacement ) || array() === $replacement || array_is_list( $replacement ) ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_replacement_invalid',
				__( 'replacement must be an object with rule, first_start_local and first_end_local.', 'iarf-network' ),
				400,
				array( 'field' => 'replacement' )
			);
		}
		$replacement_unknown = array_values( array_diff( array_keys( $replacement ), array( 'rule', 'first_start_local', 'first_end_local' ) ) );
		if ( ! empty( $replacement_unknown ) ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_replacement_closed',
				__( 'The replacement schedule keeps the stored series time zone; only rule, first_start_local and first_end_local are accepted.', 'iarf-network' ),
				400,
				array( 'fields' => array_values( array_map( 'strval', $replacement_unknown ) ) )
			);
		}
		foreach ( array( 'rule', 'first_start_local', 'first_end_local' ) as $required ) {
			if ( ! array_key_exists( $required, $replacement ) ) {
				return $this->worship_series_revision_error(
					'iarf_cal_worship_series_revision_replacement_incomplete',
					__( 'The replacement schedule is incomplete.', 'iarf-network' ),
					400,
					array( 'field' => 'replacement.' . $required )
				);
			}
		}
		if ( ! is_array( $replacement['rule'] ) || array() === $replacement['rule'] || array_is_list( $replacement['rule'] ) ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_replacement_invalid',
				__( 'replacement.rule must be a canonical recurrence rule object.', 'iarf-network' ),
				400,
				array( 'field' => 'replacement.rule' )
			);
		}
		foreach ( array( 'first_start_local', 'first_end_local' ) as $field ) {
			if ( ! is_string( $replacement[ $field ] ) ) {
				return $this->worship_series_revision_error(
					'iarf_cal_worship_series_revision_replacement_invalid',
					__( 'The replacement first start and end must be local date and time strings.', 'iarf-network' ),
					400,
					array( 'field' => 'replacement.' . $field )
				);
			}
		}

		$template = null;
		if ( array_key_exists( 'new_slot_template', $raw ) ) {
			$template = $raw['new_slot_template'];
			if ( ! is_array( $template ) || array() === $template || array_is_list( $template ) ) {
				return $this->worship_series_revision_template_invalid_error( 'shape' );
			}
			$template_unknown = array_values( array_diff( array_keys( $template ), array( 'title', 'description', 'organiser_type', 'organiser_detail', 'content_language', 'worship_links' ) ) );
			if ( ! empty( $template_unknown ) ) {
				return $this->worship_series_revision_error(
					'iarf_cal_worship_series_revision_template_closed',
					__( 'An addition template accepts only title, description, organiser_type, organiser_detail, content_language and worship_links; native access or registration fields are never cloned through it.', 'iarf-network' ),
					400,
					array( 'fields' => array_values( array_map( 'strval', $template_unknown ) ) )
				);
			}
			foreach ( array( 'title', 'description', 'organiser_type', 'content_language', 'worship_links' ) as $required ) {
				if ( ! array_key_exists( $required, $template ) ) {
					return $this->worship_series_revision_template_invalid_error( 'missing', $required );
				}
			}
			if ( ! is_string( $template['title'] ) || ! is_string( $template['description'] ) || ! is_string( $template['organiser_type'] ) || ! is_string( $template['content_language'] ) ) {
				return $this->worship_series_revision_template_invalid_error( 'types' );
			}
			if ( array_key_exists( 'organiser_detail', $template ) && ! is_string( $template['organiser_detail'] ) ) {
				return $this->worship_series_revision_template_invalid_error( 'types', 'organiser_detail' );
			}
			if ( ! is_array( $template['worship_links'] ) || array() === $template['worship_links'] || ! array_is_list( $template['worship_links'] ) ) {
				return $this->worship_series_revision_template_invalid_error( 'worship_links' );
			}
		}

		$fingerprint = null;
		if ( $apply ) {
			if ( ! array_key_exists( 'preview_fingerprint', $raw ) ) {
				return $this->worship_series_revision_error(
					'iarf_cal_worship_series_revision_fingerprint_required',
					__( 'preview_fingerprint is required: apply the exact plan you reviewed.', 'iarf-network' ),
					400,
					array( 'field' => 'preview_fingerprint' )
				);
			}
			$fingerprint = $raw['preview_fingerprint'];
			if ( ! is_string( $fingerprint ) || ! preg_match( '/^sha256:[a-f0-9]{64}$/D', $fingerprint ) ) {
				return $this->worship_series_revision_error(
					'iarf_cal_worship_series_revision_fingerprint_invalid',
					__( 'preview_fingerprint is not a valid preview fingerprint.', 'iarf-network' ),
					400,
					array( 'field' => 'preview_fingerprint' )
				);
			}
		}

		return array(
			'expected_revision'   => (int) $raw['expected_revision'],
			'effective_from'      => $effective_from,
			'replacement'         => array(
				'rule'              => $replacement['rule'],
				'first_start_local' => $replacement['first_start_local'],
				'first_end_local'   => $replacement['first_end_local'],
			),
			'new_slot_template'   => $template,
			'preview_fingerprint' => $fingerprint,
		);
	}

	/**
	 * Whether every collaborator this feature needs is loaded and verified.
	 *
	 * A missing class is a 503, never a partial plan. The managed series store
	 * is checked separately through linked_series_storage_is_available().
	 *
	 * @return true|WP_Error
	 */
	private function worship_series_revision_dependencies_error() {
		foreach (
			array(
				'IARF_Cal_Database',
				'IARF_Cal_Worship_Query',
				'IARF_Cal_Worship_Relation',
				'IARF_Cal_Worship_Catalogue',
				'IARF_Cal_Worship_Recurrence',
				'IARF_Cal_Worship_Series_Reconciliation',
				'IARF_Cal_Worship_Series_Preview',
				'IARF_Cal_Worship_Series_Storage',
			) as $class
		) {
			if ( ! class_exists( $class ) ) {
				return $this->worship_series_revision_error(
					'iarf_cal_worship_not_installed',
					__( 'The worship calendar is not available.', 'iarf-network' ),
					503
				);
			}
		}
		if ( ! IARF_Cal_Worship_Relation::is_available() ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_not_installed',
				__( 'The worship calendar is not available yet.', 'iarf-network' ),
				503
			);
		}
		return true;
	}

	/**
	 * Read one managed header with checked failure semantics.
	 *
	 * @param string $recurrence_id Series identity.
	 * @return array<string,mixed>|WP_Error
	 */
	private function worship_series_revision_header( $recurrence_id ) {
		if ( ! $this->linked_series_storage_is_available() ) {
			return $this->linked_series_storage_unavailable_error();
		}
		$header = IARF_Cal_Worship_Series_Storage::get( $recurrence_id );
		if ( is_wp_error( $header ) ) {
			return $header;
		}
		if ( ! is_array( $header ) ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_not_found',
				__( 'The managed series could not be found.', 'iarf-network' ),
				404,
				array( 'recurrence_id' => $recurrence_id )
			);
		}
		if (
			(string) ( $header['recurrence_id'] ?? '' ) !== (string) $recurrence_id
			|| ! isset( $header['schedule'], $header['slots'], $header['revision'] )
			|| ! is_array( $header['slots'] )
		) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_header_invalid',
				__( 'The managed series header could not be read as one complete header.', 'iarf-network' ),
				503,
				array( 'recurrence_id' => $recurrence_id )
			);
		}
		return $header;
	}

	/**
	 * Prewarm the published worship catalogue before any lock is taken.
	 *
	 * @return true|WP_Error
	 */
	private function worship_series_revision_prewarm_catalogue() {
		if ( ! class_exists( 'IARF_Cal_Worship_Catalogue' ) ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_not_installed',
				__( 'The worship calendar is not available.', 'iarf-network' ),
				503
			);
		}
		$catalogue = IARF_Cal_Worship_Catalogue::fetch();
		return is_wp_error( $catalogue ) ? $catalogue : true;
	}

	/**
	 * Read the exact checked native row set and relation set for one series.
	 *
	 * The existing series_rows_for_recurrence_id() helper is bounded to 100 rows
	 * and cannot distinguish "exactly 100" from "more than 100". This read uses
	 * one extra row as proof of completeness, and fails closed on any diagnostic,
	 * on 101 rows, on a row set that differs from the header slot set, and on a
	 * row that is not a well-formed worship-category single occurrence of this
	 * series in its stored zone.
	 *
	 * @param string              $recurrence_id Series identity.
	 * @param array<string,mixed> $header        Managed header.
	 * @return array<string,mixed>|WP_Error
	 */
	private function worship_series_revision_snapshot( $recurrence_id, array $header ) {
		$raw_rows = $this->worship_series_revision_read_rows( $recurrence_id );
		if ( is_wp_error( $raw_rows ) ) {
			return $raw_rows;
		}

		if ( count( $raw_rows ) >= self::REVISION_ROW_LIMIT ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_native_row_limit',
				__( 'The series has more native occurrences than one managed series may retain, so no complete revision plan is available.', 'iarf-network' ),
				409,
				array( 'recurrence_id' => $recurrence_id, 'max' => self::REVISION_MAX_ROWS )
			);
		}

		$category_id = (int) IARF_Cal_Worship_Query::category_id();
		if ( $category_id < 1 || ! IARF_Cal_Worship_Query::category_exists( $category_id ) ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_not_configured',
				__( 'The worship calendar is not configured.', 'iarf-network' ),
				503
			);
		}

		$zone = (string) ( $header['schedule']['zone'] ?? '' );
		$rows = array();
		foreach ( $raw_rows as $raw_row ) {
			$row = $this->worship_series_revision_normalize_row( $raw_row, $recurrence_id, $zone, $category_id );
			if ( is_wp_error( $row ) ) {
				return $row;
			}
			if ( isset( $rows[ $row['event_id'] ] ) ) {
				return $this->worship_series_revision_error(
					'iarf_cal_worship_series_revision_native_duplicate',
					__( 'A native occurrence appears twice in the series read.', 'iarf-network' ),
					409,
					array( 'event_id' => $row['event_id'] )
				);
			}
			$rows[ $row['event_id'] ] = $row;
		}

		$slot_ids = array();
		foreach ( $header['slots'] as $slot ) {
			$slot_ids[] = (int) ( $slot['event_id'] ?? 0 );
		}
		$native_ids = array_keys( $rows );
		$sorted_slots = $slot_ids;
		$sorted_native = $native_ids;
		sort( $sorted_slots );
		sort( $sorted_native );
		if ( $sorted_slots !== $sorted_native ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_native_set_mismatch',
				__( 'The native occurrences no longer match the durable series slot set. Nothing was changed.', 'iarf-network' ),
				409,
				array(
					'recurrence_id'    => $recurrence_id,
					'slot_event_ids'   => array_values( array_map( 'intval', $sorted_slots ) ),
					'native_event_ids' => array_values( array_map( 'intval', $sorted_native ) ),
				)
			);
		}

		ksort( $rows, SORT_NUMERIC );
		$relations = $this->worship_series_revision_read_relations( $native_ids );
		if ( is_wp_error( $relations ) ) {
			return $relations;
		}

		$native = array();
		foreach ( $rows as $event_id => $row ) {
			$native[ $event_id ] = array(
				'start_utc'     => $row['start_utc'],
				'end_utc'       => $row['end_utc'],
				'zone'          => $row['zone'],
				'status'        => $row['status'],
				'recurrence_id' => $row['recurrence_id'],
				'event_type'    => $row['event_type'],
				'parent_id'     => $row['parent_id'],
			);
		}

		return array(
			'rows'         => $rows,
			'native'       => $native,
			'relations'    => $relations,
			'category_id'  => $category_id,
			'zone'         => $zone,
			'slot_ids'     => array_map( 'intval', $slot_ids ),
		);
	}

	/**
	 * Checked bounded native read for one series identity.
	 *
	 * @param string $recurrence_id Series identity.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	private function worship_series_revision_read_rows( $recurrence_id ) {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return $this->worship_series_revision_native_unavailable_error();
		}

		$sql = 'SELECT id, title, description, start_date, end_date, event_timezone, status, recurrence_id,
				event_type, parent_id, category_id, all_day, working_group_id, allowed_users,
				source_type, source_id, source_sub_id, source_revision, requires_registration,
				registration_link, registration_deadline, online_link, override_link,
				use_override_link, organiser_type, organiser_detail, organisers, location_type,
				location_detail, contact_person, read_more_link, course_link, image_url, video_url,
				recurrence_type, recurrence_end_type, recurrence_end_date, recurrence_occurrences, slug,
				created_by, content_language
			FROM %i
			WHERE recurrence_id = %s
			ORDER BY start_date ASC, id ASC
			LIMIT ' . (int) self::REVISION_ROW_LIMIT;

		$wpdb->last_error = '';
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is a fixed statement; the table and series identity are bound through %i/%s.
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $wpdb->prefix . 'iarf_cal_events', $recurrence_id ), ARRAY_A );
		} catch ( Throwable $error ) {
			return $this->worship_series_revision_native_unavailable_error();
		}
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			return $this->worship_series_revision_native_unavailable_error();
		}

		return array_values( $rows );
	}

	/**
	 * Checked relation read for a bounded set of series events.
	 *
	 * `IARF_Cal_Worship_Relation::for_event()` treats a database failure as an
	 * empty list. A revision must not confuse "no links" with "could not read the
	 * links", so this variant reports the failure.
	 *
	 * @param array<int,int> $event_ids Event IDs.
	 * @return array<int,array<int,array<string,mixed>>>|WP_Error
	 */
	private function worship_series_revision_read_relations( array $event_ids ) {
		global $wpdb;

		$event_ids = array_values( array_filter( array_map( 'intval', $event_ids ), static function ( $id ) {
			return $id > 0;
		} ) );
		$map = array();
		foreach ( $event_ids as $event_id ) {
			$map[ $event_id ] = array();
		}
		if ( ! $event_ids ) {
			return $map;
		}
		if (
			! is_object( $wpdb )
			|| ! class_exists( 'IARF_Cal_Worship_Relation' )
			|| ! method_exists( $wpdb, 'prepare' )
			|| ! method_exists( $wpdb, 'get_results' )
		) {
			return $this->worship_series_revision_relation_unavailable_error();
		}

		$placeholders = implode( ',', array_fill( 0, count( $event_ids ), '%d' ) );
		$sql          = "SELECT event_id, entity_id, offering_id, language_codes
			FROM %i
			WHERE event_id IN ($placeholders)
			ORDER BY event_id ASC, entity_id ASC, offering_id ASC";

		$wpdb->last_error = '';
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is a fixed statement; the table and the bounded ID list are bound through %i/%d.
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( IARF_Cal_Worship_Relation::table() ), $event_ids ) ), ARRAY_A );
		} catch ( Throwable $error ) {
			return $this->worship_series_revision_relation_unavailable_error();
		}
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			return $this->worship_series_revision_relation_unavailable_error();
		}

		foreach ( $rows as $row ) {
			$event_id = (int) ( $row['event_id'] ?? 0 );
			$entity   = (int) ( $row['entity_id'] ?? 0 );
			$offering = (string) ( $row['offering_id'] ?? '' );
			if ( ! isset( $map[ $event_id ] ) || $entity < 1 || '' === $offering ) {
				return $this->worship_series_revision_relation_unavailable_error();
			}
			$codes      = $row['language_codes'] ?? null;
			$languages  = null;
			if ( is_string( $codes ) ) {
				$languages = '' === $codes
					? array()
					: array_values( array_filter( explode( ',', $codes ), static function ( $code ) {
						return '' !== $code;
					} ) );
			}
			$map[ $event_id ][] = array(
				'event_id'    => $event_id,
				'entity_id'   => $entity,
				'offering_id' => $offering,
				'languages'   => $languages,
			);
		}

		return $map;
	}

	/**
	 * Normalize and validate one native row against its series header.
	 *
	 * Only identity, date, zone, status, shape and category are checked here.
	 * They must hold for every row of the series before any plan is produced.
	 *
	 * @param array<string,mixed> $raw           Raw database row.
	 * @param string              $recurrence_id Series identity.
	 * @param string              $zone          Header zone.
	 * @param int                 $category_id   Configured worship category.
	 * @return array<string,mixed>|WP_Error
	 */
	private function worship_series_revision_normalize_row( $raw, $recurrence_id, $zone, $category_id ) {
		if ( ! is_array( $raw ) ) {
			return $this->worship_series_revision_native_unavailable_error();
		}

		$scalars = array(
			'id', 'title', 'description', 'start_date', 'end_date', 'event_timezone', 'status',
			'recurrence_id', 'event_type', 'parent_id', 'category_id', 'all_day', 'working_group_id',
			'allowed_users', 'source_type', 'source_id', 'source_sub_id', 'source_revision',
			'requires_registration', 'registration_link', 'registration_deadline', 'online_link',
			'override_link', 'use_override_link', 'organiser_type', 'organiser_detail', 'organisers',
			'location_type', 'location_detail', 'contact_person', 'read_more_link', 'course_link',
			'image_url', 'video_url', 'recurrence_type', 'recurrence_end_type', 'recurrence_end_date',
			'recurrence_occurrences', 'slug', 'content_language',
		);
		foreach ( $scalars as $column ) {
			if ( ! array_key_exists( $column, $raw ) ) {
				return $this->worship_series_revision_native_unavailable_error();
			}
			if ( null !== $raw[ $column ] && ! is_scalar( $raw[ $column ] ) ) {
				return $this->worship_series_revision_native_unavailable_error();
			}
		}

		$event_id = (int) $raw['id'];
		if ( $event_id < 1 ) {
			return $this->worship_series_revision_native_unavailable_error();
		}

		$row = array(
			'event_id'               => $event_id,
			'title'                  => (string) $raw['title'],
			'description'            => (string) $raw['description'],
			'start_utc'              => trim( (string) $raw['start_date'] ),
			'end_utc'                => trim( (string) $raw['end_date'] ),
			'zone'                   => trim( (string) $raw['event_timezone'] ),
			'status'                 => trim( (string) $raw['status'] ),
			'recurrence_id'          => trim( (string) $raw['recurrence_id'] ),
			'event_type'             => trim( (string) $raw['event_type'] ),
			'parent_id'              => (int) $raw['parent_id'],
			'category_id'            => (int) $raw['category_id'],
			'all_day'                => (int) $raw['all_day'],
			'working_group_id'       => (int) $raw['working_group_id'],
			'allowed_users'          => trim( (string) $raw['allowed_users'] ),
			'source_type'            => trim( (string) $raw['source_type'] ),
			'source_id'              => (int) $raw['source_id'],
			'source_sub_id'          => (int) $raw['source_sub_id'],
			'source_revision'        => trim( (string) $raw['source_revision'] ),
			'requires_registration'  => (int) $raw['requires_registration'],
			'registration_link'      => trim( (string) $raw['registration_link'] ),
			'registration_deadline'  => trim( (string) $raw['registration_deadline'] ),
			'online_link'            => (string) $raw['online_link'],
			'override_link'          => (string) $raw['override_link'],
			'use_override_link'      => (int) $raw['use_override_link'],
			'organiser_type'         => trim( (string) $raw['organiser_type'] ),
			'organiser_detail'       => (string) $raw['organiser_detail'],
			'organisers'             => (string) $raw['organisers'],
			'location_type'          => trim( (string) $raw['location_type'] ),
			'location_detail'        => (string) $raw['location_detail'],
			'contact_person'         => (string) $raw['contact_person'],
			'read_more_link'         => (string) $raw['read_more_link'],
			'course_link'            => (string) $raw['course_link'],
			'image_url'              => (string) $raw['image_url'],
			'video_url'              => (string) $raw['video_url'],
			'recurrence_type'        => (string) $raw['recurrence_type'],
			'recurrence_end_type'    => (string) $raw['recurrence_end_type'],
			'recurrence_end_date'    => (string) $raw['recurrence_end_date'],
			'recurrence_occurrences' => null === $raw['recurrence_occurrences'] ? null : (int) $raw['recurrence_occurrences'],
			'slug'                   => (string) $raw['slug'],
			'content_language'       => (string) $raw['content_language'],
		);

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $row['start_utc'] ) || ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $row['end_utc'] ) ) {
			return $this->worship_series_revision_row_error( $row, 'schedule' );
		}
		if ( strcmp( $row['end_utc'], $row['start_utc'] ) <= 0 ) {
			return $this->worship_series_revision_row_error( $row, 'schedule' );
		}
		if ( $row['recurrence_id'] !== (string) $recurrence_id ) {
			return $this->worship_series_revision_row_error( $row, 'series_identity' );
		}
		if ( '' === $zone || $row['zone'] !== $zone ) {
			return $this->worship_series_revision_row_error( $row, 'zone' );
		}
		if ( 'single' !== $row['event_type'] || 0 !== $row['parent_id'] ) {
			return $this->worship_series_revision_row_error( $row, 'shape' );
		}
		if ( ! in_array( $row['status'], array( 'approved', 'trash' ), true ) ) {
			return $this->worship_series_revision_row_error( $row, 'status' );
		}
		if ( $row['category_id'] !== (int) $category_id ) {
			return $this->worship_series_revision_row_error( $row, 'category' );
		}

		$row['digest'] = $this->worship_series_revision_row_digest( $row );
		return $row;
	}

	/**
	 * One stable digest of every native field a revision must not change.
	 *
	 * Event ID, start, end and status are excluded because they are the fields a
	 * revision may deliberately change; everything else in the checked read is
	 * part of the preserved row identity.
	 *
	 * @param array<string,mixed> $row Normalized row.
	 * @return string `sha256:` plus lower-case hex.
	 */
	private function worship_series_revision_row_digest( array $row ) {
		$payload = array();
		foreach (
			array(
				'title', 'description', 'zone', 'recurrence_id', 'event_type', 'parent_id', 'category_id',
				'all_day', 'working_group_id', 'allowed_users', 'source_type', 'source_id', 'source_sub_id',
				'source_revision', 'requires_registration', 'registration_link', 'registration_deadline',
				'online_link', 'override_link', 'use_override_link', 'organiser_type', 'organiser_detail',
				'organisers', 'location_type', 'location_detail', 'contact_person', 'read_more_link',
				'course_link', 'image_url', 'video_url', 'recurrence_type', 'recurrence_end_type',
				'recurrence_end_date', 'recurrence_occurrences', 'slug', 'content_language',
			) as $key
		) {
			$payload[ $key ] = $row[ $key ] ?? null;
		}
		return 'sha256:' . hash( 'sha256', (string) $this->worship_series_revision_encode( $payload ) );
	}

	/**
	 * Build the full read-only evaluation: plan, template, links, blockers, fingerprint.
	 *
	 * @param array<string,mixed> $header   Managed header.
	 * @param array<string,mixed> $snapshot Checked native snapshot.
	 * @param array<string,mixed> $body     Validated body.
	 * @return array<string,mixed>|WP_Error
	 */
	private function worship_series_revision_evaluate( array $header, array $snapshot, array $body ) {
		$plan = IARF_Cal_Worship_Series_Reconciliation::plan(
			array(
				'header'         => $header,
				'native'         => $snapshot['native'],
				'replacement'    => $body['replacement'],
				'effective_from' => $body['effective_from'],
				'now_utc'        => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		$has_additions = $this->worship_series_revision_has_additions( $plan );
		$template      = null;
		$template_links = array();

		if ( ! $has_additions && null !== $body['new_slot_template'] ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_template_unused',
				__( 'new_slot_template was supplied but this revision adds no occurrence. Remove it, or review a schedule that adds dates.', 'iarf-network' ),
				400,
				array( 'field' => 'new_slot_template' )
			);
		}

		$blockers = array();

		if ( $has_additions && null !== $body['new_slot_template'] ) {
			$template = $this->worship_series_revision_template( $body['new_slot_template'] );
			if ( is_wp_error( $template ) ) {
				return $template;
			}
			// Validate the original wire shape. Normalisation represents an omitted
			// language override as null; explicit null is not a valid wire value.
			$template_links = IARF_Cal_Worship_Query::validate_write_links(
				$body['new_slot_template']['worship_links'],
				(int) $snapshot['category_id'],
				array(
					'event_type'   => 'single',
					'parent_id'    => 0,
					'is_recurring' => true,
					'has_sessions' => false,
					'start_date'   => (string) $plan['replacement_schedule']['first_start_local'],
					'mode'         => 'create',
				)
			);
			if ( is_wp_error( $template_links ) ) {
				return $template_links;
			}
			if ( array() === $template_links ) {
				return $this->worship_series_revision_template_invalid_error( 'worship_links' );
			}
			$template['worship_links'] = $template_links;
		}

		// Additions may never precede the original anchor date: the stored slot
		// list starts there, and a revision may not rewrite history in front of it.
		if ( $has_additions && null === $template ) {
			$blockers[] = $this->worship_series_revision_blocker(
				'iarf_cal_worship_series_revision_addition_template_required',
				__( 'This revision adds one or more occurrences. Supply the reviewed new_slot_template so the new dates are created from explicit content, never cloned from an existing row.', 'iarf-network' ),
				array( 'field' => 'new_slot_template' )
			);
		}

		foreach ( $plan['actions'] as $action ) {
			$local_date = (string) $action['local_date'];
			$name       = (string) $action['action'];

			if ( 'add' === $name && $local_date < (string) $plan['anchor_date'] ) {
				$blockers[] = $this->worship_series_revision_blocker(
					'iarf_cal_worship_series_revision_add_before_anchor',
					__( 'A new occurrence may not precede the original first date of the series.', 'iarf-network' ),
					array( 'local_date' => $local_date )
				);
				continue;
			}

			if ( 'update_time' === $name ) {
				$row = $snapshot['rows'][ (int) $action['event_id'] ] ?? null;
				if ( null === $row ) {
					$blockers[] = $this->worship_series_revision_blocker(
						'iarf_cal_worship_series_revision_native_missing',
						__( 'A native occurrence needed for this revision could not be read.', 'iarf-network' ),
						array( 'event_id' => (int) $action['event_id'], 'local_date' => $local_date )
					);
					continue;
				}
				$scope = $this->worship_series_revision_changeable_row_error( $row );
				if ( is_wp_error( $scope ) ) {
					if ( $this->worship_series_revision_error_is_unavailable( $scope ) ) {
						return $scope;
					}
					$blockers[] = $this->worship_series_revision_blocker_from_error( $scope, $row, $local_date );
					continue;
				}
				$public = $this->stored_linked_series_access_error( (object) $row );
				if ( ! is_wp_error( $public ) ) {
					$public = $this->public_field_room_or_secret_error( array(), (object) $row );
				}
				if ( is_wp_error( $public ) ) {
					if ( $this->worship_series_revision_error_is_unavailable( $public ) ) {
						return $public;
					}
					$blockers[] = $this->worship_series_revision_blocker_from_error( $public, $row, $local_date );
					continue;
				}

				$links = $this->worship_series_revision_row_links( $row, $snapshot, 'update' );
				if ( is_wp_error( $links ) ) {
					if ( $this->worship_series_revision_error_is_unavailable( $links ) ) {
						return $links;
					}
					$blockers[] = $this->worship_series_revision_blocker_from_error( $links, $row, $local_date );
					continue;
				}
				$links = IARF_Cal_Worship_Query::validate_write_links(
					$links,
					(int) $snapshot['category_id'],
					array(
						'event_type'    => $row['event_type'],
						'recurrence_id' => $row['recurrence_id'],
						'parent_id'     => $row['parent_id'],
						'is_recurring'  => false,
						'has_sessions'  => false,
						'start_date'    => $row['start_utc'],
						'mode'          => 'update',
					)
				);
				if ( is_wp_error( $links ) ) {
					if ( $this->worship_series_revision_error_is_unavailable( $links ) ) {
						return $links;
					}
					$blockers[] = $this->worship_series_revision_blocker_from_error( $links, $row, $local_date );
					continue;
				}
				if ( array() === $links ) {
					$blockers[] = $this->worship_series_revision_blocker(
						'iarf_cal_worship_series_revision_links_required',
						__( 'An occurrence can be moved only while it still carries its typed worship links.', 'iarf-network' ),
						array( 'event_id' => $row['event_id'], 'local_date' => $local_date )
					);
					continue;
				}

				$overlap = $this->worship_series_revision_overlap_blocker(
					array(
						'start_local' => $local_date . ' 00:00:00',
						'end_local'   => $local_date . ' 00:00:00',
						'start_utc'   => (string) $action['after_start_utc'],
						'end_utc'     => (string) $action['after_end_utc'],
					),
					$links,
					(int) $snapshot['category_id'],
					(int) $row['event_id'],
					$local_date
				);
				if ( is_wp_error( $overlap ) ) {
					return $overlap;
				}
				if ( null !== $overlap ) {
					$blockers[] = $overlap;
				}
				continue;
			}

			if ( 'cancel' === $name ) {
				$row = $snapshot['rows'][ (int) $action['event_id'] ] ?? null;
				if ( null === $row ) {
					$blockers[] = $this->worship_series_revision_blocker(
						'iarf_cal_worship_series_revision_native_missing',
						__( 'A native occurrence needed for this revision could not be read.', 'iarf-network' ),
						array( 'event_id' => (int) $action['event_id'], 'local_date' => $local_date )
					);
					continue;
				}
				// A cancellation hides stale offerings, so the link catalogue is not
				// re-checked. The row scope, the read relation set and the fact that
				// the row is still active and approved are still required.
				$scope = $this->worship_series_revision_changeable_row_error( $row );
				if ( is_wp_error( $scope ) ) {
					if ( $this->worship_series_revision_error_is_unavailable( $scope ) ) {
						return $scope;
					}
					$blockers[] = $this->worship_series_revision_blocker_from_error( $scope, $row, $local_date );
				}
				continue;
			}

			if ( 'add' === $name && null !== $template ) {
				$overlap = $this->worship_series_revision_overlap_blocker(
					array(
						'start_local' => $local_date . ' 00:00:00',
						'end_local'   => $local_date . ' 00:00:00',
						'start_utc'   => (string) $action['after_start_utc'],
						'end_utc'     => (string) $action['after_end_utc'],
					),
					$template_links,
					(int) $snapshot['category_id'],
					0,
					$local_date
				);
				if ( is_wp_error( $overlap ) ) {
					return $overlap;
				}
				if ( null !== $overlap ) {
					$blockers[] = $overlap;
				}
			}
		}

		if ( array() === $blockers ) {
			$pairwise = $this->worship_series_revision_pairwise_blocker( $plan, $snapshot, $template_links );
			if ( null !== $pairwise ) {
				$blockers[] = $pairwise;
			}
		}

		$blockers = array_slice( $blockers, 0, self::REVISION_MAX_BLOCKERS );

		return array(
			'plan'                => $plan,
			'category_id'         => (int) $snapshot['category_id'],
			'template'            => $template,
			'template_links'      => $template_links,
			'blocker'             => empty( $blockers ) ? null : $blockers[0],
			'blockers'            => $blockers,
			'preview_fingerprint' => $this->worship_series_revision_fingerprint( $plan, $snapshot, $template, $body ),
		);
	}

	/**
	 * Bounded echo of the reviewed template for the preview response.
	 *
	 * Only the fields the caller supplied are echoed back, in their normalised
	 * form. The derived native `organisers` storage string stays internal; it is
	 * fingerprinted, persisted and verified but need not be published as a second
	 * representation of the same reviewed names.
	 *
	 * @param array<string,mixed>|null $template Normalized template.
	 * @return array<string,mixed>|null
	 */
	private function worship_series_revision_public_template( $template ) {
		if ( ! is_array( $template ) ) {
			return null;
		}
		return array(
			'title'            => (string) $template['title'],
			'description'      => (string) $template['description'],
			'organiser_type'   => (string) $template['organiser_type'],
			'organiser_detail' => (string) $template['organiser_detail'],
			'content_language' => (string) $template['content_language'],
			'worship_links'    => (array) $template['worship_links'],
		);
	}

	/**
	 * Whether the plan contains at least one addition.
	 *
	 * @param array<string,mixed> $plan Planner result.
	 * @return bool
	 */
	private function worship_series_revision_has_additions( array $plan ) {
		foreach ( (array) ( $plan['actions'] ?? array() ) as $action ) {
			if ( 'add' === ( $action['action'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sanitize and validate one explicit addition template.
	 *
	 * Only title, description, organiser type, optional organiser names, one
	 * explicit content language and typed links are accepted. The organiser type
	 * must exist in the calendar taxonomy; organiser names go through the same
	 * calendar sanitisation as a normal event edit and both text fields must pass
	 * the shared room-address or credential check. No native access field is ever
	 * taken from a template, and the language is never inferred from a sibling.
	 *
	 * @param array<string,mixed> $raw Raw template.
	 * @return array<string,mixed>|WP_Error
	 */
	private function worship_series_revision_template( array $raw ) {
		$title = sanitize_text_field( (string) $raw['title'] );
		$title = trim( $title );
		if ( '' === $title ) {
			return $this->worship_series_revision_template_invalid_error( 'title' );
		}
		if ( mb_strlen( $title ) > self::REVISION_MAX_TITLE ) {
			return $this->worship_series_revision_length_error( 'title', self::REVISION_MAX_TITLE );
		}

		$description = wp_kses_post( (string) $raw['description'] );
		$description = trim( $description );
		if ( mb_strlen( $description ) > self::REVISION_MAX_DESCRIPTION ) {
			return $this->worship_series_revision_length_error( 'description', self::REVISION_MAX_DESCRIPTION );
		}

		$organiser_type = sanitize_key( (string) $raw['organiser_type'] );
		if ( '' === $organiser_type ) {
			return $this->worship_series_revision_template_invalid_error( 'organiser_type' );
		}
		if ( ! $this->worship_series_revision_organiser_type_exists( $organiser_type ) ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_organiser_unknown',
				__( 'The addition template names an organiser type that is not configured.', 'iarf-network' ),
				400,
				array( 'field' => 'new_slot_template.organiser_type' )
			);
		}

		if ( ! function_exists( 'iarf_cal_validate_content_language' ) || ! class_exists( 'IARF_Cal_Database' ) || ! method_exists( 'IARF_Cal_Database', 'normalize_organiser_names' ) ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_not_installed',
				__( 'The worship calendar is not available.', 'iarf-network' ),
				503
			);
		}

		$content_language = iarf_cal_validate_content_language( (string) $raw['content_language'] );
		if ( is_wp_error( $content_language ) ) {
			return $content_language;
		}
		if ( ! is_string( $content_language ) || '' === $content_language ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_template_invalid',
				__( 'The addition template must state the content language of the added occurrence explicitly.', 'iarf-network' ),
				400,
				array( 'field' => 'new_slot_template.content_language', 'reason' => 'content_language' )
			);
		}

		$organisers = IARF_Cal_Database::normalize_organiser_names( (string) ( $raw['organiser_detail'] ?? '' ) );
		$organiser_detail = IARF_Cal_Database::organisers_to_display( $organisers );
		if ( mb_strlen( $organiser_detail ) > 255 ) {
			return $this->worship_series_revision_length_error( 'organiser_detail', 255 );
		}

		$links = IARF_Cal_Worship_Query::normalize_write_links( $raw['worship_links'] );
		if ( is_wp_error( $links ) ) {
			return $links;
		}
		if ( array() === $links ) {
			return $this->worship_series_revision_template_invalid_error( 'worship_links' );
		}

		$template = array(
			'title'            => $title,
			'description'      => $description,
			'organiser_type'   => $organiser_type,
			'organiser_detail' => $organiser_detail,
			'organisers'       => IARF_Cal_Database::organisers_to_storage( $organisers ),
			'content_language' => $content_language,
			'worship_links'    => $links,
		);

		$public = $this->public_field_room_or_secret_error(
			array(
				'title'            => $template['title'],
				'description'      => $template['description'],
				'organiser_detail' => $template['organiser_detail'],
				'organisers'       => $organisers,
			)
		);
		if ( is_wp_error( $public ) ) {
			return $public;
		}

		return $template;
	}

	/**
	 * Whether one organiser type slug is configured.
	 *
	 * @param string $slug Organiser type slug.
	 * @return bool
	 */
	private function worship_series_revision_organiser_type_exists( $slug ) {
		if ( ! class_exists( 'IARF_Cal_Database' ) || ! method_exists( 'IARF_Cal_Database', 'get_organiser_types' ) ) {
			return false;
		}
		$types = IARF_Cal_Database::get_organiser_types();
		if ( ! is_array( $types ) ) {
			return false;
		}
		foreach ( $types as $type ) {
			$stored = is_object( $type ) ? ( $type->slug ?? null ) : ( is_array( $type ) ? ( $type['slug'] ?? null ) : null );
			if ( is_string( $stored ) && $stored === $slug ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Require one row to be movable or cancellable in this increment.
	 *
	 * @param array<string,mixed> $row Normalized native row.
	 * @return true|WP_Error
	 */
	private function worship_series_revision_changeable_row_error( array $row ) {
		$reason = '';
		if ( 'approved' !== $row['status'] ) {
			$reason = 'status';
		} elseif ( 0 !== $row['all_day'] ) {
			$reason = 'all_day';
		} elseif ( 0 !== $row['working_group_id'] ) {
			$reason = 'group';
		} elseif ( '' !== $row['allowed_users'] ) {
			$reason = 'allowed_users';
		} elseif ( '' !== $row['source_type'] || 0 !== $row['source_id'] || 0 !== $row['source_sub_id'] || '' !== $row['source_revision'] ) {
			$reason = 'source_owned';
		} elseif ( 0 !== $row['requires_registration'] || '' !== $row['registration_link'] || '' !== $row['registration_deadline'] ) {
			$reason = 'registration';
		}

		if ( '' === $reason ) {
			return true;
		}
		return $this->worship_series_revision_error(
			'iarf_cal_worship_series_revision_row_unsupported',
			__( 'This occurrence cannot be changed here: only a public-scope, approved, timed, source-free, non-registration occurrence can be moved or cancelled.', 'iarf-network' ),
			409,
			array( 'event_id' => (int) $row['event_id'], 'reason' => $reason )
		);
	}

	/**
	 * Build the checked raw link list for one existing occurrence.
	 *
	 * @param array<string,mixed> $row      Normalized row.
	 * @param array<string,mixed> $snapshot Native snapshot.
	 * @param string              $mode     Validation mode.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	private function worship_series_revision_row_links( array $row, array $snapshot, $mode ) {
		$links = $snapshot['relations'][ (int) $row['event_id'] ] ?? array();
		if ( array() === $links ) {
			return $this->worship_series_revision_error(
				'iarf_cal_worship_series_revision_links_required',
				__( 'The occurrence no longer retains a readable typed worship link.', 'iarf-network' ),
				409,
				array( 'event_id' => (int) $row['event_id'], 'mode' => (string) $mode )
			);
		}

		$raw = array();
		foreach ( $links as $link ) {
			$entry = array(
				'entity_id'   => (int) $link['entity_id'],
				'offering_id' => (string) $link['offering_id'],
			);
			if ( isset( $link['languages'] ) && is_array( $link['languages'] ) ) {
				$entry['languages'] = array_values( $link['languages'] );
			}
			$raw[] = $entry;
		}
		return $raw;
	}

	/**
	 * One exact overlap check for a proposed interval.
	 *
	 * The existing helper excludes exactly the target row for a move and nothing
	 * for an addition. Any conflict, or any incomplete check, blocks. The helper
	 * is never skipped when it is missing or fails.
	 *
	 * @param array<string,string>          $occurrence  Proposed occurrence.
	 * @param array<int,array<string,mixed>> $links      Validated links.
	 * @param int                           $category_id Worship category.
	 * @param int                           $excluded    Only row to exclude, or 0.
	 * @param string                        $local_date  Local date for reporting.
	 * @return array<string,mixed>|WP_Error|null Blocker, null when clean.
	 */
	private function worship_series_revision_overlap_blocker( array $occurrence, $links, $category_id, $excluded, $local_date ) {
		if ( ! class_exists( 'IARF_Cal_Worship_Series_Preview' ) || ! method_exists( 'IARF_Cal_Worship_Series_Preview', 'check_overlaps' ) ) {
			return $this->worship_series_revision_overlap_unavailable_error();
		}

		$result = IARF_Cal_Worship_Series_Preview::check_overlaps( array( $occurrence ), $links, (int) $category_id, (int) $excluded, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! is_array( $result ) || ! isset( $result['check'] ) || ! is_array( $result['check'] ) ) {
			return $this->worship_series_revision_overlap_unavailable_error();
		}
		$check = $result['check'];
		if ( 'complete' !== (string) ( $check['status'] ?? '' ) ) {
			if ( ! empty( $check['message'] ) ) {
				// The reason the check stopped, such as too many overlapping dates, is more useful than the generic text.
				return $this->worship_series_revision_error(
					'iarf_cal_worship_series_revision_overlap_check_unavailable',
					(string) $check['message'],
					503,
					array( 'retryable' => false, 'truncated' => ! empty( $check['truncated'] ) )
				);
			}
			return $this->worship_series_revision_overlap_unavailable_error();
		}
		$items = isset( $result['items'] ) && is_array( $result['items'] ) ? array_values( $result['items'] ) : array();
		if ( array() === $items ) {
			if ( true === ( $result['can_create'] ?? false ) ) {
				return null;
			}
			return $this->worship_series_revision_overlap_unavailable_error();
		}

		return $this->worship_series_revision_blocker(
			'iarf_cal_worship_series_revision_overlap_conflict',
			__( 'Another protected worship date already uses one of these typed links at an overlapping time. Nothing would be changed; review the reported dates first.', 'iarf-network' ),
			array(
				'event_id'   => $excluded > 0 ? (int) $excluded : null,
				'local_date' => (string) $local_date,
				'conflicts'  => $items,
				'check'      => array(
					'status'                 => (string) ( $check['status'] ?? '' ),
					'truncated'              => (bool) ( $check['truncated'] ?? false ),
					'reconciliation_unknown' => (bool) ( $check['reconciliation_unknown'] ?? false ),
					'scanned_events'         => (int) ( $check['scanned_events'] ?? 0 ),
				),
			)
		);
	}

	/**
	 * Detect conflicts the revision would newly introduce between its own dates.
	 *
	 * Pairs of intervals that already overlap before the revision are never a
	 * blanket failure. A pair that only overlaps in the proposed final state, and
	 * shares at least one typed link, is a new collision and blocks.
	 *
	 * @param array<string,mixed>            $plan          Planner result.
	 * @param array<string,mixed>            $snapshot      Native snapshot.
	 * @param array<int,array<string,mixed>> $template_links Reviewed addition links.
	 * @return array<string,mixed>|null Blocker, or null.
	 */
	private function worship_series_revision_pairwise_blocker( array $plan, array $snapshot, array $template_links ) {
		$current = array();
		foreach ( $snapshot['rows'] as $event_id => $row ) {
			$current[ (string) $event_id ] = array(
				'start' => $row['start_utc'],
				'end'   => $row['end_utc'],
				'keys'  => $this->worship_series_revision_link_keys( $snapshot['relations'][ (int) $event_id ] ?? array() ),
				'label' => array( 'event_id' => (int) $event_id, 'local_date' => '' ),
			);
		}

		$final = array();
		foreach ( $plan['actions'] as $action ) {
			$name = (string) $action['action'];
			$date = (string) $action['local_date'];
			if ( 'add' === $name ) {
				$key           = 'new:' . $date;
				$final[ $key ] = array(
					'start' => (string) $action['after_start_utc'],
					'end'   => (string) $action['after_end_utc'],
					'keys'  => $this->worship_series_revision_link_keys( $template_links ),
					'label' => array( 'event_id' => null, 'local_date' => $date ),
				);
				continue;
			}
			$event_id = (int) $action['event_id'];
			$key      = (string) $event_id;
			$final[ $key ] = array(
				'start' => 'update_time' === $name ? (string) $action['after_start_utc'] : (string) $current[ $key ]['start'],
				'end'   => 'update_time' === $name ? (string) $action['after_end_utc'] : (string) $current[ $key ]['end'],
				'keys'  => $current[ $key ]['keys'],
				'label' => array( 'event_id' => $event_id, 'local_date' => $date ),
			);
		}

		$known_pairs = array();
		foreach ( $this->worship_series_revision_overlap_pairs( $current ) as $pair ) {
			$known_pairs[ (string) $pair['pair'] ] = true;
		}
		$final_pairs = $this->worship_series_revision_overlap_pairs( $final, $known_pairs );

		if ( array() === $final_pairs ) {
			return null;
		}

		$reported = array();
		foreach ( array_slice( $final_pairs, 0, self::REVISION_MAX_BLOCKERS ) as $pair ) {
			unset( $pair['pair'] );
			$reported[] = $pair;
		}

		return $this->worship_series_revision_blocker(
			'iarf_cal_worship_series_revision_pairwise_overlap',
			__( 'This revision would introduce a new overlap between two of its own protected dates that share a typed link. Nothing would be changed.', 'iarf-network' ),
			array( 'conflicts' => $reported )
		);
	}

	/**
	 * Interval pairs that overlap and share at least one typed link.
	 *
	 * @param array<string,array<string,mixed>> $intervals Keyed intervals.
	 * @param array<string,bool>                $existing  Known pre-existing pairs.
	 * @return array<int,array<string,mixed>>
	 */
	private function worship_series_revision_overlap_pairs( array $intervals, array $existing = array() ) {
		$keys    = array_keys( $intervals );
		$count   = count( $keys );
		$pairs   = array();
		for ( $left = 0; $left < $count; $left++ ) {
			for ( $right = $left + 1; $right < $count; $right++ ) {
				$first  = $intervals[ $keys[ $left ] ];
				$second = $intervals[ $keys[ $right ] ];

				$shared = array_intersect( $first['keys'], $second['keys'] );
				if ( array() === $shared ) {
					continue;
				}
				if ( ! $this->worship_series_revision_intervals_collide( $first['start'], $first['end'], $second['start'], $second['end'] ) ) {
					continue;
				}

				$pair_ids = array( $keys[ $left ], $keys[ $right ] );
				sort( $pair_ids, SORT_STRING );
				$pair = implode( '|', $pair_ids );
				if ( isset( $existing[ $pair ] ) ) {
					continue;
				}
				$pairs[] = array(
					'pair'       => $pair,
					'left'       => $first['label'],
					'right'      => $second['label'],
					'links'      => array_values( $shared ),
					'left_utc'   => array( $first['start'], $first['end'] ),
					'right_utc'  => array( $second['start'], $second['end'] ),
				);
			}
		}
		return $pairs;
	}

	/**
	 * Whether two half-open UTC intervals collide, matching the preview helper.
	 *
	 * @param string $left_start  Left start.
	 * @param string $left_end    Left end.
	 * @param string $right_start Right start.
	 * @param string $right_end   Right end.
	 * @return bool
	 */
	private function worship_series_revision_intervals_collide( $left_start, $left_end, $right_start, $right_end ) {
		if ( $left_start === $right_start ) {
			return true;
		}
		return strcmp( $left_start, $right_end ) < 0 && strcmp( $right_start, $left_end ) < 0;
	}

	/**
	 * Stable typed-link identity set for overlap comparison.
	 *
	 * @param array<int,array<string,mixed>> $links Link rows.
	 * @return array<int,string>
	 */
	private function worship_series_revision_link_keys( $links ) {
		$keys = array();
		foreach ( (array) $links as $link ) {
			$entity   = (int) ( $link['entity_id'] ?? 0 );
			$offering = (string) ( $link['offering_id'] ?? '' );
			if ( $entity < 1 || '' === $offering ) {
				continue;
			}
			$keys[ $entity . ':' . $offering ] = $entity . ':' . $offering;
		}
		$keys = array_values( $keys );
		sort( $keys, SORT_STRING );
		return $keys;
	}

	/**
	 * Deterministic preview fingerprint.
	 *
	 * Bind the plan's own action-sensitive fingerprint, the caller revision, the
	 * checked native row identity and preserved-field digests, the normalized
	 * relation rows and the explicit addition template. Native start/end and
	 * status are included, so a concurrent native change invalidates the preview.
	 * No event text, URL or credential is returned anywhere; only this digest is.
	 *
	 * @param array<string,mixed>      $plan     Planner result.
	 * @param array<string,mixed>      $snapshot Checked snapshot.
	 * @param array<string,mixed>|null $template Normalized template or null.
	 * @param array<string,mixed>      $body     Validated body.
	 * @return string
	 */
	private function worship_series_revision_fingerprint( array $plan, array $snapshot, $template, array $body ) {
		$native = array();
		foreach ( $snapshot['rows'] as $event_id => $row ) {
			$native[] = array(
				'event_id'      => (int) $event_id,
				'start_utc'     => $row['start_utc'],
				'end_utc'       => $row['end_utc'],
				'zone'          => $row['zone'],
				'status'        => $row['status'],
				'recurrence_id' => $row['recurrence_id'],
				'event_type'    => $row['event_type'],
				'parent_id'     => (int) $row['parent_id'],
				'category_id'   => (int) $row['category_id'],
				'digest'        => $row['digest'],
			);
		}

		$relations = array();
		foreach ( $snapshot['relations'] as $event_id => $links ) {
			$relations[] = array(
				'event_id' => (int) $event_id,
				'links'    => $this->managed_relation_projection( $links ),
			);
		}

		$payload = array(
			'schema'            => self::REVISION_PREVIEW_SCHEMA,
			'recurrence_id'     => (string) $plan['recurrence_id'],
			'expected_revision' => (int) $body['expected_revision'],
			'effective_from'    => (string) $body['effective_from'],
			'plan_fingerprint'  => (string) $plan['fingerprint'],
			'native'            => $native,
			'relations'         => $relations,
			'template'          => null === $template ? null : array(
				'title'            => $template['title'],
				'description'      => $template['description'],
				'organiser_type'   => $template['organiser_type'],
				'organiser_detail' => $template['organiser_detail'],
				'organisers'       => $template['organisers'],
				'content_language' => $template['content_language'],
				'worship_links'    => $this->managed_relation_projection( $template['worship_links'] ),
			),
		);

		return 'sha256:' . hash( 'sha256', (string) $this->worship_series_revision_encode( $payload ) );
	}

	/**
	 * Safe per-date actions for the preview response.
	 *
	 * @param array<int,array<string,mixed>> $actions Planner actions.
	 * @return array<int,array<string,mixed>>
	 */
	private function worship_series_revision_safe_actions( array $actions ) {
		$safe = array();
		foreach ( $actions as $action ) {
			$entry = array(
				'action'     => (string) $action['action'],
				'local_date' => (string) $action['local_date'],
			);
			if ( isset( $action['event_id'] ) ) {
				$entry['event_id'] = (int) $action['event_id'];
			}
			foreach ( array( 'reason', 'before_start_utc', 'before_end_utc', 'after_start_utc', 'after_end_utc' ) as $field ) {
				if ( isset( $action[ $field ] ) ) {
					$entry[ $field ] = (string) $action[ $field ];
				}
			}
			$safe[] = $entry;
		}
		return $safe;
	}

	/**
	 * Apply every planned native action, then rewrite the header, inside one transaction.
	 *
	 * No notification, activity, email or tag write is performed. Existing rows
	 * only lose or gain the exact fields the action names.
	 *
	 * @param array<string,mixed> $header    Header read under the locks.
	 * @param array<string,mixed> $snapshot  Native snapshot read under the locks.
	 * @param array<string,mixed> $evaluated Evaluation result.
	 * @return array<string,mixed>|WP_Error Written identities.
	 */
	private function worship_series_revision_write( array $header, array $snapshot, array $evaluated ) {
		$plan            = $evaluated['plan'];
		$new_ids_by_date = array();
		$updated_ids     = array();
		$cancelled_ids   = array();

		foreach ( $plan['actions'] as $action ) {
			$local_date = (string) $action['local_date'];
			$name       = (string) $action['action'];

			if ( 'update_time' === $name ) {
				$updated = IARF_Cal_Database::update_event(
					(int) $action['event_id'],
					array(
						'start_date' => (string) $action['after_start_utc'],
						'end_date'   => (string) $action['after_end_utc'],
					)
				);
				if ( false === $updated || (int) $updated < 1 ) {
					return $this->worship_series_revision_failed_error( 'update_time:' . $local_date );
				}
				$updated_ids[] = (int) $action['event_id'];
				continue;
			}

			if ( 'cancel' === $name ) {
				// Report the cancellation as trashed, as the single-date cancel
				// path does, so personal reminders are suspended rather than
				// left active for a date the revision dropped.
				$updated = IARF_Cal_Database::update_event( (int) $action['event_id'], array( 'status' => 'trash' ), 'trashed' );
				if ( false === $updated || (int) $updated < 1 ) {
					return $this->worship_series_revision_failed_error( 'cancel:' . $local_date );
				}
				$cancelled_ids[] = (int) $action['event_id'];
				continue;
			}

			if ( 'add' === $name ) {
				$inserted = $this->worship_series_revision_insert_addition( $header, $evaluated, $action );
				if ( is_wp_error( $inserted ) ) {
					return $inserted;
				}
				$new_ids_by_date[ $local_date ] = (int) $inserted;
			}
		}

		$slots = $this->worship_series_revision_final_slots( $header, $snapshot, $plan, $new_ids_by_date );
		if ( is_wp_error( $slots ) ) {
			return $slots;
		}

		$record = IARF_Cal_Worship_Series_Storage::apply_revision(
			(string) $header['recurrence_id'],
			(int) $header['revision'],
			$plan['latest_revision'],
			$slots
		);
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		if (
			! is_array( $record )
			|| (int) ( $record['revision'] ?? 0 ) !== (int) $header['revision'] + 1
			|| ( $record['schedule'] ?? null ) !== $header['schedule']
			|| ( $record['latest_revision'] ?? null ) !== $plan['latest_revision']
			|| ( $record['slots'] ?? null ) !== $slots
		) {
			return $this->worship_series_revision_failed_error( 'revision_read_back' );
		}

		return array(
			'event_ids'       => $this->worship_series_revision_final_ids( $snapshot, $plan, $new_ids_by_date ),
			'new_ids_by_date' => $new_ids_by_date,
			'updated_ids'     => $updated_ids,
			'cancelled_ids'   => $cancelled_ids,
			'slots'           => $slots,
		);
	}

	/**
	 * Materialise one new occurrence from the reviewed template.
	 *
	 * @param array<string,mixed> $header    Managed header.
	 * @param array<string,mixed> $evaluated Evaluation result.
	 * @param array<string,mixed> $action    Plan add action.
	 * @return int|WP_Error New event ID.
	 */
	private function worship_series_revision_insert_addition( array $header, array $evaluated, array $action ) {
		$template    = $evaluated['template'];
		$links       = $evaluated['template_links'];
		$plan        = $evaluated['plan'];
		$rule        = (array) ( $plan['replacement_schedule']['rule'] ?? array() );
		$local_date  = (string) $action['local_date'];

		if ( ! is_array( $template ) || array() === $links ) {
			return $this->worship_series_revision_failed_error( 'addition_template:' . $local_date );
		}

		$data = array(
			'title'                  => $template['title'],
			'description'            => $template['description'],
			'category_id'            => (int) $evaluated['category_id'],
			'created_by'             => (int) get_current_user_id(),
			'status'                 => 'approved',
			'event_type'             => 'single',
			'parent_id'              => 0,
			'start_date'             => (string) $action['after_start_utc'],
			'end_date'               => (string) $action['after_end_utc'],
			'event_timezone'         => (string) $header['schedule']['zone'],
			'all_day'                => 0,
			'location_type'          => 'online',
			'location_detail'        => '',
			'online_link'            => '',
			'online_link_pending'    => 0,
			'override_link'          => '',
			'use_override_link'      => 0,
			'login_not_required'     => 0,
			'requires_registration'  => 0,
			'registration_link'      => '',
			'registration_deadline'  => null,
			'working_group_id'       => 0,
			'allowed_users'          => '',
			'source_type'            => '',
			'source_id'              => 0,
			'source_sub_id'          => 0,
			'source_revision'        => null,
			'organiser_type'         => $template['organiser_type'],
			'organiser_detail'       => $template['organiser_detail'],
			'organisers'             => $template['organisers'],
			'content_language'       => $template['content_language'],
			'recurrence_id'          => (string) $header['recurrence_id'],
			'recurrence_type'        => 'structured',
			'recurrence_end_type'    => isset( $rule['count'] ) ? 'after_occurrences' : 'on_date',
			'recurrence_end_date'    => isset( $rule['until'] ) ? (string) $rule['until'] : null,
			'recurrence_occurrences' => isset( $rule['count'] ) ? (int) $rule['count'] : null,
			'slug'                   => '',
		);

		$event_id = IARF_Cal_Database::insert_event( $data );
		if ( ! is_int( $event_id ) || $event_id < 1 ) {
			return $this->worship_series_revision_failed_error( 'add_insert:' . $local_date );
		}

		$slug = IARF_Cal_Database::generate_slug( (string) $template['title'], (int) $event_id );
		$slugged = IARF_Cal_Database::update_event( (int) $event_id, array( 'slug' => (string) $slug ) );
		if ( false === $slugged || (int) $slugged < 1 ) {
			return $this->worship_series_revision_failed_error( 'add_slug:' . $local_date );
		}

		$applied = IARF_Cal_Worship_Query::apply_write_links( (int) $event_id, $links );
		if ( is_wp_error( $applied ) ) {
			return $applied;
		}

		$stored = $this->worship_series_revision_read_relations( array( (int) $event_id ) );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		if ( count( $stored[ (int) $event_id ] ?? array() ) !== count( $links ) ) {
			return $this->worship_series_revision_failed_error( 'add_links:' . $local_date );
		}

		return (int) $event_id;
	}

	/**
	 * Build the complete replacement slot list for apply_revision().
	 *
	 * Existing slots keep their exact stored shape (including an optional planned
	 * pair), except the rows whose times this revision deliberately changed. New
	 * slots carry their planned pair and are never cancelled.
	 *
	 * @param array<string,mixed>  $header          Managed header.
	 * @param array<string,mixed>  $snapshot        Native snapshot.
	 * @param array<string,mixed>  $plan            Planner result.
	 * @param array<string,int>    $new_ids_by_date New event IDs.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	private function worship_series_revision_final_slots( array $header, array $snapshot, array $plan, array $new_ids_by_date ) {
		$stored_by_id = array();
		foreach ( $header['slots'] as $slot ) {
			$stored_by_id[ (int) $slot['event_id'] ] = $slot;
		}

		$planned = array();
		foreach ( (array) ( $plan['planned_baselines'] ?? array() ) as $baseline ) {
			$planned[ (string) $baseline['local_date'] ] = $baseline;
		}

		$slots    = array();
		$previous = '';
		foreach ( $plan['actions'] as $action ) {
			$local_date = (string) $action['local_date'];
			$event_id   = 'add' === $action['action']
				? (int) ( $new_ids_by_date[ $local_date ] ?? 0 )
				: (int) $action['event_id'];
			if ( $event_id < 1 ) {
				return $this->worship_series_revision_failed_error( 'slot_identity:' . $local_date );
			}

			$slot = array(
				'local_date' => $local_date,
				'event_id'   => $event_id,
				'cancelled'  => in_array( (string) $action['action'], array( 'cancel', 'keep_cancelled' ), true ),
			);

			if ( isset( $planned[ $local_date ] ) ) {
				$slot['planned_start_utc'] = (string) $planned[ $local_date ]['planned_start_utc'];
				$slot['planned_end_utc']   = (string) $planned[ $local_date ]['planned_end_utc'];
			} elseif ( isset( $stored_by_id[ $event_id ]['planned_start_utc'], $stored_by_id[ $event_id ]['planned_end_utc'] ) ) {
				$slot['planned_start_utc'] = (string) $stored_by_id[ $event_id ]['planned_start_utc'];
				$slot['planned_end_utc']   = (string) $stored_by_id[ $event_id ]['planned_end_utc'];
			}

			if ( '' !== $previous && strcmp( $previous, $local_date ) >= 0 ) {
				return $this->worship_series_revision_failed_error( 'slot_order:' . $local_date );
			}
			$previous = $local_date;
			$slots[]  = $slot;
		}

		if ( count( $slots ) !== count( $snapshot['rows'] ) + count( $new_ids_by_date ) ) {
			return $this->worship_series_revision_failed_error( 'slot_count' );
		}

		return $slots;
	}

	/**
	 * Final native IDs in date order.
	 *
	 * @param array<string,mixed> $snapshot        Native snapshot.
	 * @param array<string,mixed> $plan            Planner result.
	 * @param array<string,int>   $new_ids_by_date New event IDs.
	 * @return array<int,int>
	 */
	private function worship_series_revision_final_ids( array $snapshot, array $plan, array $new_ids_by_date ) {
		$ids = array();
		foreach ( $plan['actions'] as $action ) {
			$local_date = (string) $action['local_date'];
			$ids[]      = 'add' === $action['action']
				? (int) ( $new_ids_by_date[ $local_date ] ?? 0 )
				: (int) $action['event_id'];
		}
		return $ids;
	}

	/**
	 * IDs whose native state this revision changes or creates.
	 *
	 * @param array<string,mixed> $plan Planner result.
	 * @return array<int,int>
	 */
	private function worship_series_revision_changed_ids( array $plan ) {
		$ids = array();
		foreach ( $plan['actions'] as $action ) {
			if ( in_array( (string) $action['action'], array( 'update_time', 'cancel' ), true ) ) {
				$ids[] = (int) $action['event_id'];
			}
		}
		return $ids;
	}

	/**
	 * Verify the committed state is exactly the plan's expected state.
	 *
	 * @param string              $recurrence_id Series identity.
	 * @param array<string,mixed> $header        Header read before the write.
	 * @param array<string,mixed> $snapshot      Snapshot read before the write.
	 * @param array<string,mixed> $evaluated     Evaluation result.
	 * @param array<string,mixed> $written       Written identities.
	 * @return bool
	 */
	private function worship_series_revision_state_is_expected( $recurrence_id, array $header, array $snapshot, array $evaluated, array $written ) {
		$plan  = $evaluated['plan'];
		$fresh = $this->worship_series_revision_header( $recurrence_id );
		if ( is_wp_error( $fresh ) || ! is_array( $fresh ) ) {
			return false;
		}
		if ( (int) $fresh['revision'] !== (int) $header['revision'] + 1 ) {
			return false;
		}
		if ( ( $fresh['schedule'] ?? null ) !== $header['schedule'] ) {
			return false;
		}
		if ( ( $fresh['latest_revision'] ?? null ) !== $plan['latest_revision'] ) {
			return false;
		}
		if ( ( $fresh['slots'] ?? null ) !== $written['slots'] ) {
			return false;
		}

		$rows = $this->worship_series_revision_read_rows( $recurrence_id );
		if ( is_wp_error( $rows ) ) {
			return false;
		}
		if ( count( $rows ) >= self::REVISION_ROW_LIMIT ) {
			return false;
		}

		$by_id = array();
		foreach ( $rows as $raw ) {
			$id = (int) ( $raw['id'] ?? 0 );
			if ( $id < 1 || isset( $by_id[ $id ] ) ) {
				return false;
			}
			$by_id[ $id ] = $raw;
		}

		$expected_ids = array_map( 'intval', (array) $written['event_ids'] );
		$actual_ids   = array_keys( $by_id );
		$sorted_expected = $expected_ids;
		$sorted_actual   = $actual_ids;
		sort( $sorted_expected );
		sort( $sorted_actual );
		if ( $sorted_expected !== $sorted_actual ) {
			return false;
		}

		$relations = $this->worship_series_revision_read_relations( $expected_ids );
		if ( is_wp_error( $relations ) ) {
			return false;
		}

		$zone = (string) $snapshot['zone'];
		foreach ( $plan['actions'] as $action ) {
			$local_date = (string) $action['local_date'];
			$name       = (string) $action['action'];
			$event_id   = 'add' === $name
				? (int) ( $written['new_ids_by_date'][ $local_date ] ?? 0 )
				: (int) $action['event_id'];

			$row = $by_id[ $event_id ] ?? null;
			if ( ! is_array( $row ) ) {
				return false;
			}

			$start  = trim( (string) ( $row['start_date'] ?? '' ) );
			$end    = trim( (string) ( $row['end_date'] ?? '' ) );
			$status = trim( (string) ( $row['status'] ?? '' ) );

			if ( 'update_time' === $name ) {
				if ( $start !== (string) $action['after_start_utc'] || $end !== (string) $action['after_end_utc'] ) {
					return false;
				}
				if ( $status !== (string) $snapshot['rows'][ $event_id ]['status'] ) {
					return false;
				}
				if ( $this->worship_series_revision_row_projection_digest( $row ) !== $snapshot['rows'][ $event_id ]['digest'] ) {
					return false;
				}
			} elseif ( 'cancel' === $name ) {
				if ( 'trash' !== $status ) {
					return false;
				}
				if ( $start !== (string) $snapshot['rows'][ $event_id ]['start_utc'] || $end !== (string) $snapshot['rows'][ $event_id ]['end_utc'] ) {
					return false;
				}
				if ( $this->worship_series_revision_row_projection_digest( $row ) !== $snapshot['rows'][ $event_id ]['digest'] ) {
					return false;
				}
			} elseif ( 'add' === $name ) {
				if ( $start !== (string) $action['after_start_utc'] || $end !== (string) $action['after_end_utc'] || 'approved' !== $status ) {
					return false;
				}
				if ( ! $this->worship_series_revision_addition_row_matches( $row, $evaluated, $zone ) ) {
					return false;
				}
			} else {
				$original = $snapshot['rows'][ $event_id ] ?? null;
				if ( ! is_array( $original ) ) {
					return false;
				}
				if ( $start !== $original['start_utc'] || $end !== $original['end_utc'] || $status !== $original['status'] ) {
					return false;
				}
				if ( $this->worship_series_revision_row_projection_digest( $row ) !== $original['digest'] ) {
					return false;
				}
			}

			$expected_links = 'add' === $name
				? $this->managed_relation_projection( $evaluated['template_links'] )
				: $this->managed_relation_projection( $snapshot['relations'][ $event_id ] ?? array() );
			if ( $this->managed_relation_projection( $relations[ $event_id ] ?? array() ) !== $expected_links ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Verify the pre-write state is intact after a claimed rollback.
	 *
	 * @param string              $recurrence_id Series identity.
	 * @param array<string,mixed> $header        Header read before the write.
	 * @param array<string,mixed> $snapshot      Snapshot read before the write.
	 * @return bool
	 */
	private function worship_series_revision_state_is_original( $recurrence_id, array $header, array $snapshot ) {
		$fresh = $this->worship_series_revision_header( $recurrence_id );
		if ( is_wp_error( $fresh ) || ! is_array( $fresh ) ) {
			return false;
		}
		if ( (int) $fresh['revision'] !== (int) $header['revision'] ) {
			return false;
		}
		if ( ( $fresh['schedule'] ?? null ) !== $header['schedule'] ) {
			return false;
		}
		if ( ( $fresh['latest_revision'] ?? null ) !== ( $header['latest_revision'] ?? null ) ) {
			return false;
		}
		if ( ( $fresh['slots'] ?? null ) !== array_values( $header['slots'] ) ) {
			return false;
		}

		$rows = $this->worship_series_revision_read_rows( $recurrence_id );
		if ( is_wp_error( $rows ) ) {
			return false;
		}
		$by_id = array();
		foreach ( $rows as $raw ) {
			$by_id[ (int) ( $raw['id'] ?? 0 ) ] = $raw;
		}
		$expected = array_keys( $snapshot['rows'] );
		$actual   = array_keys( $by_id );
		sort( $expected );
		sort( $actual );
		if ( $expected !== $actual ) {
			return false;
		}

		$relations = $this->worship_series_revision_read_relations( $expected );
		if ( is_wp_error( $relations ) ) {
			return false;
		}

		foreach ( $snapshot['rows'] as $event_id => $row ) {
			$raw = $by_id[ $event_id ] ?? null;
			if ( ! is_array( $raw ) ) {
				return false;
			}
			if ( trim( (string) ( $raw['start_date'] ?? '' ) ) !== $row['start_utc'] ) {
				return false;
			}
			if ( trim( (string) ( $raw['end_date'] ?? '' ) ) !== $row['end_utc'] ) {
				return false;
			}
			if ( trim( (string) ( $raw['status'] ?? '' ) ) !== $row['status'] ) {
				return false;
			}
			if ( $this->worship_series_revision_row_projection_digest( $raw ) !== $row['digest'] ) {
				return false;
			}
			if ( $this->managed_relation_projection( $relations[ $event_id ] ?? array() ) !== $this->managed_relation_projection( $snapshot['relations'][ $event_id ] ?? array() ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Digest one raw row through the same preserved-field projection.
	 *
	 * @param array<string,mixed> $raw Raw row.
	 * @return string
	 */
	private function worship_series_revision_row_projection_digest( array $raw ) {
		$row = array(
			'title'                  => (string) ( $raw['title'] ?? '' ),
			'description'            => (string) ( $raw['description'] ?? '' ),
			'zone'                   => trim( (string) ( $raw['event_timezone'] ?? '' ) ),
			'recurrence_id'          => trim( (string) ( $raw['recurrence_id'] ?? '' ) ),
			'event_type'             => trim( (string) ( $raw['event_type'] ?? '' ) ),
			'parent_id'              => (int) ( $raw['parent_id'] ?? 0 ),
			'category_id'            => (int) ( $raw['category_id'] ?? 0 ),
			'all_day'                => (int) ( $raw['all_day'] ?? 0 ),
			'working_group_id'       => (int) ( $raw['working_group_id'] ?? 0 ),
			'allowed_users'          => trim( (string) ( $raw['allowed_users'] ?? '' ) ),
			'source_type'            => trim( (string) ( $raw['source_type'] ?? '' ) ),
			'source_id'              => (int) ( $raw['source_id'] ?? 0 ),
			'source_sub_id'          => (int) ( $raw['source_sub_id'] ?? 0 ),
			'source_revision'        => trim( (string) ( $raw['source_revision'] ?? '' ) ),
			'requires_registration'  => (int) ( $raw['requires_registration'] ?? 0 ),
			'registration_link'      => trim( (string) ( $raw['registration_link'] ?? '' ) ),
			'registration_deadline'  => trim( (string) ( $raw['registration_deadline'] ?? '' ) ),
			'online_link'            => (string) ( $raw['online_link'] ?? '' ),
			'override_link'          => (string) ( $raw['override_link'] ?? '' ),
			'use_override_link'      => (int) ( $raw['use_override_link'] ?? 0 ),
			'organiser_type'         => trim( (string) ( $raw['organiser_type'] ?? '' ) ),
			'organiser_detail'       => (string) ( $raw['organiser_detail'] ?? '' ),
			'organisers'             => (string) ( $raw['organisers'] ?? '' ),
			'location_type'          => trim( (string) ( $raw['location_type'] ?? '' ) ),
			'location_detail'        => (string) ( $raw['location_detail'] ?? '' ),
			'contact_person'         => (string) ( $raw['contact_person'] ?? '' ),
			'read_more_link'         => (string) ( $raw['read_more_link'] ?? '' ),
			'course_link'            => (string) ( $raw['course_link'] ?? '' ),
			'image_url'              => (string) ( $raw['image_url'] ?? '' ),
			'video_url'              => (string) ( $raw['video_url'] ?? '' ),
			'recurrence_type'        => (string) ( $raw['recurrence_type'] ?? '' ),
			'recurrence_end_type'    => (string) ( $raw['recurrence_end_type'] ?? '' ),
			'recurrence_end_date'    => (string) ( $raw['recurrence_end_date'] ?? '' ),
			'recurrence_occurrences' => null === ( $raw['recurrence_occurrences'] ?? null ) ? null : (int) $raw['recurrence_occurrences'],
			'slug'                   => (string) ( $raw['slug'] ?? '' ),
			'content_language'       => (string) ( $raw['content_language'] ?? '' ),
		);
		return 'sha256:' . hash( 'sha256', (string) $this->worship_series_revision_encode( $row ) );
	}

	/**
	 * Whether one freshly committed addition carries exactly the reviewed row shape.
	 *
	 * @param array<string,mixed> $raw       Raw native row.
	 * @param array<string,mixed> $evaluated Evaluation result.
	 * @param string              $zone      Series zone.
	 * @return bool
	 */
	private function worship_series_revision_addition_row_matches( array $raw, array $evaluated, $zone ) {
		$template = $evaluated['template'];
		$checks   = array(
			'title'                 => $template['title'],
			'description'           => $template['description'],
			'organiser_type'        => $template['organiser_type'],
			'organiser_detail'      => $template['organiser_detail'],
			'organisers'            => $template['organisers'],
			'content_language'      => $template['content_language'],
			'category_id'           => (int) $evaluated['category_id'],
			'event_timezone'        => (string) $zone,
			'event_type'            => 'single',
			'parent_id'             => 0,
			'status'                => 'approved',
			'all_day'               => 0,
			'working_group_id'      => 0,
			'allowed_users'         => '',
			'source_type'           => '',
			'source_id'             => 0,
			'source_sub_id'         => 0,
			'requires_registration' => 0,
			'online_link'           => '',
			'override_link'         => '',
			'use_override_link'     => 0,
			'location_type'         => 'online',
			'created_by'            => (int) get_current_user_id(),
		);

		foreach ( $checks as $field => $expected ) {
			if ( ! array_key_exists( $field, $raw ) ) {
				return false;
			}
			$actual = is_string( $expected )
				? (string) $raw[ $field ]
				: (int) $raw[ $field ];
			if ( $actual !== $expected ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Count relation rows in a normalized relation map.
	 *
	 * @param array<int,array<int,array<string,mixed>>> $relations Relation map.
	 * @return int
	 */
	private function worship_series_revision_relation_count( array $relations ) {
		$count = 0;
		foreach ( $relations as $links ) {
			$count += count( (array) $links );
		}
		return $count;
	}

	/**
	 * Bounded success response for one applied revision.
	 *
	 * @param array<string,mixed>               $header          Header read before the write.
	 * @param array<string,mixed>               $evaluated       Evaluation result.
	 * @param array<string,mixed>               $written         Written identities.
	 * @param array<int,array<string,mixed>>     $relation_failures Relation effect failures.
	 * @param array<int,array<string,mixed>>     $event_failures  Event effect failures.
	 * @return WP_REST_Response
	 */
	private function worship_series_revision_success( array $header, array $evaluated, array $written, $relation_failures, $event_failures ) {
		$actions = $this->worship_series_revision_safe_actions( $evaluated['plan']['actions'] );
		foreach ( $actions as $index => $action ) {
			if ( 'add' === $action['action'] ) {
				$actions[ $index ]['event_id'] = (int) ( $written['new_ids_by_date'][ $action['local_date'] ] ?? 0 );
			}
		}

		$data = array(
			'applied'            => true,
			'recurrence_id'      => (string) $header['recurrence_id'],
			'previous_revision'  => (int) $header['revision'],
			'revision'           => (int) $header['revision'] + 1,
			'effective_from'     => (string) $evaluated['plan']['effective_from'],
			'fingerprint'        => (string) $evaluated['plan']['fingerprint'],
			'preview_fingerprint' => (string) $evaluated['preview_fingerprint'],
			'counts'             => $evaluated['plan']['counts'],
			'actions'            => $actions,
			'event_ids'          => array_map( 'intval', (array) $written['event_ids'] ),
			'added_event_ids'    => array_values( array_map( 'intval', (array) $written['new_ids_by_date'] ) ),
			'updated_event_ids'  => array_map( 'intval', (array) $written['updated_ids'] ),
			'cancelled_event_ids' => array_map( 'intval', (array) $written['cancelled_ids'] ),
			'notifications_sent' => false,
		);
		if ( ! empty( $relation_failures ) ) {
			$data['relation_effect_failures'] = $relation_failures;
		}
		if ( ! empty( $event_failures ) ) {
			$data['projection_effect_failures'] = $event_failures;
		}

		$response = new WP_REST_Response( $data, 200 );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private' );
		return $response;
	}

	/**
	 * Stale header revision.
	 *
	 * @param int $current_revision Revision actually stored.
	 * @return WP_Error
	 */
	private function worship_series_revision_conflict_error( $current_revision ) {
		return $this->worship_series_revision_error(
			'iarf_cal_worship_series_revision_conflict',
			__( 'The managed series changed; read it again before previewing or applying a revision.', 'iarf-network' ),
			409,
			array( 'current_revision' => (int) $current_revision, 'worship_series' => array( 'revision' => (int) $current_revision ) )
		);
	}

	/**
	 * The reviewed plan no longer matches the current state.
	 *
	 * The freshly recomputed fingerprint is deliberately not returned: handing it
	 * back would let a caller apply a plan it never reviewed. A new
	 * `/revision-preview` call is the only way to obtain a usable fingerprint.
	 *
	 * @return WP_Error
	 */
	private function worship_series_revision_stale_preview_error() {
		return $this->worship_series_revision_error(
			'iarf_cal_worship_series_revision_preview_stale',
			__( 'The series, its native occurrences, their links or the reviewed addition template changed since the preview. Preview again before applying; nothing was changed.', 'iarf-network' ),
			409,
			array( 'retryable' => true )
		);
	}

	/**
	 * Apply refused by a preview blocker; nothing was written.
	 *
	 * @param array<string,mixed> $evaluated Evaluation result.
	 * @return WP_Error
	 */
	private function worship_series_revision_blocked_error( array $evaluated ) {
		$blocker = (array) $evaluated['blocker'];
		$data    = array(
			'status'       => 409,
			'retryable'    => false,
			'committed'    => false,
			'blocker'      => $blocker,
			'blockers'     => $evaluated['blockers'],
			'blocker_count' => count( $evaluated['blockers'] ),
		);
		return new WP_Error(
			(string) ( $blocker['code'] ?? 'iarf_cal_worship_series_revision_blocked' ),
			(string) ( $blocker['message'] ?? __( 'This revision cannot be applied safely. Nothing was changed.', 'iarf-network' ) ),
			$data
		);
	}

	/**
	 * A write step failed and the transaction will be rolled back.
	 *
	 * @param string $step Internal step name.
	 * @return WP_Error
	 */
	private function worship_series_revision_failed_error( $step ) {
		return new WP_Error(
			'iarf_cal_worship_series_revision_failed',
			__( 'The series revision failed and will be rolled back. Nothing is kept.', 'iarf-network' ),
			array( 'status' => 503, 'committed' => false, 'step' => (string) $step )
		);
	}

	/**
	 * A confirmed or verified non-commit.
	 *
	 * @param bool $retryable Whether a fresh preview may be attempted.
	 * @return WP_Error
	 */
	private function worship_series_revision_not_committed_error( $retryable ) {
		return new WP_Error(
			'iarf_cal_worship_series_revision_commit_failed',
			__( 'The series revision could not be committed. Nothing was kept.', 'iarf-network' ),
			array( 'status' => 503, 'committed' => false, 'rolled_back' => true, 'retryable' => (bool) $retryable )
		);
	}

	/**
	 * Unknown outcome with bounded identities and no deferred effects.
	 *
	 * @param string          $recurrence_id Series identity.
	 * @param array<int,int>  $event_ids     Bounded known identities.
	 * @param string          $reason        Internal reason code.
	 * @return WP_Error
	 */
	private function worship_series_revision_recovery_error( $recurrence_id, $event_ids, $reason ) {
		$event_ids = array_values( array_map( 'intval', array_filter( (array) $event_ids, 'is_scalar' ) ) );
		return new WP_Error(
			'iarf_cal_worship_series_revision_recovery_required',
			__( 'The series revision outcome could not be confirmed. Inspect the reported series before retrying; nothing is retried automatically.', 'iarf-network' ),
			array(
				'status'            => 503,
				'retryable'         => false,
				'recovery_required' => true,
				'committed'         => null,
				'reason'            => (string) $reason,
				'worship_series'    => array(
					'recurrence_id' => (string) $recurrence_id,
					'event_ids'     => $event_ids,
					'event_count'   => count( $event_ids ),
				),
			)
		);
	}

	/**
	 * One stable refusal with bounded extra data.
	 *
	 * @param string              $code    Stable error code.
	 * @param string              $message Message.
	 * @param int                 $status  HTTP status.
	 * @param array<string,mixed> $data    Extra data.
	 * @return WP_Error
	 */
	private function worship_series_revision_error( $code, $message, $status, array $data = array() ) {
		return new WP_Error( $code, $message, array_merge( array( 'status' => (int) $status ), $data ) );
	}

	/**
	 * The reviewed native set cannot be read safely.
	 *
	 * @return WP_Error
	 */
	private function worship_series_revision_native_unavailable_error() {
		return $this->worship_series_revision_error(
			'iarf_cal_worship_series_revision_native_unavailable',
			__( 'The native occurrences of this series could not be read safely, so no revision plan is available.', 'iarf-network' ),
			503,
			array( 'retryable' => true )
		);
	}

	/**
	 * The relation rows cannot be read safely.
	 *
	 * @return WP_Error
	 */
	private function worship_series_revision_relation_unavailable_error() {
		return $this->worship_series_revision_error(
			'iarf_cal_worship_series_revision_relation_unavailable',
			__( 'The typed worship links of this series could not be read safely, so no revision plan is available.', 'iarf-network' ),
			503,
			array( 'retryable' => true )
		);
	}

	/**
	 * The overlap check could not complete.
	 *
	 * @return WP_Error
	 */
	private function worship_series_revision_overlap_unavailable_error() {
		return $this->worship_series_revision_error(
			'iarf_cal_worship_series_revision_overlap_check_unavailable',
			__( 'Existing worship dates could not be checked safely, so no revision decision is available.', 'iarf-network' ),
			503,
			array( 'retryable' => true )
		);
	}

	/**
	 * One unsupported native row.
	 *
	 * @param array<string,mixed> $row    Normalized row.
	 * @param string              $reason Internal reason code.
	 * @return WP_Error
	 */
	private function worship_series_revision_row_error( array $row, $reason ) {
		return $this->worship_series_revision_error(
			'iarf_cal_worship_series_revision_native_invalid',
			__( 'A native occurrence of this series is not a valid managed occurrence in its stored series. Nothing was changed.', 'iarf-network' ),
			409,
			array(
				'event_id'      => (int) $row['event_id'],
				'recurrence_id' => (string) $row['recurrence_id'],
				'reason'        => (string) $reason,
			)
		);
	}

	/**
	 * Invalid addition template payload.
	 *
	 * @param string $reason Internal reason code.
	 * @param string $field  Optional field name.
	 * @return WP_Error
	 */
	private function worship_series_revision_template_invalid_error( $reason, $field = '' ) {
		$data = array( 'field' => '' !== $field ? 'new_slot_template.' . $field : 'new_slot_template', 'reason' => (string) $reason );
		return $this->worship_series_revision_error(
			'iarf_cal_worship_series_revision_template_invalid',
			__( 'The addition template is not a complete reviewed occurrence: supply a title, a description, a configured organiser type, an explicit content language and at least one published eligible worship link.', 'iarf-network' ),
			400,
			$data
		);
	}

	/**
	 * A text of an added date that is longer than its column allows. The columns count characters.
	 *
	 * @param string $field Template field name.
	 * @param int    $limit Maximum number of characters.
	 * @return WP_Error
	 */
	private function worship_series_revision_length_error( $field, $limit ) {
		$messages = array(
			'title'            => __( 'The title of an added date is longer than %s characters.', 'iarf-network' ),
			'description'      => __( 'The description of an added date is longer than %s characters.', 'iarf-network' ),
			'organiser_detail' => __( 'The organiser of an added date is longer than %s characters.', 'iarf-network' ),
		);
		return $this->worship_series_revision_error(
			'iarf_cal_worship_series_revision_template_invalid',
			sprintf( $messages[ $field ], number_format_i18n( $limit ) ),
			400,
			array( 'field' => 'new_slot_template.' . $field, 'reason' => $field )
		);
	}

	/**
	 * Whether one check error means the check itself was unavailable.
	 *
	 * @param WP_Error $error Check error.
	 * @return bool
	 */
	private function worship_series_revision_error_is_unavailable( $error ) {
		$data = (array) $error->get_error_data();
		return (int) ( $data['status'] ?? 0 ) >= 500;
	}

	/**
	 * Turn one check error into a preview blocker without leaking its data.
	 *
	 * @param WP_Error            $error      Check error.
	 * @param array<string,mixed> $row        Normalized row.
	 * @param string              $local_date Slot date.
	 * @return array<string,mixed>
	 */
	private function worship_series_revision_blocker_from_error( $error, array $row, $local_date ) {
		$data = (array) $error->get_error_data();
		unset( $data['status'] );
		return $this->worship_series_revision_blocker(
			(string) $error->get_error_code(),
			(string) $error->get_error_message(),
			array_merge(
				$data,
				array(
					'event_id'   => (int) $row['event_id'],
					'local_date' => (string) $local_date,
				)
			)
		);
	}

	/**
	 * One preview blocker.
	 *
	 * @param string              $code    Stable code.
	 * @param string              $message Message.
	 * @param array<string,mixed> $data    Extra data.
	 * @return array<string,mixed>
	 */
	private function worship_series_revision_blocker( $code, $message, array $data = array() ) {
		return array_merge(
			array(
				'code'    => (string) $code,
				'message' => (string) $message,
				'status'  => 409,
			),
			$data
		);
	}

	/**
	 * One deterministic JSON encoding for fingerprints.
	 *
	 * @param mixed $value Value.
	 * @return string|null
	 */
	private function worship_series_revision_encode( $value ) {
		$json = function_exists( 'wp_json_encode' )
			? wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
			: json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return is_string( $json ) ? $json : null;
	}
}
