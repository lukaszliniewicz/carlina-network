<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The subtitle outbox job (TR-63a2 slice 4, design section 3): while
 * anything waits, one S1 probe per bound project every five minutes,
 * Retry-After honoured, then the outbox in order — at most 50 calls a
 * round, each application as S3 with `rebase: "passages"` and its
 * stored key. A refused token stops the round. Scheduling follows
 * TR-14's deliveries: a single queued action, rescheduled while
 * anything still waits.
 */
final class IARF_Pandrator_Subtitle_Outbox {
	public const HOOK = 'iarf_pandrator_outbox_deliver';
	private const MAX_CALLS = 50;
	private static bool $running = false;

	/** Hook the job into the scheduler. */
	public static function register_hooks(): void {
		add_action( self::HOOK, [ __CLASS__, 'cron' ], 10, 1 );
	}

	/** Schedule one round, unless the scheduler already has one pending. */
	public static function schedule_next( int $delay = 300 ): void {
		if ( function_exists( 'iarf_notification_schedule_action' ) ) {
			iarf_notification_schedule_action( self::HOOK, [], max( 0, $delay ) );
		} elseif ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time() + max( 1, $delay ), self::HOOK, [] );
		}
	}

	/** The scheduled entry point. */
	public static function cron( $args = [] ): void {
		unset( $args );
		self::process_round();
	}

	/** The named lock one round holds, so a staff retry cannot run beside the cron round. */
	public static function lock_name(): string {
		$db = IARF_Pandrator_Subtitle_Store::db();
		$identity = implode( '|', [ (string) ( defined( 'DB_NAME' ) ? DB_NAME : ( $db->dbname ?? '' ) ), (string) ( $db->prefix ?? '' ) ] );
		return 'iarf_pandr_outbox_' . substr( hash( 'sha256', $identity ), 0, 32 );
	}

	private static function acquire_lock(): bool {
		$db = IARF_Pandrator_Subtitle_Store::db();
		if ( ! is_object( $db ) || ! method_exists( $db, 'get_var' ) || ! method_exists( $db, 'prepare' ) ) return false;
		try {
			$locked = $db->get_var( $db->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) );
		} catch ( Throwable $error ) {
			unset( $error );
			return false;
		}
		// WordPress returns the lock count as a string, int or float by driver.
		return 1 === (int) $locked || '1' === (string) $locked;
	}

	private static function release_lock(): void {
		$db = IARF_Pandrator_Subtitle_Store::db();
		if ( ! is_object( $db ) || ! method_exists( $db, 'get_var' ) || ! method_exists( $db, 'prepare' ) ) return;
		try {
			$db->get_var( $db->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * One round: probe each bound project once, then send due entries in
	 * queue order, then run the imports that were already waiting when
	 * the round began (TR-63a3: an application recorded during the round
	 * queues its import for a later round, never inside the round that
	 * applied it). Returns a summary for staff retries and tests.
	 *
	 * @return array{processed:int,calls:int,outcomes:list<array<string,mixed>>,waiting:int,probe_failed:bool,busy:bool,imports_processed:int,import_outcomes:array,imports_reclaimed?:int}
	 */
	public static function process_round( $client = null, bool $fail_if_busy = false, $import_service = null ): array {
		$summary = [ 'processed' => 0, 'calls' => 0, 'outcomes' => [], 'waiting' => 0, 'probe_failed' => false, 'busy' => false, 'imports_processed' => 0, 'import_outcomes' => [] ];
		if ( self::$running || ! IARF_Pandrator_Subtitle_Store::ready() ) {
			$summary['busy'] = true;
			return $summary;
		}
		if ( ! self::acquire_lock() ) {
			$summary['busy'] = true;
			return $summary;
		}
		self::$running = true;
		try {
			IARF_Pandrator_Subtitle_Store::outbox_reclaim_stale();
			$summary['imports_reclaimed'] = IARF_Pandrator_Subtitle_Store::import_reclaim_stale();
			$client = $client ?? IARF_Translation_Review_Provider::pandrator_client();
			if ( null === $client ) return $summary;
			$entries = IARF_Pandrator_Subtitle_Store::outbox_entries( [ 'waiting' ] );
			$imports = IARF_Pandrator_Subtitle_Store::imports_ready() ? IARF_Pandrator_Subtitle_Store::import_entries( [ 'waiting' ] ) : [];
			if ( [] === $entries && [] === $imports ) {
				if ( [] !== IARF_Pandrator_Subtitle_Store::outbox_entries( [ 'sending' ] ) ) self::schedule_next( 660 );
				return $summary;
			}
			$bound = IARF_Pandrator_Subtitle_Store::bound_languages_checked();
			if ( null === $bound ) {
				// The bindings could not be read. An unreadable binding says nothing about an entry, so none is failed; the round runs again.
				self::schedule_next( 300 );
				return $summary;
			}
			$by_branch = [];
			foreach ( $bound as $row ) $by_branch[ (string) $row['branch_id'] ] = $row;
			$entry_projects = [];
			foreach ( $entries as $entry ) {
				$row = $by_branch[ (string) ( $entry['branch_id'] ?? '' ) ] ?? null;
				if ( null !== $row ) $entry_projects[ (string) $row['translation_project_id'] ] = true;
			}
			$projects = [];
			foreach ( $bound as $row ) {
				if ( isset( $entry_projects[ (string) $row['translation_project_id'] ] ) ) $projects[ (string) $row['translation_project_id'] ][] = $row;
			}
			$account_map = class_exists( 'IARF_Pandrator_Settings', false ) ? (array) IARF_Pandrator_Settings::get()['account_map'] : [];
			$failed_projects = [];
			$token_refused = false;
			foreach ( $projects as $project_id => $rows ) {
				if ( self::MAX_CALLS <= $summary['calls'] ) break;
				// A project whose entries all wait for a future Retry-After is not probed.
				$due = false;
				foreach ( $entries as $candidate ) {
					$row = $by_branch[ (string) ( $candidate['branch_id'] ?? '' ) ] ?? null;
					if ( null === $row || (string) $row['translation_project_id'] !== $project_id ) continue;
					$next_attempt = isset( $candidate['next_attempt_at'] ) && is_string( $candidate['next_attempt_at'] ) && '' !== $candidate['next_attempt_at'] ? strtotime( $candidate['next_attempt_at'] . ' UTC' ) : null;
					if ( null === $next_attempt || $next_attempt <= time() ) { $due = true; break; }
				}
				if ( ! $due ) {
					$failed_projects[ $project_id ] = true;
					continue;
				}
				++$summary['calls'];
				$project = $client->get_translation_project( $project_id, 'long' );
				if ( is_wp_error( $project ) ) {
					$failed_projects[ $project_id ] = $project;
					$summary['probe_failed'] = true;
					$data = (array) ( $project->get_error_data() ?? [] );
					if ( 'refused' === (string) ( $data['classification'] ?? '' ) ) $token_refused = true;
					$retry_after = isset( $data['retry_after'] ) && null !== $data['retry_after'] ? max( 0, (int) $data['retry_after'] ) : 300;
					$next = gmdate( 'Y-m-d H:i:s', time() + $retry_after );
					$classification = (string) ( $data['classification'] ?? '' );
					$code = (string) ( $data['pandrator_code'] ?? $data['classification'] ?? 'offline' );
					foreach ( $entries as $entry ) {
						$row = $by_branch[ (string) ( $entry['branch_id'] ?? '' ) ] ?? null;
						if ( null !== $row && (string) $row['translation_project_id'] === $project_id ) {
							$tries = IARF_Pandrator_Subtitle_Store::outbox_note_probe( (int) $entry['id'], $next, $code );
							// A project Pandrator does not know is gone for good. An invalid answer gets three tries, since it may be a fault that clears.
							if ( 'not_found' === $classification || ( 'invalid' === $classification && $tries >= 3 ) ) {
								$entry_item = IARF_Pandrator_Subtitle_Store::item_by_id( (int) ( $entry['item_id'] ?? 0 ) );
								if ( null !== $entry_item ) {
									IARF_Pandrator_Subtitle_Service::fail_entry_permanent( $entry, $entry_item, $code, false, true );
									++$summary['processed'];
									$summary['outcomes'][] = [ 'entry_id' => (int) $entry['id'], 'status' => 'failed', 'error_code' => $code ];
								}
							}
						}
					}
					continue;
				}
				IARF_Pandrator_Subtitle_Store::refresh_from_project( is_array( $project ) ? $project : [], $rows, $account_map );
			}
			$now = time();
			foreach ( $entries as $entry ) {
				if ( self::MAX_CALLS <= $summary['calls'] || $token_refused ) break;
				$row = $by_branch[ (string) ( $entry['branch_id'] ?? '' ) ] ?? null;
				if ( null === $row ) {
					// The branch is no longer bound to this language: the entry can never be sent.
					$entry_item = IARF_Pandrator_Subtitle_Store::item_by_id( (int) ( $entry['item_id'] ?? 0 ) );
					if ( null !== $entry_item ) {
						IARF_Pandrator_Subtitle_Service::fail_entry_permanent( $entry, $entry_item, 'branch_unbound', false, true );
						++$summary['processed'];
						$summary['outcomes'][] = [ 'entry_id' => (int) $entry['id'], 'status' => 'failed', 'error_code' => 'branch_unbound' ];
					}
					continue;
				}
				if ( isset( $failed_projects[ (string) $row['translation_project_id'] ] ) ) continue;
				$current = IARF_Pandrator_Subtitle_Store::outbox_entry( (int) $entry['id'] );
				if ( null === $current || 'waiting' !== (string) $current['state'] ) continue;
				$next_attempt = isset( $current['next_attempt_at'] ) && is_string( $current['next_attempt_at'] ) && '' !== $current['next_attempt_at'] ? strtotime( $current['next_attempt_at'] . ' UTC' ) : null;
				if ( null !== $next_attempt && $next_attempt > $now ) continue;
				if ( IARF_Pandrator_Subtitle_Store::outbox_branch_blocked( (string) $current['branch_id'], (int) $current['id'] ) ) continue;
				$item = IARF_Pandrator_Subtitle_Store::item_by_id( (int) $current['item_id'] );
				if ( null !== $item && ! empty( $item['branch_trashed'] ) ) {
					IARF_Pandrator_Subtitle_Service::fail_entry_permanent( $current, $item, 'branch_trashed', false, true );
					++$summary['processed'];
					$summary['outcomes'][] = [ 'entry_id' => (int) $current['id'], 'status' => 'failed', 'error_code' => 'branch_trashed' ];
					continue;
				}
				$ctx = IARF_Pandrator_Subtitle_Service::context_for_entry( $current );
				if ( null === $ctx ) continue;
				++$summary['calls'];
				$outcome = IARF_Pandrator_Subtitle_Service::attempt_entry( $ctx, $current, false );
				++$summary['processed'];
				$summary['outcomes'][] = [
					'entry_id' => (int) $current['id'],
					'status' => (string) ( $outcome['status'] ?? 'queued' ),
					'error_code' => (string) ( $outcome['error_code'] ?? '' ),
				];
				if ( 'refused' === (string) ( $outcome['classification'] ?? '' ) ) {
					$token_refused = true;
					break;
				}
				if ( 'offline' === (string) ( $outcome['classification'] ?? '' ) ) {
					// This project is unreachable: its other entries wait for the next round.
					$failed_projects[ (string) $row['translation_project_id'] ] = true;
				}
			}
			// TR-63a3: the imports waiting when the round began, in queue
			// order, under the same call budget and the same lock. An
			// import queued by an application this round waits for the next.
			if ( [] !== $imports && ! $token_refused ) {
				if ( null === $import_service ) {
					if ( ! class_exists( 'IARF_Pandrator_Subtitle_Import_Service', false ) ) require_once __DIR__ . '/class-pandrator-subtitle-import-service.php';
					$import_service = class_exists( 'IARF_Pandrator_Subtitle_Import_Service', false ) ? new IARF_Pandrator_Subtitle_Import_Service( $client ) : null;
				}
				if ( null !== $import_service ) {
					foreach ( $imports as $import ) {
						if ( self::MAX_CALLS <= $summary['calls'] ) break;
						$current_import = IARF_Pandrator_Subtitle_Store::import_entry( (int) $import['id'] );
						if ( null === $current_import || 'waiting' !== (string) $current_import['state'] ) continue;
						$next_attempt = isset( $current_import['next_attempt_at'] ) && is_string( $current_import['next_attempt_at'] ) && '' !== $current_import['next_attempt_at'] ? strtotime( $current_import['next_attempt_at'] . ' UTC' ) : null;
						if ( null !== $next_attempt && $next_attempt > $now ) continue;
						$outcome = $import_service->attempt_import( $current_import );
						$summary['calls'] += (int) ( $outcome['calls'] ?? 0 );
						++$summary['imports_processed'];
						$summary['import_outcomes'][] = [
							'import_id' => (int) $current_import['id'],
							'status' => (string) ( $outcome['status'] ?? 'waiting' ),
							'error_code' => (string) ( $outcome['error_code'] ?? '' ),
						];
					}
				}
			}
			$remaining_imports = IARF_Pandrator_Subtitle_Store::imports_ready() ? IARF_Pandrator_Subtitle_Store::import_entries( [ 'waiting', 'running' ] ) : [];
			$summary['imports_waiting'] = count( $remaining_imports );
			$remaining = IARF_Pandrator_Subtitle_Store::outbox_entries( [ 'waiting', 'sending' ] );
			$summary['waiting'] = count( $remaining );
			// Staff are told when Pandrator has been unreachable for 24 hours
			// with something still waiting, measured from the last contact
			// the connection recorded (fix 14, design section 3).
			if ( [] !== $remaining ) {
				$first = $remaining[0];
				if ( ! class_exists( 'IARF_Pandrator_Settings', false ) ) require_once dirname( __DIR__ ) . '/integrations/class-pandrator-settings.php';
				$state = class_exists( 'IARF_Pandrator_Settings', false ) ? IARF_Pandrator_Settings::connection_state() : [];
				$contact = isset( $state['last_contact'] ) && is_string( $state['last_contact'] ) ? strtotime( $state['last_contact'] ) : false;
				if ( false === $contact ) $contact = isset( $state['last_failure']['at'] ) ? strtotime( (string) $state['last_failure']['at'] ) : false;
				$outage = is_string( $state['outage_since'] ?? null ) ? strtotime( (string) $state['outage_since'] ) : false;
				if ( false !== $contact && $contact <= time() - 86400 && false !== $outage && $outage <= time() - 86400 ) {
					if ( ! class_exists( 'IARF_Pandrator_Subtitle_Notices', false ) ) {
						$file = dirname( __DIR__ ) . '/notifications/class-pandrator-subtitle-notices.php';
						if ( is_file( $file ) ) require_once $file;
					}
					if ( class_exists( 'IARF_Pandrator_Subtitle_Notices', false ) ) {
						$first_item = IARF_Pandrator_Subtitle_Store::item_by_id( (int) ( $first['item_id'] ?? 0 ) ) ?? [];
						IARF_Pandrator_Subtitle_Notices::unreachable_24h( count( $remaining ), (int) $first['id'], $first, is_array( $first_item ) ? $first_item : [] );
					}
				}
			}
			if ( [] !== $remaining || [] !== $remaining_imports ) {
				$earliest = null;
				foreach ( array_merge( $remaining, $remaining_imports ) as $entry ) {
					$next_attempt = isset( $entry['next_attempt_at'] ) && is_string( $entry['next_attempt_at'] ) && '' !== $entry['next_attempt_at'] ? strtotime( $entry['next_attempt_at'] . ' UTC' ) : null;
					if ( null !== $next_attempt && ( null === $earliest || $next_attempt < $earliest ) ) $earliest = $next_attempt;
				}
				$delay = null === $earliest ? 300 : max( 0, min( 300, $earliest - time() ) );
				if ( 0 === $delay && ( $summary['probe_failed'] || 0 === $summary['processed'] ) ) $delay = 60;
				self::schedule_next( $delay );
			}
			return $summary;
		} finally {
			self::$running = false;
			self::release_lock();
		}
	}
}
