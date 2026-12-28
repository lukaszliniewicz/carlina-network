<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The subtitle import (TR-63a3, design sections 5 and 6): after an
 * application is recorded in Pandrator, one import per branch head is
 * queued and run by the scheduled outbox job, never inside a hook or a
 * piece's lock. The import starts the subtitle export (P8 preview then
 * execute under stored keys), follows it (P9), reads its manifest (P10)
 * and the bytes (P12), checks everything before writing anything, and
 * lands the file in the course's working revision as a guarded
 * replacement of the target track through the variant writer. Nothing
 * here publishes the course.
 *
 * Guards that hold the import, with staff told at once: the course
 * English or the main recording changed since binding
 * (`binding_out_of_date`), the target track changed in the Network since
 * the last import (`network_changed_since_import`), and a course
 * revision conflict left after one re-read (`course_revision_conflict`).
 * An output failing a check writes nothing and is flagged with its code
 * on the import record.
 */
final class IARF_Pandrator_Subtitle_Import_Service {

	private $client;
	/** @var null|callable(array<string,mixed>):(array<string,mixed>|WP_Error) */
	private $library_creator;
	/** @var null|callable(int,array<string,mixed>):(array<string,mixed>|WP_Error) */
	private $track_writer;
	private $parser;

	public function __construct( $client = null, $library_creator = null, $track_writer = null, $parser = null ) {
		$this->client = $client ?: ( class_exists( 'IARF_Pandrator_Client', false ) ? IARF_Pandrator_Client::from_settings() : null );
		$this->library_creator = $library_creator;
		$this->track_writer = $track_writer;
		$this->parser = $parser;
	}

	/** The client, from the review provider's seam when none was injected. */
	private function client() {
		if ( null !== $this->client ) return $this->client;
		if ( class_exists( 'IARF_Translation_Review_Provider', false ) ) return IARF_Translation_Review_Provider::pandrator_client();
		if ( ! class_exists( 'IARF_Pandrator_Client', false ) ) require_once dirname( __DIR__ ) . '/integrations/class-pandrator-client.php';
		return IARF_Pandrator_Client::from_settings();
	}

	/** The subtitle parser, loaded when available. */
	private function parser() {
		if ( null !== $this->parser ) return $this->parser;
		if ( ! class_exists( 'IARF_LMS_Subtitle_Workspace_Service', false ) ) {
			$file = dirname( __DIR__ ) . '/lms/services/class-subtitle-workspace-service.php';
			if ( is_file( $file ) ) require_once $file;
		}
		$this->parser = class_exists( 'IARF_LMS_Subtitle_Workspace_Service', false ) ? new IARF_LMS_Subtitle_Workspace_Service() : null;
		return $this->parser;
	}

	/** One import record as an answer carries it. */
	public static function present_import( array $row ): array {
		return [
			'id' => (int) ( $row['id'] ?? 0 ),
			'state' => (string) ( $row['state'] ?? '' ),
			'origin' => (string) ( $row['origin'] ?? '' ),
			'binding_id' => (int) ( $row['binding_id'] ?? 0 ),
			'language' => (string) ( $row['language_code'] ?? '' ),
			'branch_id' => (string) ( $row['branch_id'] ?? '' ),
			'expected_head_artifact_id' => (string) ( $row['expected_head_artifact_id'] ?? '' ),
			'expected_head_revision' => isset( $row['expected_head_revision'] ) && null !== $row['expected_head_revision'] ? (int) $row['expected_head_revision'] : null,
			'artifact_id' => isset( $row['artifact_id'] ) && '' !== (string) $row['artifact_id'] ? (string) $row['artifact_id'] : null,
			'artifact_sha256' => (string) ( $row['artifact_sha256'] ?? '' ),
			'source_translation_revision' => isset( $row['source_translation_revision'] ) && null !== $row['source_translation_revision'] ? (int) $row['source_translation_revision'] : null,
			'library_version_id' => isset( $row['library_version_id'] ) && null !== $row['library_version_id'] ? (int) $row['library_version_id'] : null,
			'library_hash' => (string) ( $row['library_hash'] ?? '' ),
			'track_id' => isset( $row['track_id'] ) && null !== $row['track_id'] ? (int) $row['track_id'] : null,
			'content_revision' => isset( $row['content_revision'] ) && null !== $row['content_revision'] ? (int) $row['content_revision'] : null,
			'error_code' => (string) ( $row['error_code'] ?? '' ),
			'last_error_code' => (string) ( $row['last_error_code'] ?? '' ),
			'reason' => self::reason_for( (string) ( $row['error_code'] ?? '' ) ),
			'imported_at' => IARF_Pandrator_Subtitle_Store::iso( $row['imported_at'] ?? null ),
		];
	}

	/** A short reason staff can act on, for one import problem code. */
	public static function reason_for( string $code ): string {
		switch ( $code ) {
			case 'binding_out_of_date': return __( 'The course English or its recording changed since binding.', 'iarf-network' );
			case 'network_changed_since_import': return __( 'The subtitle track changed in the Network since the last import.', 'iarf-network' );
			case 'course_revision_conflict': return __( 'The course changed while the import ran.', 'iarf-network' );
			case 'source_translation_mismatch': return __( 'The export was not made from the applied head.', 'iarf-network' );
			case 'artifact_hash_mismatch': return __( 'The downloaded file did not match its manifest.', 'iarf-network' );
			case 'subtitle_file_invalid': return __( 'The exported file failed the subtitle parser limits.', 'iarf-network' );
			case 'branch_unbound': return __( 'This language is no longer bound to that branch.', 'iarf-network' );
			case '': return '';
			default: return __( 'The import did not land.', 'iarf-network' );
		}
	}

