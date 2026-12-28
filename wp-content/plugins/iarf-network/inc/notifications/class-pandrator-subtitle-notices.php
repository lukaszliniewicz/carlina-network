<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Notices for Pandrator subtitle reviews (TR-63a2 slice 6, design
 * sections 3, 4 and 7, N4), delivered as TR-14's translation work
 * notices are: listeners and the outbox only schedule queued jobs,
 * and a worker then sends each channel once through the shared
 * delivery ledger. The in-app text is built from a stored snapshot
 * when the notification is read, never stored translated.
 */
final class IARF_Pandrator_Subtitle_Notices {
	/** Notice kind to channels. */
	private const CHANNELS_BY_KIND = [
		'subtitles_applied' => [ 'in_app' ],
		'subtitles_returned' => [ 'email', 'in_app' ],
		'subtitles_ready' => [ 'email', 'in_app' ],
		'pandrator_unreachable' => [ 'email' ],
		'subtitles_import_held' => [ 'email', 'in_app' ],
	];

	/** Register the queued delivery worker. */
	public static function bootstrap(): void {
		if ( ! function_exists( 'add_action' ) ) return;
		add_action( 'iarf_pandrator_subtitle_deliver', [ self::class, 'deliver' ], 10, 1 );
	}

	/** The staff named in the Pandrator connection settings. */
	private static function notify_ids(): array {
		if ( ! class_exists( 'IARF_Pandrator_Settings', false ) ) require_once dirname( __DIR__ ) . '/integrations/class-pandrator-settings.php';
		return array_values( (array) IARF_Pandrator_Settings::get()['notify_user_ids'] );
	}

	/** A language's name for people, in English, or its tag. */
	private static function language_label( string $language ): string {
		$primary = strtolower( (string) strtok( str_replace( '_', '-', $language ), '-' ) );
		if ( class_exists( 'Locale' ) ) {
			try {
				$label = Locale::getDisplayLanguage( $primary, 'en' );
				if ( is_string( $label ) && '' !== $label ) return $label;
			} catch ( Throwable $error ) {
				unset( $error );
			}
		}
		return $language;
	}

	/** The snapshot one notice carries. */
	private static function snapshot_for( array $entry, array $item, string $variant, int $count = 0 ): array {
		$language = (string) ( $item['language_code'] ?? $entry['language_code'] ?? '' );
		$ref = (string) ( $entry['item_ref'] ?? ( 'subtitle.' . (int) ( $item['source_track_id'] ?? 0 ) ) );
		$link = '';
		if ( function_exists( 'home_url' ) && '' !== $language && '' !== $ref ) {
			$link = home_url( '/translations/' . rawurlencode( $language ) . '/network/' . rawurlencode( $ref ) . '/' );
		}
		return [
			'title' => self::cap_text( (string) ( $item['source_title'] ?? '' ), 120 ),
			'language' => self::cap_text( $language, 35 ),
			'language_label' => self::cap_text( self::language_label( $language ), 60 ),
			'actor_name' => self::cap_text( self::actor_name( (int) ( $entry['written_by'] ?? 0 ) > 0 ? (int) $entry['written_by'] : (int) ( $entry['actor_user_id'] ?? 0 ) ), 200 ),
			'count' => $count,
			'variant' => $variant,
			'link' => $link,
			'item_ref' => $ref,
			'branch_id' => (string) ( $entry['branch_id'] ?? '' ),
		];
	}

	private static function actor_name( int $user_id ): string {
		if ( $user_id <= 0 ) return '';
		$user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : null;
		if ( is_object( $user ) && is_string( $user->display_name ?? null ) && '' !== trim( $user->display_name ) ) return trim( $user->display_name );
		if ( function_exists( 'bp_core_get_user_displayname' ) ) {
			$name = bp_core_get_user_displayname( $user_id );
			if ( is_string( $name ) && '' !== trim( $name ) ) return trim( $name );
		}
		return '';
	}

	/** Schedule one notice to its recipients through the delivery queue. */
	private static function schedule( string $kind, array $recipients, array $snapshot, int $seed ): void {
		if ( $seed <= 0 ) return;
		foreach ( array_values( array_unique( array_map( 'intval', $recipients ) ) ) as $recipient_id ) {
			if ( $recipient_id <= 0 || ! self::recipient_is_usable( $recipient_id ) ) continue;
			if ( ! function_exists( 'iarf_notification_schedule_action' ) ) return;
			iarf_notification_schedule_action( 'iarf_pandrator_subtitle_deliver', [ [
				'kind' => $kind,
				'seed' => $seed,
				'recipient_id' => $recipient_id,
				'attempt' => 1,
				'snapshot' => $snapshot,
			] ] );
		}
	}

