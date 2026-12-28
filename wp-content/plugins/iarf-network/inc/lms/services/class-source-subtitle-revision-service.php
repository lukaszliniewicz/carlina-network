<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-course-lifecycle-transaction.php';

/**
 * The only Network write boundary for an invite-granted source subtitle.
 *
 * It deliberately accepts neither provider identities nor a generic media
 * payload. The source track is looked up from the course and fenced before
 * the same-process Library primitive is invoked. The Library owns the
 * canonical file and version lineage; Network owns the course reference,
 * grant authorization, target invalidation, and durable reconciliation.
 */
final class IARF_LMS_Source_Subtitle_Revision_Service {

    /** Age after which an unsettled correction may be settled on a read. */
    const INTERRUPTED_AFTER_SECONDS = 900;
    private const MIN_LIBRARY_VERSION = '1.7.17';
    private const MAX_BYTES = 2 * 1024 * 1024;

    /** @return true|WP_Error */
	public static function availability() {
		global $wpdb;
		if ( ! self::library_revision_contract_ready() ) {
			return new WP_Error( 'source_subtitles_not_available', 'The installed Library subtitle revision service is unavailable.', array( 'status' => 503 ) );
		}
		if ( ! defined( 'FREE_LIBRARY_VERSION' ) || version_compare( (string) FREE_LIBRARY_VERSION, self::MIN_LIBRARY_VERSION, '<' ) ) {
			return new WP_Error( 'source_subtitles_library_upgrade_required', 'Carlina Library 1.7.17 or newer is required for source subtitle invitations.', array( 'status' => 503 ) );
		}
		if ( version_compare( (string) get_option( 'free_library_version', '0.0.0' ), self::MIN_LIBRARY_VERSION, '<' ) ) {
			return new WP_Error( 'source_subtitles_library_schema_pending', 'The Library subtitle revision migration has not completed.', array( 'status' => 503 ) );
		}
		$library_audit = $wpdb->prefix . 'free_library_lms_subtitle_revisions';
		$network_audit = $wpdb->prefix . 'iarf_lms_source_subtitle_revisions';
		foreach ( array( $library_audit, $network_audit ) as $table ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				return new WP_Error( 'source_subtitles_schema_pending', 'The subtitle revision schema is not available yet.', array( 'status' => 503 ) );
			}
		}
		return true;
	}

	/**
	 * Inspect the optional plugin's public ABI rather than trusting analysis stubs.
	 *
	 * @return bool Whether the installed same-process revision contract is exactly v2.
	 */
	private static function library_revision_contract_ready(): bool {
		try {
			if ( ! class_exists( 'Free_Library_Media_Service' ) ) {
				return false;
			}
			$class = new ReflectionClass( 'Free_Library_Media_Service' );
			if ( ! $class->hasMethod( 'replace_lms_source_subtitle_revision' ) || ! $class->hasMethod( 'lms_source_subtitle_revision_contract_version' ) ) {
				return false;
			}
			$replace = $class->getMethod( 'replace_lms_source_subtitle_revision' );
			$version = $class->getMethod( 'lms_source_subtitle_revision_contract_version' );
			return $replace->isPublic() && ! $replace->isStatic() && 1 === $replace->getNumberOfParameters() && 1 === $replace->getNumberOfRequiredParameters()
				&& $version->isPublic() && $version->isStatic() && 0 === $version->getNumberOfParameters() && 2 === $version->invoke( null );
		} catch ( Throwable $error ) {
			return false;
		}
	}

    /**
     * Safe course projection for the source-subtitle panel. These are revision
     * fences, not provider/storage identities, and are restricted to the
     * manager or the current actor's source_subtitles grant languages.
     */
    public function projection_for_actor( $course_id, $actor_user_id, $is_manager ) {
        $availability = self::availability();
        if ( is_wp_error( $availability ) ) {
            return [
                'available' => false,
                'target_languages' => [],
                'tracks' => [],
            ];
        }
        $course_id = absint( $course_id );
        $actor_user_id = absint( $actor_user_id );
        if ( ! $course_id || ! $actor_user_id ) return [ 'available' => true, 'target_languages' => [], 'tracks' => [] ];
        $this->settle_interrupted_replacements( $course_id );

        $languages = $this->source_subtitle_target_languages( $course_id, $actor_user_id, (bool) $is_manager );
        if ( ! $languages ) return [ 'available' => true, 'target_languages' => [], 'tracks' => [] ];
        return [
            'available' => true,
            'target_languages' => $languages,
            'tracks' => $this->safe_source_rows( $course_id ),
        ];
    }

    /**
     * Settle, without the original key, the source corrections of one course
     * that were interrupted before their outcome was recorded. The Library
     * receipt decides: a receipt finalizes the correction, and no receipt
     * restores the predecessor fence through the recovery path, which proves
     * the absence under its own lock. Journal rows younger than
     * INTERRUPTED_AFTER_SECONDS may belong to a request still inside its
     * Library call, so they are left alone.
     *
     * @param int $course_id Course identifier.
     * @return true|WP_Error
     */
    public function settle_interrupted_replacements( $course_id ) {
        global $wpdb;
        $course_id = absint( $course_id );
        if ( ! $course_id ) {
            return true;
        }
        $idle = ( new IARF_LMS_Course_Lifecycle_Transaction( $wpdb ) )->require_idle();
        if ( is_wp_error( $idle ) ) {
            return $idle;
        }
        $cutoff           = gmdate( 'Y-m-d H:i:s', time() - self::INTERRUPTED_AFTER_SECONDS );
        $wpdb->last_error = '';
        $rows             = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_lms_source_subtitle_revisions WHERE course_id = %d AND state = 'prepared' AND prepared_at <= %s ORDER BY id ASC",
                $course_id,
                $cutoff
            ),
            ARRAY_A
        );
        if ( ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'source_subtitle_settlement_failed', 'Interrupted source subtitle corrections could not be checked.', array( 'status' => 503 ) );
        }
        foreach ( (array) $rows as $prepared ) {
            $receipt = $this->library_receipt_for_revision_key( $prepared );
            if ( is_wp_error( $receipt ) ) {
                return $receipt;
            }
            $settled = is_array( $receipt )
                ? $this->finalize( $prepared, $receipt, (int) $prepared['actor_user_id'] )
                : $this->recover_pre_library_abort( $prepared, 'library_receipt_absent', 'cancelled' );
            if ( is_wp_error( $settled ) ) {
                return $settled;
            }
        }
        return true;
    }

    /** @return array|WP_Error */
    public function replace( $course_id, array $input, array $file, $actor_user_id ) {
        $availability = self::availability();
        if ( is_wp_error( $availability ) ) return $availability;
        $course_id = absint( $course_id );
        $actor_user_id = absint( $actor_user_id );
        if ( ! $course_id || ! $actor_user_id ) return new WP_Error( 'login_required', 'Sign in before replacing a source subtitle.', [ 'status' => 401 ] );

		// Request key derivation may lazily persist the host salt. Refuse a
		// borrowed connection before normalization can perform that host write.
		global $wpdb;
		$idle = ( new IARF_LMS_Course_Lifecycle_Transaction( $wpdb ) )->require_idle();
		if ( is_wp_error( $idle ) ) {
			return $idle;
		}

        $normalized = $this->normalize_request( $course_id, $input, $file, $actor_user_id );
        if ( is_wp_error( $normalized ) ) return $normalized;
        $authorization = $this->authorization_for_actor( $course_id, $normalized['target_language'], $actor_user_id );
        if ( is_wp_error( $authorization ) ) return $authorization;

        $prepared = $this->prepare( $course_id, $normalized, $authorization, $actor_user_id );
        if ( is_wp_error( $prepared ) ) return $prepared;
        if ( 'committed' === $prepared['state'] ) return $this->receipt( $prepared );
        if ( 'failed' === $prepared['state'] ) {
            return new WP_Error( 'source_subtitle_previously_rejected', 'This exact subtitle replacement was definitively rejected. Choose a corrected file before retrying.', [ 'status' => 409 ] );
        }
        if ( 'cancelled' === $prepared['state'] ) {
            return new WP_Error( 'source_subtitle_previously_cancelled', 'This replacement was cancelled before it reached the Library. Send the file again to replace the subtitles.', [ 'status' => 409 ] );
        }
        if ( 'prepared' !== $prepared['state'] ) {
            return new WP_Error( 'source_subtitle_reconciliation_pending', 'The source subtitle replacement is awaiting reconciliation. Retry the exact same file and Idempotency-Key.', [ 'status' => 503 ] );
        }

        // A revocation between the prepare transaction and the Library call is
        // rechecked here. No Library write has happened yet, so this path must
        // restore the exact source fence instead of stranding it in processing.
        $authorization = $this->authorization_for_actor( $course_id, $normalized['target_language'], $actor_user_id );
        if ( is_wp_error( $authorization ) ) {
            $cancelled = $this->recover_pre_library_abort( $prepared, 'authorization_' . $authorization->get_error_code(), 'cancelled' );
            return is_wp_error( $cancelled ) ? $cancelled : $authorization;
        }
        if ( ! empty( $prepared['grant_id'] ) && (int) $prepared['grant_id'] !== (int) ( $authorization['grant_id'] ?? 0 ) ) {
            $cancelled = $this->recover_pre_library_abort( $prepared, 'grant_changed', 'cancelled' );
            if ( is_wp_error( $cancelled ) ) return $cancelled;
            return new WP_Error( 'source_subtitle_grant_changed', 'The source-subtitle grant changed before the replacement could continue.', [ 'status' => 409 ] );
        }

        // A previous request may have committed in the Library after its
        // response was lost, or after Network failed before finalization. The
        // Library receipt is the authoritative cross-plugin commit witness.
        // Always reconcile it before making another write attempt.
        $reconciled_receipt = $this->library_receipt_for_revision_key( $prepared );
        if ( is_wp_error( $reconciled_receipt ) ) {
            $this->record_library_failure( (int) $prepared['id'], $reconciled_receipt->get_error_code() );
            return $this->pending_reconciliation_error();
        }
        if ( is_array( $reconciled_receipt ) ) {
            $finalized = $this->finalize( $prepared, $reconciled_receipt, $actor_user_id );
            if ( is_wp_error( $finalized ) ) return $finalized;
            return $this->receipt( $finalized );
        }

		$library        = new Free_Library_Media_Service( false );
		$library_result = $library->replace_lms_source_subtitle_revision(
			array(
				'prepared_revision_id'     => (int) $prepared['id'],
				'item_id'                  => (int) $prepared['library_item_id'],
				'expected_version_id'      => (int) $prepared['predecessor_version_id'],
				'expected_source_hash'     => (string) $prepared['expected_source_hash'],
				'canonical_language_code'  => (string) $prepared['source_language_code'],
				'canonical_timeline_group' => (string) $prepared['timeline_group'],
				'actor_user_id'            => $actor_user_id,
				'actor_context'            => $this->actor_context( $prepared ),
				'revision_key'             => (string) $prepared['library_revision_key'],
				'file'                     => array(
					'name'     => (string) $normalized['file']['name'],
					'tmp_name' => (string) $normalized['file']['tmp_name'],
					'type'     => (string) $normalized['file']['type'],
				),
			)
		);
        if ( is_wp_error( $library_result ) ) {
            // Never infer that an error means the Library rolled back. A
            // receipt lookup covers a post-commit response failure and keeps
            // the Network source fenced if the outcome remains ambiguous.
            $reconciled_receipt = $this->library_receipt_for_revision_key( $prepared );
            if ( is_array( $reconciled_receipt ) ) {
                $finalized = $this->finalize( $prepared, $reconciled_receipt, $actor_user_id );
                if ( is_wp_error( $finalized ) ) return $finalized;
                return $this->receipt( $finalized );
            }
            if ( is_wp_error( $reconciled_receipt ) ) {
                $this->record_library_failure( (int) $prepared['id'], $reconciled_receipt->get_error_code() );
                return $this->pending_reconciliation_error();
            }
            if ( $this->is_definitive_library_error( $library_result ) ) {
                $recovered = $this->recover_definitive_library_failure( $prepared, $library_result->get_error_code() );
                if ( is_wp_error( $recovered ) ) return $recovered;
                return $this->map_library_error( $library_result );
            }
            $this->record_library_failure( (int) $prepared['id'], $library_result->get_error_code() );
            return $this->pending_reconciliation_error();
        }

        $finalized = $this->finalize( $prepared, (array) $library_result, $actor_user_id );
        if ( is_wp_error( $finalized ) ) return $finalized;
        return $this->receipt( $finalized );
    }

	private function normalize_request( $course_id, array $input, array $file, $actor_user_id ) {
		$target_language   = IARF_LMS_Localization_Service::normalize_language( $input['target_language'] ?? '' );
		$track_id          = absint( $input['track_id'] ?? 0 );
		$source_id         = absint( $input['source_id'] ?? 0 );
		$expected_revision = absint( $input['expected_revision'] ?? 0 );
		$expected_version  = absint( $input['expected_library_version_id'] ?? 0 );
		$expected_hash     = strtolower( trim( (string) ( $input['expected_source_hash'] ?? '' ) ) );
		$idempotency_key   = trim( (string) ( $input['idempotency_key'] ?? '' ) );
		if ( ! $target_language || 'und' === $target_language || ! $track_id || ! $source_id || ! $expected_revision || ! $expected_version || ! preg_match( '/^[a-f0-9]{64}$/', $expected_hash ) ) {
			return new WP_Error( 'source_subtitle_revision_context_required', 'An exact target language, track, source, content revision, Library version, and source hash are required.', array( 'status' => 422 ) );
		}
		if ( ! preg_match( '/^[A-Za-z0-9_.:-]{16,128}$/', $idempotency_key ) ) {
			return new WP_Error( 'invalid_idempotency_key', 'A stable Idempotency-Key header is required for source subtitle replacement.', array( 'status' => 400 ) );
		}
		$file = $this->validate_upload( $file );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$file_hash        = $file['sha256'];
		$request_hash     = hash(
			'sha256',
			wp_json_encode(
				array(
					'course_id'                   => $course_id,
					'target_language'             => $target_language,
					'track_id'                    => $track_id,
					'source_id'                   => $source_id,
					'expected_revision'           => $expected_revision,
					'expected_library_version_id' => $expected_version,
					'expected_source_hash'        => $expected_hash,
					'file_hash'                   => $file_hash,
				),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			)
		);
		$idempotency_hash = hash( 'sha256', $idempotency_key );
		return array(
			'target_language'             => $target_language,
			'track_id'                    => $track_id,
			'source_id'                   => $source_id,
			'expected_revision'           => $expected_revision,
			'expected_library_version_id' => $expected_version,
			'expected_source_hash'        => $expected_hash,
			'idempotency_hash'            => $idempotency_hash,
			'request_hash'                => $request_hash,
			'library_revision_key'        => $this->library_revision_key( $actor_user_id, $idempotency_hash, $request_hash ),
			'file'                        => $file,
		);
	}

	private function validate_upload( array $file ) {
		$error     = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;
		$name      = sanitize_file_name( (string) ( $file['name'] ?? '' ) );
		$tmp_name  = (string) ( $file['tmp_name'] ?? '' );
		$type      = strtolower( trim( (string) ( $file['type'] ?? '' ) ) );
		$size      = isset( $file['size'] ) ? (int) $file['size'] : 0;
		$extension = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		$allowed   = array(
			'vtt' => array( 'text/vtt', 'text/plain' ),
			'srt' => array( 'application/x-subrip', 'text/plain', 'text/srt' ),
		);
		if ( UPLOAD_ERR_OK !== $error || ! isset( $allowed[ $extension ] ) || ! in_array( $type, $allowed[ $extension ], true ) || ! $tmp_name || ! is_readable( $tmp_name ) ) {
			return new WP_Error( 'source_subtitle_upload_invalid', 'Upload exactly one readable VTT or SRT file with a matching MIME type.', array( 'status' => 415 ) );
		}
		clearstatcache( true, $tmp_name );
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A raced upload must return a finite error without exposing its private temporary path.
		$actual_size = @filesize( $tmp_name );
		if ( $size < 1 || $size > self::MAX_BYTES || ! is_int( $actual_size ) || $actual_size !== $size ) {
			return new WP_Error( 'source_subtitle_upload_size_invalid', 'The subtitle upload exceeds the permitted size or changed during upload.', array( 'status' => 413 ) );
		}
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- MIME admission must not disclose a raced private upload path.
		$detected = function_exists( 'mime_content_type' ) ? strtolower( trim( (string) @mime_content_type( $tmp_name ) ) ) : '';
		if ( $detected && ! in_array( $detected, array( 'text/vtt', 'text/plain', 'application/x-subrip', 'text/srt' ), true ) ) {
			return new WP_Error( 'source_subtitle_upload_mime_spoofed', 'The subtitle content does not match a timed-text MIME type.', array( 'status' => 415 ) );
		}
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- Complete upload validation is capped before buffering and suppresses private path warnings.
		$contents = @file_get_contents( $tmp_name, false, null, 0, self::MAX_BYTES + 1 );
		if ( false === $contents || false !== strpos( $contents, "\0" ) || ! preg_match( '//u', $contents ) || ! $this->contains_timed_cue( $contents ) ) {
			return new WP_Error( 'source_subtitle_upload_malformed', 'The upload must contain valid UTF-8 timed-text cues.', array( 'status' => 422 ) );
		}
		clearstatcache( true, $tmp_name );
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Require exact final native size without exposing a private path on disappearance.
		$final_size = @filesize( $tmp_name );
		if ( strlen( $contents ) !== $size || $final_size !== $actual_size ) {
			return new WP_Error( 'source_subtitle_upload_size_invalid', 'The subtitle upload exceeds the permitted size or changed during upload.', array( 'status' => 413 ) );
		}
		return array(
			'name'     => $name,
			'tmp_name' => $tmp_name,
			'type'     => $type,
			'size'     => $size,
			'sha256'   => hash( 'sha256', $contents ),
		);
	}

    private function contains_timed_cue( $contents ) {
        $normal = str_replace( "\r\n", "\n", str_replace( "\r", "\n", (string) $contents ) );
        return (bool) preg_match( '/(?:^|\n)\s*(?:\d+\s*\n)?(?:\d{1,2}:)?\d{2}:\d{2}[\.,]\d{3}\s*-->\s*(?:\d{1,2}:)?\d{2}:\d{2}[\.,]\d{3}/', $normal );
    }

    public function authorization_for_actor( $course_id, $target_language, $actor_user_id ) {
        $target_language = IARF_LMS_Localization_Service::normalize_language( $target_language );
        $source_language = IARF_LMS_Localization_Service::normalize_language( $this->course_source_language( $course_id ) );
        $is_manager = IARF_LMS_Access_Policy::can_manage_course_id( $course_id, $actor_user_id );
        // Managers may correct source-language subtitles even when no target
        // language has been configured. Nonmanagers still require an exact
        // enabled target-language source_subtitles grant below.
        if ( $is_manager && $source_language && $target_language === $source_language ) {
            return [ 'manager' => true, 'grant_id' => 0, 'invite_id' => 0 ];
        }
        if ( ! $this->is_target_language( $course_id, $target_language ) ) {
            return new WP_Error( 'source_subtitle_target_language_required', 'Choose an enabled target language for this course.', [ 'status' => 409 ] );
        }
        if ( $is_manager ) {
            return [ 'manager' => true, 'grant_id' => 0, 'invite_id' => 0 ];
        }
        $invites = new IARF_LMS_Translation_Invitation_Service();
        $grant = $invites->active_grant_for_capability(
            $course_id,
            $target_language,
            $actor_user_id,
            IARF_LMS_Translation_Invitation_Service::CAPABILITY_SOURCE_SUBTITLES
        );
        if ( ! $grant ) return new WP_Error( 'source_subtitle_grant_required', 'An active source-subtitle translator grant for this target language is required.', [ 'status' => 403 ] );
        return [ 'manager' => false ] + $grant;
    }

	/**
	 * Prove the exact prepared source operation for Library's detached/owned phases.
	 *
	 * Current locking reads do not start or complete a transaction. During the
	 * Library unit, locks retain the prepared fence and the saved grant. Upload
	 * metadata and item/primary flags never supply course mutation authority.
	 *
	 * @param mixed $prepared_revision_id Exact Network journal row.
	 * @param mixed $revision_key Cross-plugin idempotency identity.
	 * @param mixed $actor_user_id Explicit WordPress principal.
	 * @return array<string,mixed> Finite authority without provider/storage identities.
	 */
	public function authorize_prepared_revision( $prepared_revision_id, $revision_key, $actor_user_id ) {
		require_once __DIR__ . '/class-iarf-lms-source-subtitle-revision-authority.php';
		return IARF_LMS_Source_Subtitle_Revision_Authority::authorize( $prepared_revision_id, $revision_key, $actor_user_id );
	}

	/**
	 * Prepare an exact source fence within a fresh owned transaction.
	 *
	 * @param int   $course_id Exact course identity.
	 * @param array $request Normalized replacement request.
	 * @param array $authorization Current explicit-actor authorization.
	 * @param int   $actor_user_id Explicit actor identity.
	 * @return array|WP_Error Prepared journal row or finite failure.
	 */
	private function prepare( $course_id, array $request, array $authorization, $actor_user_id ) {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Exact owned locks and writes must bypass object caching.
		global $wpdb;
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );
		$started     = $transaction->start( 'prepare_source_subtitle' );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		try {
			$audit_table = $wpdb->prefix . 'iarf_lms_source_subtitle_revisions';
			$existing    = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}iarf_lms_source_subtitle_revisions WHERE actor_user_id = %d AND idempotency_key_hash = %s FOR UPDATE",
					$actor_user_id,
					$request['idempotency_hash']
				),
				ARRAY_A
			);
			if ( $existing ) {
				if ( ! hash_equals( (string) $existing['request_hash'], (string) $request['request_hash'] ) ) {
					return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_idempotency_conflict', 'That Idempotency-Key was already used with a different source subtitle replacement.', array( 'status' => 409 ) ), 'prepare' );
				}
				if ( ! $transaction->commit() ) {
					return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_prepare_commit_failed', 'The source subtitle replacement could not be prepared.', array( 'status' => 500 ) ), 'prepare' );
				}
				return $existing;
			}
			$course = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id,source_language,content_revision FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d FOR UPDATE",
					$course_id
				),
				ARRAY_A
			);
			if ( ! $course ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_course_not_found', 'Course not found.', array( 'status' => 404 ) ), 'prepare' );
			}
			if ( (int) $course['content_revision'] !== (int) $request['expected_revision'] ) {
				return $this->abort_subtitle_transaction(
					$transaction,
					new WP_Error(
						'source_subtitle_revision_conflict',
						'Course content changed. Reload the source subtitle before replacing it.',
						array(
							'status'           => 409,
							'content_revision' => (int) $course['content_revision'],
						)
					),
					'prepare'
				);
			}
			$source = $this->source_row( $course_id, $request['track_id'], $request['source_id'], true );
			if ( is_wp_error( $source ) ) {
				return $this->abort_subtitle_transaction( $transaction, $source, 'prepare' );
			}
			$source_language = IARF_LMS_Localization_Service::normalize_language( $course['source_language'] ?? '' );
			if ( $source_language !== $source['source_language_code']
				|| (int) $source['predecessor_version_id'] !== (int) $request['expected_library_version_id']
				|| ! hash_equals( (string) $source['expected_source_hash'], (string) $request['expected_source_hash'] )
				|| 'ready' !== $source['source_readiness_status']
				|| 'ready' !== $source['track_readiness_status'] ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_fence_conflict', 'The exact source subtitle changed or is not ready. Reload before replacing it.', array( 'status' => 409 ) ), 'prepare' );
			}
			$fenced = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}iarf_lms_media_sources
                 SET updated_at = UTC_TIMESTAMP(), readiness_status = 'processing', source_hash = %s
                 WHERE id = %d AND track_id = %d AND library_version_id = %d AND readiness_status = 'ready'",
					$source['expected_source_hash'],
					$source['media_source_id'],
					$source['track_id'],
					$source['predecessor_version_id']
				)
			);
			if ( 1 !== (int) $fenced ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_fence_conflict', 'The exact source subtitle changed while replacement was being prepared.', array( 'status' => 409 ) ), 'prepare' );
			}
			$row = array(
				'course_id'                 => $course_id,
				'track_id'                  => $source['track_id'],
				'media_source_id'           => $source['media_source_id'],
				'target_language_code'      => $request['target_language'],
				'source_language_code'      => $source['source_language_code'],
				'timeline_group'            => $source['timeline_group'],
				'library_item_id'           => $source['library_item_id'],
				'predecessor_version_id'    => $source['predecessor_version_id'],
				'expected_source_hash'      => $source['expected_source_hash'],
				'expected_content_revision' => $request['expected_revision'],
				'idempotency_key_hash'      => $request['idempotency_hash'],
				'request_hash'              => $request['request_hash'],
				'library_revision_key'      => $request['library_revision_key'],
				'actor_user_id'             => $actor_user_id,
				'grant_id'                  => (int) ( $authorization['grant_id'] ?? 0 ),
				'invite_id'                 => (int) ( $authorization['invite_id'] ?? 0 ),
				'state'                     => 'prepared',
				'prepared_at'               => current_time( 'mysql', true ),
			);
			if ( false === $wpdb->insert( $audit_table, $row ) ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_prepare_failed', 'The source subtitle replacement could not be recorded.', array( 'status' => 500 ) ), 'prepare' );
			}
			$row['id'] = (int) $wpdb->insert_id;
			if ( ! $transaction->commit() ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_prepare_commit_failed', 'The source subtitle replacement could not be prepared.', array( 'status' => 500 ) ), 'prepare' );
			}
			return $row;
		} catch ( Throwable $error ) {
			return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_prepare_failed', 'The source subtitle replacement could not be prepared.', array( 'status' => 500 ) ), 'prepare' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Preserve a finite subtitle failure only after checked owned rollback.
	 *
	 * @param IARF_LMS_Course_Lifecycle_Transaction $transaction Owned boundary.
	 * @param WP_Error                              $error Original failure.
	 * @param string                                $operation Finite subtitle transaction family.
	 * @return WP_Error Original error or finite reconciliation requirement.
	 * @throws InvalidArgumentException On an unsupported internal operation.
	 */
	private function abort_subtitle_transaction( IARF_LMS_Course_Lifecycle_Transaction $transaction, WP_Error $error, $operation ) {
		$failures = array(
			'prepare'  => array(
				'code'    => 'source_subtitle_prepare_rollback_failed',
				'message' => 'The source subtitle replacement could not be prepared.',
			),
			'finalize' => array(
				'code'    => 'source_subtitle_finalize_rollback_failed',
				'message' => 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.',
			),
			'recovery' => array(
				'code'    => 'source_subtitle_recovery_rollback_failed',
				'message' => 'The source subtitle rejection could not be safely recovered. Retry the exact same file and Idempotency-Key.',
			),
		);
		if ( ! isset( $failures[ $operation ] ) ) {
			throw new InvalidArgumentException( 'Unsupported subtitle transaction operation.' );
		}
		if ( $transaction->rollback() ) {
			return $error;
		}
		return new WP_Error(
			$failures[ $operation ]['code'],
			$failures[ $operation ]['message'],
			array(
				'status'                  => 503,
				'retryable'               => false,
				'rollback_failed'         => true,
				'reconciliation_required' => true,
			)
		);
	}

	/**
	 * Reconcile the independently committed Library receipt in one owned transaction.
	 *
	 * @param array $prepared Prepared Network journal row.
	 * @param array $library_receipt Independently committed Library receipt.
	 * @param int   $actor_user_id Explicit actor retained by the existing signature.
	 * @return array|WP_Error Reconciliation result.
	 */
	private function finalize( array $prepared, array $library_receipt, $actor_user_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Preserve the existing explicit actor signature.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Exact transaction-owned writes and locked current proofs must bypass the object cache.
		global $wpdb;
		$audit_table    = $wpdb->prefix . 'iarf_lms_source_subtitle_revisions';
		$new_version_id = absint( $library_receipt['new_version_id'] ?? 0 );
		$old_version_id = absint( $library_receipt['predecessor_version_id'] ?? 0 );
		$new_hash       = strtolower( trim( (string) ( $library_receipt['new_source_hash'] ?? '' ) ) );
		if ( ! $new_version_id || (int) $prepared['predecessor_version_id'] !== $old_version_id || ! preg_match( '/^[a-f0-9]{64}$/', $new_hash ) ) {
			return new WP_Error( 'source_subtitle_library_receipt_invalid', 'The Library did not return a valid source subtitle revision receipt.', array( 'status' => 502 ) );
		}
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );
		$started     = $transaction->start( 'finalize_source_subtitle' );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		try {
			$audit            = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_source_subtitle_revisions WHERE id = %d FOR UPDATE", (int) $prepared['id'] ), ARRAY_A );
			$audit_read_error = $wpdb->last_error;
			if ( '' !== $audit_read_error ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_audit_lookup_failed', 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.', array( 'status' => 503 ) ), 'finalize' );
			}
			if ( ! $audit ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_audit_missing', 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.', array( 'status' => 503 ) ), 'finalize' );
			}
			if ( 'committed' === $audit['state'] ) {
				if ( ! $transaction->commit() ) {
					return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_finalize_commit_failed', 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.', array( 'status' => 503 ) ), 'finalize' );
				}
				return $audit;
			}
			if ( ! hash_equals( (string) $audit['request_hash'], (string) $prepared['request_hash'] ) ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_audit_conflict', 'The pending source subtitle reconciliation does not match this request.', array( 'status' => 409 ) ), 'finalize' );
			}
			$updated            = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}iarf_lms_media_sources
	             SET updated_at = UTC_TIMESTAMP(), library_version_id = %d, source_hash = %s, readiness_status = 'ready'
	             WHERE id = %d AND track_id = %d AND library_version_id = %d AND source_hash = %s AND readiness_status = 'processing'",
					$new_version_id,
					$new_hash,
					(int) $audit['media_source_id'],
					(int) $audit['track_id'],
					(int) $audit['predecessor_version_id'],
					(string) $audit['expected_source_hash']
				)
			);
			$source_write_error = get_object_vars( $wpdb )['last_error'] ?? null;
			if ( '' !== $source_write_error ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_reconciliation_failed', 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.', array( 'status' => 503 ) ), 'finalize' );
			}
			if ( 1 !== (int) $updated ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_reconciliation_conflict', 'The subtitle was revised but the Network source changed. Retry with the same file and Idempotency-Key.', array( 'status' => 409 ) ), 'finalize' );
			}
			$staled = $this->mark_bound_target_subtitles_stale( $audit );
			if ( is_wp_error( $staled ) ) {
				return $this->abort_subtitle_transaction( $transaction, $staled, 'finalize' );
			}
			$entity = $this->assert_source_subtitle_entity( $audit );
			if ( is_wp_error( $entity ) ) {
				return $this->abort_subtitle_transaction( $transaction, $entity, 'finalize' );
			}
			$demoted = $this->backfill_unbound_target_subtitles_stale(
				array(
					'course_id'            => (int) $audit['course_id'],
					'entity_type'          => (string) $entity['entity_type'],
					'entity_id'            => (int) $entity['entity_id'],
					'source_language_code' => (string) $audit['source_language_code'],
					'timeline_group'       => (string) $audit['timeline_group'],
				)
			);
			if ( is_wp_error( $demoted ) ) {
				return $this->abort_subtitle_transaction( $transaction, $demoted, 'finalize' );
			}
			$advanced = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}iarf_lms_courses SET content_revision = content_revision + 1, publication_state = 'dirty', sync_state = 'idle', updated_at = UTC_TIMESTAMP() WHERE id = %d",
					(int) $audit['course_id']
				)
			);
			/**
			 * Capture the mutable diagnostic after this database call.
			 *
			 * @var string $course_write_error
			 */
			$course_write_error = $wpdb->last_error;
			if ( 1 !== (int) $advanced || '' !== $course_write_error ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_course_revision_failed', 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.', array( 'status' => 503 ) ), 'finalize' );
			}
			$revision_value = $wpdb->get_var( $wpdb->prepare( "SELECT content_revision FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", (int) $audit['course_id'] ) );
			/**
			 * Capture the mutable diagnostic after this database call.
			 *
			 * @var string $revision_read_error
			 */
			$revision_read_error = $wpdb->last_error;
			if ( '' !== $revision_read_error
				|| ! ( ( is_int( $revision_value ) && $revision_value > 0 )
					|| ( is_string( $revision_value ) && preg_match( '/^[1-9][0-9]*$/D', $revision_value ) && (int) $revision_value > 0 && (string) (int) $revision_value === $revision_value ) ) ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_course_revision_failed', 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.', array( 'status' => 503 ) ), 'finalize' );
			}
			$revision = (int) $revision_value;
			$saved    = $wpdb->update(
				$audit_table,
				array(
					'successor_version_id'       => $new_version_id,
					'new_source_hash'            => $new_hash,
					'resulting_content_revision' => $revision,
					'state'                      => 'committed',
					'failure_code'               => '',
					'library_committed_at'       => current_time( 'mysql', true ),
					'committed_at'               => current_time( 'mysql', true ),
				),
				array(
					'id'    => (int) $audit['id'],
					'state' => 'prepared',
				)
			);
			/**
			 * Capture the mutable diagnostic after this database call.
			 *
			 * @var string $audit_write_error
			 */
			$audit_write_error = get_object_vars( $wpdb )['last_error'] ?? null;
			if ( 1 !== $saved || '' !== $audit_write_error ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_audit_commit_failed', 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.', array( 'status' => 503 ) ), 'finalize' );
			}
			if ( ! $transaction->commit() ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_finalize_commit_failed', 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.', array( 'status' => 503 ) ), 'finalize' );
			}
			$audit['successor_version_id']       = $new_version_id;
			$audit['new_source_hash']            = $new_hash;
			$audit['resulting_content_revision'] = $revision;
			$audit['state']                      = 'committed';
			return $audit;
		} catch ( Throwable $error ) {
			return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_finalize_failed', 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.', array( 'status' => 503 ) ), 'finalize' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	private function source_row( $course_id, $track_id, $source_id, $for_update = false ) {
		global $wpdb;
		$sql = $wpdb->prepare(
			"SELECT t.id AS track_id,t.course_id,t.entity_type,t.entity_id,t.role,t.language_code,t.timeline_group,t.readiness_status AS track_readiness_status,
                    s.id AS media_source_id,s.library_version_id,s.readiness_status AS source_readiness_status,s.is_default,
                    v.item_id,v.source_hash AS library_source_hash,v.language_code AS version_language_code,v.timeline_group AS version_timeline_group,
                    v.version_role,v.readiness_status AS version_readiness_status,v.source_type,v.file_type,v.is_encrypted,v.playback_compatible
             FROM {$wpdb->prefix}iarf_lms_media_tracks t
             INNER JOIN {$wpdb->prefix}iarf_lms_media_sources s ON s.track_id=t.id
             INNER JOIN {$wpdb->prefix}free_library_item_versions v ON v.id=s.library_version_id
             WHERE t.course_id=%d AND t.id=%d AND s.id=%d",
			$course_id,
			$track_id,
			$source_id
		);
		if ( $for_update ) {
			$sql .= ' FOR UPDATE';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- All values were prepared above; only the fixed FOR UPDATE suffix can be appended.
		$row = $wpdb->get_row( $sql, ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'source_subtitle_not_found', 'The exact source subtitle track was not found.', array( 'status' => 404 ) );
		}
		$language         = IARF_LMS_Localization_Service::normalize_language( $row['language_code'] ?? '' );
		$version_language = IARF_LMS_Localization_Service::normalize_language( $row['version_language_code'] ?? '' );
		$timeline         = sanitize_key( $row['timeline_group'] ?? '' );
		$version_timeline = sanitize_key( $row['version_timeline_group'] ?? '' );
		$hash             = strtolower( (string) ( $row['library_source_hash'] ?? '' ) );
		if ( 'subtitle' !== sanitize_key( $row['role'] ?? '' )
			|| 'subtitle' !== sanitize_key( $row['version_role'] ?? '' )
			|| ! $language || $language !== $version_language
			|| ! $timeline || $timeline !== $version_timeline
			|| empty( $row['is_default'] )
			|| 'ready' !== (string) $row['version_readiness_status']
			|| 'local_file' !== sanitize_key( $row['source_type'] ?? '' )
			|| 'text/vtt' !== ( $row['file_type'] ?? null )
			|| ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true )
			|| empty( $row['playback_compatible'] )
			|| ! preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
			return new WP_Error( 'source_subtitle_not_canonical', 'Only an existing canonical LMS source subtitle may be replaced.', array( 'status' => 409 ) );
		}
		return array(
			'course_id'               => (int) $row['course_id'],
			'track_id'                => (int) $row['track_id'],
			'media_source_id'         => (int) $row['media_source_id'],
			'entity_type'             => sanitize_key( $row['entity_type'] ?? '' ),
			'entity_id'               => (int) $row['entity_id'],
			'source_language_code'    => $language,
			'timeline_group'          => $timeline,
			'library_item_id'         => (int) $row['item_id'],
			'predecessor_version_id'  => (int) $row['library_version_id'],
			'expected_source_hash'    => $hash,
			'track_readiness_status'  => (string) $row['track_readiness_status'],
			'source_readiness_status' => (string) $row['source_readiness_status'],
		);
	}

	private function safe_source_rows( $course_id ) {
		global $wpdb;
		$source = IARF_LMS_Localization_Service::normalize_language( $wpdb->get_var( $wpdb->prepare( "SELECT source_language FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d", $course_id ) ) );
		if ( ! $source ) {
			return array();
		}
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id AS track_id,t.entity_type,t.entity_id,t.timeline_group,t.readiness_status AS track_readiness_status,
                    s.id AS source_id,s.library_version_id,s.source_hash,s.readiness_status AS source_readiness_status,
                    v.item_id,v.source_hash AS library_source_hash,v.language_code,v.timeline_group AS version_timeline_group,v.version_role,v.readiness_status AS version_readiness_status,v.source_type,v.file_type,v.is_encrypted,v.playback_compatible
             FROM {$wpdb->prefix}iarf_lms_media_tracks t
             INNER JOIN {$wpdb->prefix}iarf_lms_media_sources s ON s.track_id=t.id AND s.is_default=1
             INNER JOIN {$wpdb->prefix}free_library_item_versions v ON v.id=s.library_version_id
             WHERE t.course_id=%d AND t.role='subtitle' AND t.language_code=%s
             ORDER BY t.entity_type,t.entity_id,t.timeline_group,t.id",
				$course_id,
				$source
			),
			ARRAY_A
		);
		$safe = array();
		foreach ( $rows as $row ) {
			$hash = strtolower( (string) ( $row['library_source_hash'] ?? '' ) );
			if ( 'subtitle' !== sanitize_key( $row['version_role'] ?? '' )
				|| ! preg_match( '/^[a-f0-9]{64}$/', $hash )
				|| 'ready' !== (string) ( $row['version_readiness_status'] ?? '' )
				|| 'local_file' !== sanitize_key( $row['source_type'] ?? '' )
				|| 'text/vtt' !== ( $row['file_type'] ?? null )
				|| ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true )
				|| empty( $row['playback_compatible'] )
				|| IARF_LMS_Localization_Service::normalize_language( $row['language_code'] ?? '' ) !== $source
				|| (string) ( $row['version_timeline_group'] ?? '' ) !== (string) $row['timeline_group'] ) {
				continue;
			}
			$safe[] = array(
				'track_id'                    => (int) $row['track_id'],
				'source_id'                   => (int) $row['source_id'],
				'entity_type'                 => sanitize_key( $row['entity_type'] ?? '' ),
				'entity_id'                   => (int) $row['entity_id'],
				'source_language'             => $source,
				'timeline_group'              => sanitize_key( $row['timeline_group'] ?? 'original' ) ?: 'original',
				'expected_library_version_id' => (int) $row['library_version_id'],
				'expected_source_hash'        => $hash,
				'readiness_status'            => (string) $row['source_readiness_status'],
			);
		}
		return $safe;
	}

    private function source_subtitle_target_languages( $course_id, $actor_user_id, $is_manager ) {
        global $wpdb;
        if ( $is_manager ) {
            $languages = array_values( array_filter( array_map( [ 'IARF_LMS_Localization_Service', 'normalize_language' ], (array) $wpdb->get_col( $wpdb->prepare(
                "SELECT cl.language_code FROM {$wpdb->prefix}iarf_lms_course_languages cl
                 INNER JOIN {$wpdb->prefix}iarf_content_languages registry ON registry.language_code=cl.language_code AND registry.enabled=1
                 WHERE cl.course_id=%d ORDER BY cl.id ASC",
                $course_id
            ) ) ) ) );
            $source = IARF_LMS_Localization_Service::normalize_language( $wpdb->get_var( $wpdb->prepare(
                "SELECT source_language FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d",
                $course_id
            ) ) );
            if ( $source ) $languages[] = $source;
            return array_values( array_unique( $languages ) );
        }
        $invites = new IARF_LMS_Translation_Invitation_Service();
        $languages = [];
        foreach ( $invites->granted_languages_for_user( $course_id, $actor_user_id ) as $language ) {
            if ( $this->is_target_language( $course_id, $language ) && in_array( IARF_LMS_Translation_Invitation_Service::CAPABILITY_SOURCE_SUBTITLES, $invites->capabilities_for_user( $course_id, $language, $actor_user_id ), true ) ) $languages[] = $language;
        }
        return array_values( array_unique( $languages ) );
    }

    private function is_target_language( $course_id, $language ) {
        global $wpdb;
        return ! empty( $language ) && 'und' !== $language && (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_course_languages cl
             INNER JOIN {$wpdb->prefix}iarf_content_languages registry ON registry.language_code=cl.language_code AND registry.enabled=1
             WHERE cl.course_id=%d AND cl.language_code=%s",
            absint( $course_id ),
            $language
        ) ) > 0;
    }

    private function course_source_language( $course_id ) {
        global $wpdb;
        return (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT source_language FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d",
            absint( $course_id )
        ) );
    }

	/**
	 * Invalidate the currently bound target subtitles and localizations.
	 *
	 * @param array $audit Current Network journal row.
	 * @return true|WP_Error Reconciliation result.
	 */
	private function mark_bound_target_subtitles_stale( array $audit ) {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Exact transaction-owned writes and locked current proofs must bypass the object cache.
		global $wpdb;
		// source_hash on a target subtitle track/localization is an optional
		// explicit cue-source binding. Only those rows are invalidated; an
		// unbound legacy draft remains untouched and publication validation
		// refuses to treat it as a current candidate.
		$tracks_updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}iarf_lms_media_tracks
             SET updated_at = CASE WHEN readiness_status='draft' THEN updated_at ELSE UTC_TIMESTAMP() END, readiness_status='draft'
             WHERE course_id=%d AND role='subtitle' AND language_code<>%s AND timeline_group=%s AND source_hash=%s",
				(int) $audit['course_id'],
				(string) $audit['source_language_code'],
				(string) $audit['timeline_group'],
				(string) $audit['expected_source_hash']
			)
		);
		if ( false === $tracks_updated || '' !== (string) $wpdb->last_error ) {
			return new WP_Error( 'source_subtitle_target_tracks_stale_failed', 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.', array( 'status' => 503 ) );
		}
		$localizations_updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}iarf_lms_localizations
             SET updated_at = UTC_TIMESTAMP(), is_stale=1, workflow_status='draft'
             WHERE course_id=%d AND language_code<>%s AND source_hash=%s AND is_stale=0",
				(int) $audit['course_id'],
				(string) $audit['source_language_code'],
				(string) $audit['expected_source_hash']
			)
		);
		/**
		 * Capture the mutable diagnostic after this database call.
		 *
		 * @var string $localization_write_error
		 */
		$localization_write_error = $wpdb->last_error;
		if ( false === $localizations_updated || '' !== $localization_write_error ) {
			return new WP_Error( 'source_subtitle_localizations_stale_failed', 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.', array( 'status' => 503 ) );
		}
		return true;
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

    /**
     * Legacy target subtitle tracks predate cue-source bindings. They cannot
     * be made current retroactively, so fence them out of delivery in the same transaction that moves the source to a new revision.
     *
     * This is called by finalize() in the transaction that moves the source, while the course and track rows are locked.
     * A ready source target must instead be created through save_media_track(),
     * which derives a current canonical source hash server-side.
     */
    private function backfill_unbound_target_subtitles_stale( array $source ) {
        global $wpdb;
        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_lms_media_tracks
             SET updated_at = CASE WHEN readiness_status='draft' THEN updated_at ELSE UTC_TIMESTAMP() END, readiness_status='draft'
             WHERE course_id=%d AND entity_type=%s AND entity_id=%d
               AND role='subtitle' AND language_code<>%s AND timeline_group=%s
               AND (source_hash='' OR CHAR_LENGTH(source_hash)<>64)",
            (int) $source['course_id'],
            (string) $source['entity_type'],
            (int) $source['entity_id'],
            (string) $source['source_language_code'],
            (string) $source['timeline_group']
        ) );
        if ( false === $updated ) {
            return new WP_Error( 'source_subtitle_stale_backfill_failed', 'Target subtitle candidates could not be safely fenced before source revision.', [ 'status' => 500 ] );
        }
        return true;
    }

	/**
	 * Prove the current source track and syllabus entity without changing flat media fields.
	 *
	 * @param array $audit Current Network journal row.
	 * @return array|WP_Error The locked track row.
	 */
	private function assert_source_subtitle_entity( array $audit ) {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Exact transaction-owned writes and locked current proofs must bypass the object cache.
		global $wpdb;
		$track = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id,course_id,entity_type,entity_id FROM {$wpdb->prefix}iarf_lms_media_tracks WHERE id=%d AND course_id=%d FOR UPDATE",
				(int) $audit['track_id'],
				(int) $audit['course_id']
			),
			ARRAY_A
		);
		if ( '' !== (string) $wpdb->last_error ) {
			return new WP_Error( 'source_subtitle_legacy_projection_failed', 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.', array( 'status' => 503 ) );
		}
		if ( null === $track ) {
			return new WP_Error( 'source_subtitle_legacy_projection_conflict', 'The subtitle was revised but the Network source changed. Retry with the same file and Idempotency-Key.', array( 'status' => 409 ) );
		}
		if ( ! is_array( $track )
			|| ! ( is_int( $track['id'] ?? null ) || is_string( $track['id'] ?? null ) )
			|| ! ( is_int( $track['course_id'] ?? null ) || is_string( $track['course_id'] ?? null ) )
			|| (string) (int) $audit['track_id'] !== (string) $track['id']
			|| (string) (int) $audit['course_id'] !== (string) $track['course_id']
			|| ! is_string( $track['entity_type'] ?? null )
			|| '' === $track['entity_type']
			|| sanitize_key( $track['entity_type'] ) !== $track['entity_type']
			|| ! ( ( is_int( $track['entity_id'] ?? null ) && $track['entity_id'] > 0 )
				|| ( is_string( $track['entity_id'] ?? null ) && preg_match( '/^[1-9][0-9]*$/D', $track['entity_id'] ) && (int) $track['entity_id'] > 0 && (string) (int) $track['entity_id'] === $track['entity_id'] ) ) ) {
			return new WP_Error( 'source_subtitle_legacy_projection_failed', 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.', array( 'status' => 503 ) );
		}
		if ( 'syllabus' !== $track['entity_type'] ) {
			return $track;
		}
		$syllabus = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id,course_id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE id=%d AND course_id=%d FOR UPDATE",
				(int) $track['entity_id'],
				(int) $audit['course_id']
			),
			ARRAY_A
		);
		/**
		 * Capture the mutable diagnostic after this database call.
		 *
		 * @var string $syllabus_read_error
		 */
		$syllabus_read_error = $wpdb->last_error;
		if ( '' !== $syllabus_read_error ) {
			return new WP_Error( 'source_subtitle_legacy_projection_failed', 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.', array( 'status' => 503 ) );
		}
		if ( null === $syllabus ) {
			return new WP_Error( 'source_subtitle_legacy_projection_conflict', 'The subtitle was revised but the Network source changed. Retry with the same file and Idempotency-Key.', array( 'status' => 409 ) );
		}
		if ( ! is_array( $syllabus )
			|| ! ( is_int( $syllabus['id'] ?? null ) || is_string( $syllabus['id'] ?? null ) )
			|| ! ( is_int( $syllabus['course_id'] ?? null ) || is_string( $syllabus['course_id'] ?? null ) )
			|| (string) (int) $track['entity_id'] !== (string) $syllabus['id']
			|| (string) (int) $audit['course_id'] !== (string) $syllabus['course_id'] ) {
			return new WP_Error( 'source_subtitle_legacy_projection_failed', 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.', array( 'status' => 503 ) );
		}
		return $track;
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

    private function record_library_failure( $audit_id, $code ) {
        global $wpdb;
        $wpdb->update( $wpdb->prefix . 'iarf_lms_source_subtitle_revisions', [
            'failure_code' => substr( sanitize_key( $code ), 0, 100 ),
        ], [ 'id' => absint( $audit_id ), 'state' => 'prepared' ] );
    }

    /**
     * Query the immutable Library receipt by the deterministic revision
     * key. A receipt is the only positive evidence that it is safe to move a
     * Network source from processing to the successor version.
     *
     * @return array|false|WP_Error
     */
	private function library_receipt_for_revision_key( array $prepared ) {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT item_id,predecessor_version_id,successor_version_id,expected_source_hash,new_source_hash,language_code,timeline_group,revision_key
             FROM {$wpdb->prefix}free_library_lms_subtitle_revisions WHERE revision_key=%s",
				(string) $prepared['library_revision_key']
			),
			ARRAY_A
		);
		if ( ! $row ) {
			if ( ! empty( $wpdb->last_error ) ) {
				return new WP_Error( 'source_subtitle_library_receipt_lookup_failed', 'The Library revision receipt could not be checked.', array( 'status' => 503 ) );
			}
			return false;
		}
		if ( (int) $row['item_id'] !== (int) $prepared['library_item_id']
			|| (int) $row['predecessor_version_id'] !== (int) $prepared['predecessor_version_id']
			|| ! hash_equals( (string) $row['expected_source_hash'], (string) $prepared['expected_source_hash'] )
			|| (string) $row['language_code'] !== (string) $prepared['source_language_code']
			|| (string) $row['timeline_group'] !== (string) $prepared['timeline_group']
			|| ! hash_equals( (string) $row['revision_key'], (string) $prepared['library_revision_key'] ) ) {
			return new WP_Error( 'source_subtitle_library_receipt_conflict', 'The Library receipt does not match the prepared source subtitle revision.', array( 'status' => 502 ) );
		}
		return array(
			'new_version_id'         => (int) $row['successor_version_id'],
			'predecessor_version_id' => (int) $row['predecessor_version_id'],
			'new_source_hash'        => strtolower( (string) $row['new_source_hash'] ),
		);
	}

    /** @return true|WP_Error */
    private function recover_definitive_library_failure( array $prepared, $failure_code ) {
        return $this->recover_pre_library_abort( $prepared, $failure_code, 'failed' );
    }

	/**
	 * Close a prepared Network hand-off only when the Library has definitely
	 * not been called (revocation/grant change), or has definitely rolled back.
	 * The source/audit transition is fenced as one transaction so a new manager
	 * request can begin against the original canonical version.
	 *
	 * @param array  $prepared Prepared exact journal row.
	 * @param string $failure_code Finite internal failure classification.
	 * @param string $terminal_state Existing finite failed/cancelled state.
	 * @return true|WP_Error
	 */
	private function recover_pre_library_abort( array $prepared, $failure_code, $terminal_state = 'failed' ) {
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- Exact transaction-owned recovery locks and writes must bypass cache.
		global $wpdb;
		$audit_table    = $wpdb->prefix . 'iarf_lms_source_subtitle_revisions';
		$terminal_state = 'cancelled' === $terminal_state ? 'cancelled' : 'failed';
		$transaction    = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );
		$started        = $transaction->start( 'recover_source_subtitle' );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		try {
			$audit            = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_source_subtitle_revisions WHERE id=%d FOR UPDATE", (int) $prepared['id'] ), ARRAY_A );
			$audit_read_error = $wpdb->last_error;
			if ( '' !== $audit_read_error ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_recovery_failed', 'The source subtitle rejection could not be safely recovered. Retry the exact same file and Idempotency-Key.', array( 'status' => 503 ) ), 'recovery' );
			}
			if ( ! $audit || 'prepared' !== (string) $audit['state'] || ! hash_equals( (string) $audit['request_hash'], (string) $prepared['request_hash'] ) ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_recovery_conflict', 'The source subtitle rejection could not be safely recovered. Retry the exact same file and Idempotency-Key.', array( 'status' => 409 ) ), 'recovery' );
			}
			// A concurrent request may already have committed in Library. The
			// Network journal lock serializes this absence proof with v2 writers.
			$wpdb->last_error = '';
			$receipt_count    = $wpdb->query(
				$wpdb->prepare(
					'SELECT revision_key FROM %i WHERE revision_key=%s LIMIT 1 FOR UPDATE',
					$wpdb->prefix . 'free_library_lms_subtitle_revisions',
					(string) $audit['library_revision_key']
				)
			);
			$receipt_error    = get_object_vars( $wpdb )['last_error'] ?? null;
			$receipt_rows     = $wpdb->last_result;
			if ( 0 !== $receipt_count || '' !== $receipt_error || array() !== $receipt_rows ) {
				return $this->abort_subtitle_transaction( $transaction, $this->pending_reconciliation_error(), 'recovery' );
			}
			$restored           = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}iarf_lms_media_sources
                 SET updated_at = UTC_TIMESTAMP(), readiness_status='ready', source_hash=%s
                 WHERE id=%d AND track_id=%d AND library_version_id=%d AND source_hash=%s AND readiness_status='processing'",
					(string) $audit['expected_source_hash'],
					(int) $audit['media_source_id'],
					(int) $audit['track_id'],
					(int) $audit['predecessor_version_id'],
					(string) $audit['expected_source_hash']
				)
			);
			$source_write_error = get_object_vars( $wpdb )['last_error'] ?? null;
			if ( '' !== $source_write_error ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_recovery_failed', 'The source subtitle rejection could not be safely recovered. Retry the exact same file and Idempotency-Key.', array( 'status' => 503 ) ), 'recovery' );
			}
			if ( 1 !== (int) $restored ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_recovery_conflict', 'The source subtitle changed while the rejected replacement was being recovered.', array( 'status' => 409 ) ), 'recovery' );
			}
			$failed            = $wpdb->update(
				$audit_table,
				array(
					'state'        => $terminal_state,
					'failure_code' => substr( sanitize_key( $failure_code ), 0, 100 ),
				),
				array(
					'id'    => (int) $audit['id'],
					'state' => 'prepared',
				)
			);
			$audit_write_error = get_object_vars( $wpdb )['last_error'] ?? null;
			if ( 1 !== (int) $failed || '' !== $audit_write_error ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_recovery_failed', 'The source subtitle rejection could not be safely recovered. Retry the exact same file and Idempotency-Key.', array( 'status' => 503 ) ), 'recovery' );
			}
			if ( ! $transaction->commit() ) {
				return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_recovery_failed', 'The source subtitle rejection could not be safely recovered. Retry the exact same file and Idempotency-Key.', array( 'status' => 503 ) ), 'recovery' );
			}
			return true;
		} catch ( Throwable $error ) {
			return $this->abort_subtitle_transaction( $transaction, new WP_Error( 'source_subtitle_recovery_failed', 'The source subtitle rejection could not be safely recovered. Retry the exact same file and Idempotency-Key.', array( 'status' => 503 ) ), 'recovery' );
		}
        // phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

    private function is_definitive_library_error( WP_Error $error ) {
        $data = $error->get_error_data();
        $status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
        return in_array( $status, [ 400, 403, 404, 409, 413, 415, 422 ], true );
    }

    private function pending_reconciliation_error() {
        return new WP_Error( 'source_subtitle_reconciliation_pending', 'The Library outcome could not be confirmed. Retry the exact same file and Idempotency-Key.', [ 'status' => 503 ] );
    }

    private function map_library_error( WP_Error $error ) {
        $data = $error->get_error_data();
        $status = is_array( $data ) ? (int) ( $data['status'] ?? 502 ) : 502;
        $status = in_array( $status, [ 400, 403, 404, 409, 413, 415, 422, 500, 503 ], true ) ? $status : 502;
        return new WP_Error( 'source_subtitle_library_' . sanitize_key( $error->get_error_code() ), $error->get_error_message(), [ 'status' => $status ] );
    }

    private function library_revision_key( $actor_user_id, $idempotency_hash, $request_hash ) {
        $material = implode( '|', [ 'iarf-lms-source-subtitle-v1', (int) $actor_user_id, (string) $idempotency_hash, (string) $request_hash ] );
        return 'iarf-lms-srcsub:' . hash_hmac( 'sha256', $material, wp_salt( 'iarf_lms_source_subtitle_revision' ) );
    }

    private function actor_context( array $audit ) {
        return sprintf( 'network:lms-source-subtitle:course=%d:track=%d:source=%d:grant=%d:invite=%d', (int) $audit['course_id'], (int) $audit['track_id'], (int) $audit['media_source_id'], (int) $audit['grant_id'], (int) $audit['invite_id'] );
    }

    private function receipt( array $audit ) {
        return [
            'success' => true,
            'idempotent' => 'committed' === (string) ( $audit['state'] ?? '' ) && ! empty( $audit['committed_at'] ),
            'course_id' => (int) $audit['course_id'],
            'track_id' => (int) $audit['track_id'],
            'source_id' => (int) $audit['media_source_id'],
            'source_language' => (string) $audit['source_language_code'],
            'timeline_group' => (string) $audit['timeline_group'],
            'library_version_id' => (int) $audit['successor_version_id'],
            'source_hash' => (string) $audit['new_source_hash'],
            'content_revision' => (int) $audit['resulting_content_revision'],
        ];
    }
}