	/**
	 * Run one queued import attempt. The row is claimed conditionally, so
	 * a staff fetch or a second job round can never run it twice at once.
	 *
	 * @return array{status:string,error_code:string,calls:int,import:array<string,mixed>|null}
	 */
	public function attempt_import( array $row ): array {
		$calls = 0;
		$claimed = IARF_Pandrator_Subtitle_Store::import_claim( (int) ( $row['id'] ?? 0 ) );
		if ( null === $claimed ) return [ 'status' => 'waiting', 'error_code' => '', 'calls' => 0, 'import' => IARF_Pandrator_Subtitle_Store::import_entry( (int) ( $row['id'] ?? 0 ) ) ];
		$row = $claimed;

		$bound = $this->bound_for( $row );
		if ( null === $bound ) {
			return $this->fail_import( $row, null, 'branch_unbound', null, $calls );
		}
		$course = $this->course_row( (int) $bound['course_id'] );
		if ( null === $course ) {
			return $this->fail_import( $row, $bound, 'course_not_found', null, $calls );
		}

		// A retry after a crash between the writer and the record: this
		// import's own Library version is already the selected source.
		$target = $this->current_target( $bound );
		if ( ! empty( $row['library_version_id'] ) && null !== $target && (int) $target['library_version_id'] === (int) $row['library_version_id'] ) {
			$record = $this->record_from_row( $row, $bound, $target, $course );
			return $this->complete_import( $row, $bound, $record, $calls );
		}

		// An older import never overwrites a newer one's landing.
		if ( $this->superseded_by_newer( $row, $bound ) ) return $this->supersede_import( $row, $calls );

		$guard = $this->guard_hold( $bound, $course, $target );
		if ( null !== $guard ) return $this->hold_import( $row, $bound, $guard, null, $calls );

		// The export: preview and execute under the keys stored on the row,
		// then follow the operation. A running operation waits for the
		// next round; the row keeps the operation id.
		$client = $this->client();
		if ( null === $client ) return $this->reschedule_import( $row, $bound, 'pandrator_unavailable', 300, $calls );
		if ( empty( $row['operation_id'] ) ) {
			$project = $client->get_translation_project( (string) $bound['translation_project_id'], 'long' );
			++$calls;
			if ( is_wp_error( $project ) ) return $this->error_outcome( $row, $bound, $project, $calls );
			if ( class_exists( 'IARF_Pandrator_Settings', false ) ) {
				$account_map = (array) IARF_Pandrator_Settings::get()['account_map'];
			} else {
				$account_map = [];
			}
			IARF_Pandrator_Subtitle_Store::refresh_from_project( is_array( $project ) ? $project : [], [ $bound ], $account_map );
			$preview = $client->preview_operation( (string) $bound['translation_project_id'], [
				'selected_branch_ids' => [ (string) $bound['branch_id'] ],
				'expected_project_revision' => (int) ( $project['revision'] ?? 0 ),
				'action' => 'export',
				'export_kind' => 'subtitles',
			], (string) $row['preview_key'], 'long' );
			++$calls;
			if ( is_wp_error( $preview ) ) return $this->error_outcome( $row, $bound, $preview, $calls );
			$row['operation_id'] = (string) ( $preview['id'] ?? '' );
			$row['preview_digest'] = (string) ( $preview['preview_digest'] ?? '' );
			IARF_Pandrator_Subtitle_Store::import_update( (int) $row['id'], [
				'operation_id' => $row['operation_id'] !== '' ? $row['operation_id'] : null,
				'preview_digest' => $row['preview_digest'] !== '' ? $row['preview_digest'] : null,
			] );
			if ( '' === $row['operation_id'] ) return $this->fail_import( $row, $bound, 'operation_failed', [ 'stage' => 'preview' ], $calls );
			$executed = $client->execute_operation( $row['operation_id'], [
				'preview_digest' => $row['preview_digest'],
				'accepted_confirmations' => [],
			], (string) $row['execute_key'], 'long' );
			++$calls;
			if ( is_wp_error( $executed ) ) return $this->error_outcome( $row, $bound, $executed, $calls, true );
		}
		$advance = $this->advance_operation( $row, $bound, $client, $calls );
		if ( 'manifest' !== ( $advance['kind'] ?? '' ) ) return $advance;
		$row = $advance['row'];
		$calls = (int) $advance['calls'];

		$manifest = $client->get_operation_manifest( (string) $row['operation_id'], 'long' );
		++$calls;
		if ( is_wp_error( $manifest ) ) return $this->error_outcome( $row, $bound, $manifest, $calls );
		$checked = $this->check_manifest( $row, $bound, is_array( $manifest ) ? $manifest : [] );
		if ( is_wp_error( $checked ) ) {
			$data = (array) ( $checked->get_error_data() ?? [] );
			if ( 'source_translation_mismatch' === $checked->get_error_code() && $this->superseded_by_newer( $row, $bound ) ) {
				return $this->supersede_import( $row, $calls );
			}
			return $this->fail_import( $row, $bound, $checked->get_error_code(), $data['details'] ?? null, $calls );
		}
		$artifact = $checked;

		$content = $client->get_artifact_content( (string) $artifact['artifact_id'], 'long' );
		++$calls;
		if ( is_wp_error( $content ) ) return $this->error_outcome( $row, $bound, $content, $calls );
		$bytes = (string) ( $content['body'] ?? '' );
		if ( ! $this->bytes_match( $bytes, $artifact ) ) {
			// A bad hash is downloaded once more before it is refused.
			$again = $client->get_artifact_content( (string) $artifact['artifact_id'], 'long' );
			++$calls;
			if ( is_wp_error( $again ) ) return $this->error_outcome( $row, $bound, $again, $calls );
			$bytes = (string) ( $again['body'] ?? '' );
			if ( ! $this->bytes_match( $bytes, $artifact ) ) {
				return $this->fail_import( $row, $bound, 'artifact_hash_mismatch', [ 'artifact_id' => $artifact['artifact_id'], 'expected_sha256' => $artifact['sha256'], 'expected_size_bytes' => (int) $artifact['size_bytes'] ], $calls );
			}
		}
		$parser = $this->parser();
		if ( null === $parser ) return $this->fail_import( $row, $bound, 'subtitle_parser_unavailable', null, $calls );
		$parsed = $parser->parse_subtitle_contents( $bytes );
		if ( is_wp_error( $parsed ) ) {
			return $this->fail_import( $row, $bound, 'subtitle_file_invalid', [ 'parser_code' => $parsed->get_error_code() ], $calls );
		}

		// The guards again before anything is written: rounds may have
		// passed while the export ran. An unbind or rebind meanwhile
		// stops the write: never fall back to the stale binding.
		$bound = $this->bound_for( $row );
		if ( null === $bound ) return $this->fail_import( $row, null, 'branch_unbound', null, $calls );
		$course = $this->course_row( (int) $bound['course_id'] ) ?? $course;
		$target = $this->current_target( $bound );
		$guard = $this->guard_hold( $bound, $course, $target );
		if ( null !== $guard ) return $this->hold_import( $row, $bound, $guard, null, $calls );

		$actor = $this->actor_for( $bound, $course, $row );
		if ( empty( $row['library_version_id'] ) ) {
			$created = $this->create_library_version( [
				'course_id' => (int) $bound['course_id'],
				'entity_type' => (string) $bound['entity_type'],
				'entity_id' => (int) $bound['entity_id'],
				'language' => (string) $bound['language_code'],
				'timeline_group' => (string) $bound['timeline_group'],
				'bytes' => $bytes,
				'filename' => (string) ( $artifact['filename'] ?? '' ),
				'actor_user_id' => $actor,
				'expected_revision' => (int) $course['content_revision'],
			] );
			if ( is_wp_error( $created ) ) return $this->fail_import( $row, $bound, '' !== $created->get_error_code() ? $created->get_error_code() : 'library_version_failed', $created->get_error_data(), $calls );
			$row['library_version_id'] = (int) ( $created['library_version_id'] ?? 0 );
			$row['library_hash'] = strtolower( (string) ( $created['source_hash'] ?? '' ) );
			$row['artifact_id'] = (string) $artifact['artifact_id'];
			$row['artifact_sha256'] = (string) $artifact['sha256'];
			$row['source_translation_revision'] = isset( $artifact['source_translation_revision'] ) && null !== $artifact['source_translation_revision'] ? (int) $artifact['source_translation_revision'] : null;
			IARF_Pandrator_Subtitle_Store::import_update( (int) $row['id'], [
				'library_version_id' => $row['library_version_id'],
				'library_hash' => $row['library_hash'],
				'artifact_id' => $row['artifact_id'],
				'artifact_sha256' => $row['artifact_sha256'],
				'source_translation_revision' => $row['source_translation_revision'],
			] );
			if ( $row['library_version_id'] < 1 || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $row['library_hash'] ) ) {
				return $this->fail_import( $row, $bound, 'library_version_failed', null, $calls );
			}
		}

