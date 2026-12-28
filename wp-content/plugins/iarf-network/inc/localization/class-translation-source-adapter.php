<?php
if ( ! defined( 'ABSPATH' ) ) exit;
if ( ! class_exists( 'IARF_Translation_Contract_V1', false ) ) {
	require_once dirname( __DIR__ ) . '/translation-v1/class-translation-contract-v1.php';
}
require_once __DIR__ . '/class-translation-language-policy.php';
if ( ! class_exists( 'IARF_Translation_Record', false ) ) {
	require_once __DIR__ . '/class-translation-record.php';
}

/**
 * The run journal is generic; the source kind decides identities, units,
 * result shape and how a saved result reaches native storage.
 *
 * Adapters answer in run-key space: a stable string key per unit. Activity
 * units keep their activity id as the key; event units use their content key
 * (`event:<id>` or `series:<recurrence_id>`), with `event:<id>` standing in
 * for a refused id.
 */
interface IARF_Translation_Source_Adapter {
	public function kind(): string;
	public function ids_argument(): string;
	public function validate_ids( $value ): array|WP_Error;

	/** @param list<int> $identities */
	public function guard( array $identities, callable $callback );

	public function sources( array $identities, string $source_language, string $target_language, int $actor ): array|WP_Error;
	public function validate_languages( string $source_language, string $target_language ): true|WP_Error;
	/** @param array<string,mixed> $item @return array<string,mixed> */
	public function context_ref( array $item ): array;

	/** The manifest of one run pass, from its frozen options. */
	public function manifest_for_pass( string $pass, array $frozen ): array;

	/**
	 * Normalised item data for run planning and hand-in: English passages, the
	 * head's slots and revisions, person passages and the live machine check.
	 *
	 * @param list<int|string> $identities Activity ids, or event store keys.
	 * @return array{items:array<int|string,array<string,mixed>>,errors:array<int|string,array{code:string,status:int}>}|WP_Error
	 */
	public function item_data( array $identities, string $source_language, string $target_language, int $actor ): array|WP_Error;

	/** The unit identifier of one passage of one item. */
	public function unit_id_for( string $item_key, string $passage ): string;

	/** The Record store kind of this adapter ('activity' or 'cal_event'). */
	public function store_kind(): string;

	/**
	 * One packet unit for one passage. A check unit carries its current text; a
	 * translate unit may carry the text it had before the English changed.
	 */
	public function build_unit( array $manifest, string $unit_id, string $english, string $format, array $about, ?string $current, ?string $translate_current ): array;

	/**
	 * The store's whole-text rules on the texts a write would lay down.
	 *
	 * @param array<string,mixed> $item_data Normalised item data from item_data().
	 * @param array<string,string> $texts   Passage key to candidate text.
	 * @return array<string,string>|WP_Error Passage key to validated text.
	 */
	public function validate_texts( array $item_data, array $texts ): array|WP_Error;

	/**
	 * One review-contract write through the store's own review_write(), as a model.
	 *
	 * @param array<string,mixed> $args The review_write arguments.
	 * @return array<string,mixed>|WP_Error
	 */
	public function write_review( string $intent, string $item_key, string $target_language, array $args, int $actor ): array|WP_Error;
}

/** Activity bodies: today's behaviour, now behind the adapter. */
final class IARF_Activity_Translation_Adapter implements IARF_Translation_Source_Adapter {
	private $service;

	public function __construct( $service ) {
		$this->service = $service;
	}

	public function kind(): string { return 'activity'; }
	public function ids_argument(): string { return 'activity_ids'; }

