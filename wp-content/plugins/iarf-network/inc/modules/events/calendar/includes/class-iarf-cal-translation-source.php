<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Calendar-owned reads for event translation.
 *
 * Event text stays inside the Events module: the localisation service reads it
 * through this class instead of querying Calendar tables itself.
 */
final class IARF_Cal_Event_Translation_Source {
	/** The columns every read of an event row selects, translations included. */
	private const ROW_COLUMNS = 'id,title,description,status,event_type,recurrence_id,parent_id,source_type,source_id,content_language,start_date,slug,allowed_users,working_group_id';

	private $db;
	private string $events;

	public function __construct( $database = null ) {
		global $wpdb;
		$this->db = $database ?? $wpdb;
		$this->events = (string) ( $this->db->prefix ?? '' ) . 'iarf_cal_events';
	}

	public function table(): string { return $this->events; }

	/** @return list<string> */
	public function transactional_tables(): array { return [ $this->events ]; }

	/** @return array<string,mixed>|null */
	public function row( int $id, bool $locked ): ?array {
		if ( $id < 1 ) return null;
		$rows = $this->rows( [ $id ], $locked );
		return $rows[$id] ?? null;
	}

	/** @return array<int,array<string,mixed>> */
	public function rows( array $ids, bool $locked ): array {
		if ( [] === $ids ) return [];
		$slots = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql = $this->prepared( 'SELECT ' . self::ROW_COLUMNS . ' FROM %i WHERE id IN (' . $slots . ') ORDER BY id' . ( $locked ? ' FOR UPDATE' : '' ), array_merge( [ $this->events ], $ids ) );
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
		$by_id = [];
		foreach ( $rows as $row ) if ( is_array( $row ) ) $by_id[(int) $row['id']] = $row;
		return $by_id;
	}

	/** @return list<array<string,mixed>> Earliest first. */
	public function series( string $recurrence, bool $locked ): array {
		$sql = $this->prepared( 'SELECT ' . self::ROW_COLUMNS . ' FROM %i WHERE recurrence_id = %s ORDER BY start_date ASC, id ASC' . ( $locked ? ' FOR UPDATE' : '' ), [ $this->events, $recurrence ] );
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
		return array_values( array_filter( $rows, 'is_array' ) );
	}