	/** A queued application was applied in full: tell the person, in-app. */
	public static function applied( array $entry, array $item ): void {
		$actor = (int) ( $entry['actor_user_id'] ?? 0 );
		if ( $actor <= 0 ) return;
		self::schedule( 'subtitles_applied', [ $actor ], self::snapshot_for( $entry, $item, 'applied' ), (int) $entry['id'] );
	}

	/** Passages came back (or the entry failed): tell the person, and staff on a failure. */
	public static function returned( array $entry, array $item, string $variant, int $count, bool $include_staff = false, bool $include_person = true ): void {
		$actor = (int) ( $entry['actor_user_id'] ?? 0 );
		$recipients = $include_person && $actor > 0 ? [ $actor ] : [];
		if ( $include_staff ) $recipients = array_merge( $recipients, self::notify_ids() );
		self::schedule( 'subtitles_returned', $recipients, self::snapshot_for( $entry, $item, $variant, $count ), (int) $entry['id'] );
	}

	/** A publication applied in full: tell the staff named for the speech-plan check. */
	public static function ready( array $entry, array $item, array $head = [] ): void {
		$exclude = [];
		foreach ( [ (int) ( $entry['actor_user_id'] ?? 0 ), (int) ( $entry['written_by'] ?? 0 ) ] as $maker ) {
			if ( $maker > 0 ) $exclude[ $maker ] = true;
		}
		$recipients = array_values( array_filter( self::notify_ids(), static fn( $id ) => ! isset( $exclude[ $id ] ) ) );
		$snapshot = self::snapshot_for( $entry, $item, 'ready' );
		$snapshot['head_artifact_id'] = (string) ( $head['artifact_id'] ?? '' );
		self::schedule( 'subtitles_ready', $recipients, $snapshot, (int) $entry['id'] );
	}

	/** An import was held or refused (TR-63a3): tell the staff at once, nothing in the course changed. */
	public static function import_held( array $import, array $item, string $error_code ): void {
		$entry = [
			'branch_id' => (string) ( $import['branch_id'] ?? '' ),
			'item_ref' => 'subtitle.' . (int) ( $item['source_track_id'] ?? 0 ),
			'written_by' => 0,
			'actor_user_id' => 0,
			'language_code' => (string) ( $import['language_code'] ?? $item['language_code'] ?? '' ),
		];
		$snapshot = self::snapshot_for( $entry, $item, 'held' );
		$snapshot['error_code'] = self::cap_text( $error_code, 64 );
		// The seed includes the attempt count, so an import held again
		// after a fetch is told again instead of deduplicated away.
		$seed = 2000000000 + (int) ( $import['id'] ?? 0 ) * 1000 + min( 999, (int) ( $import['attempts'] ?? 0 ) );
		self::schedule( 'subtitles_import_held', self::notify_ids(), $snapshot, $seed );
	}

	/** The connection token was refused: tell the staff at once. */
	public static function token_refused( array $entry, array $item ): void {
		self::schedule( 'pandrator_unreachable', self::notify_ids(), self::snapshot_for( $entry, $item, 'token' ), (int) $entry['id'] );
	}

	/** Pandrator has been unreachable for 24 hours with corrections waiting. */
	public static function unreachable_24h( int $waiting_count, int $first_entry_id, array $entry = [], array $item = [] ): void {
		$day = (int) floor( time() / 86400 );
		$seed = $first_entry_id * 100000 + $day;
		$snapshot = self::snapshot_for( $entry, $item, 'day', $waiting_count );
		self::schedule( 'pandrator_unreachable', self::notify_ids(), $snapshot, $seed );
	}

