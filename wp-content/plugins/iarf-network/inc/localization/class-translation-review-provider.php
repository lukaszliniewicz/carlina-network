<?php
/**
 * The Network's answer to the translation review contract (v1).
 *
 * The contract is `contracts/review/v1/README.md`; every response built here
 * validates against `tests/review-v1/schemas/review-v1.schema.json`. The two
 * translation stores own the text, the person rule and the version history;
 * this layer composes them into the contract's routes, provider registration
 * and MCP tool.
 *
 * @package IARF_Network
 */
if ( ! defined( 'ABSPATH' ) ) exit;
if ( ! class_exists( 'IARF_Translation_Record', false ) ) require_once __DIR__ . '/class-translation-record.php';

if ( ! class_exists( 'IARF_Translation_Language_Policy', false ) ) {
	require_once __DIR__ . '/class-translation-language-policy.php';
}

/**
 * Feed posts and events, reviewed by hand through one set of routes.
 */
final class IARF_Translation_Review_Provider {
	/** The Events-owned public population, read once per request. */
	private static ?array $event_population = null;

	/** Set when the bounded event population could not be read in this request. */
	private static ?string $event_population_error = null;

	/** The owner in the review contract. */
	public const OWNER = 'network';

	/** The route base under the `iarf/v1` namespace. */
	public const REST_BASE = 'iarf/v1/translation-review';

	/** The contract revision every response carries. */
	public const VERSION = 1;

	/** The kinds this owner serves, and their labels. Courses and sessions open in the course workspace, not this editor. */
	public const KINDS = [ 'activity' => 'Feed posts', 'event' => 'Events', 'course' => 'Courses', 'session' => 'Sessions', 'subtitle' => 'Subtitles' ];

	/** Kinds reviewed elsewhere, reached by link from the queue. */
	private const LINK_KINDS = [ 'course', 'session' ];

	/** Per-request cache of LMS readable courses/sessions, keyed user:language. */
	private static ?array $lms_access_cache = null;

	/** Per-request cache of LMS queue candidates, keyed by their arguments. */
	private static array $lms_candidates_cache = [];
	/** Full LMS rows per user, language and candidate set, for this request. */
	private static array $lms_rows_cache = [];
	/** Pandrator projects read by id for this request. */
	private static array $pandrator_projects = [];

	/** Per-request memo of whether the LMS course table is there. */
	private static ?bool $lms_ready_cache = null;

	/** Per-request memo of the LMS catalogue answer, keyed by user: it does not depend on the language being answered for. */
	private static array $catalogue_access_cache = [];

	/** Per-request cache of subtitle queue candidates, keyed by their arguments. */
	private static array $subtitle_candidates_cache = [];

	/** Per-request memo of Pandrator projects already probed for a queue refresh. */
	private static array $subtitle_refreshed = [];

	/** A model's own label, as the contract's schema words it. */
	public const WORKER_PATTERN = '^[A-Za-z0-9][A-Za-z0-9 ._:/()+-]{0,79}$';

	/** Every public helper method this file calls (README section 4). */
	public const HELPER_METHODS = [ 'is_person_request', 'role', 'scopes', 'can', 'normalize_language', 'valid_ref', 'ref_kind', 'providers' ];

	/** Hook the provider into WordPress. */
	public static function register_hooks(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		add_filter( 'iarf_translation_review_providers', [ __CLASS__, 'filter_providers' ], 10, 1 );
		add_filter( 'iarf_theme_served_review_item', [ __CLASS__, 'filter_theme_served_review_item' ], 10, 1 );
		if ( ! class_exists( 'IARF_Pandrator_Subtitle_Outbox', false ) ) require_once __DIR__ . '/class-pandrator-subtitle-outbox.php';
		IARF_Pandrator_Subtitle_Outbox::register_hooks();
	}

	/**
	 * Declare the owner on the review providers filter (README section 6), only when ready.
	 *
	 * @param mixed $providers Providers so far.
	 * @return mixed
	 */
	public static function filter_providers( $providers ) {
		if ( ! is_array( $providers ) || ! self::ready() ) return $providers;
		$kinds = [
			[ 'kind' => 'activity', 'label' => __( 'Feed posts', 'iarf-network' ), 'opens' => 'editor' ],
		];
		if ( self::events_enabled() ) $kinds[] = [ 'kind' => 'event', 'label' => __( 'Events', 'iarf-network' ), 'opens' => 'editor' ];
		$kinds[] = [ 'kind' => 'course', 'label' => __( 'Courses', 'iarf-network' ), 'opens' => 'link' ];
		$kinds[] = [ 'kind' => 'session', 'label' => __( 'Sessions', 'iarf-network' ), 'opens' => 'link' ];
		$kinds[] = [ 'kind' => 'subtitle', 'label' => __( 'Subtitles', 'iarf-network' ), 'opens' => 'editor' ];
		$providers[] = [
			'id' => self::OWNER,
			'label' => __( 'Network', 'iarf-network' ),
			'version' => self::VERSION,
			'rest_base' => self::REST_BASE,
			'kinds' => $kinds,
			'features' => [ 'history', 'suggestions', 'waiting' ],
			'rows' => [ __CLASS__, 'rows' ],
		];
		return $providers;
	}

	/** Whether event translations are switched on. */
	private static function events_enabled(): bool {
		if ( ! class_exists( 'IARF_Content_Translation_Schema', false ) ) require_once __DIR__ . '/class-content-translation-schema.php';
		return ! empty( IARF_Content_Translation_Schema::status()['enabled'] );
	}

	/** Whether both stores are ready, the loaded helper is revision 5 with every method used here, and the suggestions table is there. */
	public static function ready(): bool {
		if ( ! class_exists( 'IARF_Activity_Translation_Schema', false ) ) require_once __DIR__ . '/class-activity-translation-schema.php';
		if ( ! class_exists( 'IARF_Content_Translation_Schema', false ) ) require_once __DIR__ . '/class-content-translation-schema.php';
		if ( ! function_exists( 'iarf_translation_review_ready_v1' ) ) return false;
		if ( ! iarf_translation_review_ready_v1( 5, self::HELPER_METHODS ) ) return false;
		$activity = IARF_Activity_Translation_Schema::status();
		$event = IARF_Content_Translation_Schema::status();
		return ! empty( $activity['ready'] ) && ! empty( $event['ready'] ) && IARF_Activity_Translation_Schema::suggestions_ready();
	}

	/** Forget the request's source reads; a test or a long-running process may swap stores. */
	public static function reset_request_cache(): void {
		self::$event_population = null;
		self::$event_population_error = null;
		self::$lms_access_cache = null;
		self::$lms_candidates_cache = [];
		self::$lms_rows_cache = [];
		self::$pandrator_projects = [];
		self::$lms_ready_cache = null;
		self::$catalogue_access_cache = [];
		self::$subtitle_candidates_cache = [];
		self::$subtitle_refreshed = [];
		if ( class_exists( 'IARF_Pandrator_Subtitle_Store', false ) ) IARF_Pandrator_Subtitle_Store::reset_cache();
	}

	/** The database handle. */
	private static function db() {
		global $wpdb;
		return $wpdb;
	}

	/** The prefixes of the languages the Network serves, `en` never among them. */
	public static function served_languages(): array {
		$languages = [];
		foreach ( function_exists( 'iarf_network_public_content_languages' ) ? (array) iarf_network_public_content_languages() : [] as $language ) {
			$code = self::primary( (string) $language );
			if ( '' !== $code && IARF_Translation_Language_Policy::source_language() !== $code && ! in_array( $code, $languages, true ) ) $languages[] = $code;
		}
		return $languages;
	}

	/** The lowercased primary subtag of a tag. */
	private static function primary( string $tag ): string {
		$code = strtolower( (string) strtok( str_replace( '_', '-', trim( $tag ) ), '-' ) );
		return 1 === preg_match( '/^[a-z]{2,8}$/D', $code ) ? $code : '';
	}

	/** Whether a user is staff of this owner. */
	public static function is_staff( int $user_id = 0 ): bool {
		$user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
		return $user_id > 0 && user_can( $user_id, 'manage_options' );
	}

	/**
	 * What a user may read in one language: whole kinds and named refs.
	 *
	 * @return array{role:string,kinds:list<string>,refs:list<string>}|null
	 */
	public static function access( int $user_id, string $language ): ?array {
		$language = self::primary( $language );
		if ( $user_id <= 0 || '' === $language || ! in_array( $language, self::served_languages(), true ) ) return null;
		$all = array_keys( self::KINDS );
		if ( self::is_staff( $user_id ) ) return [ 'role' => 'staff', 'kinds' => $all, 'refs' => [] ];
		$scopes = IARF_Translation_Review_V1::scopes( $user_id, $language, self::OWNER );
		$kinds = $scopes['all'] ? $all : array_values( array_intersect( $all, $scopes['kinds'] ) );
		$refs = [];
		foreach ( $scopes['refs'] as $ref ) {
			$kind = (string) IARF_Translation_Review_V1::ref_kind( (string) $ref );
			if ( isset( self::KINDS[ $kind ] ) && null !== self::parse_ref( (string) $ref ) ) $refs[] = (string) $ref;
		}
		$role = IARF_Translation_Review_V1::role( $user_id, $language, self::OWNER );
		// Course and session rows follow LMS working-text access, which the
		// shared grants alone do not describe (direct assignments, declared
		// reviewers, bound invitations and course managers all read there).
		$lms = self::lms_access( $user_id, $language );
		// Only a person whose LMS answer is unbounded or names at least one
		// course gains the LMS kinds; otherwise every signed-in member would
		// be a reviewer in every language.
		if ( null !== $lms && ( $lms['unbounded'] || [] !== $lms['courses'] ) ) {
			foreach ( $lms['kinds'] as $kind ) if ( ! in_array( $kind, $kinds, true ) ) $kinds[] = $kind;
			$refs = array_values( array_unique( array_merge( $refs, $lms['refs'] ) ) );
			if ( null === $role && [] !== $kinds ) $role = 'reviewer';
		}
		if ( [] === $kinds && [] === $refs ) return null;
		return null === $role ? null : [ 'role' => $role, 'kinds' => $kinds, 'refs' => $refs ];
	}

	/** The languages a user may read, in the site's order. */
	public static function languages_for( int $user_id ): array {
		$out = [];
		foreach ( self::served_languages() as $language ) if ( null !== self::access( $user_id, $language ) ) $out[] = $language;
		return $out;
	}

	// ------------------------------------------------------------------
	// Refs
	// ------------------------------------------------------------------

	/** The ref for one store key or activity id. */
	private static function ref_of( string $kind, string $key ): string {
		if ( 'activity' === $kind ) return 'activity.' . (int) $key;
		if ( 'course' === $kind || 'session' === $kind || 'subtitle' === $kind ) return $kind . '.' . (int) $key;
		return 'event.' . ( 0 === strpos( $key, 'series:' ) ? 'series-' . substr( $key, 7 ) : substr( $key, 6 ) );
	}

	/**
	 * A ref as its kind and store key.
	 *
	 * @return array{kind:string,key:string}|null Null for anything this owner did not mint.
	 */
	public static function parse_ref( string $ref ): ?array {
		if ( 1 !== preg_match( '/^([a-z][a-z0-9_]{0,31})\.([A-Za-z0-9_-]{1,64})$/D', $ref, $match ) || ! isset( self::KINDS[ $match[1] ] ) ) return null;
		if ( 'activity' === $match[1] ) return 1 === preg_match( '/^[1-9][0-9]{0,17}$/D', $match[2] ) ? [ 'kind' => 'activity', 'key' => $match[2] ] : null;
		if ( 'course' === $match[1] || 'session' === $match[1] || 'subtitle' === $match[1] ) return 1 === preg_match( '/^[1-9][0-9]{0,17}$/D', $match[2] ) ? [ 'kind' => $match[1], 'key' => $match[2] ] : null;
		if ( 1 === preg_match( '/^series-([a-zA-Z0-9-]{1,36})$/D', $match[2], $series ) ) return [ 'kind' => 'event', 'key' => 'series:' . $series[1] ];
		return 1 === preg_match( '/^[1-9][0-9]{0,17}$/D', $match[2] ) ? [ 'kind' => 'event', 'key' => 'event:' . $match[2] ] : null;
	}

	/** The translation store's kind for a review kind. */
	private static function store_kind( string $kind ): string {
		if ( 'subtitle' === $kind ) return 'subtitle';
		return 'activity' === $kind ? 'activity' : 'cal_event';
	}

	/** Whether an access scope covers one item. */
	private static function covered( array $access, string $ref, string $kind ): bool {
		if ( in_array( $kind, $access['kinds'], true ) ) return true;
		return in_array( $ref, $access['refs'], true );
	}

	// ------------------------------------------------------------------
	// Queue SQL
	// ------------------------------------------------------------------

	/** An identifier for a plugin or BuddyPress table. */
	private static function table( string $name ): string {
		$db = self::db();
		if ( 'activity' === $name || 'activity_meta' === $name ) {
			$bp = function_exists( 'buddypress' ) ? buddypress() : null;
			if ( 'activity' === $name ) return (string) ( $bp->activity->table_name ?? $db->prefix . 'bp_activity' );
			return (string) ( $bp->activity->table_name_meta ?? $db->prefix . 'bp_activity_meta' );
		}
		if ( 'activity_translations' === $name ) return IARF_Activity_Translation_Schema::tables( $db )['translations'];
		if ( 'event_translations' === $name ) return IARF_Content_Translation_Schema::tables( $db )['translations'];
		if ( 'versions' === $name ) return IARF_Translation_Record::versions_table( $db );
		if ( 'suggestions' === $name ) return IARF_Activity_Translation_Schema::tables( $db )['suggestions'];
		throw new InvalidArgumentException( 'Unknown review table.' );
	}

	/**
	 * The population of feed posts: public main-feed updates and their public replies,
	 * minus course, LMS and meeting material. Visibility and parent drift stay in PHP.
	 */
	private static function activity_from(): string {
		$activity = self::table( 'activity' );
		$meta = self::table( 'activity_meta' );
		$translations = self::table( 'activity_translations' );
		$versions = self::table( 'versions' );
		$free = static function ( string $alias ) use ( $meta ): string {
			return 'NOT EXISTS ( SELECT 1 FROM ' . $meta . ' m WHERE m.activity_id = ' . $alias . '.id AND ('
				. "( m.meta_key IN ( 'iarf_meeting_id', 'iarf_lms_course_id' ) AND COALESCE( m.meta_value, '' ) NOT IN ( '', '0' ) )"
				. " OR ( m.meta_key = 'iarf_activity_tags' AND LOWER( COALESCE( m.meta_value, '' ) ) REGEXP '(^|[,;[:space:]])(course-[0-9]+|lms)([,;[:space:]]|$)' ) ) )";
		};
		return 'FROM ' . $activity . ' a '
			. 'JOIN ' . $activity . ' r ON r.id = IF( a.type = \'activity_comment\', a.item_id, a.id ) '
			. 'LEFT JOIN ' . $activity . ' p ON p.id = a.secondary_item_id AND a.type = \'activity_comment\' '
			. 'LEFT JOIN ' . $translations . ' t ON t.activity_id = a.id AND t.target_language = %s '
			. 'LEFT JOIN ' . $versions . ' v ON v.id = t.live_version_id '
			. 'WHERE a.type IN ( \'activity_update\', \'activity_comment\' ) AND a.is_spam = 0 '
			. 'AND r.type = \'activity_update\' AND r.component = \'activity\' AND r.hide_sitewide = 0 AND r.is_spam = 0 '
			. 'AND ( a.type <> \'activity_comment\' OR a.hide_sitewide = 0 ) '
			. 'AND ' . $free( 'a' ) . ' AND ' . $free( 'r' ) . ' AND ' . $free( 'p' );
	}

	/** The queue's form of the activity digest, over its `a` and `r` aliases. */
	private static function activity_digest_sql(): string {
		return IARF_Translation_Record::activity_digest_sql( self::table( 'activity_meta' ) );
	}

	/** The shared projection of the activity queue. */
	private static function activity_columns(): string {
		$suggestions = self::table( 'suggestions' );
		return 'a.id AS item_id, \'activity\' AS item_kind, CAST( a.id AS CHAR ) AS item_key, a.content AS sort_title, a.content AS source_title_raw, '
			. 'a.type AS item_type, r.content AS root_content_raw, NULL AS source_description_raw, v.title AS live_title, a.date_recorded AS source_date, '
			. 't.working_revision AS working_revision, t.active_revision AS live_revision, t.live_mode, t.working_status, t.has_draft, '
			. 't.updated_at AS translation_updated_at, t.live_version_id, v.published_at, v.published_by, v.worker, v.machine_check, v.accepted_by, v.accepted_at, v.accepted_via, '
			. '(' . self::condition( 'source_changed', self::activity_digest_sql() ) . ') AS source_changed_flag, '
			. '( SELECT COUNT(*) FROM ' . $suggestions . ' sg WHERE sg.source_kind = \'activity\' AND sg.source_key = CAST( a.id AS CHAR ) AND sg.target_language = t.target_language AND sg.state = \'open\' ) AS suggestion_count';
	}

	/** The queue's condition list as SQL: every condition joined, or a true one when there is none. */
	private static function where_sql( array $where ): string {
		return [] === $where ? '1 = 1' : implode( ' AND ', $where );
	}

	/** One state or flag condition over the queue's aliases. */
	private static function condition( string $name, string $digest ): string {
		$live = 't.live_mode IS NOT NULL';
		switch ( $name ) {
			case 'missing': return 't.live_mode IS NULL';
			case 'to_review': return "( {$live} AND t.live_mode = 'model' )";
			case 'reviewed': return "( {$live} AND t.live_mode = 'review' )";
			case 'source_changed': return "( ( {$live} AND NOT ( t.live_source_digest <=> {$digest} ) ) OR ( t.live_mode IS NULL AND t.working_source_digest IS NOT NULL AND NOT ( t.working_source_digest <=> {$digest} ) ) )";
			case 'has_draft': return 't.has_draft = 1';
			case 'submitted': return "t.working_status = 'in_review'";
		}
		return '1 = 0';
	}

	/** One run-selector state over the queue's aliases, as the translation contract defines it. */
	private static function run_condition( string $name, string $digest ): string {
		switch ( $name ) {
			case 'missing': return "( t.live_mode IS NULL AND NOT ( t.working_written_as <=> 'model' ) )";
			case 'source_changed': return self::condition( 'source_changed', $digest );
			case 'unchecked': return "( ( t.has_draft = 1 AND t.working_written_as = 'model' AND ( t.working_source_digest <=> {$digest} ) ) OR ( NOT ( t.has_draft = 1 AND t.working_written_as = 'model' ) AND t.live_mode = 'model' AND v.machine_check IS NULL AND ( t.live_source_digest <=> {$digest} ) ) )";
		}
		return '1 = 0';
	}

	/**
	 * One page of the activity run population: the provider's own population and
	 * state conditions, in ascending id order past the cursor. The run service
	 * applies every start rule again to each row it examines.
	 *
	 * @param list<string> $states Run states to match (any of them).
	 * @return list<array<string,mixed>>
	 */
	public static function run_activity_page( string $language, array $states, ?string $since_utc, ?int $after_id, int $limit ): array {
		$db = self::db();
		$conds = [];
		foreach ( $states as $state ) $conds[] = self::run_condition( (string) $state, self::activity_digest_sql() );
		$where = [] === $conds ? '1 = 0' : '( ' . implode( ' OR ', $conds ) . ' )';
		$sql = 'SELECT /* run_page */ a.id AS item_id, t.live_mode, t.working_written_as, t.has_draft, t.live_version_id, v.machine_check AS version_machine_check '
			. self::activity_from() . ' AND ' . $where;
		$args = [ $language ];
		if ( null !== $since_utc ) { $sql .= ' AND a.date_recorded >= %s'; $args[] = $since_utc; }
		if ( null !== $after_id ) { $sql .= ' AND a.id > %d'; $args[] = $after_id; }
		$sql .= ' ORDER BY a.id ASC LIMIT %d';
		$args[] = $limit;
		$rows = $db->get_results( $db->prepare( $sql, $args ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) ( $db->last_error ?? '' ) ) throw new RuntimeException( 'Activity run page unavailable.' );
		return $rows;
	}

	/**
	 * Counts by run state over the whole activity population, in bounded memory.
	 *
	 * @param list<string> $states States to count.
	 * @return array<string,int>
	 */
	public static function run_activity_counts( string $language, array $states, ?string $since_utc, bool $exclude_person_working ): array {
		$db = self::db();
		$select = [];
		foreach ( $states as $state ) {
			$select[] = 'SUM( CASE WHEN ' . self::run_condition( (string) $state, self::activity_digest_sql() ) . ' THEN 1 ELSE 0 END ) AS run_' . (string) $state;
		}
		if ( [] === $select ) return [];
		$sql = 'SELECT /* run_counts */ ' . implode( ', ', $select ) . ' ' . self::activity_from() . ' AND 1 = 1';
		$args = [ $language ];
		if ( $exclude_person_working ) { $sql .= ' AND ' . self::run_exclusion_sql(); }
		if ( null !== $since_utc ) { $sql .= ' AND a.date_recorded >= %s'; $args[] = $since_utc; }
		$conds = [];
		foreach ( $states as $state ) $conds[] = self::run_condition( (string) $state, self::activity_digest_sql() );
		$sql = 'SELECT /* run_counts */ SUM( CASE WHEN ( ' . implode( ' OR ', $conds ) . ' ) THEN 1 ELSE 0 END ) AS run_total, ' . substr( $sql, strlen( 'SELECT /* run_counts */ ' ) );
		$row = $db->get_row( $db->prepare( $sql, $args ), ARRAY_A );
		if ( ! is_array( $row ) || '' !== (string) ( $db->last_error ?? '' ) ) throw new RuntimeException( 'Activity run counts unavailable.' );
		$counts = [];
		foreach ( $states as $state ) $counts[ (string) $state ] = (int) ( $row[ 'run_' . (string) $state ] ?? 0 );
		$counts['__total'] = (int) ( $row['run_total'] ?? 0 );
		return $counts;
	}

	/** Exclusions a translate overview applies where the columns can tell: a person's or an awaiting-review working text. Null-safe over the LEFT JOIN. */
	private static function run_exclusion_sql(): string {
		return "NOT ( t.working_written_as <=> 'person' ) AND NOT ( t.working_status <=> 'in_review' )";
	}

	/** The provider's bounded public event population, store key to source row. */
	public static function run_event_population(): array {
		$population = self::event_population();
		if ( null !== self::$event_population_error ) throw new RuntimeException( 'Event population unavailable.' );
		return $population;
	}

	/** The stored translation columns of event keys for runs, working authorship included. */
	public static function run_event_heads( array $keys, string $language ): array {
		$db = self::db();
		$table = self::table( 'event_translations' );
		$out = [];
		foreach ( array_chunk( array_values( $keys ), 100 ) as $chunk ) {
			$slots = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$sql = $db->prepare( "SELECT source_key,working_revision,published_revision,working_status,working_written_as,has_draft,live_mode,live_source_digest,working_source_digest,live_version_id,updated_at FROM %i WHERE source_kind='cal_event' AND target_language=%s AND source_key IN ($slots)", array_merge( [ $table, $language ], $chunk ) );
			$rows = $db->get_results( $sql, ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : [] as $row ) $out[ (string) $row['source_key'] ] = $row;
		}
		return $out;
	}

	/** The live version rows event keys point at, for the run machine-check facts. */
	public static function run_versions_by_id( array $ids ): array {
		return self::versions_by_id( $ids );
	}

	/**
	 * The WHERE conditions of the activity queue.
	 *
	 * @param array{role:string,kinds:list<string>,refs:list<string>} $access Access.
	 * @param array<string,mixed> $args `filter`, `search`, `refs`, `within`.
	 * @return list<string>
	 */
	private static function activity_conditions( array $access, array $args ): array {
		$db = self::db();
		$where = [];
		if ( ! in_array( 'activity', $access['kinds'], true ) ) {
			$refs = [];
			foreach ( $access['refs'] as $ref ) {
				$parsed = self::parse_ref( $ref );
				if ( null !== $parsed && 'activity' === $parsed['kind'] ) $refs[] = (int) $parsed['key'];
			}
			if ( [] === $refs ) return [ '1 = 0' ];
			$where[] = $db->prepare( 'a.id IN (' . implode( ',', array_fill( 0, count( $refs ), '%d' ) ) . ')', $refs );
		}
		if ( ! empty( $args['within'] ) ) $where[] = '1 = 0';
		$filter = (string) ( $args['filter'] ?? 'all' );
		if ( 'suggestions' === $filter ) $where[] = 'EXISTS ( SELECT 1 FROM ' . self::table( 'suggestions' ) . ' sg WHERE sg.source_kind = \'activity\' AND sg.source_key = CAST( a.id AS CHAR ) AND sg.target_language = t.target_language AND sg.state = \'open\' )';
		elseif ( 'all' !== $filter && '' !== $filter ) $where[] = self::condition( $filter, self::activity_digest_sql() );
		if ( isset( $args['search'] ) && '' !== (string) $args['search'] ) $where[] = $db->prepare( 'a.content LIKE %s', '%' . $db->esc_like( (string) $args['search'] ) . '%' );
		if ( isset( $args['refs'] ) && [] !== $args['refs'] ) {
			$ids = [];
			foreach ( $args['refs'] as $ref ) {
				$parsed = self::parse_ref( (string) $ref );
				if ( null !== $parsed && 'activity' === $parsed['kind'] ) $ids[] = (int) $parsed['key'];
			}
			if ( [] === $ids ) return [ '1 = 0' ];
			$where[] = $db->prepare( 'a.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids );
		}
		return $where;
	}

	/** How many activity rows the filter matches. */
	private static function activity_count( string $language, array $access, array $args ): int {
		$db = self::db();
		$sql = 'SELECT COUNT(*) AS n ' . self::activity_from() . ' AND ' . self::where_sql( self::activity_conditions( $access, $args ) );
		return (int) $db->get_var( $db->prepare( $sql, $language ) );
	}

	/** One slice of the activity queue, in the requested order. */
	private static function activity_page( string $language, array $access, array $args, int $offset, int $limit ): array {
		$db = self::db();
		$order = 'updated' === (string) ( $args['orderby'] ?? 'title' )
			? 'translation_updated_at IS NULL, translation_updated_at DESC, source_date DESC, item_id DESC'
			: 'sort_title ASC, item_id ASC';
		$sql = 'SELECT ' . self::activity_columns() . ' ' . self::activity_from() . ' AND ' . self::where_sql( self::activity_conditions( $access, $args ) )
			. ' ORDER BY ' . $order . $db->prepare( ' LIMIT %d OFFSET %d', $limit, $offset );
		$rows = $db->get_results( $db->prepare( $sql, $language ), ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * The Events-owned public population, one provider occurrence per store key.
	 *
	 * The Events module reads its own table; this list is bounded there because
	 * the public event population is small.
	 *
	 * @return array<string,array<string,mixed>> Store key to source row.
	 */
	private static function event_population(): array {
		if ( null !== self::$event_population ) return self::$event_population;
		self::$event_population = [];
		try {
			if ( ! class_exists( 'IARF_Cal_Event_Translation_Source', false ) ) require_once dirname( __DIR__ ) . '/modules/events/calendar/includes/class-iarf-cal-translation-source.php';
			$source = new IARF_Cal_Event_Translation_Source( self::db() );
			foreach ( $source->review_population() as $row ) {
				$key = self::event_key( $row );
				if ( null === $key || isset( self::$event_population[ $key ] ) ) continue;
				self::$event_population[ $key ] = $row;
			}
		} catch ( Throwable $error ) {
			self::$event_population = [];
			self::$event_population_error = $error->getMessage();
		}
		return self::$event_population;
	}

	/** The store key of one event row. */
	private static function event_key( array $row ): ?string {
		$id = (int) ( $row['id'] ?? 0 );
		if ( $id < 1 ) return null;
		$recurrence = trim( (string) ( $row['recurrence_id'] ?? '' ) );
		if ( '' === $recurrence ) return 'event:' . $id;
		return 1 === preg_match( '/^[a-zA-Z0-9-]{1,36}$/D', $recurrence ) ? 'series:' . $recurrence : null;
	}

	/** The Events-owned provider occurrence of one key, when it is a public page. */
	private static function event_source_row( string $key ): ?array {
		try {
			if ( ! class_exists( 'IARF_Cal_Event_Translation_Source', false ) ) require_once dirname( __DIR__ ) . '/modules/events/calendar/includes/class-iarf-cal-translation-source.php';
			$source = new IARF_Cal_Event_Translation_Source( self::db() );
			return $source->review_provider_row( $key );
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/** The stored translation columns of the event keys, in one query per hundred. */
	private static function event_translations( array $keys, string $language ): array {
		$db = self::db();
		$table = self::table( 'event_translations' );
		$out = [];
		foreach ( array_chunk( array_values( $keys ), 100 ) as $chunk ) {
			$slots = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$sql = $db->prepare( "SELECT source_key,working_revision,published_revision,working_status,has_draft,live_mode,live_source_digest,working_source_digest,live_version_id,updated_at FROM %i WHERE source_kind='cal_event' AND target_language=%s AND source_key IN ($slots)", array_merge( [ $table, $language ], $chunk ) );
			$rows = $db->get_results( $sql, ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : [] as $row ) $out[ (string) $row['source_key'] ] = $row;
		}
		return $out;
	}

	/** The live version rows a page of event items points at, in one query per hundred. */
	private static function versions_by_id( array $ids ): array {
		$db = self::db();
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( $id ) => $id > 0 ) ) );
		$out = [];
		foreach ( array_chunk( $ids, 100 ) as $chunk ) {
			$sql = $db->prepare( 'SELECT id,title,published_at,published_by,worker,machine_check,accepted_by,accepted_at,accepted_via FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( [ self::table( 'versions' ) ], $chunk ) );
			$rows = $db->get_results( $sql, ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : [] as $row ) $out[ (int) $row['id'] ] = $row;
		}
		return $out;
	}

	/**
	 * The event rows the filter, the scope and the search match, in queue order.
	 *
	 * The population is merged with this owner's own translation rows and the
	 * live versions they point at, all in PHP. A bounded read (1000 public
	 * events) makes that safe; the bound is stated in the Events source.
	 */
	private static function event_candidates( string $language, array $access, array $args ): array {
		if ( ! self::events_enabled() ) return [];
		$population = self::event_population();
		if ( [] === $population || ! empty( $args['within'] ) ) return [];
		$filter = (string) ( $args['filter'] ?? 'all' );
		if ( 'waiting' === $filter ) return [];
		$whole = in_array( 'event', $access['kinds'], true );
		$named = [];
		if ( ! $whole ) {
			foreach ( $access['refs'] as $ref ) {
				$parsed = self::parse_ref( $ref );
				if ( null !== $parsed && 'event' === $parsed['kind'] ) $named[ $parsed['key'] ] = true;
			}
			if ( [] === $named ) return [];
		}
		$requested = null;
		if ( isset( $args['refs'] ) && [] !== $args['refs'] ) {
			$requested = [];
			foreach ( $args['refs'] as $ref ) {
				$parsed = self::parse_ref( (string) $ref );
				if ( null !== $parsed && 'event' === $parsed['kind'] ) $requested[ $parsed['key'] ] = true;
			}
			if ( [] === $requested ) return [];
		}
		$rows = [];
		foreach ( $population as $key => $source ) {
			if ( ! $whole && ! isset( $named[ $key ] ) ) continue;
			if ( null !== $requested && ! isset( $requested[ $key ] ) ) continue;
			$rows[ $key ] = $source;
		}
		if ( [] === $rows ) return [];
		$translations = self::event_translations( array_keys( $rows ), $language );
		$versions = self::versions_by_id( array_map( static fn( $row ) => $row['live_version_id'] ?? 0, $translations ) );
		$suggestion_counts = self::open_counts_by_key( 'cal_event', $language );
		$out = [];
		foreach ( $rows as $key => $source ) {
			$t = $translations[ $key ] ?? null;
			$live = null !== $t && isset( $t['live_mode'] ) && '' !== (string) $t['live_mode'];
			$version = $live && (int) ( $t['live_version_id'] ?? 0 ) > 0 ? ( $versions[ (int) $t['live_version_id'] ] ?? null ) : null;
			$digest = (string) ( $source['source_digest'] ?? '' );
			$changed = $live
				? ( ! is_string( $t['live_source_digest'] ?? null ) || ! hash_equals( (string) $t['live_source_digest'], $digest ) )
				: ( is_string( $t['working_source_digest'] ?? null ) && ! hash_equals( (string) $t['working_source_digest'], $digest ) );
			$row = [
				'item_id' => (int) $source['id'], 'item_kind' => 'event', 'item_key' => $key,
				'sort_title' => (string) ( $source['title'] ?? '' ), 'source_title_raw' => (string) ( $source['title'] ?? '' ),
				'item_type' => null, 'root_content_raw' => null, 'source_description_raw' => (string) ( $source['description'] ?? '' ),
				'live_title' => is_array( $version ) ? ( $version['title'] ?? null ) : null,
				'source_date' => (string) ( $source['updated_at'] ?? '' ),
				'working_revision' => (int) ( $t['working_revision'] ?? 0 ), 'live_revision' => (int) ( $t['published_revision'] ?? 0 ),
				'live_mode' => $live ? (string) $t['live_mode'] : null, 'working_status' => $t['working_status'] ?? null,
				'has_draft' => (int) ( $t['has_draft'] ?? 0 ), 'translation_updated_at' => $t['updated_at'] ?? null,
				'live_version_id' => $t['live_version_id'] ?? null, 'published_at' => $version['published_at'] ?? null,
				'published_by' => $version['published_by'] ?? null, 'worker' => $version['worker'] ?? null,
				'machine_check' => $version['machine_check'] ?? null, 'accepted_by' => $version['accepted_by'] ?? null,
				'accepted_at' => $version['accepted_at'] ?? null, 'accepted_via' => $version['accepted_via'] ?? null,
				'source_changed_flag' => $changed ? 1 : 0,
				'suggestion_count' => (int) ( $suggestion_counts[ $key ] ?? 0 ),
			];
			if ( ! self::event_matches( $row, $args ) ) continue;
			$out[] = $row;
		}
		usort( $out, static function ( array $left, array $right ) use ( $args ): int {
			if ( 'updated' === (string) ( $args['orderby'] ?? 'title' ) ) {
				$order = strcmp( (string) ( $right['translation_updated_at'] ?? '' ), (string) ( $left['translation_updated_at'] ?? '' ) );
				if ( 0 !== $order ) return $order;
				$order = strcmp( (string) $right['source_date'], (string) $left['source_date'] );
				if ( 0 !== $order ) return $order;
				return (int) $right['item_id'] <=> (int) $left['item_id'];
			}
			$order = strcmp( (string) $left['sort_title'], (string) $right['sort_title'] );
			return 0 !== $order ? $order : (int) $left['item_id'] <=> (int) $right['item_id'];
		} );
		return $out;
	}

	/** Whether one event row matches the filter and the search. */
	private static function event_matches( array $row, array $args ): bool {
		$filter = (string) ( $args['filter'] ?? 'all' );
		if ( 'missing' === $filter && null !== $row['live_mode'] ) return false;
		if ( 'to_review' === $filter && 'model' !== (string) $row['live_mode'] ) return false;
		if ( 'reviewed' === $filter && 'review' !== (string) $row['live_mode'] ) return false;
		if ( 'source_changed' === $filter && 1 !== (int) $row['source_changed_flag'] ) return false;
		if ( 'has_draft' === $filter && 1 !== (int) $row['has_draft'] ) return false;
		if ( 'submitted' === $filter && 'in_review' !== (string) $row['working_status'] ) return false;
		if ( 'suggestions' === $filter && empty( $row['suggestion_count'] ) ) return false;
		$search = (string) ( $args['search'] ?? '' );
		if ( '' !== $search ) {
			$needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( $search ) : strtolower( $search );
			$haystack = ( function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $row['source_title_raw'] ) : strtolower( (string) $row['source_title_raw'] ) )
				. "\n" . ( function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) ( $row['live_title'] ?? '' ) ) : strtolower( (string) ( $row['live_title'] ?? '' ) ) );
			if ( false === strpos( $haystack, $needle ) ) return false;
		}
		return true;
	}