		// A newer import may have landed while this export ran: never
		// write over it.
		if ( $this->superseded_by_newer( $row, $bound ) ) return $this->supersede_import( $row, $calls );

		$last_import = $this->last_import( $bound );
		$guard_hash = '' !== (string) ( $last_import['library_hash'] ?? '' )
			? (string) $last_import['library_hash']
			: ( null !== $target ? (string) $target['hash'] : '' );
		$params = [
			'entity_type' => (string) $bound['entity_type'],
			'entity_id' => (int) $bound['entity_id'],
			'language' => (string) $bound['language_code'],
			'timeline_group' => (string) $bound['timeline_group'],
			'track_id' => null !== $target ? (int) $target['track_id'] : 0,
			'library_version_id' => (int) $row['library_version_id'],
			'expected_revision' => (int) $course['content_revision'],
			'expected_subtitle_hash' => $guard_hash,
			'actor_user_id' => $actor,
			'label' => (string) ( $artifact['filename'] ?? '' ),
		];
		$written = $this->write_track( (int) $bound['course_id'], $params );
		if ( is_wp_error( $written ) && 'course_revision_conflict' === $written->get_error_code() ) {
			// Read again once, re-check the guards, then write once more.
			$bound = $this->bound_for( $row );
			if ( null === $bound ) return $this->fail_import( $row, null, 'branch_unbound', null, $calls );
			$course = $this->course_row( (int) $bound['course_id'] ) ?? $course;
			$target = $this->current_target( $bound );
			$guard = $this->guard_hold( $bound, $course, $target );
			if ( null !== $guard ) return $this->hold_import( $row, $bound, $guard, null, $calls );
			$last_import = $this->last_import( $bound );
			$params['expected_revision'] = (int) $course['content_revision'];
			$params['track_id'] = null !== $target ? (int) $target['track_id'] : 0;
			$params['expected_subtitle_hash'] = '' !== (string) ( $last_import['library_hash'] ?? '' )
				? (string) $last_import['library_hash']
				: ( null !== $target ? (string) $target['hash'] : '' );
			$written = $this->write_track( (int) $bound['course_id'], $params );
			if ( is_wp_error( $written ) && 'course_revision_conflict' === $written->get_error_code() ) {
				return $this->hold_import( $row, $bound, 'course_revision_conflict', null, $calls );
			}
		}
		if ( is_wp_error( $written ) ) {
			$code = $written->get_error_code();
			if ( 'subtitle_source_hash_conflict' === $code || 'logical_media_track_exists' === $code ) {
				return $this->hold_import( $row, $bound, 'network_changed_since_import', $written->get_error_data(), $calls );
			}
			return $this->fail_import( $row, $bound, '' !== $code ? $code : 'course_write_failed', $written->get_error_data(), $calls );
		}

