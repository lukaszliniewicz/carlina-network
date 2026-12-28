<?php
if ( ! defined( 'ABSPATH' ) ) exit;
if ( ! class_exists( 'IARF_Translation_Contract_V1', false ) ) {
	require_once dirname( __DIR__ ) . '/translation-v1/class-translation-contract-v1.php';
}
require_once __DIR__ . '/class-activity-translation-content.php';
require_once __DIR__ . '/class-content-translation-schema.php';
require_once __DIR__ . '/class-translation-language-policy.php';
require_once __DIR__ . '/class-translation-record.php';
// Event text stays owned by the Events module; this class only reads it.
require_once dirname( __DIR__ ) . '/modules/events/calendar/includes/class-iarf-cal-translation-source.php';

/**
 * Calendar event content translations.
 *
 * One row per content key and target language. A recurring series shares one
 * key (`series:<recurrence_id>`) because every occurrence carries the same
 * text; every other event uses `event:<id>`. Runs save model drafts a second
 * model checks; models and people publish, and people also review hand-ins.
 */
final class IARF_Event_Translation_Service {
	private $db;
	private $control;
	private $source;
	/** @var list<string> */
	private array $owned_keys = [];
	private bool $transaction_owned = false;

	public function __construct( $database = null ) {
		global $wpdb;
		$this->db = $database ?? $wpdb;
		$this->control = new IARF_Database_Transaction_Control( $this->db );
		$this->source = new IARF_Cal_Event_Translation_Source( $this->db );
	}

	/** Serialise writes per content key with sorted named locks and one transaction. */
	public function guard( array $keys, callable $callback ) {
		$normalized = [];
		foreach ( $keys as $key ) {
			$key = $this->canonical_key( $key );
			if ( is_wp_error( $key ) ) return $key;
			$normalized[$key] = true;
		}
		$keys = array_keys( $normalized );
		sort( $keys, SORT_STRING );
		if ( count( $keys ) > 100 ) return self::error( 'translation_invalid_keys', 400 );
		if ( $this->transaction_owned ) {
			if ( array_diff( $keys, $this->owned_keys ) || true !== $this->control->transaction_state() ) return self::error( 'translation_transaction_unavailable', 503 );
			try { return $callback(); } catch ( Throwable $error ) { return self::error( 'translation_database_unavailable', 503 ); }
		}
		$locked = [];
		try {
			foreach ( $keys as $key ) {
				if ( ! $this->acquire_lock( $this->lock_name( $key ) ) ) {
					foreach ( $locked as $name ) $this->release_lock( $name );
					return self::error( 'translation_lock_unavailable', 503 );
				}
				$locked[] = $this->lock_name( $key );
			}
			if ( ! $this->transactional_storage() ) return self::error( 'translation_transaction_unavailable', 503 );
			if ( false !== $this->control->transaction_state() ) return self::error( 'translation_transaction_unavailable', 503 );
			[ $started, $active ] = $this->control->run_control_and_observe( 'START TRANSACTION' );
			if ( ! $started || true !== $active ) {
				if ( true === $active ) $this->control->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
				return self::error( 'translation_transaction_unavailable', 503 );
			}
			$this->owned_keys = $keys; $this->transaction_owned = true;
			try {
				try { $result = $callback(); } catch ( Throwable $error ) { $result = self::error( 'translation_database_unavailable', 503 ); }
				if ( is_wp_error( $result ) ) {
					[ $rolled, $idle ] = $this->control->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
					if ( ! $rolled || false !== $idle ) return self::reconcile();
					return $result;
				}
				[ $committed, $idle ] = $this->control->run_control_and_observe( 'COMMIT AND NO CHAIN NO RELEASE' );
				if ( ! $committed || false !== $idle ) {
					if ( true === $idle ) $this->control->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
					return self::reconcile();
				}
				return $result;
			} finally { $this->owned_keys = []; $this->transaction_owned = false; }
		} catch ( Throwable $error ) {
			return self::error( 'translation_database_unavailable', 503 );
		} finally {
			foreach ( array_reverse( $locked ) as $name ) $this->release_lock( $name );
		}
	}

	public function execute( string $action, array $args, int $actor ): array|WP_Error {
		if ( $actor <= 0 || $actor !== (int) get_current_user_id() || ! user_can( $actor, 'manage_options' ) ) return self::error( 'translation_administrator_required', 403 );
		$status = IARF_Content_Translation_Schema::status( $this->db );
		if ( ! $status['ready'] || ! $status['enabled'] ) return self::error( 'event_translations_unavailable', 503 );
		try {
			if ( 'sources' === $action ) return $this->sources( $args );
			if ( ! in_array( $action, [ 'save_draft', 'transition' ], true ) ) return self::error( 'translation_action_invalid', 400 );
			return $this->write( $action, $args, $actor );
		} catch ( InvalidArgumentException|TypeError $error ) {
			return self::error( 'translation_input_invalid', 400 );
		} catch ( Throwable $error ) {
			return self::error( 'translation_database_unavailable', 503 );
		}
	}

	/**
	 * Counts for one target language over upcoming calendar events.
	 *
	 * Population and eligibility are the run's own: the start of the current
	 * UTC day, one unit per content key, and a series provider taken from its
	 * earliest approved occurrence. No SQL approximation of those rules.
	 *
	 * @return array{target_language:string,eligible:int,missing:int,draft:int,published:int,stale:int}|WP_Error
	 */
	public function overview( string $target_language ): array|WP_Error {
		$status = IARF_Content_Translation_Schema::status( $this->db );
		if ( ! $status['ready'] || ! $status['enabled'] ) return self::error( 'event_translations_unavailable', 503 );
		try {
			$target = $this->language( $target_language );
			if ( is_wp_error( $target ) ) return $target;
			$reads = $this->source->upcoming( gmdate( 'Y-m-d 00:00:00' ) );
			$occurrences = [];
			foreach ( $reads['series'] as $row ) {
				$recurrence = trim( (string) ( $row['recurrence_id'] ?? '' ) );
				if ( '' !== $recurrence ) $occurrences[$recurrence][] = $row;
			}
			$providers = [];
			foreach ( $reads['upcoming'] as $row ) {
				$key = $this->key_for_event( $row );
				if ( is_wp_error( $key ) || isset( $providers[$key] ) ) continue;
				if ( str_starts_with( $key, 'series:' ) ) {
					$provider = $this->series_provider( $occurrences[substr( $key, 7 )] ?? [] );
					if ( null === $provider ) continue;
				} else {
					$provider = $row;
				}
				$providers[$key] = $provider;
			}
			$eligible = [];
			foreach ( $providers as $key => $provider ) {
				$admitted = $this->admit_row( $provider, (string) $key );
				if ( null !== $admitted['refusal'] ) continue;
				if ( IARF_Translation_Language_Policy::same( (string) $admitted['snapshot']['source_language'], $target ) ) continue;
				$eligible[(string) $key] = (string) $admitted['snapshot']['source_hash'];
			}
			$counts = [ 'target_language' => $target, 'eligible' => count( $eligible ), 'missing' => 0, 'draft' => 0, 'published' => 0, 'stale' => 0 ];
			$heads  = [];
			foreach ( array_chunk( array_keys( $eligible ), 100 ) as $chunk ) $heads += $this->heads( $chunk, $target, false );
			foreach ( $eligible as $key => $source_hash ) {
				$head      = $heads[$key][$target] ?? null;
				$working   = is_array( $head ) ? ( $head['state']['working'] ?? null ) : null;
				$published = is_array( $head ) ? ( $head['state']['published'] ?? null ) : null;
				if ( ! is_array( $working ) && ! is_array( $published ) ) { $counts['missing']++; continue; }
				$counts[ is_array( $published ) ? 'published' : 'draft' ]++;
				$latest = is_array( $published ) ? $published : $working;
				if ( (string) ( $latest['source_hash'] ?? '' ) !== $source_hash ) $counts['stale']++;
			}
			return $counts;
		} catch ( InvalidArgumentException|TypeError $error ) {
			return self::error( 'translation_input_invalid', 400 );
		} catch ( Throwable $error ) {
			return self::error( 'translation_database_unavailable', 503 );
		}
	}

	/** Current working and published state for one key and language. */
	public function status( string $key, string $target_language ): array|WP_Error {
		$status = IARF_Content_Translation_Schema::status( $this->db );
		if ( ! $status['ready'] || ! $status['enabled'] ) return self::error( 'event_translations_unavailable', 503 );
		try {
			$key = $this->canonical_key( $key );
			if ( is_wp_error( $key ) ) return $key;
			$language = $this->language( $target_language );
			if ( is_wp_error( $language ) ) return $language;
			$heads = $this->heads( [ $key ], $language, false );
			$head = $heads[$key][$language] ?? self::empty_head();
			$source = $this->snapshot_for_key( $key, false, true );
			if ( is_wp_error( $source ) ) return $source;
			return $this->reply( $key, $language, $head, $source );
		} catch ( InvalidArgumentException|TypeError $error ) {
			return self::error( 'translation_input_invalid', 400 );
		} catch ( Throwable $error ) {
			return self::error( 'translation_database_unavailable', 503 );
		}
	}

