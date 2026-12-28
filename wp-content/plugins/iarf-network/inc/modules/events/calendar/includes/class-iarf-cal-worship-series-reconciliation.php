<?php
/**
 * Pure reconciliation planner for one future revision of a managed series.
 *
 * The planner answers one question only: given the immutable managed header,
 * the exact native rows it points at, and a replacement canonical schedule,
 * which future dates and times change? It never writes, never reads a clock,
 * a database, an option, a post or a request, and it never deletes anything.
 *
 * Scope and chosen contract:
 *
 * - Existing series identity, slot dates, event IDs, native rows and the
 *   original stored schedule stay in place. The output is a compact list of
 *   keep, preserve_exception, update_time, cancel, add and keep_cancelled
 *   actions for a coordinator to apply under its own lock and transaction.
 * - Slots are compared by local civil date and UTC instants only. Titles,
 *   descriptions, contacts, links and credentials are never read, compared,
 *   echoed or fingerprinted.
 * - Any historical or already-started slot is frozen: it is kept exactly as it
 *   is, even when its local date is on or after the cutoff, and a replacement
 *   that omits it does not cancel it.
 * - A retained active date keeps its native ID. Its start and end are moved to
 *   the replacement times only when the original baseline occurrence agrees
 *   exactly with the native UTC times (the uncorrected case). A corrected
 *   per-occurrence exception, or a date the original baseline does not
 *   explain, is retained with an explicit preserve_exception action.
 * - A removed future active date becomes a cancellation marker. An existing
 *   cancelled slot stays cancelled even when the replacement wants that date;
 *   there is no automatic restore.
 * - A replacement date is added only where no original slot ever existed, and
 *   only when its start is strictly after the supplied now_utc.
 * - The union of existing and added slots may not exceed 100 dates or reach
 *   beyond ten civil years from the original anchor date. Exceeding either cap
 *   is an error, never a silent truncation of history.
 *
 * Baseline and repeat revisions:
 *
 * - The original stored `schedule` stays the baseline for every slot that has
 *   no stored expected times. A slot that carries an optional
 *   `planned_start_utc`/`planned_end_utc` pair is compared against that pair
 *   instead, so a second deliberate schedule change for an already-revised
 *   slot is possible while an individually corrected slot stays an exception.
 * - The optional header `latest_revision` wrapper (`effective_from` plus the
 *   replacement rule, first start, first end and zone) is validated and
 *   carried into the fingerprint. It never replaces the original schedule and
 *   it never supplies a baseline.
 * - The replacement schedule always comes from the caller and is re-planned
 *   here, so an occurrence list that disagrees with its rule is impossible.
 *
 * Executor contract (not implemented in this class):
 *
 * - The caller must hold the series lock, one transaction and the usual
 *   publication lock, and must re-read the header at the reported revision.
 * - The caller must verify, against the native rows it is about to touch, the
 *   source ownership, registration state (required flag, links, deadline),
 *   category, working group, content language, allowed users, publication or
 *   all-day policy, and overlap with other events and managed series. This
 *   planner checks identity, dates and times only.
 * - The caller applies exactly the returned actions to exactly the returned
 *   event IDs, and creates a new occurrence only from an explicit, reviewed
 *   occurrence payload. Cloning an arbitrary existing row is not permitted.
 * - After the native writes, the caller persists the new metadata through
 *   IARF_Cal_Worship_Series_Storage::apply_revision() with the returned
 *   `latest_revision` and a slot list whose existing slots keep their IDs,
 *   dates and cancellation markers and whose revised or added slots carry the
 *   returned `planned_baselines` times.
 *
 * The fingerprint is a deterministic digest of the header revision, the
 * revision metadata, relevant native fields and replacement plan. It is a
 * consistency check, not authorization and not a lease: the caller must still
 * hold the series lock and recompute the plan against the freshest rows before
 * writing.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class IARF_Cal_Worship_Series_Reconciliation {

	/** Canonical fingerprint payload version. */
	const SCHEMA_VERSION = 2;

	/** Maximum existing plus added local dates after reconciliation. */
	const MAX_SLOTS = 100;

	/** Maximum retained horizon, in civil years after the original anchor. */
	const HORIZON_YEARS = 10;

	/** Native status that represents a cancelled managed occurrence. */
	const CANCELLED_STATUS = 'trash';

	/**
	 * The only native status of a retained, active managed occurrence.
	 *
	 * A managed series occurrence is approved or trash. Pending, private,
	 * archived, draft or any other value is a consistency problem, not a state
	 * this planner may reinterpret, so an unexpected status fails closed.
	 */
	const ACTIVE_STATUSES = array( 'approved' );

	/** Prefix of the returned SHA-256 fingerprint. */
	const FINGERPRINT_PREFIX = 'sha256:';

	/** Allowed keys of the stored schedule wrapper. */
	const SCHEDULE_KEYS = array( 'rule', 'first_start_local', 'first_end_local', 'zone' );

	/** Allowed keys of one stored slot. */
	const SLOT_KEYS = array( 'local_date', 'event_id', 'cancelled' );

	/** Allowed keys of one stored slot that carries an expected time pair. */
	const PLANNED_SLOT_KEYS = array( 'local_date', 'event_id', 'cancelled', 'planned_start_utc', 'planned_end_utc' );

	/** Allowed keys of the optional stored latest-revision wrapper. */
	const LATEST_REVISION_KEYS = array( 'effective_from', 'rule', 'first_start_local', 'first_end_local', 'zone' );

	/** Native fields that are read, validated and fingerprinted. */
	const NATIVE_KEYS = array( 'start_utc', 'end_utc', 'zone', 'status', 'recurrence_id', 'event_type', 'parent_id' );

	/** Allowed keys of the replacement schedule wrapper. */
	const REPLACEMENT_KEYS = array( 'rule', 'first_start_local', 'first_end_local', 'zone' );

	/**
	 * Plan one reconciliation without changing anything.
	 *
	 * Input shape:
	 *
	 * - `header`: the decoded managed header from the series store, at least
	 *   `recurrence_id`, `revision`, `schedule` and `slots`. An optional
	 *   `latest_revision` wrapper and optional per-slot `planned_start_utc` /
	 *   `planned_end_utc` pairs are validated and used as described above. An
	 *   explicit null `latest_revision` is treated as absent.
	 *   Extra header keys such as timestamps are ignored.
	 * - `native`: native snapshot rows keyed by event ID. Each row carries
	 *   `start_utc`, `end_utc`, `zone`, `status`, `recurrence_id`,
	 *   `event_type` and `parent_id`. Extra columns, including titles and
	 *   descriptions, are ignored and never returned.
	 * - `replacement`: a canonical planner schedule wrapper with `rule`,
	 *   `first_start_local`, `first_end_local` and an optional `zone` that must
	 *   equal the header zone. Its occurrences are always derived here with
	 *   IARF_Cal_Worship_Recurrence::plan(), so a caller cannot supply an
	 *   occurrence list that disagrees with its rule.
	 * - `effective_from`: local `Y-m-d` cutoff for revisions. It may not
	 *   precede the stored `latest_revision.effective_from`.
	 * - `now_utc`: explicit `Y-m-d H:i:s` UTC instant used only to freeze
	 *   started occurrences and reject past additions.
	 * - `expected_fingerprint`: optional previous fingerprint. A mismatch is a
	 *   stale-input error; a match is not permission to write.
	 *
	 * Returned executor inputs: `replacement_schedule` is the normalized
	 * four-key replacement schedule, `latest_revision` is the same plus
	 * `effective_from` (exactly what apply_revision() persists), and
	 * `planned_baselines` lists the expected UTC times only for dates whose
	 * expected time changes (`update_time`) or that are new (`add`). Every
	 * other action leaves its stored slot, planned pair and marker untouched,
	 * and no expected baseline is ever derived from the current native times.
	 *
	 * Caller checks: only the fields in NATIVE_KEYS are read. The executor must
	 * separately verify any native source ownership (`source_type`, `source_id`,
	 * `source_sub_id`, `source_revision`), registration state (required flag,
	 * link, deadline), category, working group, content language, allowed users
	 * and all-day or publication policy it depends on. This planner preserves
	 * every native row and does not rewrite those fields; it neither authorizes
	 * a move nor proves that the native row still belongs to the series beyond
	 * the checked identity and date fields.
	 *
	 * Fingerprint scope: the digest deliberately excludes `now_utc`. Advancing
	 * the wall clock without crossing a freeze or future-start boundary leaves
	 * it, and the actions, unchanged. Freshness is still the caller's lock and
	 * revision check, never a fingerprint match.
	 *
	 * @param array<string,mixed> $input Caller input.
	 * @return array<string,mixed>|WP_Error Deterministic plan or a stable error.
	 */
	public static function plan( array $input ): array|WP_Error {
		if ( ! class_exists( 'IARF_Cal_Worship_Recurrence' ) ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_recurrence_unavailable',
				__( 'The worship recurrence planner is not available.', 'iarf-network' ),
				503
			);
		}

		$effective_from = self::parse_local_date(
			$input['effective_from'] ?? null,
			'iarf_cal_worship_series_reconciliation_effective_from_invalid',
			__( 'effective date', 'iarf-network' )
		);
		if ( is_wp_error( $effective_from ) ) {
			return $effective_from;
		}

		$now_utc = self::parse_utc_date_time(
			$input['now_utc'] ?? null,
			'iarf_cal_worship_series_reconciliation_now_invalid',
			__( 'current UTC time', 'iarf-network' )
		);
		if ( is_wp_error( $now_utc ) ) {
			return $now_utc;
		}

		$header = $input['header'] ?? null;
		if ( ! is_array( $header ) || array() === $header || array_is_list( $header ) ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_header_invalid',
				__( 'The managed series header is not valid.', 'iarf-network' ),
				400
			);
		}

		$recurrence_id = $header['recurrence_id'] ?? null;
		if ( ! is_string( $recurrence_id ) || ! preg_match( '/^[a-z0-9][a-z0-9-]*$/D', $recurrence_id ) || strlen( $recurrence_id ) > 36 ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_header_invalid',
				__( 'The managed series identity is not valid.', 'iarf-network' ),
				400
			);
		}

		$revision = $header['revision'] ?? null;
		if ( ! is_int( $revision ) || $revision < 1 ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_header_invalid',
				__( 'The managed series revision is not valid.', 'iarf-network' ),
				400
			);
		}

		$schedule = $header['schedule'] ?? null;
		if ( ! is_array( $schedule ) || array() === $schedule || array_is_list( $schedule ) ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_schedule_invalid',
				__( 'The original series schedule is not valid.', 'iarf-network' ),
				400
			);
		}
		foreach ( array_keys( $schedule ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::SCHEDULE_KEYS, true ) ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_schedule_invalid',
					__( 'The original series schedule contains an unsupported field.', 'iarf-network' ),
					400
				);
			}
		}
		foreach ( self::SCHEDULE_KEYS as $key ) {
			if ( ! array_key_exists( $key, $schedule ) ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_schedule_invalid',
					__( 'The original series schedule is incomplete.', 'iarf-network' ),
					400
				);
			}
		}

		$zone = self::time_zone( $schedule['zone'] );
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}
		$zone_name = $zone->getName();

		$latest_revision = null;
		if ( array_key_exists( 'latest_revision', $header ) && null !== $header['latest_revision'] ) {
			$latest_revision = self::normalize_latest_revision( $header['latest_revision'], $zone_name );
			if ( is_wp_error( $latest_revision ) ) {
				return $latest_revision;
			}
			if ( $latest_revision['effective_from'] > $effective_from ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_cutoff_before_revision',
					__( 'The effective date cannot precede the stored series revision.', 'iarf-network' ),
					409,
					array(
						'stored_effective_from' => $latest_revision['effective_from'],
						'effective_from'        => $effective_from,
					)
				);
			}
		}

		$baseline = IARF_Cal_Worship_Recurrence::plan(
			$schedule['rule'],
			$schedule['first_start_local'],
			$schedule['first_end_local'],
			$zone
		);
		if ( is_wp_error( $baseline ) ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_baseline_unavailable',
				__( 'The original series schedule can no longer be planned, so the native dates cannot be reconciled.', 'iarf-network' ),
				409,
				array( 'reason' => $baseline->get_error_code() )
			);
		}
		if ( ! is_array( $baseline['occurrences'] ?? null ) || array() === $baseline['occurrences'] ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_baseline_unavailable',
				__( 'The original series schedule produced no occurrences.', 'iarf-network' ),
				409
			);
		}

		$anchor_date = substr( (string) $baseline['occurrences'][0]['start_local'], 0, 10 );
		$baseline_by_date = array();
		foreach ( $baseline['occurrences'] as $occurrence ) {
			$baseline_by_date[ substr( (string) $occurrence['start_local'], 0, 10 ) ] = $occurrence;
		}

		$slots = self::normalize_slots( $header['slots'] ?? null, $anchor_date, $zone );
		if ( is_wp_error( $slots ) ) {
			return $slots;
		}

		$native = self::normalize_native( $input['native'] ?? null, $slots, $recurrence_id, $zone );
		if ( is_wp_error( $native ) ) {
			return $native;
		}

		$replacement = $input['replacement'] ?? null;
		if ( ! is_array( $replacement ) || array() === $replacement || array_is_list( $replacement ) ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_replacement_invalid',
				__( 'The replacement series schedule is not valid.', 'iarf-network' ),
				400
			);
		}
		foreach ( array_keys( $replacement ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::REPLACEMENT_KEYS, true ) ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_replacement_invalid',
					__( 'The replacement series schedule contains an unsupported field.', 'iarf-network' ),
					400
				);
			}
		}
		foreach ( array( 'rule', 'first_start_local', 'first_end_local' ) as $key ) {
			if ( ! array_key_exists( $key, $replacement ) ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_replacement_invalid',
					__( 'The replacement series schedule is incomplete.', 'iarf-network' ),
					400
				);
			}
		}
		if ( array_key_exists( 'zone', $replacement ) ) {
			if ( ! is_string( $replacement['zone'] ) || $replacement['zone'] !== $zone_name ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_zone_mismatch',
					__( 'The replacement schedule must use the original series time zone.', 'iarf-network' ),
					400
				);
			}
		}

		$replacement_plan = IARF_Cal_Worship_Recurrence::plan(
			$replacement['rule'],
			$replacement['first_start_local'],
			$replacement['first_end_local'],
			$zone
		);
		if ( is_wp_error( $replacement_plan ) ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_replacement_plan_invalid',
				__( 'The replacement series schedule could not be planned.', 'iarf-network' ),
				400,
				array( 'reason' => $replacement_plan->get_error_code() )
			);
		}
		if ( ! is_array( $replacement_plan['occurrences'] ?? null ) || array() === $replacement_plan['occurrences'] ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_replacement_plan_invalid',
				__( 'The replacement series schedule produced no occurrences.', 'iarf-network' ),
				400
			);
		}

		$replacement_first_date = substr( (string) $replacement_plan['occurrences'][0]['start_local'], 0, 10 );
		if ( $replacement_first_date < $effective_from ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_cutoff_invalid',
				__( 'The replacement series must start on or after the effective date.', 'iarf-network' ),
				400,
				array(
					'effective_from' => $effective_from,
					'first_date'      => $replacement_first_date,
				)
			);
		}

		$replacement_by_date = array();
		foreach ( $replacement_plan['occurrences'] as $occurrence ) {
			$replacement_by_date[ substr( (string) $occurrence['start_local'], 0, 10 ) ] = $occurrence;
		}

		$union_dates = array();
		foreach ( $slots as $slot ) {
			$union_dates[ $slot['local_date'] ] = true;
		}
		foreach ( $replacement_by_date as $date => $unused ) {
			$union_dates[ $date ] = true;
		}
		if ( count( $union_dates ) > self::MAX_SLOTS ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_cap_slots',
				__( 'The reconciled series would retain more than 100 dates; shorten the replacement schedule instead of dropping history.', 'iarf-network' ),
				409,
				array(
					'max'   => self::MAX_SLOTS,
					'count' => count( $union_dates ),
				)
			);
		}

		$horizon_date = self::horizon_date( $anchor_date );
		$last_date    = (string) max( array_keys( $union_dates ) );
		if ( $last_date > $horizon_date ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_cap_horizon',
				__( 'The reconciled series would reach more than ten years after its first date; shorten it instead of dropping history.', 'iarf-network' ),
				409,
				array(
					'anchor_date'  => $anchor_date,
					'horizon_date' => $horizon_date,
					'last_date'    => $last_date,
				)
			);
		}

		$original_by_date = array();
		foreach ( $slots as $slot ) {
			$original_by_date[ $slot['local_date'] ] = $slot;
		}

		$actions = array();
		$planned = array();

		foreach ( $slots as $slot ) {
			$date = $slot['local_date'];
			$row  = $native[ $slot['event_id'] ];

			// The expected times of a retained slot come from its own stored
			// pair when it has one, and from the original schedule otherwise.
			// Native values are never used as their own baseline.
			$expected_start = $slot['planned_start_utc'] ?? ( $baseline_by_date[ $date ]['start_utc'] ?? null );
			$expected_end   = $slot['planned_end_utc'] ?? ( $baseline_by_date[ $date ]['end_utc'] ?? null );

			// Frozen means the civil date is before the cutoff, or the native
			// instant has already started. Such a slot is never moved, cancelled
			// or restored by this plan.
			$frozen = $date < $effective_from || $row['start_utc'] <= $now_utc;

			if ( true === $slot['cancelled'] ) {
				$actions[] = array(
					'action'     => 'keep_cancelled',
					'event_id'   => $slot['event_id'],
					'local_date' => $date,
				);
				continue;
			}

			if ( ! isset( $replacement_by_date[ $date ] ) ) {
				if ( $frozen ) {
					$actions[] = array(
						'action'     => 'keep',
						'event_id'   => $slot['event_id'],
						'local_date' => $date,
					);
					continue;
				}

				$actions[] = array(
					'action'     => 'cancel',
					'event_id'   => $slot['event_id'],
					'local_date' => $date,
				);
				continue;
			}

			if ( $frozen ) {
				$actions[] = array(
					'action'     => 'keep',
					'event_id'   => $slot['event_id'],
					'local_date' => $date,
				);
				continue;
			}

			if ( null === $expected_start || null === $expected_end ) {
				$actions[] = array(
					'action'           => 'preserve_exception',
					'event_id'         => $slot['event_id'],
					'local_date'       => $date,
					'reason'           => 'baseline_unknown',
					'before_start_utc' => $row['start_utc'],
					'before_end_utc'   => $row['end_utc'],
				);
				continue;
			}

			$native_is_baseline = $row['start_utc'] === $expected_start
				&& $row['end_utc'] === $expected_end;
			if ( ! $native_is_baseline ) {
				$actions[] = array(
					'action'           => 'preserve_exception',
					'event_id'         => $slot['event_id'],
					'local_date'       => $date,
					'reason'           => 'corrected_times',
					'before_start_utc' => $row['start_utc'],
					'before_end_utc'   => $row['end_utc'],
				);
				continue;
			}

			$replacement_occurrence = $replacement_by_date[ $date ];
			if ( $replacement_occurrence['start_utc'] === $row['start_utc'] && $replacement_occurrence['end_utc'] === $row['end_utc'] ) {
				$actions[] = array(
					'action'     => 'keep',
					'event_id'   => $slot['event_id'],
					'local_date' => $date,
				);
				continue;
			}

			if ( $replacement_occurrence['start_utc'] <= $now_utc ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_update_not_future',
					__( 'A proposed time change would start in the past.', 'iarf-network' ),
					409,
					array( 'local_date' => $date )
				);
			}

			$actions[] = array(
				'action'           => 'update_time',
				'event_id'         => $slot['event_id'],
				'local_date'       => $date,
				'before_start_utc' => $row['start_utc'],
				'before_end_utc'   => $row['end_utc'],
				'after_start_utc'  => $replacement_occurrence['start_utc'],
				'after_end_utc'    => $replacement_occurrence['end_utc'],
			);
			$planned[ $date ] = self::planned_baseline( $date, $slot['event_id'], $replacement_occurrence['start_utc'], $replacement_occurrence['end_utc'] );
		}

		foreach ( $replacement_plan['occurrences'] as $occurrence ) {
			$date = substr( (string) $occurrence['start_local'], 0, 10 );
			if ( isset( $original_by_date[ $date ] ) ) {
				continue;
			}
			if ( $occurrence['start_utc'] <= $now_utc ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_add_not_future',
					__( 'A new occurrence would start in the past or now.', 'iarf-network' ),
					409,
					array( 'local_date' => $date )
				);
			}

			$actions[] = array(
				'action'          => 'add',
				'local_date'      => $date,
				'after_start_utc' => $occurrence['start_utc'],
				'after_end_utc'   => $occurrence['end_utc'],
			);
			$planned[ $date ] = self::planned_baseline( $date, null, $occurrence['start_utc'], $occurrence['end_utc'] );
		}

		usort(
			$actions,
			static function ( array $left, array $right ): int {
				$by_date = strcmp( (string) $left['local_date'], (string) $right['local_date'] );
				if ( 0 !== $by_date ) {
					return $by_date;
				}
				return ( intval( $left['event_id'] ?? 0 ) ) <=> ( intval( $right['event_id'] ?? 0 ) );
			}
		);

		$counts = array(
			'keep'               => 0,
			'preserve_exception' => 0,
			'update_time'        => 0,
			'cancel'             => 0,
			'add'                => 0,
			'keep_cancelled'     => 0,
		);
		foreach ( $actions as $action ) {
			++$counts[ $action['action'] ];
		}
		$counts['total']           = count( $actions );
		$counts['resulting_slots'] = count( $slots ) + $counts['add'];

		ksort( $planned, SORT_STRING );

		$replacement_schedule = array(
			'rule'              => $replacement_plan['rule'],
			'first_start_local' => (string) $replacement_plan['occurrences'][0]['start_local'],
			'first_end_local'   => (string) $replacement_plan['occurrences'][0]['end_local'],
			'zone'              => $zone_name,
		);
		$revision_metadata = array( 'effective_from' => $effective_from ) + $replacement_schedule;

		$fingerprint = self::fingerprint(
			array(
				'schema'          => self::SCHEMA_VERSION,
				'recurrence_id'   => $recurrence_id,
				'revision'        => $revision,
				'anchor_date'     => $anchor_date,
				'effective_from'  => $effective_from,
				'zone'            => $zone_name,
				'original'        => array(
					'schedule'        => array(
						'rule'              => $baseline['rule'],
						'first_start_local' => (string) $baseline['occurrences'][0]['start_local'],
						'first_end_local'   => (string) $baseline['occurrences'][0]['end_local'],
						'zone'              => $zone_name,
					),
					'slots'           => $slots,
					'latest_revision' => $latest_revision,
				),
				'native'          => array_values( $native ),
				'actions'         => $actions,
				'replacement'     => array(
					'schedule'    => $replacement_schedule,
					'occurrences' => $replacement_plan['occurrences'],
				),
			)
		);

		$expected_fingerprint = $input['expected_fingerprint'] ?? null;
		if ( null !== $expected_fingerprint ) {
			if ( ! is_string( $expected_fingerprint ) || '' === $expected_fingerprint ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_fingerprint_invalid',
					__( 'The expected fingerprint is not valid.', 'iarf-network' ),
					400
				);
			}
			if ( ! hash_equals( $fingerprint, $expected_fingerprint ) ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_stale_fingerprint',
					__( 'The series, its native rows or the replacement plan changed; read them again before planning.', 'iarf-network' ),
					409,
					array( 'current_fingerprint' => $fingerprint )
				);
			}
		}

		return array(
			'schema'               => self::SCHEMA_VERSION,
			'recurrence_id'        => $recurrence_id,
			'revision'             => $revision,
			'zone'                 => $zone_name,
			'anchor_date'          => $anchor_date,
			'effective_from'       => $effective_from,
			'fingerprint'          => $fingerprint,
			'actions'              => $actions,
			'counts'               => $counts,
			'replacement_schedule' => $replacement_schedule,
			'latest_revision'      => $revision_metadata,
			'planned_baselines'    => array_values( $planned ),
		);
	}

	/**
	 * One explicit expected-time row for the executor's slot list.
	 *
	 * Rows exist only for `update_time` and `add`, and both leave the slot
	 * active: an existing cancellation marker is preserved by not touching the
	 * slot at all rather than by rewriting its times.
	 *
	 * @param string   $local_date Slot local date.
	 * @param int|null $event_id   Retained event ID, or null for an addition.
	 * @param string   $start_utc  Expected start UTC.
	 * @param string   $end_utc    Expected end UTC.
	 * @return array<string,mixed>
	 */
	private static function planned_baseline( string $local_date, $event_id, string $start_utc, string $end_utc ): array {
		return array(
			'local_date'        => $local_date,
			'event_id'          => null === $event_id ? null : (int) $event_id,
			'cancelled'         => false,
			'planned_start_utc' => $start_utc,
			'planned_end_utc'   => $end_utc,
		);
	}

	/**
	 * Validate the stored slot list and rebuild it in canonical order.
	 *
	 * @param mixed        $raw         Raw slots.
	 * @param string       $anchor_date Original first local date.
	 * @param DateTimeZone $zone        Original series zone.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	private static function normalize_slots( $raw, string $anchor_date, DateTimeZone $zone ) {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || array() === $raw || count( $raw ) > self::MAX_SLOTS ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_slots_invalid',
				__( 'The stored series occurrence list is not valid.', 'iarf-network' ),
				400
			);
		}

		$slots    = array();
		$ids      = array();
		$previous = '';

		foreach ( $raw as $slot ) {
			if ( ! is_array( $slot ) || array_is_list( $slot ) ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_slots_invalid',
					__( 'A stored series occurrence is not valid.', 'iarf-network' ),
					400
				);
			}
			$keys = array_keys( $slot );
			if ( self::SLOT_KEYS !== $keys && self::PLANNED_SLOT_KEYS !== $keys ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_slots_invalid',
					__( 'A stored series occurrence is not valid.', 'iarf-network' ),
					400
				);
			}

			$date      = $slot['local_date'];
			$event_id  = $slot['event_id'];
			$cancelled = $slot['cancelled'];

			if ( ! self::is_local_date( $date ) || ! is_int( $event_id ) || $event_id < 1 || ! is_bool( $cancelled ) ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_slots_invalid',
					__( 'A stored series occurrence is not valid.', 'iarf-network' ),
					400
				);
			}
			if ( '' !== $previous && strcmp( $previous, $date ) >= 0 ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_slots_invalid',
					__( 'Stored series occurrences must be in strictly ascending date order.', 'iarf-network' ),
					400
				);
			}
			if ( isset( $ids[ $event_id ] ) ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_slots_invalid',
					__( 'A stored event ID appears twice in the series.', 'iarf-network' ),
					400
				);
			}

			$normalized_slot = array(
				'local_date' => $date,
				'event_id'   => $event_id,
				'cancelled'  => $cancelled,
			);
			if ( self::PLANNED_SLOT_KEYS === $keys ) {
				$pair = self::normalize_planned_pair( $slot['planned_start_utc'], $slot['planned_end_utc'], $date, $zone );
				if ( is_wp_error( $pair ) ) {
					return $pair;
				}
				$normalized_slot['planned_start_utc'] = $pair['planned_start_utc'];
				$normalized_slot['planned_end_utc']   = $pair['planned_end_utc'];
			}

			$ids[ $event_id ] = true;
			$previous         = $date;
			$slots[]          = $normalized_slot;
		}

		if ( $slots[0]['local_date'] !== $anchor_date ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_slots_invalid',
				__( 'The stored occurrences do not start on the original first date.', 'iarf-network' ),
				409
			);
		}

		return $slots;
	}

	/**
	 * Validate one optional expected planned-time pair on a stored slot.
	 *
	 * @param mixed        $start      Raw planned start UTC.
	 * @param mixed        $end        Raw planned end UTC.
	 * @param string       $local_date Slot local date.
	 * @param DateTimeZone $zone       Original series zone.
	 * @return array{planned_start_utc:string,planned_end_utc:string}|WP_Error
	 */
	private static function normalize_planned_pair( $start, $end, string $local_date, DateTimeZone $zone ) {
		$start = self::parse_utc_date_time(
			$start,
			'iarf_cal_worship_series_reconciliation_planned_time_invalid',
			__( 'planned start', 'iarf-network' )
		);
		if ( is_wp_error( $start ) ) {
			return $start;
		}
		$end = self::parse_utc_date_time(
			$end,
			'iarf_cal_worship_series_reconciliation_planned_time_invalid',
			__( 'planned end', 'iarf-network' )
		);
		if ( is_wp_error( $end ) ) {
			return $end;
		}
		if ( strcmp( $end, $start ) <= 0 ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_planned_time_invalid',
				__( 'A planned occurrence must end after it starts.', 'iarf-network' ),
				400,
				array( 'local_date' => $local_date )
			);
		}

		$actual_date = self::utc_to_local_date( $start, $zone );
		if ( is_wp_error( $actual_date ) ) {
			return $actual_date;
		}
		if ( $actual_date !== $local_date ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_planned_time_invalid',
				__( 'A planned start does not fall on its stored local date.', 'iarf-network' ),
				400,
				array(
					'local_date'  => $local_date,
					'actual_date' => $actual_date,
				)
			);
		}

		return array(
			'planned_start_utc' => $start,
			'planned_end_utc'   => $end,
		);
	}

	/**
	 * Validate the optional stored latest-revision wrapper.
	 *
	 * @param mixed  $raw       Raw wrapper.
	 * @param string $zone_name Original series zone.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function normalize_latest_revision( $raw, string $zone_name ) {
		if ( ! is_array( $raw ) || array() === $raw || array_is_list( $raw ) ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_latest_revision_invalid',
				__( 'The stored series revision is not valid.', 'iarf-network' ),
				400
			);
		}
		foreach ( array_keys( $raw ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::LATEST_REVISION_KEYS, true ) ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_latest_revision_invalid',
					__( 'The stored series revision contains an unsupported field.', 'iarf-network' ),
					400
				);
			}
		}
		foreach ( self::LATEST_REVISION_KEYS as $required ) {
			if ( ! array_key_exists( $required, $raw ) ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_latest_revision_invalid',
					__( 'The stored series revision is incomplete.', 'iarf-network' ),
					400
				);
			}
		}

		$effective_from = self::parse_local_date(
			$raw['effective_from'],
			'iarf_cal_worship_series_reconciliation_latest_revision_invalid',
			__( 'stored effective date', 'iarf-network' )
		);
		if ( is_wp_error( $effective_from ) ) {
			return $effective_from;
		}
		if ( ! is_array( $raw['rule'] ) || array() === $raw['rule'] || array_is_list( $raw['rule'] ) ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_latest_revision_invalid',
				__( 'The stored series revision is not valid.', 'iarf-network' ),
				400
			);
		}
		$first_start = self::parse_local_date_time(
			$raw['first_start_local'],
			'iarf_cal_worship_series_reconciliation_latest_revision_invalid',
			__( 'stored revision start', 'iarf-network' )
		);
		if ( is_wp_error( $first_start ) ) {
			return $first_start;
		}
		$first_end = self::parse_local_date_time(
			$raw['first_end_local'],
			'iarf_cal_worship_series_reconciliation_latest_revision_invalid',
			__( 'stored revision end', 'iarf-network' )
		);
		if ( is_wp_error( $first_end ) ) {
			return $first_end;
		}
		if ( strcmp( $first_end, $first_start ) <= 0 ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_latest_revision_invalid',
				__( 'The stored series revision ends before it starts.', 'iarf-network' ),
				400
			);
		}
		if ( ! is_string( $raw['zone'] ) || $raw['zone'] !== $zone_name ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_latest_revision_invalid',
				__( 'The stored series revision does not use the original time zone.', 'iarf-network' ),
				400
			);
		}
		if ( substr( $first_start, 0, 10 ) < $effective_from ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_latest_revision_invalid',
				__( 'The stored series revision starts before its effective date.', 'iarf-network' ),
				400
			);
		}

		return array(
			'effective_from'    => $effective_from,
			'rule'              => $raw['rule'],
			'first_start_local' => $first_start,
			'first_end_local'   => $first_end,
			'zone'              => $zone_name,
		);
	}


	/**
	 * Validate the native snapshot and prove it describes exactly the slots.
	 *
	 * Only the listed native fields are read. Rows are returned keyed by event
	 * ID and sorted by that key for fingerprint stability.
	 *
	 * @param mixed               $raw           Native rows keyed by event ID.
	 * @param array<int,array<string,mixed>> $slots Validated slots.
	 * @param string              $recurrence_id Series identity.
	 * @param DateTimeZone        $zone          Series zone.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	private static function normalize_native( $raw, array $slots, string $recurrence_id, DateTimeZone $zone ) {
		if ( ! is_array( $raw ) ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_native_invalid',
				__( 'The native occurrence snapshot is not valid.', 'iarf-network' ),
				400
			);
		}

		$slots_by_id = array();
		foreach ( $slots as $slot ) {
			$slots_by_id[ $slot['event_id'] ] = $slot;
		}

		if ( count( $raw ) < count( $slots ) ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_native_missing',
				__( 'A native occurrence from the series is missing.', 'iarf-network' ),
				409
			);
		}
		if ( count( $raw ) > count( $slots ) ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_native_extra',
				__( 'The native snapshot contains an occurrence that is not part of this series.', 'iarf-network' ),
				409
			);
		}

		$native = array();
		foreach ( $raw as $event_id => $row ) {
			if ( ! is_int( $event_id ) || $event_id < 1 || ! isset( $slots_by_id[ $event_id ] ) ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_native_extra',
					__( 'The native snapshot contains an occurrence that is not part of this series.', 'iarf-network' ),
					409
				);
			}
			if ( ! is_array( $row ) || array_is_list( $row ) ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_native_invalid',
					__( 'A native occurrence row is not valid.', 'iarf-network' ),
					400
				);
			}
			foreach ( self::NATIVE_KEYS as $key ) {
				if ( ! array_key_exists( $key, $row ) ) {
					return self::error(
						'iarf_cal_worship_series_reconciliation_native_invalid',
						__( 'A native occurrence row is incomplete.', 'iarf-network' ),
						400,
						array( 'event_id' => $event_id )
					);
				}
			}

			$start_utc = self::parse_utc_date_time(
				$row['start_utc'],
				'iarf_cal_worship_series_reconciliation_native_invalid',
				__( 'native start', 'iarf-network' )
			);
			if ( is_wp_error( $start_utc ) ) {
				return $start_utc;
			}
			$end_utc = self::parse_utc_date_time(
				$row['end_utc'],
				'iarf_cal_worship_series_reconciliation_native_invalid',
				__( 'native end', 'iarf-network' )
			);
			if ( is_wp_error( $end_utc ) ) {
				return $end_utc;
			}
			if ( $end_utc <= $start_utc ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_native_invalid',
					__( 'A native occurrence ends before it starts.', 'iarf-network' ),
					400,
					array( 'event_id' => $event_id )
				);
			}

			if ( ! is_string( $row['zone'] ) || $row['zone'] !== $zone->getName() ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_native_zone_mismatch',
					__( 'A native occurrence does not use the original series time zone.', 'iarf-network' ),
					409,
					array( 'event_id' => $event_id )
				);
			}
			if ( ! is_string( $row['recurrence_id'] ) || $row['recurrence_id'] !== $recurrence_id ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_native_series_mismatch',
					__( 'A native occurrence does not belong to this managed series.', 'iarf-network' ),
					409,
					array( 'event_id' => $event_id )
				);
			}
			if ( 'single' !== $row['event_type'] || 0 !== $row['parent_id'] ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_native_shape_mismatch',
					__( 'A native occurrence is not a standalone series occurrence.', 'iarf-network' ),
					409,
					array( 'event_id' => $event_id )
				);
			}

			$status = $row['status'];
			if ( ! is_string( $status ) || ( self::CANCELLED_STATUS !== $status && ! in_array( $status, self::ACTIVE_STATUSES, true ) ) ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_native_status_invalid',
					__( 'A native occurrence has an unsupported status.', 'iarf-network' ),
					409,
					array( 'event_id' => $event_id )
				);
			}

			$slot_cancelled = (bool) $slots_by_id[ $event_id ]['cancelled'];
			if ( $slot_cancelled !== ( self::CANCELLED_STATUS === $status ) ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_native_status_mismatch',
					__( 'A native occurrence status does not match its stored cancelled state.', 'iarf-network' ),
					409,
					array( 'event_id' => $event_id )
				);
			}

			$actual_date = self::utc_to_local_date( $start_utc, $zone );
			if ( is_wp_error( $actual_date ) ) {
				return $actual_date;
			}
			if ( $actual_date !== $slots_by_id[ $event_id ]['local_date'] ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_native_date_mismatch',
					__( 'A native occurrence is not on its stored local date.', 'iarf-network' ),
					409,
					array(
						'event_id'    => $event_id,
						'actual_date' => $actual_date,
					)
				);
			}

			$native[ $event_id ] = array(
				'event_id'      => $event_id,
				'start_utc'     => $start_utc,
				'end_utc'       => $end_utc,
				'zone'          => $row['zone'],
				'status'        => $status,
				'recurrence_id' => $row['recurrence_id'],
				'event_type'    => $row['event_type'],
				'parent_id'     => $row['parent_id'],
			);
		}

		foreach ( $slots_by_id as $event_id => $unused ) {
			if ( ! isset( $native[ $event_id ] ) ) {
				return self::error(
					'iarf_cal_worship_series_reconciliation_native_missing',
					__( 'A native occurrence from the series is missing.', 'iarf-network' ),
					409,
					array( 'event_id' => $event_id )
				);
			}
		}

		ksort( $native, SORT_NUMERIC );
		return $native;
	}

	/**
	 * One deterministic SHA-256 digest of the canonical input payload.
	 *
	 * @param array<string,mixed> $payload Canonical input payload.
	 * @return string `sha256:` plus lower-case hex.
	 */
	private static function fingerprint( array $payload ): string {
		$json = function_exists( 'wp_json_encode' )
			? wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
			: json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return self::FINGERPRINT_PREFIX . hash( 'sha256', is_string( $json ) ? $json : '' );
	}

	/**
	 * Inclusive last date of the ten-civil-year horizon.
	 *
	 * @param string $anchor_date Original first local date.
	 * @return string `Y-m-d`
	 */
	private static function horizon_date( string $anchor_date ): string {
		$year     = (int) substr( $anchor_date, 0, 4 ) + self::HORIZON_YEARS;
		$month    = (int) substr( $anchor_date, 5, 2 );
		$day      = (int) substr( $anchor_date, 8, 2 );
		$first    = new DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), self::utc_zone() );
		$last_day = (int) $first->format( 't' );

		return sprintf( '%04d-%02d-%02d', $year, $month, min( $day, $last_day ) );
	}

	/**
	 * Map one canonical UTC timestamp to a local civil date.
	 *
	 * @param string       $utc  Canonical `Y-m-d H:i:s` UTC value.
	 * @param DateTimeZone $zone Series zone.
	 * @return string|WP_Error
	 */
	private static function utc_to_local_date( string $utc, DateTimeZone $zone ) {
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc, self::utc_zone() );
		if ( false === $parsed ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_native_invalid',
				__( 'A native occurrence time is not valid.', 'iarf-network' ),
				400
			);
		}

		return $parsed->setTimezone( $zone )->format( 'Y-m-d' );
	}

	/**
	 * Parse a strict local calendar date.
	 *
	 * @param mixed  $value Raw value.
	 * @param string $code  Error code.
	 * @param string $label Field label.
	 * @return string|WP_Error
	 */
	private static function parse_local_date( $value, string $code, string $label ) {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $matches ) ) {
			return self::error(
				$code,
				sprintf(
					/* translators: %s: field label. */
					__( 'The %s must use the local calendar date format YYYY-MM-DD.', 'iarf-network' ),
					$label
				),
				400
			);
		}
		if ( ! checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] ) ) {
			return self::error(
				$code,
				sprintf(
					/* translators: %s: field label. */
					__( 'The %s is not a real local calendar date.', 'iarf-network' ),
					$label
				),
				400
			);
		}

		return $value;
	}

	/**
	 * Whether a value is a real `Y-m-d` date.
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	private static function is_local_date( $value ): bool {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $matches ) ) {
			return false;
		}
		return checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] );
	}

	/**
	 * Parse a strict canonical local date and time.
	 *
	 * Stored revision values use the same `Y-m-d H:i:s` form as the rest of the
	 * series metadata: no offset, no `T` separator and no missing seconds.
	 *
	 * @param mixed  $value Raw value.
	 * @param string $code  Error code.
	 * @param string $label Field label.
	 * @return string|WP_Error
	 */
	private static function parse_local_date_time( $value, string $code, string $label ) {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $matches ) ) {
			return self::error(
				$code,
				sprintf(
					/* translators: %s: field label. */
					__( 'The %s must use the local format YYYY-MM-DD HH:MM:SS.', 'iarf-network' ),
					$label
				),
				400
			);
		}
		if ( ! checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] ) || (int) $matches[4] > 23 || (int) $matches[5] > 59 || (int) $matches[6] > 59 ) {
			return self::error(
				$code,
				sprintf(
					/* translators: %s: field label. */
					__( 'The %s is not a real local date and time.', 'iarf-network' ),
					$label
				),
				400
			);
		}

		return $value;
	}

	/**
	 * Parse a strict canonical UTC date and time.
	 *
	 * @param mixed  $value Raw value.
	 * @param string $code  Error code.
	 * @param string $label Field label.
	 * @return string|WP_Error
	 */
	private static function parse_utc_date_time( $value, string $code, string $label ) {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $matches ) ) {
			return self::error(
				$code,
				sprintf(
					/* translators: %s: field label. */
					__( 'The %s must use the UTC format YYYY-MM-DD HH:MM:SS.', 'iarf-network' ),
					$label
				),
				400
			);
		}

		$year   = (int) $matches[1];
		$month  = (int) $matches[2];
		$day    = (int) $matches[3];
		$hour   = (int) $matches[4];
		$minute = (int) $matches[5];
		$second = (int) $matches[6];
		if ( ! checkdate( $month, $day, $year ) || $hour > 23 || $minute > 59 || $second > 59 ) {
			return self::error(
				$code,
				sprintf(
					/* translators: %s: field label. */
					__( 'The %s is not a real UTC date and time.', 'iarf-network' ),
					$label
				),
				400
			);
		}

		return $value;
	}

	/**
	 * Resolve one bounded IANA time-zone identifier.
	 *
	 * @param mixed $value Raw zone.
	 * @return DateTimeZone|WP_Error
	 */
	private static function time_zone( $value ) {
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 64 || ! preg_match( '/^[A-Za-z][A-Za-z0-9_+\-]*(?:\/[A-Za-z0-9_+\-]+)*$/D', $value ) ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_schedule_invalid',
				__( 'The original series time zone is not valid.', 'iarf-network' ),
				400
			);
		}

		try {
			return new DateTimeZone( $value );
		} catch ( Throwable $error ) {
			return self::error(
				'iarf_cal_worship_series_reconciliation_schedule_invalid',
				__( 'The original series time zone is not valid.', 'iarf-network' ),
				400
			);
		}
	}

	/**
	 * Shared UTC zone object.
	 *
	 * @return DateTimeZone
	 */
	private static function utc_zone(): DateTimeZone {
		static $zone = null;
		if ( null === $zone ) {
			$zone = new DateTimeZone( 'UTC' );
		}
		return $zone;
	}

	/**
	 * One stable WP_Error with an HTTP status hint.
	 *
	 * @param string              $code    Stable error code.
	 * @param string              $message Human-readable message.
	 * @param int                 $status  HTTP status hint.
	 * @param array<string,mixed> $data    Extra error data.
	 * @return WP_Error
	 */
	private static function error( string $code, string $message, int $status, array $data = array() ): WP_Error {
		return new WP_Error( $code, $message, array_merge( array( 'status' => $status ), $data ) );
	}
}