		$record = [
			'import_id' => (int) $row['id'],
			'artifact_id' => (string) $artifact['artifact_id'],
			'sha256' => (string) $artifact['sha256'],
			'size_bytes' => (int) $artifact['size_bytes'],
			'source_translation_artifact_id' => (string) $row['expected_head_artifact_id'],
			'source_translation_revision' => isset( $artifact['source_translation_revision'] ) && null !== $artifact['source_translation_revision'] ? (int) $artifact['source_translation_revision'] : null,
			'library_version_id' => (int) $row['library_version_id'],
			'library_hash' => (string) $row['library_hash'],
			'track_id' => (int) ( $written['media_track']['id'] ?? ( null !== $target ? $target['track_id'] : 0 ) ),
			'content_revision' => isset( $written['content_revision'] ) ? (int) $written['content_revision'] : null,
			'imported_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		];
		return $this->complete_import( $row, $bound, $record, $calls );
	}

	/** Follow the export operation to the manifest, or wait for the next round. */
	private function advance_operation( array $row, array $bound, $client, int $calls ): array {
		for ( $poll = 0; $poll < 2; $poll++ ) {
			$operation = $client->get_operation( (string) $row['operation_id'], 'long' );
			++$calls;
			if ( is_wp_error( $operation ) ) return $this->error_outcome( $row, $bound, $operation, $calls );
			$status = (string) ( $operation['status'] ?? '' );
			// Expired is meaningful only for a preview: Pandrator sets it
			// from expires_at alone, so a completed export polled long
			// after its preview is still collected from its manifest.
			if ( 'preview' === $status && ! empty( $operation['expired'] ) ) {
				return $this->rotate_keys_and_reschedule( $row, $bound, $calls );
			}
			if ( 'completed' === $status || 'partial' === $status ) {
				return [ 'kind' => 'manifest', 'row' => $row, 'calls' => $calls ];
			}
			if ( 'failed' === $status || 'canceled' === $status ) {
				$outcome = $this->fail_import( $row, $bound, 'operation_failed', [ 'operation_status' => $status, 'children' => $operation['children'] ?? [] ], $calls );
				$outcome['kind'] = 'failed';
				return $outcome;
			}
			if ( 'preview' === $status ) {
				$executed = $client->execute_operation( (string) $row['operation_id'], [
					'preview_digest' => (string) ( $row['preview_digest'] ?? '' ),
					'accepted_confirmations' => [],
				], (string) $row['execute_key'], 'long' );
				++$calls;
				if ( is_wp_error( $executed ) ) return $this->error_outcome( $row, $bound, $executed, $calls, true );
				continue;
			}
			// running, queued, pending, canceling or anything unfinished.
			$outcome = $this->reschedule_import( $row, $bound, 'operation_running', 60, $calls );
			$outcome['kind'] = 'waiting';
			return $outcome;
		}
		$outcome = $this->reschedule_import( $row, $bound, 'operation_running', 60, $calls );
		$outcome['kind'] = 'waiting';
		return $outcome;
	}

	/** Preview expired: fresh keys, a fresh preview next round. */
	private function rotate_keys_and_reschedule( array $row, array $bound, int $calls ): array {
		IARF_Pandrator_Subtitle_Store::import_update( (int) $row['id'], [
			'operation_id' => null,
			'preview_digest' => null,
			'preview_key' => IARF_Pandrator_Subtitle_Store::uuid(),
			'execute_key' => IARF_Pandrator_Subtitle_Store::uuid(),
		] );
		$outcome = $this->reschedule_import( $row, $bound, 'preview_expired', 0, $calls );
		$outcome['kind'] = 'waiting';
		return $outcome;
	}

	/** Map a Pandrator failure: offline and refused wait, an expired preview rotates, the rest fail. */
	private function error_outcome( array $row, array $bound, WP_Error $error, int $calls, bool $is_execute = false ): array {
		$data = (array) ( $error->get_error_data() ?? [] );
		$classification = (string) ( $data['classification'] ?? '' );
		$code = (string) ( $data['pandrator_code'] ?? '' );
		if ( $is_execute && 'conflict' === $classification && 'preview_expired' === $code ) {
			return $this->rotate_keys_and_reschedule( $row, $bound, $calls );
		}
		if ( 'offline' === $classification || 'refused' === $classification ) {
			$delay = isset( $data['retry_after'] ) && null !== $data['retry_after'] ? max( 0, (int) $data['retry_after'] ) : 300;
			$outcome = $this->reschedule_import( $row, $bound, '' !== $code ? $code : $classification, $delay, $calls );
			$outcome['kind'] = 'waiting';
			return $outcome;
		}
		$outcome = $this->fail_import( $row, $bound, '' !== $code ? $code : ( '' !== $classification ? 'pandrator_' . $classification : 'pandrator_error' ), $data['details'] ?? null, $calls );
		$outcome['kind'] = 'failed';
		return $outcome;
	}

