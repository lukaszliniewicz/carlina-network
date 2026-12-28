<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The `subtitle` kind's intents (TR-63a2 slice 3, review contract section
 * 7.4 and design section 3): working text kept in the Network, and
 * publications and acceptances stored in the outbox and sent at once
 * unless the connection is known offline or an earlier entry for the
 * branch waits. Answers follow the contract exactly: applied, applied
 * in part (`live_changed` passages back, draft kept), nothing applied
 * (409 `review_conflict`), or no answer (`queued`, the item waiting).
 * The outbox send and its outcomes live here so the scheduled job of
 * slice 4 drives the same code.
 */
final class IARF_Pandrator_Subtitle_Service {

	/** Run one intent on one subtitle item. Returns the contract response array or a WP_Error. */
	public static function intent( array $parsed, string $language, array $body ) {
		if ( ! IARF_Pandrator_Subtitle_Store::ready() ) return IARF_Translation_Review_Provider::fail( 'review_unavailable', __( 'Reviewing translations is not available here yet.', 'iarf-network' ) );
		$bound = null;
		foreach ( IARF_Pandrator_Subtitle_Store::bound_languages_for( $language ) as $candidate ) {
			if ( (int) ( $candidate['source_track_id'] ?? 0 ) === (int) $parsed['key'] ) { $bound = $candidate; break; }
		}
		if ( null === $bound ) return IARF_Translation_Review_Provider::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		$user_id = (int) get_current_user_id();
		if ( ! IARF_Translation_Review_Provider::subtitle_can_read( $user_id, $bound ) ) return IARF_Translation_Review_Provider::fail( 'review_not_found', __( 'There is no such item.', 'iarf-network' ) );
		$item = IARF_Pandrator_Subtitle_Store::ensure_item( $bound );
		if ( null === $item ) return IARF_Translation_Review_Provider::fail( 'review_unavailable', __( 'Reviewing translations is not available here yet.', 'iarf-network' ) );
		$ctx = self::context( $bound, $item );
		if ( is_wp_error( $ctx ) ) return $ctx;
		// One writer per item at a time (fix 7): the lock covers the waiting
		// check, the revision check and every store up to the outbox insert;
		// the send itself happens after it is released.
		$lock_name = self::item_lock_name( (int) $item['id'] );
		if ( ! self::acquire_item_lock( $lock_name ) ) {
			return IARF_Translation_Review_Provider::fail( 'review_unavailable', __( 'This item is being changed by someone else right now. Please try again in a moment.', 'iarf-network' ) );
		}
		$ctx['lock_name'] = $lock_name;
		$ctx['lock_held'] = true;
		try {
			$fresh_item = IARF_Pandrator_Subtitle_Store::item_by_id( (int) $item['id'] );
			if ( null !== $fresh_item ) {
				$reloaded = self::context( $bound, $fresh_item );
				if ( is_wp_error( $reloaded ) ) return $reloaded;
				$reloaded['lock_name'] = $lock_name;
				$reloaded['lock_held'] = true;
				$ctx = $reloaded;
				$item = $ctx['item'];
			}
			$intent = (string) $body['intent'];
			$person = IARF_Translation_Record::is_person();
			$waiting = IARF_Pandrator_Subtitle_Store::outbox_waiting_for_item( (int) $item['id'] );
			if ( 'take_back' === $intent ) return self::take_back( $ctx, $body, $waiting );

			$denied = self::gate( $intent, (string) ( $body['as'] ?? '' ), $ctx, $person );
			if ( true !== $denied ) return self::denied_error( $denied, $ctx );

			if ( null !== $waiting ) {
				if ( in_array( $intent, [ 'publish', 'accept' ], true ) && self::identical_resend( $waiting, $body ) ) {
					return [ 'contract' => 1, 'result' => 'queued', 'item' => self::item_none( $ctx ) ];
				}
				return self::refuse( 'review_waiting', __( 'This item is waiting to be applied.', 'iarf-network' ), $ctx );
			}

			if ( ! hash_equals( (string) $ctx['source_hash'], (string) $body['source_hash'] ) ) {
				return self::refuse( 'review_source_changed', __( 'The English changed since you opened this.', 'iarf-network' ), $ctx, self::echo_sent( $ctx, (array) ( $body['passages'] ?? [] ) ) );
			}
			if ( 'check' !== $intent && (int) $body['revision'] !== (int) $item['revision'] ) {
				return self::refuse( 'review_conflict', __( 'This was changed by someone else since you opened it.', 'iarf-network' ), $ctx, self::echo_sent( $ctx, (array) ( $body['passages'] ?? [] ) ) );
			}

			switch ( $intent ) {
				case 'save': return self::do_save( $ctx, $body );
				case 'submit': return self::do_submit( $ctx, $body );
				case 'mark_reviewed': return self::do_mark_reviewed( $ctx, $body );
				case 'publish': return self::do_publish( $ctx, $body );
				case 'accept': return self::do_accept( $ctx, $body );
				case 'return': return self::do_return( $ctx, $body );
				case 'check': return self::do_check( $ctx, $body );
				case 'withdraw': return self::do_withdraw( $ctx, $body );
				case 'discard': return self::do_discard( $ctx, $body );
			}
			return IARF_Translation_Review_Provider::invalid( [ 'intent' ] );
		} finally {
			self::release_item_lock( $ctx );
		}
	}

	/** The named lock serializing writes to one item (fix 7). */
	public static function item_lock_name( int $item_id ): string {
		$db = IARF_Pandrator_Subtitle_Store::db();
		$identity = implode( '|', [ (string) ( defined( 'DB_NAME' ) ? DB_NAME : ( $db->dbname ?? '' ) ), (string) ( $db->prefix ?? '' ) ] );
		return 'iarf_pandr_item_' . substr( hash( 'sha256', $identity ), 0, 24 ) . '_' . $item_id;
	}