	public function validate_ids( $value ): array|WP_Error {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) < 1 || count( $value ) > 100 ) return self::error( 'invalid_ids', 400 );
		foreach ( $value as $id ) if ( ! is_int( $id ) || $id < 1 ) return self::error( 'invalid_ids', 400 );
		// Activity starts refuse duplicate ids, as they did before the run journal was shared.
		if ( count( array_unique( $value ) ) !== count( $value ) ) return self::error( 'invalid_ids', 400 );
		sort( $value, SORT_NUMERIC );
		return $value;
	}

	public function guard( array $identities, callable $callback ) {
		return $this->service->guard( $identities, $callback );
	}

	public function sources( array $identities, string $source_language, string $target_language, int $actor ): array|WP_Error {
		$reply = $this->service->execute( 'sources', [ 'activity_ids' => $identities, 'source_language' => $source_language, 'target_language' => $target_language ], $actor );
		if ( is_wp_error( $reply ) ) return $reply;
		$units = [];
		foreach ( (array) ( $reply['units'] ?? [] ) as $id => $source ) {
			if ( ! is_array( $source ) ) return self::error( 'source_contract', 503 );
			$snapshot = self::snapshot( $source );
			if ( is_wp_error( $snapshot ) ) return $snapshot;
			$snapshot['working_revision'] = (int) ( $source['working_revision'] ?? 0 );
			$snapshot['active_revision'] = (int) ( $source['active_revision'] ?? 0 );
			$units[(string) $id] = $snapshot;
		}
		$errors = [];
		foreach ( (array) ( $reply['errors'] ?? [] ) as $id => $error ) {
			if ( ! is_array( $error ) ) return self::error( 'source_contract', 503 );
			$errors[(string) $id] = [ 'code' => (string) ( $error['code'] ?? 'source_unavailable' ), 'status' => (int) ( $error['status'] ?? 404 ) ];
		}
		$run_keys = [];
		foreach ( $identities as $id ) $run_keys[(string) $id] = (string) $id;
		return [ 'units' => $units, 'errors' => $errors, 'run_keys' => $run_keys ];
	}

	public function validate_languages( string $source_language, string $target_language ): true|WP_Error {
		return IARF_Translation_Language_Policy::activity_pair( $source_language, $target_language );
	}

	public function context_ref( array $item ): array { return [ 'activity_id' => $item['activity_id'] ?? 0, 'source_hash' => $item['source_hash'] ?? '' ]; }

	public function manifest_for_pass( string $pass, array $frozen ): array {
		$options = [
			'formats'         => [ 'text' => 'html' ],
			'max_units'       => (int) ( $frozen['max_units'] ?? 0 ),
			'source_language' => (string) ( $frozen['source_language'] ?? '' ),
			'target_language' => (string) ( $frozen['target_language'] ?? '' ),
			'glossary'        => is_array( $frozen['glossary'] ?? null ) ? $frozen['glossary'] : [],
		];
		$extra = [ 'Context gives earlier posts of the same thread as read-only evidence for meaning; never translate or return it.', 'A unit whose format is plain is a post topic title: plain text within 200 characters, with no markup or character entities.' ];
		if ( 'check' === $pass ) {
			return IARF_Translation_Contract_V1::manifest_check( 'activity_body_translation', '^activity:[1-9][0-9]*:(?:title|body)$', [ 'text' ], $extra, $options );
		}
		$options['pass'] = 'translate';
		return IARF_Translation_Contract_V1::manifest_lean( 'activity_body_translation', '^activity:[1-9][0-9]*:(?:title|body)$', [ 'text' ], $extra, $options );
	}

	public function item_data( array $identities, string $source_language, string $target_language, int $actor ): array|WP_Error {
		$ids = array_map( 'intval', $identities );
		$reply = $this->service->execute( 'sources', [ 'activity_ids' => $ids, 'source_language' => $source_language, 'target_language' => $target_language, 'for_run' => true ], $actor );
		if ( is_wp_error( $reply ) ) return $reply;
		$versions = $this->service->run_live_versions( $ids, $target_language );
		$person_versions = $this->service->run_person_versions( $ids, $target_language );
		$items = [];
		foreach ( (array) ( $reply['units'] ?? [] ) as $id => $source ) {
			if ( ! is_array( $source ) ) return self::error( 'source_contract', 503 );
			$snapshot = self::snapshot( $source );
			if ( is_wp_error( $snapshot ) ) return $snapshot;
			$head_row = (array) ( $source['translations'][ $target_language ] ?? [] );
			$working = is_array( $head_row['working'] ?? null ) ? $head_row['working'] : null;
			$live = is_array( $head_row['active'] ?? null ) ? $head_row['active'] : null;
			$version = $versions[ (string) $id ] ?? null;
			$machine_check = null;
			if ( is_array( $version ) && isset( $version['machine_check'] ) ) {
				$machine_check = is_string( $version['machine_check'] ) ? json_decode( $version['machine_check'], true ) : $version['machine_check'];
			}
			if ( null === $machine_check && is_array( $live ) && isset( $live['machine_check'] ) ) $machine_check = $live['machine_check'];
			$english = [ 'body' => (string) $source['source_html'] ];
			if ( isset( $source['title'] ) && is_string( $source['title'] ) && '' !== $source['title'] ) $english = [ 'title' => $source['title'] ] + $english;
			$items[ (string) $id ] = [
				'item_key' => (string) $id,
				'identity' => (int) $id,
				'english' => $english,
				'source_hash' => (string) $snapshot['source_hash'],
				'snapshot' => $snapshot,
				'context' => $snapshot['context'],
				'about_item' => self::plain_about( (string) $source['source_html'] ),
				'about_kind' => 'activity_comment' === (string) ( $snapshot['binding']['type'] ?? '' ) ? 'Reply' : 'Feed post',
				'head' => [
					'working' => $working,
					'live' => $live,
					'working_revision' => (int) ( $head_row['working_revision'] ?? $source['working_revision'] ?? 0 ),
					'live_revision' => (int) ( $head_row['active_revision'] ?? $source['active_revision'] ?? 0 ),
					'working_status' => is_array( $working ) && isset( $working['status'] ) ? (string) $working['status'] : null,
					'working_written_as' => is_array( $working ) && isset( $working['written_as'] ) ? (string) $working['written_as'] : null,
					'live_mode' => is_array( $live ) && isset( $live['mode'] ) ? (string) $live['mode'] : null,
					'live_version_id' => is_array( $live ) && isset( $live['version_id'] ) ? (int) $live['version_id'] : ( is_array( $version ) ? (int) $version['id'] : null ),
					'has_draft' => IARF_Translation_Record::has_draft( 'activity', [ 'state' => [ 'working' => $working, 'active' => $live ] ] ),
				],
				'person_passages' => IARF_Translation_Record::person_passages_from_version(
					$person_versions[ (string) $id ] ?? null,
					'activity',
					null !== $live ? IARF_Translation_Record::texts( 'activity', $live ) : [],
					IARF_Translation_Record::unit_hashes( 'activity', $english )
				),
				'machine_check' => $machine_check,
			];
		}
		$errors = [];
		foreach ( (array) ( $reply['errors'] ?? [] ) as $id => $error ) {
			if ( ! is_array( $error ) ) return self::error( 'source_contract', 503 );
			$errors[ (string) $id ] = [ 'code' => (string) ( $error['code'] ?? 'source_unavailable' ), 'status' => (int) ( $error['status'] ?? 404 ) ];
		}
		return [ 'items' => $items, 'errors' => $errors ];
	}

	/** The plain text of a post, for a unit's about item. */
	private static function plain_about( string $html ): string {
		$plain = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $html ) : strip_tags( $html );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $plain, ENT_QUOTES, 'UTF-8' ) ) );
		return '' !== $text ? $text : $html;
	}

	public function unit_id_for( string $item_key, string $passage ): string { return 'activity:' . $item_key . ':' . $passage; }

	public function store_kind(): string { return 'activity'; }

	public function build_unit( array $manifest, string $unit_id, string $english, string $format, array $about, ?string $current, ?string $translate_current ): array {
		$options = [ 'format' => $format, 'about' => $about ];
		if ( null !== $current ) return IARF_Translation_Contract_V1::check_unit( $manifest, $unit_id, [ 'text' => $english ], [ 'text' => $current ], $options );
		if ( null !== $translate_current && '' !== $translate_current ) $options['current'] = [ 'text' => $translate_current ];
		return IARF_Translation_Contract_V1::lean_unit( $manifest, $unit_id, [ 'text' => $english ], $options );
	}

	public function validate_texts( array $item_data, array $texts ): array|WP_Error {
		$body = IARF_Activity_Translation_Content::validate( (string) ( $item_data['english']['body'] ?? '' ), (string) ( $texts['body'] ?? '' ) );
		if ( is_wp_error( $body ) ) return $body;
		$english_title = (string) ( $item_data['english']['title'] ?? '' );
		if ( '' === $english_title ) return [ 'title' => '', 'body' => (string) $body ];
		// Per passage, through the contract: a bad title is this unit's problem
		// (the run returns it and retries the unit), never the batch's. The
		// 200-character cap is the write contract's, declared here per unit
		// because the lean manifest's max_characters is keyed by field and the
		// body shares the `text` field. An empty title here is a slot that
		// carries no title passage (a body-only text, or a body hand-in before
		// its title sibling): the handed title unit's own empty text is already
		// refused by result_problem before this validation runs. Control,
		// markup and entity faults the English title itself already has are
		// excused, as result_problem excuses them; length never is, unless
		// the text is the English verbatim (the fill).
		$title = (string) ( $texts['title'] ?? '' );
		if ( '' === $title ) return [ 'title' => '', 'body' => (string) $body ];
		// Each fault category is excused independently, as result_problem does,
		// so a fault the English also has never waves the next category through.
		if ( $title !== $english_title ) {
			$map = [ 'control' => 'invalid_text', 'markup' => 'not_plain', 'entity' => 'not_plain' ];
			foreach ( array_keys( $map ) as $category ) {
				if ( self::fault_present( $category, $title ) && ! self::fault_present( $category, $english_title ) ) {
					return new WP_Error( 'translation_title_invalid', 'Translation title is invalid.', [ 'status' => 422, 'passages' => [ [ 'key' => 'title', 'reason' => $map[ $category ], 'text' => $title, 'placed' => 'title' ] ] ] );
				}
			}
			if ( '' === preg_replace( '/[\p{Z}\t\r\n\p{Cf}\p{M}]/u', '', $title ) ) {
				return new WP_Error( 'translation_title_invalid', 'Translation title is invalid.', [ 'status' => 422, 'passages' => [ [ 'key' => 'title', 'reason' => 'empty', 'text' => $title, 'placed' => 'title' ] ] ] );
			}
		}
		$count = preg_match_all( '/./us', $title );
		if ( ( false === $count || $count > 200 ) && $title !== $english_title ) {
			return new WP_Error( 'translation_title_invalid', 'Translation title is invalid.', [ 'status' => 422, 'passages' => [ [ 'key' => 'title', 'reason' => 'too_long', 'text' => $title, 'placed' => 'title' ] ] ] );
		}
		return [ 'title' => $title, 'body' => (string) $body ];
	}

	public function write_review( string $intent, string $item_key, string $target_language, array $args, int $actor ): array|WP_Error {
		return IARF_Translation_Record::as_model( fn() => $this->service->review_write( $intent, (int) $item_key, $target_language, $args, $actor ) );
	}

	/** Journal snapshots retain identity and guards only. */
	public static function snapshot( array $source ): array|WP_Error {
		$snapshot = [];
		foreach ( [ 'activity_id', 'source_language', 'source_hash', 'source_html', 'binding', 'binding_hash', 'context', 'context_hash' ] as $key ) {
			if ( ! array_key_exists( $key, $source ) ) return self::error( 'source_contract', 503 );
		}
		if ( ! is_string( $source['source_html'] ) || ! self::utf8( $source['source_html'] ) || ! is_array( $source['context'] ) || ! is_array( $source['binding'] ) ) return self::error( 'source_contract', 503 );
		foreach ( [ 'activity_id', 'source_language', 'source_hash', 'binding_hash', 'context_hash' ] as $key ) $snapshot[$key] = $source[$key];
		$snapshot['source_html'] = $source['source_html'];
		if ( array_key_exists( 'title', $source ) ) {
			if ( ! is_string( $source['title'] ) || ! self::utf8( $source['title'] ) ) return self::error( 'source_contract', 503 );
			$snapshot['title'] = $source['title'];
			if ( isset( $source['title_source_hash'] ) && is_string( $source['title_source_hash'] ) ) $snapshot['title_source_hash'] = $source['title_source_hash'];
		}
		$snapshot['binding'] = $source['binding'];
		$snapshot['context'] = array_map( static fn( $item ) => [ 'activity_id' => $item['activity_id'], 'source_hash' => $item['source_hash'], 'html' => $item['html'] ], $source['context'] );
		return $snapshot;
	}

	/** Whether a text carries the given plain-format fault, by the contract's own patterns. */
	private static function fault_present( string $problem, string $english ): bool {
		return match ( $problem ) {
			'control' => ! self::utf8( $english ) || 1 === preg_match( '/\r(?!\n)/', $english ) || 1 === preg_match( '/(?![\t\n\r])[\p{Cc}]/u', $english ) || 1 === preg_match( '/[\x{2028}\x{2029}\x{202A}-\x{202E}]/u', $english ) || 1 === preg_match( '/[\r\n]/', $english ),
			'markup' => 1 === preg_match( '/<(?:[A-Za-z][^<>]*>|\/[A-Za-z]|!--|![A-Za-z]|\?)/', $english ),
			'entity' => 1 === preg_match( '/&(?:[A-Za-z][A-Za-z0-9]{1,31}|#[0-9]{1,7}|#[Xx][0-9A-Fa-f]{1,6});/', $english ),
			default => false,
		};
	}

	private static function utf8( string $value ): bool { return 1 === preg_match( '//u', $value ); }
	private static function error( string $reason, int $status ): WP_Error { return new WP_Error( 'translation_run_' . $reason, 'Translation run operation failed.', [ 'status' => $status, 'reason' => $reason ] ); }
}

