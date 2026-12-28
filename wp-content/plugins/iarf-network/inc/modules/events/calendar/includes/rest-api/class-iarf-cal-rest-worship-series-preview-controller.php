<?php
/**
 * Read-only staff preview for a new advanced linked worship series.
 *
 * This file owns two narrow pieces:
 *
 * - IARF_Cal_Worship_Series_Preview runs the existing recurrence planner and
 *   the existing worship link validation, then performs one bounded, checked
 *   read of native Calendar events and managed series headers to report exact
 *   or overlapping occurrences for the selected links.
 * - IARF_Cal_REST_Worship_Series_Preview_Controller exposes that result as
 *   POST /iarf-cal/v1/worship-series-preview for staff who can edit posts.
 *
 * The preview never creates, updates or deletes an event, relation, series
 * header, option or cache entry. It never reads event titles, descriptions,
 * contacts, links or credentials. Persisted event timestamps are UTC, so the
 * overlap comparison is made on UTC instants only; no title, text or
 * heuristic match is involved.
 *
 * Retained managed trash rows are included so cancelling one occurrence does
 * not silently free its slot for a new series created under a different key.
 * A trash row is only a candidate when it still carries a series identity; its
 * header slot must verify the cancellation. Generic unmanaged trash is never
 * reported, and unreadable or inconsistent metadata fails closed.
 *
 * check_overlaps() is the reusable checked read for the managed create path.
 * It is deliberately not a concurrency fence: the preview and a repeated check
 * cannot prevent two different caller keys from creating overlapping series at
 * the same moment. Do not describe this helper as duplicate prevention.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bounded, side-effect-free contract preview for a new linked worship series.
 */
final class IARF_Cal_Worship_Series_Preview {

	/**
	 * Maximum native relation rows examined by the overlap read.
	 *
	 * This is a row bound, not an event bound: one event can contribute up to
	 * MAX_LINKS relation rows, so a busy linked calendar can reach the bound
	 * with far fewer than MAX_SCAN_ROWS events. Exceeding it is reported as an
	 * incomplete check rather than a safe result.
	 */
	const MAX_SCAN_ROWS = 200;

	/** Maximum conflicts returned to the caller. */
	const MAX_REPORTED_CONFLICTS = 20;

	/** Maximum accepted IANA time-zone identifier length. */
	const MAX_ZONE_LENGTH = 64;