	/** Every stored target for one key, ordered by language. */
	public function translations_for_key( string $key ): array|WP_Error {
		$status = IARF_Content_Translation_Schema::status( $this->db );
		if ( ! $status['ready'] || ! $status['enabled'] ) return self::error( 'event_translations_unavailable', 503 );
		try {
			$key = $this->canonical_key( $key );
			if ( is_wp_error( $key ) ) return $key;
			$heads = $this->heads( [ $key ], null, false );
			$source = $this->snapshot_for_key( $key, false, true );
			if ( is_wp_error( $source ) ) return $source;
			$items = [];
			foreach ( $heads[$key] ?? [] as $language => $head ) $items[] = $this->reply( $key, (string) $language, $head, $source );
			return [ 'key' => $key, 'event_id' => $source['event_id'], 'source_language' => $source['source_language'], 'source_hash' => $source['source_hash'], 'source_refusal' => $source['source_refusal'] ?? null, 'translations' => $items ];
		} catch ( InvalidArgumentException|TypeError $error ) {
			return self::error( 'translation_input_invalid', 400 );
		} catch ( Throwable $error ) {
			return self::error( 'translation_database_unavailable', 503 );
		}
	}

	/**
	 * Published translations for event rows the caller has already read.
	 *
	 * Serves anonymous public pages: no actor is checked, nothing throws, and
	 * the store is never queried before it is ready and enabled. Language
	 * matching prefers a stored target equal to the requested prefix and
	 * otherwise accepts the one target whose primary subtag matches. The
	 * caller still decides whether a row is publicly indexable.
	 *
	 * @param array<int,array<string,mixed>> $rows      Event rows with id, title, description, status, event_type, recurrence_id, source_type, source_id and content_language.
	 * @param array<int,mixed>               $languages Primary subtags.
	 * @return array<int,array<string,array{title:string,html:string,published_revision:int,published_at:string}>>
	 */
	public function published_for_rows( array $rows, array $languages ): array {
		try {
			$status = IARF_Content_Translation_Schema::status( $this->db );
			if ( ! $status['ready'] || ! $status['enabled'] ) return [];
			$languages = $this->primary_languages( $languages );
			if ( [] === $rows || [] === $languages ) return [];

			$indexed = [];
			foreach ( $rows as $row ) {
				$id = (int) ( $row['id'] ?? 0 );
				if ( $id < 1 ) continue;
				$key = $this->key_for_event( $row );
				if ( is_wp_error( $key ) ) continue;
				$indexed[$id] = [ 'key' => $key, 'row' => $row ];
			}
			if ( [] === $indexed ) return [];

			$heads = [];
			$keys = array_values( array_unique( array_column( $indexed, 'key' ) ) );
			foreach ( array_chunk( $keys, 100 ) as $chunk ) $heads += $this->heads( $chunk, null, false );

			$published = [];
			foreach ( $indexed as $id => $entry ) {
				$snapshot = $this->snapshot_from_row( $entry['row'], $entry['key'], true );
				if ( ! is_array( $snapshot ) || null !== ( $snapshot['source_refusal'] ?? null ) ) continue;
				$source_primary = $this->primary_subtag( (string) ( $snapshot['source_language'] ?? '' ) );
				$targets = array_map( 'strval', array_keys( $heads[$entry['key']] ?? [] ) );
				foreach ( $languages as $language ) {
					// An event is never its own equivalent.
					if ( '' !== $source_primary && $language === $source_primary ) continue;
					$target = $this->match_target_language( $targets, $language );
					if ( null === $target ) continue;
					$head = $heads[$entry['key']][$target] ?? null;
					if ( ! is_array( $head ) ) continue;
					$copy = $head['state']['published'] ?? null;
					if ( ! is_array( $copy ) ) continue;
					if ( (string) ( $copy['source_hash'] ?? '' ) !== (string) ( $snapshot['source_hash'] ?? '' ) ) continue;
					$published[$id][$language] = [
						'title' => (string) ( $copy['title'] ?? '' ),
						'html' => (string) ( $copy['html'] ?? '' ),
						'published_revision' => (int) ( $head['published_revision'] ?? 0 ),
						'published_at' => (string) ( $copy['published_at'] ?? '' ),
					];
				}
			}
			return $published;
		} catch ( Throwable $error ) {
			return [];
		}
	}