/** Calendar events: title plus HTML description, per content key. */
final class IARF_Event_Translation_Adapter implements IARF_Translation_Source_Adapter {
	/** The calendar manifest's unit-id grammar; the submit request schema reuses it. */
	public const UNIT_ID_PATTERN = '^cal_event:(?:event:[1-9][0-9]*|series:[a-z0-9-]{1,36})$';

	private $service;

	public function __construct( $service ) {
		$this->service = $service;
	}

	public function kind(): string { return 'cal_event'; }
	public function ids_argument(): string { return 'event_ids'; }

	public function validate_ids( $value ): array|WP_Error {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) < 1 || count( $value ) > 100 ) return self::error( 'invalid_ids', 400 );
		foreach ( $value as $id ) if ( ! is_int( $id ) || $id < 1 ) return self::error( 'invalid_ids', 400 );
		$value = array_values( array_unique( $value ) );
		sort( $value, SORT_NUMERIC );
		return $value;
	}

	public function guard( array $identities, callable $callback ) {
		$keys = [];
		foreach ( $this->service->key_map( $identities ) as $key ) $keys[$key] = true;
		return $this->service->guard( array_keys( $keys ), $callback );
	}

	public function sources( array $identities, string $source_language, string $target_language, int $actor ): array|WP_Error {
		$reply = $this->service->execute( 'sources', [ 'event_ids' => $identities, 'source_language' => $source_language, 'target_language' => $target_language ], $actor );
		if ( is_wp_error( $reply ) ) return $reply;
		$run_keys = [];
		foreach ( $identities as $id ) {
			$key = $reply['keys'][(string) $id] ?? '';
			$run_keys[(string) $id] = '' !== $key ? $key : 'event:' . $id;
		}
		$units = [];
		foreach ( (array) ( $reply['units'] ?? [] ) as $key => $source ) {
			if ( ! is_array( $source ) ) return self::error( 'source_contract', 503 );
			$source['working_revision'] = (int) ( $source['working_revision'] ?? 0 );
			$source['published_revision'] = (int) ( $source['published_revision'] ?? 0 );
			$units[(string) $key] = $source;
		}
		$errors = [];
		foreach ( (array) ( $reply['errors'] ?? [] ) as $key => $error ) {
			if ( ! is_array( $error ) ) return self::error( 'source_contract', 503 );
			$run_key = self::is_content_key( (string) $key ) ? (string) $key : 'event:' . $key;
			$errors[$run_key] = [ 'code' => (string) ( $error['code'] ?? 'event_source_not_found' ), 'status' => (int) ( $error['status'] ?? 404 ) ];
		}
		return [ 'units' => $units, 'errors' => $errors, 'run_keys' => $run_keys ];
	}

	public function validate_languages( string $source_language, string $target_language ): true|WP_Error {
		return IARF_Translation_Language_Policy::event_pair( $source_language, $target_language );
	}

	public function context_ref( array $item ): array { return []; }

	/** The event unit pattern of the run manifests: one passage per unit. */
	public const RUN_UNIT_PATTERN = '^(?:event:[1-9][0-9]{0,17}|series:[a-zA-Z0-9-]{1,36}):(?:title|description)$';

	public function manifest_for_pass( string $pass, array $frozen ): array {
		$options = [
			'formats'         => [ 'text' => 'html' ],
			'max_units'       => (int) ( $frozen['max_units'] ?? 0 ),
			'source_language' => (string) ( $frozen['source_language'] ?? '' ),
			'target_language' => (string) ( $frozen['target_language'] ?? '' ),
			'glossary'        => is_array( $frozen['glossary'] ?? null ) ? $frozen['glossary'] : [],
		];
		if ( 'check' === $pass ) {
			return IARF_Translation_Contract_V1::manifest_check( 'cal_event_translation', self::RUN_UNIT_PATTERN, [ 'text' ], [], $options );
		}
		$options['pass'] = 'translate';
		return IARF_Translation_Contract_V1::manifest_lean( 'cal_event_translation', self::RUN_UNIT_PATTERN, [ 'text' ], [], $options );
	}

	public function item_data( array $identities, string $source_language, string $target_language, int $actor ): array|WP_Error {
		$keys = array_map( 'strval', $identities );
		$reply = $this->service->execute( 'sources', [ 'keys' => $keys, 'source_language' => $source_language, 'target_language' => $target_language ], $actor );
		if ( is_wp_error( $reply ) ) return $reply;
		$heads_map = $this->service->run_heads( $keys, $target_language );
		$versions = $this->service->run_live_versions( $keys, $target_language );
		$person_versions = $this->service->run_person_versions( $keys, $target_language );
		$items = [];
		foreach ( (array) ( $reply['units'] ?? [] ) as $key => $source ) {
			if ( ! is_array( $source ) ) return self::error( 'source_contract', 503 );
			$status = $heads_map[ (string) $key ] ?? [ 'working' => null, 'published' => null, 'working_revision' => $source['working_revision'] ?? 0, 'published_revision' => $source['published_revision'] ?? 0 ];
			$working = is_array( $status['working'] ?? null ) ? $status['working'] : null;
			$live = is_array( $status['published'] ?? null ) ? $status['published'] : null;
			$version = $versions[ (string) $key ] ?? null;
			$machine_check = null;
			if ( is_array( $version ) && isset( $version['machine_check'] ) ) {
				$machine_check = is_string( $version['machine_check'] ) ? json_decode( $version['machine_check'], true ) : $version['machine_check'];
			}
			if ( null === $machine_check && is_array( $live ) && isset( $live['machine_check'] ) ) $machine_check = $live['machine_check'];
			$items[ (string) $key ] = [
				'item_key' => (string) $key,
				'identity' => (int) ( $source['event_id'] ?? 0 ),
				'english' => [ 'title' => (string) ( $source['source_title'] ?? '' ), 'description' => (string) ( $source['source_html'] ?? '' ) ],
				'source_hash' => (string) ( $source['source_hash'] ?? '' ),
				'snapshot' => $source,
				'context' => [],
				'about_item' => (string) ( $source['source_title'] ?? '' ),
				'about_kind' => 'Event',
				'head' => [
					'working' => $working,
					'live' => $live,
					'working_revision' => (int) ( $status['working_revision'] ?? $source['working_revision'] ?? 0 ),
					'live_revision' => (int) ( $status['published_revision'] ?? $source['published_revision'] ?? 0 ),
					'working_status' => is_array( $working ) && isset( $working['status'] ) ? (string) $working['status'] : null,
					'working_written_as' => is_array( $working ) && isset( $working['written_as'] ) ? (string) $working['written_as'] : null,
					'live_mode' => is_array( $live ) && isset( $live['mode'] ) ? (string) $live['mode'] : null,
					'live_version_id' => is_array( $live ) && isset( $live['version_id'] ) ? (int) $live['version_id'] : ( is_array( $version ) ? (int) $version['id'] : null ),
					'has_draft' => IARF_Translation_Record::has_draft( 'cal_event', [ 'state' => [ 'working' => $working, 'published' => $live ] ] ),
				],
				'person_passages' => IARF_Translation_Record::person_passages_from_version(
					$person_versions[ (string) $key ] ?? null,
					'cal_event',
					null !== $live ? IARF_Translation_Record::texts( 'cal_event', $live ) : [],
					IARF_Translation_Record::unit_hashes( 'cal_event', [ 'title' => (string) ( $source['source_title'] ?? '' ), 'description' => (string) ( $source['source_html'] ?? '' ) ] )
				),
				'machine_check' => $machine_check,
			];
		}
		$errors = [];
		foreach ( (array) ( $reply['errors'] ?? [] ) as $key => $error ) {
			if ( ! is_array( $error ) ) return self::error( 'source_contract', 503 );
			$errors[ (string) $key ] = [ 'code' => (string) ( $error['code'] ?? 'event_source_not_found' ), 'status' => (int) ( $error['status'] ?? 404 ) ];
		}
		return [ 'items' => $items, 'errors' => $errors ];
	}

	public function unit_id_for( string $item_key, string $passage ): string { return $item_key . ':' . $passage; }

	public function store_kind(): string { return 'cal_event'; }

	public function build_unit( array $manifest, string $unit_id, string $english, string $format, array $about, ?string $current, ?string $translate_current ): array {
		$options = [ 'format' => $format, 'about' => $about ];
		if ( null !== $current ) return IARF_Translation_Contract_V1::check_unit( $manifest, $unit_id, [ 'text' => $english ], [ 'text' => $current ], $options );
		if ( null !== $translate_current && '' !== $translate_current ) $options['current'] = [ 'text' => $translate_current ];
		return IARF_Translation_Contract_V1::lean_unit( $manifest, $unit_id, [ 'text' => $english ], $options );
	}

	public function validate_texts( array $item_data, array $texts ): array|WP_Error {
		$validated = $this->service->run_review_validate( [
			'title' => (string) ( $texts['title'] ?? '' ),
			'description' => (string) ( $texts['description'] ?? '' ),
		], (array) ( $item_data['snapshot'] ?? [] ) );
		if ( is_wp_error( $validated ) ) return $validated;
		return [ 'title' => (string) ( $validated['title'] ?? '' ), 'description' => (string) ( $validated['description'] ?? '' ) ];
	}

	public function write_review( string $intent, string $item_key, string $target_language, array $args, int $actor ): array|WP_Error {
		return IARF_Translation_Record::as_model( fn() => $this->service->review_write( $intent, $item_key, $target_language, $args, $actor ) );
	}

	private static function is_content_key( string $value ): bool {
		return 1 === preg_match( '/^(?:event:[1-9][0-9]{0,17}|series:[a-z0-9-]{1,36})$/D', $value );
	}

	private static function error( string $reason, int $status ): WP_Error { return new WP_Error( 'translation_run_' . $reason, 'Translation run operation failed.', [ 'status' => $status, 'reason' => $reason ] ); }
}