	/**
	 * Build a preview for one proposed linked worship series.
	 *
	 * @param array<string,mixed> $params Request parameters.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function preview( array $params ) {
		$start_local = $params['start_date'] ?? null;
		$end_local   = $params['end_date'] ?? null;
		$timezone    = $params['event_timezone'] ?? '';
		$rule        = $params['worship_recurrence_rule'] ?? null;
		$raw_links   = $params['worship_links'] ?? null;

		if ( ! is_string( $start_local ) || '' === trim( $start_local ) ) {
			return self::error(
				'iarf_cal_worship_series_preview_start_required',
				__( 'Provide the first local start date and time.', 'iarf-network' ),
				400,
				array( 'field' => 'start_date' )
			);
		}
		if ( ! is_string( $end_local ) || '' === trim( $end_local ) ) {
			return self::error(
				'iarf_cal_worship_series_preview_end_required',
				__( 'Provide the first local end date and time.', 'iarf-network' ),
				400,
				array( 'field' => 'end_date' )
			);
		}

		$zone_check = self::validate_timezone( $timezone );
		if ( is_wp_error( $zone_check ) ) {
			return $zone_check;
		}
		$zone = new DateTimeZone( (string) $timezone );

		if ( ! is_array( $rule ) || array_is_list( $rule ) ) {
			return self::error(
				'iarf_cal_worship_series_preview_rule_invalid',
				__( 'Provide the recurrence rule as an object.', 'iarf-network' ),
				400,
				array( 'field' => 'worship_recurrence_rule' )
			);
		}

		if ( ! is_array( $raw_links ) || array() === $raw_links ) {
			return self::error(
				'iarf_cal_worship_links_invalid',
				__( 'Provide at least one published worship link to preview.', 'iarf-network' ),
				400,
				array( 'field' => 'worship_links' )
			);
		}

		if ( ! class_exists( 'IARF_Cal_Worship_Query' ) || ! class_exists( 'IARF_Cal_Worship_Recurrence' ) ) {
			return self::error(
				'iarf_cal_worship_not_installed',
				__( 'The worship calendar is not available yet.', 'iarf-network' ),
				503
			);
		}

		$category_id = (int) IARF_Cal_Worship_Query::category_id();
		$links       = IARF_Cal_Worship_Query::validate_write_links(
			$raw_links,
			$category_id,
			array(
				'event_type'   => 'single',
				'is_recurring' => true,
				'has_sessions' => false,
				'start_date'   => (string) $start_local,
				'mode'         => 'create',
			)
		);
		if ( is_wp_error( $links ) ) {
			return $links;
		}
		if ( ! $links ) {
			return self::error(
				'iarf_cal_worship_links_invalid',
				__( 'Provide at least one published worship link to preview.', 'iarf-network' ),
				400,
				array( 'field' => 'worship_links' )
			);
		}

		$plan = IARF_Cal_Worship_Recurrence::plan( $rule, $start_local, $end_local, $zone );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		$conflicts = self::check_overlaps( $plan['occurrences'], $links, $category_id, 0, true );
		if ( is_wp_error( $conflicts ) ) {
			return $conflicts;
		}

		return array(
			'rule'           => $plan['rule'],
			'count'          => (int) $plan['count'],
			'occurrences'    => $plan['occurrences'],
			'conflicts'      => $conflicts['items'],
			'can_create'     => (bool) $conflicts['can_create'],
			'conflict_check' => $conflicts['check'],
		);
	}

	/**
	 * Validate one IANA time-zone identifier.
	 *
	 * @param mixed $value Raw value.
	 * @return true|WP_Error
	 */
	public static function validate_timezone( $value ) {
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > self::MAX_ZONE_LENGTH ) {
			return self::timezone_error();
		}
		if ( ! preg_match( '/^[A-Za-z][A-Za-z0-9_+\-]*(?:\/[A-Za-z0-9_+\-]+)*$/D', $value ) ) {
			return self::timezone_error();
		}
		if ( '' === iarf_canonical_iana_timezone( $value ) ) {
			return self::timezone_error();
		}
		return true;
	}

	/**
	 * Check exact or overlapping native events for already-validated inputs.
	 *
	 * This is the public reuse point for the managed create path. It performs
	 * one bounded read and no write. It is a checked view, not a concurrency
	 * fence: two simultaneous creations with different caller keys can both
	 * pass this check because no unique database constraint exists on
	 * (entity_id, offering_id, UTC interval). The create path must call it
	 * before writing any occurrence row, under its own lock, and must not
	 * present the preview as duplicate prevention.
	 *
	 * Precise scope: published, approved, ungrouped, timed, single native
	 * events in the configured worship category whose stored UTC interval
	 * exactly matches or half-open-overlaps one planned occurrence AND whose
	 * relation row uses one of the supplied (entity_id, offering_id) links.
	 * Retained managed trash rows are also candidates when they still carry a
	 * series identity and their header slot verifies the cancellation. Titles,
	 * text, other offerings and non-overlapping times never match.
	 *
	 * An approved row whose header slot is cancelled, or a trash row whose
	 * header slot is still active, is inconsistent metadata and is refused.
	 * A missing or unreadable header is reported as an incomplete check, never
	 * as safe. Generic unmanaged trash is skipped without reporting its
	 * details. Ordinary private, all-day, pending, grouped, member-restricted
	 * and non-worship-category events remain outside this first public scope.
	 *
	 * One optional native event ID may be excluded. The restore path uses this
	 * only for the row it is about to publish again: that row is currently
	 * trashed and retained, so it would otherwise report itself as a conflict.
	 * No other caller passes it, and no other row is ever excluded.
	 *
	 * The read is bounded by relation rows, not events, and reports truncation
	 * conservatively. It is a checked view, not a concurrency fence.
	 *
	 * With $with_event_details, each existing event in the result also carries
	 * its title and link when the current user may view it under the Calendar's
	 * own rule. A hidden or unlinked event carries null, and one query reads all
	 * of them.
	 *
	 * @param array<int,array{start_local:string,end_local:string,start_utc:string,end_utc:string}> $occurrences Planner occurrences.
	 * @param array<int,array<string,mixed>>                                                        $links       Links already validated by IARF_Cal_Worship_Query.
	 * @param int                                                                                   $category_id Configured worship category.
	 * @param int                                                                                   $excluded_event_id Optional single native ID to exclude.
	 * @param bool $with_event_details Add the title and link of each visible existing event.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function check_overlaps( array $occurrences, array $links, $category_id, $excluded_event_id = 0, $with_event_details = false ) {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return self::check_unavailable();
		}
		if ( ! $occurrences ) {
			return array(
				'items'      => array(),
				'can_create' => true,
				'check'      => array(
					'status'                 => 'complete',
					'truncated'              => false,
					'reconciliation_unknown' => false,
					'scanned_events'         => 0,
				),
			);
		}

		// Only rows that collide with a planned occurrence are read, so unrelated services in the
		// period cannot use up the row bound before a real clash is seen. Each predicate mirrors
		// self::collides(); the comparison below still decides every row.
		$time_predicates = array();
		$time_params     = array();
		foreach ( $occurrences as $occurrence ) {
			$time_predicates[] = '(e.start_date = %s OR (e.start_date < %s AND COALESCE(e.end_date, e.start_date) > %s))';
			array_push(
				$time_params,
				(string) $occurrence['start_utc'],
				(string) $occurrence['end_utc'],
				(string) $occurrence['start_utc']
			);
		}

		$tuples = array();
		$params = array_merge(
			array(
				$wpdb->prefix . 'iarf_cal_events',
				IARF_Cal_Worship_Relation::table(),
				(int) $category_id,
			),
			$time_params
		);
		foreach ( $links as $link ) {
			$entity_id   = (int) ( $link['entity_id'] ?? 0 );
			$offering_id = (string) ( $link['offering_id'] ?? '' );
			if ( $entity_id < 1 || '' === $offering_id ) {
				continue;
			}
			$tuples[] = '(r.entity_id = %d AND r.offering_id = %s)';
			$params[] = $entity_id;
			$params[] = $offering_id;
		}
		if ( ! $tuples ) {
			return self::check_unavailable();
		}

		$excluded_event_id = (int) $excluded_event_id;
		$exclusion_sql     = '';
		if ( $excluded_event_id > 0 ) {
			$exclusion_sql = ' AND e.id <> %d';
			$params[]      = $excluded_event_id;
		}

		$sql = "SELECT e.id, e.start_date, e.end_date, e.recurrence_id, e.status, r.entity_id, r.offering_id
			FROM %i e
			INNER JOIN %i r ON r.event_id = e.id
			WHERE e.category_id = %d
			AND (
				e.status = 'approved'
				OR (
					e.status = 'trash'
					AND e.recurrence_id IS NOT NULL
					AND e.recurrence_id <> ''
				)
			)
			AND (e.allowed_users IS NULL OR e.allowed_users = '')
			AND (e.working_group_id IS NULL OR e.working_group_id = 0)
			AND e.start_date IS NOT NULL
			AND (e.event_type IS NULL OR e.event_type = '' OR e.event_type = 'single')
			AND e.all_day = 0
			AND (" . implode( ' OR ', $time_predicates ) . ")
			AND (" . implode( ' OR ', $tuples ) . ')' . $exclusion_sql . '
			ORDER BY e.start_date ASC, e.id ASC, r.entity_id ASC, r.offering_id ASC
			LIMIT ' . ( self::MAX_SCAN_ROWS + 1 );

		try {
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL contains only fixed clauses and bounded %i/%d/%s placeholders.
		} catch ( Throwable $error ) {
			return self::check_unavailable();
		}
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			return self::check_unavailable();
		}

		$rows_truncated = count( $rows ) > self::MAX_SCAN_ROWS;
		if ( $rows_truncated ) {
			$rows = array_slice( $rows, 0, self::MAX_SCAN_ROWS );
		}

		$events = array();
		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) ) {
				return self::check_unavailable();
			}
			$event_id      = (int) ( $row->id ?? 0 );
			$entity_id     = (int) ( $row->entity_id ?? 0 );
			$offering_id   = (string) ( $row->offering_id ?? '' );
			$native_status = (string) ( $row->status ?? '' );
			$start_utc     = self::utc_datetime( $row->start_date ?? null );
			$end_utc       = self::utc_datetime( $row->end_date ?? null );
			if ( null === $end_utc ) {
				$end_utc = $start_utc;
			}
			if ( $event_id < 1 || $entity_id < 1 || '' === $offering_id || null === $start_utc || null === $end_utc ) {
				return self::check_unavailable();
			}
			if ( ! in_array( $native_status, array( 'approved', 'trash' ), true ) ) {
				// The SQL only admits these two states; anything else is an
				// unverified row and must not be treated as a safe absence.
				return self::check_unavailable();
			}
			if ( strcmp( (string) $end_utc, (string) $start_utc ) < 0 ) {
				return self::check_unavailable();
			}

			if ( ! isset( $events[ $event_id ] ) ) {
				$events[ $event_id ] = array(
					'start_utc'     => (string) $start_utc,
					'end_utc'       => (string) $end_utc,
					'recurrence_id' => trim( (string) ( $row->recurrence_id ?? '' ) ),
					'status'        => $native_status,
					'links'         => array(),
				);
			}
			$events[ $event_id ]['links'][ $entity_id . ':' . $offering_id ] = array(
				'entity_id'   => $entity_id,
				'offering_id' => $offering_id,
			);
		}

		$items            = array();
		$reconciliation   = array();
		$unknown          = false;
		$report_truncated = false;

		foreach ( $events as $event_id => $event ) {
			foreach ( $occurrences as $occurrence ) {
				if ( ! self::collides( $event['start_utc'], $event['end_utc'], (string) $occurrence['start_utc'], (string) $occurrence['end_utc'] ) ) {
					continue;
				}

				$state = self::reconciliation_state(
					(string) $event['recurrence_id'],
					(int) $event_id,
					(string) $event['status'],
					$reconciliation
				);
				if ( 'inconsistent' === $state['state'] ) {
					// A native row and its managed header contradict each other.
					// Neither a conflict nor a safe result can be claimed.
					return self::check_unavailable();
				}

				if ( 'trash' === $event['status'] && 'cancelled' !== $state['state'] ) {
					if ( 'unknown' === $state['state'] ) {
						// A trash row with a series identity but no readable
						// header is uncertain; do not report its details.
						$unknown = true;
					}
					// Proven unmanaged trash is not a managed slot.
					continue;
				}
				if ( 'trash' !== $event['status'] && 'cancelled' === $state['state'] ) {
					// reconciliation_state() already reports this as
					// inconsistent; keep the guard explicit.
					return self::check_unavailable();
				}

				if ( 'unknown' === $state['state'] ) {
					$unknown = true;
				}

				$items[] = array(
					'event_id'          => (int) $event_id,
					'links'             => array_values( $event['links'] ),
					'event_start_utc'   => $event['start_utc'],
					'event_end_utc'     => $event['end_utc'],
					'preview_start_utc' => (string) $occurrence['start_utc'],
					'preview_end_utc'   => (string) $occurrence['end_utc'],
					'match'             => ( $event['start_utc'] === (string) $occurrence['start_utc'] && $event['end_utc'] === (string) $occurrence['end_utc'] )
						? 'exact'
						: 'overlap',
					'series_id'         => '' !== $event['recurrence_id'] ? $event['recurrence_id'] : null,
					'slot_cancelled'    => $state['slot_cancelled'],
					'state'             => $state['state'],
					'blocking'          => true,
				);

				if ( count( $items ) > self::MAX_REPORTED_CONFLICTS ) {
					$report_truncated = true;
					break 2;
				}
			}
		}

		if ( count( $items ) > self::MAX_REPORTED_CONFLICTS ) {
			$items = array_slice( $items, 0, self::MAX_REPORTED_CONFLICTS );
		}
		$truncated = $rows_truncated || $report_truncated;
		$complete  = ! $truncated && ! $unknown;

		$check = array(
			'status'                 => $complete ? 'complete' : 'incomplete',
			'truncated'              => $truncated,
			'reconciliation_unknown' => $unknown,
			'scanned_events'         => count( $events ),
		);
		if ( ! $complete ) {
			$check['message'] = $truncated
				? __( 'More existing dates overlap this series than can be checked at once. Shorten the series or choose fewer links, then preview again.', 'iarf-network' )
				: __( 'Some existing dates could not be matched to their managed series, so this series cannot be checked yet.', 'iarf-network' );
		}
		if ( $with_event_details ) {
			$items = self::with_visible_event_details( $items );
		}
		return array(
			'items'      => $items,
			'can_create' => $complete && array() === $items,
			'check'      => $check,
		);
	}

	/**
	 * Add the title and link of each existing event in an overlap, for a viewer who may see it.
	 *
	 * One query reads every event in the list. The Calendar's own visibility rule decides
	 * each event, so a hidden or missing event carries null in both fields.
	 *
	 * @param array<int,array<string,mixed>> $items Overlap items, each with an event_id.
	 * @return array<int,array<string,mixed>>
	 */
	private static function with_visible_event_details( array $items ) {
		global $wpdb;

		$ids = array();
		foreach ( $items as $item ) {
			$ids[] = (int) $item['event_id'];
		}
		$ids = array_values( array_unique( array_filter( $ids ) ) );

		$rows = array();
		if ( array() !== $ids ) {
			$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			$found        = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The list holds only %d placeholders built on the line above; every id is passed to prepare().
					"SELECT * FROM %i WHERE id IN ($placeholders)",
					array_merge( array( $wpdb->prefix . 'iarf_cal_events' ), $ids )
				)
			);
			$rows = is_array( $found ) ? $found : array();
		}

		$by_id = array();
		foreach ( $rows as $row ) {
			$by_id[ (int) $row->id ] = $row;
		}

		foreach ( $items as $index => $item ) {
			$row   = $by_id[ (int) $item['event_id'] ] ?? null;
			$title = null;
			$url   = null;
			if ( $row && IARF_Cal_Database::current_user_can_view_event( $row ) ) {
				$link  = IARF_Cal_Helpers::get_event_url( $row );
				$title = (string) $row->title;
				$url   = is_string( $link ) && '' !== $link && '#' !== $link ? $link : null;
			}
			$items[ $index ]['event_title'] = $title;
			$items[ $index ]['event_url']   = $url;
		}

		return $items;
	}
	/**
	 * Reconcile one native event with its managed series slot, when present.
	 *
	 * The native row and the header must agree. An approved row with a
	 * cancelled slot, or a trash row with an active slot, is inconsistent and
	 * is refused. A trash row without a series identity is proven unmanaged and
	 * is skipped. A missing, unreadable or non-matching header is unknown so
	 * the caller never receives a false "safe" result.
	 *
	 * @param string                   $recurrence_id Native series identity.
	 * @param int                      $event_id      Native event ID.
	 * @param string                   $native_status Native `approved` or `trash`.
	 * @param array<string,array|WP_Error|null> $cache Per-preview header cache: a header, null for none, or WP_Error when the store could not answer.
	 * @return array{state:string,slot_cancelled:bool|null}
	 */
	private static function reconciliation_state( $recurrence_id, $event_id, $native_status, array &$cache ) {
		$recurrence_id = trim( (string) $recurrence_id );
		$native_status = (string) $native_status;
		if ( '' === $recurrence_id ) {
			return array(
				'state'          => 'trash' === $native_status ? 'unmanaged' : 'active',
				'slot_cancelled' => null,
			);
		}

		if ( ! array_key_exists( $recurrence_id, $cache ) ) {
			// null: no managed header exists for this identity. WP_Error: the store could not answer.
			$cache[ $recurrence_id ] = class_exists( 'IARF_Cal_Worship_Series_Storage' )
				? IARF_Cal_Worship_Series_Storage::find_for_series( $recurrence_id )
				: new WP_Error( 'iarf_cal_worship_series_store_missing', 'The series store is not loaded.' );
		}

		$record = $cache[ $recurrence_id ];
		if ( null === $record && 'approved' === $native_status ) {
			// An approved date of an ordinary recurring series has no managed header. It is a plain
			// event, and as a clash it still blocks creation, with its event named. A trash row without
			// a header stays unknown: a managed cancellation cannot be told apart from it.
			return array(
				'state'          => 'active',
				'slot_cancelled' => null,
			);
		}
		if ( ! is_array( $record ) || ! isset( $record['slots'] ) || ! is_array( $record['slots'] ) ) {
			return array(
				'state'          => 'unknown',
				'slot_cancelled' => null,
			);
		}

		foreach ( $record['slots'] as $slot ) {
			if ( ! is_array( $slot ) || (int) ( $slot['event_id'] ?? 0 ) !== (int) $event_id ) {
				continue;
			}
			$cancelled = ! empty( $slot['cancelled'] );
			if ( 'trash' === $native_status ) {
				return array(
					'state'          => $cancelled ? 'cancelled' : 'inconsistent',
					'slot_cancelled' => $cancelled ? true : null,
				);
			}
			if ( 'approved' === $native_status ) {
				return array(
					'state'          => $cancelled ? 'inconsistent' : 'active',
					'slot_cancelled' => $cancelled ? null : false,
				);
			}
			return array(
				'state'          => 'inconsistent',
				'slot_cancelled' => null,
			);
		}

		return array(
			'state'          => 'unknown',
			'slot_cancelled' => null,
		);
	}

	/**
	 * Whether two half-open UTC intervals collide.
	 *
	 * A zero-length native event is a point. It collides when it starts at the
	 * preview start or lies strictly inside the preview interval; a point
	 * exactly at the preview end does not collide.
	 *
	 * @param string $event_start Native start UTC.
	 * @param string $event_end   Native end UTC.
	 * @param string $occurrence_start Preview start UTC.
	 * @param string $occurrence_end   Preview end UTC.
	 * @return bool
	 */
	private static function collides( $event_start, $event_end, $occurrence_start, $occurrence_end ) {
		if ( $event_start === $occurrence_start ) {
			return true;
		}
		return strcmp( $event_start, $occurrence_end ) < 0 && strcmp( $occurrence_start, $event_end ) < 0;
	}

	/**
	 * Read one canonical UTC datetime from the database.
	 *
	 * @param mixed $value Raw column value.
	 * @return string|null
	 */
	private static function utc_datetime( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value ) ) {
			return null;
		}
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
		if ( false === $parsed || $parsed->format( 'Y-m-d H:i:s' ) !== $value ) {
			return null;
		}
		return $value;
	}

	/**
	 * The bounded overlap read could not be completed safely.
	 *
	 * @return WP_Error
	 */
	private static function check_unavailable() {
		return self::error(
			'iarf_cal_worship_series_preview_check_unavailable',
			__( 'Existing worship dates could not be checked safely, so no creation decision is available.', 'iarf-network' ),
			503
		);
	}

	/**
	 * Invalid IANA time-zone argument.
	 *
	 * @return WP_Error
	 */
	private static function timezone_error() {
		return self::error(
			'iarf_cal_worship_series_preview_timezone_invalid',
			__( 'Choose a valid IANA event_timezone.', 'iarf-network' ),
			400,
			array( 'field' => 'event_timezone' )
		);
	}

	/**
	 * One stable error with an HTTP status hint.
	 *
	 * @param string              $code    Stable error code.
	 * @param string              $message Human-readable message.
	 * @param int                 $status  HTTP status hint.
	 * @param array<string,mixed> $data    Extra error data.
	 * @return WP_Error
	 */
	private static function error( $code, $message, $status, array $data = array() ) {
		return new WP_Error( $code, $message, array_merge( array( 'status' => (int) $status ), $data ) );
	}
}