	/**
	 * Upcoming events and every occurrence of their series.
	 *
	 * Two bounded read families: the upcoming rows, then the occurrences of
	 * their series in chunks of 500 recurrence ids. The same columns as rows().
	 *
	 * @return array{upcoming:list<array<string,mixed>>,series:list<array<string,mixed>>}
	 */
	public function upcoming( string $since ): array {
		$columns = 'id,title,description,status,event_type,recurrence_id,parent_id,source_type,source_id,content_language,start_date';
		$sql = $this->prepared( 'SELECT ' . $columns . ' FROM %i WHERE start_date >= %s ORDER BY start_date ASC, id ASC', [ $this->events, $since ] );
		$upcoming = $this->db->get_results( $sql, ARRAY_A );
		if ( ! is_array( $upcoming ) || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
		$recurrences = [];
		foreach ( $upcoming as $row ) {
			if ( ! is_array( $row ) ) continue;
			$recurrence = trim( (string) ( $row['recurrence_id'] ?? '' ) );
			if ( '' !== $recurrence ) $recurrences[$recurrence] = true;
		}
		$series = [];
		foreach ( array_chunk( array_keys( $recurrences ), 500 ) as $chunk ) {
			$slots = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$sql = $this->prepared( 'SELECT ' . $columns . ' FROM %i WHERE recurrence_id IN (' . $slots . ') ORDER BY start_date ASC, id ASC', array_merge( [ $this->events ], $chunk ) );
			$rows = $this->db->get_results( $sql, ARRAY_A );
			if ( ! is_array( $rows ) || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
			foreach ( $rows as $row ) if ( is_array( $row ) ) $series[] = $row;
		}
		return [ 'upcoming' => array_values( array_filter( $upcoming, 'is_array' ) ), 'series' => $series ];
	}

	/** The most public events the review queue reads in one request; the population is small. */
	public const REVIEW_POPULATION_LIMIT = 1000;

	/**
	 * The public events the review queue may offer.
	 *
	 * The predicate mirrors the event-translation sitemap's public rule
	 * (`class-iarf-cal-seo.php`): approved, a single event or a series parent,
	 * no allowed users, no working group, no source owner and a slug. The
	 * digest is computed in SQL exactly as the translation record's event
	 * digest constant does, so the queue can compare it with a stored digest
	 * without reading every event's text. The read is bounded because the
	 * public event population is small.
	 *
	 * @return list<array<string,mixed>> Ordered by start date, then id.
	 */
	public function review_population(): array {
		$provider = '( SELECT pr.id FROM %i pr WHERE pr.recurrence_id = e.recurrence_id AND pr.status = \'approved\' ORDER BY pr.start_date ASC, pr.id ASC LIMIT 1 )';
		$sql = $this->prepared(
			"SELECT e.id,e.title,e.description,e.status,e.event_type,e.recurrence_id,e.parent_id,e.source_type,e.source_id,e.content_language,e.start_date,e.slug,e.allowed_users,e.working_group_id,e.updated_at,"
			. "SHA2(CONCAT(COALESCE(e.title, ''), CHAR(10 USING utf8mb4), COALESCE(e.description, '')), 256) AS source_digest "
			. "FROM %i e WHERE e.status = 'approved' AND e.event_type IN ('single', 'parent') AND COALESCE(e.allowed_users, '') = '' "
			. "AND COALESCE(e.working_group_id, 0) = 0 AND COALESCE(e.source_type, '') = '' AND COALESCE(e.slug, '') != '' "
			. 'AND e.id = CASE WHEN COALESCE(e.recurrence_id, \'\') <> \'\' THEN ' . $provider . ' ELSE e.id END '
			. 'ORDER BY e.start_date ASC, e.id ASC LIMIT %d',
			[ $this->events, $this->events, self::REVIEW_POPULATION_LIMIT ]
		);
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
		return array_values( array_filter( $rows, 'is_array' ) );
	}

	/**
	 * The provider occurrence of one review key, when it is a public page.
	 *
	 * @param string $key `event:<id>` or `series:<recurrence id>`.
	 * @return array<string,mixed>|null
	 */
	public function review_provider_row( string $key ): ?array {
		try {
			if ( str_starts_with( $key, 'event:' ) ) {
				$row = $this->row( (int) substr( $key, 6 ), false );
				if ( ! is_array( $row ) || '' !== (string) ( $row['recurrence_id'] ?? '' ) ) return null;
			} elseif ( str_starts_with( $key, 'series:' ) ) {
				// The same provider occurrence the event translation service chooses.
				$row = null;
				foreach ( $this->series( substr( $key, 7 ), false ) as $candidate ) {
					if ( 'approved' === (string) ( $candidate['status'] ?? '' ) ) { $row = $candidate; break; }
				}
				if ( ! is_array( $row ) ) return null;
			} else {
				return null;
			}
			if ( ! self::review_public( $row ) ) return null;
			$row['source_digest'] = hash( 'sha256', (string) ( $row['title'] ?? '' ) . "\n" . (string) ( $row['description'] ?? '' ) );
			return $row;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/** The module's own public event rule, never a second copy of it. */
	private static function review_public( array $row ): bool {
		if ( ! function_exists( 'iarf_cal_event_is_public_page' ) ) require_once __DIR__ . '/class-iarf-cal-equivalents.php';
		// The sitemap rule leaves source-owned rows to their owner; the population SQL says so too.
		return function_exists( 'iarf_cal_event_is_public_page' ) && iarf_cal_event_is_public_page( $row ) && '' === (string) ( $row['source_type'] ?? '' );
	}

	/** How many other occurrences remain in a series. */
	public function other_occurrences( string $recurrence, int $exclude_id ): int {
		$sql = $this->prepared( 'SELECT COUNT(*) FROM %i WHERE recurrence_id = %s AND id <> %d', [ $this->events, $recurrence, $exclude_id ] );
		$this->db->last_error = '';
		$count = $this->db->get_var( $sql );
		if ( ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
		return (int) $count;
	}

	/** @phpstan-impure Clears diagnostics before preparing a checked statement. */
	private function prepared( string $format, array $params ): string {
		$this->db->last_error = '';
		$sql = $this->db->prepare( $format, ...$params );
		if ( ! is_string( $sql ) || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
		return $sql;
	}

	private function clean( $diagnostic ): bool { return is_string( $diagnostic ) && '' === $diagnostic; }
}
