<?php
if ( ! defined( 'ABSPATH' ) ) exit;
if ( ! class_exists( 'IARF_Translation_Contract_V1', false ) ) require_once dirname( __DIR__ ) . '/translation-v1/class-translation-contract-v1.php';

/**
 * The Network's subtitle review store (TR-63a2, design sections 1 to 3):
 * one snapshot row per bound language holding live facts, the working
 * text and the hand-in, the passages of the last head read per bound
 * language, the version history of applications, and the outbox. Reads
 * never create tables; the LMS installer owns the additive DDL and the
 * store fails closed while its tables are absent.
 */
final class IARF_Pandrator_Subtitle_Store {

	public static function db() {
		global $wpdb;
		return $wpdb;
	}

	/** @return array{items:string,cache:string,versions:string,outbox:string,imports:string} */
	public static function tables( $database = null ): array {
		global $wpdb;
		$database = $database ?? $wpdb;
		return [
			'items' => $database->prefix . 'iarf_lms_pandrator_items',
			'cache' => $database->prefix . 'iarf_lms_pandrator_passage_cache',
			'versions' => $database->prefix . 'iarf_lms_pandrator_versions',
			'outbox' => $database->prefix . 'iarf_lms_pandrator_outbox',
			'imports' => $database->prefix . 'iarf_lms_pandrator_imports',
		];
	}

	/** Memoised readiness probe for this request. */
	private static ?bool $ready_cache = null;