	private static function acquire_item_lock( string $lock_name ): bool {
		$db = IARF_Pandrator_Subtitle_Store::db();
		if ( ! is_object( $db ) || ! method_exists( $db, 'get_var' ) || ! method_exists( $db, 'prepare' ) ) return false;
		try {
			$locked = $db->get_var( $db->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
		} catch ( Throwable $error ) {
			unset( $error );
			return false;
		}
		return 1 === (int) $locked || '1' === (string) $locked;
	}

	private static function release_item_lock( array &$ctx ): void {
		if ( empty( $ctx['lock_held'] ) || empty( $ctx['lock_name'] ) ) return;
		$ctx['lock_held'] = false;
		$db = IARF_Pandrator_Subtitle_Store::db();
		if ( ! is_object( $db ) || ! method_exists( $db, 'get_var' ) || ! method_exists( $db, 'prepare' ) ) return;
		try {
			$db->get_var( $db->prepare( 'SELECT RELEASE_LOCK(%s)', $ctx['lock_name'] ) );
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/** Bump an item's revision against its freshest row (job outcomes land after the lock is released). */
	private static function bump_fresh( int $item_id ): void {
		for ( $try = 0; $try < 2; $try++ ) {
			$fresh = IARF_Pandrator_Subtitle_Store::item_by_id( $item_id );
			if ( null === $fresh ) return;
			if ( IARF_Pandrator_Subtitle_Store::update_item_if_revision( $item_id, (int) $fresh['revision'], [] ) ) return;
		}
	}

	/** Apply outcome data against the expected revision, reloading once on a lost race. */
	private static function outcome_update( int $item_id, int $expected_revision, array $data ): bool {
		if ( IARF_Pandrator_Subtitle_Store::update_item_if_revision( $item_id, $expected_revision, $data ) ) return true;
		$fresh = IARF_Pandrator_Subtitle_Store::item_by_id( $item_id );
		if ( null === $fresh ) return false;
		return IARF_Pandrator_Subtitle_Store::update_item_if_revision( $item_id, (int) $fresh['revision'], $data );
	}

	/** Load the English, live texts, working text and version one intent works against. */
	private static function context( array $bound, array $item ) {
		$cache_row = IARF_Pandrator_Subtitle_Store::cache_get( (int) $item['id'] );
		$doc = null !== $cache_row && (string) ( $cache_row['branch_id'] ?? '' ) === (string) $item['branch_id'] ? IARF_Pandrator_Subtitle_Store::cache_doc( $cache_row ) : null;
		if ( null !== $doc && [] === $doc['passages'] ) $doc = null;
		// A cached head that is no longer the item's live head is not the text an intent works against: read it again.
		if ( null !== $doc && (string) ( $doc['head']['artifact_id'] ?? '' ) !== (string) ( $item['live_artifact_id'] ?? '' ) ) $doc = null;
		$client = IARF_Translation_Review_Provider::pandrator_client();
		$account_map = class_exists( 'IARF_Pandrator_Settings', false ) ? (array) IARF_Pandrator_Settings::get()['account_map'] : [];
		if ( null === $doc ) {
			if ( null === $client ) return IARF_Translation_Review_Provider::fail( 'review_unavailable', __( 'These subtitles can\'t be opened just now. Please try again later.', 'iarf-network' ) );
			$fetched = IARF_Translation_Review_Provider::subtitle_fetch_doc( $client, (string) $bound['branch_id'] );
			if ( is_wp_error( $fetched ) ) {
				if ( 'not_found' === (string) ( $fetched->get_error_data()['classification'] ?? '' ) ) {
					$doc = [ 'head' => null, 'source' => null, 'passages' => [] ];
				} else {
					return IARF_Translation_Review_Provider::fail( 'review_unavailable', __( 'These subtitles can\'t be opened just now. Please try again later.', 'iarf-network' ) );
				}
			} else {
				$doc = $fetched;
				IARF_Pandrator_Subtitle_Store::cache_put( $item, $doc );
				$synced = IARF_Pandrator_Subtitle_Store::sync_from_doc( $item, $doc, $account_map );
				if ( null !== $synced ) $item = $synced;
			}
		}
		$passages = is_array( $doc['passages'] ?? null ) ? $doc['passages'] : [];
		$english = [];
		$live = [];
		foreach ( $passages as $passage ) {
			if ( ! is_array( $passage ) ) continue;
			$key = (string) ( $passage['id'] ?? '' );
			if ( '' === $key ) continue;
			$english[ $key ] = (string) ( $passage['source_text'] ?? '' );
			$live[ $key ] = (string) ( $passage['text'] ?? '' );
		}
		$withdrawn = '' !== (string) ( $item['withdrawn_artifact_id'] ?? '' ) && (string) ( $item['withdrawn_artifact_id'] ?? '' ) === (string) ( $doc['head']['artifact_id'] ?? '' );
		if ( $withdrawn ) $live = [];
		return [
			'bound' => $bound,
			'item' => $item,
			'doc' => $doc,
			'english' => $english,
			'fingerprints' => IARF_Pandrator_Subtitle_Store::english_fingerprints( $passages ),
			'live' => $live,
			'head' => is_array( $doc['head'] ?? null ) ? $doc['head'] : null,
			'source_hash' => IARF_Pandrator_Subtitle_Store::english_hash( $passages ),
			'working' => IARF_Translation_Review_Provider::subtitle_working( $item ),
			'version' => $withdrawn ? null : IARF_Pandrator_Subtitle_Store::current_version( (int) $item['id'] ),
			'client' => $client,
			'account_map' => $account_map,
			'person' => IARF_Translation_Record::is_person(),
			'staff' => IARF_Translation_Review_Provider::is_staff(),
			'user_id' => (int) get_current_user_id(),
		];
	}

	/** The intent context of one outbox entry, for the job's send. */
	public static function context_for_entry( array $entry ): ?array {
		$item = IARF_Pandrator_Subtitle_Store::item_by_id( (int) ( $entry['item_id'] ?? 0 ) );
		if ( null === $item ) return null;
		$bound = null;
		foreach ( IARF_Pandrator_Subtitle_Store::bound_languages() as $candidate ) {
			if ( (string) ( $candidate['branch_id'] ?? '' ) === (string) ( $entry['branch_id'] ?? '' ) && IARF_Pandrator_Subtitle_Store::primary( (string) ( $candidate['language_code'] ?? '' ) ) === (string) ( $entry['language_code'] ?? '' ) ) { $bound = $candidate; break; }
		}
		if ( null === $bound ) return null;
		$ctx = self::context( $bound, $item );
		return is_array( $ctx ) ? $ctx : null;
	}

	/** Schedule the outbox job's next round, when its class is loaded. */
	private static function schedule_job( int $delay = 300 ): void {
		if ( ! class_exists( 'IARF_Pandrator_Subtitle_Outbox', false ) ) require_once __DIR__ . '/class-pandrator-subtitle-outbox.php';
		IARF_Pandrator_Subtitle_Outbox::schedule_next( $delay );
	}

	/** The notices class, loaded when available (host without the notifications module simply sends none). */
	private static function notices_class(): ?string {
		if ( ! class_exists( 'IARF_Pandrator_Subtitle_Notices', false ) ) {
			$file = dirname( __DIR__ ) . '/notifications/class-pandrator-subtitle-notices.php';
			if ( is_file( $file ) ) require_once $file;
		}
		return class_exists( 'IARF_Pandrator_Subtitle_Notices', false ) ? 'IARF_Pandrator_Subtitle_Notices' : null;
	}

	/** Drop working entries for passages the current head no longer has (fix 13). */
	private static function prune_gone_keys( array $working, array $ctx ): array {
		foreach ( [ 'texts', 'baselines', 'english_hashes' ] as $field ) {
			if ( ! is_array( $working[ $field ] ?? null ) ) continue;
			foreach ( array_keys( $working[ $field ] ) as $key ) {
				if ( ! isset( $ctx['english'][ $key ] ) ) unset( $working[ $field ][ $key ] );
			}
		}
		return $working;
	}

	/** Move working entries for gone passages under the passage now covering their start. */
	private static function move_gone_entries( array $working, array $conflicts, array $old_passages, array $new_passages, array $ctx ): array {
		$old_starts = [];
		foreach ( $old_passages as $passage ) {
			if ( is_array( $passage ) && isset( $passage['start_ms'] ) && null !== $passage['start_ms'] ) $old_starts[ (string) ( $passage['id'] ?? '' ) ] = (int) $passage['start_ms'];
		}
		$usable = [];
		foreach ( $new_passages as $passage ) {
			if ( is_array( $passage ) && isset( $passage['start_ms'] ) && null !== $passage['start_ms'] ) $usable[] = $passage;
		}
		usort( $usable, static fn( $a, $b ) => (int) $a['start_ms'] <=> (int) $b['start_ms'] );
		foreach ( $conflicts as $conflict ) {
			if ( ! is_array( $conflict ) || 'gone' !== (string) ( $conflict['reason'] ?? '' ) ) continue;
			$key = (string) ( $conflict['id'] ?? '' );
			if ( ! isset( $working['texts'][ $key ] ) || ! isset( $old_starts[ $key ] ) ) continue;
			$covering = null;
			foreach ( $usable as $candidate ) {
				if ( (int) $candidate['start_ms'] <= $old_starts[ $key ] ) $covering = $candidate;
			}
			if ( null === $covering && [] !== $usable ) $covering = $usable[0];
			if ( null === $covering ) continue;
			$cover_key = (string) ( $covering['id'] ?? '' );
			if ( '' === $cover_key || $cover_key === $key || isset( $working['texts'][ $cover_key ] ) ) continue;
			$working['texts'][ $cover_key ] = $working['texts'][ $key ];
			unset( $working['texts'][ $key ] );
			if ( isset( $working['baselines'][ $key ] ) ) { $working['baselines'][ $cover_key ] = $working['baselines'][ $key ]; unset( $working['baselines'][ $key ] ); }
			if ( isset( $working['english_hashes'][ $key ] ) ) { unset( $working['english_hashes'][ $key ] ); }
			if ( isset( $ctx['fingerprints'][ $cover_key ] ) ) $working['english_hashes'][ $cover_key ] = $ctx['fingerprints'][ $cover_key ];
		}
		return $working;
	}

	/** The item as an intent answer carries it: without passages. */
	private static function item_none( array $ctx ) {
		$item = IARF_Translation_Review_Provider::build_item( 'subtitle.' . (int) $ctx['item']['source_track_id'], (string) $ctx['item']['language_code'], [ 'passages' => 'none' ] );
		return is_array( $item ) ? $item : [];
	}

	/** A refusal with the item as it now is and, where given, the passages concerned. */
	private static function refuse( string $code, string $message, array $ctx, array $passages = [] ): WP_Error {
		$data = [];
		if ( [] !== $passages ) $data['passages'] = array_values( $passages );
		$item = self::item_none( $ctx );
		if ( [] !== $item ) $data['item'] = $item;
		return IARF_Translation_Review_Provider::fail( $code, $message, $data );
	}

	/** Sent passages echoed where their fingerprints place them now. */
	private static function echo_sent( array $ctx, array $sent ): array {
		$by_fp = [];
		foreach ( $ctx['fingerprints'] as $key => $fp ) $by_fp[ $fp ][] = $key;
		$out = [];
		foreach ( $sent as $passage ) {
			if ( ! is_array( $passage ) ) continue;
			$match = $by_fp[ (string) ( $passage['fingerprint'] ?? '' ) ] ?? [];
			$out[] = [
				'key' => (string) ( $passage['key'] ?? '' ),
				'reason' => isset( $ctx['english'][ (string) ( $passage['key'] ?? '' ) ] ) ? 'moved' : 'source_changed',
				'text' => isset( $passage['text'] ) && is_string( $passage['text'] ) ? $passage['text'] : null,
				'placed' => 1 === count( $match ) ? $match[0] : null,
			];
		}
		return $out;
	}

	/** Whether a user may do an action on this item: staff, the helper's grants, or LMS access. */
	private static function allowed( string $action, array $ctx ): bool {
		if ( $ctx['staff'] ) return true;
		$item = IARF_Translation_Review_Provider::subtitle_descriptor( $ctx['item'] );
		if ( true === iarf_translation_review_can_v1( $ctx['user_id'], $action, $item ) ) return true;
		if ( ! class_exists( 'IARF_LMS_Translation_Access' ) ) return false;
		$bound = $ctx['bound'];
		$access = IARF_LMS_Translation_Access::access( $ctx['user_id'], (int) $bound['course_id'], (string) ( $bound['language_code'] ?? $ctx['item']['language_code'] ), null );
		$entity = [ (string) $bound['entity_type'], (int) $bound['entity_id'] ];
		$covers = static function ( $answer ) use ( $entity, $bound ): bool {
			return IARF_LMS_Translation_Access::covers_entity( $answer, $entity[0], $entity[1], (int) $bound['course_id'] );
		};
		switch ( $action ) {
			case 'view': return (bool) ( $access['read'] ?? false );
			case 'save': return $covers( $access['save'] ?? [] );
			case 'submit': return $covers( $access['submit'] ?? [] );
			case 'publish':
			case 'accept':
			case 'confirm': return $covers( $access['approve'] ?? [] );
		}
		return false;
	}

	/**
	 * What one caller may do to one subtitle item (contract section 7.3),
	 * from the same gate the intents use, after staff, grants and LMS
	 * access. A waiting item answers every write false except take_back.
	 */
	public static function can_for( array $ctx ): array {
		$item = $ctx['item'];
		$working = $ctx['working'] ?? null;
		$version = $ctx['version'] ?? null;
		$user_id = (int) $ctx['user_id'];
		$staff = (bool) $ctx['staff'];
		$person = (bool) $ctx['person'];
		$descriptor = IARF_Translation_Review_Provider::subtitle_descriptor( $item );
		$take = $staff || true === iarf_translation_review_can_v1( $user_id, 'take', $descriptor );
		$waiting = $ctx['waiting_entry'] ?? null;
		if ( null !== $waiting ) {
			$take_back = 'sending' !== (string) ( $waiting['state'] ?? '' )
				&& ( $staff || ( $person && (int) ( $waiting['actor_user_id'] ?? 0 ) === $user_id && 'model' !== (string) ( $waiting['mode'] ?? '' ) ) );
			return [
				'view' => true, 'take' => $take, 'save' => false, 'confirm' => false, 'submit' => false,
				'publish' => false, 'publish_model' => false, 'check' => false, 'accept' => false,
				'return' => false, 'restore' => false, 'withdraw' => false, 'discard' => false, 'suggest' => false,
				'take_back' => $take_back,
			];
		}
		$allowed = static fn( string $action ): bool => self::allowed( $action, $ctx );
		$acts = $person || $staff;
		$submitted = null !== $working && 'in_review' === (string) ( $working['status'] ?? '' );
		$accept = $acts && $allowed( 'accept' );
		$live = null !== $version && '' !== (string) ( $item['live_mode'] ?? '' );
		$written = null !== $working ? ( 'person' === (string) ( $working['written_as'] ?? '' ) ? 'person' : 'model' ) : null;
		$handed_by = (int) ( $working['handed_in']['by'] ?? 0 );
		$flags = IARF_Translation_Review_Provider::subtitle_flags( $item, (array) ( $ctx['live'] ?? [] ) );
		return [
			'view' => true,
			'take' => $take,
			'save' => ( $person ? $allowed( 'save' ) : $staff ) && ( ! $submitted || $accept ),
			'confirm' => $acts && $allowed( 'confirm' ) && $live && 'model' === (string) $version['mode'] && empty( $item['source_changed_flag'] ) && ! $flags['has_draft'] && ! $flags['submitted'],
			'submit' => $acts && $allowed( 'submit' ) && ! $submitted,
			'publish' => $acts && $allowed( 'publish' ) && ! ( $submitted && $handed_by > 0 && $handed_by !== $user_id ),
			'publish_model' => $staff,
			'check' => $live && $staff,
			'accept' => $accept && $submitted,
			'return' => $accept && $submitted,
			'restore' => $acts && $allowed( 'publish' ),
			'withdraw' => $live && $staff,
			'discard' => null !== $working
				&& ( $person ? $allowed( 'save' ) && ( 'model' === $written || (int) ( $working['written_by'] ?? 0 ) === $user_id ) : $staff && 'model' === $written )
				&& ( ! $submitted || $accept ),
			'suggest' => false,
			'take_back' => false,
		];
	}

	/** The authorisation of one intent ('review_forbidden' or 'review_requires_person' when refused). */
	private static function gate( string $intent, string $as, array $ctx, bool $person ) {
		$action_by_intent = [ 'mark_reviewed' => 'confirm', 'submit' => 'submit', 'accept' => 'accept', 'return' => 'accept' ];
		if ( isset( $action_by_intent[ $intent ] ) || ( 'publish' === $intent && 'person' === $as ) ) {
			$action = $action_by_intent[ $intent ] ?? 'publish';
			if ( $person ) return self::allowed( $action, $ctx ) ? true : 'review_forbidden';
			return $ctx['staff'] ? true : 'review_requires_person';
		}
		if ( 'save' === $intent ) {
			if ( $person ) return self::allowed( 'save', $ctx ) ? true : 'review_forbidden';
			return $ctx['staff'] ? true : 'review_requires_person';
		}
		if ( 'discard' === $intent ) {
			$working = $ctx['working'];
			$model = null !== $working && 'model' === (string) ( $working['written_as'] ?? '' );
			$own = null !== $working && (int) ( $working['written_by'] ?? 0 ) === $ctx['user_id'];
			if ( $person ) return self::allowed( 'save', $ctx ) && ( $model || $own ) ? true : 'review_forbidden';
			return $ctx['staff'] && $model ? true : ( $ctx['staff'] ? 'review_forbidden' : 'review_requires_person' );
		}
		// publish as a model, check and withdraw are staff acts on any credential.
		if ( $ctx['staff'] ) return true;
		return $person ? 'review_forbidden' : 'review_requires_person';
	}

	private static function denied_error( string $denied, array $ctx ): WP_Error {
		if ( 'review_requires_person' === $denied ) {
			return IARF_Translation_Review_Provider::fail( 'review_requires_person', __( 'Do this from your signed-in browser, not through another credential.', 'iarf-network' ) );
		}
		return self::refuse( 'review_forbidden', __( 'You may not do this.', 'iarf-network' ), $ctx );
	}

	/** Place sent passages on the current ones and validate their texts. */
	private static function place_passages( array $ctx, array $sent ): array {
		$by_fp = [];
		foreach ( $ctx['fingerprints'] as $key => $fp ) $by_fp[ $fp ][] = $key;
		$placed = [];
		$refused = [];
		foreach ( $sent as $passage ) {
			$key = (string) ( $passage['key'] ?? '' );
			$fp = (string) ( $passage['fingerprint'] ?? '' );
			$text = (string) ( $passage['text'] ?? '' );
			$to = null;
			if ( isset( $ctx['english'][ $key ] ) ) {
				if ( hash_equals( (string) $ctx['fingerprints'][ $key ], $fp ) ) $to = $key;
				else {
					$match = isset( $by_fp[ $fp ] ) && 1 === count( $by_fp[ $fp ] ) ? $by_fp[ $fp ][0] : null;
					$refused[] = [ 'key' => $key, 'reason' => 'source_changed', 'text' => $text, 'placed' => $match ];
					continue;
				}
			} elseif ( isset( $by_fp[ $fp ] ) && 1 === count( $by_fp[ $fp ] ) ) {
				$to = $by_fp[ $fp ][0];
			} else {
				$refused[] = [ 'key' => $key, 'reason' => 'unknown_passage', 'text' => $text, 'placed' => null ];
				continue;
			}
			if ( isset( $placed[ $to ] ) ) {
				$refused[] = [ 'key' => $key, 'reason' => 'unknown_passage', 'text' => $text, 'placed' => $to ];
				continue;
			}
			$trimmed = IARF_Pandrator_Client::trim_text( $text );
			$reason = null;
			if ( '' === $trimmed && '' !== trim( (string) $ctx['english'][ $to ] ) ) $reason = 'empty';
			elseif ( 1 !== preg_match( '//u', $text ) || 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text ) ) $reason = 'invalid_text';
			elseif ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $trimmed ) : strlen( $trimmed ) ) > 20000 ) $reason = 'too_long';
			if ( null !== $reason ) {
				$refused[] = [ 'key' => $key, 'reason' => $reason, 'text' => $text, 'placed' => $to ];
				continue;
			}
			$placed[ $to ] = $trimmed;
		}
		return [ 'placed' => $placed, 'refused' => $refused ];
	}

	/** Whether a list of sent passages is invalid, refused as one 422. */
	private static function validate_sent( array $ctx, array $body ): array {
		$placed_result = self::place_passages( $ctx, (array) ( $body['passages'] ?? [] ) );
		return $placed_result;
	}

	/** Lay a person's or a model's passages over a working text (sparse). */
	private static function lay_working( ?array $working, array $placed, array $ctx, string $written_as, ?int $written_by, ?string $worker, string $status ): array {
		$texts = is_array( $working['texts'] ?? null ) ? $working['texts'] : [];
		$baselines = is_array( $working['baselines'] ?? null ) ? $working['baselines'] : [];
		$hashes = is_array( $working['english_hashes'] ?? null ) ? $working['english_hashes'] : [];
		foreach ( $placed as $key => $text ) {
			$texts[ $key ] = $text;
			$hashes[ $key ] = (string) ( $ctx['fingerprints'][ $key ] ?? '' );
			if ( 'person' === $written_as && ! isset( $baselines[ $key ] ) ) {
				$baselines[ $key ] = IARF_Pandrator_Client::text_sha256( (string) ( $ctx['live'][ $key ] ?? '' ) );
			}
		}
		return [
			'texts' => $texts,
			'baselines' => $baselines,
			'english_hashes' => $hashes,
			'written_as' => $written_as,
			'written_by' => $written_by,
			'worker' => $worker,
			'status' => $status,
			'handed_in' => $working['handed_in'] ?? null,
			'returned' => $working['returned'] ?? null,
		];
	}

	/** Store a working text (or clear it) and raise the item revision, only against the revision read. */
	private static function store_working( array $ctx, ?array $working, bool $bump = true ): bool {
		$item = $ctx['item'];
		$data = [ 'working_json' => null !== $working ? wp_json_encode( $working ) : null ];
		return IARF_Pandrator_Subtitle_Store::update_item_if_revision( (int) $item['id'], (int) ( $item['revision'] ?? 0 ), $data, $bump );
	}

	/** The passages of one version row as a key-to-text map. */
	private static function version_texts( ?array $version ): array {
		if ( null === $version ) return [];
		$map = IARF_Pandrator_Subtitle_Store::decode_map( $version['passages_json'] ?? null, [] );
		$out = [];
		foreach ( $map as $key => $text ) if ( is_string( $text ) ) $out[ (string) $key ] = $text;
		return $out;
	}

	/** Keys of the live text that are still a person's passages. */
	private static function person_passages( array $ctx ): array {
		$version = IARF_Pandrator_Subtitle_Store::newest_person_version( (int) $ctx['item']['id'] );
		if ( null === $version ) return [];
		$texts = self::version_texts( $version );
		$hashes = IARF_Pandrator_Subtitle_Store::decode_map( $version['english_hashes_json'] ?? null, [] );
		$out = [];
		foreach ( $texts as $key => $text ) {
			if ( '' === $text || ! array_key_exists( $key, $ctx['live'] ) ) continue;
			if ( IARF_Pandrator_Client::trim_text( (string) $ctx['live'][ $key ] ) !== IARF_Pandrator_Client::trim_text( $text ) ) continue;
			if ( isset( $hashes[ $key ] ) && isset( $ctx['fingerprints'][ $key ] ) && is_string( $hashes[ $key ] ) && ! hash_equals( (string) $hashes[ $key ], (string) $ctx['fingerprints'][ $key ] ) ) continue;
			$out[] = $key;
		}
		return $out;
	}

	/** Refuse a model's write over a person's passages or working text, unless replacing deliberately. */
	private static function model_person_refusal( array $ctx, array $changed, bool $replace, ?array $working ): ?WP_Error {
		if ( $replace ) return null;
		$protected = array_fill_keys( self::person_passages( $ctx ), true );
		$working_person = null !== $working && 'person' === (string) ( $working['written_as'] ?? '' );
		$refused = [];
		foreach ( $changed as $key => $text ) {
			$changes_live = isset( $protected[ $key ] ) && IARF_Pandrator_Client::trim_text( (string) $text ) !== IARF_Pandrator_Client::trim_text( (string) ( $ctx['live'][ $key ] ?? '' ) );
			$changes_working = $working_person && isset( $working['texts'][ $key ] ) && (string) $working['texts'][ $key ] !== (string) $text;
			if ( $changes_live || $changes_working ) {
				$refused[] = [ 'key' => $key, 'reason' => 'person_passage', 'text' => $text, 'placed' => $key ];
			}
		}
		if ( [] === $refused ) return null;
		return self::refuse( 'review_person_version_present', __( 'A person wrote or confirmed this text, and this would replace it.', 'iarf-network' ), $ctx, $refused );
	}

	/** The display name of one user for attribution. */
	private static function user_name( int $user_id ): string {
		$users = IARF_Translation_Review_Provider::user_names( [ $user_id ] );
		return $users[ $user_id ] ?? (string) $user_id;
	}

	/** One Attribution A on_behalf_of block for an outbox body. */
	private static function on_behalf_of( ?int $writer_id, ?int $acceptor_id, string $written_as, ?string $worker, int $publisher_id ): array {
		$subject_id = $writer_id ?? $publisher_id;
		return [
			'system' => 'iarf-network',
			'subject' => 'wp-user:' . $subject_id,
			'name' => self::user_name( $subject_id ),
			'written_as' => $written_as,
			'accepted_by' => null !== $acceptor_id ? [ 'subject' => 'wp-user:' . $acceptor_id, 'name' => self::user_name( $acceptor_id ) ] : null,
			'worker' => $worker,
		];
	}

	/** Hash identifying one publish or accept request, for the identical-resend rule. */
	private static function request_hash( string $intent, array $body ): string {
		$passages = [];
		foreach ( (array) ( $body['passages'] ?? [] ) as $passage ) {
			if ( is_array( $passage ) ) $passages[] = [ 'key' => (string) ( $passage['key'] ?? '' ), 'fingerprint' => (string) ( $passage['fingerprint'] ?? '' ), 'text' => isset( $passage['text'] ) && is_string( $passage['text'] ) ? IARF_Pandrator_Client::trim_text( $passage['text'] ) : '' ];
		}
		return hash( 'sha256', (string) wp_json_encode( [ $intent, (string) ( $body['as'] ?? '' ), (string) $body['source_hash'], (int) $body['revision'], $passages ] ) );
	}

	private static function identical_resend( array $entry, array $body ): bool {
		return (string) ( $entry['intent'] ?? '' ) === (string) $body['intent']
			&& (int) ( $entry['revision_before'] ?? -1 ) === (int) $body['revision']
			&& hash_equals( (string) ( $entry['request_hash'] ?? '' ), self::request_hash( (string) $body['intent'], $body ) );
	}

	/** Whether the connection is known offline before any request is made. */
	private static function known_offline(): bool {
		if ( ! class_exists( 'IARF_Pandrator_Settings', false ) ) return true;
		$settings = IARF_Pandrator_Settings::get();
		if ( empty( $settings['enabled'] ) || '' === (string) ( $settings['origin'] ?? '' ) ) return true;
		return is_wp_error( IARF_Pandrator_Settings::validate_origin( (string) $settings['origin'] ) );
	}

	/** Fire the item hook (contract section 10), swallowing listener faults. */
	public static function announce_ctx( array $item_snapshot, string $result, int $actor_id, array $context ): void {
		$within = [];
		if ( (int) ( $item_snapshot['session_id'] ?? 0 ) > 0 ) $within[] = 'session.' . (int) $item_snapshot['session_id'];
		if ( (int) ( $item_snapshot['course_id'] ?? 0 ) > 0 ) $within[] = 'course.' . (int) $item_snapshot['course_id'];
		$payload = [
			'language' => (string) ( $item_snapshot['language_code'] ?? '' ),
			'owner' => 'network',
			'kind' => 'subtitle',
			'ref' => 'subtitle.' . (int) ( $item_snapshot['source_track_id'] ?? 0 ),
			'within' => $within,
			'title' => is_string( $item_snapshot['source_title'] ?? null ) && '' !== $item_snapshot['source_title'] ? $item_snapshot['source_title'] : null,
		];
		try {
			/**
			 * Fires after a translation review changes an item, for example when it is saved, handed in, confirmed or
			 * returned.
			 */
			do_action( 'iarf_translation_review_item_changed', $payload, $result, $actor_id, $context );
		} catch ( Throwable $error ) {
			error_log( 'iarf-network: network subtitle review: a listener threw: ' . $error->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logged and carried on, as the contract says.
		}
	}

	/** A successful intent answer in the contract's shape. */
	private static function success( string $result, array $ctx, array $passages = [] ): array {
		$answer = [ 'contract' => 1, 'result' => $result, 'item' => self::item_none( $ctx ) ];
		if ( [] !== $passages ) $answer['passages'] = array_values( $passages );
		return $answer;
	}

	private static function do_save( array $ctx, array $body ) {
		$validated = self::validate_sent( $ctx, $body );
		if ( [] !== $validated['refused'] ) return self::refuse( 'review_passages_invalid', __( 'Some passages cannot be accepted.', 'iarf-network' ), $ctx, $validated['refused'] );
		$working = $ctx['working'];
		$submitted = null !== $working && 'in_review' === (string) ( $working['status'] ?? '' );
		if ( $submitted && ! self::allowed( 'accept', $ctx ) ) return self::refuse( 'review_state_invalid', __( 'This hand-in cannot be changed.', 'iarf-network' ), $ctx );
		$person = $ctx['person'];
		$written_as = $person ? 'person' : 'model';
		if ( 'model' === $written_as ) {
			$refused_error = self::model_person_refusal( $ctx, $validated['placed'], true === ( $body['replace_person_version'] ?? false ), $working );
			if ( null !== $refused_error ) return $refused_error;
		}
		$status = $submitted ? 'in_review' : ( null !== $working && 'in_review' === (string) ( $working['status'] ?? '' ) ? 'in_review' : 'draft' );
		$after = self::lay_working( $working, $validated['placed'], $ctx, $written_as, $person ? $ctx['user_id'] : ( 'model' === $written_as ? null : $ctx['user_id'] ), $person ? null : ( $body['worker'] ?? null ), $status );
		if ( $submitted && 'person' === $written_as ) {
			$after['handed_in'] = $working['handed_in'] ?? null;
		}
		if ( ! self::store_working( $ctx, $after ) ) return self::refuse( 'review_conflict', __( 'This was changed by someone else since you opened it.', 'iarf-network' ), $ctx, self::echo_sent( $ctx, (array) ( $body['passages'] ?? [] ) ) );
		self::announce_ctx( $ctx['item'], 'saved', $ctx['user_id'], [ 'note' => (string) ( $body['note'] ?? '' ), 'written_by' => 'person' === $written_as ? $ctx['user_id'] : 0, 'as' => $written_as, 'via' => $person ? 'person' : 'agent' ] );
		return self::success( 'saved', $ctx );
	}

	private static function do_submit( array $ctx, array $body ) {
		$placed = [];
		if ( isset( $body['passages'] ) ) {
			$validated = self::validate_sent( $ctx, $body );
			if ( [] !== $validated['refused'] ) return self::refuse( 'review_passages_invalid', __( 'Some passages cannot be accepted.', 'iarf-network' ), $ctx, $validated['refused'] );
			$placed = $validated['placed'];
		}
		$working = $ctx['working'];
		if ( null !== $working && 'in_review' === (string) ( $working['status'] ?? '' ) ) return self::refuse( 'review_state_invalid', __( 'This item is already handed in.', 'iarf-network' ), $ctx );
		$after = self::lay_working( $working, $placed, $ctx, 'person', $ctx['user_id'], null, 'in_review' );
		$differs = false;
		foreach ( (array) $after['texts'] as $key => $text ) {
			if ( IARF_Pandrator_Client::trim_text( (string) $text ) !== IARF_Pandrator_Client::trim_text( (string) ( $ctx['live'][ $key ] ?? '' ) ) ) { $differs = true; break; }
		}
		if ( ! $differs ) return self::refuse( 'review_state_invalid', __( 'There are no corrections to hand in.', 'iarf-network' ), $ctx );
		$after['handed_in'] = [ 'by' => $ctx['user_id'], 'via' => $ctx['person'] ? 'person' : 'agent', 'worker' => null, 'at' => IARF_Pandrator_Subtitle_Store::now(), 'note' => (string) ( $body['note'] ?? '' ) ];
		$after['returned'] = null;
		if ( ! self::store_working( $ctx, $after ) ) return self::refuse( 'review_conflict', __( 'This was changed by someone else since you opened it.', 'iarf-network' ), $ctx, self::echo_sent( $ctx, (array) ( $body['passages'] ?? [] ) ) );
		self::announce_ctx( $ctx['item'], 'handed_in', $ctx['user_id'], [ 'note' => (string) ( $body['note'] ?? '' ), 'written_by' => $ctx['user_id'], 'as' => 'person', 'via' => $ctx['person'] ? 'person' : 'agent' ] );
		return self::success( 'handed_in', $ctx );
	}

	private static function do_mark_reviewed( array $ctx, array $body ) {
		if ( null === $ctx['version'] ) return self::refuse( 'review_state_invalid', __( 'There is no live text to confirm.', 'iarf-network' ), $ctx );
		$recorded = IARF_Pandrator_Subtitle_Store::decode_map( $ctx['version']['english_hashes_json'] ?? null, [] );
		$changed = false;
		foreach ( $recorded as $key => $fp ) {
			if ( isset( $ctx['fingerprints'][ $key ] ) && is_string( $fp ) && ! hash_equals( $fp, (string) $ctx['fingerprints'][ $key ] ) ) { $changed = true; break; }
		}
		$flags = IARF_Translation_Review_Provider::subtitle_flags( $ctx['item'], $ctx['live'] );
		if ( $changed || ! empty( $ctx['item']['source_changed_flag'] ) ) return self::refuse( 'review_state_invalid', __( 'The English changed since this was made.', 'iarf-network' ), $ctx );
		if ( $flags['has_draft'] || $flags['submitted'] ) return self::refuse( 'review_state_invalid', __( 'This text cannot be confirmed now.', 'iarf-network' ), $ctx );
		if ( ! IARF_Pandrator_Subtitle_Store::update_item_if_revision( (int) $ctx['item']['id'], (int) $ctx['item']['revision'], [ 'live_mode' => 'review' ] ) ) {
			return self::refuse( 'review_conflict', __( 'This was changed by someone else since you opened it.', 'iarf-network' ), $ctx );
		}
		IARF_Pandrator_Subtitle_Store::update_version( (int) $ctx['version']['id'], [
			'mode' => 'review',
			'accepted_by' => $ctx['user_id'],
			'accepted_at' => IARF_Pandrator_Subtitle_Store::now(),
			'accepted_via' => $ctx['person'] ? 'person' : 'agent',
		] );
		self::announce_ctx( $ctx['item'], 'confirmed', $ctx['user_id'], [ 'note' => (string) ( $body['note'] ?? '' ), 'written_by' => $ctx['user_id'], 'as' => 'person', 'via' => $ctx['person'] ? 'person' : 'agent' ] );
		return self::success( 'confirmed', $ctx );
	}

	private static function do_check( array $ctx, array $body ) {
		if ( null === $ctx['version'] || (int) $body['version'] !== (int) $ctx['version']['id'] ) {
			return self::refuse( 'review_conflict', __( 'This was changed by someone else since you opened it.', 'iarf-network' ), $ctx );
		}
		foreach ( (array) $body['doubts'] as $key ) {
			if ( ! isset( $ctx['english'][ (string) $key ] ) ) return IARF_Translation_Review_Provider::invalid( [ 'doubts' ] );
		}
		$check = [
			'at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'by' => [ 'id' => $ctx['user_id'], 'name' => self::user_name( $ctx['user_id'] ) ],
			'worker' => $body['worker'] ?? null,
			'note' => (string) ( $body['note'] ?? '' ),
			'doubts' => array_values( (array) $body['doubts'] ),
		];
		IARF_Pandrator_Subtitle_Store::update_version( (int) $ctx['version']['id'], [ 'machine_check_json' => wp_json_encode( $check ) ] );
		self::announce_ctx( $ctx['item'], 'checked', $ctx['user_id'], [ 'note' => (string) ( $body['note'] ?? '' ), 'written_by' => 0, 'as' => 'model', 'via' => $ctx['person'] ? 'person' : 'agent' ] );
		return self::success( 'checked', $ctx );
	}

	private static function do_return( array $ctx, array $body ) {
		$working = $ctx['working'];
		if ( null === $working || 'in_review' !== (string) ( $working['status'] ?? '' ) ) return self::refuse( 'review_state_invalid', __( 'This item is not handed in.', 'iarf-network' ), $ctx );
		$working['status'] = 'draft';
		$working['handed_in'] = null;
		$working['returned'] = [ 'by' => $ctx['user_id'], 'via' => $ctx['person'] ? 'person' : 'agent', 'at' => IARF_Pandrator_Subtitle_Store::now(), 'note' => (string) $body['note'] ];
		if ( ! self::store_working( $ctx, $working ) ) return self::refuse( 'review_conflict', __( 'This was changed by someone else since you opened it.', 'iarf-network' ), $ctx );
		self::announce_ctx( $ctx['item'], 'returned', $ctx['user_id'], [ 'note' => (string) $body['note'], 'written_by' => (int) ( $working['written_by'] ?? 0 ), 'as' => 'person', 'via' => $ctx['person'] ? 'person' : 'agent' ] );
		return self::success( 'returned', $ctx );
	}

	private static function do_discard( array $ctx, array $body ) {
		if ( null === $ctx['working'] ) return self::refuse( 'review_state_invalid', __( 'There is no working text to discard.', 'iarf-network' ), $ctx );
		$submitted = 'in_review' === (string) ( $ctx['working']['status'] ?? '' );
		if ( $submitted && ! self::allowed( 'accept', $ctx ) ) return self::refuse( 'review_state_invalid', __( 'This hand-in cannot be discarded.', 'iarf-network' ), $ctx );
		if ( ! self::store_working( $ctx, null ) ) return self::refuse( 'review_conflict', __( 'This was changed by someone else since you opened it.', 'iarf-network' ), $ctx );
		self::announce_ctx( $ctx['item'], 'discarded', $ctx['user_id'], [ 'note' => (string) ( $body['note'] ?? '' ), 'written_by' => 'person' === (string) ( $ctx['working']['written_as'] ?? '' ) ? (int) ( $ctx['working']['written_by'] ?? 0 ) : 0, 'as' => 'person', 'via' => $ctx['person'] ? 'person' : 'agent' ] );
		return self::success( 'discarded', $ctx );
	}

	private static function do_withdraw( array $ctx, array $body ) {
		if ( null === $ctx['version'] ) return self::refuse( 'review_state_invalid', __( 'There is no live text to take off.', 'iarf-network' ), $ctx );
		$protected = self::person_passages( $ctx );
		if ( [] !== $protected && ! ( $body['replace_person_version'] ?? false ) ) {
			$refused = [];
			foreach ( $protected as $key ) $refused[] = [ 'key' => $key, 'reason' => 'person_passage', 'text' => null, 'placed' => $key ];
			return self::refuse( 'review_person_version_present', __( 'A person wrote or confirmed this text, and this would replace it.', 'iarf-network' ), $ctx, $refused );
		}
		$now = IARF_Pandrator_Subtitle_Store::now();
		if ( ! IARF_Pandrator_Subtitle_Store::update_item_if_revision( (int) $ctx['item']['id'], (int) $ctx['item']['revision'], [
			'live_mode' => null,
			'live_version_id' => null,
			'withdrawn_artifact_id' => (string) ( $ctx['item']['live_artifact_id'] ?? '' ) !== '' ? (string) $ctx['item']['live_artifact_id'] : null,
		] ) ) {
			return self::refuse( 'review_conflict', __( 'This was changed by someone else since you opened it.', 'iarf-network' ), $ctx );
		}
		IARF_Pandrator_Subtitle_Store::close_current_version( (int) $ctx['item']['id'], $now );
		self::announce_ctx( $ctx['item'], 'withdrawn', $ctx['user_id'], [ 'note' => (string) ( $body['note'] ?? '' ), 'written_by' => 0, 'as' => 'model', 'via' => $ctx['person'] ? 'person' : 'agent' ] );
		return self::success( 'withdrawn', $ctx );
	}

	/** Enqueue one application and send it at once unless blocked or known offline. Returns the outcome. */
	private static function enqueue_and_maybe_send( array $ctx, array $entry_data, ?array $working_after, bool $replace_working = true ): array {
		$item = $ctx['item'];
		if ( $replace_working ) {
			// Stored without a revision move: the outcome decides the bump.
			if ( ! IARF_Pandrator_Subtitle_Store::update_item_if_revision( (int) $item['id'], (int) $item['revision'], [ 'working_json' => null !== $working_after ? wp_json_encode( $working_after ) : null ], false ) ) {
				return [ 'status' => 'conflict' ];
			}
		}
		$entry = IARF_Pandrator_Subtitle_Store::outbox_insert( $entry_data );
		if ( null === $entry ) {
			// A failed insert is an error, never a queued answer: put the working text back.
			$meta = IARF_Pandrator_Subtitle_Store::decode_map( $entry_data['meta_json'] ?? null, [] );
			if ( array_key_exists( 'working_before', $meta ) ) {
				IARF_Pandrator_Subtitle_Store::update_item( (int) $item['id'], [ 'working_json' => null !== $meta['working_before'] ? wp_json_encode( $meta['working_before'] ) : null ] );
			}
			return [ 'status' => 'insert_failed' ];
		}
		if ( IARF_Pandrator_Subtitle_Store::outbox_branch_blocked( (string) $item['branch_id'], (int) $entry['id'] ) || self::known_offline() || null === $ctx['client'] ) {
			// Accepted and waiting: one revision move for the stored text.
			IARF_Pandrator_Subtitle_Store::update_item_if_revision( (int) $item['id'], (int) $item['revision'], [] );
			self::announce_ctx( $item, 'queued', (int) $entry['actor_user_id'], [ 'note' => (string) $entry['note'], 'written_by' => (int) ( $entry['written_by'] ?? 0 ), 'as' => (string) $entry['written_as'], 'via' => (string) $entry['via'] ] );
			self::schedule_job( 300 );
			return [ 'status' => 'queued', 'entry' => $entry ];
		}
		// The send itself happens after the item lock is released. A request that dies during it
		// leaves the entry 'sending', so a round is due once that entry is old enough to reclaim.
		IARF_Pandrator_Subtitle_Outbox::schedule_next( 660 );
		self::release_item_lock( $ctx );
		return self::attempt_entry( $ctx, $entry, true );
	}

	/** Send one outbox entry now and apply its outcome. Shared by the immediate send and the job. */
	public static function attempt_entry( array $ctx, array $entry, bool $immediate ): array {
		$claimed = IARF_Pandrator_Subtitle_Store::outbox_claim( (int) $entry['id'] );
		if ( null === $claimed ) return [ 'status' => 'queued', 'entry' => $entry ];
		$entry = $claimed;
		$body = IARF_Pandrator_Subtitle_Store::decode_map( $entry['body_json'] ?? null, [] );
		$client = $ctx['client'] ?? IARF_Translation_Review_Provider::pandrator_client();
		$result = $client->post_branch_passages( (string) $entry['branch_id'], is_array( $body ) ? $body : [], (string) $entry['idempotency_key'], $immediate ? 'short' : 'long' );
		if ( is_wp_error( $result ) ) return self::apply_error_outcome( $ctx, $entry, $result, $immediate );
		return self::apply_success_outcome( $ctx, $entry, is_array( $result ) ? $result : [], $immediate );
	}

	/**
	 * End an entry that can never be sent (branch unbound, trashed, or
	 * answered 404/410), keeping its text as a draft, with its notice,
	 * hook and revision bump (fix 6).
	 */
	public static function fail_entry_permanent( array $entry, array $item, string $error_code, bool $immediate, bool $notify_staff ): void {
		$finished = IARF_Pandrator_Subtitle_Store::outbox_finish( (int) $entry['id'], 'failed', [ 'last_error_code' => $error_code ], 'sending' );
		if ( ! $finished ) {
			IARF_Pandrator_Subtitle_Store::outbox_finish( (int) $entry['id'], 'failed', [ 'last_error_code' => $error_code ], 'waiting' );
		}
		self::bump_fresh( (int) $item['id'] );
		if ( ! $immediate ) {
			self::announce_ctx( $item, 'saved', (int) $entry['actor_user_id'], [ 'note' => (string) $entry['note'], 'written_by' => (int) ( $entry['written_by'] ?? 0 ), 'as' => (string) $entry['written_as'], 'via' => (string) $entry['via'] ] );
		}
		$notices = self::notices_class();
		if ( null !== $notices ) $notices::returned( $entry, $item, 'failed', 0, $notify_staff, ! $immediate );
	}

	private static function apply_error_outcome( array $ctx, array $entry, WP_Error $error, bool $immediate ): array {
		$data = (array) ( $error->get_error_data() ?? [] );
		$classification = (string) ( $data['classification'] ?? '' );
		$code = (string) ( $data['pandrator_code'] ?? '' );
		$error_code = '' !== $code ? $code : ( ( $data['pandrator_status'] ?? '' ) !== '' ? 'http_' . (int) $data['pandrator_status'] : $classification );
		$item = $ctx['item'];
		if ( 'conflict' === $classification && 'head_moved' === $code ) {
			$details = is_array( $data['details'] ?? null ) ? $data['details'] : [];
			$conflicts = is_array( $details['conflicts'] ?? null ) ? array_values( $details['conflicts'] ) : [];
			$outcome = [ 'status' => 'nothing', 'conflicts' => $conflicts, 'entry' => $entry, 'head' => is_array( $details['head'] ?? null ) ? $details['head'] : null ];
			self::finish_nothing( $ctx, $entry, $outcome, $immediate );
			return $outcome;
		}
		if ( 'invalid' === $classification ) {
			$details = is_array( $data['details'] ?? null ) ? $data['details'] : [];
			$passages = is_array( $details['passages'] ?? null ) ? array_values( $details['passages'] ) : [];
			IARF_Pandrator_Subtitle_Store::outbox_finish( (int) $entry['id'], 'failed', [
				'last_error_code' => '' !== $error_code ? $error_code : 'passage_invalid',
				'error_json' => wp_json_encode( $details ),
			] );
			// Her text goes back as a draft (already stored); one revision move.
			self::bump_fresh( (int) $item['id'] );
			if ( ! $immediate ) self::announce_ctx( $item, 'saved', (int) $entry['actor_user_id'], [ 'note' => (string) $entry['note'], 'written_by' => (int) ( $entry['written_by'] ?? 0 ), 'as' => (string) $entry['written_as'], 'via' => (string) $entry['via'] ] );
			$notices = self::notices_class();
			if ( null !== $notices ) $notices::returned( $entry, $item, 'failed', 0, true, ! $immediate );
			return [ 'status' => 'invalid', 'entry' => $entry, 'details' => $passages ];
		}
		if ( 'conflict' === $classification ) {
			IARF_Pandrator_Subtitle_Store::outbox_finish( (int) $entry['id'], 'failed', [ 'last_error_code' => $error_code !== '' ? $error_code : 'conflict' ] );
			if ( $immediate ) {
				self::restore_working_before( $ctx, $entry );
			} else {
				self::bump_fresh( (int) $item['id'] );
				self::announce_ctx( $item, 'saved', (int) $entry['actor_user_id'], [ 'note' => (string) $entry['note'], 'written_by' => (int) ( $entry['written_by'] ?? 0 ), 'as' => (string) $entry['written_as'], 'via' => (string) $entry['via'] ] );
				$notices = self::notices_class();
				if ( null !== $notices ) $notices::returned( $entry, $item, 'failed', 0 );
			}
			return [ 'status' => 'failed', 'entry' => $entry ];
		}
		if ( 'not_found' === $classification ) {
			self::fail_entry_permanent( $entry, $item, $error_code !== '' ? $error_code : 'not_found', $immediate, true );
			return [ 'status' => 'failed', 'entry' => $entry, 'classification' => $classification ];
		}
		// Offline or refused: no answer. The entry waits for its next attempt.
		$retry_after = isset( $data['retry_after'] ) && null !== $data['retry_after'] ? max( 0, (int) $data['retry_after'] ) : 300;
		IARF_Pandrator_Subtitle_Store::outbox_reschedule( (int) $entry['id'], gmdate( 'Y-m-d H:i:s', time() + $retry_after ), $error_code !== '' ? $error_code : $classification );
		if ( $immediate ) {
			self::bump_fresh( (int) $item['id'] );
			self::announce_ctx( $item, 'queued', (int) $entry['actor_user_id'], [ 'note' => (string) $entry['note'], 'written_by' => (int) ( $entry['written_by'] ?? 0 ), 'as' => (string) $entry['written_as'], 'via' => (string) $entry['via'] ] );
			self::schedule_job( $retry_after );
		}
		if ( 'refused' === $classification ) {
			$notices = self::notices_class();
			if ( null !== $notices ) $notices::token_refused( $entry, $item );
		}
		$outcome = [ 'status' => 'queued', 'entry' => $entry, 'classification' => $classification, 'error_code' => $error_code, 'retry_after' => $retry_after ];
		return $outcome;
	}

	private static function restore_working_before( array $ctx, array $entry ): void {
		$meta = IARF_Pandrator_Subtitle_Store::decode_map( $entry['meta_json'] ?? null, [] );
		if ( array_key_exists( 'working_before', $meta ) ) {
			IARF_Pandrator_Subtitle_Store::update_item( (int) $ctx['item']['id'], [ 'working_json' => null !== $meta['working_before'] ? wp_json_encode( $meta['working_before'] ) : null ] );
		}
	}

	private static function finish_nothing( array $ctx, array $entry, array $outcome, bool $immediate ): void {
		IARF_Pandrator_Subtitle_Store::outbox_finish( (int) $entry['id'], 'returned', [
			'result_json' => wp_json_encode( [ 'conflicts' => $outcome['conflicts'] ?? [], 'head' => $outcome['head'] ?? null ] ),
		] );
		if ( $immediate ) {
			// A refusal in the request writes nothing: the text before the publish stands.
			self::restore_working_before( $ctx, $entry );
		} else {
			// In the job the published text stays, marked live_changed against the new head.
			self::bump_fresh( (int) $ctx['item']['id'] );
		}
		if ( ! $immediate ) {
			self::announce_ctx( $ctx['item'], 'saved', (int) $entry['actor_user_id'], [ 'note' => (string) $entry['note'], 'written_by' => (int) ( $entry['written_by'] ?? 0 ), 'as' => (string) $entry['written_as'], 'via' => (string) $entry['via'] ] );
			$notices = self::notices_class();
			if ( null !== $notices ) $notices::returned( $entry, $ctx['item'], 'none', count( $outcome['conflicts'] ?? [] ) );
		}
	}

	private static function apply_success_outcome( array $ctx, array $entry, array $result, bool $immediate ): array {
		$applied = array_values( (array) ( $result['applied'] ?? [] ) );
		$conflicts = array_values( (array) ( $result['conflicts'] ?? [] ) );
		$head = is_array( $result['head'] ?? null ) ? $result['head'] : [];
		$item = $ctx['item'];
		$body = IARF_Pandrator_Subtitle_Store::decode_map( $entry['body_json'] ?? null, [] );
		$sent_texts = [];
		foreach ( (array) ( $body['passages'] ?? [] ) as $passage ) {
			if ( is_array( $passage ) && isset( $passage['id'] ) ) $sent_texts[ (string) $passage['id'] ] = (string) ( $passage['text'] ?? '' );
		}
		if ( [] === $applied && [] !== $conflicts ) {
			$outcome = [ 'status' => 'nothing', 'conflicts' => $conflicts, 'entry' => $entry, 'head' => $head ];
			self::finish_nothing( $ctx, $entry, $outcome, $immediate );
			return $outcome;
		}
		// The live map after the application, and the passages for the version.
		$live_after = $ctx['live'];
		foreach ( $applied as $key ) $live_after[ (string) $key ] = $sent_texts[ (string) $key ] ?? ( $live_after[ (string) $key ] ?? '' );
		foreach ( $conflicts as $conflict ) {
			if ( ! is_array( $conflict ) ) continue;
			$key = (string) ( $conflict['id'] ?? '' );
			if ( 'gone' === (string) ( $conflict['reason'] ?? '' ) ) unset( $live_after[ $key ] );
			elseif ( isset( $conflict['current_text'] ) && is_string( $conflict['current_text'] ) ) $live_after[ $key ] = $conflict['current_text'];
		}
		$check = IARF_Pandrator_Subtitle_Store::decode_map( $entry['check_json'] ?? null, [] );
		$machine_check = null;
		if ( [] !== $check ) {
			$machine_check = [
				'at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'by' => [ 'id' => (int) $entry['actor_user_id'], 'name' => self::user_name( (int) $entry['actor_user_id'] ) ],
				'worker' => $check['worker'] ?? null,
				'note' => (string) ( $check['note'] ?? '' ),
				'doubts' => array_values( (array) ( $check['doubts'] ?? [] ) ),
			];
		}
		$facts = [
			'mode' => (string) ( $entry['mode'] ?? 'review' ),
			'written_by' => isset( $entry['written_by'] ) && null !== $entry['written_by'] && '' !== (string) $entry['written_by'] ? (int) $entry['written_by'] : null,
			'accepted_by' => isset( $entry['accepted_by'] ) && null !== $entry['accepted_by'] && '' !== (string) $entry['accepted_by'] ? (int) $entry['accepted_by'] : null,
			'accepted_at' => isset( $entry['accepted_by'] ) && null !== $entry['accepted_by'] && '' !== (string) $entry['accepted_by'] ? IARF_Pandrator_Subtitle_Store::mysql_time( $head['created_at'] ?? null ) ?? IARF_Pandrator_Subtitle_Store::now() : null,
			'accepted_via' => $entry['accepted_via'] ?? null,
			'published_by' => (int) $entry['actor_user_id'],
			'worker' => 'model' === (string) ( $entry['mode'] ?? '' ) ? ( $entry['worker'] ?? null ) : ( $entry['worker'] ?? null ),
			'machine_check' => $machine_check,
		];
		// A replayed key after an unknown outcome answers the stored result:
		// the version recording this head already exists, so no second one.
		$existing_version = null;
		if ( (int) ( $entry['attempts'] ?? 0 ) >= 2 ) {
			foreach ( IARF_Pandrator_Subtitle_Store::versions_of( (int) $item['id'] ) as $candidate_version ) {
				if ( (string) ( $candidate_version['head_artifact_id'] ?? '' ) === (string) ( $head['artifact_id'] ?? '' ) && '' !== (string) ( $head['artifact_id'] ?? '' ) ) { $existing_version = $candidate_version; break; }
			}
		}
		// The cache is edited locally only from an unmoved head with nothing
		// gone; a rebased or gone application clears it and records no
		// guessed passages (fix 5).
		$has_gone = false;
		foreach ( $conflicts as $conflict ) if ( is_array( $conflict ) && 'gone' === (string) ( $conflict['reason'] ?? '' ) ) $has_gone = true;
		$trust_local = empty( $result['rebased_from'] ) && ! $has_gone;
		if ( null !== $existing_version ) {
			$version = $existing_version;
		} else {
			IARF_Pandrator_Subtitle_Store::close_current_version( (int) $item['id'], IARF_Pandrator_Subtitle_Store::now() );
			$version = IARF_Pandrator_Subtitle_Store::insert_version( $item, $facts, $head, $trust_local ? $live_after : null, $trust_local ? $ctx['fingerprints'] : null );
		}
		// Cache: the same passages with applied and conflicted texts replaced, at the new head.
		$cache_row = IARF_Pandrator_Subtitle_Store::cache_get( (int) $item['id'] );
		$cache_doc = IARF_Pandrator_Subtitle_Store::cache_doc( $cache_row );
		if ( ! $trust_local ) {
			IARF_Pandrator_Subtitle_Store::cache_clear( (int) $item['id'] );
			$cache_doc = null;
		}
		if ( null !== $cache_doc ) {
			$passages = [];
			foreach ( (array) $cache_doc['passages'] as $passage ) {
				if ( ! is_array( $passage ) ) continue;
				$key = (string) ( $passage['id'] ?? '' );
				if ( isset( $live_after[ $key ] ) ) $passage['text'] = $live_after[ $key ];
				elseif ( array_key_exists( $key, $ctx['live'] ) && isset( $sent_texts[ $key ] ) ) { /* gone: dropped below */ continue; }
				$passages[] = $passage;
			}
			$doc = [
				'head' => $head,
				'source' => $cache_doc['source'],
				'passages' => $passages,
			];
			IARF_Pandrator_Subtitle_Store::cache_put( $item, $doc );
		}
		if ( null !== $version && ( null === $existing_version || null === ( $existing_version['replaced_at'] ?? null ) ) ) {
			IARF_Pandrator_Subtitle_Store::point_item_at_version( $item, $version, $head );
		}
		$new_passages = null !== $cache_doc ? (array) $cache_doc['passages'] : (array) ( $ctx['doc']['passages'] ?? [] );
		if ( null !== $cache_doc ) {
			$kept_passages = [];
			foreach ( (array) $cache_doc['passages'] as $passage ) {
				if ( is_array( $passage ) && isset( $live_after[ (string) ( $passage['id'] ?? '' ) ] ) ) $kept_passages[] = $passage;
			}
			$new_passages = $kept_passages;
		} else {
			// The cache was cleared (rebased or gone): the new head's passages
			// are the old ones minus the gone, for placement only.
			$gone_ids = [];
			foreach ( $conflicts as $conflict ) {
				if ( is_array( $conflict ) && 'gone' === (string) ( $conflict['reason'] ?? '' ) ) $gone_ids[ (string) ( $conflict['id'] ?? '' ) ] = true;
			}
			$new_passages = array_values( array_filter( $new_passages, static fn( $passage ) => ! is_array( $passage ) || ! isset( $gone_ids[ (string) ( $passage['id'] ?? '' ) ] ) ) );
		}
		// Working text after the application.
		$intent = (string) ( $entry['intent'] ?? '' );
		$working = IARF_Translation_Review_Provider::subtitle_working( IARF_Pandrator_Subtitle_Store::item_by_id( (int) $item['id'] ) ?? $item );
		if ( 'accept' === $intent ) {
			if ( [] === $conflicts ) {
				$working = null;
			} else {
				$kept = [ 'texts' => [], 'baselines' => [], 'english_hashes' => [] ];
				foreach ( $conflicts as $conflict ) {
					if ( ! is_array( $conflict ) ) continue;
					$key = (string) ( $conflict['id'] ?? '' );
					if ( isset( $sent_texts[ $key ] ) ) $kept['texts'][ $key ] = $sent_texts[ $key ];
					if ( is_array( $working['baselines'] ?? null ) && isset( $working['baselines'][ $key ] ) ) $kept['baselines'][ $key ] = $working['baselines'][ $key ];
					if ( isset( $ctx['fingerprints'][ $key ] ) ) $kept['english_hashes'][ $key ] = $ctx['fingerprints'][ $key ];
				}
				$working = array_merge( $kept, [
					'written_as' => 'person',
					'written_by' => (int) $entry['actor_user_id'],
					'worker' => null,
					'status' => 'draft',
					'handed_in' => null,
					'returned' => null,
				] );
				$working = self::move_gone_entries( $working, $conflicts, (array) ( $ctx['doc']['passages'] ?? [] ), $new_passages, $ctx );
			}
		} elseif ( 'publish' === $intent && 'model' !== (string) ( $entry['mode'] ?? '' ) && null !== $working ) {
			$texts = is_array( $working['texts'] ?? null ) ? $working['texts'] : [];
			foreach ( $applied as $key ) unset( $texts[ (string) $key ] );
			if ( [] === $texts ) $working = null;
			else {
				$working['texts'] = $texts;
				$working = self::move_gone_entries( $working, $conflicts, (array) ( $ctx['doc']['passages'] ?? [] ), $new_passages, $ctx );
			}
		}
		self::outcome_update( (int) $item['id'], (int) $item['revision'], [
			'working_json' => null !== $working ? wp_json_encode( $working ) : null,
		] );
		$state = [] === $conflicts ? 'done' : 'returned';
		IARF_Pandrator_Subtitle_Store::outbox_finish( (int) $entry['id'], $state, [ 'result_json' => wp_json_encode( $result ) ] );
		// TR-63a3: the application is recorded, so queue its subtitle import
		// for the scheduled job. This is a row insert only: no Pandrator
		// call, never inside the item hook or a piece's lock (the send that
		// reached here already released the item lock, and the job holds
		// only the outbox lock). One import per branch head, however often
		// this outcome replays.
		$head_artifact_id = (string) ( $head['artifact_id'] ?? '' );
		if ( '' !== $head_artifact_id ) {
			$import = IARF_Pandrator_Subtitle_Store::queue_import( [
				'binding_id' => (int) $item['binding_id'],
				'item_id' => (int) $item['id'],
				'language_code' => (string) $item['language_code'],
				'branch_id' => (string) $entry['branch_id'],
				'translation_project_id' => (string) ( $ctx['bound']['translation_project_id'] ?? '' ),
				'expected_head_artifact_id' => $head_artifact_id,
				'expected_head_revision' => isset( $head['revision'] ) && null !== $head['revision'] ? (int) $head['revision'] : null,
				'origin' => 'application',
				'outbox_entry_id' => (int) $entry['id'],
				'actor_user_id' => (int) $entry['actor_user_id'],
			] );
			if ( null !== $import ) self::schedule_job( 60 );
		}
		$hook_result = 'accept' === $intent ? 'accepted' : 'published';
		$at = $immediate ? gmdate( 'Y-m-d\TH:i:s\Z' ) : IARF_Pandrator_Subtitle_Store::iso( $entry['created_at'] ?? null );
		$context = [ 'note' => (string) $entry['note'], 'written_by' => (int) ( $entry['written_by'] ?? 0 ), 'as' => (string) $entry['written_as'], 'via' => (string) $entry['via'] ];
		if ( null !== $at ) $context['at'] = $at;
		self::announce_ctx( $item, $hook_result, (int) $entry['actor_user_id'], $context );
		$notices = self::notices_class();
		if ( null !== $notices ) {
			if ( [] === $conflicts ) {
				$notices::ready( $entry, $item, $head );
				if ( ! $immediate ) $notices::applied( $entry, $item );
			} elseif ( ! $immediate ) {
				$notices::returned( $entry, $item, 'partial', count( $conflicts ) );
			}
		}
		return [
			'status' => [] === $conflicts ? 'applied' : 'partial',
			'entry' => $entry,
			'applied' => $applied,
			'conflicts' => $conflicts,
			'head' => $head,
			'version' => $version,
		];
	}

	/** The refused-passage list of a partial or nothing-applied outcome. */
	private static function outcome_passages( array $ctx, array $outcome ): array {
		$out = [];
		foreach ( (array) ( $outcome['conflicts'] ?? [] ) as $conflict ) {
			if ( ! is_array( $conflict ) ) continue;
			$key = (string) ( $conflict['id'] ?? '' );
			$body = IARF_Pandrator_Subtitle_Store::decode_map( $outcome['entry']['body_json'] ?? null, [] );
			$text = null;
			foreach ( (array) ( $body['passages'] ?? [] ) as $passage ) {
				if ( is_array( $passage ) && (string) ( $passage['id'] ?? '' ) === $key ) $text = (string) ( $passage['text'] ?? '' );
			}
			$out[] = [
				'key' => $key,
				'reason' => 'live_changed',
				'text' => $text,
				'placed' => isset( $ctx['english'][ $key ] ) ? $key : null,
			];
		}
		return $out;
	}

	/** Map an outbox outcome to the answer one intent gives back. */
	private static function answer_outcome( array $ctx, array $outcome, string $intent ) {
		switch ( (string) ( $outcome['status'] ?? '' ) ) {
			case 'applied':
				return self::success( 'accept' === $intent ? 'accepted' : 'published', $ctx );
			case 'partial':
				return self::success( 'accept' === $intent ? 'accepted' : 'published', $ctx, self::outcome_passages( $ctx, $outcome ) );
			case 'nothing':
				return self::refuse( 'review_conflict', __( 'These passages changed while you were working.', 'iarf-network' ), $ctx, self::outcome_passages( $ctx, $outcome ) );
			case 'invalid':
				$refused = [];
				foreach ( (array) ( $outcome['details'] ?? [] ) as $detail ) {
					if ( ! is_array( $detail ) ) continue;
					$key = (string) ( $detail['id'] ?? '' );
					$reason = (string) ( $detail['reason'] ?? '' );
					$map = [ 'unknown_passage' => 'unknown_passage', 'empty' => 'empty', 'too_long' => 'too_long' ];
					$body = IARF_Pandrator_Subtitle_Store::decode_map( $outcome['entry']['body_json'] ?? null, [] );
					$text = null;
					foreach ( (array) ( $body['passages'] ?? [] ) as $passage ) {
						if ( is_array( $passage ) && (string) ( $passage['id'] ?? '' ) === $key ) $text = (string) ( $passage['text'] ?? '' );
					}
					$refused[] = [ 'key' => $key, 'reason' => $map[ $reason ] ?? 'invalid_text', 'text' => $text, 'placed' => $key ];
				}
				return self::refuse( 'review_passages_invalid', __( 'Some passages cannot be accepted.', 'iarf-network' ), $ctx, $refused );
			case 'insert_failed':
				return self::refuse( 'review_unavailable', __( 'This publication could not be stored. Please try again.', 'iarf-network' ), $ctx );
			case 'conflict':
			case 'failed':
				return self::refuse( 'review_conflict', __( 'This was changed by someone else since you opened it.', 'iarf-network' ), $ctx );
			default:
				return [ 'contract' => 1, 'result' => 'queued', 'item' => self::item_none( $ctx ) ];
		}
	}

	private static function do_publish( array $ctx, array $body ) {
		if ( ! empty( $ctx['item']['branch_trashed'] ) ) return self::refuse( 'review_unavailable', __( 'These subtitles can\'t be published just now.', 'iarf-network' ), $ctx );
		$as = (string) $body['as'];
		$person = $ctx['person'];
		$working = $ctx['working'];
		$submitted = null !== $working && 'in_review' === (string) ( $working['status'] ?? '' );
		if ( 'person' === $as && $submitted && (int) ( $working['handed_in']['by'] ?? 0 ) > 0 && (int) $working['handed_in']['by'] !== $ctx['user_id'] ) {
			return self::refuse( 'review_state_invalid', __( 'This hand-in is another person\'s to publish.', 'iarf-network' ), $ctx );
		}
		$validated = isset( $body['passages'] ) ? self::validate_sent( $ctx, $body ) : [ 'placed' => [], 'refused' => [] ];
		if ( [] !== $validated['refused'] ) return self::refuse( 'review_passages_invalid', __( 'Some passages cannot be accepted.', 'iarf-network' ), $ctx, $validated['refused'] );
		$replace = true === ( $body['replace_person_version'] ?? false );
		$working_after = $working;
		$changed = [];
		if ( 'person' === $as ) {
			$written_as = 'person';
			$working_after = self::lay_working( $working, $validated['placed'], $ctx, 'person', $ctx['user_id'], $body['worker'] ?? ( $working['worker'] ?? null ), $submitted ? 'in_review' : 'draft' );
			if ( $submitted ) $working_after['handed_in'] = $working['handed_in'] ?? null;
			$working_after = self::prune_gone_keys( $working_after, $ctx );
			foreach ( (array) $working_after['texts'] as $key => $text ) {
				if ( IARF_Pandrator_Client::trim_text( (string) $text ) !== IARF_Pandrator_Client::trim_text( (string) ( $ctx['live'][ $key ] ?? '' ) ) ) $changed[ $key ] = (string) $text;
			}
			$writer = null !== $working && 'model' === (string) ( $working['written_as'] ?? '' ) && [] === $validated['placed'] ? null : ( (int) ( $working_after['written_by'] ?? 0 ) ?: null );
			$acceptor = $ctx['user_id'];
		} else {
			$written_as = 'model';
			foreach ( $validated['placed'] as $key => $text ) {
				if ( IARF_Pandrator_Client::trim_text( $text ) !== IARF_Pandrator_Client::trim_text( (string) ( $ctx['live'][ $key ] ?? '' ) ) ) $changed[ $key ] = $text;
			}
			$refused_error = self::model_person_refusal( $ctx, $changed, $replace, $working );
			if ( null !== $refused_error ) return $refused_error;
			if ( isset( $body['check'] ) && is_array( $body['check'] ) ) {
				foreach ( (array) ( $body['check']['doubts'] ?? [] ) as $key ) {
					if ( ! isset( $ctx['english'][ (string) $key ] ) ) return IARF_Translation_Review_Provider::invalid( [ 'check' ] );
				}
			}
			if ( $replace && null !== $working && 'person' === (string) ( $working['written_as'] ?? '' ) ) {
				$texts = is_array( $working['texts'] ?? null ) ? $working['texts'] : [];
				foreach ( array_keys( $changed ) as $key ) unset( $texts[ $key ] );
				$working_after = [] === $texts ? null : array_merge( $working, [ 'texts' => $texts ] );
			}
			$writer = null;
			$acceptor = null;
		}
		if ( [] === $changed ) return IARF_Translation_Review_Provider::invalid( [ 'passages' ] );
		$head = $ctx['head'];
		$passages_body = [];
		foreach ( $changed as $key => $text ) {
			$baseline = 'person' === $as && isset( $working_after['baselines'][ $key ] ) ? (string) $working_after['baselines'][ $key ] : IARF_Pandrator_Client::text_sha256( (string) ( $ctx['live'][ $key ] ?? '' ) );
			$passages_body[] = [ 'id' => $key, 'expected_text_sha256' => $baseline, 'text' => $text ];
		}
		$s3_body = [
			'expected_head_artifact_id' => null !== $head && '' !== (string) ( $head['artifact_id'] ?? '' ) ? (string) $head['artifact_id'] : null,
			'expected_head_revision' => null !== $head && isset( $head['revision'] ) && null !== $head['revision'] ? (int) $head['revision'] : 0,
			'passages' => $passages_body,
			'rebase' => 'passages',
			'on_behalf_of' => self::on_behalf_of( $writer, $acceptor, $written_as, 'model' === $as ? ( $body['worker'] ?? null ) : ( $body['worker'] ?? ( $working_after['worker'] ?? null ) ), $ctx['user_id'] ),
			'note' => (string) ( $body['note'] ?? '' ),
			'dry_run' => false,
		];
		$entry_data = [
			'item_id' => (int) $ctx['item']['id'],
			'binding_id' => (int) $ctx['item']['binding_id'],
			'language_code' => (string) $ctx['item']['language_code'],
			'branch_id' => (string) $ctx['item']['branch_id'],
			'item_ref' => 'subtitle.' . (int) $ctx['item']['source_track_id'],
			'entry_kind' => 'apply',
			'intent' => 'publish',
			'idempotency_key' => IARF_Pandrator_Subtitle_Store::uuid(),
			'base_head_artifact_id' => $s3_body['expected_head_artifact_id'],
			'base_head_revision' => $s3_body['expected_head_revision'],
			'body_json' => wp_json_encode( $s3_body ),
			'meta_json' => wp_json_encode( [ 'working_before' => $working, 'working_after' => $working_after, 'sent_passages' => array_values( (array) ( $body['passages'] ?? [] ) ) ] ),
			'request_hash' => self::request_hash( 'publish', $body ),
			'actor_user_id' => $ctx['user_id'],
			'written_by' => $writer,
			'accepted_by' => $acceptor,
			'accepted_via' => null !== $acceptor ? ( $person ? 'person' : 'agent' ) : null,
			'written_as' => $written_as,
			'via' => $person ? 'person' : 'agent',
			'worker' => 'model' === $as ? ( $body['worker'] ?? null ) : ( $body['worker'] ?? ( $working_after['worker'] ?? null ) ),
			'note' => (string) ( $body['note'] ?? '' ),
			'source_hash' => $ctx['source_hash'],
			'revision_before' => (int) $body['revision'],
			'mode' => 'model' === $as ? 'model' : 'review',
			'check_json' => isset( $body['check'] ) && is_array( $body['check'] ) ? wp_json_encode( [ 'note' => (string) ( $body['check']['note'] ?? '' ), 'doubts' => array_values( (array) ( $body['check']['doubts'] ?? [] ) ), 'worker' => $body['worker'] ?? null ] ) : null,
		];
		$outcome = self::enqueue_and_maybe_send( $ctx, $entry_data, $working_after, 'model' !== $as || $replace );
		return self::answer_outcome( $ctx, $outcome, 'publish' );
	}

	private static function do_accept( array $ctx, array $body ) {
		if ( ! empty( $ctx['item']['branch_trashed'] ) ) return self::refuse( 'review_unavailable', __( 'These subtitles can\'t be published just now.', 'iarf-network' ), $ctx );
		$working = $ctx['working'];
		if ( null === $working || 'in_review' !== (string) ( $working['status'] ?? '' ) ) return self::refuse( 'review_state_invalid', __( 'This item is not handed in.', 'iarf-network' ), $ctx );
		$validated = isset( $body['passages'] ) ? self::validate_sent( $ctx, $body ) : [ 'placed' => [], 'refused' => [] ];
		if ( [] !== $validated['refused'] ) return self::refuse( 'review_passages_invalid', __( 'Some passages cannot be accepted.', 'iarf-network' ), $ctx, $validated['refused'] );
		$after = self::lay_working( $working, $validated['placed'], $ctx, 'person', (int) ( $working['written_by'] ?? $working['handed_in']['by'] ?? 0 ) ?: null, $working['worker'] ?? null, 'in_review' );
		$after['handed_in'] = $working['handed_in'] ?? null;
		$after = self::prune_gone_keys( $after, $ctx );
		$changed = [];
		foreach ( (array) $after['texts'] as $key => $text ) {
			if ( IARF_Pandrator_Client::trim_text( (string) $text ) !== IARF_Pandrator_Client::trim_text( (string) ( $ctx['live'][ $key ] ?? '' ) ) ) $changed[ $key ] = (string) $text;
		}
		if ( [] === $changed ) return IARF_Translation_Review_Provider::invalid( [ 'passages' ] );
		$writer = isset( $working['handed_in']['by'] ) && null !== $working['handed_in']['by'] ? (int) $working['handed_in']['by'] : ( isset( $working['written_by'] ) ? (int) $working['written_by'] : null );
		$head = $ctx['head'];
		$passages_body = [];
		foreach ( $changed as $key => $text ) {
			$baseline = isset( $after['baselines'][ $key ] ) ? (string) $after['baselines'][ $key ] : IARF_Pandrator_Client::text_sha256( (string) ( $ctx['live'][ $key ] ?? '' ) );
			$passages_body[] = [ 'id' => $key, 'expected_text_sha256' => $baseline, 'text' => $text ];
		}
		$s3_body = [
			'expected_head_artifact_id' => null !== $head && '' !== (string) ( $head['artifact_id'] ?? '' ) ? (string) $head['artifact_id'] : null,
			'expected_head_revision' => null !== $head && isset( $head['revision'] ) && null !== $head['revision'] ? (int) $head['revision'] : 0,
			'passages' => $passages_body,
			'rebase' => 'passages',
			'on_behalf_of' => self::on_behalf_of( $writer, $ctx['user_id'], 'person', $working['worker'] ?? null, $ctx['user_id'] ),
			'note' => (string) ( $body['note'] ?? '' ),
			'dry_run' => false,
		];
		$entry_data = [
			'item_id' => (int) $ctx['item']['id'],
			'binding_id' => (int) $ctx['item']['binding_id'],
			'language_code' => (string) $ctx['item']['language_code'],
			'branch_id' => (string) $ctx['item']['branch_id'],
			'item_ref' => 'subtitle.' . (int) $ctx['item']['source_track_id'],
			'entry_kind' => 'apply',
			'intent' => 'accept',
			'idempotency_key' => IARF_Pandrator_Subtitle_Store::uuid(),
			'base_head_artifact_id' => $s3_body['expected_head_artifact_id'],
			'base_head_revision' => $s3_body['expected_head_revision'],
			'body_json' => wp_json_encode( $s3_body ),
			'meta_json' => wp_json_encode( [ 'working_before' => $working, 'working_after' => $after, 'sent_passages' => array_values( (array) ( $body['passages'] ?? [] ) ) ] ),
			'request_hash' => self::request_hash( 'accept', $body ),
			'actor_user_id' => $ctx['user_id'],
			'written_by' => $writer,
			'accepted_by' => $ctx['user_id'],
			'accepted_via' => $ctx['person'] ? 'person' : 'agent',
			'written_as' => 'person',
			'via' => $ctx['person'] ? 'person' : 'agent',
			'worker' => $working['worker'] ?? null,
			'note' => (string) ( $body['note'] ?? '' ),
			'source_hash' => $ctx['source_hash'],
			'revision_before' => (int) $body['revision'],
			'mode' => 'review',
			'check_json' => null,
		];
		$outcome = self::enqueue_and_maybe_send( $ctx, $entry_data, $after );
		return self::answer_outcome( $ctx, $outcome, 'accept' );
	}

	private static function take_back( array $ctx, array $body, ?array $waiting ) {
		$person = $ctx['person'];
		$staff = $ctx['staff'];
		$user_id = $ctx['user_id'];
		if ( null === $waiting ) {
			if ( $staff || ( $person && self::allowed( 'publish', $ctx ) ) ) {
				return self::refuse( 'review_not_waiting', __( 'This item is not waiting to be applied.', 'iarf-network' ), $ctx );
			}
			return $person ? self::refuse( 'review_forbidden', __( 'You may not do this.', 'iarf-network' ), $ctx ) : IARF_Translation_Review_Provider::fail( 'review_requires_person', __( 'Do this from your signed-in browser, not through another credential.', 'iarf-network' ) );
		}
		$authorised = $staff
			|| ( $person && (int) $waiting['actor_user_id'] === $user_id && 'model' !== (string) ( $waiting['mode'] ?? '' ) );
		if ( ! $authorised ) {
			return $person || $staff
				? self::refuse( 'review_forbidden', __( 'You may not do this.', 'iarf-network' ), $ctx )
				: IARF_Translation_Review_Provider::fail( 'review_requires_person', __( 'Do this from your signed-in browser, not through another credential.', 'iarf-network' ) );
		}
		if ( 'sending' === (string) ( $waiting['state'] ?? '' ) ) {
			return self::refuse( 'review_being_applied', __( 'This is being applied now.', 'iarf-network' ), $ctx );
		}
		if ( ! hash_equals( (string) $ctx['source_hash'], (string) ( $body['source_hash'] ?? '' ) ) ) {
			return self::refuse( 'review_source_changed', __( 'The English changed since you opened this.', 'iarf-network' ), $ctx );
		}
		if ( (int) ( $body['revision'] ?? -1 ) !== (int) $ctx['item']['revision'] ) {
			return self::refuse( 'review_conflict', __( 'This was changed by someone else since you opened it.', 'iarf-network' ), $ctx );
		}
		if ( ! IARF_Pandrator_Subtitle_Store::outbox_cancel( (int) $waiting['id'] ) ) {
			return self::refuse( 'review_being_applied', __( 'This is being applied now.', 'iarf-network' ), $ctx );
		}
		if ( 'accept' === (string) ( $waiting['intent'] ?? '' ) ) {
			$meta = IARF_Pandrator_Subtitle_Store::decode_map( $waiting['meta_json'] ?? null, [] );
			if ( array_key_exists( 'working_after', $meta ) ) {
				IARF_Pandrator_Subtitle_Store::update_item( (int) $ctx['item']['id'], [ 'working_json' => null !== $meta['working_after'] ? wp_json_encode( $meta['working_after'] ) : null ] );
			} else {
				self::restore_working_before( $ctx, $waiting );
			}
		}
		if ( ! IARF_Pandrator_Subtitle_Store::update_item_if_revision( (int) $ctx['item']['id'], (int) $ctx['item']['revision'], [] ) ) {
			self::bump_fresh( (int) $ctx['item']['id'] );
		}
		self::announce_ctx( $ctx['item'], 'saved', $user_id, [ 'note' => (string) ( $body['note'] ?? '' ), 'written_by' => (int) ( $waiting['written_by'] ?? 0 ), 'as' => (string) ( $waiting['written_as'] ?: 'person' ), 'via' => $person ? 'person' : 'agent' ] );
		return self::success( 'saved', $ctx );
	}
}