	/**
	 * Content keys with a non-null publication in any of these languages.
	 *
	 * One statement over the store, decoded and filtered in PHP, for the sitemap
	 * candidate list; the resolver still re-checks each row's own text.
	 *
	 * @param array<int,mixed> $languages Primary subtags.
	 * @return list<string> Distinct `event:<id>` and `series:<recurrence_id>` keys.
	 */
	public function published_keys( array $languages ): array {
		try {
			$status = IARF_Content_Translation_Schema::status( $this->db );
			if ( ! $status['ready'] || ! $status['enabled'] ) return [];
			$languages = $this->primary_languages( $languages );
			if ( [] === $languages ) return [];
			$sql = $this->prepared( "SELECT source_key,target_language,state_json FROM %i WHERE source_kind='cal_event'", [ $this->table() ] );
			$rows = $this->db->get_results( $sql, ARRAY_A );
			if ( ! is_array( $rows ) || ! $this->clean( $this->db->last_error ?? null ) ) return [];
			$keys = [];
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) continue;
				if ( ! in_array( $this->primary_subtag( (string) ( $row['target_language'] ?? '' ) ), $languages, true ) ) continue;
				try {
					$state = json_decode( (string) ( $row['state_json'] ?? '' ), true, 64, JSON_THROW_ON_ERROR );
				} catch ( Throwable $error ) {
					continue;
				}
				if ( ! is_array( $state ) || ! is_array( $state['published'] ?? null ) ) continue;
				$key = (string) ( $row['source_key'] ?? '' );
				if ( is_wp_error( $this->canonical_key( $key ) ) ) continue;
				$keys[$key] = true;
			}
			return array_keys( $keys );
		} catch ( Throwable $error ) {
			return [];
		}
	}

	/** The canonical content key for an event row. */
	public function key_for_event( array $row ): string|WP_Error {		$id = (int) ( $row['id'] ?? 0 );
		if ( $id < 1 ) return self::error( 'event_source_not_found', 404 );
		$recurrence = trim( (string) ( $row['recurrence_id'] ?? '' ) );
		if ( '' !== $recurrence ) {
			if ( 1 !== preg_match( '/^[a-zA-Z0-9-]{1,36}$/D', $recurrence ) ) return self::error( 'event_source_not_found', 404 );
			return 'series:' . $recurrence;
		}
		return 'event:' . $id;
	}

	/** @return array<int,string> Resolvable content keys for the given event ids. */
	public function key_map( array $event_ids ): array {
		try {
			$ids = [];
			foreach ( $event_ids as $id ) if ( is_int( $id ) && $id > 0 ) $ids[] = $id;
			if ( [] === $ids ) return [];
			$map = [];
			foreach ( $this->event_rows( array_values( array_unique( $ids ) ), false ) as $id => $row ) {
				$key = $this->key_for_event( $row );
				if ( ! is_wp_error( $key ) ) $map[$id] = $key;
			}
			return $map;
		} catch ( Throwable $error ) {
			return [];
		}
	}

	/** Remove the translation rows of one deleted event, honouring the series rule. */
	public function delete_for_event( int $event_id ): void {
		try {
			$row = $this->source->row( $event_id, false );
			if ( null === $row ) return;
			$key = $this->key_for_event( $row );
			if ( is_wp_error( $key ) ) return;
			if ( str_starts_with( $key, 'series:' ) ) {
				if ( $this->source->other_occurrences( (string) $row['recurrence_id'], $event_id ) > 0 ) return;
			}
			$this->delete_key( $key );
		} catch ( Throwable $error ) {
			// Cleanup never fails the native delete; orphan rows are inert.
		}
	}

	/** Remove the translation rows of a deleted recurring series. */
	public function delete_for_series( string $recurrence_id ): void {
		$recurrence_id = trim( $recurrence_id );
		if ( '' === $recurrence_id || 1 !== preg_match( '/^[a-zA-Z0-9-]{1,36}$/D', $recurrence_id ) ) return;
		try { $this->delete_key( 'series:' . $recurrence_id ); } catch ( Throwable $error ) {}
	}

	/** Remove every stored target for one canonical key. */
	public function delete_for_key( string $key ): void {
		$key = $this->canonical_key( $key );
		if ( is_wp_error( $key ) ) return;
		try { $this->delete_key( $key ); } catch ( Throwable $error ) {}
	}

	private function delete_key( string $key ): void {
		// Until the store is installed there is nothing to clean, and a DELETE on
		// a missing table would log a database error for every native delete.
		if ( empty( IARF_Content_Translation_Schema::status( $this->db )['ready'] ) ) return;
		$sql = $this->prepared( "DELETE FROM %i WHERE source_kind='cal_event' AND source_key=%s", [ $this->table(), $key ] );
		$this->db->query( $sql );
		if ( ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
		$this->delete_key_versions( $key );
	}

	/** Remove the history of a key whose translations are gone, when it exists. */
	private function delete_key_versions( string $key ): void {
		$table = ( $this->db->prefix ?? '' ) . IARF_Translation_Record::VERSIONS;
		$found = $this->db->get_var( $this->prepared( 'SHOW TABLES LIKE %s', [ $table ] ) );
		if ( $table !== $found ) return;
		$this->db->query( $this->prepared( "DELETE FROM %i WHERE source_kind='cal_event' AND source_key=%s", [ $table, $key ] ) );
		if ( ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
	}

	private function sources( array $args ): array|WP_Error {
		$event_ids = $args['event_ids'] ?? null;
		$keys = $args['keys'] ?? null;
		if ( null !== $event_ids && null !== $keys ) return self::error( 'translation_invalid_keys', 400 );
		$source_language = $this->language( $args['source_language'] ?? '' );
		if ( is_wp_error( $source_language ) ) return $source_language;
		$target_language = $this->language( $args['target_language'] ?? '' );
		if ( is_wp_error( $target_language ) ) return $target_language;
		if ( IARF_Translation_Language_Policy::same( $source_language, $target_language ) ) return self::error( 'translation_language_conflict', 400 );
		$identities = [];
		$key_by_id = [];
		$errors = [];
		if ( null !== $event_ids ) {
			if ( ! is_array( $event_ids ) || ! array_is_list( $event_ids ) || count( $event_ids ) < 1 || count( $event_ids ) > 100 ) return self::error( 'translation_invalid_ids', 400 );
			foreach ( $event_ids as $id ) if ( ! is_int( $id ) || $id < 1 ) return self::error( 'translation_invalid_ids', 400 );
			$event_ids = array_values( array_unique( $event_ids ) );
			sort( $event_ids, SORT_NUMERIC );
			$rows = $this->event_rows( $event_ids, false );
			foreach ( $event_ids as $id ) {
				$row = $rows[$id] ?? null;
				if ( null === $row ) { $errors[(string) $id] = [ 'code' => 'event_source_not_found', 'status' => 404 ]; continue; }
				if ( 'session' === ( $row['event_type'] ?? '' ) ) { $errors[(string) $id] = [ 'code' => 'event_source_session', 'status' => 422 ]; continue; }
				$key = $this->key_for_event( $row );
				if ( is_wp_error( $key ) ) { $errors[(string) $id] = [ 'code' => $key->get_error_code(), 'status' => (int) ( $key->get_error_data()['status'] ?? 404 ) ]; continue; }
				$key_by_id[(string) $id] = $key;
				$identities[$key] = true;
			}
		} else {
			if ( ! is_array( $keys ) || ! array_is_list( $keys ) || count( $keys ) < 1 || count( $keys ) > 100 ) return self::error( 'translation_invalid_keys', 400 );
			foreach ( $keys as $key ) {
				$key = $this->canonical_key( $key );
				if ( is_wp_error( $key ) ) return $key;
				$identities[$key] = true;
			}
		}
		$keys_requested = array_keys( $identities );
		sort( $keys_requested, SORT_STRING );
		// Bulk-load the source rows: one query for every event key, one per series.
		$bulk_event_rows = [];
		$bulk_ids = [];
		foreach ( $keys_requested as $key ) if ( str_starts_with( $key, 'event:' ) ) $bulk_ids[] = (int) substr( $key, 6 );
		if ( [] !== $bulk_ids ) $bulk_event_rows = $this->event_rows( array_values( array_unique( $bulk_ids ) ), false );
		$bulk_series_rows = [];
		$snapshots = [];
		foreach ( $keys_requested as $key ) {
			if ( str_starts_with( $key, 'event:' ) ) {
				$row = $bulk_event_rows[ (int) substr( $key, 6 ) ] ?? null;
				if ( null === $row ) { $errors[$key] = [ 'code' => 'event_source_not_found', 'status' => 404 ]; continue; }
				$canonical = $this->key_for_event( $row );
				if ( is_wp_error( $canonical ) || $canonical !== $key ) { $errors[$key] = [ 'code' => 'event_source_not_found', 'status' => 404 ]; continue; }
				$snapshot = $this->snapshot_from_row( $row, $key, false );
			} else {
				$recurrence = substr( $key, 7 );
				if ( ! array_key_exists( $recurrence, $bulk_series_rows ) ) $bulk_series_rows[ $recurrence ] = $this->series_rows( $recurrence, false );
				$rows = $bulk_series_rows[ $recurrence ];
				if ( [] === $rows ) { $errors[$key] = [ 'code' => 'event_source_not_found', 'status' => 404 ]; continue; }
				$provider = $this->series_provider( $rows );
				if ( null === $provider ) { $errors[$key] = [ 'code' => 'event_source_not_approved', 'status' => 409 ]; continue; }
				$snapshot = $this->snapshot_from_row( $provider, $key, false );
			}
			if ( is_wp_error( $snapshot ) ) { $errors[$key] = [ 'code' => $snapshot->get_error_code(), 'status' => (int) ( $snapshot->get_error_data()['status'] ?? 422 ) ]; continue; }
			if ( $snapshot['source_language'] !== $source_language && ! IARF_Translation_Language_Policy::same( $snapshot['source_language'], $source_language ) ) { $errors[$key] = [ 'code' => 'event_source_language_mismatch', 'status' => 409 ]; continue; }
			$snapshots[$key] = $snapshot;
		}
		if ( [] !== $snapshots ) {
			$heads = $this->heads( array_keys( $snapshots ), $target_language, false );
			foreach ( $snapshots as $key => $snapshot ) {
				$head = $heads[$key][$target_language] ?? self::empty_head();
				$snapshots[$key]['working_revision'] = $head['working_revision'];
				$snapshots[$key]['published_revision'] = $head['published_revision'];
			}
		}
		return [ 'units' => $snapshots, 'errors' => $errors, 'keys' => $key_by_id, 'source_language' => $source_language, 'target_language' => $target_language ];
	}

	private function write( string $action, array $args, int $actor ): array|WP_Error {
		$key = $this->canonical_key( $args['key'] ?? null );
		if ( is_wp_error( $key ) ) return $key;
		$target = $this->language( $args['target_language'] ?? '' );
		if ( is_wp_error( $target ) ) return $target;
		$supported = IARF_Translation_Language_Policy::target( $target );
		if ( is_wp_error( $supported ) ) return $supported;
		if ( $this->transaction_owned && ! in_array( $key, $this->owned_keys, true ) ) return self::error( 'translation_transaction_unavailable', 503 );
		return $this->guard( [ $key ], function () use ( $action, $args, $actor, $key, $target ) {
			$source = $this->snapshot_for_key( $key, true, true );
			if ( is_wp_error( $source ) ) return $source;
			$refusal = $source['source_refusal'] ?? null;
			$transition = 'save_draft' === $action ? '' : (string) ( $args['status'] ?? '' );
			// Reads and unpublishing keep working when an event is no longer an
			// admissible source; drafts, review and publish still need one.
			if ( null !== $refusal && 'unpublish' !== $transition ) return self::error( $refusal, self::refusal_status( $refusal ) );
			if ( IARF_Translation_Language_Policy::same( $source['source_language'], $target ) ) return self::error( 'translation_language_conflict', 400 );
			$idempotency = $args['idempotency_key'] ?? null;
			if ( ! is_string( $idempotency ) || '' === trim( $idempotency ) || strlen( $idempotency ) > 128 || 1 !== preg_match( '/^[\x21-\x7e]+$/D', $idempotency ) ) return self::error( 'translation_idempotency_invalid', 400 );
			$heads = $this->heads( [ $key ], $target, true );
			$head = $heads[$key][$target] ?? self::empty_head();
			$receipt_key = IARF_Translation_Contract_V1::fingerprint( [ $actor, $action, $key, $target, $idempotency ] );
			$payload_hash = IARF_Translation_Contract_V1::fingerprint( [ $action, $args, $actor ] );
			$receipt = $head['state']['receipts'][$receipt_key] ?? null;
			if ( $receipt ) {
				if ( ! hash_equals( (string) $receipt['payload_hash'], $payload_hash ) || (int) $receipt['working_revision'] !== $head['working_revision'] || (int) $receipt['published_revision'] !== $head['published_revision'] ) return self::error( 'translation_idempotency_conflict', 409 );
				return $this->reply( $key, $target, $head, $source );
			}
			if ( ! is_int( $args['expected_working_revision'] ?? null ) || $head['working_revision'] !== $args['expected_working_revision'] ) return self::error( 'translation_working_conflict', 409 );
			$state = $head['state'];
			if ( 'save_draft' === $action ) {
				if ( ! is_string( $args['source_hash'] ?? null ) || ! hash_equals( $source['source_hash'], $args['source_hash'] ) ) return self::error( 'translation_source_stale', 409 );
				$title = $this->validate_title( $args['title'] ?? null );
				if ( is_wp_error( $title ) ) return $title;
				if ( ! is_string( $args['html'] ?? null ) || strlen( $args['html'] ) > 262144 ) return self::error( 'translation_content_limit', 400 );
				$html = IARF_Activity_Translation_Content::validate( $source['source_html'], $args['html'], 'post' );
				if ( is_wp_error( $html ) ) return $html;
				// An identical save writes nothing only while its source hash still matches.
				if ( is_array( $state['working'] ?? null )
					&& (string) ( $state['working']['title'] ?? '' ) === $title
					&& (string) ( $state['working']['html'] ?? '' ) === $html
					&& ( $state['working']['source_hash'] ?? null ) === $source['source_hash'] ) return $this->reply( $key, $target, $head, $source );
				$person = IARF_Translation_Record::is_person();
				if ( ! $person && ! $this->replacement( $args ) && is_array( $state['working'] ?? null ) && IARF_Translation_Record::working_is_person( $state['working'] ) ) {
					$changed = [];
					if ( (string) ( $state['working']['title'] ?? '' ) !== $title ) $changed[] = 'title';
					if ( (string) ( $state['working']['html'] ?? '' ) !== $html ) $changed[] = 'description';
					if ( $changed ) return self::person_error( $changed );
				}
				$state['working'] = [
					'title' => $title, 'html' => $html, 'source_hash' => $source['source_hash'], 'status' => 'draft',
					'revision' => $head['working_revision'] + 1, 'updated_by' => $actor, 'updated_at' => gmdate( 'Y-m-d H:i:s' ),
					'provenance' => $this->provenance( $args, $actor ),
					'written_as' => $person ? 'person' : 'model', 'written_by' => $person ? $actor : null,
					'unit_hashes' => IARF_Translation_Record::unit_hashes( 'cal_event', [ 'title' => (string) $source['source_title'], 'description' => (string) $source['source_html'] ] ),
					'source_digest' => IARF_Translation_Record::event_digest( (string) $source['source_title'], (string) $source['source_html'] ),
				];
				++$head['working_revision'];
			} else {
				if ( ! in_array( $transition, [ 'draft', 'in_review', 'publish', 'unpublish' ], true ) ) return self::error( 'translation_status_invalid', 400 );
				if ( ! is_int( $args['expected_published_revision'] ?? null ) || $head['published_revision'] !== $args['expected_published_revision'] ) return self::error( 'translation_published_conflict', 409 );
				if ( in_array( $transition, [ 'publish', 'unpublish' ], true ) && ! user_can( $actor, 'manage_options' ) ) return self::error( 'translation_administrator_required', 403 );
				if ( 'unpublish' === $transition ) {
					if ( ! IARF_Translation_Record::is_person() && ! $this->replacement( $args ) ) {
						$protected = $this->live_person_passages( $key, $target, $source );
						if ( $protected ) return self::person_error( $protected );
					}
					$state['published'] = null;
					++$head['published_revision'];
				} elseif ( 'publish' === $transition ) {
					$working = $state['working'];
					if ( ! is_array( $working ) ) return self::error( 'translation_working_missing', 409 );
					if ( 'in_review' !== ( $working['status'] ?? '' ) ) return self::error( 'translation_review_required', 409 );
					if ( ( $working['source_hash'] ?? null ) !== $source['source_hash'] ) return self::error( 'translation_source_stale', 409 );
					$person = IARF_Translation_Record::is_person();
					if ( ! $person && ! $this->replacement( $args ) ) {
						$protected = $this->live_person_passages( $key, $target, $source );
						$replacement_texts = IARF_Translation_Record::texts( 'cal_event', [ 'title' => $working['title'], 'html' => $working['html'] ] );
						$live_texts = is_array( $state['published'] ?? null ) ? IARF_Translation_Record::texts( 'cal_event', $state['published'] ) : [];
						$changed = [];
						foreach ( $protected as $passage ) if ( ( $replacement_texts[$passage] ?? '' ) !== ( $live_texts[$passage] ?? '' ) ) $changed[] = $passage;
						if ( $changed ) return self::person_error( $changed );
					}
					$state['published'] = [
						'title' => $working['title'], 'html' => $working['html'], 'source_hash' => $working['source_hash'],
						'revision' => $head['published_revision'] + 1, 'published_by' => $actor, 'published_at' => gmdate( 'Y-m-d H:i:s' ),
						'mode' => $person ? 'review' : 'model',
						'written_by' => $person ? ( $working['written_by'] ?? null ) : null,
						'accepted_by' => $person ? $actor : null,
						'accepted_via' => $person ? 'person' : null,
						'accepted_at' => $person ? gmdate( 'Y-m-d H:i:s' ) : null,
						'unit_hashes' => $working['unit_hashes'] ?? null,
						'source_digest' => $working['source_digest'] ?? null,
					];
					++$head['published_revision'];
				} else {
					if ( ! is_array( $state['working'] ) ) return self::error( 'translation_working_missing', 409 );
					$state['working']['status'] = $transition;
					$state['working']['revision'] = $head['working_revision'] + 1;
					$state['working']['updated_by'] = $actor;
					$state['working']['updated_at'] = gmdate( 'Y-m-d H:i:s' );
					++$head['working_revision'];
				}
			}
			$state['receipts'][$receipt_key] = [ 'payload_hash' => $payload_hash, 'working_revision' => $head['working_revision'], 'published_revision' => $head['published_revision'] ];
			if ( count( $state['receipts'] ) > 32 ) $state['receipts'] = array_slice( $state['receipts'], -32, null, true );
			if ( 'transition' === $action && in_array( $transition, [ 'publish', 'unpublish' ], true ) ) {
				$at = gmdate( 'Y-m-d H:i:s' );
				IARF_Translation_Record::close_live_version( $this->db, 'cal_event', $key, $target, $at );
				if ( 'publish' === $transition ) $state['published']['version_id'] = IARF_Translation_Record::insert_version( $this->db, 'cal_event', $key, $target, $state['published'], $actor, $at );
			}
			$head['state'] = $state;
			$this->store( $key, $target, $head );
			return $this->reply( $key, $target, $head, $source );
		} );
	}

	/**
	 * One review-contract intent, inside the same lock, fences and store().
	 *
	 * The transport decides who may act; this method owns the text, the state,
	 * the person rule and the version history.
	 *
	 * @param array<string,mixed> $args `source_hash`, `revision`, `passages`, `as`, `note`, `worker`, `check`, `doubts`, `version`, `replace_person_version`, `may_accept`.
	 * @return array{result:string,working_revision:int,published_revision:int,state:array<string,mixed>}|WP_Error
	 */
	public function review_write( string $intent, string $key, string $language, array $args, int $actor ): array|WP_Error {
		if ( $actor <= 0 || $actor !== (int) get_current_user_id() ) return self::review_error( 'review_forbidden', 403 );
		$status = IARF_Content_Translation_Schema::status( $this->db );
		if ( empty( $status['ready'] ) ) return self::review_error( 'review_unavailable', 503 );
		if ( ! in_array( $intent, [ 'save', 'mark_reviewed', 'submit', 'publish', 'check', 'accept', 'return', 'withdraw', 'discard', 'restore' ], true ) ) return self::review_error( 'review_invalid_request', 400, [ 'fields' => [ 'intent' ] ] );
		$target = $this->language( $language );
		if ( is_wp_error( $target ) || is_wp_error( IARF_Translation_Language_Policy::target( $target ) ) ) return self::review_error( 'review_language_unknown', 400 );
		$source_hash = $args['source_hash'] ?? null;
		if ( ! is_string( $source_hash ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $source_hash ) ) return self::review_error( 'review_invalid_request', 400, [ 'fields' => [ 'source_hash' ] ] );
		if ( 'check' === $intent ) {
			if ( ! is_int( $args['version'] ?? null ) || $args['version'] < 1 ) return self::review_error( 'review_invalid_request', 400, [ 'fields' => [ 'version' ] ] );
		} elseif ( ! is_int( $args['revision'] ?? null ) || $args['revision'] < 0 ) return self::review_error( 'review_invalid_request', 400, [ 'fields' => [ 'revision' ] ] );
		$person = IARF_Translation_Record::is_person();
		return $this->guard( [ $key ], function () use ( $intent, $key, $target, $args, $actor, $person, $source_hash ) {
			$source = $this->snapshot_for_key( $key, true, false );
			if ( is_wp_error( $source ) ) return self::review_source_error( $source );
			if ( ! hash_equals( (string) $source['source_hash'], $source_hash ) ) return self::review_error( 'review_source_changed', 409 );
			$heads = $this->heads( [ $key ], $target, true );
			$head = $heads[$key][$target] ?? self::empty_head();
			$state = $head['state'];
			$revision = (int) $head['working_revision'] + (int) $head['published_revision'];
			$working = is_array( $state['working'] ?? null ) ? $state['working'] : null;
			$live = is_array( $state['published'] ?? null ) ? $state['published'] : null;
			if ( 'check' === $intent ) {
				if ( null === $live || (int) ( $live['version_id'] ?? 0 ) !== (int) $args['version'] ) return self::review_error( 'review_conflict', 409 );
			} elseif ( $revision !== (int) $args['revision'] ) return self::review_error( 'review_conflict', 409 );

			$english = [ 'title' => (string) $source['source_title'], 'description' => (string) $source['source_html'] ];
			$hashes = IARF_Translation_Record::unit_hashes( 'cal_event', $english );
			$digest = IARF_Translation_Record::event_digest( (string) $source['source_title'], (string) $source['source_html'] );
			$sent = is_array( $args['passages'] ?? null ) ? array_values( $args['passages'] ) : [];
			$replace = true === ( $args['replace_person_version'] ?? false );
			$may_accept = true === ( $args['may_accept'] ?? false );
			$submitted = 'in_review' === ( $working['status'] ?? '' );
			$note = is_string( $args['note'] ?? null ) ? (string) $args['note'] : '';
			$result = 'saved';

			/** Lay the sent passages over the right text and validate the whole result. */
			$lay = function ( string $purpose ) use ( $english, $sent, $working, $live, $source ): array|WP_Error {
				$placed = IARF_Translation_Record::place( 'cal_event', $english, $sent );
				if ( [] !== $placed['refused'] ) return self::review_passages_error( $placed['refused'] );
				$texts = array_merge( IARF_Translation_Record::base( 'cal_event', $working ?? [], $live, $english, $purpose ), $placed['placed'] );
				return $this->review_validate( $texts, $source );
			};
			/** Rule 1 on the result: a model's write may not replace a person's live passage. */
			$guard_live = function ( array $texts ) use ( $live, $replace, $person, $key, $target, $source ): array|WP_Error {
				if ( $person || $replace || null === $live ) return $texts;
				$live_texts = IARF_Translation_Record::texts( 'cal_event', $live );
				$refused = [];
				foreach ( $this->live_person_passages( $key, $target, $source ) as $passage ) {
					if ( (string) ( $texts[ $passage ] ?? '' ) !== (string) ( $live_texts[ $passage ] ?? '' ) ) $refused[] = [ 'key' => $passage, 'reason' => 'person_passage', 'text' => $texts[ $passage ] ?? null, 'placed' => $passage ];
				}
				return [] === $refused ? $texts : self::review_person_error( $refused );
			};
			/** A fresh working text written by this request. */
			$work = function ( array $texts, string $working_status, ?array $handed = null ) use ( $source, $hashes, $digest, $actor, $person, $head ): array {
				$slot = [
					'title' => (string) $texts['title'], 'html' => (string) $texts['description'], 'source_hash' => (string) $source['source_hash'], 'status' => $working_status,
					'revision' => (int) $head['working_revision'] + 1, 'updated_by' => $actor, 'updated_at' => gmdate( 'Y-m-d H:i:s' ),
					'provenance' => [ 'actor_id' => $actor ], 'written_as' => $person ? 'person' : 'model', 'written_by' => $person ? $actor : null,
					'unit_hashes' => $hashes, 'source_digest' => $digest,
				];
				if ( null !== $handed ) $slot['handed_in'] = $handed;
				return $slot;
			};
			/** The live slot a publication or acceptance records. */
			$publish = function ( array $texts, string $mode ) use ( $source, $hashes, $digest, $actor, $person, $args, $working, $head ): array {
				$slot = [
					'title' => (string) $texts['title'], 'html' => (string) $texts['description'], 'source_hash' => (string) $source['source_hash'],
					'revision' => (int) $head['published_revision'] + 1, 'published_by' => $actor, 'published_at' => gmdate( 'Y-m-d H:i:s' ),
					'mode' => 'review' === $mode ? 'review' : 'model',
					'written_by' => 'review' === $mode ? ( 'person' === ( $working['written_as'] ?? '' ) ? ( $working['written_by'] ?? null ) : null ) : null,
					'accepted_by' => 'review' === $mode ? $actor : null,
					'accepted_via' => 'review' === $mode ? ( $person ? 'person' : 'agent' ) : null,
					'accepted_at' => 'review' === $mode ? gmdate( 'Y-m-d H:i:s' ) : null,
					'unit_hashes' => $hashes, 'source_digest' => $digest,
				];
				if ( 'model' === $mode && is_string( $args['worker'] ?? null ) && '' !== $args['worker'] ) $slot['worker'] = $args['worker'];
				if ( 'model' === $mode && is_array( $args['check'] ?? null ) ) $slot['machine_check'] = self::review_check( $args['check'], $actor, $args['worker'] ?? null );
				return $slot;
			};

			switch ( $intent ) {
				case 'save':
					if ( $submitted && ! $may_accept ) return self::review_error( 'review_state_invalid', 409 );
					$texts = $lay( 'save' );
					if ( is_wp_error( $texts ) ) return $texts;
					if ( is_array( $working ) && IARF_Translation_Record::working_is_person( $working ) && ! $person && ! $replace && ( (string) ( $working['title'] ?? '' ) !== (string) $texts['title'] || (string) ( $working['html'] ?? '' ) !== (string) $texts['description'] ) ) {
						$changed = [];
						if ( (string) ( $working['title'] ?? '' ) !== (string) $texts['title'] ) $changed[] = [ 'key' => 'title', 'reason' => 'person_passage', 'text' => (string) $texts['title'], 'placed' => 'title' ];
						if ( (string) ( $working['html'] ?? '' ) !== (string) $texts['description'] ) $changed[] = [ 'key' => 'description', 'reason' => 'person_passage', 'text' => (string) $texts['description'], 'placed' => 'description' ];
						return self::review_person_error( $changed );
					}
					if ( is_array( $working ) && (string) ( $working['title'] ?? '' ) === (string) $texts['title'] && (string) ( $working['html'] ?? '' ) === (string) $texts['description'] && ( $working['source_hash'] ?? null ) === $source['source_hash'] ) break;
					// An acceptor's save changes the texts of a hand-in; its status, writer and hand-in stay.
					if ( $submitted ) {
						$state['working'] = array_merge( $working, array_intersect_key( $work( $texts, 'in_review' ), array_flip( [ 'title', 'html', 'source_hash', 'unit_hashes', 'source_digest', 'revision', 'updated_by', 'updated_at' ] ) ) );
						++$head['working_revision'];
						break;
					}
					$state['working'] = $work( $texts, 'draft' );
					unset( $state['working']['handed_in'], $state['working']['returned'] );
					++$head['working_revision'];
					break;
				case 'mark_reviewed':
					if ( null === $live ) return self::review_error( 'review_state_invalid', 409 );
					if ( IARF_Translation_Record::has_draft( 'cal_event', [ 'state' => [ 'working' => $working, 'published' => $live ] ] ) ) return self::review_error( 'review_state_invalid', 409 );
					// A live text whose English changed cannot be vouched for; a missing digest fails closed.
					if ( ! is_string( $live['source_digest'] ?? null ) || ! hash_equals( (string) $live['source_digest'], $digest ) ) return self::review_error( 'review_state_invalid', 409 );
					foreach ( array_keys( $english ) as $passage ) if ( ! IARF_Translation_Record::passage_unchanged( 'cal_event', $live, $passage, $english ) ) return self::review_error( 'review_state_invalid', 409 );
					if ( 'model' !== ( $live['mode'] ?? '' ) ) return self::review_error( 'review_state_invalid', 409 );
					$version_id = (int) ( $live['version_id'] ?? 0 );
					if ( $version_id < 1 ) { $current = IARF_Translation_Record::current_version( $this->db, 'cal_event', $key, $target ); $version_id = (int) ( $current['id'] ?? 0 ); }
					if ( $version_id < 1 ) return self::review_error( 'review_unavailable', 503 );
					$state['published']['mode'] = 'review';
					$state['published']['accepted_by'] = $actor;
					$state['published']['accepted_via'] = $person ? 'person' : 'agent';
					$state['published']['accepted_at'] = gmdate( 'Y-m-d H:i:s' );
					IARF_Translation_Record::annotate_version( $this->db, $version_id, [ 'by' => $actor, 'at' => gmdate( 'Y-m-d H:i:s' ), 'via' => $person ? 'person' : 'agent' ], null );
					++$head['working_revision'];
					$result = 'confirmed';
					break;
				case 'submit':
					if ( $submitted ) return self::review_error( 'review_state_invalid', 409 );
					$texts = $lay( 'save' );
					if ( is_wp_error( $texts ) ) return $texts;
					if ( null !== $live && IARF_Translation_Record::texts( 'cal_event', $live ) === $texts && [] === $sent && null !== $working && IARF_Translation_Record::texts( 'cal_event', $working ) === $texts ) return self::review_error( 'review_state_invalid', 409 );
					$state['working'] = $work( $texts, 'in_review', [ 'by' => $actor, 'via' => $person ? 'person' : 'agent', 'worker' => is_string( $args['worker'] ?? null ) && '' !== $args['worker'] ? $args['worker'] : null, 'at' => gmdate( 'Y-m-d H:i:s' ), 'note' => $note ] );
					++$head['working_revision'];
					$result = 'handed_in';
					break;
				case 'publish':
					$as = (string) ( $args['as'] ?? 'model' );
					if ( 'person' === $as ) {
						if ( $submitted && (int) ( $working['handed_in']['by'] ?? 0 ) !== $actor ) return self::review_error( 'review_state_invalid', 409 );
						if ( null === $working && [] === $sent ) return self::review_error( 'review_invalid_request', 400, [ 'fields' => [ 'passages' ] ] );
						$texts = $lay( 'save' );
						if ( is_wp_error( $texts ) ) return $texts;
						$texts = $guard_live( $texts );
						if ( is_wp_error( $texts ) ) return $texts;
						$state['published'] = $publish( $texts, 'review' );
					} else {
						$texts = $lay( 'publish_model' );
						if ( is_wp_error( $texts ) ) return $texts;
						if ( null !== $live && IARF_Translation_Record::texts( 'cal_event', $live ) === $texts ) return self::review_error( 'review_invalid_request', 400, [ 'fields' => [ 'passages' ] ] );
						$texts = $guard_live( $texts );
						if ( is_wp_error( $texts ) ) return $texts;
						$state['published'] = $publish( $texts, 'model' );
					}
					++$head['published_revision'];
					$result = 'published';
					break;
				case 'check':
					// Runs record a check once, on a version a model published; the review route may re-check.
					if ( true === ( $args['run_guard_check'] ?? false ) ) {
						$version_row = IARF_Translation_Record::version( $this->db, 'cal_event', $key, $target, (int) $args['version'] );
						$already = ( is_array( $version_row ) && ! empty( $version_row['machine_check'] ?? null ) ) || ! empty( $live['machine_check'] ?? null );
						$mode = is_array( $version_row ) && isset( $version_row['mode'] ) ? (string) $version_row['mode'] : (string) ( $live['mode'] ?? '' );
						if ( $already || 'model' !== $mode ) return self::review_error( 'review_state_invalid', 409 );
					}
					$doubts = [];
					foreach ( (array) ( $args['doubts'] ?? [] ) as $passage ) if ( is_string( $passage ) && isset( $hashes[ $passage ] ) && ! in_array( $passage, $doubts, true ) && count( $doubts ) < 200 ) $doubts[] = $passage;
					IARF_Translation_Record::annotate_version( $this->db, (int) $args['version'], null, [ 'at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'by' => $actor, 'worker' => is_string( $args['worker'] ?? null ) ? $args['worker'] : null, 'note' => $note, 'doubts' => $doubts ] );
					$result = 'checked';
					break;
				case 'withdraw':
					if ( null === $live ) return self::review_error( 'review_state_invalid', 409 );
					if ( ! $person && ! $replace ) {
						$protected = $this->live_person_passages( $key, $target, $source );
						if ( [] !== $protected ) return self::review_person_error( array_map( static fn( $passage ) => [ 'key' => $passage, 'reason' => 'person_passage', 'text' => null, 'placed' => $passage ], $protected ) );
					}
					$state['published'] = null;
					++$head['published_revision'];
					$result = 'withdrawn';
					break;
				case 'discard':
					if ( null === $working ) return self::review_error( 'review_state_invalid', 409 );
					if ( $submitted && ! $may_accept ) return self::review_error( 'review_state_invalid', 409 );
					if ( ! $person && 'model' !== ( $working['written_as'] ?? '' ) ) return self::review_error( 'review_forbidden', 403 );
					$state['working'] = null;
					++$head['working_revision'];
					$result = 'discarded';
					break;
				case 'accept':
					if ( ! $submitted ) return self::review_error( 'review_state_invalid', 409 );
					$texts = $lay( 'save' );
					if ( is_wp_error( $texts ) ) return $texts;
					$writer = (int) ( $working['handed_in']['by'] ?? 0 );
					$state['published'] = $publish( $texts, 'review' );
					$state['published']['written_by'] = $writer > 0 ? $writer : ( 'person' === ( $working['written_as'] ?? '' ) ? ( $working['written_by'] ?? null ) : null );
					++$head['published_revision'];
					++$head['working_revision'];
					$result = 'accepted';
					break;
				case 'return':
					if ( ! $submitted ) return self::review_error( 'review_state_invalid', 409 );
					if ( '' === trim( $note ) ) return self::review_error( 'review_invalid_request', 400, [ 'fields' => [ 'note' ] ] );
					$state['working']['status'] = 'draft';
					unset( $state['working']['handed_in'] );
					$state['working']['returned'] = [ 'by' => $actor, 'via' => $person ? 'person' : 'agent', 'at' => gmdate( 'Y-m-d H:i:s' ), 'note' => $note ];
					++$head['working_revision'];
					$result = 'returned';
					break;
				case 'restore':
					$version = IARF_Translation_Record::version( $this->db, 'cal_event', $key, $target, (int) ( $args['version'] ?? 0 ) );
					if ( null === $version ) return self::review_error( 'review_not_found', 404 );
					$restored = IARF_Translation_Record::carry( 'cal_event', $english, IARF_Translation_Record::texts( 'cal_event', $version ), IARF_Translation_Record::hash_map( $version['unit_hashes'] ?? null ) );
					$missing = [];
					foreach ( array_keys( $english ) as $passage ) if ( ! isset( $restored[ $passage ] ) ) $missing[] = [ 'key' => $passage, 'reason' => 'unknown_passage', 'text' => null, 'placed' => null ];
					if ( [] !== $missing ) return self::review_passages_error( $missing );
					$texts = $this->review_validate( $restored, $source );
					if ( is_wp_error( $texts ) ) return $texts;
					$state['working'] = $work( $texts, 'draft' );
					unset( $state['working']['handed_in'], $state['working']['returned'] );
					++$head['working_revision'];
					$result = 'restored';
					break;
			}

			$at = gmdate( 'Y-m-d H:i:s' );
			// A publication or an acceptance ends the working text it was made from. A model's publication
			// leaves a person's working text as it is, since the model did not publish it.
			if ( 'accept' === $intent || ( 'publish' === $intent && ( 'person' === ( $args['as'] ?? 'model' ) || 'model' === ( $state['working']['written_as'] ?? null ) ) ) ) $state['working'] = null;
			if ( in_array( $intent, [ 'publish', 'accept' ], true ) ) {
				IARF_Translation_Record::close_live_version( $this->db, 'cal_event', $key, $target, $at );
				if ( is_array( $state['published'] ?? null ) ) $state['published']['version_id'] = IARF_Translation_Record::insert_version( $this->db, 'cal_event', $key, $target, $state['published'], $actor, $at );
			} elseif ( 'withdraw' === $intent ) {
				IARF_Translation_Record::close_live_version( $this->db, 'cal_event', $key, $target, $at );
			}
			$head['state'] = $state;
			$this->store( $key, $target, $head );
			return [ 'result' => $result, 'working_revision' => $head['working_revision'], 'published_revision' => $head['published_revision'], 'state' => $head['state'] ];
		} );
	}

	/**
	 * Validate an event translation's title and description.
	 *
	 * @param array<string,string> $texts  `title`, `description`.
	 * @param array<string,mixed>  $source The admitted source.
	 * @return array<string,string>|WP_Error
	 */
	private function review_validate( array $texts, array $source ): array|WP_Error {
		$refused = [];
		$title = $this->validate_title( $texts['title'] ?? '' );
		if ( is_wp_error( $title ) ) {
			$raw = (string) ( $texts['title'] ?? '' );
			$reason = '' === trim( $raw ) ? 'empty' : ( mb_strlen( $raw ) > 255 ? 'too_long' : 'not_plain' );
			$refused[] = [ 'key' => 'title', 'reason' => $reason, 'text' => $raw, 'placed' => 'title' ];
		}
		$html = IARF_Activity_Translation_Content::validate( (string) $source['source_html'], (string) ( $texts['description'] ?? '' ), 'post' );
		if ( is_wp_error( $html ) ) $refused[] = [ 'key' => 'description', 'reason' => self::review_reason( $html->get_error_code() ), 'text' => (string) ( $texts['description'] ?? '' ), 'placed' => 'description' ];
		if ( [] !== $refused ) return self::review_passages_error( $refused );
		return [ 'title' => (string) $title, 'description' => (string) $html ];
	}

	/**
	 * The contract's machine check for a publication that is itself a second model's pass.
	 *
	 * @param array<string,mixed> $check  `note`, `doubts`.
	 * @param int                 $actor  The caller.
	 * @param mixed               $worker The model's label.
	 * @return array<string,mixed>
	 */
	private static function review_check( array $check, int $actor, $worker ): array {
		$doubts = [];
		foreach ( (array) ( $check['doubts'] ?? [] ) as $passage ) if ( is_string( $passage ) && ! in_array( $passage, $doubts, true ) && count( $doubts ) < 200 ) $doubts[] = $passage;
		return [ 'at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'by' => $actor, 'worker' => is_string( $worker ) && '' !== $worker ? $worker : null, 'note' => is_string( $check['note'] ?? null ) ? $check['note'] : '', 'doubts' => $doubts ];
	}

	/** A content refusal's reason in the contract's vocabulary. */
	private static function review_reason( string $code ): string {
		$map = [ 'translation_content_empty' => 'empty', 'translation_content_limit' => 'too_long', 'translation_content_unavailable' => 'invalid_text', 'translation_structure_changed' => 'markup_changed', 'translation_markup_invalid' => 'markup_changed', 'translation_markup_unsafe' => 'markup_changed' ];
		return $map[ $code ] ?? 'markup_changed';
	}

	/** A refusal listing the passages that could not be accepted. */
	private static function review_passages_error( array $refused ): WP_Error {
		return self::review_error( 'review_passages_invalid', 422, [ 'passages' => array_values( $refused ) ] );
	}

	/** A refusal because a model's write would replace a person's text (README 3.7, rule 1). */
	private static function review_person_error( array $passages ): WP_Error {
		return self::review_error( 'review_person_version_present', 409, [ 'passages' => array_values( $passages ) ] );
	}

	/** A source refusal in the contract's vocabulary. */
	private static function review_source_error( WP_Error $error ): WP_Error {
		$status = (int) ( $error->get_error_data()['status'] ?? 503 );
		if ( $status >= 500 ) return self::review_error( 'review_unavailable', 503 );
		if ( 404 === $status ) return self::review_error( 'review_not_found', 404 );
		return self::review_error( 'review_state_invalid', 409 );
	}

	private static function review_error( string $code, int $status, array $data = [] ): WP_Error {
		return new WP_Error( $code, 'Event translation review operation was refused.', array_merge( [ 'status' => $status ], $data ) );
	}


	private function reply( string $key, string $language, array $head, array $source ): array {
		$current = $source['source_hash'];
		return [
			'key' => $key,
			'event_id' => $source['event_id'],
			'target_language' => $language,
			'source_language' => $source['source_language'],
			'source_hash' => $current,
			// Null while the source is admissible; otherwise why it is refused.
			'source_refusal' => $source['source_refusal'] ?? null,
			'working_revision' => $head['working_revision'],
			'published_revision' => $head['published_revision'],
			'working' => $head['state']['working'],
			'published' => $head['state']['published'],
			'stale' => [
				'working' => is_array( $head['state']['working'] ) && ( $head['state']['working']['source_hash'] ?? null ) !== $current,
				'published' => is_array( $head['state']['published'] ) && ( $head['state']['published']['source_hash'] ?? null ) !== $current,
			],
		];
	}

	/** Read the current text for one canonical key. */
	private function snapshot_for_key( string $key, bool $locked, bool $allow_refused = false ): array|WP_Error {
		if ( str_starts_with( $key, 'event:' ) ) {
			$id = (int) substr( $key, 6 );
			$row = $this->event_row( $id, $locked );
			if ( null === $row ) return self::error( 'event_source_not_found', 404 );
			$canonical = $this->key_for_event( $row );
			if ( is_wp_error( $canonical ) || $canonical !== $key ) return self::error( 'event_source_not_found', 404 );
			return $this->snapshot_from_row( $row, $key, $allow_refused );
		}
		$recurrence = substr( $key, 7 );
		$rows = $this->series_rows( $recurrence, $locked );
		if ( [] === $rows ) return self::error( 'event_source_not_found', 404 );
		$provider = $this->series_provider( $rows ) ?? ( $allow_refused ? $rows[0] : null );
		if ( ! is_array( $provider ) ) return self::error( 'event_source_not_approved', 409 );
		return $this->snapshot_from_row( $provider, $key, $allow_refused );
	}

	/** The row that provides a series' text: its earliest approved occurrence. */
	private function series_provider( array $rows ): ?array {
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && 'approved' === (string) ( $row['status'] ?? '' ) ) return $row;
		}
		return null;
	}

	/**
	 * One row's admissibility decision and its frozen text.
	 *
	 * The run path and the overview share this decision only; callers decide
	 * whether a refusal is an error or a reason to skip the key.
	 *
	 * @param array<string,mixed> $row
	 * @return array{refusal:?string,snapshot:array<string,mixed>}
	 */
	private function admit_row( array $row, string $key ): array {
		$refusal = null;
		if ( 'session' === ( $row['event_type'] ?? '' ) ) $refusal = 'event_source_session';
		elseif ( 'iarf_lms' === (string) ( $row['source_type'] ?? '' ) ) $refusal = 'event_source_lms_owned';
		elseif ( 'approved' !== (string) ( $row['status'] ?? '' ) ) $refusal = 'event_source_not_approved';
		$title = (string) ( $row['title'] ?? '' );
		$html = (string) ( $row['description'] ?? '' );
		if ( null === $refusal ) {
			if ( '' === trim( $title ) && '' === trim( strip_tags( $html ) ) ) $refusal = 'event_source_empty';
			elseif ( is_wp_error( IARF_Activity_Translation_Content::analyze( $html, 'post' ) ) ) $refusal = 'event_source_unsupported';
		}
		$language = self::effective_language( $row );
		return [
			'refusal'  => $refusal,
			'snapshot' => [
				'key' => $key,
				'event_id' => (int) $row['id'],
				'source_title' => $title,
				'source_html' => $html,
				'source_language' => $language,
				'source_hash' => self::source_hash( $title, $html, $language ),
			],
		];
	}

	/**
	 * The text of one row, plus the refusal code when the row is not an
	 * admissible source. A tolerant read still answers stored translations.
	 */
	private function snapshot_from_row( array $row, string $key, bool $allow_refused = false ): array|WP_Error {
		$admitted = $this->admit_row( $row, $key );
		$refusal = $admitted['refusal'];
		if ( null !== $refusal && ! $allow_refused ) return self::error( $refusal, self::refusal_status( $refusal ) );
		$snapshot = $admitted['snapshot'];
		if ( null !== $refusal ) $snapshot['source_refusal'] = $refusal;
		return $snapshot;
	}

	/** The status the refusal code carries when a write meets it. */
	private static function refusal_status( string $reason ): int {
		if ( in_array( $reason, [ 'event_source_session', 'event_source_lms_owned', 'event_source_empty', 'event_source_unsupported' ], true ) ) return 422;
		if ( 'event_source_not_approved' === $reason ) return 409;
		return 404;
	}

	private static function source_hash( string $title, string $html, string $language ): string {
		return IARF_Translation_Contract_V1::fingerprint( [ 'title' => $title, 'description' => $html, 'source_language' => $language ] );
	}

	/** The service's source hash for one event row, as admit_row() computes it. */
	public static function source_hash_for( array $row ): string {
		return self::source_hash( (string) ( $row['title'] ?? '' ), (string) ( $row['description'] ?? '' ), self::effective_language( $row ) );
	}

	/** Effective language of an event row; the calendar helper is authoritative when present. */
	public static function effective_language( array $row ): string {
		if ( function_exists( 'iarf_cal_event_content_language' ) ) return (string) iarf_cal_event_content_language( $row );
		if ( 'iarf_lms' === (string) ( $row['source_type'] ?? '' ) && function_exists( 'iarf_network_course_source_language' ) ) {
			$course = iarf_network_course_source_language( (int) ( $row['source_id'] ?? 0 ) );
			if ( '' !== $course ) return $course;
		}
		$stored = self::normalize_tag( (string) ( $row['content_language'] ?? '' ) );
		if ( '' !== $stored ) return $stored;
		if ( function_exists( 'iarf_cal_default_content_language' ) ) return (string) iarf_cal_default_content_language();
		return IARF_Translation_Language_Policy::source_language();
	}

	private function event_row( int $id, bool $locked ): ?array {
		return $this->source->row( $id, $locked );
	}

	/** @return array<int,array<string,mixed>> */
	private function event_rows( array $ids, bool $locked ): array {
		return $this->source->rows( $ids, $locked );
	}

	/** @return list<array<string,mixed>> Earliest first. */
	private function series_rows( string $recurrence, bool $locked ): array {
		return $this->source->series( $recurrence, $locked );
	}

	private function heads( array $keys, ?string $language, bool $locked ): array {
		if ( [] === $keys || count( $keys ) > 100 ) throw new InvalidArgumentException();
		$slots = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$format = "SELECT source_key,target_language,working_revision,published_revision,state_json FROM %i WHERE source_kind='cal_event' AND source_key IN ($slots)";
		$params = array_merge( [ $this->table() ], array_values( $keys ) );
		if ( null !== $language ) { $format .= ' AND target_language=%s'; $params[] = $language; }
		$format .= ' ORDER BY source_key,target_language' . ( $locked ? ' FOR UPDATE' : '' );
		$rows = $this->db->get_results( $this->prepared( $format, $params ), ARRAY_A );
		if ( ! is_array( $rows ) || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
		$heads = [];
		foreach ( $rows as $row ) {
			$state = json_decode( (string) $row['state_json'], true, 64, JSON_THROW_ON_ERROR );
			if ( ! is_array( $state ) || ! array_key_exists( 'working', $state ) || ! array_key_exists( 'published', $state ) ) throw new RuntimeException();
			if ( null !== $state['working'] && ! is_array( $state['working'] ) ) throw new RuntimeException();
			if ( null !== $state['published'] && ! is_array( $state['published'] ) ) throw new RuntimeException();
			if ( ! is_array( $state['receipts'] ?? [] ) ) $state['receipts'] = [];
			$heads[(string) $row['source_key']][(string) $row['target_language']] = [ 'working_revision' => (int) $row['working_revision'], 'published_revision' => (int) $row['published_revision'], 'state' => $state ];
		}
		return $heads;
	}

	/** @phpstan-impure Persists and re-reads the row, which is the write's only proof. */
	private function store( string $key, string $language, array $head ): void {
		$state = IARF_Translation_Contract_V1::canonical_json( $head['state'] );
		$columns = IARF_Translation_Record::columns( 'cal_event', $head );
		$names = array_keys( $columns );
		$values = [];
		$args = [ $this->table(), $key, $language, $head['working_revision'], $head['published_revision'], $state, gmdate( 'Y-m-d H:i:s' ) ];
		foreach ( $columns as $name => $value ) {
			if ( null === $value ) { $values[] = 'NULL'; continue; }
			$values[] = in_array( $name, [ 'has_draft', 'live_version_id' ], true ) ? '%d' : '%s';
			$args[] = $value;
		}
		$updates = [];
		foreach ( [ 'working_revision', 'published_revision', 'state_json', 'updated_at' ] as $name ) $updates[] = $name . '=VALUES(' . $name . ')';
		foreach ( $names as $name ) $updates[] = $name . '=VALUES(' . $name . ')';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed developer-owned column list; every value is a placeholder.
		$sql = $this->prepared( "INSERT INTO %i (source_kind,source_key,target_language,working_revision,published_revision,state_json,updated_at," . implode( ',', $names ) . ") VALUES ('cal_event',%s,%s,%d,%d,%s,%s," . implode( ',', $values ) . ') ON DUPLICATE KEY UPDATE ' . implode( ',', $updates ), $args );
		$result = $this->db->query( $sql );
		if ( ! is_int( $result ) || $result < 0 || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
		$after = $this->heads( [ $key ], $language, true );
		if ( ! isset( $after[$key][$language] ) || IARF_Translation_Contract_V1::canonical_json( $after[$key][$language] ) !== IARF_Translation_Contract_V1::canonical_json( $head ) ) throw new RuntimeException();
	}

	private function validate_title( $value ): string|WP_Error {
		if ( ! is_string( $value ) ) return self::error( 'translation_title_invalid', 400 );
		$title = trim( $value );
		// 255 characters, not bytes: Polish and Japanese titles are multi-byte.
		if ( '' === $title || mb_strlen( $title ) > 255 || preg_match( '/[<>]/', $title ) ) return self::error( 'translation_title_invalid', 400 );
		if ( function_exists( 'wp_strip_all_tags' ) && wp_strip_all_tags( $title ) !== $title ) return self::error( 'translation_title_invalid', 400 );
		return $title;
	}

	/** Whether the request deliberately replaces a person's version. */
	private function replacement( array $args ): bool {
		return true === ( $args['replace_person_version'] ?? false );
	}

	/** Live version rows for many event keys in chunked queries, for translation runs. */
	public function run_live_versions( array $keys, string $target ): array {
		return $this->run_versions( $keys, $target, false );
	}

	/** Newest person version rows for many event keys in chunked queries, for translation runs. */
	public function run_person_versions( array $keys, string $target ): array {
		return $this->run_versions( $keys, $target, true );
	}

	/** @param list<string> $keys @return array<string,array<string,mixed>> */
	private function run_versions( array $keys, string $target, bool $person ): array {
		$out = [];
		foreach ( array_chunk( $keys, 100 ) as $chunk ) {
			$slots = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$sql = "SELECT * FROM %i WHERE source_kind='cal_event' AND target_language=%s AND source_key IN ($slots)" . ( $person ? ' AND ( written_by IS NOT NULL OR accepted_by IS NOT NULL )' : ' AND replaced_at IS NULL' ) . ' ORDER BY id ASC';
			$rows = $this->db->get_results( $this->prepared( $sql, array_merge( [ IARF_Translation_Record::versions_table( $this->db ), $target ], $chunk ) ), ARRAY_A );
			if ( ! is_array( $rows ) ) throw new RuntimeException();
			foreach ( $rows as $row ) if ( is_array( $row ) ) $out[ (string) $row['source_key'] ] = $row;
		}
		return $out;
	}

	/** Heads (slots and revisions) for many event keys in chunked queries, for translation runs. */
	public function run_heads( array $keys, string $target ): array {
		$out = [];
		foreach ( array_chunk( $keys, 100 ) as $chunk ) {
			foreach ( $this->heads( $chunk, $target, false ) as $key => $by_language ) {
				$head = $by_language[ $target ] ?? null;
				if ( ! is_array( $head ) ) continue;
				$out[ (string) $key ] = [
					'working' => $head['state']['working'] ?? null,
					'published' => $head['state']['published'] ?? null,
					'working_revision' => (int) $head['working_revision'],
					'published_revision' => (int) $head['published_revision'],
				];
			}
		}
		return $out;
	}

	/** The whole-text validation of one review write, for translation runs. */
	public function run_review_validate( array $texts, array $source ): array|WP_Error {
		return $this->review_validate( $texts, $source );
	}

	/** Passage keys of the event's live text that are still a person's. */
	private function live_person_passages( string $key, string $target, array $source ): array {
		$heads = $this->heads( [ $key ], $target, true );
		$live = $heads[$key][$target]['state']['published'] ?? null;
		if ( ! is_array( $live ) ) return [];
		return IARF_Translation_Record::person_passages( $this->db, 'cal_event', $key, $target, IARF_Translation_Record::texts( 'cal_event', $live ), IARF_Translation_Record::unit_hashes( 'cal_event', [ 'title' => (string) ( $source['source_title'] ?? '' ), 'description' => (string) ( $source['source_html'] ?? '' ) ] ) );
	}

	private static function person_error( array $passages ): WP_Error {
		return new WP_Error( 'translation_person_version_present', 'A person\'s translation is present.', [ 'status' => 409, 'passages' => array_values( $passages ) ] );
	}

	private function provenance( array $args, int $actor ): array {
		$provenance = [ 'actor_id' => $actor ];
		foreach ( [ 'run_id', 'batch_id' ] as $name ) {
			$value = $args[$name] ?? ( $args['provenance'][$name] ?? null );
			if ( is_string( $value ) && 1 === preg_match( '/^[a-f0-9-]{36}$/D', $value ) ) $provenance[$name] = $value;
		}
		return $provenance;
	}

	private function canonical_key( $value ): string|WP_Error {
		if ( ! is_string( $value ) || strlen( $value ) > 64 ) return self::error( 'translation_invalid_keys', 400 );
		if ( 1 === preg_match( '/^event:[1-9][0-9]{0,17}$/D', $value ) ) return $value;
		if ( 1 === preg_match( '/^series:[a-zA-Z0-9-]{1,36}$/D', $value ) ) return $value;
		return self::error( 'translation_invalid_keys', 400 );
	}

	/** Normalise one protocol language tag; an empty or unusable tag is invalid. */
	private function language( $value ): string|WP_Error {
		if ( ! is_string( $value ) ) return self::language_error();
		$language = self::normalize_tag( $value );
		if ( '' === $language ) return self::language_error();
		if ( ! IARF_Translation_Language_Policy::enabled( $language ) ) return self::language_error();
		return $language;
	}

	/**
	 * Deduplicated, lowercased primary subtags from loose request input.
	 *
	 * @param array<int,mixed> $languages Candidate language tags.
	 * @return list<string>
	 */
	private function primary_languages( array $languages ): array {
		$primary = [];
		foreach ( $languages as $language ) {
			if ( ! is_string( $language ) ) continue;
			$code = $this->primary_subtag( $language );
			if ( '' !== $code && ! in_array( $code, $primary, true ) ) $primary[] = $code;
		}
		return $primary;
	}

	/** The lowercased primary subtag of a language tag, or '' when it has none. */
	private function primary_subtag( string $language ): string {
		$code = strtolower( (string) strtok( str_replace( '_', '-', trim( $language ) ), '-' ) );
		return 1 === preg_match( '/^[a-z]{2,8}$/D', $code ) ? $code : '';
	}

	/**
	 * The stored target for a language: the exact tag, or the one primary match.
	 *
	 * @param list<string> $targets  Stored target languages.
	 * @param string       $language Primary subtag.
	 * @return string|null
	 */
	private function match_target_language( array $targets, string $language ): ?string {
		if ( in_array( $language, $targets, true ) ) return $language;
		$matches = [];
		foreach ( $targets as $target ) {
			if ( $this->primary_subtag( $target ) === $language ) $matches[] = $target;
		}
		return 1 === count( $matches ) ? $matches[0] : null;
	}

	private static function normalize_tag( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) return '';
		try {
			$language = IARF_Translation_Contract_V1::normalize_language( $value );
		} catch ( InvalidArgumentException $error ) {
			return '';
		}
		return 'und' === $language ? '' : $language;
	}

	private static function language_error(): WP_Error {
		return self::error( 'translation_language_invalid', 400 );
	}

	private function lock_name( string $key ): string {
		return 'iarf_event_translation_' . substr( hash( 'sha256', ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . ( $this->db->prefix ?? '' ) . '|' . $key ), 0, 40 );
	}

	/** @phpstan-impure Issues a database lock. */
	private function acquire_lock( string $name ): bool {
		$this->db->last_error = '';
		$sql = $this->prepared( 'SELECT GET_LOCK(%s,%d)', [ $name, 5 ] );
		$result = $this->db->get_var( $sql );
		return '1' === (string) $result && $this->clean( $this->db->last_error ?? null );
	}

	/** @phpstan-impure Issues a database unlock. */
	private function release_lock( string $name ): void {
		try {
			$this->db->last_error = '';
			$this->db->get_var( $this->prepared( 'SELECT RELEASE_LOCK(%s)', [ $name ] ) );
		} catch ( Throwable $error ) {}
	}

	/** @phpstan-impure Reads live engine facts. */
	private function transactional_storage(): bool {
		try {
			$tables = array_merge( $this->source->transactional_tables(), [ $this->table() ] );
			$slots = implode( ',', array_fill( 0, count( $tables ), '%s' ) );
			$rows = $this->db->get_results( $this->prepared( "SELECT TABLE_NAME AS table_name,ENGINE AS table_engine FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($slots)", $tables ), ARRAY_A );
			if ( ! is_array( $rows ) || ! $this->clean( $this->db->last_error ?? null ) || count( $rows ) !== count( $tables ) ) return false;
			$found = [];
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) || ! in_array( $row['table_name'] ?? null, $tables, true ) || 'InnoDB' !== ( $row['table_engine'] ?? null ) || isset( $found[$row['table_name']] ) ) return false;
				$found[$row['table_name']] = true;
			}
			return true;
		} catch ( Throwable $error ) { return false; }
	}

	private function table(): string { return IARF_Content_Translation_Schema::tables( $this->db )['translations']; }

	/** @phpstan-impure Clears diagnostics before preparing a checked statement. */
	private function prepared( string $format, array $params ): string {
		$this->db->last_error = '';
		$sql = $this->db->prepare( $format, ...$params );
		if ( ! is_string( $sql ) || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
		return $sql;
	}

	private function clean( $diagnostic ): bool { return is_string( $diagnostic ) && '' === $diagnostic; }

	private static function empty_head(): array {
		return [ 'working_revision' => 0, 'published_revision' => 0, 'state' => [ 'working' => null, 'published' => null, 'receipts' => [] ] ];
	}

	private static function reconcile(): WP_Error {
		return new WP_Error( 'translation_reconciliation_required', 'Translation transaction requires reconciliation.', [ 'status' => 503, 'reconciliation_required' => true, 'retryable' => false ] );
	}

	private static function error( string $code, int $status ): WP_Error {
		return new WP_Error( $code, 'Event translation operation could not be completed.', [ 'status' => $status, 'retryable' => false ] );
	}
}