	/** Check the manifest before anything is downloaded or written. */
	private function check_manifest( array $row, array $bound, array $manifest ) {
		if ( empty( $manifest['complete'] ) ) {
			return new WP_Error( 'manifest_incomplete', 'The export manifest is not complete.', [ 'details' => [ 'complete' => false ] ] );
		}
		$language_row = null;
		foreach ( (array) ( $manifest['languages'] ?? [] ) as $candidate ) {
			if ( is_array( $candidate ) && (string) ( $candidate['branch_id'] ?? '' ) === (string) $row['branch_id'] ) { $language_row = $candidate; break; }
		}
		if ( null === $language_row ) {
			return new WP_Error( 'manifest_branch_missing', 'The export manifest has no row for this branch.', [ 'details' => null ] );
		}
		if ( 'blocked' === (string) ( $language_row['state'] ?? '' ) ) {
			return new WP_Error( 'export_blocked', 'The export row is blocked.', [ 'details' => [ 'reason' => $language_row['reason'] ?? null ] ] );
		}
		if ( 'completed' !== (string) ( $language_row['state'] ?? '' ) ) {
			return new WP_Error( 'manifest_incomplete', 'The export row is not completed.', [ 'details' => [ 'state' => (string) ( $language_row['state'] ?? '' ), 'reason' => $language_row['reason'] ?? null ] ] );
		}
		if ( strtolower( (string) ( $language_row['language'] ?? '' ) ) !== strtolower( (string) ( $bound['pandrator_target_language'] ?? '' ) ) ) {
			return new WP_Error( 'language_mismatch', 'The exported language does not match the bound branch language.', [ 'details' => [ 'manifest_language' => (string) ( $language_row['language'] ?? '' ) ] ] );
		}
		$artifact = null;
		foreach ( (array) ( $language_row['artifacts'] ?? [] ) as $candidate ) {
			if ( ! is_array( $candidate ) ) continue;
			if ( in_array( strtolower( (string) ( $candidate['output_kind'] ?? '' ) ), [ 'srt', 'vtt', 'subtitles' ], true ) ) { $artifact = $candidate; break; }
		}
		if ( null === $artifact || '' === (string) ( $artifact['artifact_id'] ?? '' ) ) {
			return new WP_Error( 'manifest_artifact_missing', 'The export manifest has no subtitle artifact for this branch.', [ 'details' => null ] );
		}
		if ( (string) ( $artifact['source_translation_artifact_id'] ?? '' ) !== (string) $row['expected_head_artifact_id'] ) {
			return new WP_Error( 'source_translation_mismatch', 'The exported file was not made from the head the Network applied.', [ 'details' => [ 'source_translation_artifact_id' => $artifact['source_translation_artifact_id'] ?? null ] ] );
		}
		return [
			'artifact_id' => (string) $artifact['artifact_id'],
			'sha256' => strtolower( (string) ( $artifact['sha256'] ?? '' ) ),
			'size_bytes' => (int) ( $artifact['size_bytes'] ?? 0 ),
			'filename' => (string) ( $artifact['filename'] ?? '' ),
			'output_kind' => (string) ( $artifact['output_kind'] ?? '' ),
			'source_translation_artifact_id' => (string) $artifact['source_translation_artifact_id'],
			'source_translation_revision' => isset( $artifact['source_translation_revision'] ) && null !== $artifact['source_translation_revision'] ? (int) $artifact['source_translation_revision'] : null,
		];
	}

	private function bytes_match( string $bytes, array $artifact ): bool {
		return hash_equals( (string) $artifact['sha256'], hash( 'sha256', $bytes ) ) && strlen( $bytes ) === (int) $artifact['size_bytes'];
	}

	/** The guard code holding this import now, or null when it may proceed. */
	private function guard_hold( array $bound, array $course, ?array $target ): ?string {
		if ( $this->binding_out_of_date( $bound, $course ) ) return 'binding_out_of_date';
		$last_import = $this->last_import( $bound );
		$last_hash = strtolower( (string) ( $last_import['library_hash'] ?? '' ) );
		if ( '' !== $last_hash ) {
			if ( null === $target || ! hash_equals( $last_hash, strtolower( (string) $target['hash'] ) ) ) return 'network_changed_since_import';
		} elseif ( null !== $target ) {
			// No recorded import and no bind-time baseline hash, yet a
			// target track exists: it appeared or changed in the Network
			// after binding, and the first import must not overwrite it
			// unseen (TR-63a3 fix 4). A rebind records the baseline.
			return 'network_changed_since_import';
		}
		return null;
	}

	/** Whether the course English or the main recording changed since binding. */
	private function binding_out_of_date( array $bound, array $course ): bool {
		$source_hash = $this->current_source_hash( $bound, (string) ( $course['source_language'] ?? '' ) );
		if ( '' === $source_hash || ! hash_equals( strtolower( (string) ( $bound['binding_source_hash'] ?? '' ) ), $source_hash ) ) return true;
		$main = $this->current_main_source( $bound );
		$bound_source_id = (int) ( $bound['main_source_id'] ?? 0 );
		if ( $bound_source_id > 0 ) {
			if ( (int) ( $main['source_id'] ?? 0 ) !== $bound_source_id ) return true;
			if ( (int) ( $bound['main_library_version_id'] ?? 0 ) > 0 && (int) ( $main['library_version_id'] ?? 0 ) !== (int) $bound['main_library_version_id'] ) return true;
			return ! hash_equals( strtolower( (string) ( $bound['main_source_hash'] ?? '' ) ), strtolower( (string) ( $main['hash'] ?? '' ) ) );
		}
		return (int) ( $main['source_id'] ?? 0 ) > 0;
	}