/**
 * Staff-only, read-only preview route for a new linked worship series.
 */
final class IARF_Cal_REST_Worship_Series_Preview_Controller extends WP_REST_Controller {

	/**
	 * Namespace for the Calendar REST API.
	 *
	 * @var string
	 */
	protected $namespace = 'iarf-cal/v1';

	/**
	 * Rest base for the preview route.
	 *
	 * @var string
	 */
	protected $rest_base = 'worship-series-preview';

	/**
	 * Register the preview route.
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the single preview route.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => $this->get_preview_args(),
					'iarf_mcp'            => array(
						'summary'      => 'Preview a new advanced linked worship series without creating anything. Staff only; reports whether an exact or overlapping date already uses a selected link.',
						'side_effects' => 'none',
						'semantics'    => 'read-only preview',
					),
				),
			)
		);
	}

	/**
	 * Staff preview requires a real logged-in user with edit_posts.
	 *
	 * @return true|WP_Error
	 */
	public function permissions_check() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_not_logged_in',
				__( 'You must be signed in to preview a linked worship series.', 'iarf-network' ),
				array( 'status' => function_exists( 'rest_authorization_required_code' ) ? rest_authorization_required_code() : 401 )
			);
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to preview a linked worship series.', 'iarf-network' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Return the read-only preview.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview_item( $request ) {
		$preview = IARF_Cal_Worship_Series_Preview::preview(
			array(
				'start_date'             => $request->get_param( 'start_date' ),
				'end_date'               => $request->get_param( 'end_date' ),
				'event_timezone'         => $request->get_param( 'event_timezone' ),
				'worship_recurrence_rule' => $request->get_param( 'worship_recurrence_rule' ),
				'worship_links'          => $request->get_param( 'worship_links' ),
			)
		);
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		$response = new WP_REST_Response( $preview, 200 );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private' );
		return $response;
	}

	/**
	 * Closed registered arguments for the preview route.
	 *
	 * @return array<string,mixed>
	 */
	private function get_preview_args() {
		return array(
			'start_date'              => array(
				'description'       => __( 'First occurrence local start date and time without an offset, e.g. 2026-03-22 10:00:00.', 'iarf-network' ),
				'type'              => 'string',
				'required'          => true,
				'pattern'           => '^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?$',
				'sanitize_callback' => static function ( $value ) {
					return is_string( $value ) ? trim( $value ) : $value;
				},
			),
			'end_date'                => array(
				'description'       => __( 'First occurrence local end date and time without an offset, e.g. 2026-03-22 11:00:00.', 'iarf-network' ),
				'type'              => 'string',
				'required'          => true,
				'pattern'           => '^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?$',
				'sanitize_callback' => static function ( $value ) {
					return is_string( $value ) ? trim( $value ) : $value;
				},
			),
			'event_timezone'          => array(
				'description'       => __( 'IANA event time zone used for every occurrence.', 'iarf-network' ),
				'type'              => 'string',
				'required'          => true,
				'validate_callback' => static function ( $value ) {
					return IARF_Cal_Worship_Series_Preview::validate_timezone( $value );
				},
			),
			'worship_recurrence_rule' => $this->get_rule_arg(),
			'worship_links'           => array(
				'description'       => __( 'One to twenty published eligible worship offerings. Entity and offering identity are validated against the public catalogue.', 'iarf-network' ),
				'type'              => 'array',
				'required'          => true,
				'minItems'          => 1,
				'maxItems'          => 20,
				'items'             => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'entity_id', 'offering_id' ),
					'properties'           => array(
						'entity_id'   => array( 'type' => 'integer', 'minimum' => 1 ),
						'offering_id' => array( 'type' => 'string' ),
						'languages'   => array(
							'type'     => 'array',
							'maxItems' => 10,
							'items'    => array( 'type' => 'string' ),
						),
					),
				),
				'sanitize_callback' => static function ( $value ) {
					return $value;
				},
				'validate_callback' => static function ( $value ) {
					if ( ! class_exists( 'IARF_Cal_Worship_Query' ) ) {
						return new WP_Error( 'iarf_cal_worship_unavailable', __( 'The worship calendar is not available.', 'iarf-network' ), array( 'status' => 503 ) );
					}
					$normalized = IARF_Cal_Worship_Query::normalize_write_links( $value );
					return is_wp_error( $normalized ) ? $normalized : true;
				},
			),
		);
	}

	/**
	 * Closed canonical recurrence rule argument.
	 *
	 * @return array<string,mixed>
	 */
	private function get_rule_arg() {
		return array(
			'description'          => __( 'Canonical recurrence rule for the proposed series. The planner owns the semantics; unknown keys are refused.', 'iarf-network' ),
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
					'items'    => array( 'type' => 'string' ),
				),
				'count'         => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ),
				'until'         => array( 'type' => 'string' ),
			),
		);
	}
}