	/** Deliver one queued notice to one recipient, channel by channel. */
	public static function deliver( $job ): void {
		try {
			if ( ! is_array( $job ) ) return;
			$kind = $job['kind'] ?? null;
			$seed = $job['seed'] ?? null;
			$recipient_id = $job['recipient_id'] ?? null;
			$attempt = $job['attempt'] ?? 1;
			$snapshot = $job['snapshot'] ?? null;
			if ( ! is_string( $kind ) || ! isset( self::CHANNELS_BY_KIND[ $kind ] ) ) return;
			if ( ! is_int( $seed ) || $seed <= 0 ) return;
			if ( ! is_int( $recipient_id ) || $recipient_id <= 0 ) return;
			if ( ! is_int( $attempt ) || $attempt < 1 ) $attempt = 1;
			if ( ! is_array( $snapshot ) || ! self::valid_snapshot( $snapshot ) ) return;
			$snapshot = self::normalise_snapshot( $snapshot );
			if ( ! self::recipient_is_usable( $recipient_id ) ) return;
			if ( ! function_exists( 'iarf_notification_deliver_once' ) || ! function_exists( 'iarf_notification_schedule_action' ) ) return;
			$source_type = 'pandrator_subtitle_' . $kind;
			$failed_channels = [];
			foreach ( self::CHANNELS_BY_KIND[ $kind ] as $channel ) {
				if ( 'email' === $channel ) {
					$user = function_exists( 'get_userdata' ) ? get_userdata( $recipient_id ) : null;
					$email = self::valid_email_for( $recipient_id );
					if ( ! is_object( $user ) || '' === $email ) continue;
					$result = iarf_notification_deliver_once(
						$source_type,
						$seed,
						$recipient_id,
						'email',
						static function() use ( $kind, $snapshot, $user, $email ) {
							$send = static function() use ( $kind, $snapshot, $user, $email ) {
								if ( ! function_exists( 'iarf_send_notification_email' ) ) return false;
								$subject = self::subject_for( $kind, $snapshot );
								return iarf_send_notification_email( [
									'stream' => 'operational_roster',
									'to' => $email,
									'target_user' => $user,
									'subject' => $subject,
									'display_title' => $subject,
									'header_label' => __( 'Subtitle corrections', 'iarf-network' ),
									'preheader' => self::sentence_for( $kind, $snapshot ),
									'content' => self::mail_content( $kind, $snapshot, $user ),
									'link' => (string) $snapshot['link'],
									'button_text' => __( 'Open the subtitle item', 'iarf-network' ),
									'footer_text' => __( 'Notification settings', 'iarf-network' ),
									'footer_note' => __( 'You are receiving this because it concerns subtitle corrections. These messages cannot be switched off.', 'iarf-network' ),
									'show_author_header' => false,
									'context' => __( 'Subtitle corrections', 'iarf-network' ),
								] );
							};
							if ( class_exists( 'IARF_Translation_Work_Notifications', false ) ) {
								return IARF_Translation_Work_Notifications::in_locale( (int) $user->ID, $send );
							}
							return $send();
						}
					);
					if ( ! self::channel_is_terminal( $source_type, $seed, $recipient_id, 'email', $result ) ) $failed_channels[] = 'email';
					continue;
				}
				if ( function_exists( 'iarf_notification_channel_is_enabled' )
					&& ! iarf_notification_channel_is_enabled( $recipient_id, 'in_app', 0, 'transactional' ) ) {
					continue;
				}
				$result = iarf_notification_deliver_once(
					$source_type,
					$seed,
					$recipient_id,
					'in_app',
					static function() use ( $kind, $snapshot, $seed, $recipient_id ) {
						if ( ! function_exists( 'bp_notifications_add_notification' ) ) return false;
						$date_notified = function_exists( 'bp_core_current_time' ) ? bp_core_current_time() : gmdate( 'Y-m-d H:i:s' );
						$notification_id = bp_notifications_add_notification( [
							'user_id' => $recipient_id,
							'item_id' => $seed,
							'secondary_item_id' => 0,
							'component_name' => 'members',
							'component_action' => 'pandrator_subtitle_' . $kind,
							'date_notified' => $date_notified,
							'is_new' => 1,
						] );
						if ( ! $notification_id ) return false;
						if ( function_exists( 'bp_notifications_update_meta' ) ) {
							bp_notifications_update_meta( (int) $notification_id, 'iarf_pandrator_subtitle', $snapshot );
						}
						return true;
					}
				);
				if ( ! self::channel_is_terminal( $source_type, $seed, $recipient_id, 'in_app', $result ) ) $failed_channels[] = 'in_app';
			}
			if ( [] === $failed_channels || $attempt >= 5 ) return;
			$retry = false;
			foreach ( $failed_channels as $channel ) {
				if ( ! self::attempts_exhausted( $source_type, $seed, $recipient_id, $channel ) ) { $retry = true; break; }
			}
			if ( ! $retry ) return;
			$retry_job = $job;
			$retry_job['attempt'] = $attempt + 1;
			$retry_job['snapshot'] = $snapshot;
			$delay = $attempt * 15 * ( defined( 'MINUTE_IN_SECONDS' ) ? (int) MINUTE_IN_SECONDS : 60 );
			iarf_notification_schedule_action( 'iarf_pandrator_subtitle_deliver', [ $retry_job ], $delay );
		} catch ( Throwable $error ) {
			error_log( 'iarf-network: pandrator subtitle notices (deliver) failed: ' . $error->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logged, then carried on.
		}
	}

	/** The one sentence every channel shares, built from the snapshot at read time. */
	public static function sentence_for( string $kind, array $snapshot ): string {
		$title = is_string( $snapshot['title'] ?? null ) ? $snapshot['title'] : '';
		$language = is_string( $snapshot['language_label'] ?? null ) && '' !== $snapshot['language_label'] ? $snapshot['language_label'] : (string) ( $snapshot['language'] ?? '' );
		$count = (int) ( $snapshot['count'] ?? 0 );
		$variant = is_string( $snapshot['variant'] ?? null ) ? $snapshot['variant'] : '';
		switch ( $kind ) {
			case 'subtitles_applied':
				/* translators: 1: the session or course title, 2: the language name. */
				return sprintf( __( 'Your corrections to “%1$s” (%2$s) are now applied.', 'iarf-network' ), $title, $language );
			case 'subtitles_returned':
				if ( 'failed' === $variant ) {
					/* translators: 1: the session or course title, 2: the language name. */
					return sprintf( __( 'Pandrator could not apply your corrections to “%1$s” (%2$s). Your text is kept as a draft.', 'iarf-network' ), $title, $language );
				}
				if ( 'partial' === $variant ) {
					/* translators: 1: the number of passages, 2: the session or course title, 3: the language name. */
					return sprintf( _n( 'Someone changed %1$d passage of “%2$s” (%3$s) while your corrections were waiting. The rest are applied. Your text is kept next to theirs.', 'Someone changed %1$d passages of “%2$s” (%3$s) while your corrections were waiting. The rest are applied. Your text is kept next to theirs.', $count, 'iarf-network' ), $count, $title, $language );
				}
				/* translators: 1: the session or course title, 2: the language name. */
				return sprintf( __( 'Someone changed passages of “%1$s” (%2$s) while your corrections were waiting. Nothing was applied; your text is kept as a draft.', 'iarf-network' ), $title, $language );
			case 'subtitles_ready':
				$actor = is_string( $snapshot['actor_name'] ?? null ) && '' !== trim( $snapshot['actor_name'] ) ? trim( $snapshot['actor_name'] ) : __( 'Someone', 'iarf-network' );
				/* translators: 1: the name of the person who made the corrections, 2: the language name, 3: the session or course title. */
				return sprintf( __( '%1$s’s corrections to the %2$s subtitles of “%3$s” are applied. Check the speech plan before the next dub.', 'iarf-network' ), $actor, $language, $title );
			case 'subtitles_import_held':
				$error_code = is_string( $snapshot['error_code'] ?? null ) ? $snapshot['error_code'] : '';
				if ( 'network_changed_since_import' === $error_code ) {
					/* translators: 1: the session or course title, 2: the language name. */
					return sprintf( __( 'The applied %2$s subtitles of “%1$s” could not be imported into the course because its subtitle track changed in the Network. Compare the track, then unbind and rebind or fetch again. Nothing in the course was changed.', 'iarf-network' ), $title, $language );
				}
				if ( 'binding_out_of_date' === $error_code ) {
					/* translators: 1: the session or course title, 2: the language name. */
					return sprintf( __( 'The applied %2$s subtitles of “%1$s” could not be imported into the course because the course English or its recording changed since it was bound. Bring Pandrator up to date, then fetch again. Nothing in the course was changed.', 'iarf-network' ), $title, $language );
				}
				if ( 'course_revision_conflict' === $error_code ) {
					/* translators: 1: the session or course title, 2: the language name. */
					return sprintf( __( 'The applied %2$s subtitles of “%1$s” could not be imported into the course because the course kept changing while it ran. Fetch again once it is quieter. Nothing in the course was changed.', 'iarf-network' ), $title, $language );
				}
				/* translators: 1: the session or course title, 2: the language name. */
				return sprintf( __( 'The applied %2$s subtitles of “%1$s” could not be imported into the course. Nothing in the course was changed.', 'iarf-network' ), $title, $language );
			case 'pandrator_unreachable':
				if ( 'token' === $variant ) {
					/* translators: %d: the number of corrections waiting. */
					return sprintf( _n( 'Pandrator refused the connection token. %d correction is waiting to be applied.', 'Pandrator refused the connection token. %d corrections are waiting to be applied.', max( 1, $count ), 'iarf-network' ), max( 1, $count ) );
				}
				/* translators: %d: the number of corrections waiting. */
				return sprintf( _n( 'Pandrator has been unreachable for 24 hours. %d correction is waiting to be applied.', 'Pandrator has been unreachable for 24 hours. %d corrections are waiting to be applied.', max( 1, $count ), 'iarf-network' ), max( 1, $count ) );
			default:
				return __( 'A subtitle correction has changed.', 'iarf-network' );
		}
	}

	/** An email subject for one notice kind. */
	public static function subject_for( string $kind, array $snapshot ): string {
		unset( $snapshot );
		switch ( $kind ) {
			case 'subtitles_returned': return __( 'Subtitle corrections changed meanwhile', 'iarf-network' );
			case 'subtitles_ready': return __( 'Subtitles applied: check the speech plan', 'iarf-network' );
			case 'pandrator_unreachable': return __( 'Pandrator is unreachable', 'iarf-network' );
			case 'subtitles_import_held': return __( 'Applied subtitles could not be imported into the course', 'iarf-network' );
			default: return __( 'Subtitle corrections applied', 'iarf-network' );
		}
	}

	/**
	 * Build in-app text and link from a notification's stored snapshot.
	 * Missing or malformed meta falls back to a plain sentence, as
	 * TR-14's formatting does.
	 *
	 * @return array{text:string,link:string}
	 */
	public static function format_snapshot( int $notification_id, string $action ): array {
		$fallback_link = function_exists( 'home_url' ) ? home_url( '/translations/' ) : '/translations/';
		$fallback = [ 'text' => __( 'A subtitle correction has changed.', 'iarf-network' ), 'link' => $fallback_link ];
		$kind = str_starts_with( $action, 'pandrator_subtitle_' ) ? substr( $action, strlen( 'pandrator_subtitle_' ) ) : '';
		if ( ! isset( self::CHANNELS_BY_KIND[ $kind ] ) || $notification_id <= 0 || ! function_exists( 'bp_notifications_get_meta' ) ) return $fallback;
		$meta = bp_notifications_get_meta( $notification_id, 'iarf_pandrator_subtitle', true );
		if ( ! is_array( $meta ) || ! self::valid_snapshot( $meta ) ) return $fallback;
		$snapshot = self::normalise_snapshot( $meta );
		$link = (string) $snapshot['link'];
		if ( '' !== $link && function_exists( 'esc_url_raw' ) ) $link = esc_url_raw( $link );
		if ( '' === $link || ( ! str_starts_with( $link, 'http' ) && ! str_starts_with( $link, '/' ) ) || str_contains( $link, '<' ) ) {
			$link = '' !== $snapshot['language'] && function_exists( 'home_url' )
				? home_url( '/translations/' . rawurlencode( (string) $snapshot['language'] ) . '/' )
				: $fallback_link;
		}
		return [ 'text' => self::sentence_for( $kind, $snapshot ), 'link' => $link ];
	}

	private static function mail_content( string $kind, array $snapshot, object $user ): string {
		$name = is_string( $user->display_name ?? null ) ? trim( $user->display_name ) : '';
		if ( '' === $name && is_string( $user->user_login ?? null ) ) $name = trim( $user->user_login );
		$content = '';
		if ( '' !== $name && function_exists( 'esc_html' ) ) {
			$content .= '<p style="font-size: 16px; margin-bottom: 20px;">' . esc_html( sprintf( __( 'Hello %s,', 'iarf-network' ), $name ) ) . '</p>';
		}
		$content .= '<p>' . ( function_exists( 'esc_html' ) ? esc_html( self::sentence_for( $kind, $snapshot ) ) : self::sentence_for( $kind, $snapshot ) ) . '</p>';
		$title = (string) ( $snapshot['title'] ?? '' );
		if ( '' !== $title ) {
			$label = function_exists( 'esc_html' ) ? esc_html( $title ) : $title;
			$content .= '<div style="background-color:#F9FAFB; border-left: 4px solid ' . IARF_Email_Brand::accent_colour() . '; padding:15px; margin: 25px 0; color: #374151;">' . $label . '</div>';
		}
		return $content;
	}

	private static function recipient_is_usable( int $user_id ): bool {
		if ( $user_id <= 0 ) return false;
		if ( function_exists( 'iarf_notification_user_is_active' ) ) {
			if ( ! iarf_notification_user_is_active( $user_id ) ) return false;
		} elseif ( function_exists( 'get_userdata' ) ) {
			$user = get_userdata( $user_id );
			if ( ! is_object( $user ) ) return false;
			if ( isset( $user->user_status ) && (int) $user->user_status !== 0 ) return false;
			if ( isset( $user->spam ) && (int) $user->spam === 1 ) return false;
			if ( isset( $user->deleted ) && (int) $user->deleted === 1 ) return false;
		} else {
			return false;
		}
		if ( function_exists( 'iarf_user_is_approved' ) && ! iarf_user_is_approved( $user_id ) ) return false;
		return true;
	}

	private static function valid_email_for( int $user_id ): string {
		if ( ! function_exists( 'get_userdata' ) || ! function_exists( 'is_email' ) ) return '';
		$user = get_userdata( $user_id );
		if ( ! is_object( $user ) || ! is_string( $user->user_email ?? null ) ) return '';
		$email = trim( $user->user_email );
		if ( '' === $email ) return '';
		$validated = is_email( $email );
		return is_string( $validated ) && '' !== $validated ? $validated : '';
	}

	private static function attempts_exhausted( string $source_type, int $seed, int $recipient_id, string $channel ): bool {
		return function_exists( 'iarf_notification_delivery_attempts_exhausted' )
			&& iarf_notification_delivery_attempts_exhausted( $source_type, $seed, $recipient_id, $channel, 5 );
	}

	private static function channel_is_terminal( string $source_type, int $seed, int $recipient_id, string $channel, $result ): bool {
		if ( function_exists( 'iarf_notification_delivery_is_terminal' ) ) {
			return (bool) iarf_notification_delivery_is_terminal( $source_type, $seed, $recipient_id, $channel );
		}
		return (bool) $result;
	}

	private static function valid_snapshot( $snapshot ): bool {
		if ( ! is_array( $snapshot ) ) return false;
		foreach ( [ 'title', 'language', 'language_label', 'actor_name', 'link', 'variant', 'item_ref', 'branch_id', 'error_code' ] as $field ) {
			if ( array_key_exists( $field, $snapshot ) && ! is_string( $snapshot[ $field ] ) ) return false;
		}
		if ( array_key_exists( 'count', $snapshot ) && ! is_int( $snapshot['count'] ) ) return false;
		if ( array_key_exists( 'head_artifact_id', $snapshot ) && ! is_string( $snapshot['head_artifact_id'] ) ) return false;
		return true;
	}

	private static function normalise_snapshot( array $snapshot ): array {
		return [
			'title' => self::cap_text( is_string( $snapshot['title'] ?? null ) ? $snapshot['title'] : '', 120 ),
			'language' => self::cap_text( is_string( $snapshot['language'] ?? null ) ? $snapshot['language'] : '', 35 ),
			'language_label' => self::cap_text( is_string( $snapshot['language_label'] ?? null ) ? $snapshot['language_label'] : '', 60 ),
			'actor_name' => self::cap_text( is_string( $snapshot['actor_name'] ?? null ) ? $snapshot['actor_name'] : '', 200 ),
			'count' => (int) ( $snapshot['count'] ?? 0 ),
			'variant' => is_string( $snapshot['variant'] ?? null ) ? $snapshot['variant'] : '',
			'link' => is_string( $snapshot['link'] ?? null ) ? $snapshot['link'] : '',
			'item_ref' => is_string( $snapshot['item_ref'] ?? null ) ? $snapshot['item_ref'] : '',
			'branch_id' => is_string( $snapshot['branch_id'] ?? null ) ? $snapshot['branch_id'] : '',
			'head_artifact_id' => is_string( $snapshot['head_artifact_id'] ?? null ) ? $snapshot['head_artifact_id'] : '',
			'error_code' => self::cap_text( is_string( $snapshot['error_code'] ?? null ) ? $snapshot['error_code'] : '', 64 ),
		];
	}

	/** Channels for one notice kind, for tests. */
	public static function channels_for( string $kind ): array {
		return self::CHANNELS_BY_KIND[ $kind ] ?? [];
	}

	private static function cap_text( string $value, int $max ): string {
		if ( self::text_length( $value ) <= $max ) return $value;
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : substr( $value, 0, $max );
	}

	private static function text_length( string $value ): int {
		if ( function_exists( 'mb_strlen' ) ) return mb_strlen( $value, 'UTF-8' );
		$count = preg_match_all( '/./us', $value );
		return false === $count ? PHP_INT_MAX : $count;
	}
}