	private function last_import( array $bound ): array {
		return IARF_Pandrator_Subtitle_Store::decode_map( $bound['last_import_json'] ?? null, [] );
	}

	private function actor_for( array $bound, array $course, array $row ): int {
		foreach ( [ (int) ( $bound['bound_by'] ?? 0 ), (int) ( $course['manager_user_id'] ?? 0 ), (int) ( $row['actor_user_id'] ?? 0 ) ] as $candidate ) {
			if ( $candidate > 0 ) return $candidate;
		}
		return 0;
	}

	private function bound_for( array $row ): ?array {
		$bound = IARF_Pandrator_Subtitle_Store::bound_language_row( (int) ( $row['binding_id'] ?? 0 ), (string) ( $row['language_code'] ?? '' ) );
		if ( null === $bound ) return null;
		if ( (string) ( $bound['branch_id'] ?? '' ) !== (string) ( $row['branch_id'] ?? '' ) ) return null;
		return $bound;
	}

	private function course_row( int $course_id ): ?array {
		if ( $course_id < 1 ) return null;
		$db = IARF_Pandrator_Subtitle_Store::db();
		if ( ! is_object( $db ) ) return null;
		$db->last_error = '';
		$row = $db->get_row( $db->prepare(
			"SELECT id,source_language,content_revision,published_revision_id,manager_user_id FROM {$db->prefix}iarf_lms_courses WHERE id=%d",
			$course_id
		), ARRAY_A );
		if ( ! is_array( $row ) || '' !== (string) ( $db->last_error ?? '' ) ) return null;
		$row['content_revision'] = (int) ( $row['content_revision'] ?? 0 );
		return $row;
	}