	/** Whether the review tables are there, probed once per request. */
	public static function ready(): bool {
		if ( null !== self::$ready_cache ) return self::$ready_cache;
		$db = self::db();
		if ( ! is_object( $db ) || ! isset( $db->prefix ) ) return self::$ready_cache = false;
		$table = self::tables( $db )['items'];
		try {
			$db->last_error = '';
			$found = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) );
		} catch ( Throwable $error ) {
			return self::$ready_cache = false;
		}
		if ( $found !== $table || '' !== (string) ( $db->last_error ?? '' ) ) return self::$ready_cache = false;
		return self::$ready_cache = true;
	}

	/** Forget the readiness probe (tests swap stores). */
	public static function reset_cache(): void {
		self::$ready_cache = null;
		self::$imports_ready_cache = null;
	}

	/** Memoised imports-table probe for this request (TR-63a3). */
	private static ?bool $imports_ready_cache = null;

	/** Whether the imports table is there, probed once per request. */
	public static function imports_ready(): bool {
		if ( null !== self::$imports_ready_cache ) return self::$imports_ready_cache;
		$db = self::db();
		if ( ! is_object( $db ) || ! isset( $db->prefix ) ) return self::$imports_ready_cache = false;
		$table = self::tables( $db )['imports'];
		try {
			$db->last_error = '';
			$found = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) );
		} catch ( Throwable $error ) {
			return self::$imports_ready_cache = false;
		}
		if ( $found !== $table || '' !== (string) ( $db->last_error ?? '' ) ) return self::$imports_ready_cache = false;
		return self::$imports_ready_cache = true;
	}

	/** The lowercased primary subtag of a language tag, or '' when invalid. */
	public static function primary( string $tag ): string {
		$code = strtolower( (string) strtok( str_replace( '_', '-', trim( $tag ) ), '-' ) );
		return 1 === preg_match( '/^[a-z]{2,8}$/D', $code ) ? $code : '';
	}

	/** A UUID, for outbox idempotency keys stored before the first attempt. */
	public static function uuid(): string {
		$bytes = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex = bin2hex( $bytes );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20, 12 );
	}

	/** The current time in the tables' form. */
	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/** A stored datetime as the contract's Z form, or null. */
	public static function iso( $stored ): ?string {
		if ( ! is_string( $stored ) || 1 !== preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})$/D', $stored, $match ) || str_starts_with( $stored, '0000-00-00' ) ) return null;
		return $match[1] . 'T' . $match[2] . 'Z';
	}

	/** A contract Z time or ISO offset time in the tables' form, or null. */
	public static function mysql_time( $stored ): ?string {
		if ( ! is_string( $stored ) || '' === $stored ) return null;
		if ( 1 === preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})$/D', $stored ) ) return str_starts_with( $stored, '0000-00-00' ) ? null : $stored;
		$timestamp = strtotime( $stored );
		return false === $timestamp ? null : gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * Every bound language with its binding, in binding order. Bindings are
	 * staff-created and few, so the join is read whole and filtered in PHP
	 * by primary language where a caller needs one.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function bound_languages(): array {
		return self::bound_languages_checked() ?? [];
	}

	/**
	 * Every bound language, or null when the read failed. A failed read is not an empty list:
	 * a caller that takes "no binding" as final must not see it for a database error.
	 *
	 * @return list<array<string,mixed>>|null
	 */
	public static function bound_languages_checked(): ?array {
		if ( ! self::ready() ) return null;
		$db = self::db();
		$bindings = $db->prefix . 'iarf_lms_pandrator_bindings';
		$languages = $db->prefix . 'iarf_lms_pandrator_binding_languages';
		$db->last_error = '';
		$rows = $db->get_results( $db->prepare(
			"SELECT b.id AS binding_id, b.course_id, b.entity_type, b.entity_id, b.timeline_group, b.source_track_id, b.source_hash AS binding_source_hash, b.main_track_id, b.main_source_id, b.main_library_version_id, b.main_source_hash, b.bound_by, b.pandrator_project_id, b.translation_project_id, b.translation_project_revision, b.source_content_hash, l.id AS language_row_id, l.language_code, l.pandrator_target_language, l.branch_id, l.branch_session_id, l.last_import_json FROM %i b INNER JOIN %i l ON l.binding_id = b.id ORDER BY b.id ASC, l.language_code ASC",
			[ $bindings, $languages ]
		), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) ( $db->last_error ?? '' ) ) return null;
		$out = [];
		foreach ( $rows as $row ) if ( is_array( $row ) ) $out[] = $row;
		return $out;
	}

	/** The bound languages of one primary language. */
	public static function bound_languages_for( string $primary ): array {
		$out = [];
		foreach ( self::bound_languages() as $bound ) {
			if ( self::primary( (string) ( $bound['language_code'] ?? '' ) ) === $primary ) $out[] = $bound;
		}
		return $out;
	}

	/** One snapshot row by id, or null. */
	public static function item_by_id( int $id ): ?array {
		if ( $id < 1 || ! self::ready() ) return null;
		$db = self::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id = %d', [ self::tables( $db )['items'], $id ] ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** The snapshot row of one bound language, creating it when absent. */
	public static function ensure_item( array $bound ): ?array {
		if ( ! self::ready() ) return null;
		// Known limit: the item key is (binding, primary language), so two
		// tags sharing a primary (pt-br, pt-pt) would share one item row.
		// The seeded languages are primary-only.
		$primary = self::primary( (string) ( $bound['language_code'] ?? '' ) );
		if ( '' === $primary ) return null;
		$db = self::db();
		$existing = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE binding_id = %d AND language_code = %s', [ self::tables( $db )['items'], (int) $bound['binding_id'], $primary ] ), ARRAY_A );
		if ( is_array( $existing ) ) {
			// A rebind keeps the row but never the old branch's live facts or
			// working text: they belong to the branch that was bound before.
			if ( (string) ( $existing['branch_id'] ?? '' ) !== (string) ( $bound['branch_id'] ?? '' )
				|| (int) ( $existing['source_track_id'] ?? 0 ) !== (int) ( $bound['source_track_id'] ?? 0 ) ) {
				self::close_current_version( (int) $existing['id'], self::now() );
				self::cache_clear( (int) $existing['id'] );
				self::update_item( (int) $existing['id'], [
					'branch_id' => (string) ( $bound['branch_id'] ?? '' ),
					'source_track_id' => (int) ( $bound['source_track_id'] ?? 0 ),
					'course_id' => (int) ( $bound['course_id'] ?? 0 ),
					'entity_type' => (string) ( $bound['entity_type'] ?? '' ),
					'entity_id' => (int) ( $bound['entity_id'] ?? 0 ),
					'timeline_group' => (string) ( $bound['timeline_group'] ?? '' ),
					'live_mode' => null, 'live_version_id' => null, 'live_artifact_id' => null,
					'live_revision_id' => null, 'live_pandrator_revision' => null, 'live_content_hash' => '',
					'withdrawn_artifact_id' => null, 'working_json' => null,
					'revision' => (int) ( $existing['revision'] ?? 0 ) + 1,
				] );
				return self::item_by_id( (int) $existing['id'] ) ?? $existing;
			}
			return $existing;
		}
		$titles = self::resolve_titles( $bound );
		$now = self::now();
		$inserted = $db->insert( self::tables( $db )['items'], [
			'binding_id' => (int) $bound['binding_id'],
			'language_code' => $primary,
			'network_language' => (string) ( $bound['language_code'] ?? $primary ),
			'branch_id' => (string) ( $bound['branch_id'] ?? '' ),
			'source_track_id' => (int) ( $bound['source_track_id'] ?? 0 ),
			'course_id' => (int) ( $bound['course_id'] ?? 0 ),
			'entity_type' => (string) ( $bound['entity_type'] ?? '' ),
			'entity_id' => (int) ( $bound['entity_id'] ?? 0 ),
			'timeline_group' => (string) ( $bound['timeline_group'] ?? '' ),
			'session_id' => $titles['session_id'],
			'source_title' => $titles['source_title'],
			'course_title' => $titles['course_title'],
			'session_title' => $titles['session_title'],
			'source_hash' => (string) ( $bound['binding_source_hash'] ?? '' ),
			'revision' => 0,
			'created_at' => $now,
			'updated_at' => $now,
		] );
		if ( false === $inserted ) return null;
		return self::item_by_id( (int) $db->insert_id );
	}

	/**
	 * Update one snapshot row only when its revision is still the expected
	 * one, raising it in the same statement: 0 rows means another write
	 * landed first (fix 7).
	 */
	public static function update_item_if_revision( int $id, int $expected_revision, array $data, bool $bump = true ): bool {
		if ( $id < 1 ) return false;
		if ( $bump ) $data['revision'] = $expected_revision + 1;
		$data['updated_at'] = self::now();
		$db = self::db();
		$result = $db->update( self::tables( $db )['items'], $data, [ 'id' => $id, 'revision' => $expected_revision ] );
		return (bool) $result && '' === (string) ( $db->last_error ?? '' );
	}

	/** Update one snapshot row, stamping its update time. */
	public static function update_item( int $id, array $data ): bool {
		if ( $id < 1 ) return false;
		$data['updated_at'] = self::now();
		$db = self::db();
		$result = $db->update( self::tables( $db )['items'], $data, [ 'id' => $id ] );
		return false !== $result && '' === (string) ( $db->last_error ?? '' );
	}

	/** The English titles and session of one bound entity, from the LMS rows. */
	private static function resolve_titles( array $bound ): array {
		$db = self::db();
		$out = [ 'session_id' => 0, 'source_title' => '', 'course_title' => '', 'session_title' => '' ];
		$course = $db->get_row( $db->prepare( 'SELECT id,title FROM %i WHERE id = %d', [ $db->prefix . 'iarf_lms_courses', (int) ( $bound['course_id'] ?? 0 ) ] ), ARRAY_A );
		if ( is_array( $course ) ) $out['course_title'] = (string) ( $course['title'] ?? '' );
		$entity_type = (string) ( $bound['entity_type'] ?? '' );
		$entity_id = (int) ( $bound['entity_id'] ?? 0 );
		$syllabus_row = null;
		if ( 'syllabus' === $entity_type ) {
			$syllabus_row = $db->get_row( $db->prepare( 'SELECT id,course_id,parent_id,title FROM %i WHERE id = %d', [ $db->prefix . 'iarf_lms_syllabus', $entity_id ] ), ARRAY_A );
		} elseif ( 'attachment' === $entity_type ) {
			$attachment = $db->get_row( $db->prepare( 'SELECT id,course_id,syllabus_id,custom_title,original_filename FROM %i WHERE id = %d', [ $db->prefix . 'iarf_lms_attachments', $entity_id ] ), ARRAY_A );
			if ( is_array( $attachment ) ) {
				$title = trim( (string) ( $attachment['custom_title'] ?? '' ) );
				$out['source_title'] = '' !== $title ? $title : (string) ( $attachment['original_filename'] ?? '' );
				$syllabus_id = (int) ( $attachment['syllabus_id'] ?? 0 );
				if ( $syllabus_id > 0 ) {
					$syllabus_row = $db->get_row( $db->prepare( 'SELECT id,course_id,parent_id,title FROM %i WHERE id = %d', [ $db->prefix . 'iarf_lms_syllabus', $syllabus_id ] ), ARRAY_A );
				}
			}
		}
		if ( 'course' === $entity_type ) $out['source_title'] = $out['course_title'];
		if ( is_array( $syllabus_row ) ) {
			$parent = (int) ( $syllabus_row['parent_id'] ?? 0 );
			$out['session_id'] = $parent > 0 ? $parent : (int) ( $syllabus_row['id'] ?? 0 );
			if ( 'syllabus' === $entity_type ) $out['source_title'] = (string) ( $syllabus_row['title'] ?? '' );
			if ( $out['session_id'] > 0 && $out['session_id'] !== (int) ( $syllabus_row['id'] ?? 0 ) ) {
				$top = $db->get_row( $db->prepare( 'SELECT id,title FROM %i WHERE id = %d', [ $db->prefix . 'iarf_lms_syllabus', $out['session_id'] ] ), ARRAY_A );
				if ( is_array( $top ) ) $out['session_title'] = (string) ( $top['title'] ?? '' );
			} else {
				$out['session_title'] = (string) ( $syllabus_row['title'] ?? $out['source_title'] );
			}
		}
		if ( '' === $out['source_title'] ) $out['source_title'] = $out['course_title'];
		return $out;
	}

	/** The current (unreplaced) version row of one item, or null. */
	public static function current_version( int $item_id ): ?array {
		if ( $item_id < 1 || ! self::ready() ) return null;
		$db = self::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE item_id = %d AND replaced_at IS NULL ORDER BY id DESC LIMIT 1', [ self::tables( $db )['versions'], $item_id ] ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** One version row of one item by id, or null. */
	public static function version_by_id( int $item_id, int $version_id ): ?array {
		if ( $item_id < 1 || $version_id < 1 || ! self::ready() ) return null;
		$db = self::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE item_id = %d AND id = %d', [ self::tables( $db )['versions'], $item_id, $version_id ] ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** An item's versions, newest first, at most 50. */
	public static function versions_of( int $item_id ): array {
		if ( $item_id < 1 || ! self::ready() ) return [];
		$db = self::db();
		$rows = $db->get_results( $db->prepare( 'SELECT * FROM %i WHERE item_id = %d ORDER BY id DESC LIMIT 50', [ self::tables( $db )['versions'], $item_id ] ), ARRAY_A );
		return is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : [];
	}

	/** The version row recording one Pandrator head artifact, or null. */
	public static function version_by_head( string $branch_id, ?string $artifact_id ): ?array {
		if ( '' === $branch_id || null === $artifact_id || '' === $artifact_id || ! self::ready() ) return null;
		$db = self::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE branch_id = %s AND head_artifact_id = %s ORDER BY id DESC LIMIT 1', [ self::tables( $db )['versions'], $branch_id, $artifact_id ] ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** Close an item's open version (mark it replaced), if any. */
	public static function close_current_version( int $item_id, string $at ): void {
		$current = self::current_version( $item_id );
		if ( null === $current ) return;
		$db = self::db();
		$db->update( self::tables( $db )['versions'], [ 'replaced_at' => $at, 'updated_at' => $at ], [ 'id' => (int) $current['id'] ] );
	}

	/**
	 * Append one version of an item's live text.
	 *
	 * @param array<string,mixed> $facts mode, written_by, accepted_by, accepted_at, accepted_via, published_by, worker, machine_check (array|null)
	 * @param array<string,mixed> $head  Pandrator head (artifact_id, revision_id, revision, content_hash, created_at, attribution) or []
	 * @param array<string,string>|null $passages Passage key to live text, when known.
	 * @param array<string,string>|null $english_hashes Passage key to English fingerprint.
	 */
	public static function insert_version( array $item, array $facts, array $head, ?array $passages, ?array $english_hashes ): ?array {
		if ( ! self::ready() ) return null;
		$db = self::db();
		$now = self::now();
		$published_at = self::mysql_time( $head['created_at'] ?? null ) ?? $now;
		$inserted = $db->insert( self::tables( $db )['versions'], [
			'item_id' => (int) $item['id'],
			'binding_id' => (int) $item['binding_id'],
			'language_code' => (string) $item['language_code'],
			'branch_id' => (string) $item['branch_id'],
			'source_track_id' => (int) $item['source_track_id'],
			'mode' => (string) ( $facts['mode'] ?? 'model' ),
			'written_by' => isset( $facts['written_by'] ) ? (int) $facts['written_by'] : null,
			'accepted_by' => isset( $facts['accepted_by'] ) ? (int) $facts['accepted_by'] : null,
			'accepted_at' => $facts['accepted_at'] ?? null,
			'accepted_via' => $facts['accepted_via'] ?? null,
			'published_by' => isset( $facts['published_by'] ) ? (int) $facts['published_by'] : null,
			'worker' => $facts['worker'] ?? null,
			'machine_check_json' => ! empty( $facts['machine_check'] ) && is_array( $facts['machine_check'] ) ? wp_json_encode( $facts['machine_check'] ) : null,
			'source_hash' => (string) ( $item['source_hash'] ?? '' ),
			'head_artifact_id' => isset( $head['artifact_id'] ) && '' !== (string) $head['artifact_id'] ? (string) $head['artifact_id'] : null,
			'head_revision_id' => $head['revision_id'] ?? null,
			'pandrator_revision' => isset( $head['revision'] ) && null !== $head['revision'] ? (int) $head['revision'] : null,
			'passages_json' => null !== $passages ? wp_json_encode( $passages ) : null,
			'english_hashes_json' => null !== $english_hashes ? wp_json_encode( $english_hashes ) : null,
			'attribution_json' => isset( $head['attribution'] ) && is_array( $head['attribution'] ) ? wp_json_encode( $head['attribution'] ) : null,
			'published_at' => $published_at,
			'created_at' => $now,
			'updated_at' => $now,
		] );
		if ( false === $inserted ) return null;
		return self::version_by_id( (int) $item['id'], (int) $db->insert_id );
	}

	/** Update one version row. */
	public static function update_version( int $id, array $data ): bool {
		if ( $id < 1 ) return false;
		$data['updated_at'] = self::now();
		$db = self::db();
		$result = $db->update( self::tables( $db )['versions'], $data, [ 'id' => $id ] );
		return false !== $result && '' === (string) ( $db->last_error ?? '' );
	}

	/** The newest version a person wrote or accepted for one item, or null. */
	public static function newest_person_version( int $item_id ): ?array {
		foreach ( self::versions_of( $item_id ) as $version ) {
			if ( null !== ( $version['written_by'] ?? null ) || null !== ( $version['accepted_by'] ?? null ) ) return $version;
		}
		return null;
	}

	/**
	 * Who a Pandrator head's attribution says wrote and published it (design
	 * section 7, Attribution A), through the account map for heads made in
	 * Pandrator. A write marked as a model's is to_review; everything else
	 * is reviewed.
	 *
	 * @param array<string,int> $account_map Pandrator user id to WordPress user id.
	 * @return array{mode:string,written_by:?int,accepted_by:?int,accepted_at:?string,accepted_via:?string,published_by:?int,worker:?string}
	 */
	/** The recorded id of the Network's own Pandrator token, when the settings recorded it. */
	public static function trusted_token_id(): ?string {
		if ( ! class_exists( 'IARF_Pandrator_Settings', false ) ) {
			$file = dirname( __DIR__ ) . '/integrations/class-pandrator-settings.php';
			if ( is_file( $file ) ) require_once $file;
		}
		if ( ! class_exists( 'IARF_Pandrator_Settings', false ) ) return null;
		$state = IARF_Pandrator_Settings::connection_state();
		return isset( $state['token_id'] ) && is_string( $state['token_id'] ) && '' !== $state['token_id'] ? $state['token_id'] : null;
	}

	public static function attribution_facts( $attribution, array $account_map, $trusted_token_id = false ): array {
		$empty = [ 'mode' => 'model', 'written_by' => null, 'accepted_by' => null, 'accepted_at' => null, 'accepted_via' => null, 'published_by' => null, 'worker' => null ];
		if ( ! is_array( $attribution ) ) return $empty;
		$subject = static function ( $who ) {
			$raw = is_array( $who ) ? (string) ( $who['subject'] ?? '' ) : '';
			return 1 === preg_match( '/^wp-user:([1-9][0-9]*)$/D', $raw, $m ) ? (int) $m[1] : null;
		};
		if ( false === $trusted_token_id ) $trusted_token_id = self::trusted_token_id();
		$actor = is_array( $attribution['actor'] ?? null ) ? $attribution['actor'] : [];
		$actor_user = $account_map[ (string) ( $actor['user_id'] ?? '' ) ] ?? null;
		$on_behalf = is_array( $attribution['on_behalf_of'] ?? null ) ? $attribution['on_behalf_of'] : null;
		// An on_behalf_of assertion is trusted only from the Network's own
		// token (design section 7); another credential's is read as the
		// actor's own act (fix 11).
		if ( null !== $on_behalf && is_string( $trusted_token_id ) && '' !== $trusted_token_id && (string) ( $actor['token_id'] ?? '' ) !== $trusted_token_id ) {
			$on_behalf = null;
		}
		if ( null === $on_behalf ) {
			// A browser save, or the token owner's own write: reviewed.
			return [
				'mode' => 'review',
				'written_by' => null !== $actor_user ? (int) $actor_user : null,
				'accepted_by' => null,
				'accepted_at' => null,
				'accepted_via' => null,
				'published_by' => null !== $actor_user ? (int) $actor_user : null,
				'worker' => null,
			];
		}
		$written_as = (string) ( $on_behalf['written_as'] ?? '' );
		$written_by = 'person' === $written_as ? $subject( $on_behalf ) : null;
		$accepted_by = $subject( is_array( $on_behalf['accepted_by'] ?? null ) ? $on_behalf['accepted_by'] : null );
		if ( 'model' === $written_as ) {
			return [
				'mode' => 'model',
				'written_by' => null,
				'accepted_by' => null,
				'accepted_at' => null,
				'accepted_via' => null,
				'published_by' => $subject( $on_behalf ) ?? ( null !== $actor_user ? (int) $actor_user : null ),
				'worker' => isset( $on_behalf['worker'] ) && is_string( $on_behalf['worker'] ) ? $on_behalf['worker'] : null,
			];
		}
		return [
			'mode' => 'review',
			'written_by' => $written_by,
			'accepted_by' => $accepted_by,
			'accepted_at' => null,
			'accepted_via' => null !== $accepted_by ? 'agent' : null,
			'published_by' => $subject( $on_behalf ) ?? ( null !== $actor_user ? (int) $actor_user : null ),
			'worker' => isset( $on_behalf['worker'] ) && is_string( $on_behalf['worker'] ) ? $on_behalf['worker'] : null,
		];
	}

	/**
	 * Point one snapshot row at a version's live facts.
	 *
	 * @param array<string,mixed>|null $version The live version row, or null for no live text.
	 * @param array<string,mixed> $head The Pandrator head it records, or [].
	 */
	public static function point_item_at_version( array $item, ?array $version, array $head = [] ): void {
		$data = [
			'live_mode' => null !== $version ? (string) $version['mode'] : null,
			'live_version_id' => null !== $version ? (int) $version['id'] : null,
			'live_artifact_id' => $head['artifact_id'] ?? ( $version['head_artifact_id'] ?? null ),
			'live_revision_id' => $head['revision_id'] ?? ( $version['head_revision_id'] ?? null ),
			'live_pandrator_revision' => isset( $head['revision'] ) ? $head['revision'] : ( $version['pandrator_revision'] ?? null ),
			'live_content_hash' => (string) ( $head['content_hash'] ?? ( $item['live_content_hash'] ?? '' ) ),
		];
		self::update_item( (int) $item['id'], $data );
	}

	/**
	 * Refresh snapshot rows from one S1 project read: branch flags, the
	 * source pin, and live facts for heads Pandrator made (or a head moved
	 * to). Returns how many rows changed their live artifact.
	 *
	 * @param array<string,mixed> $project Typed S1 result from the client.
	 * @param list<array<string,mixed>> $bound_languages Bound languages of the project.
	 * @param array<string,int> $account_map
	 */
	public static function refresh_from_project( array $project, array $bound_languages, array $account_map ): int {
		$branches = [];
		foreach ( (array) ( $project['branches'] ?? [] ) as $branch ) {
			if ( is_array( $branch ) && '' !== (string) ( $branch['id'] ?? '' ) ) $branches[ (string) $branch['id'] ] = $branch;
		}
		$changed = 0;
		foreach ( $bound_languages as $bound ) {
			$branch = $branches[ (string) ( $bound['branch_id'] ?? '' ) ] ?? null;
			if ( null === $branch ) continue;
			$item = self::ensure_item( $bound );
			if ( null === $item ) continue;
			$data = [
				'branch_trashed' => ! empty( $branch['trashed_at'] ) ? 1 : 0,
				'source_repinned' => '' !== (string) ( $project['source_content_hash'] ?? '' ) && '' !== (string) ( $bound['source_content_hash'] ?? '' ) && ! hash_equals( (string) $bound['source_content_hash'], (string) $project['source_content_hash'] ) ? 1 : 0,
			];
			$selected = is_array( $branch['selected_translation'] ?? null ) ? $branch['selected_translation'] : null;
			$artifact = null !== $selected ? (string) ( $selected['artifact_id'] ?? '' ) : '';
			if ( '' === $artifact ) {
				// No selected translation: nothing is live.
				if ( null !== ( $item['live_version_id'] ?? null ) || null !== ( $item['live_artifact_id'] ?? null ) ) {
					self::close_current_version( (int) $item['id'], self::now() );
					$data['live_mode'] = null;
					$data['live_version_id'] = null;
					$data['live_artifact_id'] = null;
					$data['live_revision_id'] = null;
					$data['live_pandrator_revision'] = null;
					$data['live_content_hash'] = '';
					$data['revision'] = (int) ( $item['revision'] ?? 0 ) + 1;
					$changed++;
				}
				self::update_item( (int) $item['id'], $data );
				continue;
			}
			if ( (string) ( $item['withdrawn_artifact_id'] ?? '' ) === $artifact ) {
				$data['live_mode'] = null;
				$data['live_version_id'] = null;
				self::update_item( (int) $item['id'], $data );
				continue;
			}
			if ( (string) ( $item['live_artifact_id'] ?? '' ) !== $artifact ) {
				$version = self::version_by_head( (string) $bound['branch_id'], $artifact );
				if ( null === $version ) {
					$attribution = is_array( $selected['attribution'] ?? null ) ? $selected['attribution'] : null;
					// S1's selected_translation carries no attribution of its
					// own in the recorded shape; the head's attribution is
					// read from S2. Until then the head is a model's.
					$facts = null !== $attribution ? self::attribution_facts( $attribution, $account_map ) : [ 'mode' => 'model', 'written_by' => null, 'accepted_by' => null, 'accepted_at' => null, 'accepted_via' => null, 'published_by' => null, 'worker' => null ];
					self::close_current_version( (int) $item['id'], self::now() );
					$version = self::insert_version( $item, $facts, $selected, null, null );
				} else {
					self::close_current_version( (int) $item['id'], self::now() );
					// Re-open the row that records this head.
					self::update_version( (int) $version['id'], [ 'replaced_at' => null ] );
					$version['replaced_at'] = null;
				}
				if ( null !== $version ) {
					self::point_item_at_version( $item, $version, $selected );
					$data['revision'] = (int) ( $item['revision'] ?? 0 ) + 1;
					$changed++;
				}
			}
			self::update_item( (int) $item['id'], $data );
		}
		return $changed;
	}

	/** The passage cache row of one item, or null. */
	public static function cache_get( int $item_id ): ?array {
		if ( $item_id < 1 || ! self::ready() ) return null;
		$db = self::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE item_id = %d', [ self::tables( $db )['cache'], $item_id ] ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** A cache row as a typed S2 document (head, source, passages). */
	public static function cache_doc( ?array $cache ): ?array {
		if ( null === $cache ) return null;
		return [
			'head' => [
				'artifact_id' => (string) ( $cache['head_artifact_id'] ?? '' ),
				'revision_id' => $cache['head_revision_id'] ?? null,
				'revision' => isset( $cache['head_revision'] ) && null !== $cache['head_revision'] ? (int) $cache['head_revision'] : null,
				'content_hash' => (string) ( $cache['head_content_hash'] ?? '' ),
				'composition_hash' => $cache['head_composition_hash'] ?? null,
				'created_at' => self::iso( $cache['head_created_at'] ?? null ),
				'attribution' => self::decode_map( $cache['head_attribution_json'] ?? null, [] ) ?: null,
			],
			'source' => [
				'artifact_id' => (string) ( $cache['source_artifact_id'] ?? '' ),
				'content_hash' => (string) ( $cache['source_content_hash'] ?? '' ),
			],
			'passages' => self::decode_map( $cache['passages_json'] ?? null, [] ),
		];
	}

	/** Store the passages of one head read, replacing any older cache row. */
	public static function cache_put( array $item, array $doc ): ?array {
		if ( ! self::ready() ) return null;
		$db = self::db();
		$head = is_array( $doc['head'] ?? null ) ? $doc['head'] : [];
		$data = [
			'item_id' => (int) $item['id'],
			'branch_id' => (string) $item['branch_id'],
			'head_artifact_id' => isset( $head['artifact_id'] ) && '' !== (string) $head['artifact_id'] ? (string) $head['artifact_id'] : null,
			'head_revision_id' => $head['revision_id'] ?? null,
			'head_revision' => isset( $head['revision'] ) && null !== $head['revision'] ? (int) $head['revision'] : null,
			'head_content_hash' => (string) ( $head['content_hash'] ?? '' ),
			'head_composition_hash' => $head['composition_hash'] ?? null,
			'head_created_at' => self::mysql_time( $head['created_at'] ?? null ),
			'head_attribution_json' => isset( $head['attribution'] ) && is_array( $head['attribution'] ) ? wp_json_encode( $head['attribution'] ) : null,
			'source_artifact_id' => isset( $doc['source']['artifact_id'] ) ? (string) $doc['source']['artifact_id'] : null,
			'source_content_hash' => (string) ( $doc['source']['content_hash'] ?? '' ),
			'passages_json' => wp_json_encode( array_values( (array) ( $doc['passages'] ?? [] ) ) ),
			'read_at' => self::now(),
			'updated_at' => self::now(),
		];
		$existing = self::cache_get( (int) $item['id'] );
		if ( null !== $existing ) {
			$db->update( self::tables( $db )['cache'], $data, [ 'id' => (int) $existing['id'] ] );
			return self::cache_get( (int) $item['id'] );
		}
		$data['created_at'] = self::now();
		$inserted = $db->insert( self::tables( $db )['cache'], $data );
		return false === $inserted ? null : self::cache_get( (int) $item['id'] );
	}

	/** Clear one item's passage cache (a rebind). */
	public static function cache_clear( int $item_id ): void {
		$existing = self::cache_get( $item_id );
		if ( null === $existing ) return;
		$db = self::db();
		$db->update( self::tables( $db )['cache'], [ 'head_artifact_id' => null, 'head_revision_id' => null, 'head_revision' => null, 'head_content_hash' => '', 'head_attribution_json' => null, 'passages_json' => '[]', 'read_at' => null, 'updated_at' => self::now() ], [ 'id' => (int) $existing['id'] ] );
	}

	/** The contract fingerprint of one English subtitle passage. */
	public static function passage_fingerprint( string $source_text ): string {
		return IARF_Translation_Contract_V1::fingerprint( [ 'format' => 'text', 'text' => $source_text ] );
	}

	/** Passage key to English fingerprint, for a typed S2 passage list. */
	public static function english_fingerprints( array $passages ): array {
		$out = [];
		foreach ( $passages as $passage ) {
			if ( is_array( $passage ) && '' !== (string) ( $passage['id'] ?? '' ) ) $out[ (string) $passage['id'] ] = self::passage_fingerprint( (string) ( $passage['source_text'] ?? '' ) );
		}
		return $out;
	}

	/** The item's source hash: a hash over its English passages in reading order. */
	public static function english_hash( array $passages ): string {
		$context = hash_init( 'sha256' );
		foreach ( $passages as $passage ) {
			if ( ! is_array( $passage ) ) continue;
			$sha = (string) ( $passage['source_sha256'] ?? '' );
			if ( '' === $sha ) $sha = hash( 'sha256', (string) ( $passage['source_text'] ?? '' ) );
			hash_update( $context, (string) ( $passage['id'] ?? '' ) . "\0" . $sha . "\n" );
		}
		return hash_final( $context );
	}

	/**
	 * Point a snapshot row at the head of one S2 read: fill or create its
	 * version row from the head's attribution, and refresh the source hash
	 * and changed flag. Returns the refreshed snapshot row.
	 *
	 * @param array<string,mixed> $item Snapshot row.
	 * @param array<string,mixed> $doc Typed S2 document (head, source, passages).
	 * @param array<string,int> $account_map
	 */
	public static function sync_from_doc( array $item, array $doc, array $account_map ): ?array {
		if ( ! self::ready() ) return null;
		$passages = array_values( array_filter( (array) ( $doc['passages'] ?? [] ), 'is_array' ) );
		$head = is_array( $doc['head'] ?? null ) ? $doc['head'] : [];
		$artifact = (string) ( $head['artifact_id'] ?? '' );
		$fingerprints = self::english_fingerprints( $passages );
		$live_texts = [];
		foreach ( $passages as $passage ) $live_texts[ (string) $passage['id'] ] = (string) ( $passage['text'] ?? '' );
		$hash = self::english_hash( $passages );
		$version = '' !== $artifact ? self::version_by_head( (string) $item['branch_id'], $artifact ) : null;
		if ( null !== $version ) {
			$updates = [];
			if ( empty( $version['passages_json'] ) ) {
				$updates['passages_json'] = wp_json_encode( $live_texts );
				$updates['english_hashes_json'] = wp_json_encode( $fingerprints );
				$updates['source_hash'] = $hash;
			}
			if ( empty( $version['attribution_json'] ) && is_array( $head['attribution'] ?? null ) ) {
				// A confirmation already recorded on this version is never erased by sync (fix 9).
				if ( empty( $version['accepted_by'] ) ) {
					$facts = self::attribution_facts( $head['attribution'], $account_map );
					$updates['mode'] = $facts['mode'];
					$updates['written_by'] = $facts['written_by'];
					$updates['accepted_by'] = $facts['accepted_by'];
					$updates['accepted_at'] = null !== $facts['accepted_by'] ? self::mysql_time( $head['created_at'] ?? null ) : null;
					$updates['accepted_via'] = $facts['accepted_via'];
					$updates['published_by'] = $facts['published_by'];
					$updates['worker'] = $facts['worker'];
				}
				$updates['attribution_json'] = wp_json_encode( $head['attribution'] );
			}
			if ( null !== ( $version['replaced_at'] ?? null ) ) $updates['replaced_at'] = null;
			if ( [] !== $updates ) {
				self::update_version( (int) $version['id'], $updates );
				$version = array_merge( $version, $updates );
			}
		} else {
			$facts = self::attribution_facts( is_array( $head['attribution'] ?? null ) ? $head['attribution'] : null, $account_map );
			if ( null !== $facts['accepted_by'] && null === $facts['accepted_at'] ) $facts['accepted_at'] = self::mysql_time( $head['created_at'] ?? null );
			self::close_current_version( (int) $item['id'], self::now() );
			$with_hash = array_merge( $item, [ 'source_hash' => $hash ] );
			$version = self::insert_version( $with_hash, $facts, $head, $live_texts, $fingerprints );
		}
		$recorded = self::decode_map( $version['english_hashes_json'] ?? null, [] );
		$changed = false;
		foreach ( $recorded as $key => $fp ) {
			if ( isset( $fingerprints[ $key ] ) && is_string( $fp ) && ! hash_equals( $fp, $fingerprints[ $key ] ) ) { $changed = true; break; }
		}
		$withdrawn = '' !== $artifact && (string) ( $item['withdrawn_artifact_id'] ?? '' ) === $artifact;
		$bumped = (string) ( $item['live_artifact_id'] ?? '' ) !== $artifact;
		$data = [
			'source_hash' => $hash,
			'source_changed_flag' => $changed ? 1 : 0,
			'live_mode' => $withdrawn || null === $version ? null : (string) $version['mode'],
			'live_version_id' => $withdrawn || null === $version ? null : (int) $version['id'],
			'live_artifact_id' => '' !== $artifact ? $artifact : ( $item['live_artifact_id'] ?? null ),
			'live_revision_id' => $head['revision_id'] ?? ( $item['live_revision_id'] ?? null ),
			'live_pandrator_revision' => isset( $head['revision'] ) && null !== $head['revision'] ? (int) $head['revision'] : ( $item['live_pandrator_revision'] ?? null ),
			'live_content_hash' => (string) ( $head['content_hash'] ?? ( $item['live_content_hash'] ?? '' ) ),
		];
		if ( $bumped ) $data['revision'] = (int) ( $item['revision'] ?? 0 ) + 1;
		self::update_item( (int) $item['id'], $data );
		return self::item_by_id( (int) $item['id'] );
	}

	/** Insert one outbox entry and return its stored row. */
	public static function outbox_insert( array $data ): ?array {
		if ( ! self::ready() ) return null;
		$db = self::db();
		$now = self::now();
		$data += [ 'created_at' => $now, 'updated_at' => $now, 'state' => 'waiting', 'attempts' => 0 ];
		$inserted = $db->insert( self::tables( $db )['outbox'], $data );
		if ( false === $inserted ) return null;
		return self::outbox_entry( (int) $db->insert_id );
	}

	/** One outbox entry by id, or null. */
	public static function outbox_entry( int $id ): ?array {
		if ( $id < 1 || ! self::ready() ) return null;
		$db = self::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id = %d', [ self::tables( $db )['outbox'], $id ] ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** The earliest waiting or sending entry of one item, or null. */
	public static function outbox_waiting_for_item( int $item_id ): ?array {
		if ( $item_id < 1 || ! self::ready() ) return null;
		$db = self::db();
		$row = $db->get_row( $db->prepare( "SELECT * FROM %i WHERE item_id = %d AND state IN ('waiting', 'sending') ORDER BY id ASC LIMIT 1", [ self::tables( $db )['outbox'], $item_id ] ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** Whether an earlier entry for the same branch still waits or is sending. */
	public static function outbox_branch_blocked( string $branch_id, int $before_id ): bool {
		foreach ( self::outbox_entries( [ 'waiting', 'sending' ] ) as $entry ) {
			if ( (string) ( $entry['branch_id'] ?? '' ) === $branch_id && (int) ( $entry['id'] ?? 0 ) < $before_id ) return true;
		}
		return false;
	}

	/** Outbox entries in the given states, in id order. */
	public static function outbox_entries( array $states ): array {
		if ( ! self::ready() || [] === $states ) return [];
		$db = self::db();
		$slots = implode( ',', array_fill( 0, count( $states ), '%s' ) );
		$rows = $db->get_results( $db->prepare( "SELECT * FROM %i WHERE state IN ($slots) ORDER BY id ASC", array_merge( [ self::tables( $db )['outbox'] ], $states ) ), ARRAY_A );
		return is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : [];
	}

	/** Claim a waiting entry for sending, in one conditional update. */
	public static function outbox_claim( int $id ): ?array {
		$entry = self::outbox_entry( $id );
		if ( null === $entry || 'waiting' !== (string) ( $entry['state'] ?? '' ) ) return null;
		$db = self::db();
		$now = self::now();
		$result = $db->update( self::tables( $db )['outbox'], [
			'state' => 'sending',
			'attempts' => (int) ( $entry['attempts'] ?? 0 ) + 1,
			'sent_at' => $now,
			'updated_at' => $now,
		], [ 'id' => $id, 'state' => 'waiting' ] );
		if ( ! $result ) return null;
		return self::outbox_entry( $id );
	}

	/** Finish an entry in a terminal state (done, returned, failed), only from the state the caller holds. */
	public static function outbox_finish( int $id, string $state, array $data = [], string $expected_state = 'sending' ): bool {
		$db = self::db();
		$data['state'] = $state;
		$data['finished_at'] = self::now();
		$data['updated_at'] = self::now();
		$result = $db->update( self::tables( $db )['outbox'], $data, [ 'id' => $id, 'state' => $expected_state ] );
		return (bool) $result;
	}

	/** Move sending entries whose claim is older than ten minutes back to waiting. */
	public static function outbox_reclaim_stale(): int {
		$db = self::db();
		$now = self::now();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - 600 );
		$result = $db->query( $db->prepare( "UPDATE %i SET state = 'waiting', sent_at = NULL, updated_at = %s WHERE state = 'sending' AND sent_at < %s", [ self::tables( $db )['outbox'], $now, $cutoff ] ) );
		return is_int( $result ) ? $result : 0;
	}

	/** Put a claimed entry back to waiting for its next attempt, only from the state the caller holds. */
	/** A waiting entry whose project probe failed: it waits until the given time and counts one try. Returns its tries so far. */
	public static function outbox_note_probe( int $id, string $next_attempt_at, string $error_code ): int {
		$entry = self::outbox_entry( $id );
		if ( null === $entry ) return 0;
		$tries = (int) ( $entry['attempts'] ?? 0 ) + 1;
		$db = self::db();
		$db->update( self::tables( $db )['outbox'], [ 'attempts' => $tries, 'next_attempt_at' => $next_attempt_at, 'last_error_code' => $error_code, 'updated_at' => self::now() ], [ 'id' => $id, 'state' => 'waiting' ] );
		return $tries;
	}

	public static function outbox_reschedule( int $id, ?string $next_attempt_at, string $error_code, string $expected_state = 'sending' ): void {
		$db = self::db();
		$db->update( self::tables( $db )['outbox'], [
			'state' => 'waiting',
			'next_attempt_at' => $next_attempt_at,
			'last_error_code' => $error_code,
			'updated_at' => self::now(),
		], [ 'id' => $id, 'state' => $expected_state ] );
	}

	/** Clear one entry's next-attempt time, so a staff retry sends it at once. */
	public static function outbox_clear_schedule( int $id ): void {
		$db = self::db();
		$db->update( self::tables( $db )['outbox'], [ 'next_attempt_at' => null, 'updated_at' => self::now() ], [ 'id' => $id ] );
	}

	/** Cancel a waiting entry in one conditional update (the take_back side of the claim race). */
	public static function outbox_cancel( int $id ): bool {
		$db = self::db();
		$result = $db->update( self::tables( $db )['outbox'], [
			'state' => 'cancelled',
			'finished_at' => self::now(),
			'updated_at' => self::now(),
		], [ 'id' => $id, 'state' => 'waiting' ] );
		return (bool) $result;
	}

	/* ---- Subtitle imports (TR-63a3): one row per branch head to land ---- */

	/** One import row by id, or null. */
	public static function import_entry( int $id ): ?array {
		if ( $id < 1 || ! self::imports_ready() ) return null;
		$db = self::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id = %d', [ self::tables( $db )['imports'], $id ] ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** The import row of one binding, language, branch and head, or null. */
	public static function import_by_binding_head( int $binding_id, string $language_code, string $branch_id, string $head_artifact_id ): ?array {
		if ( $binding_id < 1 || '' === $language_code || '' === $branch_id || '' === $head_artifact_id || ! self::imports_ready() ) return null;
		$db = self::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE binding_id = %d AND language_code = %s AND branch_id = %s AND expected_head_artifact_id = %s', [ self::tables( $db )['imports'], $binding_id, $language_code, $branch_id, $head_artifact_id ] ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Queue one import for a branch head, or return the row already queued
	 * for it under this binding: exactly one import per head per binding,
	 * however often an outcome replays. A fetch after unbind and rebind
	 * (a new binding row) makes a fresh row.
	 */
	public static function queue_import( array $data ): ?array {
		if ( ! self::imports_ready() ) return null;
		$binding_id = (int) ( $data['binding_id'] ?? 0 );
		$language_code = (string) ( $data['language_code'] ?? '' );
		$branch_id = (string) ( $data['branch_id'] ?? '' );
		$head = (string) ( $data['expected_head_artifact_id'] ?? '' );
		if ( $binding_id < 1 || '' === $language_code || '' === $branch_id || '' === $head ) return null;
		$existing = self::import_by_binding_head( $binding_id, $language_code, $branch_id, $head );
		if ( null !== $existing ) return $existing;
		$now = self::now();
		$data += [
			'created_at' => $now, 'updated_at' => $now, 'state' => 'waiting', 'attempts' => 0,
			'preview_key' => self::uuid(), 'execute_key' => self::uuid(),
			'operation_id' => null, 'preview_digest' => null, 'error_code' => '', 'last_error_code' => '', 'error_json' => null,
			'next_attempt_at' => null, 'artifact_id' => null, 'artifact_sha256' => '',
			'source_translation_revision' => null, 'library_version_id' => null, 'library_hash' => '',
			'track_id' => null, 'content_revision' => null, 'result_json' => null, 'imported_at' => null,
			'origin' => 'application', 'outbox_entry_id' => null, 'actor_user_id' => 0,
		];
		$db = self::db();
		$inserted = $db->insert( self::tables( $db )['imports'], $data );
		if ( false === $inserted ) {
			// A racing queue lost the unique key: its row is the one queue.
			return self::import_by_binding_head( $binding_id, $language_code, $branch_id, $head );
		}
		return self::import_entry( (int) $db->insert_id );
	}

	/** Import rows in the given states, in id order. */
	public static function import_entries( array $states ): array {
		if ( ! self::imports_ready() || [] === $states ) return [];
		$db = self::db();
		$slots = implode( ',', array_fill( 0, count( $states ), '%s' ) );
		$rows = $db->get_results( $db->prepare( "SELECT * FROM %i WHERE state IN ($slots) ORDER BY id ASC", array_merge( [ self::tables( $db )['imports'] ], $states ) ), ARRAY_A );
		return is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : [];
	}

	/** Claim a waiting import for this attempt, in one conditional update. */
	public static function import_claim( int $id ): ?array {
		$entry = self::import_entry( $id );
		if ( null === $entry || 'waiting' !== (string) ( $entry['state'] ?? '' ) ) return null;
		$db = self::db();
		$now = self::now();
		$result = $db->update( self::tables( $db )['imports'], [
			'state' => 'running',
			'attempts' => (int) ( $entry['attempts'] ?? 0 ) + 1,
			'updated_at' => $now,
		], [ 'id' => $id, 'state' => 'waiting' ] );
		if ( ! $result ) return null;
		return self::import_entry( $id );
	}

	/** Finish an import in a terminal state, only from the state the caller holds. */
	public static function import_finish( int $id, string $state, array $data = [], string $expected_state = 'running' ): bool {
		$db = self::db();
		$data['state'] = $state;
		$data['updated_at'] = self::now();
		$result = $db->update( self::tables( $db )['imports'], $data, [ 'id' => $id, 'state' => $expected_state ] );
		return (bool) $result;
	}

	/** Update one import row, only from the expected state when one is named. */
	public static function import_update( int $id, array $data, ?string $expected_state = 'running' ): bool {
		if ( $id < 1 ) return false;
		$data['updated_at'] = self::now();
		$db = self::db();
		$where = [ 'id' => $id ];
		if ( null !== $expected_state ) $where['state'] = $expected_state;
		$result = $db->update( self::tables( $db )['imports'], $data, $where );
		return false !== $result && '' === (string) ( $db->last_error ?? '' );
	}

	/** Put a running import back to waiting for its next attempt, only from the state the caller holds. */
	public static function import_reschedule( int $id, ?string $next_attempt_at, string $error_code, string $expected_state = 'running' ): void {
		$db = self::db();
		$db->update( self::tables( $db )['imports'], [
			'state' => 'waiting',
			'next_attempt_at' => $next_attempt_at,
			'error_code' => $error_code,
			'last_error_code' => $error_code,
			'updated_at' => self::now(),
		], [ 'id' => $id, 'state' => $expected_state ] );
	}

	/** Move running imports whose claim is older than the given age back to waiting. */
	public static function import_reclaim_stale( int $age_seconds = 900 ): int {
		if ( ! self::imports_ready() ) return 0;
		$db = self::db();
		$now = self::now();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 0, $age_seconds ) );
		$result = $db->query( $db->prepare( "UPDATE %i SET state = 'waiting', updated_at = %s WHERE state = 'running' AND updated_at <= %s", [ self::tables( $db )['imports'], $now, $cutoff ] ) );
		return is_int( $result ) ? $result : 0;
	}

	/** Whether a running import's claim is stale (updated_at at least 15 minutes old). */
	public static function import_claim_stale( array $entry, int $age_seconds = 900 ): bool {
		if ( 'running' !== (string) ( $entry['state'] ?? '' ) ) return false;
		$updated = isset( $entry['updated_at'] ) && is_string( $entry['updated_at'] ) && '' !== $entry['updated_at'] ? strtotime( $entry['updated_at'] . ' UTC' ) : false;
		return false !== $updated && $updated <= time() - max( 0, $age_seconds );
	}

	/** Whether a newer import row exists for one binding and language. */
	public static function import_newer_exists( int $binding_id, string $language_code, int $after_id ): bool {
		foreach ( self::import_entries( [ 'waiting', 'running', 'done', 'held', 'failed' ] ) as $entry ) {
			if ( (int) ( $entry['id'] ?? 0 ) > $after_id
				&& (int) ( $entry['binding_id'] ?? 0 ) === $binding_id
				&& (string) ( $entry['language_code'] ?? '' ) === $language_code ) return true;
		}
		return false;
	}

	/** Requeue a held, failed or stale-running import for a fresh attempt (a staff fetch). */
	public static function import_requeue( int $id ): ?array {
		$entry = self::import_entry( $id );
		if ( null === $entry ) return null;
		if ( in_array( (string) ( $entry['state'] ?? '' ), [ 'waiting', 'done', 'superseded' ], true ) ) return $entry;
		if ( 'running' === (string) ( $entry['state'] ?? '' ) && ! self::import_claim_stale( $entry ) ) return $entry;
		$db = self::db();
		$result = $db->update( self::tables( $db )['imports'], [
			'state' => 'waiting',
			'next_attempt_at' => null,
			'error_code' => '',
			'error_json' => null,
			'updated_at' => self::now(),
		], 'running' === (string) $entry['state'] && isset( $entry['updated_at'] )
			? [ 'id' => $id, 'state' => 'running', 'updated_at' => (string) $entry['updated_at'] ]
			: [ 'id' => $id, 'state' => (string) $entry['state'] ] );
		if ( ! $result ) return self::import_entry( $id );
		return self::import_entry( $id );
	}

	/** The bound-language row of one binding and Network language tag, or null. */
	public static function bound_language_row( int $binding_id, string $language_code ): ?array {
		foreach ( self::bound_languages() as $bound ) {
			if ( (int) $bound['binding_id'] === $binding_id && (string) $bound['language_code'] === $language_code ) return $bound;
		}
		return null;
	}

	/** Record the last import on one bound language. */
	public static function update_last_import( int $binding_id, string $language_code, array $record ): bool {
		if ( $binding_id < 1 || '' === $language_code ) return false;
		$db = self::db();
		$result = $db->update(
			$db->prefix . 'iarf_lms_pandrator_binding_languages',
			[ 'last_import_json' => wp_json_encode( $record ), 'updated_at' => self::now() ],
			[ 'binding_id' => $binding_id, 'language_code' => $language_code ]
		);
		// A record that matched no language row was not written, whatever
		// the driver reports for a no-op update.
		return is_int( $result ) ? $result >= 1 && '' === (string) ( $db->last_error ?? '' ) : false !== $result && '' === (string) ( $db->last_error ?? '' );
	}

	/** Decode a JSON map column, or the fallback. */
	public static function decode_map( $stored, array $fallback = [] ): array {
		if ( is_array( $stored ) ) return $stored;
		if ( ! is_string( $stored ) || '' === $stored ) return $fallback;
		$decoded = json_decode( $stored, true );
		return is_array( $decoded ) ? $decoded : $fallback;
	}
}