	// ------------------------------------------------------------------
	// Courses and sessions (opens: link, reviewed in the course workspace)
	// ------------------------------------------------------------------

	/** Whether the LMS translation-access service and its course table are present, memoised for the request. */
	private static function lms_ready(): bool {
		if ( null !== self::$lms_ready_cache ) return self::$lms_ready_cache;
		if ( ! class_exists( 'IARF_LMS_Translation_Access' ) ) return self::$lms_ready_cache = false;
		$db = self::db();
		if ( ! is_object( $db ) || ! isset( $db->prefix ) ) return self::$lms_ready_cache = false;
		$table = $db->prefix . 'iarf_lms_courses';
		try {
			$db->last_error = '';
			$found = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) );
		} catch ( Throwable $error ) {
			return self::$lms_ready_cache = false;
		}
		return self::$lms_ready_cache = $found === $table && '' === (string) ( $db->last_error ?? '' );
	}

	/**
	 * The LMS catalogue answer for one user, memoised for the request and
	 * keyed by user: it does not depend on the language lms_access() is
	 * answering for, so asking in a second language reuses it.
	 *
	 * @return array{courses:array<int,array<string,array<string,mixed>>>,all_languages:list<string>}
	 */
	private static function lms_catalogue_access( int $user_id ): array {
		if ( ! array_key_exists( $user_id, self::$catalogue_access_cache ) ) {
			self::$catalogue_access_cache[ $user_id ] = IARF_LMS_Translation_Access::catalogue_access( $user_id );
		}
		return self::$catalogue_access_cache[ $user_id ];
	}

	/**
	 * The courses and sessions one user may read in one language, through
	 * the LMS access service: bounded course IDs and readable session refs,
	 * or unbounded when staff or a whole-kind shared grant covers every
	 * course. Cached per request because the queue asks per language.
	 *
	 * @return array{kinds:list<string>,refs:list<string>,courses:list<int>,sessions:list<string>,unbounded:bool,course_wide:bool}|null
	 */
	private static function lms_access( int $user_id, string $language ): ?array {
		if ( ! self::lms_ready() ) return null;
		if ( null === self::$lms_access_cache ) self::$lms_access_cache = [];
		$key = $user_id . ':' . $language;
		if ( array_key_exists( $key, self::$lms_access_cache ) ) return self::$lms_access_cache[ $key ];
		$catalogue = self::lms_catalogue_access( $user_id );
		$unbounded = false;
		foreach ( $catalogue['all_languages'] as $code ) {
			if ( self::primary( (string) $code ) === $language ) { $unbounded = true; break; }
		}
		$out = [ 'kinds' => [ 'course', 'session', 'subtitle' ], 'refs' => [], 'courses' => [], 'sessions' => [], 'unbounded' => $unbounded, 'course_wide' => self::is_staff( $user_id ) ];
		if ( $unbounded && ! $out['course_wide'] ) {
			// A whole-kind grant reader is course-wide only when a covering
			// entry has no kind or the course kind; a session-kind entry
			// alone reads sessions, never the course entity itself.
			foreach ( IARF_Translation_Review_V1::grants( $user_id ) as $entry ) {
				if ( self::primary( (string) ( $entry['language'] ?? '' ) ) !== $language ) continue;
				$scope = is_array( $entry['scope'] ?? null ) ? $entry['scope'] : [];
				$scope_owner = $scope['owner'] ?? null;
				if ( null !== $scope_owner && self::OWNER !== $scope_owner ) continue;
				if ( ! isset( $scope['kind'] ) && ! isset( $scope['refs'] ) ) { $out['course_wide'] = true; break; }
				if ( isset( $scope['kind'] ) && 'course' === $scope['kind'] ) { $out['course_wide'] = true; break; }
			}
		}
		{
			foreach ( $catalogue['courses'] as $course_id => $by_language ) {
				$stored = null;
				foreach ( array_keys( (array) $by_language ) as $code ) {
					if ( self::primary( (string) $code ) === $language ) { $stored = (string) $code; break; }
				}
				if ( null === $stored ) continue;
				$course_id = (int) $course_id;
				$out['courses'][] = $course_id;
				$out['refs'][] = 'course.' . $course_id;
				foreach ( IARF_LMS_Translation_Access::course_entities( $course_id )['sessions'] as $top => $keys ) {
					if ( IARF_LMS_Translation_Access::can_read_entity( $user_id, $course_id, $stored, 'syllabus', (int) $top ) ) {
						$out['sessions'][] = 'session.' . (int) $top;
						$out['refs'][] = 'session.' . (int) $top;
					}
				}
			}
		}
		self::$lms_access_cache[ $key ] = $out;
		return $out;
	}

	/** The stored course language tag whose primary subtag is the served one. */
	private static function lms_stored_language( int $course_id, string $language ): ?string {
		foreach ( IARF_LMS_Translation_Access::target_languages( $course_id ) as $code ) {
			if ( self::primary( $code ) === $language ) return $code;
		}
		return null;
	}

	/**
	 * Batched LMS facts for a set of courses: course rows, top-level session
	 * rows, working localization rows in one language, and each course's
	 * published snapshot (revision row and its localization entries), plus
	 * each course's target languages. Five queries however many courses are
	 * asked for, chunked by 200 IDs.
	 *
	 * @param list<int> $course_ids Course IDs.
	 * @return array{courses:array<int,array<string,mixed>>,sessions:array<int,list<array<string,mixed>>>,localizations:array<int,array<string,array<string,mixed>>>,snapshots:array<int,array<string,mixed>>,languages:array<int,list<string>>}
	 */
	private static function lms_data( array $course_ids, string $language ): array {
		$db = self::db();
		$out = [ 'courses' => [], 'sessions' => [], 'localizations' => [], 'snapshots' => [], 'languages' => [] ];
		$course_ids = array_values( array_unique( array_filter( array_map( 'intval', $course_ids ), static fn( $id ) => $id > 0 ) ) );
		if ( [] === $course_ids || ! self::lms_ready() ) return $out;
		foreach ( array_chunk( $course_ids, 200 ) as $chunk ) {
			$slots = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$rows = $db->get_results( $db->prepare(
				"SELECT id,title,slug,published_revision_id,status,access_mode,requires_enrollment FROM %i WHERE id IN ($slots)",
				array_merge( [ $db->prefix . 'iarf_lms_courses' ], $chunk )
			), ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : [] as $row ) $out['courses'][ (int) $row['id'] ] = (array) $row;
			$rows = $db->get_results( $db->prepare(
				"SELECT course_id,language_code FROM %i WHERE course_id IN ($slots)",
				array_merge( [ $db->prefix . 'iarf_lms_course_languages' ], $chunk )
			), ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				$code = (string) ( $row['language_code'] ?? '' );
				if ( '' !== $code ) $out['languages'][ (int) $row['course_id'] ][] = $code;
			}
			$rows = $db->get_results( $db->prepare(
				"SELECT id,course_id,parent_id,title FROM %i WHERE course_id IN ($slots) ORDER BY parent_id ASC,sort_order ASC,id ASC",
				array_merge( [ $db->prefix . 'iarf_lms_syllabus' ], $chunk )
			), ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				if ( 0 === (int) ( $row['parent_id'] ?? 0 ) ) $out['sessions'][ (int) $row['course_id'] ][] = (array) $row;
			}
			$rows = $db->get_results( $db->prepare(
				"SELECT * FROM %i WHERE language_code = %s AND course_id IN ($slots)",
				array_merge( [ $db->prefix . 'iarf_lms_localizations' ], [ $language ], $chunk )
			), ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				$out['localizations'][ (int) $row['course_id'] ][ (string) $row['entity_type'] . ':' . (int) $row['entity_id'] ] = (array) $row;
			}
			$revision_ids = [];
			foreach ( $chunk as $course_id ) {
				$revision_id = (int) ( $out['courses'][ $course_id ]['published_revision_id'] ?? 0 );
				if ( $revision_id > 0 ) $revision_ids[] = $revision_id;
			}
			if ( [] !== $revision_ids ) {
				$rslots = implode( ',', array_fill( 0, count( $revision_ids ), '%d' ) );
				$rows = $db->get_results( $db->prepare(
					"SELECT id,course_id,payload,author_user_id,created_at,published_at FROM %i WHERE id IN ($rslots)",
					array_merge( [ $db->prefix . 'iarf_lms_course_revisions' ], $revision_ids )
				), ARRAY_A );
				foreach ( is_array( $rows ) ? $rows : [] as $row ) {
					$payload = json_decode( (string) ( $row['payload'] ?? '' ), true );
					$entries = [];
					foreach ( is_array( $payload['localizations'] ?? null ) ? $payload['localizations'] : [] as $entry ) {
						if ( ! is_array( $entry ) ) continue;
						$code = self::primary( (string) ( $entry['language_code'] ?? $entry['language'] ?? '' ) );
						if ( $code !== $language ) continue;
						$entries[ (string) ( $entry['entity_type'] ?? '' ) . ':' . (int) ( $entry['entity_id'] ?? 0 ) ] = (array) $entry;
					}
					$out['snapshots'][ (int) $row['course_id'] ] = [
						'revision_id' => (int) $row['id'],
						'author_user_id' => (int) ( $row['author_user_id'] ?? 0 ),
						'published_at' => $row['published_at'] ?? null,
						'created_at' => $row['created_at'] ?? null,
						'entries' => $entries,
					];
				}
			}
		}
		return $out;
	}

	/**
	 * How one entity's contract state and flags read from its working row
	 * and its live (published snapshot) entry.
	 *
	 * Live is the snapshot entry frozen at publication; working is the
	 * localization row. Promotion flips the working row to published, so it
	 * matches live until the next save demotes it to draft while the
	 * snapshot stays as published. A person approved the live text when
	 * reviewed_via says person, or legacy NULL with a reviewer set and
	 * manual provenance; anything else live was published without a
	 * person's approval and is to_review.
	 *
	 * @return array{state:string,flags:array{source_changed:bool,has_draft:bool,submitted:bool},person:bool}
	 */
	private static function lms_facts( ?array $working, ?array $live ): array {
		$person = false;
		if ( null !== $live ) {
			$via = $live['reviewed_via'] ?? null;
			if ( 'person' === $via ) $person = true;
			elseif ( 'agent' !== $via ) {
				$person = (int) ( $live['reviewer_user_id'] ?? 0 ) > 0 && 'manual' === (string) ( $live['provenance'] ?? '' );
			}
		}
		$has_draft = false;
		if ( null !== $working ) {
			if ( null === $live ) {
				$has_draft = '' !== trim( (string) ( $working['title'] ?? '' ) ) || '' !== trim( (string) ( $working['description'] ?? '' ) );
			} else {
				$has_draft = 'published' !== (string) ( $working['workflow_status'] ?? $working['status'] ?? '' )
					|| (string) ( $working['title'] ?? '' ) !== (string) ( $live['title'] ?? '' )
					|| (string) ( $working['description'] ?? '' ) !== (string) ( $live['description'] ?? '' )
					|| ( '' !== (string) ( $live['source_hash'] ?? '' ) && (string) ( $working['source_hash'] ?? '' ) !== (string) $live['source_hash'] );
			}
		}
		return [
			'state' => null === $live ? 'missing' : ( $person ? 'reviewed' : 'to_review' ),
			'flags' => [
				'source_changed' => null !== $working && ! empty( $working['is_stale'] ),
				'has_draft' => $has_draft,
				'submitted' => null !== $working && 'in_review' === (string) ( $working['workflow_status'] ?? $working['status'] ?? '' ),
				'waiting' => false,
			],
			'person' => $person,
		];
	}

	/** The workspace address for one course (and session) in one language. */
	private static function lms_open_url( array $course, string $language, ?int $session_id ): ?string {
		if ( ! function_exists( 'home_url' ) ) return null;
		$slug = trim( (string) ( $course['slug'] ?? '' ) );
		$path = 'network/courses/' . rawurlencode( '' !== $slug ? $slug : (string) (int) $course['id'] ) . '/manage/translations?language=' . rawurlencode( $language );
		if ( null !== $session_id ) $path .= '&session=' . $session_id;
		$url = (string) home_url( $path );
		return 1 === preg_match( '~^https?://[^\x00-\x20\x7f]+$~D', $url ) ? $url : null;
	}

	/**
	 * Item rows for the given courses in one language, honouring LMS read
	 * access. $only_refs limits to named course/session refs; otherwise
	 * every readable course and session is listed.
	 *
	 * @param list<int> $course_ids Candidate courses.
	 * @param list<string>|null $only_refs Refs to build, or null for all.
	 * @return list<array<string,mixed>> Item rows in contract shape.
	 */
	private static function lms_rows( string $language, int $user_id, array $course_ids, ?array $only_refs = null ): array {
		$lms = self::lms_access( $user_id, $language );
		if ( null === $lms ) return [];
		$data = self::lms_data( $course_ids, $language );
		$want = null !== $only_refs ? array_fill_keys( $only_refs, true ) : null;
		$built = [];
		$user_ids = [];
		// Readability for the unbounded listing is decided from the batched
		// rows themselves (staff, a bounded assignment, or a course this
		// member may view), never a query per course.
		$is_staff_user = self::is_staff( $user_id );
		$bounded_courses = array_fill_keys( $lms['courses'], true );
		$bounded_sessions = array_fill_keys( $lms['sessions'], true );
		$enrollments = [];
		if ( $lms['unbounded'] && ! $is_staff_user && class_exists( 'IARF_LMS_Access_Policy' ) ) {
			$enrollment_ids = [];
			foreach ( $data['courses'] as $candidate_id => $candidate ) {
				$mode = sanitize_key( (string) ( $candidate['access_mode'] ?? '' ) );
				if ( ! in_array( $mode, [ 'public', 'members', 'enrollment' ], true ) ) {
					$mode = ! empty( $candidate['requires_enrollment'] ) ? 'enrollment' : 'members';
				}
				if ( 'enrollment' === $mode && in_array( (string) ( $candidate['status'] ?? '' ), [ 'published', 'archived' ], true ) ) $enrollment_ids[] = (int) $candidate_id;
			}
			if ( [] !== $enrollment_ids ) $enrollments = IARF_LMS_Access_Policy::enrollment_map( $enrollment_ids, $user_id );
		}
		$course_visible = static function ( array $course ) use ( $user_id, $enrollments ): bool {
			if ( ! in_array( (string) ( $course['status'] ?? '' ), [ 'published', 'archived' ], true ) || (int) ( $course['published_revision_id'] ?? 0 ) < 1 ) return false;
			$mode = sanitize_key( (string) ( $course['access_mode'] ?? '' ) );
			if ( ! in_array( $mode, [ 'public', 'members', 'enrollment' ], true ) ) {
				$mode = ! empty( $course['requires_enrollment'] ) ? 'enrollment' : 'members';
			}
			if ( 'public' === $mode ) return true;
			if ( ! class_exists( 'IARF_LMS_Access_Policy' ) || ! IARF_LMS_Access_Policy::is_network_member( $user_id ) ) return false;
			if ( 'members' === $mode ) return true;
			return ! empty( $enrollments[ (int) $course['id'] ] );
		};
		foreach ( $data['courses'] as $course_id => $course ) {
			$course_id = (int) $course_id;
			$stored = null;
			foreach ( $data['languages'][ $course_id ] ?? [] as $code ) {
				if ( self::primary( (string) $code ) === $language ) { $stored = (string) $code; break; }
			}
			if ( null === $stored ) $stored = self::lms_stored_language( $course_id, $language );
			if ( null === $stored ) continue;
			$visible = $is_staff_user || isset( $bounded_courses[ $course_id ] ) || $course_visible( $course );
			if ( $lms['unbounded'] ) {
				if ( ! $visible ) continue;
			} elseif ( ! isset( $bounded_courses[ $course_id ] ) ) {
				continue;
			}
			$snapshot = $data['snapshots'][ $course_id ] ?? null;
			$entities = [ [ 'kind' => 'course', 'entity_type' => 'course', 'entity_id' => $course_id, 'session_id' => null, 'source_title' => (string) ( $course['title'] ?? '' ) ] ];
			foreach ( $data['sessions'][ $course_id ] ?? [] as $session ) {
				$entities[] = [
					'kind' => 'session', 'entity_type' => 'syllabus', 'entity_id' => (int) $session['id'],
					'session_id' => (int) $session['id'], 'source_title' => (string) ( $session['title'] ?? '' ),
				];
			}
			foreach ( $entities as $entity ) {
				$ref = self::ref_of( $entity['kind'], (string) $entity['entity_id'] );
				if ( null !== $want && ! isset( $want[ $ref ] ) ) continue;
				$session_readable = $is_staff_user || isset( $bounded_sessions[ $ref ] ) || ( $lms['unbounded'] ? $visible : false );
				if ( 'session' === $entity['kind'] && ! $session_readable ) continue;
				if ( 'course' === $entity['kind'] && ! $is_staff_user && ! ( ! empty( $lms['course_wide'] ) && $visible ) && ! IARF_LMS_Translation_Access::can_read_entity( $user_id, $course_id, $stored, 'course', $course_id ) ) continue;
				$key = $entity['entity_type'] . ':' . $entity['entity_id'];
				$working = $data['localizations'][ $course_id ][ $key ] ?? null;
				$live = is_array( $snapshot ) ? ( $snapshot['entries'][ $key ] ?? null ) : null;
				$facts = self::lms_facts( $working, $live );
				if ( null !== $live ) {
					$user_ids[] = (int) ( $snapshot['author_user_id'] ?? 0 );
					if ( $facts['person'] ) $user_ids[] = (int) ( $live['reviewer_user_id'] ?? 0 );
				}
				$built[] = [
					'course' => $course,
					'entity' => $entity,
					'ref' => $ref,
					'working' => $working,
					'live' => $live,
					'snapshot' => $snapshot,
					'facts' => $facts,
				];
			}
		}
		$users = self::user_names( $user_ids );
		$out = [];
		foreach ( $built as $row ) {
			$course = $row['course'];
			$entity = $row['entity'];
			$live = $row['live'];
			$snapshot = $row['snapshot'];
			$working = $row['working'];
			$facts = $row['facts'];
			$live_object = null;
			if ( null !== $live ) {
				$snap = is_array( $snapshot ) ? $snapshot : [];
				$live_object = [
					'mode' => $facts['person'] ? 'review' : 'model',
					'version' => max( 1, (int) ( $snap['revision_id'] ?? 0 ) ),
					'published_at' => self::required_time( $snap['published_at'] ?? null, $snap['created_at'] ?? ( $working['published_at'] ?? null ) ),
					'published_by' => self::person( $snap['author_user_id'] ?? null, $users ),
					'worker' => null,
					'reviewed_by' => $facts['person'] ? self::person( $live['reviewer_user_id'] ?? null, $users ) : null,
					'reviewed_at' => $facts['person'] ? self::iso( $live['reviewed_at'] ?? null ) : null,
					'reviewed_via' => $facts['person'] ? 'person' : null,
				];
			}
			$source_url = null;
			if ( 'course' === $entity['kind'] && class_exists( 'IARF_LMS_Permalink_Service' ) ) {
				try {
					$url = IARF_LMS_Permalink_Service::course_url( (object) $course );
					if ( is_string( $url ) && 1 === preg_match( '~^https?://[^\x00-\x20\x7f]+$~D', $url ) ) $source_url = $url;
				} catch ( Throwable $error ) {
					$source_url = null;
				}
			}
			$out[] = [
				'ref' => $row['ref'],
				'kind' => $entity['kind'],
				'title' => null !== $live && is_string( $live['title'] ?? null ) && '' !== trim( (string) $live['title'] ) ? (string) $live['title'] : null,
				'source_title' => self::plain_title( (string) $entity['source_title'] ),
				'state' => $facts['state'],
				'flags' => $facts['flags'],
				'suggestion_count' => 0,
				'revision' => null !== $working ? (int) ( $working['revision'] ?? 0 ) : 0,
				'live' => $live_object,
				'machine_checked' => null,
				'urls' => [ 'source' => $source_url, 'translation' => null ],
				'within' => 'session' === $entity['kind'] ? [ [ 'ref' => 'course.' . (int) $course['id'], 'label' => self::plain_title( (string) ( $course['title'] ?? '' ) ) ] ] : [],
				'opens' => 'link',
				'open_url' => self::lms_open_url( $course, $language, $entity['session_id'] ),
				'updated_at' => self::iso( $working['updated_at'] ?? null ),
			];
		}
		return $out;
	}

	/** All readable course IDs in one language for the queue, bounded or unbounded. */
	private static function lms_candidate_ids( string $language, int $user_id ): array {
		$lms = self::lms_access( $user_id, $language );
		if ( null === $lms ) return [];
		if ( ! $lms['unbounded'] ) return $lms['courses'];
		$db = self::db();
		$rows = $db->get_results( $db->prepare(
			"SELECT DISTINCT c.id FROM %i c INNER JOIN %i cl ON cl.course_id = c.id WHERE cl.language_code = %s OR cl.language_code LIKE %s ORDER BY c.id ASC",
			[ $db->prefix . 'iarf_lms_courses', $db->prefix . 'iarf_lms_course_languages', $language, $language . '-%' ]
		), ARRAY_A );
		return array_map( 'intval', is_array( $rows ) ? array_column( $rows, 'id' ) : [] );
	}

	/**
	 * Course and session queue candidates for one language, filtered and
	 * ordered like the other kinds. Within names one course: only its
	 * sessions are listed then.
	 *
	 * @return list<array<string,mixed>>
	 */
	private static function course_candidates( string $language, array $access, array $args, int $user_id ): array {
		unset( $access );
		$cache_key = implode( '|', [ $user_id, $language, (string) ( $args['kind'] ?? '' ), (string) ( $args['filter'] ?? 'all' ), (string) ( $args['search'] ?? '' ), (string) ( $args['within'] ?? '' ), (string) ( $args['orderby'] ?? 'title' ) ] );
		if ( array_key_exists( $cache_key, self::$lms_candidates_cache ) ) return self::$lms_candidates_cache[ $cache_key ];
		$rows = self::course_candidates_uncached( $language, $args, $user_id );
		self::$lms_candidates_cache[ $cache_key ] = $rows;
		return $rows;
	}

	/**
	 * The rows of one user and language for these candidate courses. Every kind
	 * of queue selects from this one load, so the course data is read once per request.
	 */
	private static function lms_rows_shared( string $language, int $user_id, array $course_ids ): array {
		$key = $user_id . '|' . $language . '|' . implode( ',', $course_ids );
		if ( ! array_key_exists( $key, self::$lms_rows_cache ) ) {
			self::$lms_rows_cache[ $key ] = self::lms_rows( $language, $user_id, $course_ids );
		}
		return self::$lms_rows_cache[ $key ];
	}

	/** A Pandrator project by id, read once for this request. */
	private static function translation_project( $client, string $project_id ) {
		if ( ! array_key_exists( $project_id, self::$pandrator_projects ) ) {
			self::$pandrator_projects[ $project_id ] = $client->get_translation_project( $project_id );
		}
		return self::$pandrator_projects[ $project_id ];
	}

	/** The uncached candidate computation behind course_candidates(). */
	private static function course_candidates_uncached( string $language, array $args, int $user_id ): array {
		$within = isset( $args['within'] ) && '' !== (string) $args['within'] ? (string) $args['within'] : null;
		$within_course = null;
		if ( null !== $within ) {
			if ( 1 !== preg_match( '/^course\.([1-9][0-9]*)$/D', $within, $match ) ) return [];
			$within_course = (int) $match[1];
		}
		$ids = self::lms_candidate_ids( $language, $user_id );
		if ( null !== $within_course ) $ids = array_values( array_intersect( $ids, [ $within_course ] ) );
		$kind = isset( $args['kind'] ) && in_array( (string) $args['kind'], self::LINK_KINDS, true ) ? (string) $args['kind'] : null;
		// Every kind is selected from one load of these rows, so the course data is read once per request.
		$rows = self::lms_rows_shared( $language, $user_id, $ids );
		if ( null === $kind && null !== $within_course ) {
			$rows = array_values( array_filter( $rows, static fn( $row ) => 'session' === $row['kind'] ) );
		} elseif ( null !== $kind ) {
			$rows = array_values( array_filter( $rows, static fn( $row ) => $row['kind'] === $kind ) );
		}
		$filter = (string) ( $args['filter'] ?? 'all' );
		if ( 'suggestions' === $filter || 'waiting' === $filter ) return [];
		$rows = array_values( array_filter( $rows, static function ( $row ) use ( $filter, $args ): bool {
			if ( 'missing' === $filter && 'missing' !== $row['state'] ) return false;
			if ( 'to_review' === $filter && 'to_review' !== $row['state'] ) return false;
			if ( 'reviewed' === $filter && 'reviewed' !== $row['state'] ) return false;
			if ( in_array( $filter, [ 'source_changed', 'has_draft', 'submitted' ], true ) && empty( $row['flags'][ $filter ] ) ) return false;
			$search = (string) ( $args['search'] ?? '' );
			if ( '' !== $search ) {
				$needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( $search ) : strtolower( $search );
				$haystack = ( function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $row['source_title'] ) : strtolower( (string) $row['source_title'] ) )
					. "\n" . ( function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) ( $row['title'] ?? '' ) ) : strtolower( (string) ( $row['title'] ?? '' ) ) );
				if ( false === strpos( $haystack, $needle ) ) return false;
			}
			return true;
		} ) );
		usort( $rows, static function ( array $left, array $right ) use ( $args ): int {
			if ( 'updated' === (string) ( $args['orderby'] ?? 'title' ) ) {
				$order = strcmp( (string) ( $right['updated_at'] ?? '' ), (string) ( $left['updated_at'] ?? '' ) );
				if ( 0 !== $order ) return $order;
			}
			$order = strcmp( (string) $left['source_title'], (string) $right['source_title'] );
			return 0 !== $order ? $order : strcmp( (string) $left['ref'], (string) $right['ref'] );
		} );
		return $rows;
	}

	/** Item rows for named course/session refs, in the order asked. */
	private static function course_rows_for_refs( string $language, array $refs, int $user_id ): array {
		$ids = [];
		foreach ( $refs as $ref ) {
			$parsed = self::parse_ref( (string) $ref );
			if ( null === $parsed || ! in_array( $parsed['kind'], self::LINK_KINDS, true ) ) continue;
			if ( 'course' === $parsed['kind'] ) {
				$ids[] = (int) $parsed['key'];
			} else {
				// Map the session to its course from the syllabus rows.
				$db = self::db();
				$found = $db->get_var( $db->prepare(
					"SELECT course_id FROM %i WHERE id = %d",
					[ $db->prefix . 'iarf_lms_syllabus', (int) $parsed['key'] ]
				) );
				if ( $found ) $ids[] = (int) $found;
			}
		}
		$rows = self::lms_rows( $language, $user_id, array_values( array_unique( $ids ) ), array_values( $refs ) );
		$by_ref = [];
		foreach ( $rows as $row ) $by_ref[ $row['ref'] ] = $row;
		$out = [];
		foreach ( $refs as $ref ) if ( isset( $by_ref[ $ref ] ) ) $out[] = $by_ref[ $ref ];
		return $out;
	}

	// ------------------------------------------------------------------
	// Subtitles (opens: editor, reviewed against Pandrator's heads)
	// ------------------------------------------------------------------

	/** The Pandrator client for this request: a test override, else the stored connection's. */
	public static function pandrator_client() {
		if ( isset( $GLOBALS['iarf_pandrator_client'] ) && is_object( $GLOBALS['iarf_pandrator_client'] ) ) return $GLOBALS['iarf_pandrator_client'];
		if ( ! class_exists( 'IARF_Pandrator_Client', false ) ) require_once dirname( __DIR__ ) . '/integrations/class-pandrator-client.php';
		return IARF_Pandrator_Client::from_settings();
	}

	/** The subtitle store, lazily. */
	private static function subtitle_store_ready(): bool {
		if ( ! class_exists( 'IARF_Pandrator_Subtitle_Store', false ) ) require_once __DIR__ . '/class-pandrator-subtitle-store.php';
		return IARF_Pandrator_Subtitle_Store::ready();
	}

	/**
	 * Whether one user may read one bound subtitle item, through the LMS
	 * translation access service (staff, managers, assignees, invitations
	 * and shared grants folded in there), for that item's entity.
	 *
	 * @param array<string,mixed> $who Course, entity and language facts.
	 */
	public static function subtitle_can_read( int $user_id, array $who ): bool {
		if ( $user_id <= 0 ) return false;
		if ( self::is_staff( $user_id ) ) return true;
		if ( ! class_exists( 'IARF_LMS_Translation_Access' ) ) return false;
		$language = (string) ( $who['network_language'] ?? $who['language_code'] ?? '' );
		if ( '' === $language ) $language = (string) ( $who['language'] ?? '' );
		return (bool) IARF_LMS_Translation_Access::can_read_entity(
			$user_id,
			(int) ( $who['course_id'] ?? 0 ),
			$language,
			(string) ( $who['entity_type'] ?? '' ),
			(int) ( $who['entity_id'] ?? 0 )
		);
	}

	/** The helper descriptor of one subtitle item (contract section 2). */
	public static function subtitle_descriptor( array $item ): array {
		$within = [];
		if ( (int) ( $item['session_id'] ?? 0 ) > 0 ) $within[] = 'session.' . (int) $item['session_id'];
		if ( (int) ( $item['course_id'] ?? 0 ) > 0 ) $within[] = 'course.' . (int) $item['course_id'];
		return [
			'language' => (string) ( $item['language_code'] ?? '' ),
			'owner' => self::OWNER,
			'kind' => 'subtitle',
			'ref' => 'subtitle.' . (int) ( $item['source_track_id'] ?? 0 ),
			'within' => $within,
		];
	}

	/**
	 * Refresh the snapshot rows of one language from Pandrator: one S1 call
	 * per bound translation project. An unreachable Pandrator leaves the
	 * snapshots as they are.
	 */
	private static function subtitle_refresh( string $language, int $user_id = 0 ): void {
		if ( ! self::subtitle_store_ready() ) return;
		// A failure newer than the last contact, inside the last minute, means
		// Pandrator was just unreachable: do not probe again yet (fix 8).
		if ( class_exists( 'IARF_Pandrator_Settings', false ) ) {
			$state = IARF_Pandrator_Settings::connection_state();
			$failure_at = isset( $state['last_failure']['at'] ) ? strtotime( (string) $state['last_failure']['at'] ) : false;
			$contact_at = isset( $state['last_contact'] ) ? strtotime( (string) $state['last_contact'] ) : false;
			if ( false !== $failure_at && $failure_at > time() - 60 && ( false === $contact_at || $failure_at > $contact_at ) ) return;
		}
		$bound = IARF_Pandrator_Subtitle_Store::bound_languages_for( $language );
		// Only projects the caller may read are probed (fix 8).
		if ( $user_id > 0 ) {
			$bound = array_values( array_filter( $bound, static fn( $row ) => self::subtitle_can_read( $user_id, $row ) ) );
		}
		if ( [] === $bound ) return;
		$client = self::pandrator_client();
		if ( null === $client ) return;
		$projects = [];
		foreach ( $bound as $row ) $projects[ (string) ( $row['translation_project_id'] ?? '' ) ][] = $row;
		foreach ( $projects as $project_id => $rows ) {
			if ( '' === $project_id || isset( self::$subtitle_refreshed[ $language . '|' . $project_id ] ) ) continue;
			self::$subtitle_refreshed[ $language . '|' . $project_id ] = true;
			$project = self::translation_project( $client, $project_id );
			if ( is_wp_error( $project ) || ! is_array( $project ) ) continue;
			$account_map = class_exists( 'IARF_Pandrator_Settings', false ) ? (array) IARF_Pandrator_Settings::get()['account_map'] : [];
			IARF_Pandrator_Subtitle_Store::refresh_from_project( $project, $rows, $account_map );
		}
	}

	/** One subtitle item row in contract shape, from its snapshot and live version. */
	private static function subtitle_row( array $item, ?array $version, array $users, array $flags_extra = [] ): array {
		$live = null;
		if ( null !== $version && '' !== (string) ( $item['live_mode'] ?? '' ) ) {
			$reviewed_by = $version['accepted_by'] ?? null;
			if ( null === $reviewed_by && 'review' === (string) $version['mode'] ) $reviewed_by = $version['written_by'] ?? null;
			$live = [
				'mode' => 'model' === (string) $version['mode'] ? 'model' : 'review',
				'version' => (int) $version['id'],
				'published_at' => self::required_time( $version['published_at'] ?? null ),
				'published_by' => self::person( $version['published_by'] ?? null, $users ),
				'worker' => is_string( $version['worker'] ?? null ) && '' !== $version['worker'] ? $version['worker'] : null,
				'reviewed_by' => self::person( $reviewed_by, $users ),
				'reviewed_at' => null !== $reviewed_by ? self::iso( $version['accepted_at'] ?? null ) ?? self::iso( $version['published_at'] ?? null ) : null,
				'reviewed_via' => null !== $reviewed_by ? (string) ( $version['accepted_via'] ?? 'agent' ) : null,
			];
			if ( null !== $reviewed_by && ! in_array( $live['reviewed_via'], [ 'person', 'agent' ], true ) ) $live['reviewed_via'] = 'agent';
		}
		$within = [];
		if ( (int) ( $item['course_id'] ?? 0 ) > 0 ) $within[] = [ 'ref' => 'course.' . (int) $item['course_id'], 'label' => (string) ( $item['course_title'] ?? '' ) ];
		if ( (int) ( $item['session_id'] ?? 0 ) > 0 ) $within[] = [ 'ref' => 'session.' . (int) $item['session_id'], 'label' => (string) ( $item['session_title'] ?? '' ) ];
		$mode = (string) ( $item['live_mode'] ?? '' );
		return [
			'ref' => 'subtitle.' . (int) ( $item['source_track_id'] ?? 0 ),
			'kind' => 'subtitle',
			'title' => null,
			'source_title' => (string) ( $item['source_title'] ?? '' ),
			'state' => '' === $mode ? 'missing' : ( 'model' === $mode ? 'to_review' : 'reviewed' ),
			'flags' => [
				'source_changed' => ! empty( $item['source_changed_flag'] ),
				'has_draft' => (bool) ( $flags_extra['has_draft'] ?? false ),
				'submitted' => (bool) ( $flags_extra['submitted'] ?? false ),
				'waiting' => (bool) ( $flags_extra['waiting'] ?? false ),
			],
			'suggestion_count' => 0,
			'revision' => (int) ( $item['revision'] ?? 0 ),
			'live' => $live,
			'machine_checked' => null !== $version ? self::machine_check( $version['machine_check_json'] ?? null, $users ) : null,
			'urls' => [ 'source' => null, 'translation' => null ],
			'within' => $within,
			'opens' => 'editor',
			'open_url' => null,
			'updated_at' => self::iso( $item['updated_at'] ?? null ),
		];
	}

	/** The subtitle rows one user may read in one language, filtered and ordered like the queue. */
	private static function subtitle_candidates( string $language, array $args, int $user_id, bool $allow_refresh = true ): array {
		$cache_key = implode( '|', [ $user_id, $language, (string) ( $args['filter'] ?? 'all' ), (string) ( $args['search'] ?? '' ), (string) ( $args['within'] ?? '' ), (string) ( $args['orderby'] ?? 'title' ), isset( $args['refs'] ) ? implode( ',', (array) $args['refs'] ) : '' ] );
		if ( array_key_exists( $cache_key, self::$subtitle_candidates_cache ) ) return self::$subtitle_candidates_cache[ $cache_key ];
		if ( ! self::subtitle_store_ready() ) return self::$subtitle_candidates_cache[ $cache_key ] = [];
		if ( $allow_refresh ) self::subtitle_refresh( $language, $user_id );
		$built = [];
		$user_ids = [];
		foreach ( IARF_Pandrator_Subtitle_Store::bound_languages_for( $language ) as $bound ) {
			$item = IARF_Pandrator_Subtitle_Store::ensure_item( $bound );
			if ( null === $item ) continue;
			if ( ! self::subtitle_can_read( $user_id, $item ) ) continue;
			$version = IARF_Pandrator_Subtitle_Store::current_version( (int) $item['id'] );
			$live_texts = null !== $version ? IARF_Pandrator_Subtitle_Store::decode_map( $version['passages_json'] ?? null, [] ) : [];
			if ( [] === $live_texts ) {
				$cache_row = IARF_Pandrator_Subtitle_Store::cache_get( (int) $item['id'] );
				if ( null !== $cache_row && (string) ( $cache_row['head_artifact_id'] ?? '' ) === (string) ( $item['live_artifact_id'] ?? '' ) ) {
					foreach ( IARF_Pandrator_Subtitle_Store::decode_map( $cache_row['passages_json'] ?? null, [] ) as $cached ) {
						if ( is_array( $cached ) ) $live_texts[ (string) ( $cached['id'] ?? '' ) ] = (string) ( $cached['text'] ?? '' );
					}
				}
			}
			if ( null !== $version ) {
				$user_ids[] = $version['published_by'] ?? null;
				$user_ids[] = $version['written_by'] ?? null;
				$user_ids[] = $version['accepted_by'] ?? null;
				$check_decoded = is_string( $version['machine_check_json'] ?? null ) ? json_decode( (string) $version['machine_check_json'], true ) : null;
				if ( is_array( $check_decoded ) ) $user_ids[] = is_array( $check_decoded['by'] ?? null ) ? ( $check_decoded['by']['id'] ?? null ) : ( $check_decoded['by'] ?? null );
			}
			$built[] = [ 'item' => $item, 'version' => $version, 'flags' => self::subtitle_flags( $item, $live_texts ) ];
		}
		$users = self::user_names( $user_ids );
		$rows = [];
		foreach ( $built as $entry ) $rows[] = self::subtitle_row( $entry['item'], $entry['version'], $users, $entry['flags'] );
		$filter = (string) ( $args['filter'] ?? 'all' );
		$rows = array_values( array_filter( $rows, static function ( $row ) use ( $filter, $args ): bool {
			if ( 'missing' === $filter && 'missing' !== $row['state'] ) return false;
			if ( 'to_review' === $filter && 'to_review' !== $row['state'] ) return false;
			if ( 'reviewed' === $filter && 'reviewed' !== $row['state'] ) return false;
			if ( in_array( $filter, [ 'source_changed', 'has_draft', 'submitted', 'waiting' ], true ) && empty( $row['flags'][ $filter ] ) ) return false;
			if ( 'suggestions' === $filter && empty( $row['suggestion_count'] ) ) return false;
			$within = isset( $args['within'] ) && '' !== (string) $args['within'] ? (string) $args['within'] : null;
			if ( null !== $within ) {
				$listed = array_column( $row['within'], 'ref' );
				if ( ! in_array( $within, $listed, true ) ) return false;
			}
			if ( isset( $args['refs'] ) && [] !== $args['refs'] && ! in_array( $row['ref'], (array) $args['refs'], true ) ) return false;
			$search = (string) ( $args['search'] ?? '' );
			if ( '' !== $search ) {
				$needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( $search ) : strtolower( $search );
				$haystack = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $row['source_title'] ) : strtolower( (string) $row['source_title'] );
				if ( false === strpos( $haystack, $needle ) ) return false;
			}
			return true;
		} ) );
		usort( $rows, static function ( array $left, array $right ) use ( $args ): int {
			if ( 'updated' === (string) ( $args['orderby'] ?? 'title' ) ) {
				$order = strcmp( (string) ( $right['updated_at'] ?? '' ), (string) ( $left['updated_at'] ?? '' ) );
				if ( 0 !== $order ) return $order;
			}
			$order = strcmp( (string) $left['source_title'], (string) $right['source_title'] );
			return 0 !== $order ? $order : strcmp( (string) $left['ref'], (string) $right['ref'] );
		} );
		return self::$subtitle_candidates_cache[ $cache_key ] = $rows;
	}

	/** Item rows for named subtitle refs, in the order asked, for one user. */
	private static function subtitle_rows_for_refs( string $language, array $refs, int $user_id, bool $allow_refresh = true ): array {
		$rows = self::subtitle_candidates( $language, [ 'refs' => $refs ], $user_id, $allow_refresh );
		$by_ref = [];
		foreach ( $rows as $row ) $by_ref[ $row['ref'] ] = $row;
		$out = [];
		foreach ( $refs as $ref ) if ( isset( $by_ref[ $ref ] ) ) $out[] = $by_ref[ $ref ];
		return $out;
	}

	/** The counts of the subtitle kind in one language, over its candidates. */
	private static function subtitle_summary( string $language, array $access ): array {
		unset( $access );
		$total = 0;
		$counts = [ 'missing' => 0, 'to_review' => 0, 'reviewed' => 0, 'source_changed' => 0, 'has_draft' => 0, 'submitted' => 0, 'suggestions' => 0, 'waiting' => 0 ];
		foreach ( self::subtitle_candidates( $language, [ 'filter' => 'all' ], (int) get_current_user_id() ) as $row ) {
			++$total;
			if ( isset( $counts[ (string) $row['state'] ] ) ) ++$counts[ (string) $row['state'] ];
			foreach ( [ 'source_changed', 'has_draft', 'submitted', 'waiting' ] as $flag ) if ( ! empty( $row['flags'][ $flag ] ) ) ++$counts[ $flag ];
		}
		return [ 'total' => $total, 'counts' => $counts ];
	}

	/**
	 * The kinds a queue reads for one access: its whole kinds, and the post and event kinds
	 * that its named refs grant, since those queries read the named rows only.
	 *
	 * @param array{role:string,kinds:list<string>,refs:list<string>} $access
	 * @return list<string>
	 */
	private static function queue_kinds( array $access ): array {
		$kinds = $access['kinds'];
		foreach ( $access['refs'] as $ref ) {
			$parsed = self::parse_ref( (string) $ref );
			if ( null !== $parsed && in_array( $parsed['kind'], [ 'activity', 'event' ], true ) && ! in_array( $parsed['kind'], $kinds, true ) ) $kinds[] = $parsed['kind'];
		}
		return $kinds;
	}

	/**
	 * One page of the queue: activity in SQL, events over the bounded population,
	 * sliced and merged in kind order.
	 *
	 * @return array{total:int,rows:list<array<string,mixed>>}
	 */
	private static function query_items( string $language, array $access, array $args, int $max_refs = 100, int $user_id = 0, bool $allow_refresh = true ): array {
		$user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
		$kinds = isset( $args['kind'] ) && isset( self::KINDS[ $args['kind'] ] ) ? [ (string) $args['kind'] ] : self::queue_kinds( $access );
		$kinds = array_values( array_filter( $kinds, static fn( $kind ) => isset( self::KINDS[ (string) $kind ] ) ) );
		if ( ! self::events_enabled() ) $kinds = array_values( array_diff( $kinds, [ 'event' ] ) );
		if ( [] === $kinds ) return [ 'total' => 0, 'rows' => [] ];
		// Only subtitle items can wait; every other kind waits for nothing.
		if ( 'waiting' === (string) ( $args['filter'] ?? 'all' ) && ! in_array( 'subtitle', $kinds, true ) ) return [ 'total' => 0, 'rows' => [] ];
		$per_page = max( 1, (int) ( $args['per_page'] ?? 25 ) );
		if ( isset( $args['refs'] ) && [] !== $args['refs'] ) {
			$rows = [];
			foreach ( $args['refs'] as $ref ) {
				$parsed = self::parse_ref( (string) $ref );
				if ( null === $parsed || ! in_array( $parsed['kind'], $kinds, true ) ) continue;
				if ( 'activity' === $parsed['kind'] ) {
					$found = self::activity_page( $language, $access, [ 'refs' => [ $ref ] ], 0, 1 );
				} elseif ( 'subtitle' === $parsed['kind'] ) {
					$found = self::subtitle_rows_for_refs( $language, [ $ref ], $user_id, $allow_refresh );
				} elseif ( in_array( $parsed['kind'], self::LINK_KINDS, true ) ) {
					$found = self::course_rows_for_refs( $language, [ $ref ], $user_id );
				} else {
					$found = self::event_candidates( $language, $access, [ 'refs' => [ $ref ] ] );
				}
				if ( [] !== $found ) $rows[] = $found[0];
			}
			return [ 'total' => count( $rows ), 'rows' => array_slice( $rows, 0, min( $max_refs, max( $per_page, count( $args['refs'] ) ) ) ) ];
		}
		$page = max( 1, (int) ( $args['page'] ?? 1 ) );
		$limit = $per_page;
		$totals = [];
		foreach ( $kinds as $kind ) {
			$totals[ $kind ] = 'activity' === $kind
				? self::activity_count( $language, $access, $args )
				: ( 'subtitle' === $kind
					? count( self::subtitle_candidates( $language, $args, $user_id, $allow_refresh ) )
					: ( in_array( $kind, self::LINK_KINDS, true ) ? count( self::course_candidates( $language, $access, array_merge( $args, [ 'kind' => $kind ] ), $user_id ) ) : count( self::event_candidates( $language, $access, $args ) ) ) );
		}
		$total = array_sum( $totals );
		$offset = ( $page - 1 ) * $limit;
		$rows = [];
		foreach ( $kinds as $kind ) {
			$count = $totals[ $kind ];
			if ( $offset >= $count ) { $offset -= $count; continue; }
			$take = min( $limit - count( $rows ), $count - $offset );
			if ( $take < 1 ) break;
			$rows = array_merge( $rows, 'activity' === $kind
				? self::activity_page( $language, $access, $args, $offset, $take )
				: ( 'subtitle' === $kind
					? array_slice( self::subtitle_candidates( $language, $args, $user_id, $allow_refresh ), $offset, $take )
					: ( in_array( $kind, self::LINK_KINDS, true ) ? array_slice( self::course_candidates( $language, $access, array_merge( $args, [ 'kind' => $kind ] ), $user_id ), $offset, $take ) : array_slice( self::event_candidates( $language, $access, $args ), $offset, $take ) ) ) );
			$offset = 0;
			if ( count( $rows ) >= $limit ) break;
		}
		return [ 'total' => $total, 'rows' => $rows ];
	}

	// ------------------------------------------------------------------
	// Item rows
	// ------------------------------------------------------------------

	/** A stored time in the contract's form, or null. */
	public static function iso( $stored ): ?string {
		if ( ! is_string( $stored ) || 1 !== preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})$/D', $stored, $match ) || str_starts_with( $stored, '0000-00-00' ) ) return null;
		return $match[1] . 'T' . $match[2] . 'Z';
	}

	/** A required time, never an empty string. */
	public static function required_time( $stored, $fallback = null ): string {
		return self::iso( $stored ) ?? self::iso( $fallback ) ?? gmdate( 'Y-m-d\TH:i:s\Z' );
	}

	/** A person from a map read once for the page. */
	public static function person( $id, array $users ): ?array {
		$id = is_numeric( $id ) ? (int) $id : 0;
		return $id < 1 || ! isset( $users[ $id ] ) ? null : [ 'id' => $id, 'name' => (string) $users[ $id ] ];
	}

	/** Display names for the users a page mentions. */
	public static function user_names( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( $id ) => $id > 0 ) ) );
		if ( [] === $ids ) return [];
		$names = [];
		if ( function_exists( 'get_users' ) ) {
			foreach ( (array) get_users( [ 'include' => $ids, 'fields' => [ 'ID', 'display_name' ] ] ) as $user ) $names[ (int) $user->ID ] = (string) $user->display_name;
			return $names;
		}
		foreach ( $ids as $id ) {
			$user = function_exists( 'get_userdata' ) ? get_userdata( $id ) : null;
			if ( $user ) $names[ $id ] = (string) $user->display_name;
		}
		return $names;
	}

	/** A live text's machine check in the contract's shape. */
	public static function machine_check( $stored, array $users ): ?array {
		$check = is_string( $stored ) && '' !== $stored ? json_decode( $stored, true ) : $stored;
		if ( ! is_array( $check ) ) return null;
		$by = self::person( is_array( $check['by'] ?? null ) ? ( $check['by']['id'] ?? null ) : ( $check['by'] ?? null ), $users );
		$at = isset( $check['at'] ) && is_string( $check['at'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $check['at'] ) ? $check['at'] : null;
		$worker = is_string( $check['worker'] ?? null ) && 1 === preg_match( '~' . self::WORKER_PATTERN . '~D', $check['worker'] ) ? $check['worker'] : null;
		$doubts = [];
		foreach ( (array) ( $check['doubts'] ?? [] ) as $key ) if ( is_string( $key ) && 1 === preg_match( '/^[A-Za-z0-9_.:-]{1,191}$/D', $key ) && ! in_array( $key, $doubts, true ) && count( $doubts ) < 200 ) $doubts[] = $key;
		if ( null === $by || null === $at ) return null;
		return [ 'at' => $at, 'by' => $by, 'worker' => $worker, 'note' => function_exists( 'mb_substr' ) ? mb_substr( (string) ( $check['note'] ?? '' ), 0, 2000 ) : substr( (string) ( $check['note'] ?? '' ), 0, 2000 ), 'doubts' => $doubts ];
	}

	/** Whether a language is written right to left. */
	private static function is_rtl( string $language ): bool {
		return in_array( self::primary( $language ), [ 'ar', 'he', 'fa', 'ur', 'ps', 'sd', 'ug', 'yi', 'dv' ], true );
	}

	/** The first characters of an English text as plain text, with an ellipsis when cut. */
	public static function plain_title( string $html, int $limit = 80 ): string {
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
		if ( $length <= $limit ) return $text;
		$cut = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit - 1 ) : substr( $text, 0, $limit - 1 );
		return rtrim( $cut ) . "\u{2026}";
	}

	/** The facts of a queue row. */
	private static function facts( array $r ): array {
		$live = isset( $r['live_mode'] ) && '' !== $r['live_mode'];
		$mode = $live ? ( 'model' === (string) $r['live_mode'] ? 'model' : 'review' ) : null;
		$reviewed = $live && null !== ( $r['accepted_by'] ?? null ) && null !== ( $r['accepted_at'] ?? null );
		$updated = (string) ( $r['translation_updated_at'] ?? '' );
		if ( $live && (string) ( $r['published_at'] ?? '' ) > $updated ) $updated = (string) $r['published_at'];
		return [
			'live' => $live,
			'mode' => $mode,
			'state' => ! $live ? 'missing' : ( 'model' === $mode ? 'to_review' : 'reviewed' ),
			'version' => (int) ( $r['live_version_id'] ?? 0 ),
			'published_at' => $live ? ( $r['published_at'] ?? null ) : null,
			'published_by' => $live ? ( $r['published_by'] ?? null ) : null,
			'worker' => $live ? ( $r['worker'] ?? null ) : null,
			'reviewed_by' => $reviewed ? (int) $r['accepted_by'] : null,
			'reviewed_at' => $reviewed ? (string) $r['accepted_at'] : null,
			'reviewed_via' => $reviewed ? ( 'agent' === (string) ( $r['accepted_via'] ?? '' ) ? 'agent' : 'person' ) : null,
			'check' => $live ? ( $r['machine_check'] ?? null ) : null,
			'source_changed' => 1 === (int) ( $r['source_changed_flag'] ?? 0 ),
			'suggestion_count' => max( 0, (int) ( $r['suggestion_count'] ?? 0 ) ),
			'has_draft' => 1 === (int) ( $r['has_draft'] ?? 0 ),
			'submitted' => 'in_review' === (string) ( $r['working_status'] ?? '' ),
			'revision' => (int) ( $r['working_revision'] ?? 0 ) + (int) ( $r['live_revision'] ?? 0 ),
			'title' => $live && is_string( $r['live_title'] ?? null ) && '' !== trim( (string) $r['live_title'] ) ? (string) $r['live_title'] : null,
			'updated_at' => '' === $updated ? null : $updated,
		];
	}

	/** The item-row fields shared by the queue and the single item. */
	private static function describe( string $kind, string $key, string $source_title, string $language, array $facts, array $urls, array $users ): array {
		$live = null;
		if ( $facts['live'] && (int) $facts['version'] > 0 ) {
			$live = [
				'mode' => (string) $facts['mode'],
				'version' => (int) $facts['version'],
				'published_at' => self::required_time( $facts['published_at'] ),
				'published_by' => self::person( $facts['published_by'], $users ),
				'worker' => is_string( $facts['worker'] ?? null ) && '' !== $facts['worker'] ? $facts['worker'] : null,
				'reviewed_by' => self::person( $facts['reviewed_by'], $users ),
				'reviewed_at' => self::iso( $facts['reviewed_at'] ),
				'reviewed_via' => $facts['reviewed_via'],
			];
		}
		return [
			'ref' => self::ref_of( $kind, $key ),
			'kind' => $kind,
			'title' => $facts['title'],
			'source_title' => $source_title,
			'state' => (string) $facts['state'],
			'flags' => [ 'source_changed' => (bool) $facts['source_changed'], 'has_draft' => (bool) $facts['has_draft'], 'submitted' => (bool) $facts['submitted'], 'waiting' => (bool) ( $facts['waiting'] ?? false ) ],
			'suggestion_count' => max( 0, (int) ( $facts['suggestion_count'] ?? 0 ) ),
			'revision' => (int) $facts['revision'],
			'live' => $live,
			'machine_checked' => $facts['live'] ? self::machine_check( $facts['check'], $users ) : null,
			'urls' => $urls,
			'within' => [],
			'opens' => 'editor',
			'open_url' => null,
			'updated_at' => self::iso( $facts['updated_at'] ),
		];
	}

	/** Item rows for a page of queue rows. */
	private static function item_rows( array $rows, string $language ): array {
		$users = [];
		$facts = [];
		$ids = [];
		foreach ( $rows as $index => $row ) {
			$facts[ $index ] = self::facts( $row );
			$ids[] = $facts[ $index ]['published_by'];
			$ids[] = $facts[ $index ]['reviewed_by'];
			$check = is_string( $facts[ $index ]['check'] ) ? json_decode( $facts[ $index ]['check'], true ) : null;
			if ( is_array( $check ) ) $ids[] = is_array( $check['by'] ?? null ) ? ( $check['by']['id'] ?? null ) : ( $check['by'] ?? null );
		}
		$users = self::user_names( $ids );
		$out = [];
		foreach ( $rows as $index => $row ) {
			if ( isset( $row['opens'], $row['ref'] ) ) { $out[] = $row; continue; }
			$kind = (string) ( $row['item_kind'] ?? '' );
			$key = (string) ( $row['item_key'] ?? '' );
			$source_title = self::source_title( $kind, $row );
			$out[] = self::describe( $kind, $key, $source_title, $language, $facts[ $index ], [ 'source' => null, 'translation' => null ], $users );
		}
		return $out;
	}

	/** The English title of a queue row's item. */
	private static function source_title( string $kind, array $row ): string {
		if ( 'event' === $kind ) return is_string( $row['source_title_raw'] ?? null ) && '' !== trim( $row['source_title_raw'] ) ? (string) $row['source_title_raw'] : self::plain_title( (string) ( $row['source_description_raw'] ?? '' ) );
		$own = self::plain_title( (string) ( $row['source_title_raw'] ?? '' ) );
		if ( 'activity_comment' !== ( $row['item_type'] ?? '' ) ) return $own;
		return self::reply_label( (string) ( $row['root_content_raw'] ?? '' ) ) . ( '' === $own ? '' : ' ' . $own );
	}

	/** The label of a reply: "Reply to:" and the plain title of the feed post it answers. */
	private static function reply_label( string $root_html ): string {
		/* translators: %s: the title of the feed post that a reply answers. */
		return sprintf( __( 'Reply to: %s', 'iarf-network' ), self::plain_title( $root_html ) );
	}

	/** The provider's `rows` callable (README section 6). */
	public static function rows( string $language, array $refs, int $user_id ): array {
		$language = self::primary( $language );
		$access = self::ready() ? self::access( $user_id, $language ) : null;
		$refs = array_slice( array_values( array_filter( array_map( 'strval', $refs ), static fn( $ref ) => null !== self::parse_ref( $ref ) ) ), 0, 200 );
		if ( null === $access || [] === $refs ) return [];
		$found = self::query_items( $language, $access, [ 'refs' => $refs, 'per_page' => 200 ], 200, $user_id, false );
		$out = [];
		foreach ( self::item_rows( $found['rows'], $language ) as $row ) $out[ $row['ref'] ] = $row;
		return $out;
	}

	// ------------------------------------------------------------------
	// Routes
	// ------------------------------------------------------------------

	/**
	 * The registered routes: path suffix, method, handler, and the declared arguments.
	 *
	 * @return list<array{0:string,1:string,2:string,3:array<string,mixed>,4?:string}>
	 */
	public static function route_table(): array {
		$ref = '(?P<ref>[a-z][a-z0-9_]{0,31}\.[A-Za-z0-9_-]{1,64})';
		$version = '(?P<version>[1-9][0-9]{0,15})';
		$language = [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 35 ];
		return [
			[ '/summary', 'GET', 'route_summary', [] ],
			[ '/items', 'GET', 'route_items', [ 'language' => $language + [ 'required' => true ], 'filter' => [ 'type' => 'string', 'enum' => IARF_Translation_Review_V1::FILTERS ], 'kind' => [ 'type' => 'string', 'enum' => array_keys( self::KINDS ) ], 'search' => [ 'type' => 'string', 'maxLength' => 100 ], 'within' => [ 'type' => 'string' ], 'refs' => [ 'type' => 'string' ], 'orderby' => [ 'type' => 'string', 'enum' => [ 'title', 'updated' ] ], 'page' => [ 'type' => 'integer', 'minimum' => 1 ], 'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 50 ] ] ],
			[ '/items/' . $ref, 'GET', 'route_item', [ 'ref' => [ 'type' => 'string' ], 'language' => $language + [ 'required' => true ], 'filter' => [ 'type' => 'string', 'enum' => IARF_Translation_Review_V1::FILTERS ], 'kind' => [ 'type' => 'string', 'enum' => array_keys( self::KINDS ) ], 'passages' => [ 'type' => 'string', 'enum' => [ 'all', 'changed', 'doubted' ] ], 'from' => [ 'type' => 'integer', 'minimum' => 0 ], 'limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 200 ] ] ],
			[ '/items/' . $ref, 'POST', 'route_intent', [ 'ref' => [ 'type' => 'string' ], 'language' => $language + [ 'required' => true ], 'intent' => [ 'type' => 'string', 'enum' => [ 'save', 'mark_reviewed', 'submit', 'publish', 'check', 'accept', 'return', 'withdraw', 'discard', 'take_back' ] ], 'source_hash' => [ 'type' => 'string' ], 'revision' => [ 'type' => 'integer', 'minimum' => 0 ], 'version' => [ 'type' => 'integer', 'minimum' => 1 ], 'passages' => [ 'type' => 'array', 'maxItems' => 500 ], 'note' => [ 'type' => 'string', 'maxLength' => 2000 ], 'as' => [ 'type' => 'string', 'enum' => [ 'person', 'model' ] ], 'check' => [ 'type' => 'object' ], 'doubts' => [ 'type' => 'array' ], 'replace_person_version' => [ 'type' => 'boolean' ], 'worker' => [ 'type' => 'string', 'maxLength' => 80 ] ] ],
			[ '/items/' . $ref . '/history', 'GET', 'route_history', [ 'ref' => [ 'type' => 'string' ], 'language' => $language + [ 'required' => true ] ] ],
			[ '/items/' . $ref . '/history/' . $version, 'GET', 'route_version', [ 'ref' => [ 'type' => 'string' ], 'version' => [ 'type' => 'integer', 'minimum' => 1 ], 'language' => $language + [ 'required' => true ] ] ],
			[ '/items/' . $ref . '/history/' . $version . '/restore', 'POST', 'route_restore', [ 'ref' => [ 'type' => 'string' ], 'version' => [ 'type' => 'integer', 'minimum' => 1 ], 'language' => $language + [ 'required' => true ], 'revision' => [ 'type' => 'integer', 'minimum' => 0 ] ] ],
			[ '/confirm', 'POST', 'route_confirm', [ 'language' => $language + [ 'required' => true ], 'items' => [ 'type' => 'array', 'minItems' => 1, 'maxItems' => 50 ] ] ],
			[ '/suggestions/passages', 'GET', 'route_suggestion_passages', [ 'ref' => [ 'type' => 'string' ], 'language' => $language ], 'suggestion_permission' ],
			[ '/suggestions', 'POST', 'route_create_suggestion', [ 'language' => $language, 'ref' => [ 'type' => 'string' ], 'key' => [ 'type' => 'string' ], 'fingerprint' => [ 'type' => 'string' ], 'live_fingerprint' => [ 'type' => [ 'string', 'null' ] ], 'text' => [ 'type' => 'string' ], 'note' => [ 'type' => 'string' ] ], 'suggestion_permission' ],
			[ '/suggestions', 'GET', 'route_suggestions', [ 'language' => $language, 'ref' => [ 'type' => 'string' ], 'state' => [ 'type' => 'string' ], 'page' => [ 'type' => 'integer' ], 'per_page' => [ 'type' => 'integer' ] ], 'suggestion_permission' ],
			[ '/suggestions/(?P<id>[1-9][0-9]{0,15})', 'POST', 'route_decide_suggestion', [ 'id' => [ 'type' => 'integer', 'minimum' => 1 ], 'state' => [ 'type' => 'string' ], 'note' => [ 'type' => 'string' ] ], 'suggestion_permission' ],
		];
	}

	/** Register the routes; a site that is not ready answers 503, not 404. */
	public static function register_routes(): void {
		foreach ( self::route_table() as $route ) {
			[ $path, $method, $callback, $args ] = $route;
			register_rest_route( 'iarf/v1', '/translation-review' . $path, [
				'methods' => $method,
				'callback' => [ __CLASS__, $callback ],
				'permission_callback' => [ __CLASS__, $route[4] ?? 'permission' ],
				'args' => $args,
			] );
		}
	}

	/**
	 * The suggestion routes: signed in and ready, with no review role
	 * required. Section 7.6 has its own rule for who may suggest, list and
	 * decide, which the handlers apply; the review permission above would
	 * refuse the plain reader those routes exist for.
	 */
	public static function suggestion_permission() {
		if ( ! is_user_logged_in() ) return self::fail( 'review_not_signed_in', __( 'Sign in to review translations.', 'iarf-network' ) );
		if ( ! self::ready() ) return self::fail( 'review_unavailable', __( 'Reviewing translations is not available here yet.', 'iarf-network' ) );
		return true;
	}

	/** Every route: a signed-in user who may review at least one served language, and the provider ready. */
	public static function permission() {
		if ( ! is_user_logged_in() ) return self::fail( 'review_not_signed_in', __( 'Sign in to review translations.', 'iarf-network' ) );
		if ( ! self::ready() ) return self::fail( 'review_unavailable', __( 'Reviewing translations is not available here yet.', 'iarf-network' ) );
		$user_id = (int) get_current_user_id();
		if ( self::is_staff( $user_id ) || [] !== self::languages_for( $user_id ) ) return true;
		return self::fail( 'review_forbidden', __( 'You may not do this.', 'iarf-network' ) );
	}

	/** A refusal in the contract's shape. */
	public static function fail( string $code, string $message, array $data = [] ): WP_Error {
		$status = IARF_Translation_Review_V1::ERRORS[ $code ] ?? 400;
		return new WP_Error( $code, $message, array_merge( [ 'status' => (int) $status ], $data ) );
	}

	/** A malformed argument or body. */
	public static function invalid( array $fields, string $detail = '' ): WP_Error {
		return self::fail( 'review_invalid_request', '' !== $detail ? $detail : __( 'The request is not valid.', 'iarf-network' ), [ 'fields' => array_values( array_map( 'strval', $fields ) ) ] );
	}

	/** A request parameter. */
	private static function param( $request, string $name ) {
		return $request->get_param( $name );
	}

	/** A required language the caller may read. */
	private static function reader_of( $value, int $user_id = 0 ) {
		if ( ! is_string( $value ) || '' === $value ) return self::invalid( [ 'language' ] );
		$tag = IARF_Translation_Review_V1::normalize_language( $value );
		if ( null === $tag || ! in_array( self::primary( $tag ), self::served_languages(), true ) ) return self::fail( 'review_language_unknown', __( 'The Network does not serve that language.', 'iarf-network' ) );
		$language = self::primary( $tag );
		$access = self::access( $user_id > 0 ? $user_id : (int) get_current_user_id(), $language );
		if ( null === $access ) return self::fail( 'review_forbidden', __( 'You may not review this language.', 'iarf-network' ) );
		return [ $language, $access ];
	}

	/** `GET translation-review/summary` (README section 7.1). */
	public static function route_summary() {
		$user_id = (int) get_current_user_id();
		$languages = [];
		$counts = [];
		foreach ( self::languages_for( $user_id ) as $language ) {
			$access = self::access( $user_id, $language );
			if ( null === $access ) continue;
			$wanted = $access['kinds'];
			foreach ( $access['refs'] as $ref ) {
				$parsed = self::parse_ref( $ref );
				if ( null !== $parsed && ! in_array( $parsed['kind'], $wanted, true ) ) $wanted[] = $parsed['kind'];
			}
			if ( ! self::events_enabled() ) $wanted = array_values( array_diff( $wanted, [ 'event' ] ) );
			$per_kind = [];
			foreach ( $wanted as $kind ) $per_kind[ $kind ] = self::summary_counts( $kind, $language, $access );
			$counts[ $language ] = $per_kind;
			$languages[] = [ 'language' => $language, 'role' => $access['role'], 'kinds' => self::summary_kinds( $language, $access, $counts[ $language ] ) ];
		}
		return rest_ensure_response( [ 'contract' => self::VERSION, 'owner' => self::OWNER, 'label' => __( 'Network', 'iarf-network' ), 'features' => [ 'history', 'suggestions', 'waiting' ], 'languages' => $languages ] );
	}

	/** The counts of one kind in one language. */
	private static function summary_counts( string $kind, string $language, array $access ): array {
		if ( 'subtitle' === $kind ) return self::subtitle_summary( $language, $access );
		if ( in_array( $kind, self::LINK_KINDS, true ) ) return self::lms_summary( $kind, $language, $access );
		if ( 'event' === $kind ) return self::event_summary( $language, $access );
		$db = self::db();
		$where = self::activity_conditions( $access, [ 'filter' => 'all' ] );
		$sum = static fn( string $name ): string => 'SUM( CASE WHEN ' . self::condition( $name, self::activity_digest_sql() ) . ' THEN 1 ELSE 0 END )';
		$sql = 'SELECT COUNT(*) AS total, ' . $sum( 'missing' ) . ' AS missing, ' . $sum( 'to_review' ) . ' AS to_review, ' . $sum( 'reviewed' ) . ' AS reviewed, '
			. $sum( 'source_changed' ) . ' AS source_changed, ' . $sum( 'has_draft' ) . ' AS has_draft, ' . $sum( 'submitted' ) . ' AS submitted '
			. self::activity_from() . ' AND ' . self::where_sql( $where );
		$row = $db->get_row( $db->prepare( $sql, $language ), ARRAY_A );
		$summary = self::summary_row( is_array( $row ) ? $row : [] );
		$summary['counts']['suggestions'] = self::activity_suggestion_items( $language, $access );
		return $summary;
	}

	/** How many activity items in the caller's scope carry an open suggestion in this language. */
	private static function activity_suggestion_items( string $language, array $access ): int {
		$keys = self::open_suggestion_keys( 'activity', $language );
		if ( [] === $keys ) return 0;
		$refs = array_map( static fn( string $key ): string => 'activity.' . $key, $keys );
		return self::activity_count( $language, $access, [ 'filter' => 'all', 'refs' => $refs ] );
	}

	/** The distinct store keys with at least one open suggestion in one language and store kind. */
	private static function open_suggestion_keys( string $store_kind, string $language ): array {
		$db = self::db();
		$rows = $db->get_results( $db->prepare( 'SELECT source_key FROM %i WHERE source_kind = %s AND target_language = %s AND state = \'open\'', [ self::table( 'suggestions' ), $store_kind, $language ] ), ARRAY_A );
		$keys = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) if ( is_array( $row ) && isset( $row['source_key'] ) ) $keys[ (string) $row['source_key'] ] = true;
		return array_keys( $keys );
	}

	/** Open suggestion counts by store key for one store kind and language, read in one query. */
	private static function open_counts_by_key( string $store_kind, string $language ): array {
		$counts = [];
		$db = self::db();
		$rows = $db->get_results( $db->prepare( 'SELECT source_key FROM %i WHERE source_kind = %s AND target_language = %s AND state = \'open\'', [ self::table( 'suggestions' ), $store_kind, $language ] ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : [] as $row ) if ( is_array( $row ) && isset( $row['source_key'] ) ) $counts[ (string) $row['source_key'] ] = ( $counts[ (string) $row['source_key'] ] ?? 0 ) + 1;
		return $counts;
	}

	/** The counts of the bounded event population, in one pass. */
	private static function event_summary( string $language, array $access ): array {
		$total = 0;
		$counts = [ 'missing' => 0, 'to_review' => 0, 'reviewed' => 0, 'source_changed' => 0, 'has_draft' => 0, 'submitted' => 0, 'suggestions' => 0, 'waiting' => 0 ];
		foreach ( self::event_candidates( $language, $access, [ 'filter' => 'all' ] ) as $row ) {
			++$total;
			if ( null === $row['live_mode'] ) ++$counts['missing'];
			elseif ( 'model' === (string) $row['live_mode'] ) ++$counts['to_review'];
			else ++$counts['reviewed'];
			if ( 1 === (int) $row['source_changed_flag'] ) ++$counts['source_changed'];
			if ( 1 === (int) $row['has_draft'] ) ++$counts['has_draft'];
			if ( 'in_review' === (string) $row['working_status'] ) ++$counts['submitted'];
			if ( ! empty( $row['suggestion_count'] ) ) ++$counts['suggestions'];
		}
		return [ 'total' => $total, 'counts' => $counts ];
	}

	/** The counts of one LMS link kind in one language, over its candidates. */
	private static function lms_summary( string $kind, string $language, array $access ): array {
		$total = 0;
		$counts = [ 'missing' => 0, 'to_review' => 0, 'reviewed' => 0, 'source_changed' => 0, 'has_draft' => 0, 'submitted' => 0, 'suggestions' => 0, 'waiting' => 0 ];
		foreach ( self::course_candidates( $language, $access, [ 'filter' => 'all', 'kind' => $kind ], (int) get_current_user_id() ) as $row ) {
			++$total;
			if ( isset( $counts[ (string) $row['state'] ] ) ) ++$counts[ (string) $row['state'] ];
			foreach ( [ 'source_changed', 'has_draft', 'submitted' ] as $flag ) if ( ! empty( $row['flags'][ $flag ] ) ) ++$counts[ $flag ];
		}
		return [ 'total' => $total, 'counts' => $counts ];
	}

	/** A summary row in the contract's shape, from one aggregate row. */
	private static function summary_row( array $row ): array {
		return [
			'total' => (int) ( $row['total'] ?? 0 ),
			'counts' => [
				'missing' => (int) ( $row['missing'] ?? 0 ),
				'to_review' => (int) ( $row['to_review'] ?? 0 ),
				'reviewed' => (int) ( $row['reviewed'] ?? 0 ),
				'source_changed' => (int) ( $row['source_changed'] ?? 0 ),
				'has_draft' => (int) ( $row['has_draft'] ?? 0 ),
				'submitted' => (int) ( $row['submitted'] ?? 0 ),
				'suggestions' => 0,
				'waiting' => (int) ( $row['waiting'] ?? 0 ),
			],
		];
	}

	/** The kinds a summary lists for one language. */
	private static function summary_kinds( string $language, array $access, array $counts ): array {
		$kinds = [];
		foreach ( array_keys( self::KINDS ) as $kind ) {
			if ( 'event' === $kind && ! self::events_enabled() ) continue;
			$named = false;
			foreach ( $access['refs'] as $ref ) {
				$parsed = self::parse_ref( $ref );
				$named = $named || ( null !== $parsed && $parsed['kind'] === $kind );
			}
			if ( ! in_array( $kind, $access['kinds'], true ) && ! $named ) continue;
			$row = $counts[ $kind ] ?? [ 'total' => 0, 'counts' => [ 'missing' => 0, 'to_review' => 0, 'reviewed' => 0, 'source_changed' => 0, 'has_draft' => 0, 'submitted' => 0, 'suggestions' => 0, 'waiting' => 0 ] ];
			$kinds[] = [ 'kind' => $kind, 'label' => self::kind_label( $kind ), 'opens' => in_array( $kind, self::LINK_KINDS, true ) ? 'link' : 'editor', 'total' => (int) $row['total'], 'counts' => $row['counts'] ];
		}
		unset( $language );
		return $kinds;
	}

	/** Parse the queue's arguments (README section 7.2). */
	private static function queue_args( $request ) {
		$args = [];
		$invalid = [];
		$filter = self::param( $request, 'filter' );
		if ( null !== $filter ) {
			if ( is_string( $filter ) && in_array( $filter, IARF_Translation_Review_V1::FILTERS, true ) ) $args['filter'] = $filter;
			else $invalid[] = 'filter';
		}
		$kind = self::param( $request, 'kind' );
		if ( null !== $kind ) {
			if ( is_string( $kind ) && isset( self::KINDS[ $kind ] ) ) $args['kind'] = $kind;
			else $invalid[] = 'kind';
		}
		$search = self::param( $request, 'search' );
		if ( null !== $search ) {
			if ( is_string( $search ) && ( function_exists( 'mb_strlen' ) ? mb_strlen( $search ) : strlen( $search ) ) <= 100 ) $args['search'] = $search;
			else $invalid[] = 'search';
		}
		$within = self::param( $request, 'within' );
		if ( null !== $within && '' !== $within ) {
			if ( is_string( $within ) && IARF_Translation_Review_V1::valid_ref( $within ) ) $args['within'] = $within;
			else $invalid[] = 'within';
		}
		$refs = self::param( $request, 'refs' );
		if ( null !== $refs && '' !== $refs ) {
			$list = is_array( $refs ) ? $refs : explode( ',', (string) $refs );
			$bad = [] === $list || count( $list ) > 100;
			foreach ( $list as $ref ) $bad = $bad || ! is_string( $ref ) || ! IARF_Translation_Review_V1::valid_ref( $ref );
			if ( $bad ) $invalid[] = 'refs';
			else $args['refs'] = array_values( array_unique( $list ) );
		}
		$orderby = self::param( $request, 'orderby' );
		if ( null !== $orderby ) {
			if ( is_string( $orderby ) && in_array( $orderby, [ 'title', 'updated' ], true ) ) $args['orderby'] = $orderby;
			else $invalid[] = 'orderby';
		}
		foreach ( [ 'page' => [ 1, PHP_INT_MAX ], 'per_page' => [ 1, 50 ] ] as $name => $range ) {
			$value = self::param( $request, $name );
			if ( null === $value ) continue;
			if ( ( is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,9}$/D', $value ) ) ) && (int) $value >= $range[0] && (int) $value <= $range[1] ) $args[ $name ] = (int) $value;
			else $invalid[] = $name;
		}
		return [] === $invalid ? $args : self::invalid( $invalid );
	}

	/** `GET translation-review/items` (README section 7.2). */
	public static function route_items( $request ) {
		$reader = self::reader_of( self::param( $request, 'language' ) );
		if ( is_wp_error( $reader ) ) return $reader;
		list( $language, $access ) = $reader;
		$args = self::queue_args( $request );
		if ( is_wp_error( $args ) ) return $args;
		$found = self::query_items( $language, $access, $args );
		return rest_ensure_response( [
			'contract' => self::VERSION,
			'owner' => self::OWNER,
			'language' => $language,
			'page' => isset( $args['refs'] ) ? 1 : (int) ( $args['page'] ?? 1 ),
			'per_page' => (int) ( $args['per_page'] ?? 25 ),
			'total' => $found['total'],
			'items' => self::item_rows( $found['rows'], $language ),
		] );
	}

	/** A kind's label for people. */
	private static function kind_label( string $kind ): string {
		switch ( $kind ) {
			case 'activity': return __( 'Feed posts', 'iarf-network' );
			case 'course': return __( 'Courses', 'iarf-network' );
			case 'session': return __( 'Sessions', 'iarf-network' );
			case 'subtitle': return __( 'Subtitles', 'iarf-network' );
			default: return __( 'Events', 'iarf-network' );
		}
	}

	// ------------------------------------------------------------------
	// One item
	// ------------------------------------------------------------------

	/** A translated head row of one item and language, or null. */
	private static function head_row( string $kind, string $key, string $language ): ?array {
		$db = self::db();
		try {
			if ( 'activity' === $kind ) {
				$sql = $db->prepare( 'SELECT working_revision,active_revision,state_json,updated_at FROM %i WHERE activity_id=%d AND target_language=%s', [ self::table( 'activity_translations' ), (int) $key, $language ] );
			} else {
				$sql = $db->prepare( "SELECT working_revision,published_revision,state_json,updated_at FROM %i WHERE source_kind='cal_event' AND source_key=%s AND target_language=%s", [ self::table( 'event_translations' ), $key, $language ] );
			}
			$row = $db->get_row( $sql, ARRAY_A );
			if ( ! is_array( $row ) ) return null;
			$state = json_decode( (string) $row['state_json'], true, 64, JSON_THROW_ON_ERROR );
		} catch ( Throwable $error ) {
			throw new RuntimeException( 'Unreadable translation state.' );
		}
		if ( ! is_array( $state ) ) throw new RuntimeException( 'Unreadable translation state.' );
		$live_key = 'activity' === $kind ? 'active' : 'published';
		if ( ! array_key_exists( 'working', $state ) || ! array_key_exists( $live_key, $state ) || ! is_array( $state['receipts'] ?? null ) ) throw new RuntimeException( 'Unreadable translation state.' );
		if ( null !== $state['working'] && ! is_array( $state['working'] ) ) throw new RuntimeException( 'Unreadable translation state.' );
		if ( null !== $state[ $live_key ] && ! is_array( $state[ $live_key ] ) ) throw new RuntimeException( 'Unreadable translation state.' );
		return [
			'working' => is_array( $state['working'] ) ? $state['working'] : null,
			'live' => is_array( $state[ $live_key ] ) ? $state[ $live_key ] : null,
			'working_revision' => (int) $row['working_revision'],
			'live_revision' => (int) ( 'activity' === $kind ? $row['active_revision'] : $row['published_revision'] ),
			'updated_at' => (string) $row['updated_at'],
		];
	}

	/** The live version row of an item, or null. */
	private static function live_version( string $kind, string $key, string $language, ?array $live ): ?array {
		if ( null === $live ) return null;
		if ( (int) ( $live['version_id'] ?? 0 ) > 0 ) {
			$row = IARF_Translation_Record::version( self::db(), $kind, $key, $language, (int) $live['version_id'] );
			if ( null !== $row ) return $row;
		}
		return IARF_Translation_Record::current_version( self::db(), $kind, $key, $language );
	}

	/** The activity source class, lazily. */
	private static function activity_source() {
		global $wpdb;
		if ( ! class_exists( 'IARF_Activity_Translation_Source', false ) ) require_once __DIR__ . '/class-activity-translation-source.php';
		return new IARF_Activity_Translation_Source( $wpdb );
	}

	/** The activity service, lazily. */
	private static function activity_service() {
		global $wpdb;
		if ( ! class_exists( 'IARF_Activity_Translation_Service', false ) ) require_once __DIR__ . '/class-activity-translation-service.php';
		return new IARF_Activity_Translation_Service( $wpdb );
	}

	/** The event service, lazily. */
	private static function event_service() {
		global $wpdb;
		if ( ! class_exists( 'IARF_Event_Translation_Service', false ) ) require_once __DIR__ . '/class-event-translation-service.php';
		return new IARF_Event_Translation_Service( $wpdb );
	}

	/** The event service class, lazily, for its public source facts. */
	private static function event_service_class() {
		self::event_service();
		return 'IARF_Event_Translation_Service';
	}

	/** The content admission class, lazily. */
	private static function content_class(): string {
		if ( ! class_exists( 'IARF_Activity_Translation_Content', false ) ) require_once __DIR__ . '/class-activity-translation-content.php';
		return 'IARF_Activity_Translation_Content';
	}

	/**
	 * Resolve one ref to an item an anonymous visitor may read and a run may translate.
	 *
	 * @return array{kind:string,key:string,id:int,source_title:string,display_title:string,source_html:string,source_hash:string,context:?string,row:?array}|null
	 */
	private static function resolve_source( array $parsed ): ?array {
		if ( 'subtitle' === $parsed['kind'] ) return null;
		if ( 'activity' === $parsed['kind'] ) {
			$id = (int) $parsed['key'];
			// The visibility rule is the source's, shared with the feed's `suggestible` flag.
			try {
				$snapshot = self::activity_source()->publicly_readable( [ $id ] )[ $id ] ?? null;
			} catch ( Throwable $error ) {
				return null;
			}
			if ( ! is_array( $snapshot ) ) return null;
			$is_comment = 'activity_comment' === (string) ( $snapshot['binding']['type'] ?? '' );
			$root = '';
			if ( $is_comment ) {
				$root_id = (int) ( $snapshot['binding']['root_id'] ?? 0 );
				foreach ( (array) ( $snapshot['context'] ?? [] ) as $unit ) if ( (int) ( $unit['activity_id'] ?? 0 ) === $root_id ) $root = (string) ( $unit['html'] ?? '' );
			}
			$own = self::plain_title( (string) $snapshot['source_html'] );
			return [
				'kind' => 'activity', 'key' => (string) $id, 'id' => $id,
				'source_title' => $is_comment ? self::reply_label( $root ) . ( '' === $own ? '' : ' ' . $own ) : $own,
				'display_title' => $is_comment ? self::reply_label( $root ) . ( '' === $own ? '' : ' ' . $own ) : $own,
				'source_html' => (string) $snapshot['source_html'],
				'title' => (string) ( $snapshot['title'] ?? '' ),
				'source_hash' => (string) $snapshot['source_hash'],
				'context' => $is_comment ? self::reply_label( $root ) : null,
				'row' => null,
			];
		}
		$row = self::event_source_row( $parsed['key'] );
		if ( null === $row ) return null;
		$title = (string) ( $row['title'] ?? '' );
		$html = (string) ( $row['description'] ?? '' );
		if ( '' === trim( $title ) && '' === trim( strip_tags( $html ) ) ) return null;
		$content = self::content_class();
		if ( is_wp_error( $content::analyze( $html, 'post' ) ) ) return null;
		$class = self::event_service_class();
		return [
			'kind' => 'event', 'key' => $parsed['key'], 'id' => (int) $row['id'],
			// The store and the SQL digest use the raw title; only the display falls back to the description.
			'source_title' => $title,
			'display_title' => '' !== trim( $title ) ? $title : self::plain_title( $html ),
			'source_html' => $html,
			'source_hash' => (string) $class::source_hash_for( $row ),
			'context' => null,
			'row' => $row,
		];
	}

	/** The working localization row of one LMS entity, or null. */
	private static function lms_working( int $course_id, string $entity_type, int $entity_id, string $language ): ?array {
		$db = self::db();
		$stored = self::lms_stored_language( $course_id, $language ) ?? $language;
		$row = $db->get_row( $db->prepare(
			"SELECT * FROM %i WHERE course_id = %d AND entity_type = %s AND entity_id = %d AND language_code = %s",
			[ $db->prefix . 'iarf_lms_localizations', $course_id, $entity_type, $entity_id, $stored ]
		), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * One course or session item as `GET items/{ref}` answers it for an
	 * opens:link kind (README section 7.3): the queue row's fields, no
	 * passages (the workspace holds the text), and no actions but view.
	 * Writes to these kinds are refused as a feature this owner does not
	 * offer through these routes.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	private static function build_lms_item( string $ref, string $language, array $parsed ) {
		$rows = self::course_rows_for_refs( $language, [ $ref ], (int) get_current_user_id() );
		if ( [] === $rows ) return self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		$row = $rows[0];
		$course_id = 'course' === $parsed['kind'] ? (int) $parsed['key'] : 0;
		if ( 'session' === $parsed['kind'] ) {
			$within = (string) ( $row['within'][0]['ref'] ?? '' );
			$course_id = 1 === preg_match( '/^course\.([1-9][0-9]*)$/D', $within, $match ) ? (int) $match[1] : 0;
		}
		$entity_type = 'course' === $parsed['kind'] ? 'course' : 'syllabus';
		$working = $course_id > 0 ? self::lms_working( $course_id, $entity_type, (int) $parsed['key'], $language ) : null;
		$users = self::user_names( [ $working['translator_user_id'] ?? null ] );
		$written_as = null;
		if ( null !== $working ) $written_as = 'manual' === (string) ( $working['provenance'] ?? '' ) ? 'person' : 'model';
		$submitted = null !== $working && 'in_review' === (string) ( $working['workflow_status'] ?? $working['status'] ?? '' );
		return array_merge( $row, [
			'language' => $language,
			'dir' => self::is_rtl( $language ) ? 'rtl' : 'ltr',
			'source_language' => IARF_Translation_Language_Policy::source_language(),
			'source_hash' => null !== $working && is_string( $working['source_hash'] ?? null ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', (string) $working['source_hash'] ) ? (string) $working['source_hash'] : hash( 'sha256', $ref . '|' . $language ),
			'passages' => [],
			'passages_total' => 0,
			'written_by' => 'person' === $written_as ? self::person( $working['translator_user_id'] ?? null, $users ) : null,
			'written_as' => $written_as,
			'handed_in' => $submitted ? [
				'by' => 'person' === $written_as ? self::person( $working['translator_user_id'] ?? null, $users ) : null,
				'via' => 'person' === $written_as ? 'person' : 'agent',
				'worker' => null,
				'at' => self::required_time( $working['updated_at'] ?? null ),
				'note' => substr( (string) ( $working['review_notes'] ?? '' ), 0, 2000 ),
			] : null,
			'returned' => null,
			'suggestions' => [],
			'can' => [
				'view' => true, 'take' => false, 'save' => false, 'confirm' => false, 'submit' => false,
				'publish' => false, 'publish_model' => false, 'check' => false, 'accept' => false,
				'return' => false, 'restore' => false, 'withdraw' => false, 'discard' => false, 'suggest' => false,
				'take_back' => false,
			],
			'next' => null,
		] );
	}

	/** Fetch every page of one branch's passages through S2, or the client's error. */
	public static function subtitle_fetch_doc( $client, string $branch_id, ?string $artifact_id = null ) {
		$passages = [];
		$doc = null;
		$offset = 0;
		do {
			// Pages after the first are pinned to the first page's head, so a
			// head that moves mid-read cannot splice two revisions (fix 5).
			$page = $client->get_branch_passages( $branch_id, $offset, 200, $artifact_id );
			if ( is_wp_error( $page ) ) return $page;
			if ( null === $doc ) $doc = $page;
			if ( null === $artifact_id && isset( $page['head']['artifact_id'] ) && '' !== (string) $page['head']['artifact_id'] ) $artifact_id = (string) $page['head']['artifact_id'];
			$doc['head'] = $page['head'] ?? $doc['head'];
			$doc['source'] = $page['source'] ?? $doc['source'];
			$doc['media'] = $page['media'] ?? $doc['media'];
			$page_passages = is_array( $page['passages'] ?? null ) ? $page['passages'] : [];
			foreach ( $page_passages as $passage ) $passages[] = $passage;
			$offset += count( $page_passages );
			$total = (int) ( $page['total'] ?? count( $passages ) );
		} while ( count( $passages ) < $total && [] !== $page_passages );
		$doc['passages'] = $passages;
		$doc['total'] = count( $passages );
		return $doc;
	}

	/** The working text stored with one snapshot row, decoded. */
	public static function subtitle_working( array $item ): ?array {
		$working = IARF_Pandrator_Subtitle_Store::decode_map( $item['working_json'] ?? null, [] );
		return [] === $working ? null : $working;
	}

	/** The draft and hand-in flags of one snapshot row against its live texts. */
	public static function subtitle_flags( array $item, array $live_texts ): array {
		$working = self::subtitle_working( $item );
		$has_draft = false;
		if ( null !== $working ) {
			foreach ( (array) ( $working['texts'] ?? [] ) as $key => $text ) {
				if ( ! is_string( $text ) ) continue;
				$live = (string) ( $live_texts[ $key ] ?? '' );
				if ( IARF_Pandrator_Client::trim_text( $text ) !== IARF_Pandrator_Client::trim_text( $live ) ) { $has_draft = true; break; }
			}
		}
		$waiting = null !== IARF_Pandrator_Subtitle_Store::outbox_waiting_for_item( (int) ( $item['id'] ?? 0 ) );
		return [
			'has_draft' => $waiting ? false : $has_draft,
			'submitted' => null !== $working && 'in_review' === (string) ( $working['status'] ?? '' ),
			'waiting' => $waiting,
		];
	}

	/**
	 * The recording descriptor of one bound item (contract section 7.3):
	 * the course's own main recording, as the course player serves it.
	 * Only ever built for a caller who may read the item.
	 */
	private static function subtitle_media( array $bound ): ?array {
		$db = self::db();
		$tracks = $db->prefix . 'iarf_lms_media_tracks';
		$sources = $db->prefix . 'iarf_lms_media_sources';
		$versions = $db->prefix . 'free_library_item_versions';
		$rows = $db->get_results( $db->prepare(
			"SELECT s.id AS source_id, s.track_id, s.provider, s.provider_ref, s.library_version_id, s.source_url, s.is_default, s.readiness_status, v.file_type, v.version_role, v.original_filename FROM %i t INNER JOIN %i s ON s.track_id = t.id LEFT JOIN %i v ON v.id = s.library_version_id WHERE t.course_id = %d AND t.entity_type = %s AND t.entity_id = %d AND t.role = 'main' AND t.timeline_group = %s AND s.readiness_status = 'ready' ORDER BY s.is_default DESC, s.id ASC",
			[ $tracks, $sources, $versions, (int) ( $bound['course_id'] ?? 0 ), (string) ( $bound['entity_type'] ?? '' ), (int) ( $bound['entity_id'] ?? 0 ), (string) ( $bound['timeline_group'] ?? '' ) ]
		), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) ( $db->last_error ?? '' ) ) return null;
		foreach ( $rows as $source ) {
			if ( ! is_array( $source ) ) continue;
			$provider = (string) ( $source['provider'] ?? '' );
			if ( 'youtube' === $provider && 1 === preg_match( '/^[A-Za-z0-9_-]{11}$/D', (string) ( $source['provider_ref'] ?? '' ) ) ) {
				return [ 'kind' => 'youtube', 'youtube_id' => (string) $source['provider_ref'], 'src' => null, 'offset_ms' => 0 ];
			}
			$version_id = (int) ( $source['library_version_id'] ?? 0 );
			if ( $version_id > 0 && function_exists( 'rest_url' ) ) {
				$args = [ 'inline' => 1, 'lms_course_id' => (int) ( $bound['course_id'] ?? 0 ) ];
				if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() && function_exists( 'wp_create_nonce' ) ) $args['_wpnonce'] = wp_create_nonce( 'wp_rest' );
				$url = function_exists( 'add_query_arg' ) ? add_query_arg( $args, rest_url( 'free-library/v1/downloads/version/' . $version_id ) ) : rest_url( 'free-library/v1/downloads/version/' . $version_id );
				$path = null;
				if ( function_exists( 'home_url' ) ) {
					$home = rtrim( (string) home_url( '/' ), '/' );
					if ( '' !== $home && str_starts_with( $url, $home . '/' ) ) $path = substr( $url, strlen( $home ) );
				}
				if ( null === $path ) {
					$parts = parse_url( $url );
					$home_parts = function_exists( 'home_url' ) ? parse_url( (string) home_url( '/' ) ) : [];
					if ( is_array( $parts ) && isset( $parts['path'] ) && ( ! isset( $parts['host'] ) || ( is_array( $home_parts ) && $parts['host'] === ( $home_parts['host'] ?? '' ) ) ) ) {
						$path = $parts['path'] . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
					}
				}
				if ( ! is_string( $path ) || '' === $path || ! str_starts_with( $path, '/' ) || str_starts_with( $path, '//' ) || str_contains( $path, '\\' ) || strlen( $path ) > 2048 || preg_match( '/[\x00-\x20\x7f]/', $path ) ) continue;
				$file_type = strtolower( (string) ( $source['file_type'] ?? '' ) );
				$filename = strtolower( (string) ( $source['original_filename'] ?? '' ) );
				$audio = str_starts_with( $file_type, 'audio' ) || 'audio' === (string) ( $source['version_role'] ?? '' ) || 1 === preg_match( '/\.(mp3|ogg|m4a|wav|flac)$/D', $filename );
				return [ 'kind' => $audio ? 'audio' : 'video', 'youtube_id' => null, 'src' => $path, 'offset_ms' => 0 ];
			}
		}
		return null;
	}

	/** The bound language and snapshot row of one subtitle ref, when the caller may read it. */
	public static function subtitle_bound_item( string $ref, string $language, int $user_id ) {
		$parsed = self::parse_ref( $ref );
		if ( null === $parsed || 'subtitle' !== $parsed['kind'] ) return self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		if ( ! self::subtitle_store_ready() ) return self::fail( 'review_unavailable', __( 'Reviewing translations is not available here yet.', 'iarf-network' ) );
		$bound = null;
		foreach ( IARF_Pandrator_Subtitle_Store::bound_languages_for( $language ) as $candidate ) {
			if ( (int) ( $candidate['source_track_id'] ?? 0 ) === (int) $parsed['key'] ) { $bound = $candidate; break; }
		}
		if ( null === $bound ) return self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		if ( ! self::subtitle_can_read( $user_id, $bound ) ) return self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		$item = IARF_Pandrator_Subtitle_Store::ensure_item( $bound );
		if ( null === $item ) return self::fail( 'review_unavailable', __( 'Reviewing translations is not available here yet.', 'iarf-network' ) );
		return [ $bound, $item ];
	}

	/** The passages document of one bound item: the cache when there is one, else a fresh S2 read. */
	public static function subtitle_doc_for( array $bound, array $item ): ?array {
		$cache_row = IARF_Pandrator_Subtitle_Store::cache_get( (int) $item['id'] );
		$doc = null !== $cache_row && (string) ( $cache_row['branch_id'] ?? '' ) === (string) $item['branch_id'] ? IARF_Pandrator_Subtitle_Store::cache_doc( $cache_row ) : null;
		$client = self::pandrator_client();
		$account_map = class_exists( 'IARF_Pandrator_Settings', false ) ? (array) IARF_Pandrator_Settings::get()['account_map'] : [];
		// Check the head as the item read does, so a stale cache is never acted on (fix 9).
		if ( null !== $doc && [] !== $doc['passages'] && null !== $client ) {
			$project = self::translation_project( $client, (string) ( $bound['translation_project_id'] ?? '' ) );
			if ( is_wp_error( $project ) ) return $doc;
			IARF_Pandrator_Subtitle_Store::refresh_from_project( is_array( $project ) ? $project : [], [ $bound ], $account_map );
			$selected = null;
			foreach ( (array) ( $project['branches'] ?? [] ) as $branch ) {
				if ( (string) ( $branch['id'] ?? '' ) === (string) $bound['branch_id'] ) { $selected = $branch['selected_translation'] ?? null; break; }
			}
			$selected_artifact = is_array( $selected ) ? (string) ( $selected['artifact_id'] ?? '' ) : '';
			if ( $selected_artifact === (string) ( $doc['head']['artifact_id'] ?? '' ) ) return $doc;
			if ( '' === $selected_artifact ) return [ 'head' => null, 'source' => null, 'passages' => [] ];
			$fetched = self::subtitle_fetch_doc( $client, (string) $bound['branch_id'] );
			if ( ! is_array( $fetched ) ) return $doc;
			IARF_Pandrator_Subtitle_Store::cache_put( $item, $fetched );
			IARF_Pandrator_Subtitle_Store::sync_from_doc( $item, $fetched, $account_map );
			return $fetched;
		}
		if ( null !== $doc && [] !== $doc['passages'] ) return $doc;
		if ( null === $client ) return null;
		$fetched = self::subtitle_fetch_doc( $client, (string) $bound['branch_id'] );
		if ( ! is_array( $fetched ) ) return null;
		IARF_Pandrator_Subtitle_Store::cache_put( $item, $fetched );
		IARF_Pandrator_Subtitle_Store::sync_from_doc( $item, $fetched, $account_map );
		return $fetched;
	}

	/** What one caller may do to one subtitle item, from the service's gate (fix 3). */
	private static function subtitle_can( array $bound, array $item, ?array $working, ?array $version, array $live_texts, ?array $waiting_entry, int $user_id ): array {
		if ( ! class_exists( 'IARF_Pandrator_Subtitle_Service', false ) ) require_once __DIR__ . '/class-pandrator-subtitle-service.php';
		return IARF_Pandrator_Subtitle_Service::can_for( [
			'bound' => $bound,
			'item' => $item,
			'working' => $working,
			'version' => $version,
			'live' => $live_texts,
			'waiting_entry' => $waiting_entry,
			'person' => IARF_Translation_Record::is_person(),
			'staff' => self::is_staff( $user_id ),
			'user_id' => $user_id,
		] );
	}

	/**
	 * One subtitle item as `GET items/{ref}` answers it (README section 7.3):
	 * the branch head through S2 (all pages), paired English and times,
	 * cached per bound language; with a cache, only the head artifact is
	 * asked (one S1) and the item opens from what was kept when Pandrator
	 * does not answer.
	 *
	 * @param array<string,mixed> $opts `passages`, `from`, `limit`, `filter`, `kind`, `with_next`.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function build_subtitle_item( string $ref, string $language, array $parsed, array $opts = [] ) {
		if ( ! self::subtitle_store_ready() ) return self::fail( 'review_unavailable', __( 'Reviewing translations is not available here yet.', 'iarf-network' ) );
		$bound = null;
		foreach ( IARF_Pandrator_Subtitle_Store::bound_languages_for( $language ) as $candidate ) {
			if ( (int) ( $candidate['source_track_id'] ?? 0 ) === (int) $parsed['key'] ) { $bound = $candidate; break; }
		}
		if ( null === $bound ) return self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		$user_id = (int) get_current_user_id();
		if ( ! self::subtitle_can_read( $user_id, $bound ) ) return self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		$item = IARF_Pandrator_Subtitle_Store::ensure_item( $bound );
		if ( null === $item ) return self::fail( 'review_unavailable', __( 'Reviewing translations is not available here yet.', 'iarf-network' ) );
		$client = self::pandrator_client();
		$account_map = class_exists( 'IARF_Pandrator_Settings', false ) ? (array) IARF_Pandrator_Settings::get()['account_map'] : [];
		$cache_row = IARF_Pandrator_Subtitle_Store::cache_get( (int) $item['id'] );
		$cache_doc = null !== $cache_row && (string) ( $cache_row['branch_id'] ?? '' ) === (string) $item['branch_id'] ? IARF_Pandrator_Subtitle_Store::cache_doc( $cache_row ) : null;
		if ( null !== $cache_doc && [] === $cache_doc['passages'] ) $cache_doc = null;
		$choice_none = 'none' === (string) ( $opts['passages'] ?? 'all' );
		$doc = null;
		$missing = false;
		$fresh_fetch = false;
		if ( null !== $cache_doc && $choice_none ) {
			$doc = $cache_doc;
		} elseif ( $choice_none ) {
			// No passages are being built: the snapshot and version rows carry the item.
			$doc = [ 'head' => null, 'source' => null, 'passages' => [] ];
		} elseif ( null !== $client && null !== $cache_doc ) {
			$project = self::translation_project( $client, (string) ( $bound['translation_project_id'] ?? '' ) );
			if ( is_array( $project ) ) {
				IARF_Pandrator_Subtitle_Store::refresh_from_project( $project, [ $bound ], $account_map );
				$item = IARF_Pandrator_Subtitle_Store::item_by_id( (int) $item['id'] ) ?? $item;
				$selected = null;
				foreach ( (array) ( $project['branches'] ?? [] ) as $branch ) {
					if ( (string) ( $branch['id'] ?? '' ) === (string) $bound['branch_id'] ) { $selected = $branch['selected_translation'] ?? null; break; }
				}
				$selected_artifact = is_array( $selected ) ? (string) ( $selected['artifact_id'] ?? '' ) : '';
				if ( '' !== $selected_artifact && $selected_artifact === (string) ( $cache_doc['head']['artifact_id'] ?? '' ) ) {
					$doc = $cache_doc;
				} elseif ( '' === $selected_artifact ) {
					$missing = true;
				} else {
					$fetched = self::subtitle_fetch_doc( $client, (string) $bound['branch_id'] );
					if ( is_array( $fetched ) ) { $doc = $fetched; $fresh_fetch = true; }
					elseif ( 'not_found' === (string) ( $fetched->get_error_data()['classification'] ?? '' ) ) $missing = true;
					else $doc = $cache_doc;
				}
			} else {
				// Offline (or refused, or the connection is switched off):
				// the item opens as it was last read.
				$doc = $cache_doc;
			}
		} elseif ( null !== $client ) {
			$fetched = self::subtitle_fetch_doc( $client, (string) $bound['branch_id'] );
			if ( is_array( $fetched ) ) { $doc = $fetched; $fresh_fetch = true; }
			elseif ( 'not_found' === (string) ( $fetched->get_error_data()['classification'] ?? '' ) ) $missing = true;
			else return self::fail( 'review_unavailable', __( 'These subtitles can\'t be opened just now. Please try again later.', 'iarf-network' ) );
		} elseif ( null !== $cache_doc ) {
			$doc = $cache_doc;
		} else {
			return self::fail( 'review_unavailable', __( 'These subtitles can\'t be opened just now. Please try again later.', 'iarf-network' ) );
		}
		$version = null;
		$live_texts = [];
		$doc_is_live = true;
		if ( null !== $doc ) {
			if ( $fresh_fetch ) IARF_Pandrator_Subtitle_Store::cache_put( $item, $doc );
			// Only a document read just now, or one for the item's live head, may move the item. A cached
			// document for an older head would move it back.
			$doc_head = (string) ( $doc['head']['artifact_id'] ?? '' );
			if ( '' !== $doc_head && ( $fresh_fetch || $doc_head === (string) ( $item['live_artifact_id'] ?? '' ) ) ) {
				$synced = IARF_Pandrator_Subtitle_Store::sync_from_doc( $item, $doc, $account_map );
				if ( null !== $synced ) $item = $synced;
			}
			$doc_is_live = '' === $doc_head || $doc_head === (string) ( $item['live_artifact_id'] ?? '' );
			$version = IARF_Pandrator_Subtitle_Store::current_version( (int) $item['id'] );
			if ( $doc_is_live ) {
				foreach ( (array) $doc['passages'] as $passage ) $live_texts[ (string) $passage['id'] ] = (string) ( $passage['text'] ?? '' );
			} elseif ( null !== $version ) {
				// The cached text is for an older head: the English the item's own live version was synced from stands in for it.
				foreach ( IARF_Pandrator_Subtitle_Store::decode_map( $version['passages_json'] ?? null, [] ) as $key => $text ) $live_texts[ (string) $key ] = (string) $text;
			}
			if ( null !== $version && empty( $version['passages_json'] ) ) {
				// The S1 refresh recorded the head before its passages were read.
			}
		}
		if ( null !== $doc && $doc_is_live && '' !== (string) ( $item['withdrawn_artifact_id'] ?? '' ) && (string) ( $item['withdrawn_artifact_id'] ?? '' ) === (string) ( $doc['head']['artifact_id'] ?? '' ) ) {
			$live_texts = [];
			$version = null;
		}
		$working = self::subtitle_working( $item );
		$flags = self::subtitle_flags( $item, $live_texts );
		$waiting_entry = IARF_Pandrator_Subtitle_Store::outbox_waiting_for_item( (int) $item['id'] );
		$decoded_check = null !== $version && is_string( $version['machine_check_json'] ?? null ) ? json_decode( (string) $version['machine_check_json'], true ) : null;
		$users = self::user_names( [
			$version['published_by'] ?? null,
			$version['written_by'] ?? null,
			$version['accepted_by'] ?? null,
			$working['written_by'] ?? null,
			$working['handed_in']['by'] ?? null,
			$working['returned']['by'] ?? null,
			is_array( $decoded_check ) ? ( is_array( $decoded_check['by'] ?? null ) ? ( $decoded_check['by']['id'] ?? null ) : ( $decoded_check['by'] ?? null ) ) : null,
		] );
		$row = self::subtitle_row( $item, $version, $users, $flags );
		// Passages, paired with their English and times.
		$choice = (string) ( $opts['passages'] ?? 'all' );
		$passages = [];
		$total = 0;
		if ( 'none' !== $choice && null !== $doc ) {
			$recorded = null !== $version ? IARF_Pandrator_Subtitle_Store::decode_map( $version['english_hashes_json'] ?? null, [] ) : IARF_Pandrator_Subtitle_Store::decode_map( $working['english_hashes'] ?? null, [] );
			$doubts = [];
			if ( null !== $version && is_string( $version['machine_check_json'] ?? null ) ) {
				$decoded_check = json_decode( (string) $version['machine_check_json'], true );
				if ( is_array( $decoded_check ) && is_array( $decoded_check['doubts'] ?? null ) ) $doubts = array_values( array_filter( $decoded_check['doubts'], 'is_string' ) );
			}
			$working_texts = is_array( $working['texts'] ?? null ) ? $working['texts'] : [];
			$baselines = is_array( $working['baselines'] ?? null ) ? $working['baselines'] : [];
			$all = [];
			foreach ( (array) $doc['passages'] as $passage ) {
				$key = (string) ( $passage['id'] ?? '' );
				if ( '' === $key ) continue;
				$fingerprint = IARF_Pandrator_Subtitle_Store::passage_fingerprint( (string) ( $passage['source_text'] ?? '' ) );
				$working_text = isset( $working_texts[ $key ] ) && is_string( $working_texts[ $key ] ) ? (string) $working_texts[ $key ] : null;
				$live_text = isset( $live_texts[ $key ] ) && '' !== (string) $live_texts[ $key ] ? (string) $live_texts[ $key ] : null;
				$live_changed = false;
				if ( null !== $working_text && isset( $baselines[ $key ] ) && is_string( $baselines[ $key ] ) ) {
					$live_changed = ! hash_equals( (string) $baselines[ $key ], IARF_Pandrator_Client::text_sha256( (string) ( $live_texts[ $key ] ?? '' ) ) );
				}
				$start = isset( $passage['start_ms'] ) ? (int) $passage['start_ms'] : null;
				$end = isset( $passage['end_ms'] ) ? (int) $passage['end_ms'] : null;
				if ( null === $start || null === $end || $start < 0 || $end < $start ) { $start = null; $end = null; }
				$speaker = isset( $passage['speaker'] ) && is_string( $passage['speaker'] ) && '' !== trim( $passage['speaker'] ) ? trim( $passage['speaker'] ) : null;
				$all[] = [
					'key' => $key,
					'label' => null !== $speaker ? $speaker : sprintf( __( 'Passage %d', 'iarf-network' ), (int) ( $passage['ordinal'] ?? count( $all ) ) + 1 ),
					'context' => null,
					'format' => 'text',
					'line_breaks' => null,
					'source' => (string) ( $passage['source_text'] ?? '' ),
					'working' => $working_text,
					'live' => $live_text,
					'fingerprint' => $fingerprint,
					'source_changed' => isset( $recorded[ $key ] ) && is_string( $recorded[ $key ] ) && ! hash_equals( (string) $recorded[ $key ], $fingerprint ),
					'live_changed' => $live_changed,
					'start_ms' => $start,
					'end_ms' => $end,
				];
			}
			// Working text for passages the head no longer has stays visible
			// after the last current passage, marked changed meanwhile.
			$doc_ids = [];
			foreach ( (array) $doc['passages'] as $doc_passage ) if ( is_array( $doc_passage ) ) $doc_ids[ (string) ( $doc_passage['id'] ?? '' ) ] = true;
			foreach ( $working_texts as $gone_key => $gone_text ) {
				if ( isset( $doc_ids[ $gone_key ] ) ) continue;
				$all[] = [
					'key' => $gone_key,
					'label' => sprintf( __( 'Passage %d', 'iarf-network' ), count( $all ) + 1 ),
					'context' => null,
					'format' => 'text',
					'line_breaks' => null,
					'source' => '',
					'working' => (string) $gone_text,
					'live' => null,
					'fingerprint' => is_array( $working['english_hashes'] ?? null ) && isset( $working['english_hashes'][ $gone_key ] ) ? (string) $working['english_hashes'][ $gone_key ] : IARF_Pandrator_Subtitle_Store::passage_fingerprint( '' ),
					'source_changed' => false,
					'live_changed' => isset( $baselines[ $gone_key ] ),
					'start_ms' => null,
					'end_ms' => null,
				];
			}
			$chosen = [];
			foreach ( $all as $passage ) {
				if ( 'changed' === $choice ) {
					$text = null !== $working ? $passage['working'] : $passage['live'];
					if ( ! ( $passage['source_changed'] || null === $text ) ) continue;
				}
				if ( 'doubted' === $choice && ! in_array( $passage['key'], $doubts, true ) ) continue;
				$chosen[] = $passage;
			}
			$total = count( $chosen );
			$passages = array_slice( $chosen, max( 0, (int) ( $opts['from'] ?? 0 ) ), max( 1, (int) ( $opts['limit'] ?? 200 ) ) );
		}
		$handed = is_array( $working['handed_in'] ?? null ) ? $working['handed_in'] : null;
		$returned = is_array( $working['returned'] ?? null ) ? $working['returned'] : null;
		$next = null;
		if ( ! empty( $opts['with_next'] ) ) {
			$next_args = [ 'filter' => (string) ( $opts['filter'] ?? 'all' ), 'kind' => 'subtitle' ];
			foreach ( self::subtitle_candidates( $language, $next_args, $user_id, false ) as $index => $candidate ) {
				if ( $candidate['ref'] !== $ref ) continue;
				$following = self::subtitle_candidates( $language, $next_args, $user_id, false )[ $index + 1 ] ?? null;
				$next = null === $following ? null : [ 'ref' => $following['ref'], 'title' => (string) $following['source_title'] ];
				break;
			}
		}
		return array_merge( $row, [
			'language' => $language,
			'dir' => self::is_rtl( $language ) ? 'rtl' : 'ltr',
			'source_language' => IARF_Translation_Language_Policy::source_language(),
			'source_hash' => (string) ( $item['source_hash'] ?? '' ),
			'passages' => $passages,
			'passages_total' => $total,
			'written_by' => null !== $working && 'person' === (string) ( $working['written_as'] ?? '' ) ? self::person( $working['written_by'] ?? null, $users ) : null,
			'written_as' => null !== $working ? ( 'person' === (string) ( $working['written_as'] ?? '' ) ? 'person' : 'model' ) : null,
			'handed_in' => null === $handed ? null : [
				'by' => self::person( $handed['by'] ?? null, $users ),
				'via' => 'agent' === (string) ( $handed['via'] ?? '' ) ? 'agent' : 'person',
				'worker' => is_string( $handed['worker'] ?? null ) ? $handed['worker'] : null,
				'at' => self::required_time( $handed['at'] ?? null ),
				'note' => (string) ( $handed['note'] ?? '' ),
			],
			'returned' => null === $returned || null === self::person( $returned['by'] ?? null, $users ) ? null : [
				'by' => self::person( $returned['by'] ?? null, $users ),
				'via' => 'agent' === (string) ( $returned['via'] ?? '' ) ? 'agent' : 'person',
				'at' => self::required_time( $returned['at'] ?? null ),
				'note' => (string) ( $returned['note'] ?? '' ),
			],
			'suggestions' => [],
			'media' => self::subtitle_media( $bound ),
			'waiting' => null === $waiting_entry ? null : [
				'since' => self::required_time( $waiting_entry['created_at'] ?? null ),
				'sending' => 'sending' === (string) ( $waiting_entry['state'] ?? '' ),
			],
			'can' => self::subtitle_can( $bound, $item, $working, $version, $live_texts, $waiting_entry, $user_id ),
			'next' => $next,
		] );
	}

	/**
	 * One item as `GET items/{ref}` answers it (README section 7.3).
	 *
	 * @param array<string,mixed> $opts `passages` (`all`, `changed`, `doubted`, `none`), `from`, `limit`, `filter`, `kind`.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function build_item( string $ref, string $language, array $opts = [] ) {
		$parsed = self::parse_ref( $ref );
		$user_id = (int) get_current_user_id();
		$access = $parsed ? self::access( $user_id, $language ) : null;
		if ( null === $parsed || null === $access || ! self::covered( $access, $ref, $parsed['kind'] ) ) return self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		if ( 'event' === $parsed['kind'] && ! self::events_enabled() ) return self::fail( 'review_feature_unavailable', __( 'Event translations are not switched on.', 'iarf-network' ) );
		if ( in_array( $parsed['kind'], self::LINK_KINDS, true ) ) return self::build_lms_item( $ref, $language, $parsed );
		if ( 'subtitle' === $parsed['kind'] ) return self::build_subtitle_item( $ref, $language, $parsed, $opts );
		$source = self::resolve_source( $parsed );
		if ( null === $source ) return self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		try {
			$head = self::head_row( $parsed['kind'], $parsed['key'], $language );
		} catch ( Throwable $error ) {
			return self::fail( 'review_unavailable', __( 'Reviewing translations is not available here yet.', 'iarf-network' ) );
		}
		$working = is_array( $head['working'] ?? null ) ? $head['working'] : null;
		$live = is_array( $head['live'] ?? null ) ? $head['live'] : null;
		$version = self::live_version( self::store_kind( $parsed['kind'] ), $parsed['key'], $language, $live );
		$english = self::english_passages( $parsed['kind'], $source );
		$digest = self::source_digest( $parsed['kind'], $source );
		$has_draft = IARF_Translation_Record::has_draft( self::store_kind( $parsed['kind'] ), [ 'state' => [ 'working' => $working, ( 'activity' === $parsed['kind'] ? 'active' : 'published' ) => $live ] ] );
		// Per passage, as the run service derives it: a present English passage the
		// slot's fingerprints do not cover. A removed passage does not count; a
		// slot with no fingerprints falls back to the digest comparison.
		$slot_changed = static function ( ?array $slot ) use ( $parsed, $english, $digest ): bool {
			if ( null === $slot ) return false;
			$hashes = IARF_Translation_Record::hash_map( $slot['unit_hashes'] ?? null );
			if ( [] === $hashes ) return ! is_string( $slot['source_digest'] ?? null ) || ! hash_equals( (string) $slot['source_digest'], $digest );
			foreach ( IARF_Translation_Record::passages( self::store_kind( $parsed['kind'] ) ) as $passage_key => $definition ) {
				$english_text = (string) ( $english[ $passage_key ] ?? '' );
				if ( '' === $english_text ) continue;
				if ( ! isset( $hashes[ $passage_key ] ) || ! hash_equals( (string) $hashes[ $passage_key ], IARF_Translation_Record::fingerprint( $definition['format'], $english_text ) ) ) return true;
			}
			return false;
		};
		$changed = null === $live ? $slot_changed( $working ) : $slot_changed( $live );
		$facts = [
			'live' => null !== $live,
			'mode' => null !== $live ? ( 'model' === ( $live['mode'] ?? '' ) ? 'model' : 'review' ) : null,
			'state' => null === $live ? 'missing' : ( 'model' === ( $live['mode'] ?? '' ) ? 'to_review' : 'reviewed' ),
			'version' => (int) ( $live['version_id'] ?? 0 ),
			'published_at' => $version['published_at'] ?? null,
			'published_by' => $version['published_by'] ?? null,
			'worker' => $version['worker'] ?? null,
			'reviewed_by' => $version['accepted_by'] ?? null,
			'reviewed_at' => $version['accepted_at'] ?? null,
			'reviewed_via' => null !== ( $version['accepted_by'] ?? null ) ? ( 'agent' === ( $version['accepted_via'] ?? '' ) ? 'agent' : 'person' ) : null,
			'check' => $version['machine_check'] ?? null,
			'source_changed' => $changed,
			'has_draft' => 1 === $has_draft,
			'submitted' => 'in_review' === ( $working['status'] ?? '' ),
			'revision' => (int) ( $head['working_revision'] ?? 0 ) + (int) ( $head['live_revision'] ?? 0 ),
			'title' => null !== $live && 'event' === $parsed['kind'] && is_string( $version['title'] ?? null ) && '' !== trim( (string) $version['title'] ) ? (string) $version['title'] : null,
			'updated_at' => max( (string) ( $head['updated_at'] ?? '' ), (string) ( $version['published_at'] ?? '' ) ),
		];
		$written_by = null !== $working && 'person' === ( $working['written_as'] ?? '' ) ? ( $working['written_by'] ?? null ) : null;
		$handed = is_array( $working['handed_in'] ?? null ) ? $working['handed_in'] : null;
		$returned = is_array( $working['returned'] ?? null ) ? $working['returned'] : null;
		$check_by = is_string( $facts['check'] ) ? json_decode( $facts['check'], true ) : null;
		$users = self::user_names( [ $facts['published_by'], $facts['reviewed_by'], $written_by, $handed['by'] ?? null, $returned['by'] ?? null, is_array( $check_by ) ? ( is_array( $check_by['by'] ?? null ) ? ( $check_by['by']['id'] ?? null ) : ( $check_by['by'] ?? null ) ) : null ] );
		$item = self::describe( $parsed['kind'], $parsed['key'], (string) $source['display_title'], $language, $facts, self::urls( $parsed, $source, $language ), $users );
		$item['revision'] = (int) $facts['revision'];
		$choice = (string) ( $opts['passages'] ?? 'all' );
		if ( 'none' === $choice ) {
			$page = [];
			$total = 0;
		} else {
			$check_row = is_array( $facts['check'] ) ? $facts['check'] : ( is_string( $facts['check'] ) ? json_decode( $facts['check'], true ) : null );
			$doubts = is_array( $check_row ) && is_array( $check_row['doubts'] ?? null ) ? array_values( array_filter( $check_row['doubts'], 'is_string' ) ) : [];
			list( $page, $total ) = self::choose_passages( $parsed['kind'], $source, $english, $working, $live, $doubts, $choice, (int) ( $opts['from'] ?? 0 ), (int) ( $opts['limit'] ?? 200 ) );
		}
		$item = array_merge( $item, [
			'language' => $language,
			'dir' => self::is_rtl( $language ) ? 'rtl' : 'ltr',
			'source_language' => IARF_Translation_Language_Policy::source_language(),
			'source_hash' => (string) $source['source_hash'],
			'passages' => $page,
			'passages_total' => $total,
			'written_by' => self::person( $written_by, $users ),
			'written_as' => null !== $working ? ( 'person' === ( $working['written_as'] ?? '' ) ? 'person' : 'model' ) : null,
			'handed_in' => null === $handed ? null : [
				'by' => self::person( $handed['by'] ?? null, $users ),
				'via' => 'agent' === ( $handed['via'] ?? '' ) ? 'agent' : 'person',
				'worker' => is_string( $handed['worker'] ?? null ) ? $handed['worker'] : null,
				'at' => self::required_time( $handed['at'] ?? null, $head['updated_at'] ?? null ),
				'note' => (string) ( $handed['note'] ?? '' ),
			],
			'returned' => null === $returned || null === self::person( $returned['by'] ?? null, $users ) ? null : [
				'by' => self::person( $returned['by'] ?? null, $users ),
				'via' => 'agent' === ( $returned['via'] ?? '' ) ? 'agent' : 'person',
				'at' => self::required_time( $returned['at'] ?? null, $head['updated_at'] ?? null ),
				'note' => (string) ( $returned['note'] ?? '' ),
			],
			'suggestions' => self::suggestion_shapes_for_rows( self::open_suggestion_rows( $parsed['kind'], $parsed['key'], $language ) ),
			'can' => self::can_matrix( $parsed, $language, $user_id, $facts, $working, $live ),
			'next' => empty( $opts['with_next'] ) ? null : self::next_item( $language, $access, (string) ( $opts['filter'] ?? 'all' ), (string) ( $opts['kind'] ?? '' ), 'activity' === $parsed['kind'] ? (string) $source['source_html'] : (string) $source['source_title'], (int) $source['id'], self::ref_of( $parsed['kind'], $parsed['key'] ) ),
		] );
		$item['suggestion_count'] = self::open_suggestion_count( $parsed['kind'], $parsed['key'], $language );
		return $item;
	}

	/** The English passages of an item, as the store fingerprints them. */
	private static function english_passages( string $kind, array $source ): array {
		if ( 'activity' !== $kind ) return [ 'title' => (string) $source['source_title'], 'description' => (string) $source['source_html'] ];
		$english = [ 'body' => (string) $source['source_html'] ];
		if ( isset( $source['title'] ) && is_string( $source['title'] ) && '' !== $source['title'] ) $english = [ 'title' => $source['title'] ] + $english;
		return $english;
	}

	/** The source digest of an item. */
	private static function source_digest( string $kind, array $source ): string {
		return 'activity' === $kind
			? IARF_Translation_Record::activity_digest( (string) $source['source_html'], (string) ( $source['title'] ?? '' ) )
			: IARF_Translation_Record::event_digest( (string) $source['source_title'], (string) $source['source_html'] );
	}

	/** The passages of an item before paging, and how many a choice matches. */
	private static function choose_passages( string $kind, array $source, array $english, ?array $working, ?array $live, array $doubts, string $choice, int $from, int $limit ): array {
		$store = self::store_kind( $kind );
		$working_texts = null !== $working ? IARF_Translation_Record::texts( $store, $working ) : [];
		$live_texts = null !== $live ? IARF_Translation_Record::texts( $store, $live ) : [];
		$recorded = null !== $live ? IARF_Translation_Record::hash_map( $live['unit_hashes'] ?? null ) : ( null !== $working ? IARF_Translation_Record::hash_map( $working['unit_hashes'] ?? null ) : [] );
		$passages = [];
		foreach ( IARF_Translation_Record::passages( $store ) as $key => $passage ) {
			if ( ! isset( $english[ $key ] ) || '' === $english[ $key ] ) continue;
			$fingerprint = IARF_Translation_Record::fingerprint( $passage['format'], (string) $english[ $key ] );
			$passages[] = [
				'key' => $key,
				'label' => self::passage_label( $kind, $key, $source ),
				'context' => 'activity' === $kind ? ( $source['context'] ?? null ) : null,
				'format' => $passage['format'],
				'line_breaks' => null,
				'source' => (string) $english[ $key ],
				'working' => isset( $working_texts[ $key ] ) && '' !== $working_texts[ $key ] ? (string) $working_texts[ $key ] : null,
				'live' => isset( $live_texts[ $key ] ) && '' !== $live_texts[ $key ] ? (string) $live_texts[ $key ] : null,
				'fingerprint' => $fingerprint,
				'source_changed' => isset( $recorded[ $key ] ) && is_string( $recorded[ $key ] ) && ! hash_equals( (string) $recorded[ $key ], $fingerprint ),
			];
		}
		$chosen = [];
		foreach ( $passages as $passage ) {
			if ( 'changed' === $choice ) {
				$text = null !== $working ? $passage['working'] : $passage['live'];
				if ( ! ( $passage['source_changed'] || null === $text ) ) continue;
			}
			if ( 'doubted' === $choice && ! in_array( $passage['key'], $doubts, true ) ) continue;
			$chosen[] = $passage;
		}
		return [ array_slice( $chosen, max( 0, $from ), max( 1, $limit ) ), count( $chosen ) ];
	}

	/** A passage's name for people. */
	private static function passage_label( string $kind, string $key, array $source ): string {
		if ( 'activity' === $kind ) {
			if ( 'title' === $key ) return __( 'Title', 'iarf-network' );
			return 'body' === $key && null !== ( $source['context'] ?? null ) ? _x( 'Reply', 'label of a translated passage that is a reply to a feed post', 'iarf-network' ) : __( 'Text', 'iarf-network' );
		}
		return 'title' === $key ? __( 'Title', 'iarf-network' ) : __( 'Description', 'iarf-network' );
	}

	/**
	 * What the caller may do to an item (README section 7.3).
	 *
	 * @return array<string,bool>
	 */
	private static function can_matrix( array $parsed, string $language, int $user_id, array $facts, ?array $working, ?array $live ): array {
		$item = [ 'language' => $language, 'owner' => self::OWNER, 'kind' => $parsed['kind'], 'ref' => self::ref_of( $parsed['kind'], $parsed['key'] ), 'within' => [] ];
		$staff = self::is_staff( $user_id );
		$person = IARF_Translation_Record::is_person();
		$suggest = self::may_suggest( $parsed, $language, $user_id, $facts, $person, $staff );
		$allowed = static fn( string $action ): bool => $staff || iarf_translation_review_can_v1( $user_id, $action, $item );
		$acts = $person || $staff;
		$submitted = (bool) $facts['submitted'];
		$accept = $acts && $allowed( 'accept' );
		$written = null !== $working ? ( 'person' === ( $working['written_as'] ?? '' ) ? 'person' : 'model' ) : null;
		$handed_by = (int) ( $working['handed_in']['by'] ?? 0 );
		return [
			'view' => true,
			'take' => $staff || iarf_translation_review_can_v1( $user_id, 'take', $item ),
			'save' => ( $person ? $allowed( 'save' ) : $staff ) && ( ! $submitted || ! $acts || $accept ),
			'confirm' => $acts && $allowed( 'confirm' ) && null !== $live && 'model' === $facts['mode'] && ! $facts['source_changed'] && ! $facts['has_draft'] && ! $submitted,
			'submit' => $acts && $allowed( 'submit' ) && ! $submitted,
			'publish' => $acts && $allowed( 'publish' ) && ! ( $submitted && $handed_by > 0 && $handed_by !== $user_id ),
			'publish_model' => $staff,
			'check' => null !== $live && $staff,
			'accept' => $accept && $submitted,
			'return' => $accept && $submitted,
			'restore' => $acts && $allowed( 'publish' ),
			'withdraw' => null !== $live && $staff,
			'discard' => null !== $working
				&& ( $person ? $allowed( 'save' ) && ( 'model' === $written || (int) ( $working['written_by'] ?? 0 ) === $user_id ) : $staff && 'model' === $written )
				&& ( ! $submitted || $accept ),
			'suggest' => $suggest,
			'take_back' => false,
		];
	}

	/**
	 * Whether the caller may suggest on this item (contract section 7.6,
	 * rule 1): the helper's signed-in and not-English parts, a person's act
	 * (staff through an agent excepted), live text, an editor kind, and the
	 * public page readable by this caller.
	 */
	private static function may_suggest( array $parsed, string $language, int $user_id, array $facts, bool $person, bool $staff ): bool {
		if ( in_array( $parsed['kind'], self::LINK_KINDS, true ) || 'subtitle' === $parsed['kind'] || empty( $facts['live'] ) ) return false;
		if ( ! $person && ! $staff ) return false;
		$item = [ 'language' => $language, 'owner' => self::OWNER, 'kind' => $parsed['kind'], 'ref' => self::ref_of( $parsed['kind'], $parsed['key'] ), 'within' => [] ];
		if ( ! iarf_translation_review_can_v1( $user_id, 'suggest', $item ) ) return false;
		if ( 'event' === $parsed['kind'] ) {
			if ( ! class_exists( 'IARF_Content_Translation_Schema', false ) ) require_once __DIR__ . '/class-content-translation-schema.php';
			if ( empty( IARF_Content_Translation_Schema::status()['enabled'] ) ) return false;
			return null !== self::event_source_row( $parsed['key'] );
		}
		try {
			// The same anonymous-public read suggestion_item() gates on.
			$snapshot = self::activity_source()->snapshot( (int) $parsed['key'], IARF_Translation_Language_Policy::source_language(), 0, false );
		} catch ( Throwable $error ) {
			return false;
		}
		unset( $user_id );
		return ! is_wp_error( $snapshot );
	}

	/** A source URL with the language prefix the site serves, or null. */
	private static function prefixed_url( ?string $url, string $language ): ?string {
		if ( ! is_string( $url ) || '' === $url || ! function_exists( 'home_url' ) ) return null;
		$home = (string) home_url( '/' );
		if ( '' === $home ) return null;
		$base = rtrim( $home, '/' );
		if ( ! str_starts_with( $url, $base . '/' ) ) return null;
		return $base . '/' . $language . '/' . ltrim( substr( $url, strlen( $base ) ), '/' );
	}

	/** The public addresses of an item. */
	private static function urls( array $parsed, array $source, string $language ): array {
		$urls = [ 'source' => null, 'translation' => null ];
		if ( 'activity' === $parsed['kind'] ) {
			$url = function_exists( 'bp_activity_get_permalink' ) ? bp_activity_get_permalink( (int) $parsed['key'] ) : '';
			if ( is_string( $url ) && 1 === preg_match( '~^https?://[^\x00-\x20\x7f]+$~D', $url ) ) {
				$urls['source'] = $url;
				$urls['translation'] = self::prefixed_url( $url, $language );
			}
			return $urls;
		}
		$row = $source['row'];
		if ( ! is_array( $row ) ) return $urls;
		if ( class_exists( 'IARF_Cal_Helpers' ) ) {
			$url = (string) IARF_Cal_Helpers::get_event_url( (object) $row );
			if ( 1 === preg_match( '~^https?://[^\x00-\x20\x7f]+$~D', $url ) ) $urls['source'] = $url;
		}
		if ( function_exists( 'iarf_cal_event_equivalents_for_rows' ) ) {
			try {
				$equivalents = iarf_cal_event_equivalents_for_rows( [ $row ] );
				$urls['translation'] = is_string( $equivalents[ (int) $row['id'] ][ $language ] ?? null ) ? (string) $equivalents[ (int) $row['id'] ][ $language ] : null;
			} catch ( Throwable $error ) {
				$urls['translation'] = null;
			}
		}
		return $urls;
	}

	/** The next item in the same kind and filter, by English title. */
	private static function next_item( string $language, array $access, string $filter, string $kind, string $title, int $current_id, string $current_ref ): ?array {
		$db = self::db();
		$current_kind = (string) IARF_Translation_Review_V1::ref_kind( $current_ref );
		if ( 'activity' === $current_kind && in_array( 'activity', self::queue_kinds( $access ), true ) ) {
			// Order and compare the same raw source column; only the answer's title is plain.
			$sql = 'SELECT item_id, item_kind, item_key, sort_title, source_title_raw, item_type, root_content_raw FROM ( SELECT ' . self::activity_columns() . ' ' . self::activity_from() . ' AND ' . self::where_sql( self::activity_conditions( $access, [ 'filter' => $filter ] ) ) . ' ) q '
				. 'WHERE ' . $db->prepare( '( sort_title > %s OR ( sort_title = %s AND item_id > %d ) ) ORDER BY sort_title ASC, item_id ASC LIMIT 1', $title, $title, $current_id );
			$row = $db->get_row( $db->prepare( $sql, $language ), ARRAY_A );
			return is_array( $row ) ? [ 'ref' => self::ref_of( 'activity', (string) $row['item_key'] ), 'title' => self::source_title( 'activity', $row ) ] : null;
		}
		unset( $kind );
		$rows = self::event_candidates( $language, $access, [ 'filter' => $filter, 'kind' => 'event' ] );
		foreach ( $rows as $index => $row ) {
			if ( self::ref_of( 'event', (string) $row['item_key'] ) !== $current_ref ) continue;
			$next = $rows[ $index + 1 ] ?? null;
			return null === $next ? null : [ 'ref' => self::ref_of( 'event', (string) $next['item_key'] ), 'title' => (string) ( $next['live_title'] ?? $next['sort_title'] ) ];
		}
		return null;
	}

	/** `GET translation-review/items/{ref}` (README section 7.3). */
	public static function route_item( $request ) {
		$reader = self::reader_of( self::param( $request, 'language' ) );
		if ( is_wp_error( $reader ) ) return $reader;
		list( $language, $_access ) = $reader;
		$opts = [ 'with_next' => true ];
		$invalid = [];
		$filter = self::param( $request, 'filter' );
		if ( null !== $filter ) {
			if ( is_string( $filter ) && in_array( $filter, IARF_Translation_Review_V1::FILTERS, true ) ) $opts['filter'] = $filter;
			else $invalid[] = 'filter';
		}
		$kind = self::param( $request, 'kind' );
		if ( null !== $kind ) {
			if ( is_string( $kind ) && isset( self::KINDS[ $kind ] ) ) $opts['kind'] = $kind;
			else $invalid[] = 'kind';
		}
		$choice = self::param( $request, 'passages' );
		if ( null !== $choice ) {
			if ( is_string( $choice ) && in_array( $choice, [ 'all', 'changed', 'doubted' ], true ) ) $opts['passages'] = $choice;
			else $invalid[] = 'passages';
		}
		foreach ( [ 'from' => [ 0, PHP_INT_MAX ], 'limit' => [ 1, 200 ] ] as $name => $range ) {
			$value = self::param( $request, $name );
			if ( null === $value ) continue;
			if ( ( is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,9}$/D', $value ) ) ) && (int) $value >= $range[0] && (int) $value <= $range[1] ) $opts[ $name ] = (int) $value;
			else $invalid[] = $name;
		}
		if ( [] !== $invalid ) return self::invalid( $invalid );
		$item = self::build_item( (string) self::param( $request, 'ref' ), $language, $opts );
		return is_wp_error( $item ) ? $item : rest_ensure_response( $item );
	}

	// ------------------------------------------------------------------
	// Writes
	// ------------------------------------------------------------------

	/** The keys each intent's body may carry (README section 7.4). */
	private const BODY_KEYS = [
		'save' => [ 'revision', 'passages', 'note', 'replace_person_version', 'worker' ],
		'mark_reviewed' => [ 'revision', 'note' ],
		'submit' => [ 'revision', 'passages', 'note' ],
		'publish' => [ 'revision', 'passages', 'note', 'as', 'check', 'replace_person_version', 'worker' ],
		'check' => [ 'version', 'doubts', 'note', 'worker' ],
		'accept' => [ 'revision', 'passages', 'note' ],
		'return' => [ 'revision', 'note' ],
		'withdraw' => [ 'revision', 'note', 'replace_person_version' ],
		'discard' => [ 'revision', 'note' ],
		'take_back' => [ 'revision', 'note' ],
	];

	/** The result each intent answers with. */
	private const RESULTS = [
		'save' => 'saved',
		'mark_reviewed' => 'confirmed',
		'submit' => 'handed_in',
		'publish' => 'published',
		'check' => 'checked',
		'accept' => 'accepted',
		'return' => 'returned',
		'withdraw' => 'withdrawn',
		'discard' => 'discarded',
		'restore' => 'restored',
		'take_back' => 'saved',
	];

	/** Whether a value is a list of 0 to 200 unique passage keys. */
	private static function valid_doubts( $doubts ): bool {
		if ( ! is_array( $doubts ) || ! array_is_list( $doubts ) || count( $doubts ) > 200 || count( array_unique( $doubts, SORT_REGULAR ) ) !== count( $doubts ) ) return false;
		foreach ( $doubts as $key ) if ( ! is_string( $key ) || 1 !== preg_match( '/^[A-Za-z0-9_.:-]{1,191}$/D', $key ) ) return false;
		return true;
	}

	/**
	 * Read and check a body against README section 7.4.
	 *
	 * @param mixed $body Decoded JSON.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function parse_body( $body ) {
		if ( ! is_array( $body ) || ( [] !== $body && array_is_list( $body ) ) ) return self::invalid( [ 'body' ] );
		$intent = $body['intent'] ?? null;
		if ( ! is_string( $intent ) || ! isset( self::BODY_KEYS[ $intent ] ) ) return self::invalid( [ 'intent' ] );
		$allowed = array_merge( [ 'language', 'intent', 'source_hash' ], self::BODY_KEYS[ $intent ] );
		$bad = [];
		foreach ( array_keys( $body ) as $key ) if ( ! in_array( (string) $key, $allowed, true ) ) $bad[] = (string) $key;
		$required = [ 'language', 'source_hash', 'check' === $intent ? 'version' : 'revision' ];
		if ( 'publish' === $intent ) $required[] = 'as';
		if ( 'save' === $intent ) $required[] = 'passages';
		if ( 'check' === $intent ) $required[] = 'doubts';
		if ( 'return' === $intent ) $required[] = 'note';
		foreach ( $required as $key ) if ( ! array_key_exists( $key, $body ) ) $bad[] = $key;
		$text = static fn( $value, int $max ): bool => is_string( $value ) && 1 === preg_match( '//u', $value ) && ( function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value ) ) <= $max;
		if ( isset( $body['language'] ) && ! is_string( $body['language'] ) ) $bad[] = 'language';
		if ( isset( $body['source_hash'] ) && ( ! is_string( $body['source_hash'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $body['source_hash'] ) ) ) $bad[] = 'source_hash';
		if ( array_key_exists( 'revision', $body ) && ( ! is_int( $body['revision'] ) || $body['revision'] < 0 ) ) $bad[] = 'revision';
		if ( array_key_exists( 'version', $body ) && ( ! is_int( $body['version'] ) || $body['version'] < 1 ) ) $bad[] = 'version';
		if ( array_key_exists( 'note', $body ) && ( ! $text( $body['note'], 2000 ) || ( 'return' === $intent && '' === trim( $body['note'] ) ) ) ) $bad[] = 'note';
		if ( array_key_exists( 'as', $body ) && ! in_array( $body['as'], [ 'person', 'model' ], true ) ) $bad[] = 'as';
		if ( array_key_exists( 'replace_person_version', $body ) && ! is_bool( $body['replace_person_version'] ) ) $bad[] = 'replace_person_version';
		if ( array_key_exists( 'worker', $body ) && ( ! is_string( $body['worker'] ) || 1 !== preg_match( '~' . self::WORKER_PATTERN . '~D', $body['worker'] ) ) ) $bad[] = 'worker';
		if ( array_key_exists( 'check', $body ) ) {
			if ( 'publish' !== $intent || 'model' !== ( $body['as'] ?? '' ) ) $bad[] = 'check';
			elseif ( ! is_array( $body['check'] ) || [] !== array_diff( array_keys( $body['check'] ), [ 'note', 'doubts' ] ) || ( isset( $body['check']['note'] ) && ! $text( $body['check']['note'], 2000 ) ) || ( isset( $body['check']['doubts'] ) && ! self::valid_doubts( $body['check']['doubts'] ) ) ) $bad[] = 'check';
		}
		if ( array_key_exists( 'doubts', $body ) && ! self::valid_doubts( $body['doubts'] ) ) $bad[] = 'doubts';
		if ( array_key_exists( 'passages', $body ) ) {
			$passages = $body['passages'];
			$min = 'save' === $intent ? 1 : 0;
			$valid = is_array( $passages ) && array_is_list( $passages ) && count( $passages ) >= $min && count( $passages ) <= 500;
			$seen = [];
			if ( $valid ) {
				foreach ( $passages as $passage ) {
					if ( ! is_array( $passage ) || [] !== array_diff( array_keys( $passage ), [ 'key', 'fingerprint', 'text' ] ) || 3 !== count( $passage )
						|| ! is_string( $passage['key'] ?? null ) || 1 !== preg_match( '/^[A-Za-z0-9_.:-]{1,191}$/D', $passage['key'] )
						|| ! is_string( $passage['fingerprint'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{16,64}$/D', $passage['fingerprint'] )
						|| ! is_string( $passage['text'] ?? null ) || ( function_exists( 'mb_strlen' ) ? mb_strlen( $passage['text'] ) : strlen( $passage['text'] ) ) > 65536 || isset( $seen[ $passage['key'] ] ) ) {
						$valid = false;
						break;
					}
					$seen[ $passage['key'] ] = true;
				}
			}
			if ( ! $valid ) $bad[] = 'passages';
		}
		return [] === $bad ? $body : self::invalid( array_values( array_unique( $bad ) ) );
	}

	/** The authorisation of one intent: the person rule, the grant or staff capability, nothing about state. */
	private static function gate( string $intent, string $as, array $parsed, string $language, bool $person, ?array $working ) {
		$ref = self::ref_of( $parsed['kind'], $parsed['key'] );
		$item = [ 'language' => $language, 'owner' => self::OWNER, 'kind' => $parsed['kind'], 'ref' => $ref, 'within' => [] ];
		$staff = self::is_staff();
		$authorised = static fn( string $action ): bool => $staff || true === iarf_translation_review_can_v1( (int) get_current_user_id(), $action, $item );
		$personal = [ 'mark_reviewed' => 'confirm', 'submit' => 'submit', 'accept' => 'accept', 'return' => 'accept' ];
		if ( isset( $personal[ $intent ] ) || ( 'publish' === $intent && 'person' === $as ) ) {
			$action = $personal[ $intent ] ?? 'publish';
			if ( $person ) return $authorised( $action ) ? true : 'review_forbidden';
			return $staff ? true : 'review_requires_person';
		}
		if ( 'save' === $intent ) {
			if ( $person ) return $authorised( 'save' ) ? true : 'review_forbidden';
			return $staff ? true : 'review_requires_person';
		}
		if ( 'discard' === $intent ) {
			$model = null !== $working && 'model' === ( $working['written_as'] ?? '' );
			$own = null !== $working && (int) ( $working['written_by'] ?? 0 ) === (int) get_current_user_id();
			if ( $person ) return $authorised( 'save' ) && ( $model || $own ) ? true : 'review_forbidden';
			return $staff && $model ? true : ( $staff ? 'review_forbidden' : 'review_requires_person' );
		}
		$action = 'withdraw' === $intent ? 'withdraw' : 'publish';
		if ( $staff ) return true;
		return $person ? 'review_forbidden' : 'review_requires_person';
	}

	/** Who may take a queued publication back: staff any way, or a person who may publish (contract section 7.4). */
	private static function take_back_gate( array $parsed, string $language, bool $person ) {
		$staff = self::is_staff();
		if ( ! $person ) return $staff ? true : 'review_requires_person';
		$item = [ 'language' => $language, 'owner' => self::OWNER, 'kind' => $parsed['kind'], 'ref' => self::ref_of( $parsed['kind'], $parsed['key'] ), 'within' => [] ];
		return $staff || true === iarf_translation_review_can_v1( (int) get_current_user_id(), 'publish', $item ) ? true : 'review_forbidden';
	}

	/** A refusal with the item as it now is and the passages the caller sent. */
	private static function refuse_with( string $code, string $message, array $context, array $passages = [], array $more = [] ): WP_Error {
		$data = $more;
		if ( [] !== $passages ) $data['passages'] = array_values( $passages );
		if ( isset( $context['ref'] ) ) {
			$item = self::build_item( (string) $context['ref'], (string) $context['language'], [ 'passages' => 'none' ] );
			if ( is_array( $item ) ) $data['item'] = $item;
		}
		return self::fail( $code, $message, $data );
	}

	/** The sent passages echoed where their fingerprints place them now, each in its own format. */
	private static function echo_sent( string $kind, array $english, array $sent ): array {
		$by_fp = [];
		foreach ( $english as $key => $text ) {
			$format = IARF_Translation_Record::passages( self::store_kind( $kind ) )[ $key ]['format'] ?? 'html';
			$by_fp[ IARF_Translation_Record::fingerprint( $format, (string) $text ) ][] = (string) $key;
		}
		$out = [];
		foreach ( $sent as $passage ) {
			$match = $by_fp[ (string) $passage['fingerprint'] ] ?? [];
			$where = 1 === count( $match ) ? $match[0] : null;
			$out[] = [ 'key' => (string) $passage['key'], 'reason' => null === $where ? 'source_changed' : 'moved', 'text' => (string) $passage['text'], 'placed' => $where ];
		}
		return $out;
	}

	/** Turn a service refusal into the contract's (README section 9). */
	private static function map_error( WP_Error $error, array $context ) {
		$code = (string) $error->get_error_code();
		$data = (array) ( $error->get_error_data() ?? [] );
		$sent = (array) ( $context['sent'] ?? [] );
		$sent_text = [];
		foreach ( $sent as $passage ) $sent_text[ (string) $passage['key'] ] = (string) $passage['text'];
		if ( str_starts_with( $code, 'review_' ) ) {
			$passages = (array) ( $data['passages'] ?? [] );
			if ( in_array( $code, [ 'review_conflict', 'review_source_changed' ], true ) && isset( $context['english'] ) ) $passages = array_merge( $passages, self::echo_sent( (string) ( $context['kind'] ?? '' ), (array) $context['english'], $sent ) );
			return self::refuse_with( $code, $error->get_error_message(), $context, $passages, array_diff_key( $data, [ 'status' => 1, 'passages' => 1 ] ) );
		}
		switch ( $code ) {
			case 'translation_person_version_present':
				$passages = [];
				foreach ( (array) ( $data['passages'] ?? [] ) as $key ) {
					$key = is_array( $key ) ? (string) ( $key['key'] ?? '' ) : (string) $key;
					$passages[] = [ 'key' => $key, 'reason' => 'person_passage', 'text' => $sent_text[ $key ] ?? null, 'placed' => $key ];
				}
				return self::refuse_with( 'review_person_version_present', __( 'A person wrote or confirmed this text, and this would replace it.', 'iarf-network' ), $context, $passages );
			case 'translation_source_conflict':
			case 'translation_source_stale':
				return self::refuse_with( 'review_source_changed', __( 'The English changed since you opened this.', 'iarf-network' ), $context, isset( $context['english'] ) ? self::echo_sent( (string) ( $context['kind'] ?? '' ), (array) $context['english'], $sent ) : [] );
			case 'translation_working_conflict':
			case 'translation_active_conflict':
			case 'translation_published_conflict':
				return self::refuse_with( 'review_conflict', __( 'This was changed by someone else since you opened it.', 'iarf-network' ), $context, isset( $context['english'] ) ? self::echo_sent( (string) ( $context['kind'] ?? '' ), (array) $context['english'], $sent ) : [] );
		}
		error_log( 'iarf-network: network translation review: an unexpected refusal: ' . $code ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logged, then answered as unavailable.
		return self::fail( 'review_unavailable', __( 'Reviewing translations is not available here right now.', 'iarf-network' ) );
	}

	/** Tell listeners an item changed (README section 10). */
	private static function announce( array $item, string $result, string $note, string $as, string $via ): void {
		$payload = [ 'language' => (string) $item['language'], 'owner' => self::OWNER, 'kind' => (string) $item['kind'], 'ref' => (string) $item['ref'], 'within' => [], 'title' => is_string( $item['title'] ) ? $item['title'] : null ];
		$written_by = 'person' === $as && is_array( $item['written_by'] ?? null ) ? (int) $item['written_by']['id'] : 0;
		try {
			do_action( 'iarf_translation_review_item_changed', $payload, $result, (int) get_current_user_id(), [ 'note' => $note, 'written_by' => $written_by, 'as' => $as, 'via' => 'person' === $via ? 'person' : 'agent' ] );
		} catch ( Throwable $error ) {
			error_log( 'iarf-network: network translation review: a listener threw: ' . $error->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logged and carried on, as the contract says.
		}
	}

	/** `POST translation-review/items/{ref}` (README section 7.4). */
	public static function route_intent( $request ) {
		if ( strlen( (string) $request->get_body() ) > 1048576 ) return self::invalid( [ 'passages' ] );
		$body = self::parse_body( $request->get_json_params() );
		if ( is_wp_error( $body ) ) return $body;
		$reader = self::reader_of( $body['language'] );
		if ( is_wp_error( $reader ) ) return $reader;
		list( $language, $access ) = $reader;
		$parsed = self::parse_ref( (string) self::param( $request, 'ref' ) );
		if ( null === $parsed || ! self::covered( $access, self::ref_of( $parsed['kind'], $parsed['key'] ), $parsed['kind'] ) ) return self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		return self::apply_intent( $parsed, $language, $body );
	}

	/** Apply one parsed intent to one item. */
	private static function apply_intent( array $parsed, string $language, array $body ) {
		$intent = (string) $body['intent'];
		$as = 'publish' === $intent ? (string) $body['as'] : ( in_array( $intent, [ 'check', 'withdraw' ], true ) ? 'model' : 'person' );
		$person = IARF_Translation_Record::is_person();
		$staff = self::is_staff();
		$sent = array_values( (array) ( $body['passages'] ?? [] ) );
		$ref = self::ref_of( $parsed['kind'], $parsed['key'] );
		$context = [ 'ref' => $ref, 'kind' => $parsed['kind'], 'language' => $language, 'sent' => $sent ];
		if ( in_array( $parsed['kind'], self::LINK_KINDS, true ) ) {
			return self::refuse_with( 'review_feature_unavailable', __( 'Courses and sessions are reviewed in the course workspace, not through these routes.', 'iarf-network' ), $context );
		}
		if ( 'event' === $parsed['kind'] && ! self::events_enabled() ) {
			return self::refuse_with( 'review_feature_unavailable', __( 'Event translations are not switched on.', 'iarf-network' ), $context );
		}
		if ( 'subtitle' === $parsed['kind'] ) {
			if ( ! class_exists( 'IARF_Pandrator_Subtitle_Service', false ) ) require_once __DIR__ . '/class-pandrator-subtitle-service.php';
			return IARF_Pandrator_Subtitle_Service::intent( $parsed, $language, $body );
		}
		$source = self::resolve_source( $parsed );
		if ( null === $source ) return self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		try {
			$head = self::head_row( $parsed['kind'], $parsed['key'], $language );
		} catch ( Throwable $error ) {
			return self::fail( 'review_unavailable', __( 'Reviewing translations is not available here yet.', 'iarf-network' ) );
		}
		$working = is_array( $head['working'] ?? null ) ? $head['working'] : null;
		if ( 'take_back' === $intent ) {
			// This owner never queues, so an authorised caller is answered
			// not waiting (contract section 7.4); authorisation comes first.
			$take_denied = self::take_back_gate( $parsed, $language, $person );
			if ( true !== $take_denied ) return 'review_requires_person' === $take_denied
				? self::fail( 'review_requires_person', __( 'Do this from your signed-in browser, not through another credential.', 'iarf-network' ) )
				: self::refuse_with( 'review_forbidden', __( 'You may not do this.', 'iarf-network' ), $context );
			return self::refuse_with( 'review_not_waiting', __( 'This item is not waiting to be applied.', 'iarf-network' ), $context );
		}
		$denied = self::gate( $intent, $as, $parsed, $language, $person, $working );
		if ( true !== $denied ) return 'review_requires_person' === $denied
			? self::fail( 'review_requires_person', __( 'Do this from your signed-in browser, not through another credential.', 'iarf-network' ) )
			: self::refuse_with( 'review_forbidden', __( 'You may not do this.', 'iarf-network' ), $context );
		$english = self::english_passages( $parsed['kind'], $source );
		$context['english'] = $english;
		if ( ! hash_equals( (string) $source['source_hash'], (string) $body['source_hash'] ) ) return self::refuse_with( 'review_source_changed', __( 'The English changed since you opened this.', 'iarf-network' ), $context, self::echo_sent( $parsed['kind'], $english, $sent ) );
		$args = [
			'source_hash' => (string) $body['source_hash'],
			'revision' => (int) ( $body['revision'] ?? 0 ),
			'version' => (int) ( $body['version'] ?? 0 ),
			'passages' => $sent,
			'as' => $as,
			'note' => (string) ( $body['note'] ?? '' ),
			'worker' => $body['worker'] ?? null,
			'check' => is_array( $body['check'] ?? null ) ? $body['check'] : null,
			'doubts' => array_values( (array) ( $body['doubts'] ?? [] ) ),
			'replace_person_version' => true === ( $body['replace_person_version'] ?? false ),
			'may_accept' => $staff || ( true === iarf_translation_review_can_v1( (int) get_current_user_id(), 'accept', [ 'language' => $language, 'owner' => self::OWNER, 'kind' => $parsed['kind'], 'ref' => $ref, 'within' => [] ] ) ),
		];
		$service = 'activity' === $parsed['kind'] ? self::activity_service() : self::event_service();
		$result = $service->review_write( $intent, 'activity' === $parsed['kind'] ? (int) $parsed['key'] : $parsed['key'], $language, $args, (int) get_current_user_id() );
		if ( is_wp_error( $result ) ) return self::map_error( $result, $context );
		$item = self::build_item( $ref, $language, [ 'passages' => 'none' ] );
		if ( is_wp_error( $item ) ) return self::map_error( $item, $context );
		$note = (string) ( $body['note'] ?? '' );
		self::announce( $item, self::RESULTS[ $intent ], $note, $as, $person ? 'person' : 'agent' );
		return rest_ensure_response( [ 'contract' => self::VERSION, 'result' => self::RESULTS[ $intent ], 'item' => $item ] );
	}

	// ------------------------------------------------------------------
	// History
	// ------------------------------------------------------------------

	/** The item a history request names, when the caller may read it. */
	private static function history_item( $request, $language ) {
		$reader = self::reader_of( $language );
		if ( is_wp_error( $reader ) ) return $reader;
		list( $tag, $access ) = $reader;
		$parsed = self::parse_ref( (string) self::param( $request, 'ref' ) );
		if ( null === $parsed || ! self::covered( $access, self::ref_of( $parsed['kind'], $parsed['key'] ), $parsed['kind'] ) ) return self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		if ( in_array( $parsed['kind'], self::LINK_KINDS, true ) ) return self::fail( 'review_feature_unavailable', __( 'Courses and sessions are reviewed in the course workspace, not through these routes.', 'iarf-network' ) );
		if ( 'subtitle' === $parsed['kind'] ) {
			$found = self::subtitle_bound_item( self::ref_of( $parsed['kind'], $parsed['key'] ), $tag, (int) get_current_user_id() );
			if ( is_wp_error( $found ) ) return $found;
			list( $bound, $snapshot ) = $found;
			return [ $tag, $parsed, [ 'source_hash' => (string) ( $snapshot['source_hash'] ?? '' ), 'item' => $snapshot, 'bound' => $bound ] ];
		}
		$source = self::resolve_source( $parsed );
		if ( null === $source ) return self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		return [ $tag, $parsed, $source ];
	}

	/** A version row in the contract's shape, without its passages. */
	private static function version_shape( array $row, array $users ): array {
		return [
			'id' => (int) $row['id'],
			'published_at' => self::required_time( $row['published_at'] ?? null ),
			'mode' => 'model' === (string) ( $row['mode'] ?? '' ) ? 'model' : 'review',
			'written_by' => self::person( $row['written_by'] ?? null, $users ),
			'accepted_by' => self::person( $row['accepted_by'] ?? null, $users ),
			'accepted_via' => null !== ( $row['accepted_by'] ?? null ) ? ( 'agent' === (string) ( $row['accepted_via'] ?? '' ) ? 'agent' : 'person' ) : null,
			'published_by' => self::person( $row['published_by'] ?? null, $users ),
			'machine_checked' => self::machine_check( $row['machine_check'] ?? null, $users ),
			'source_hash' => (string) $row['source_hash'],
			'current' => null === ( $row['replaced_at'] ?? null ),
		];
	}

	/** The people a set of version rows mention, read once. */
	private static function version_users( array $rows ): array {
		$ids = [];
		foreach ( $rows as $row ) {
			$ids[] = $row['written_by'] ?? null;
			$ids[] = $row['accepted_by'] ?? null;
			$ids[] = $row['published_by'] ?? null;
			$check = is_string( $row['machine_check'] ?? null ) ? json_decode( $row['machine_check'], true ) : null;
			if ( is_array( $check ) ) $ids[] = is_array( $check['by'] ?? null ) ? ( $check['by']['id'] ?? null ) : ( $check['by'] ?? null );
		}
		return self::user_names( $ids );
	}

	/** An item's versions, newest first, at most 50. */
	private static function versions_of( string $kind, string $key, string $language ): array {
		$db = self::db();
		$sql = $db->prepare( 'SELECT id,mode,written_by,accepted_by,accepted_via,published_by,published_at,replaced_at,machine_check,source_hash FROM %i WHERE source_kind=%s AND source_key=%s AND target_language=%s ORDER BY id DESC LIMIT 50', [ self::table( 'versions' ), self::store_kind( $kind ), $key, $language ] );
		$rows = $db->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}

	/** A subtitle version row in the contract's shape, without its passages. */
	private static function subtitle_version_shape( array $row, array $users ): array {
		$reviewed_by = $row['accepted_by'] ?? null;
		if ( null === $reviewed_by && 'review' === (string) ( $row['mode'] ?? '' ) ) $reviewed_by = $row['written_by'] ?? null;
		return [
			'id' => (int) $row['id'],
			'published_at' => self::required_time( $row['published_at'] ?? null ),
			'mode' => 'model' === (string) ( $row['mode'] ?? '' ) ? 'model' : 'review',
			'written_by' => self::person( $row['written_by'] ?? null, $users ),
			'accepted_by' => self::person( $row['accepted_by'] ?? null, $users ),
			'accepted_via' => null !== ( $row['accepted_by'] ?? null ) ? ( 'agent' === (string) ( $row['accepted_via'] ?? '' ) ? 'agent' : 'person' ) : null,
			'published_by' => self::person( $row['published_by'] ?? null, $users ),
			'machine_checked' => self::machine_check( $row['machine_check_json'] ?? null, $users ),
			'source_hash' => (string) ( $row['source_hash'] ?? '' ),
			'current' => null === ( $row['replaced_at'] ?? null ),
		];
	}

	/** The people a set of subtitle version rows mention, read once. */
	private static function subtitle_version_users( array $rows ): array {
		$ids = [];
		foreach ( $rows as $row ) {
			$ids[] = $row['written_by'] ?? null;
			$ids[] = $row['accepted_by'] ?? null;
			$ids[] = $row['published_by'] ?? null;
			$check = is_string( $row['machine_check_json'] ?? null ) ? json_decode( (string) $row['machine_check_json'], true ) : null;
			if ( is_array( $check ) ) $ids[] = is_array( $check['by'] ?? null ) ? ( $check['by']['id'] ?? null ) : ( $check['by'] ?? null );
		}
		return self::user_names( $ids );
	}

	/** `GET translation-review/items/{ref}/history` (README section 7.5). */
	public static function route_history( $request ) {
		$item = self::history_item( $request, self::param( $request, 'language' ) );
		if ( is_wp_error( $item ) ) return $item;
		list( $language, $parsed, $source ) = $item;
		if ( 'subtitle' === $parsed['kind'] ) {
			$rows = IARF_Pandrator_Subtitle_Store::versions_of( (int) $source['item']['id'] );
			$users = self::subtitle_version_users( $rows );
			return rest_ensure_response( [ 'contract' => self::VERSION, 'versions' => array_map( static fn( $row ) => self::subtitle_version_shape( $row, $users ), $rows ) ] );
		}
		$rows = self::versions_of( $parsed['kind'], $parsed['key'], $language );
		$users = self::version_users( $rows );
		return rest_ensure_response( [ 'contract' => self::VERSION, 'versions' => array_map( static fn( $row ) => self::version_shape( $row, $users ), $rows ) ] );
	}

	/** `GET translation-review/items/{ref}/history/{id}` (README section 7.5). */
	public static function route_version( $request ) {
		$item = self::history_item( $request, self::param( $request, 'language' ) );
		if ( is_wp_error( $item ) ) return $item;
		list( $language, $parsed, $source ) = $item;
		if ( 'subtitle' === $parsed['kind'] ) {
			$row = IARF_Pandrator_Subtitle_Store::version_by_id( (int) $source['item']['id'], (int) self::param( $request, 'version' ) );
			if ( null === $row ) return self::fail( 'review_not_found', __( 'There is no such version.', 'iarf-network' ) );
			$users = self::subtitle_version_users( [ $row ] );
			$passages = [];
			$ordinal = 0;
			foreach ( IARF_Pandrator_Subtitle_Store::decode_map( $row['passages_json'] ?? null, [] ) as $key => $text ) {
				$passages[] = [ 'key' => (string) $key, 'label' => sprintf( __( 'Passage %d', 'iarf-network' ), $ordinal + 1 ), 'format' => 'text', 'text' => (string) $text ];
				++$ordinal;
			}
			return rest_ensure_response( [ 'contract' => self::VERSION, 'version' => array_merge( self::subtitle_version_shape( $row, $users ), [ 'passages' => $passages ] ) ] );
		}
		$row = IARF_Translation_Record::version( self::db(), self::store_kind( $parsed['kind'] ), $parsed['key'], $language, (int) self::param( $request, 'version' ) );
		if ( null === $row ) return self::fail( 'review_not_found', __( 'There is no such version.', 'iarf-network' ) );
		$users = self::version_users( [ $row ] );
		$passages = [];
		foreach ( IARF_Translation_Record::passages( self::store_kind( $parsed['kind'] ) ) as $key => $passage ) {
			$text = (string) ( IARF_Translation_Record::texts( self::store_kind( $parsed['kind'] ), $row )[ $key ] ?? '' );
			// An untitled post's versions carry no title passage to show.
			if ( 'activity' === $parsed['kind'] && 'title' === $key && '' === $text ) continue;
			$passages[] = [ 'key' => $key, 'label' => self::passage_label( $parsed['kind'], $key, [] ), 'format' => $passage['format'], 'text' => $text ];
		}
		return rest_ensure_response( [ 'contract' => self::VERSION, 'version' => array_merge( self::version_shape( $row, $users ), [ 'passages' => $passages ] ) ] );
	}

	/** Restore one subtitle version into the working text (README section 7.5). */
	private static function subtitle_restore( $request, string $language, array $parsed, array $source, int $revision ) {
		$context = [ 'ref' => self::ref_of( $parsed['kind'], $parsed['key'] ), 'kind' => 'subtitle', 'language' => $language, 'sent' => [] ];
		$person = IARF_Translation_Record::is_person();
		$staff = self::is_staff();
		if ( ! $person && ! $staff ) return self::fail( 'review_requires_person', __( 'Do this from your signed-in browser, not through another credential.', 'iarf-network' ) );
		$snapshot = $source['item'];
		$bound = $source['bound'];
		$descriptor = self::subtitle_descriptor( $snapshot );
		$allowed = $staff || true === iarf_translation_review_can_v1( (int) get_current_user_id(), 'publish', $descriptor );
		if ( ! $allowed && class_exists( 'IARF_LMS_Translation_Access' ) ) {
			$access = IARF_LMS_Translation_Access::access( (int) get_current_user_id(), (int) $bound['course_id'], (string) $bound['language_code'] );
			$allowed = IARF_LMS_Translation_Access::covers_entity( $access['approve'], (string) $bound['entity_type'], (int) $bound['entity_id'], (int) $bound['course_id'] );
		}
		if ( ! $allowed ) return self::refuse_with( 'review_forbidden', __( 'You may not do this.', 'iarf-network' ), $context );
		if ( null !== IARF_Pandrator_Subtitle_Store::outbox_waiting_for_item( (int) $snapshot['id'] ) ) {
			return self::refuse_with( 'review_waiting', __( 'This item is waiting to be applied.', 'iarf-network' ), $context );
		}
		if ( $revision !== (int) $snapshot['revision'] ) {
			return self::refuse_with( 'review_conflict', __( 'This was changed by someone else since you opened it.', 'iarf-network' ), $context );
		}
		$version = IARF_Pandrator_Subtitle_Store::version_by_id( (int) $snapshot['id'], (int) self::param( $request, 'version' ) );
		if ( null === $version ) return self::fail( 'review_not_found', __( 'There is no such version.', 'iarf-network' ) );
		$version_texts = IARF_Pandrator_Subtitle_Store::decode_map( $version['passages_json'] ?? null, [] );
		$version_fps = IARF_Pandrator_Subtitle_Store::decode_map( $version['english_hashes_json'] ?? null, [] );
		if ( [] === $version_texts ) {
			// This version's passages were never read: read them pinned to its artifact (fix 10).
			$artifact = (string) ( $version['head_artifact_id'] ?? '' );
			if ( '' === $artifact ) return self::refuse_with( 'review_unavailable', __( 'That version cannot be read.', 'iarf-network' ), $context );
			$client = self::pandrator_client();
			if ( null === $client ) return self::refuse_with( 'review_unavailable', __( 'That version cannot be read.', 'iarf-network' ), $context );
			$fetched = self::subtitle_fetch_doc( $client, (string) $bound['branch_id'], $artifact );
			if ( is_wp_error( $fetched ) ) return $fetched;
			$doc = $fetched;
			foreach ( (array) $doc['passages'] as $passage ) {
				if ( is_array( $passage ) && '' !== (string) ( $passage['id'] ?? '' ) ) $version_texts[ (string) $passage['id'] ] = (string) ( $passage['text'] ?? '' );
			}
			$version_fps = IARF_Pandrator_Subtitle_Store::english_fingerprints( (array) $doc['passages'] );
		} else {
			$doc = self::subtitle_doc_for( $bound, $snapshot );
			if ( null === $doc ) return self::fail( 'review_unavailable', __( 'These subtitles can\'t be opened just now. Please try again later.', 'iarf-network' ) );
		}
		$current_fps = IARF_Pandrator_Subtitle_Store::english_fingerprints( (array) $doc['passages'] );
		$by_fp = [];
		foreach ( $current_fps as $key => $fp ) $by_fp[ $fp ][] = $key;
		$live_texts = [];
		foreach ( (array) $doc['passages'] as $passage ) if ( is_array( $passage ) ) $live_texts[ (string) ( $passage['id'] ?? '' ) ] = (string) ( $passage['text'] ?? '' );
		$texts = [];
		$baselines = [];
		$hashes = [];
		foreach ( $version_texts as $key => $text ) {
			$key = (string) $key;
			$to = null;
			if ( isset( $current_fps[ $key ] ) && isset( $version_fps[ $key ] ) && hash_equals( (string) $version_fps[ $key ], (string) $current_fps[ $key ] ) ) $to = $key;
			elseif ( isset( $version_fps[ $key ] ) && isset( $by_fp[ (string) $version_fps[ $key ] ] ) && 1 === count( $by_fp[ (string) $version_fps[ $key ] ] ) ) $to = $by_fp[ (string) $version_fps[ $key ] ][0];
			elseif ( ! isset( $version_fps[ $key ] ) && isset( $current_fps[ $key ] ) ) $to = $key;
			if ( null === $to || isset( $texts[ $to ] ) ) continue;
			$texts[ $to ] = (string) $text;
			$hashes[ $to ] = (string) $current_fps[ $to ];
			if ( IARF_Pandrator_Client::trim_text( (string) $text ) !== IARF_Pandrator_Client::trim_text( (string) ( $live_texts[ $to ] ?? '' ) ) ) {
				$baselines[ $to ] = IARF_Pandrator_Client::text_sha256( (string) ( $live_texts[ $to ] ?? '' ) );
			}
		}
		if ( [] === $texts ) {
			return self::refuse_with( 'review_state_invalid', __( 'That version no longer matches the English.', 'iarf-network' ), $context );
		}
		$working = [
			'texts' => $texts,
			'baselines' => $baselines,
			'english_hashes' => $hashes,
			'written_as' => 'person',
			'written_by' => (int) get_current_user_id(),
			'worker' => null,
			'status' => 'draft',
			'handed_in' => null,
			'returned' => null,
		];
		if ( ! IARF_Pandrator_Subtitle_Store::update_item_if_revision( (int) $snapshot['id'], (int) $snapshot['revision'], [
			'working_json' => wp_json_encode( $working ),
		] ) ) {
			return self::refuse_with( 'review_conflict', __( 'This was changed by someone else since you opened it.', 'iarf-network' ), $context );
		}
		$built = self::build_item( $context['ref'], $language, [ 'passages' => 'none' ] );
		if ( is_wp_error( $built ) ) return $built;
		if ( ! class_exists( 'IARF_Pandrator_Subtitle_Service', false ) ) require_once __DIR__ . '/class-pandrator-subtitle-service.php';
		IARF_Pandrator_Subtitle_Service::announce_ctx( $snapshot, 'restored', (int) get_current_user_id(), [ 'note' => '', 'written_by' => (int) get_current_user_id(), 'as' => 'person', 'via' => $person ? 'person' : 'agent' ] );
		return rest_ensure_response( [ 'contract' => self::VERSION, 'result' => 'restored', 'item' => $built ] );
	}

	/** `POST translation-review/items/{ref}/history/{id}/restore` (README section 7.5). */
	public static function route_restore( $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || ( [] !== $body && array_is_list( $body ) ) || [] !== array_diff( array_keys( $body ), [ 'language', 'revision' ] ) || ! is_int( $body['revision'] ?? null ) || $body['revision'] < 0 || ! is_string( $body['language'] ?? null ) ) return self::invalid( [ 'language', 'revision' ] );
		$item = self::history_item( $request, $body['language'] );
		if ( is_wp_error( $item ) ) return $item;
		list( $language, $parsed, $source ) = $item;
		if ( 'subtitle' === $parsed['kind'] ) return self::subtitle_restore( $request, $language, $parsed, $source, (int) $body['revision'] );
		$context = [ 'ref' => self::ref_of( $parsed['kind'], $parsed['key'] ), 'kind' => $parsed['kind'], 'language' => $language, 'sent' => [] ];
		if ( 'event' === $parsed['kind'] && ! self::events_enabled() ) return self::refuse_with( 'review_feature_unavailable', __( 'Event translations are not switched on.', 'iarf-network' ), $context );
		$person = IARF_Translation_Record::is_person();
		if ( ! $person && ! self::is_staff() ) return self::fail( 'review_requires_person', __( 'Do this from your signed-in browser, not through another credential.', 'iarf-network' ) );
		$denied = self::gate( 'publish', 'person', $parsed, $language, $person, null );
		if ( true !== $denied ) return self::refuse_with( 'review_forbidden', __( 'You may not do this.', 'iarf-network' ), $context );
		$version = IARF_Translation_Record::version( self::db(), self::store_kind( $parsed['kind'] ), $parsed['key'], $language, (int) self::param( $request, 'version' ) );
		if ( null === $version ) return self::fail( 'review_not_found', __( 'There is no such version.', 'iarf-network' ) );
		$service = 'activity' === $parsed['kind'] ? self::activity_service() : self::event_service();
		$result = $service->review_write( 'restore', 'activity' === $parsed['kind'] ? (int) $parsed['key'] : $parsed['key'], $language, [ 'source_hash' => (string) $source['source_hash'], 'revision' => (int) $body['revision'], 'version' => (int) $version['id'], 'passages' => [], 'may_accept' => self::is_staff() ], (int) get_current_user_id() );
		if ( is_wp_error( $result ) ) return self::map_error( $result, $context );
		$built = self::build_item( $context['ref'], $language, [ 'passages' => 'none' ] );
		if ( is_wp_error( $built ) ) return self::map_error( $built, $context );
		self::announce( $built, 'restored', '', 'person', $person ? 'person' : 'agent' );
		return rest_ensure_response( [ 'contract' => self::VERSION, 'result' => 'restored', 'item' => $built ] );
	}

	/** `POST translation-review/confirm` (README section 7.7). */
	public static function route_confirm( $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || ( [] !== $body && array_is_list( $body ) ) || [] !== array_diff( array_keys( $body ), [ 'language', 'items' ] ) || ! isset( $body['items'] ) || ! is_array( $body['items'] ) || ! array_is_list( $body['items'] ) || count( $body['items'] ) < 1 || count( $body['items'] ) > 50 ) return self::invalid( [ 'items' ] );
		$seen = [];
		foreach ( $body['items'] as $entry ) {
			if ( ! is_array( $entry ) || 2 !== count( $entry ) || ! is_string( $entry['ref'] ?? null ) || ! IARF_Translation_Review_V1::valid_ref( $entry['ref'] ) || ! is_int( $entry['revision'] ?? null ) || $entry['revision'] < 0 || isset( $seen[ $entry['ref'] ] ) ) return self::invalid( [ 'items' ] );
			$seen[ $entry['ref'] ] = true;
		}
		$reader = self::reader_of( $body['language'] );
		if ( is_wp_error( $reader ) ) return $reader;
		list( $language, $access ) = $reader;
		$person = IARF_Translation_Record::is_person();
		if ( ! $person && ! self::is_staff() ) return self::fail( 'review_requires_person', __( 'Do this from your signed-in browser, not through another credential.', 'iarf-network' ) );
		$results = [];
		foreach ( $body['items'] as $entry ) {
			$outcome = self::confirm_one( (string) $entry['ref'], $language, $access, (int) $entry['revision'], $person );
			$results[] = is_wp_error( $outcome ) ? [ 'ref' => $entry['ref'], 'error' => [ 'code' => (string) $outcome->get_error_code(), 'message' => $outcome->get_error_message() ] ] : [ 'ref' => $entry['ref'], 'result' => 'confirmed' ];
		}
		return rest_ensure_response( [ 'contract' => self::VERSION, 'language' => $language, 'results' => $results ] );
	}

	/** One "Looks right": `mark_reviewed` on the item as it is now. */
	private static function confirm_one( string $ref, string $language, array $access, int $revision, bool $person ) {
		$parsed = self::parse_ref( $ref );
		if ( null === $parsed || ! self::covered( $access, $ref, $parsed['kind'] ) ) return self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		if ( 'subtitle' === $parsed['kind'] ) {
			if ( ! self::subtitle_store_ready() ) return self::fail( 'review_unavailable', __( 'Reviewing translations is not available here yet.', 'iarf-network' ) );
			$found = self::subtitle_bound_item( $ref, $language, (int) get_current_user_id() );
			if ( is_wp_error( $found ) ) return $found;
			list( $bound, $snapshot ) = $found;
			if ( null !== IARF_Pandrator_Subtitle_Store::outbox_waiting_for_item( (int) $snapshot['id'] ) ) {
				return self::fail( 'review_waiting', __( 'This item is waiting to be applied.', 'iarf-network' ) );
			}
			$doc = self::subtitle_doc_for( $bound, $snapshot );
			$source_hash = null !== $doc ? IARF_Pandrator_Subtitle_Store::english_hash( (array) $doc['passages'] ) : (string) ( $snapshot['source_hash'] ?? '' );
			if ( ! class_exists( 'IARF_Pandrator_Subtitle_Service', false ) ) require_once __DIR__ . '/class-pandrator-subtitle-service.php';
			$result = IARF_Pandrator_Subtitle_Service::intent( $parsed, $language, [ 'intent' => 'mark_reviewed', 'source_hash' => $source_hash, 'revision' => $revision ] );
			if ( is_wp_error( $result ) ) return self::fail( (string) $result->get_error_code(), $result->get_error_message() );
			return true;
		}
		if ( in_array( $parsed['kind'], self::LINK_KINDS, true ) ) return self::fail( 'review_feature_unavailable', __( 'Courses and sessions are reviewed in the course workspace, not through these routes.', 'iarf-network' ) );
		if ( 'event' === $parsed['kind'] && ! self::events_enabled() ) return self::fail( 'review_feature_unavailable', __( 'Event translations are not switched on.', 'iarf-network' ) );
		$source = self::resolve_source( $parsed );
		if ( null === $source ) return self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		$disabled = self::gate( 'mark_reviewed', 'person', $parsed, $language, $person, null );
		if ( true !== $disabled ) return self::fail( 'review_forbidden' === $disabled ? 'review_forbidden' : 'review_requires_person', __( 'You may not do this.', 'iarf-network' ) );
		$service = 'activity' === $parsed['kind'] ? self::activity_service() : self::event_service();
		$result = $service->review_write( 'mark_reviewed', 'activity' === $parsed['kind'] ? (int) $parsed['key'] : $parsed['key'], $language, [ 'source_hash' => (string) $source['source_hash'], 'revision' => $revision, 'passages' => [], 'may_accept' => self::is_staff() ], (int) get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			$mapped = self::map_error( $result, [ 'ref' => $ref, 'kind' => $parsed['kind'], 'language' => $language, 'sent' => [] ] );
			return self::fail( (string) $mapped->get_error_code(), $mapped->get_error_message() );
		}
		$item = self::build_item( $ref, $language, [ 'passages' => 'none' ] );
		if ( is_array( $item ) ) self::announce( $item, 'confirmed', '', 'person', $person ? 'person' : 'agent' );
		return true;
	}

	// ------------------------------------------------------------------
	// Suggestions (feature `suggestions`, README section 7.6)
	// ------------------------------------------------------------------

	/** How many code points a string holds. */
	private static function codepoints( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
	}

	/**
	 * The language a suggestion read or creation names: required and served,
	 * never the English. On creation the English is `review_forbidden`
	 * (section 7.6, step 2); on the list it is unknown, as on the queue. A
	 * language the Network does not serve answers unknown to a caller with
	 * no role in it, so an unlaunched language cannot be probed.
	 *
	 * @param mixed $value Value of the `language` parameter.
	 * @return string|WP_Error
	 */
	private static function suggestion_target_language( $value, bool $for_list = false ) {
		if ( ! is_string( $value ) || '' === $value ) return self::invalid( [ 'language' ] );
		$tag = IARF_Translation_Review_V1::normalize_language( $value );
		if ( null === $tag ) return self::fail( 'review_language_unknown', __( 'The Network does not serve that language.', 'iarf-network' ) );
		$language = self::primary( $tag );
		if ( IARF_Translation_Language_Policy::source_language() === $language ) {
			return $for_list
				? self::fail( 'review_language_unknown', __( 'The Network does not serve that language.', 'iarf-network' ) )
				: self::fail( 'review_forbidden', __( 'Suggestions are not made on the English.', 'iarf-network' ) );
		}
		$user_id = (int) get_current_user_id();
		if ( ! in_array( $language, self::served_languages(), true ) && ! self::is_staff( $user_id ) && null === IARF_Translation_Review_V1::role( $user_id, $language, self::OWNER ) ) {
			return self::fail( 'review_language_unknown', __( 'The Network does not serve that language.', 'iarf-network' ) );
		}
		return $language;
	}

	/**
	 * Resolve a ref under the suggestion rule (section 7.6, rule 1).
	 *
	 * "May read the public item" on the Network is the stores' own source
	 * read as the anonymous public, actor 0 — the same read every staff
	 * listing and decision uses, so a reader can suggest only where staff
	 * can list and decide, whatever a future members-only rule does to
	 * the caller's own view: a main-feed post
	 * `iarf_user_can_view_activity()` lets anyone see (a deleted, spam,
	 * hidden or privately grouped post answers as if it did not exist),
	 * or a public event of the Events module, while event translations
	 * are switched on. A `course` or `session` ref is a link kind and
	 * answers 403, where nothing is secret.
	 *
	 * @return array{parsed:array{kind:string,key:string},source:array<string,mixed>}|WP_Error
	 */
	private static function suggestion_item( string $ref, string $language, int $user_id ) {
		$missing = self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		$parsed = self::parse_ref( $ref );
		if ( null === $parsed ) return $missing;
		if ( in_array( $parsed['kind'], self::LINK_KINDS, true ) ) {
			return self::fail( 'review_forbidden', __( 'Courses and sessions are reviewed in the course workspace, not through these routes.', 'iarf-network' ) );
		}
		if ( 'subtitle' === $parsed['kind'] ) {
			// A subtitle item has no public page of its own to suggest on.
			return self::fail( 'review_forbidden', __( 'There is no live translation in this language to suggest on.', 'iarf-network' ) );
		}
		if ( 'event' === $parsed['kind'] ) {
			if ( ! class_exists( 'IARF_Content_Translation_Schema', false ) ) require_once __DIR__ . '/class-content-translation-schema.php';
			if ( empty( IARF_Content_Translation_Schema::status()['enabled'] ) ) {
				return self::fail( 'review_forbidden', __( 'Event translations are not switched on.', 'iarf-network' ) );
			}
		}
		$source = self::resolve_source( $parsed );
		if ( null === $source ) return $missing;
		unset( $language, $user_id );
		return [ 'parsed' => $parsed, 'source' => $source ];
	}

	/** The live slot of one item, or a refusal when its stored state cannot be read. */
	private static function suggestion_live( array $parsed, string $language ) {
		try {
			$head = self::head_row( $parsed['kind'], $parsed['key'], $language );
		} catch ( Throwable $error ) {
			return self::fail( 'review_unavailable', __( 'Reviewing translations is not available here yet.', 'iarf-network' ) );
		}
		return is_array( $head['live'] ?? null ) ? $head['live'] : null;
	}

	/** The live text's fingerprint for one passage, or null where it has none. */
	private static function live_fingerprint_for( string $format, ?string $live_text ): ?string {
		if ( null === $live_text || '' === $live_text ) return null;
		return IARF_Translation_Record::fingerprint( $format, $live_text );
	}

	/**
	 * Every passage of an item as the passages read builds them (plus the
	 * raw live text creation compares against): the English passages the
	 * item read lists, in reading order, with the live text only.
	 *
	 * @return list<array<string,mixed>>
	 */
	private static function suggestion_passages_internal( array $parsed, array $source, ?array $live ): array {
		$english = self::english_passages( $parsed['kind'], $source );
		$live_texts = null !== $live ? IARF_Translation_Record::texts( self::store_kind( $parsed['kind'] ), $live ) : [];
		$passages = [];
		foreach ( IARF_Translation_Record::passages( self::store_kind( $parsed['kind'] ) ) as $key => $definition ) {
			if ( ! isset( $english[ $key ] ) || '' === $english[ $key ] ) continue;
			$live_text = isset( $live_texts[ $key ] ) && '' !== $live_texts[ $key ] ? (string) $live_texts[ $key ] : null;
			$passages[] = [
				'key' => $key,
				'label' => self::passage_label( $parsed['kind'], $key, $source ),
				'context' => 'activity' === $parsed['kind'] ? ( $source['context'] ?? null ) : null,
				'format' => $definition['format'],
				'line_breaks' => null,
				'english' => (string) $english[ $key ],
				'text' => $live_text,
				'fingerprint' => IARF_Translation_Record::fingerprint( $definition['format'], (string) $english[ $key ] ),
				'live_fingerprint' => self::live_fingerprint_for( $definition['format'], $live_text ),
				'_live_text' => $live_text,
			];
		}
		return $passages;
	}

	/** One passage in the shape the passages read (and a changed-passage refusal) gives. */
	private static function suggestion_passage_shape( array $passage ): array {
		return [
			'key' => (string) $passage['key'],
			'label' => (string) $passage['label'],
			'context' => $passage['context'] ?? null,
			'format' => (string) $passage['format'],
			'line_breaks' => $passage['line_breaks'] ?? null,
			'english' => (string) $passage['english'],
			'text' => $passage['text'] ?? null,
			'fingerprint' => (string) $passage['fingerprint'],
			'live_fingerprint' => $passage['live_fingerprint'] ?? null,
		];
	}

	/** Whether a stored live slot stands behind this item in this language. */
	private static function suggestion_head_live( array $parsed, string $language ): bool {
		$live = self::suggestion_live( $parsed, $language );
		return is_array( $live );
	}

	/** `GET translation-review/suggestions/passages` (README section 7.6). */
	public static function route_suggestion_passages( $request ) {
		$language = self::suggestion_target_language( self::param( $request, 'language' ) );
		if ( is_wp_error( $language ) ) return $language;
		$ref = self::param( $request, 'ref' );
		if ( ! is_string( $ref ) || '' === $ref ) return self::invalid( [ 'ref' ] );
		$found = self::suggestion_item( $ref, $language, (int) get_current_user_id() );
		if ( is_wp_error( $found ) ) return $found;
		$live = self::suggestion_live( $found['parsed'], $language );
		if ( is_wp_error( $live ) ) return $live;
		if ( null === $live ) return self::fail( 'review_forbidden', __( 'There is no live translation in this language to suggest on.', 'iarf-network' ) );
		$passages = [];
		foreach ( self::suggestion_passages_internal( $found['parsed'], $found['source'], $live ) as $passage ) $passages[] = self::suggestion_passage_shape( $passage );
		$live_title = IARF_Translation_Record::texts( self::store_kind( $found['parsed']['kind'] ), $live )['title'] ?? '';
		return rest_ensure_response( [
			'contract' => self::VERSION,
			'ref' => self::ref_of( $found['parsed']['kind'], $found['parsed']['key'] ),
			'kind' => $found['parsed']['kind'],
			'title' => '' !== $live_title ? $live_title : null,
			'language' => $language,
			'dir' => self::is_rtl( $language ) ? 'rtl' : 'ltr',
			'passages' => $passages,
		] );
	}

	/** The text of one passage as a stored suggestion holds it: trimmed, line endings folded, plain runs of spaces collapsed. */
	private static function normalize_suggestion_text( string $format, string $text ): string {
		$value = trim( str_replace( [ "\r\n", "\r" ], "\n", $text ) );
		if ( 'plain' === $format ) $value = (string) preg_replace( '/[ \t]+/', ' ', $value );
		return $value;
	}

	/** A contract passage reason from the translation contract's problem names (README section 8). */
	private static function contract_reason( string $problem ): string {
		return match ( $problem ) {
			'control' => 'invalid_text',
			'empty' => 'empty',
			'markup', 'entity' => 'not_plain',
			'skeleton' => 'markup_changed',
			'too_long' => 'too_long',
			default => 'markup_changed',
		};
	}

	/** A content refusal's reason in the contract's vocabulary, as the translation services map it. */
	private static function suggestion_content_reason( string $code ): string {
		$map = [ 'translation_content_empty' => 'empty', 'translation_content_limit' => 'too_long', 'translation_content_unavailable' => 'invalid_text', 'translation_structure_changed' => 'markup_changed', 'translation_markup_invalid' => 'markup_changed', 'translation_markup_unsafe' => 'markup_changed' ];
		return $map[ $code ] ?? 'markup_changed';
	}

	/** The review reason the activity service gives a topic title text, or null (its stored-title rule). */
	private static function suggestion_title_reason( string $english_title, string $text ): ?string {
		if ( $text !== $english_title ) {
			$map = [ 'control' => 'invalid_text', 'markup' => 'not_plain', 'entity' => 'not_plain' ];
			foreach ( array_keys( $map ) as $category ) {
				if ( self::suggestion_fault_present( $category, $text ) && ! self::suggestion_fault_present( $category, $english_title ) ) return $map[ $category ];
			}
			if ( '' === preg_replace( '/[\p{Z}\t\r\n\p{Cf}\p{M}]/u', '', $text ) ) return 'empty';
		}
		$count = preg_match_all( '/./us', $text );
		if ( ( false === $count || $count > 200 ) && $text !== $english_title ) return 'too_long';
		return null;
	}

	/** Whether a text carries the given plain-format fault, by the contract's own patterns. */
	private static function suggestion_fault_present( string $problem, string $english ): bool {
		$utf8 = 1 === preg_match( '//u', $english );
		return match ( $problem ) {
			'control' => ! $utf8 || 1 === preg_match( '/\r(?!\n)/', $english ) || 1 === preg_match( '/(?![\t\n\r])[\p{Cc}]/u', $english ) || 1 === preg_match( '/[\x{2028}\x{2029}\x{202A}-\x{202E}]/u', $english ) || 1 === preg_match( '/[\r\n]/', $english ),
			'markup' => 1 === preg_match( '/<(?:[A-Za-z][^<>]*>|\/[A-Za-z]|!--|![A-Za-z]|\?)/', $english ),
			'entity' => 1 === preg_match( '/&(?:[A-Za-z][A-Za-z0-9]{1,31}|#[0-9]{1,7}|#[Xx][0-9A-Fa-f]{1,6});/', $english ),
			default => false,
		};
	}

	/**
	 * Why a suggestion text fails the passage's format, judged as a saved
	 * passage would be (contract section 7.6, step 5), or null.
	 */
	private static function suggestion_text_reason( array $parsed, array $passage, string $text ): ?string {
		$format = (string) $passage['format'];
		$english = (string) $passage['english'];
		if ( 'plain' === $format ) {
			if ( 'activity' === $parsed['kind'] ) return self::suggestion_title_reason( $english, $text );
			$trimmed = trim( $text );
			if ( '' === $trimmed ) return 'empty';
			$problem = IARF_Translation_Contract_V1::unit_problem( 'plain', $trimmed );
			if ( null !== $problem ) return self::contract_reason( $problem );
			return self::codepoints( $trimmed ) > 255 ? 'too_long' : null;
		}
		$problem = IARF_Translation_Contract_V1::unit_problem( 'html', $text );
		if ( null !== $problem ) return self::contract_reason( $problem );
		$content = self::content_class();
		$valid = $content::validate( $english, $text, 'activity' === $parsed['kind'] ? 'activity' : 'post' );
		if ( is_wp_error( $valid ) ) return self::suggestion_content_reason( (string) $valid->get_error_code() );
		return null;
	}

	/**
	 * `POST translation-review/suggestions` (README section 7.6): a reader's
	 * suggestion, checked in the contract's order (signed in; the public
	 * rule; the key; both fingerprints; the text and the note; a duplicate;
	 * the rate limits; then create). A malformed body is the precondition no
	 * step can run without, as on the intent route.
	 */
	public static function route_create_suggestion( $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || ( [] !== $body && array_is_list( $body ) ) ) return self::invalid( [ 'body' ] );
		$bad = array_values( array_map( 'strval', array_diff( array_keys( $body ), [ 'language', 'ref', 'key', 'fingerprint', 'live_fingerprint', 'text', 'note' ] ) ) );
		foreach ( [ 'language', 'ref', 'key', 'fingerprint', 'live_fingerprint', 'text' ] as $required ) {
			if ( ! array_key_exists( $required, $body ) ) $bad[] = $required;
		}
		foreach ( [ 'language', 'ref', 'key', 'fingerprint', 'text' ] as $name ) {
			if ( array_key_exists( $name, $body ) && ! is_string( $body[ $name ] ) ) $bad[] = $name;
		}
		if ( array_key_exists( 'live_fingerprint', $body ) && null !== $body['live_fingerprint'] && ! is_string( $body['live_fingerprint'] ) ) $bad[] = 'live_fingerprint';
		if ( array_key_exists( 'note', $body ) && ! is_string( $body['note'] ) ) $bad[] = 'note';
		if ( is_string( $body['key'] ?? null ) && 1 !== preg_match( '/^[A-Za-z0-9_.:-]{1,191}$/D', $body['key'] ) ) $bad[] = 'key';
		if ( is_string( $body['fingerprint'] ?? null ) && 1 !== preg_match( '/^[a-f0-9]{16,64}$/D', $body['fingerprint'] ) ) $bad[] = 'fingerprint';
		if ( is_string( $body['live_fingerprint'] ?? null ) && 1 !== preg_match( '/^[a-f0-9]{16,64}$/D', $body['live_fingerprint'] ) ) $bad[] = 'live_fingerprint';
		if ( [] !== $bad ) return self::invalid( array_values( array_unique( $bad ) ) );

		// 1. Signed in is the permission callback's work. 2. The public rule.
		$language = self::suggestion_target_language( $body['language'] );
		if ( is_wp_error( $language ) ) return $language;
		$user = (int) get_current_user_id();
		$found = self::suggestion_item( (string) $body['ref'], $language, $user );
		if ( is_wp_error( $found ) ) return $found;
		$live = self::suggestion_live( $found['parsed'], $language );
		if ( is_wp_error( $live ) ) return $live;
		if ( null === $live ) return self::fail( 'review_forbidden', __( 'There is no live translation in this language to suggest on.', 'iarf-network' ) );

		// A person's act (section 3.6): staff through an agent may create
		// one, recorded as such; anyone else through an agent is refused.
		// It comes after the public rule, so an agent learns nothing an
		// unseen item hides.
		$person = IARF_Translation_Record::is_person();
		if ( ! $person && ! self::is_staff( $user ) ) {
			return self::fail( 'review_requires_person', __( 'Do this from your signed-in browser, not through another credential.', 'iarf-network' ) );
		}

		// 3. The key.
		$passages = [];
		foreach ( self::suggestion_passages_internal( $found['parsed'], $found['source'], $live ) as $passage ) $passages[ (string) $passage['key'] ] = $passage;
		$key = (string) $body['key'];
		if ( ! isset( $passages[ $key ] ) ) {
			return self::fail( 'review_passages_invalid', __( 'Some passages cannot be accepted.', 'iarf-network' ), [
				'passages' => [ [ 'key' => $key, 'reason' => 'unknown_passage', 'text' => (string) $body['text'], 'placed' => null ] ],
			] );
		}
		$passage = $passages[ $key ];

		// 4. Both fingerprints, recomputed here and never trusted from the client.
		$live_matches = ( null === $passage['live_fingerprint'] && null === $body['live_fingerprint'] )
			|| ( is_string( $passage['live_fingerprint'] ) && is_string( $body['live_fingerprint'] ) && hash_equals( (string) $passage['live_fingerprint'], (string) $body['live_fingerprint'] ) );
		if ( ! hash_equals( (string) $passage['fingerprint'], (string) $body['fingerprint'] ) || ! $live_matches ) {
			return self::fail( 'review_passage_changed', __( 'This passage changed since you read it.', 'iarf-network' ), [
				'passage' => self::suggestion_passage_shape( $passage ),
			] );
		}

		// 5. The text, exactly as a saved passage is judged, and the note.
		$refused = static function ( string $reason ) use ( $body, $key ): WP_Error {
			return self::fail( 'review_passages_invalid', __( 'Some passages cannot be accepted.', 'iarf-network' ), [
				'passages' => [ [ 'key' => $key, 'reason' => $reason, 'text' => (string) $body['text'], 'placed' => null ] ],
			] );
		};
		$note = isset( $body['note'] ) && is_string( $body['note'] ) ? $body['note'] : '';
		// Over about 40 KB is refused before the passage validation runs, so a
		// huge body costs nothing beyond measuring it.
		if ( strlen( (string) $body['text'] ) > 40960 ) return $refused( 'too_long' );
		if ( strlen( $note ) > 40960 ) return self::invalid( [ 'note' ] );
		$reason = self::suggestion_text_reason( $found['parsed'], $passage, (string) $body['text'] );
		if ( null !== $reason ) return $refused( $reason );
		$normalized = self::normalize_suggestion_text( (string) $passage['format'], (string) $body['text'] );
		if ( self::codepoints( (string) $body['text'] ) > 10000 || self::codepoints( $normalized ) > 10000 ) return $refused( 'too_long' );
		$live_text = $passage['_live_text'] ?? null;
		if ( null !== $live_text && self::normalize_suggestion_text( (string) $passage['format'], (string) $live_text ) === $normalized ) return $refused( 'same_as_live' );
		if ( 1 !== preg_match( '//u', $note ) || self::codepoints( $note ) > 2000 ) return self::invalid( [ 'note' ] );

		// 6 to 8 under a per-person lock: without it, two sends from the same
		// person could both pass the duplicate check and the limits before
		// either inserts. A lock that cannot be had in five seconds is
		// answered as the rate limit is.
		$db = self::db();
		// Installation-scoped, as the chat schema lock is: the database and
		// prefix distinguish installs sharing one MySQL server, and neither
		// value itself enters the lock name.
		$lock_identity = implode( '|', [ (string) ( defined( 'DB_NAME' ) ? DB_NAME : ( $db->dbname ?? '' ) ), (string) ( $db->prefix ?? '' ) ] );
		$lock_name = 'iarf_suggest_' . substr( hash( 'sha256', $lock_identity ), 0, 32 ) . '_' . $user;
		$locked = (int) $db->get_var( $db->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
		if ( 1 !== $locked ) return self::fail( 'review_rate_limited', __( 'You have made too many suggestions this hour.', 'iarf-network' ) );
		try {
			return self::store_suggestion( $user, $person, $found['parsed'], $language, $key, $normalized, $note, $live_text, (string) $passage['fingerprint'] );
		} finally {
			$db->get_var( $db->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Steps 6 to 8 of creation (duplicate, limits, insert), run under the
	 * per-person lock the caller holds.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	private static function store_suggestion( int $user, bool $person, array $parsed, string $language, string $key, string $normalized, string $note, ?string $live_text, string $fingerprint ) {
		$db = self::db();
		$table = self::table( 'suggestions' );
		$store_kind = self::store_kind( $parsed['kind'] );
		$text_hash = hash( 'sha256', $normalized );

		// 6. A duplicate: the same person, the same passage, the same
		// normalised text while an earlier suggestion of theirs is open.
		$existing = $db->get_row( $db->prepare(
			'SELECT * FROM %i WHERE suggested_by = %d AND source_kind = %s AND source_key = %s AND target_language = %s AND passage_key = %s AND state = \'open\' AND text_hash = %s ORDER BY created_at ASC, id ASC LIMIT 1',
			[ $table, $user, $store_kind, $parsed['key'], $language, $key, $text_hash ]
		), ARRAY_A );
		if ( is_array( $existing ) ) {
			$response = rest_ensure_response( [ 'contract' => self::VERSION, 'suggestion' => self::suggestion_shape( $existing, self::user_names( [ $existing['suggested_by'] ?? null ] ) ) ] );
			self::set_response_status( $response, 200 );
			return $response;
		}

		// 7. The limits: at most five open suggestions of one person on one
		// passage, and 20 creations per person per owner in a rolling hour,
		// counted from this owner's own suggestions table.
		$open_on_passage = (int) $db->get_var( $db->prepare(
			'SELECT COUNT(*) FROM %i WHERE suggested_by = %d AND source_kind = %s AND source_key = %s AND target_language = %s AND passage_key = %s AND state = \'open\'',
			[ $table, $user, $store_kind, $parsed['key'], $language, $key ]
		) );
		if ( $open_on_passage >= 5 ) return self::fail( 'review_rate_limited', __( 'You already have five open suggestions on this passage.', 'iarf-network' ) );
		$since = gmdate( 'Y-m-d H:i:s', time() - 3600 );
		$made = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM %i WHERE suggested_by = %d AND created_at > %s', [ $table, $user, $since ] ) );
		if ( $made >= 20 ) return self::fail( 'review_rate_limited', __( 'You have made too many suggestions this hour.', 'iarf-network' ) );

		// 8. Create it, keeping the live text it was made against.
		$inserted = $db->insert( $table, [
			'source_kind' => $store_kind,
			'source_key' => $parsed['key'],
			'target_language' => $language,
			'passage_key' => $key,
			'fingerprint' => $fingerprint,
			'text' => $normalized,
			'text_hash' => $text_hash,
			'note' => $note,
			'state' => 'open',
			'base_text' => $live_text,
			'suggested_by' => $user,
			'by_via' => $person ? 'person' : 'agent',
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
		] );
		if ( false === $inserted ) return self::fail( 'review_unavailable', __( 'This suggestion could not be stored.', 'iarf-network' ) );
		$stored = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id = %d', [ $table, (int) $db->insert_id ] ), ARRAY_A );
		if ( ! is_array( $stored ) ) return self::fail( 'review_unavailable', __( 'This suggestion could not be stored.', 'iarf-network' ) );
		$response = rest_ensure_response( [ 'contract' => self::VERSION, 'suggestion' => self::suggestion_shape( $stored, self::user_names( [ $user ] ) ) ] );
		self::set_response_status( $response, 201 );
		return $response;
	}

	/**
	 * Set a REST response's status where the runtime gave us a response
	 * object (WordPress always does; a test double may hand back the data).
	 *
	 * @param mixed $response The response rest_ensure_response built.
	 */
	private static function set_response_status( $response, int $status ): void {
		if ( is_object( $response ) && method_exists( $response, 'set_status' ) ) $response->set_status( $status );
	}

	/**
	 * A suggestion row in the contract's shape (README section 7.6). A
	 * deleted author's `by` (and a deleted decider's) keeps its id with an
	 * empty name; a caller who may not view the item sees the state with
	 * every decision field null.
	 */
	private static function suggestion_shape( array $row, array $users, bool $scrub_decided = false ): array {
		$review_kind = 'cal_event' === (string) ( $row['source_kind'] ?? '' ) ? 'event' : 'activity';
		$by_id = (int) ( $row['suggested_by'] ?? 0 );
		$by = self::person( $by_id, $users ) ?? [ 'id' => max( 1, $by_id ), 'name' => '' ];
		$open = 'open' === (string) ( $row['state'] ?? 'open' );
		$decided_id = (int) ( $row['decided_by'] ?? 0 );
		$decided_by = null;
		if ( ! $scrub_decided && ! $open && $decided_id > 0 ) {
			$decided_by = self::person( $decided_id, $users ) ?? [ 'id' => $decided_id, 'name' => '' ];
		}
		return [
			'id' => (int) $row['id'],
			'language' => (string) $row['target_language'],
			'ref' => self::ref_of( $review_kind, (string) $row['source_key'] ),
			'kind' => $review_kind,
			'key' => (string) $row['passage_key'],
			'fingerprint' => (string) $row['fingerprint'],
			'text' => (string) ( $row['text'] ?? '' ),
			'note' => (string) ( $row['note'] ?? '' ),
			'state' => $open ? 'open' : ( 'applied' === (string) $row['state'] ? 'applied' : 'declined' ),
			'by' => $by,
			'by_via' => 'agent' === (string) ( $row['by_via'] ?? '' ) ? 'agent' : 'person',
			'at' => self::required_time( $row['created_at'] ?? null ),
			'decided_by' => $decided_by,
			'decided_via' => null !== $decided_by ? ( 'agent' === (string) ( $row['decided_via'] ?? '' ) ? 'agent' : 'person' ) : null,
			'decided_at' => $open || null === $decided_by ? null : self::required_time( $row['decided_at'] ?? null, $row['created_at'] ?? null ),
			'decided_note' => $open || $scrub_decided ? null : (string) ( $row['decided_note'] ?? '' ),
			'base_text' => isset( $row['base_text'] ) && is_string( $row['base_text'] ) ? $row['base_text'] : null,
		];
	}

	/** Suggestion rows shaped, with their people read in one query. */
	private static function suggestion_shapes_for_rows( array $rows, bool $scrub_decided = false ): array {
		$ids = [];
		foreach ( $rows as $row ) {
			$ids[] = $row['suggested_by'] ?? null;
			if ( ! $scrub_decided ) $ids[] = $row['decided_by'] ?? null;
		}
		$users = self::user_names( $ids );
		$out = [];
		foreach ( $rows as $row ) $out[] = self::suggestion_shape( (array) $row, $users, $scrub_decided );
		return $out;
	}

	/** The open suggestions of one item in one language, oldest first, at most 100 for the item read. */
	private static function open_suggestion_rows( string $kind, string $key, string $language ): array {
		$db = self::db();
		$rows = $db->get_results( $db->prepare(
			'SELECT * FROM %i WHERE source_kind = %s AND source_key = %s AND target_language = %s AND state = \'open\' ORDER BY created_at ASC, id ASC LIMIT 100',
			[ self::table( 'suggestions' ), self::store_kind( $kind ), $key, $language ]
		), ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}

	/** How many open suggestions an item has in one language, uncapped. */
	private static function open_suggestion_count( string $kind, string $key, string $language ): int {
		$db = self::db();
		return (int) $db->get_var( $db->prepare(
			'SELECT COUNT(*) FROM %i WHERE source_kind = %s AND source_key = %s AND target_language = %s AND state = \'open\'',
			[ self::table( 'suggestions' ), self::store_kind( $kind ), $key, $language ]
		) );
	}

	/** One stored suggestion by id, or null. */
	private static function suggestion_row( int $id ): ?array {
		$db = self::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id = %d', [ self::table( 'suggestions' ), $id ] ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** The scope condition of the suggestions list (contract section 7.6), over this owner's kinds and named refs. */
	private static function suggestion_scope_sql( array $access ): string {
		$db = self::db();
		$parts = [];
		if ( in_array( 'activity', $access['kinds'], true ) ) $parts[] = $db->prepare( 'sg.source_kind = %s', 'activity' );
		if ( in_array( 'event', $access['kinds'], true ) ) $parts[] = $db->prepare( 'sg.source_kind = %s', 'cal_event' );
		foreach ( $access['refs'] as $ref ) {
			$parsed = self::parse_ref( (string) $ref );
			if ( null === $parsed || in_array( $parsed['kind'], $access['kinds'], true ) ) continue;
			if ( in_array( $parsed['kind'], self::LINK_KINDS, true ) ) continue;
			$parts[] = $db->prepare( '( sg.source_kind = %s AND sg.source_key = %s )', self::store_kind( $parsed['kind'] ), $parsed['key'] );
		}
		return [] === $parts ? '1 = 0' : '( ' . implode( ' OR ', $parts ) . ' )';
	}

	/**
	 * `GET translation-review/suggestions` (README section 7.6): one state at
	 * a time, oldest first. With a ref, a caller who may view the item sees
	 * all its suggestions in that state and anyone else only their own;
	 * without one, the caller's scope in the language, so a reader with no
	 * role sees only their own.
	 */
	public static function route_suggestions( $request ) {
		$language = self::suggestion_target_language( self::param( $request, 'language' ), true );
		if ( is_wp_error( $language ) ) return $language;
		$state = 'open';
		$page = 1;
		$per_page = 20;
		$invalid = [];
		$given = self::param( $request, 'state' );
		if ( null !== $given ) {
			if ( is_string( $given ) && in_array( $given, [ 'open', 'applied', 'declined' ], true ) ) $state = $given;
			else $invalid[] = 'state';
		}
		foreach ( [ 'page' => [ 1, PHP_INT_MAX ], 'per_page' => [ 1, 50 ] ] as $name => $range ) {
			$value = self::param( $request, $name );
			if ( null === $value ) continue;
			if ( ( is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,9}$/D', $value ) ) ) && (int) $value >= $range[0] && (int) $value <= $range[1] ) {
				if ( 'page' === $name ) $page = (int) $value;
				else $per_page = (int) $value;
			} else $invalid[] = $name;
		}
		$ref = self::param( $request, 'ref' );
		if ( null !== $ref && '' !== $ref && ! is_string( $ref ) ) $invalid[] = 'ref';
		if ( [] !== $invalid ) return self::invalid( $invalid );

		$user = (int) get_current_user_id();
		$db = self::db();
		$table = self::table( 'suggestions' );
		$where = [
			$db->prepare( 'sg.target_language = %s', $language ),
			$db->prepare( 'sg.state = %s', $state ),
		];
		// A caller who may not view the item in the review screens gets no
		// reply to their suggestions: the state stays, decisions are scrubbed.
		$scrub_decided = false;
		$scoped_all = false;
		if ( is_string( $ref ) && '' !== $ref ) {
			$access = self::access( $user, $language );
			$parsed = self::parse_ref( $ref );
			$resolved = null !== $access && null !== $parsed && self::covered( $access, $ref, $parsed['kind'] ) && null !== self::resolve_source( $parsed );
			if ( $resolved ) {
				$where[] = $db->prepare( 'sg.source_kind = %s AND sg.source_key = %s', self::store_kind( $parsed['kind'] ), $parsed['key'] );
			} else {
				$public = self::suggestion_item( $ref, $language, $user );
				if ( is_wp_error( $public ) ) return self::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
				$scrub_decided = true;
				$where[] = $db->prepare( 'sg.source_kind = %s AND sg.source_key = %s AND sg.suggested_by = %d', self::store_kind( $public['parsed']['kind'] ), $public['parsed']['key'], $user );
			}
		} else {
			$access = self::access( $user, $language );
			if ( null === $access ) {
				$scrub_decided = true;
				$where[] = $db->prepare( 'sg.suggested_by = %d', $user );
			} else {
				$where[] = self::suggestion_scope_sql( $access );
				// The scoped list is filtered to items still served, which
				// the stores answer per item; the matching rows are read
				// (language, state and scope narrow them in SQL) and paged
				// here once the served ones are counted.
				$scoped_all = true;
			}
		}
		$where_sql = implode( ' AND ', $where );
		if ( $scoped_all ) {
			// Keys first: the served filter and the paging need no texts, so
			// full rows (long reader texts) are fetched for the page only.
			$keys = $db->get_results( 'SELECT sg.id, sg.source_kind, sg.source_key FROM ' . $table . ' sg WHERE ' . $where_sql . ' ORDER BY sg.created_at ASC, sg.id ASC', ARRAY_A );
			$keys = is_array( $keys ) ? $keys : [];
			$served = [];
			$keys = array_values( array_filter( $keys, static function ( $row ) use ( &$served ): bool {
				$kind = 'cal_event' === (string) ( $row['source_kind'] ?? '' ) ? 'event' : 'activity';
				$parsed = [ 'kind' => $kind, 'key' => (string) ( $row['source_key'] ?? '' ) ];
				$ref = self::ref_of( $kind, $parsed['key'] );
				if ( ! array_key_exists( $ref, $served ) ) $served[ $ref ] = null !== self::resolve_source( $parsed );
				return $served[ $ref ];
			} ) );
			$total = count( $keys );
			$page_ids = array_map( static fn( $row ): int => (int) $row['id'], array_slice( $keys, ( $page - 1 ) * $per_page, $per_page ) );
			$rows = [];
			if ( [] !== $page_ids ) {
				$fetched = $db->get_results( $db->prepare(
					'SELECT sg.* FROM %i sg WHERE sg.id IN (' . implode( ',', array_fill( 0, count( $page_ids ), '%d' ) ) . ') ORDER BY sg.created_at ASC, sg.id ASC',
					array_merge( [ $table ], $page_ids )
				), ARRAY_A );
				$rows = is_array( $fetched ) ? $fetched : [];
			}
		} else {
			$total = (int) $db->get_var( 'SELECT COUNT(*) FROM ' . $table . ' sg WHERE ' . $where_sql );
			$rows = $db->get_results( 'SELECT sg.* FROM ' . $table . ' sg WHERE ' . $where_sql . ' ORDER BY sg.created_at ASC, sg.id ASC' . $db->prepare( ' LIMIT %d OFFSET %d', $per_page, ( $page - 1 ) * $per_page ), ARRAY_A );
			$rows = is_array( $rows ) ? $rows : [];
		}
		return rest_ensure_response( [
			'contract' => self::VERSION,
			'page' => $page,
			'per_page' => $per_page,
			'total' => $total,
			'suggestions' => self::suggestion_shapes_for_rows( $rows, $scrub_decided ),
		] );
	}

	/**
	 * `POST translation-review/suggestions/{id}` (README section 7.6):
	 * decide one open suggestion, by whoever may publish or accept its
	 * item. The decision is one conditional update, so two deciders
	 * cannot both succeed.
	 */
	public static function route_decide_suggestion( $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || ( [] !== $body && array_is_list( $body ) ) ) return self::invalid( [ 'body' ] );
		$bad = array_values( array_map( 'strval', array_diff( array_keys( $body ), [ 'state', 'note' ] ) ) );
		if ( ! isset( $body['state'] ) || ! is_string( $body['state'] ) ) $bad[] = 'state';
		if ( isset( $body['note'] ) && ! is_string( $body['note'] ) ) $bad[] = 'note';
		if ( [] !== $bad ) return self::invalid( array_values( array_unique( $bad ) ) );

		$row = self::suggestion_row( (int) self::param( $request, 'id' ) );
		if ( null === $row ) return self::fail( 'review_not_found', __( 'There is no such suggestion.', 'iarf-network' ) );
		$language = (string) $row['target_language'];
		$review_kind = 'cal_event' === (string) $row['source_kind'] ? 'event' : 'activity';
		$parsed = [ 'kind' => $review_kind, 'key' => (string) $row['source_key'] ];
		$ref = self::ref_of( $review_kind, $parsed['key'] );
		$user = (int) get_current_user_id();
		$access = self::access( $user, $language );
		$resolved = null !== $access && self::covered( $access, $ref, $review_kind ) && null !== self::resolve_source( $parsed );
		if ( ! $resolved ) return self::fail( 'review_not_found', __( 'There is no such suggestion.', 'iarf-network' ) );

		$person = IARF_Translation_Record::is_person();
		$staff = self::is_staff( $user );
		$item = [ 'language' => $language, 'owner' => self::OWNER, 'kind' => $review_kind, 'ref' => $ref, 'within' => [] ];
		$decidable = $staff
			|| true === iarf_translation_review_can_v1( $user, 'publish', $item )
			|| true === iarf_translation_review_can_v1( $user, 'accept', $item );
		if ( ! $person && ! $staff ) {
			return self::fail( 'review_requires_person', __( 'Do this from your signed-in browser, not through another credential.', 'iarf-network' ) );
		}
		if ( ! $decidable ) {
			return self::refuse_with( 'review_forbidden', __( 'You may not decide suggestions on this item.', 'iarf-network' ), [ 'ref' => $ref, 'kind' => $review_kind, 'language' => $language, 'sent' => [] ] );
		}
		if ( ! in_array( $body['state'], [ 'applied', 'declined' ], true ) ) return self::invalid( [ 'state' ] );
		$note = isset( $body['note'] ) && is_string( $body['note'] ) ? $body['note'] : '';
		if ( 1 !== preg_match( '//u', $note ) || self::codepoints( $note ) > 2000 ) return self::invalid( [ 'note' ] );

		$db = self::db();
		$updated = $db->update(
			self::table( 'suggestions' ),
			[
				'state' => $body['state'],
				'decided_by' => $user,
				'decided_via' => $person ? 'person' : 'agent',
				'decided_at' => gmdate( 'Y-m-d H:i:s' ),
				'decided_note' => $note,
			],
			[ 'id' => (int) $row['id'], 'state' => 'open' ]
		);
		if ( false === $updated ) return self::fail( 'review_unavailable', __( 'This decision could not be stored.', 'iarf-network' ) );
		$stored = self::suggestion_row( (int) $row['id'] );
		if ( null === $stored ) return self::fail( 'review_not_found', __( 'There is no such suggestion.', 'iarf-network' ) );
		if ( 0 === $updated ) {
			return self::fail( 'review_suggestion_decided', __( 'This suggestion has already been decided.', 'iarf-network' ), [
				'suggestion' => self::suggestion_shape( $stored, self::user_names( [ $stored['suggested_by'] ?? null, $stored['decided_by'] ?? null ] ) ),
			] );
		}
		return rest_ensure_response( [
			'contract' => self::VERSION,
			'suggestion' => self::suggestion_shape( $stored, self::user_names( [ $stored['suggested_by'] ?? null, $stored['decided_by'] ?? null ] ) ),
		] );
	}

	/**
	 * Name the Network item behind a translated post or event page served
	 * through WordPress, for the theme's reader suggestion form (contract
	 * section 7.6). This answers only on a page that serves a live
	 * translation: an activity permalink or a public event page, in the
	 * request's accepted content language, with live text behind it.
	 * Another owner's item stands untouched; the routes decide the rest.
	 *
	 * @param mixed $item The theme's site item, or null.
	 * @return mixed Exactly three string keys, the incoming item, or null.
	 */
	public static function filter_theme_served_review_item( $item ) {
		if ( null !== $item ) return $item;
		$language = function_exists( 'iarf_network_content_language' ) ? iarf_network_content_language() : ( $GLOBALS['iarf_network_accepted_content_language'] ?? null );
		if ( ! is_string( $language ) || '' === $language ) return null;
		$tag = IARF_Translation_Review_V1::normalize_language( $language );
		if ( null === $tag ) return null;
		$language = self::primary( $tag );
		if ( '' === $language || IARF_Translation_Language_Policy::source_language() === $language ) return null;
		$language = $tag;
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) parse_url( wp_unslash( (string) $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only a permalink shape is matched below; nothing is output.
		if ( function_exists( 'iarf_network_bare_request_path' ) ) {
			$path = iarf_network_bare_request_path( $path );
		} else {
			foreach ( [ $language, self::primary( $language ) ] as $prefix ) {
				if ( '' !== $prefix && str_starts_with( $path, '/' . $prefix . '/' ) ) { $path = substr( $path, strlen( $prefix ) + 1 ); break; }
			}
		}
		if ( 1 === preg_match( '#^/activity/p/([1-9][0-9]*)(?:/|$)#D', $path, $match ) ) {
			if ( ! class_exists( 'IARF_Activity_Translation_Schema', false ) ) require_once __DIR__ . '/class-activity-translation-schema.php';
			if ( empty( IARF_Activity_Translation_Schema::status()['enabled'] ) ) return null;
			$parsed = [ 'kind' => 'activity', 'key' => $match[1] ];
			if ( null !== self::resolve_source( $parsed ) && self::suggestion_head_live( $parsed, self::primary( $language ) ) ) {
				return [ 'owner' => self::OWNER, 'ref' => 'activity.' . $match[1], 'language' => $language ];
			}
			return null;
		}
		if ( function_exists( 'iarf_cal_get_current_event_for_seo' ) ) {
			$event = iarf_cal_get_current_event_for_seo();
			if ( is_object( $event ) ) {
				$row = get_object_vars( $event );
				if ( function_exists( 'iarf_cal_event_is_publicly_indexable' ) && ! iarf_cal_event_is_publicly_indexable( $event ) ) return null;
				$key = self::event_key( $row );
				if ( null !== $key ) {
					$parsed = [ 'kind' => 'event', 'key' => $key ];
					if ( ! class_exists( 'IARF_Content_Translation_Schema', false ) ) require_once __DIR__ . '/class-content-translation-schema.php';
					if ( ! empty( IARF_Content_Translation_Schema::status()['enabled'] )
						&& null !== self::resolve_source( $parsed )
						&& self::suggestion_head_live( $parsed, self::primary( $language ) ) ) {
						return [ 'owner' => self::OWNER, 'ref' => self::ref_of( 'event', $key ), 'language' => $language ];
					}
				}
			}
		}
		return null;
	}

	// ------------------------------------------------------------------
	// The MCP tool (its own file beside this one)
	// ------------------------------------------------------------------

	/** The review tool's definition, listed only to staff and only while ready. */
	public static function tool_definitions(): array {
		if ( ! class_exists( 'IARF_Translation_Review_Tool', false ) ) require_once __DIR__ . '/class-translation-review-tool.php';
		return IARF_Translation_Review_Tool::definitions();
	}

	/**
	 * Map one review action to its internal REST request.
	 *
	 * @param string              $name      Tool name.
	 * @param array<string,mixed> $arguments Arguments.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function resolve_tool( string $name, array $arguments ) {
		if ( ! class_exists( 'IARF_Translation_Review_Tool', false ) ) require_once __DIR__ . '/class-translation-review-tool.php';
		return IARF_Translation_Review_Tool::resolve( $name, $arguments );
	}

	/** Whether the review tool may be listed and called for this user. */
	public static function mcp_listable(): bool {
		if ( ! class_exists( 'IARF_Translation_Review_Tool', false ) ) require_once __DIR__ . '/class-translation-review-tool.php';
		return IARF_Translation_Review_Tool::listable();
	}

	/** The review tool's guide. */
	public static function mcp_guide(): string {
		if ( ! class_exists( 'IARF_Translation_Review_Tool', false ) ) require_once __DIR__ . '/class-translation-review-tool.php';
		return IARF_Translation_Review_Tool::guide();
	}
}