	/** Ready default-source rows for one identity, subtitle or main. */
	private function current_sources( array $bound, string $role, string $language ): array {
		$db = IARF_Pandrator_Subtitle_Store::db();
		if ( ! is_object( $db ) ) return [];
		$tracks = $db->prefix . 'iarf_lms_media_tracks';
		$sources = $db->prefix . 'iarf_lms_media_sources';
		$versions = $db->prefix . 'free_library_item_versions';
		$language_filter = '';
		$version_join = ' LEFT JOIN ';
		$version_filter = '';
		$args = [ $tracks, $sources, $versions, (int) $bound['course_id'], (string) $bound['entity_type'], (int) $bound['entity_id'], $role ];
		if ( 'subtitle' === $role ) {
			$language_filter = ' AND t.language_code=%s AND v.language_code=%s';
			$version_join = ' INNER JOIN ';
			$version_filter = ' AND v.version_role=%s AND v.timeline_group=%s AND v.readiness_status=\'ready\' AND v.source_type=\'local_file\'';
			$args[] = $language;
			$args[] = $language;
		}
		$args[] = (string) $bound['timeline_group'];
		if ( 'subtitle' === $role ) {
			$args[] = $role;
			$args[] = (string) $bound['timeline_group'];
		}
		$db->last_error = '';
		$rows = $db->get_results( $db->prepare(
			"SELECT t.id AS track_id, s.id AS source_id, s.library_version_id, v.source_hash AS version_hash, s.source_hash AS projected_hash FROM %i t INNER JOIN %i s ON s.track_id=t.id AND s.is_default=1{$version_join}%i v ON v.id=s.library_version_id WHERE t.course_id=%d AND t.entity_type=%s AND t.entity_id=%d AND t.role=%s{$language_filter} AND t.timeline_group=%s AND s.readiness_status='ready'{$version_filter} ORDER BY t.id DESC LIMIT 2",
			$args
		), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) ( $db->last_error ?? '' ) ) return [];
		$out = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) continue;
			$hash = strtolower( (string) ( $row['version_hash'] ?? '' ) );
			if ( '' === $hash ) $hash = strtolower( (string) ( $row['projected_hash'] ?? '' ) );
			$out[] = [
				'track_id' => (int) ( $row['track_id'] ?? 0 ),
				'source_id' => (int) ( $row['source_id'] ?? 0 ),
				'library_version_id' => (int) ( $row['library_version_id'] ?? 0 ),
				'hash' => $hash,
			];
		}
		return $out;
	}

	private function current_source_hash( array $bound, string $source_language ): string {
		if ( '' === $source_language ) return '';
		$rows = $this->current_sources( $bound, 'subtitle', $source_language );
		return $rows[0]['hash'] ?? '';
	}

	private function current_main_source( array $bound ): array {
		if ( ! class_exists( 'IARF_LMS_Pandrator_Binding_Service', false ) ) {
			$file = dirname( __DIR__ ) . '/lms/services/class-pandrator-binding-service.php';
			if ( is_file( $file ) ) require_once $file;
		}
		if ( ! class_exists( 'IARF_LMS_Pandrator_Binding_Service', false ) ) {
			return [ 'track_id' => 0, 'source_id' => 0, 'library_version_id' => 0, 'hash' => '' ];
		}
		return IARF_LMS_Pandrator_Binding_Service::main_source_for(
			(int) $bound['course_id'],
			(string) $bound['entity_type'],
			(int) $bound['entity_id'],
			(string) $bound['timeline_group']
		);
	}

	private function current_target( array $bound ): ?array {
		$rows = $this->current_sources( $bound, 'subtitle', (string) ( $bound['language_code'] ?? '' ) );
		foreach ( $rows as $row ) {
			if ( '' !== (string) $row['hash'] ) return $row;
		}
		return $rows[0] ?? null;
	}

	private function record_from_row( array $row, array $bound, array $target, array $course ): array {
		return [
			'import_id' => (int) $row['id'],
			'artifact_id' => (string) ( $row['artifact_id'] ?? '' ),
			'sha256' => (string) ( $row['artifact_sha256'] ?? '' ),
			'size_bytes' => 0,
			'source_translation_artifact_id' => (string) ( $row['expected_head_artifact_id'] ?? '' ),
			'source_translation_revision' => isset( $row['source_translation_revision'] ) && null !== $row['source_translation_revision'] ? (int) $row['source_translation_revision'] : null,
			'library_version_id' => (int) ( $row['library_version_id'] ?? 0 ),
			'library_hash' => (string) ( $row['library_hash'] ?? '' ),
			'track_id' => (int) $target['track_id'],
			'content_revision' => (int) $course['content_revision'],
			'imported_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		];
	}

	private function complete_import( array $row, array $bound, array $record, int $calls ): array {
		if ( ! IARF_Pandrator_Subtitle_Store::update_last_import( (int) $bound['binding_id'], (string) $bound['language_code'], $record ) ) {
			// The file landed but its record did not: fail loudly rather
			// than report done. A fetch requeues the row and the
			// already-landed check completes the record then.
			return $this->fail_import( $row, $bound, 'last_import_record_failed', [ 'library_version_id' => (int) ( $record['library_version_id'] ?? 0 ) ], $calls );
		}
		$now = IARF_Pandrator_Subtitle_Store::now();
		IARF_Pandrator_Subtitle_Store::import_finish( (int) $row['id'], 'done', [
			'artifact_id' => (string) ( $record['artifact_id'] ?? '' ) !== '' ? (string) $record['artifact_id'] : null,
			'artifact_sha256' => (string) ( $record['sha256'] ?? '' ),
			'source_translation_revision' => $record['source_translation_revision'] ?? null,
			'library_version_id' => (int) ( $record['library_version_id'] ?? 0 ) ?: null,
			'library_hash' => (string) ( $record['library_hash'] ?? '' ),
			'track_id' => (int) ( $record['track_id'] ?? 0 ) ?: null,
			'content_revision' => isset( $record['content_revision'] ) && null !== $record['content_revision'] ? (int) $record['content_revision'] : null,
			'result_json' => wp_json_encode( $record ),
			'imported_at' => $now,
			'error_code' => '',
			'error_json' => null,
			'next_attempt_at' => null,
		] );
		return [ 'status' => 'done', 'error_code' => '', 'calls' => $calls, 'import' => IARF_Pandrator_Subtitle_Store::import_entry( (int) $row['id'] ) ];
	}

	/** Whether a newer import has landed or been queued for this binding and language. */
	private function superseded_by_newer( array $row, array $bound ): bool {
		$last_import = $this->last_import( $bound );
		if ( ! empty( $last_import['import_id'] ) && (int) $last_import['import_id'] > (int) $row['id'] ) return true;
		return IARF_Pandrator_Subtitle_Store::import_newer_exists( (int) $row['binding_id'], (string) $row['language_code'], (int) $row['id'] );
	}

	/** Finish an import a newer one has overtaken: no notice, nothing written by it. */
	private function supersede_import( array $row, int $calls ): array {
		IARF_Pandrator_Subtitle_Store::import_finish( (int) $row['id'], 'superseded', [
			'error_code' => '',
			'next_attempt_at' => null,
		] );
		return [ 'status' => 'superseded', 'error_code' => '', 'calls' => $calls, 'import' => IARF_Pandrator_Subtitle_Store::import_entry( (int) $row['id'] ) ];
	}

	private function hold_import( array $row, ?array $bound, string $code, $details, int $calls ): array {
		IARF_Pandrator_Subtitle_Store::import_finish( (int) $row['id'], 'held', [
			'error_code' => $code,
			'last_error_code' => $code,
			'error_json' => null !== $details ? wp_json_encode( $details ) : null,
			'next_attempt_at' => null,
		] );
		$this->notify_import_problem( $row, $bound, $code );
		return [ 'status' => 'held', 'error_code' => $code, 'calls' => $calls, 'import' => IARF_Pandrator_Subtitle_Store::import_entry( (int) $row['id'] ) ];
	}

	private function fail_import( array $row, ?array $bound, string $code, $details, int $calls ): array {
		IARF_Pandrator_Subtitle_Store::import_finish( (int) $row['id'], 'failed', [
			'error_code' => $code,
			'last_error_code' => $code,
			'error_json' => null !== $details ? wp_json_encode( $details ) : null,
			'next_attempt_at' => null,
		] );
		$this->notify_import_problem( $row, $bound, $code );
		return [ 'status' => 'failed', 'error_code' => $code, 'calls' => $calls, 'import' => IARF_Pandrator_Subtitle_Store::import_entry( (int) $row['id'] ) ];
	}

	private function reschedule_import( array $row, ?array $bound, string $code, int $delay, int $calls ): array {
		$next = gmdate( 'Y-m-d H:i:s', time() + max( 0, $delay ) );
		IARF_Pandrator_Subtitle_Store::import_reschedule( (int) $row['id'], $next, $code );
		return [ 'status' => 'waiting', 'error_code' => $code, 'calls' => $calls, 'import' => IARF_Pandrator_Subtitle_Store::import_entry( (int) $row['id'] ) ];
	}

	/** Tell the staff in the connection settings, at once, through TR-63a2's notices. */
	private function notify_import_problem( array $row, ?array $bound, string $code ): void {
		if ( ! class_exists( 'IARF_Pandrator_Subtitle_Notices', false ) ) {
			$file = dirname( __DIR__ ) . '/notifications/class-pandrator-subtitle-notices.php';
			if ( is_file( $file ) ) require_once $file;
		}
		if ( ! class_exists( 'IARF_Pandrator_Subtitle_Notices', false ) ) return;
		$item = IARF_Pandrator_Subtitle_Store::item_by_id( (int) ( $row['item_id'] ?? 0 ) ) ?? [];
		if ( [] === $item && null !== $bound ) {
			$item = IARF_Pandrator_Subtitle_Store::ensure_item( $bound ) ?? [];
		}
		if ( [] === $item ) {
			$item = [
				'source_track_id' => (int) ( $bound['source_track_id'] ?? 0 ),
				'language_code' => (string) ( $row['language_code'] ?? '' ),
				'source_title' => (string) ( $bound['course_title'] ?? '' ),
			];
		}
		IARF_Pandrator_Subtitle_Notices::import_held( $row, is_array( $item ) ? $item : [], $code );
	}

	/** Write the target track through the variant writer seam. */
	private function write_track( int $course_id, array $params ) {
		if ( null !== $this->track_writer ) return call_user_func( $this->track_writer, $course_id, $params );
		if ( ! class_exists( 'IARF_LMS_Localization_Service', false ) ) {
			$file = dirname( __DIR__ ) . '/lms/services/class-localization-service.php';
			if ( is_file( $file ) ) require_once $file;
		}
		if ( ! class_exists( 'IARF_LMS_Localization_Service', false ) ) {
			return new WP_Error( 'subtitle_writer_unavailable', 'The media variant writer is unavailable.', [ 'status' => 503 ] );
		}
		return ( new IARF_LMS_Localization_Service() )->replace_subtitle_from_library_version( $course_id, $params );
	}

	/**
	 * Stage the exported bytes as a canonical Library version, through the
	 * Library's own local upload endpoint as the course upload flow does,
	 * without committing it to any track: the writer call above lands it.
	 */
	private function create_library_version( array $ctx ) {
		if ( null !== $this->library_creator ) return call_user_func( $this->library_creator, $ctx );
		if ( ! class_exists( 'WP_REST_Request', false ) || ! function_exists( 'rest_do_request' ) ) {
			return new WP_Error( 'library_version_failed', 'The Library upload endpoint is unavailable.', [ 'status' => 503 ] );
		}
		$tmp = function_exists( 'wp_tempnam' ) ? wp_tempnam( 'pandrator-subtitle-import' ) : tempnam( sys_get_temp_dir(), 'pandrator-subtitle-import' );
		if ( ! $tmp || false === file_put_contents( $tmp, (string) $ctx['bytes'] ) ) {
			if ( $tmp ) @unlink( $tmp );
			return new WP_Error( 'library_version_failed', 'The exported subtitle could not be staged.', [ 'status' => 500 ] );
		}
		$filename = function_exists( 'sanitize_file_name' ) ? sanitize_file_name( (string) ( $ctx['filename'] ?? '' ) ) : (string) ( $ctx['filename'] ?? '' );
		if ( '' === $filename ) $filename = 'subtitles-' . (string) $ctx['language'] . '.srt';
		$extension = strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) );
		$type = 'vtt' === $extension ? 'text/vtt' : ( 'srt' === $extension ? 'application/x-subrip' : 'text/plain' );
		$actor = (int) ( $ctx['actor_user_id'] ?? 0 );
		$previous = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$switched = $actor > 0 && $actor !== $previous && function_exists( 'wp_set_current_user' );
		if ( $switched ) wp_set_current_user( $actor );
		try {
			$request = new WP_REST_Request( 'POST', '/free-library/v1/uploads/file' );
			$request->set_body_params( [
				'lms_course_id' => (int) $ctx['course_id'],
				'lms_entity_type' => (string) $ctx['entity_type'],
				'lms_entity_id' => (int) $ctx['entity_id'],
				'version_role' => 'subtitle',
				'language_code' => (string) $ctx['language'],
				'timeline_group' => (string) $ctx['timeline_group'],
				'expected_revision' => (int) $ctx['expected_revision'],
				'visibility' => 'private',
				'storage_provider' => 'local',
			] );
			$request->set_file_params( [ 'file' => [
				'name' => $filename,
				'tmp_name' => $tmp,
				'type' => $type,
				'size' => strlen( (string) $ctx['bytes'] ),
				'error' => UPLOAD_ERR_OK,
			] ] );
			$response = rest_do_request( $request );
			if ( $response->is_error() ) return $response->as_error();
			$data = (array) $response->get_data();
			$version = is_array( $data['library_version'] ?? null ) ? $data['library_version'] : [];
			$version_id = (int) ( $data['library_version_id'] ?? 0 );
			if ( $version_id < 1
				|| (string) ( $version['version_role'] ?? '' ) !== 'subtitle'
				|| (string) ( $version['language_code'] ?? '' ) !== (string) $ctx['language']
				|| (string) ( $version['timeline_group'] ?? '' ) !== (string) $ctx['timeline_group'] ) {
				return new WP_Error( 'library_version_failed', 'The Library did not return the expected subtitle version.', [ 'status' => 502 ] );
			}
			return [ 'library_version_id' => $version_id, 'source_hash' => strtolower( trim( (string) ( $version['source_hash'] ?? '' ) ) ) ];
		} finally {
			@unlink( $tmp );
			if ( $switched ) wp_set_current_user( $previous );
		}
	}
}
