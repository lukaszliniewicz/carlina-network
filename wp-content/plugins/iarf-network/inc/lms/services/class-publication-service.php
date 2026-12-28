<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__, 2 ) . '/services/class-pending-action.php';
require_once __DIR__ . '/class-lms-connections.php';
require_once __DIR__ . '/class-media-source-url-policy.php';
require_once __DIR__ . '/class-publication-notices.php';
require_once __DIR__ . '/class-publication-withdrawal-service.php';
require_once __DIR__ . '/class-published-snapshot-reader.php';
require_once __DIR__ . '/class-publication-snapshot-builder.php';
require_once __DIR__ . '/class-publication-job-lease-store.php';
require_once __DIR__ . '/class-publication-persistence-store.php';
require_once __DIR__ . '/class-iarf-lms-publication-reference-admission.php';
require_once __DIR__ . '/class-course-lifecycle-transaction.php';
require_once __DIR__ . '/class-publication-notification-policy.php';
require_once __DIR__ . '/class-publication-translation-loss-guard.php';
require_once __DIR__ . '/class-course-publication-integration-service.php';

/** Durable, revision-gated publication saga. */
class IARF_LMS_Publication_Service {
    private $last_preview_build_metadata = [];
    const ACTION_HOOK = 'iarf_lms_process_sync_job';
    const ACTION_GROUP = 'iarf-lms-publication';
    const RETRY_DELAYS = [ 30, 120, 600, 1800, 7200 ];
    const LEASE_TIMEOUT_SECONDS = 900;
    /** Optional post-publication YouTube caption sync; never gates publication. */
    const DEFERRED_CAPTION_JOB_TYPE = 'caption_sync_deferred';
    const DEFERRED_CAPTION_JOB_ORDER = 1000;
    /** Distinct daily-quota reset cycles before a visible actionable failure. */
    const DEFERRED_CAPTION_MAX_DAILY_DEFERS = 7;
    /** Cushion after a provider daily reset before the next sync attempt. */
    const DEFERRED_CAPTION_QUOTA_CUSHION_SECONDS = 300;
    const CAPTION_SYNC_MESSAGE_MAX = 500;
    /** Seconds between sweeps. The sweeper ran every minute before. */
    const SWEEP_INTERVAL = 600;
    /** Records the one-time replacement of the every-minute action. Autoloaded, so no request reads it with a query. */
    const SWEEP_INTERVAL_OPTION = 'iarf_lms_sweeper_interval';

    public static function register_hooks() {
        add_action( self::ACTION_HOOK, [ __CLASS__, 'run_scheduled_job' ], 10, 1 );
        add_action( 'iarf_lms_sweep_sync_jobs', [ __CLASS__, 'sweep_sync_jobs' ] );
        add_action( 'iarf_lms_course_revision_advanced', [ __CLASS__, 'supersede_after_draft_change' ], 10, 2 );
        add_action( 'init', [ __CLASS__, 'ensure_sweeper' ] );
        add_action( 'admin_notices', [ __CLASS__, 'render_admin_notices' ] );
    }

    public static function run_scheduled_job( $job_id ) {
        ( new self() )->process_job( (int) $job_id );
    }

    public static function supersede_after_draft_change( $course_id, $content_revision ) {
        ( new self() )->supersede_stale_candidates( (int) $course_id, (int) $content_revision );
    }

    public static function ensure_sweeper() {
        $hook = 'iarf_lms_sweep_sync_jobs';
        if ( IARF_Recurring_Job_Check::fresh( 'lms_sync_sweeper' ) ) return;
        IARF_Recurring_Job_Check::mark( 'lms_sync_sweeper' );
        if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
            if ( (int) get_option( self::SWEEP_INTERVAL_OPTION, 0 ) !== self::SWEEP_INTERVAL ) {
                // The every-minute action is replaced once. A failed schedule leaves the flag unset, so the next day's check tries again.
                if ( function_exists( 'as_unschedule_all_actions' ) ) as_unschedule_all_actions( $hook, [], self::ACTION_GROUP );
                if ( as_schedule_recurring_action( time() + 60, self::SWEEP_INTERVAL, $hook, [], self::ACTION_GROUP, true ) ) {
                    update_option( self::SWEEP_INTERVAL_OPTION, self::SWEEP_INTERVAL, true );
                }
            } elseif ( ! as_has_scheduled_action( $hook, [], self::ACTION_GROUP ) ) {
                as_schedule_recurring_action( time() + 60, self::SWEEP_INTERVAL, $hook, [], self::ACTION_GROUP, true );
            }
        } elseif ( ! wp_next_scheduled( $hook ) ) {
            wp_schedule_event( time() + 60, 'hourly', $hook );
        }
    }

    public static function sweep_sync_jobs() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_sync_jobs';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) return;
        $lease_minutes = max( 1, (int) ceil( self::LEASE_TIMEOUT_SECONDS / 60 ) );
        $wpdb->query( "UPDATE {$wpdb->prefix}iarf_lms_sync_jobs
            SET job_status = 'failed', lease_token = NULL, locked_at = NULL,
                next_attempt_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP(),
                last_error = 'Worker lease expired; safely fenced and requeued.'
            WHERE job_status = 'running'
              AND (locked_at IS NULL OR locked_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$lease_minutes} MINUTE))" );
        $ids = $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE job_status IN ('queued','failed') AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP()) ORDER BY job_order ASC, id ASC LIMIT 100" );
        $service = new self();
        foreach ( $ids as $id ) $service->schedule_job( (int) $id, 0 );
    }

    public static function render_admin_notices() {
        if ( ! current_user_can( 'manage_options' ) ) return;
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_course_revisions';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) return;
        $failures = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE revision_state = 'failed'" );
        if ( ! $failures ) return;
        $message = sprintf(
            /* translators: %d: number of LMS publications whose sync jobs failed. */
            _n( '%d LMS publication needs attention. Review its sync jobs before retrying.', '%d LMS publications need attention. Review their sync jobs before retrying.', $failures, 'iarf-network' ),
            $failures
        );
        echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
    }

    public function request_publication( $course_id, $expected_revision, $actor_user_id, $zoom_policy = null, $notification_policy = null, $expected_preview_token = null, $acknowledge_translation_removal = false ) {
        global $wpdb;
		$database    = $wpdb;
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $database );
		$idle        = $transaction->require_idle();
		if ( is_wp_error( $idle ) ) {
			return $idle;
		}

        $course_id = (int) $course_id;
        $explicit_zoom_policy = null !== $zoom_policy;
        $zoom_policy = in_array( (string) $zoom_policy, [ 'required', 'defer' ], true ) ? (string) $zoom_policy : 'required';
        $explicit_policy = null !== $notification_policy;
        $notification_policy = $explicit_policy
            ? IARF_LMS_Publication_Notification_Policy::normalize_request( $notification_policy )
            : IARF_LMS_Publication_Notification_Policy::defaults();
        if ( is_wp_error( $notification_policy ) ) return $notification_policy;
        $localization = new IARF_LMS_Localization_Service();

        // Fast idempotent read before any remote preflight. The final
        // transaction repeats every revision and existence check.
        $initial = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
            $course_id
        ) );
        if ( ! $initial ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        $check = $localization->assert_expected_revision( $course_id, $expected_revision, false );
        if ( is_wp_error( $check ) ) return $check;
        $existing = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE course_id = %d AND content_revision = %d LIMIT 1",
            $course_id,
            (int) $initial->content_revision
        ) );
        if ( $existing && null !== $expected_preview_token ) {
            $frozen = json_decode( (string) $existing->payload, true );
            if ( ! is_array( $frozen ) || ! is_array( $frozen['course'] ?? null ) || empty( $frozen['course'] ) ) {
                return new WP_Error( 'publication_preview_read_failed', 'The immutable publication request could not be read.', [ 'status' => 503 ] );
            }
            $frozen_zoom_policy = (string) ( $frozen['publication_options']['zoom_policy'] ?? 'required' );
            if ( $explicit_zoom_policy && $zoom_policy !== $frozen_zoom_policy ) {
                return $this->zoom_policy_conflict( (int) $existing->id );
            }
            $zoom_policy = $frozen_zoom_policy;
        }
        if ( $existing && $explicit_policy ) {
            $status = $this->publication_status( $course_id, (int) $existing->id );
            if ( is_wp_error( $status ) ) return $status;
            if ( $notification_policy !== $status['notification_policy'] ) {
                return new WP_Error( 'publication_notification_policy_conflict', 'This content revision already has a different immutable notification policy.', [ 'status' => 409, 'revision_id' => (int) $existing->id ] );
            }
        }
        // A response may be lost while workers finish promotion. An exact
        // frozen-token replay reads the same receipt without scheduling work.
        if ( null !== $expected_preview_token && $existing
            && in_array( (string) $existing->revision_state, [ 'candidate', 'published' ], true )
            && (int) $existing->course_id === $course_id
            && (int) $existing->content_revision === (int) $initial->content_revision ) {
            $frozen = json_decode( (string) $existing->payload, true );
            $frozen_token = $frozen['publication_options']['review_token'] ?? null;
            if ( is_string( $expected_preview_token ) && is_string( $frozen_token )
                && preg_match( '/^[a-f0-9]{64}$/D', $frozen_token ) && hash_equals( $frozen_token, $expected_preview_token ) ) {
                return $this->publication_status( $course_id, (int) $existing->id );
            }
        }
        if ( null !== $expected_preview_token ) {
            $review = $this->assert_preview_token( $course_id, $expected_revision, $expected_preview_token, $explicit_policy ? $notification_policy : null, $zoom_policy );
            if ( is_wp_error( $review ) ) return $review;
        }
        if ( $existing && in_array( $existing->revision_state, [ 'candidate', 'published' ], true ) ) {
            return $this->publication_status( $course_id, (int) $existing->id );
        }
        if ( $existing ) {
            // A current failed request resumes its earliest unfinished
            // required job through the existing retry path. The immutable
            // candidate, its checksum, and succeeded jobs are never
            // rewritten here; retry_job() owns the locked resume.
            if ( 'failed' === (string) $existing->revision_state
                && (int) $existing->content_revision === (int) $initial->content_revision ) {
                $recovery = $this->find_publish_recovery_job( $course_id, (int) $existing->id );
                if ( is_wp_error( $recovery ) ) return $recovery;
                if ( ! empty( $recovery['wait'] ) ) {
                    $status = $this->publication_status( $course_id, (int) $existing->id );
                    if ( is_array( $status ) ) {
                        $status['recovery_action'] = 'recovery_wait';
                        $status['resumed_job_id'] = (int) ( $recovery['job']['id'] ?? 0 );
                    }
                    return $status;
                }
                $recovery_job_id = (int) ( $recovery['job']['id'] ?? 0 );
                $retried = $this->retry_job( $course_id, $recovery_job_id );
                if ( is_array( $retried ) ) {
                    $retried['recovery_action'] = 'resumed';
                    $retried['resumed_job_id'] = $recovery_job_id;
                    return $retried;
                }
                if ( is_wp_error( $retried ) && 'sync_job_not_retryable' === $retried->get_error_code() ) {
                    // A concurrent Publish may already have queued/running
                    // the same work. Only claim a wait when the fresh status
                    // proves the same current request is now runnable
                    // (candidate/published). A superseded/cancelled race must
                    // keep its original error, never a waiting claim.
                    $status = $this->publication_status( $course_id, (int) $existing->id );
                    if ( is_array( $status ) && true === ( $status['current'] ?? false )
                        && in_array( (string) ( $status['revision_state'] ?? '' ), [ 'candidate', 'published' ], true ) ) {
                        $status['recovery_action'] = 'recovery_wait';
                        $status['resumed_job_id'] = $recovery_job_id;
                        return $status;
                    }
                    return $retried;
                }
                if ( is_wp_error( $retried ) && 'sync_job_cooling_down' === $retried->get_error_code() ) {
                    // A cooldown fork is only a wait while the same current
                    // request is still a recoverable failure. Otherwise the
                    // original cooldown error stands.
                    $status = $this->publication_status( $course_id, (int) $existing->id );
                    if ( is_array( $status ) && true === ( $status['current'] ?? false )
                        && 'failed' === (string) ( $status['revision_state'] ?? '' )
                        && ( ! empty( $status['can_retry'] ) || ! empty( $status['retryable'] ) ) ) {
                        $status['recovery_action'] = 'recovery_wait';
                        $status['resumed_job_id'] = $recovery_job_id;
                        return $status;
                    }
                    return $retried;
                }
                return $retried;
            }
            return new WP_Error( 'publication_retry_required', 'This content revision already has a failed or superseded publication request. Inspect its jobs and retry the failed job, or save a new revision.', [
                'status' => 409,
                'revision_id' => (int) $existing->id,
                'revision_state' => $existing->revision_state,
            ] );
        }

        // Library material cannot publish without the Library, so refuse before any candidate is built.
        $library_refusal = $this->library_material_refusal( (int) $course_id, $initial );
        if ( is_wp_error( $library_refusal ) ) return $library_refusal;

        // Build and prove the immutable candidate before opening a database
        // transaction, so Zoom/network latency never holds a course row lock.
        $snapshot = $this->build_snapshot( $course_id );
        if ( is_wp_error( $snapshot ) ) return $snapshot;
        $published_for_loss_guard = $this->get_last_published_snapshot( $course_id );
        if ( is_wp_error( $published_for_loss_guard ) ) return $published_for_loss_guard;
        if ( (int) $initial->published_revision_id > 0 && ! is_array( $published_for_loss_guard ) ) {
            return new WP_Error( 'publication_published_snapshot_unavailable', 'Cannot verify existing published translations before publication.', [ 'status' => 503 ] );
        }
        $published_translation_losses = array_merge(
            IARF_LMS_Publication_Translation_Loss_Guard::detect( (array) $published_for_loss_guard, $snapshot ),
            IARF_LMS_Publication_Translation_Loss_Guard::detect_pages( (array) $published_for_loss_guard, $snapshot ),
            IARF_LMS_Publication_Translation_Loss_Guard::detect_sections( (array) $published_for_loss_guard, $snapshot )
        );
        $translation_loss_check = IARF_LMS_Publication_Translation_Loss_Guard::check( $published_translation_losses, $acknowledge_translation_removal, $expected_preview_token );
        if ( is_wp_error( $translation_loss_check ) ) return $translation_loss_check;
        $preflight = ( new IARF_Course_Service() )->validate_publication_integrations( $course_id, $snapshot, $zoom_policy );
        if ( is_wp_error( $preflight ) ) return $preflight;
        $snapshot['publication_options'] = [
            'zoom_policy' => $zoom_policy,
            'caption_delivery_policy' => 'primary',
            'reviewed_scope_checksum' => isset( $review ) ? $review['review_token'] : null,
            'review_token' => isset( $review ) ? $review['review_token'] : null,
            'notification_policy' => $notification_policy,
            'notification_receipt' => IARF_LMS_Publication_Notification_Policy::admission_receipt( $notification_policy ),
            'preflight' => $preflight,
            'requested_at' => gmdate( 'c' ),
            'acknowledged_published_translation_removal' => (bool) $published_translation_losses && true === $acknowledge_translation_removal,
            'published_translation_removal_count' => count( $published_translation_losses ),
        ];
        $payload = wp_json_encode( $snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $payload ) ) return new WP_Error( 'publication_snapshot_failed', 'Could not encode publication snapshot.', [ 'status' => 500 ] );
        // A candidate that cannot be delivered is refused before anything is written: its media job would fail the same way every time.
        $delivery = $this->validate_delivery_requirements( $course_id, (object) [ 'payload' => $payload, 'checksum' => hash( 'sha256', $payload ) ] );
        if ( is_wp_error( $delivery ) ) {
            $data = is_array( $delivery->get_error_data() ) ? $delivery->get_error_data() : [];
            return new WP_Error( $delivery->get_error_code(), $delivery->get_error_message(), array_merge( [ 'status' => 409 ], $data ) );
        }

		$family = 'publication_request';
		if ( $wpdb !== $database ) {
			return $this->publication_completion_error( $family );
		}
		$started = $transaction->start( 'request_publication' );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$commit_attempted = false;
		$failure          = $this->publication_persistence_error( $family );
		$winner_id        = 0;
		try {
			// Refuse a missing Library pin before any course lock, as backfill and promotion do.
			$references = ( new IARF_LMS_Publication_Reference_Admission( $database ) )->retain( $snapshot );
			if ( is_wp_error( $references ) ) {
				$failure = $references;
				throw new RuntimeException();
			}
			$check = $localization->assert_expected_revision( $course_id, $expected_revision, true );
			if ( is_wp_error( $check ) ) {
				$failure = $check;
				throw new RuntimeException();
			}
			$row = $this->publication_owned_row( $database, 'courses', array( 'id' => $course_id ), $family );
			if ( is_wp_error( $row ) ) {
				$failure = $row;
				throw new RuntimeException();
			}
			if ( null === $row ) {
				$failure = new WP_Error( 'course_not_found', 'Course not found.', array( 'status' => 404 ) );
				throw new RuntimeException();
			}
			$course = (object) $row;
			if ( $this->publication_integer( $snapshot['course']['content_revision'] ?? null ) !== $this->publication_integer( $course->content_revision ) ) {
				$failure = new WP_Error( 'course_revision_conflict', 'The course changed during publication preflight.', array( 'status' => 409 ) );
				throw new RuntimeException();
			}
			$existing = $this->publication_owned_row(
				$database,
				'course_revisions',
				array(
					'course_id'        => $course_id,
					'content_revision' => (int) $course->content_revision,
				),
				$family
			);
			if ( is_wp_error( $existing ) ) {
				$failure = $existing;
				throw new RuntimeException();
			}
			if ( null !== $existing ) {
				$winner_id = (int) $existing['id'];
				$failure   = new WP_Error( 'publication_request_conflict', 'Another publication request was created during preflight.', array( 'status' => 409 ) );
				throw new RuntimeException();
			}
            if ( null !== $expected_preview_token ) {
                if ( (int) $course->published_revision_id !== (int) $review['published_revision_id'] ) {
                    $failure = $this->preview_conflict(); throw new RuntimeException();
                }
                if ( (int) $course->published_revision_id > 0 ) {
                    $published_lock = $this->publication_owned_row( $database, 'course_revisions', [ 'id' => (int) $course->published_revision_id, 'course_id' => $course_id ], $family );
                    if ( is_wp_error( $published_lock ) || null === $published_lock ) {
                        $failure = is_wp_error( $published_lock ) ? $published_lock : $this->publication_persistence_error( $family );
                        throw new RuntimeException();
                    }
                }
                $locked_review = $this->assert_preview_token( $course_id, $expected_revision, $expected_preview_token, $explicit_policy ? $notification_policy : null, $zoom_policy );
                if ( is_wp_error( $locked_review ) ) { $failure = $locked_review; throw new RuntimeException(); }
                if ( (int) $locked_review['published_revision_id'] !== (int) $course->published_revision_id ) {
                    $failure = $this->preview_conflict(); throw new RuntimeException();
                }
            }
			$actor = $this->publication_integer( $actor_user_id );
			if ( null === $actor || $actor < 1 || get_current_user_id() !== $actor ) {
				$failure = new WP_Error( 'publication_actor_mismatch', 'The publication actor must be the current user.', array( 'status' => 403 ) );
				throw new RuntimeException();
			}
			if ( ! IARF_LMS_Access_Policy::can_manage( $course, $actor ) ) {
				$failure = new WP_Error( 'rest_forbidden', 'You cannot manage this course.', array( 'status' => 403 ) );
				throw new RuntimeException();
			}
			if ( get_current_user_id() !== $actor ) {
				$failure = new WP_Error( 'publication_actor_mismatch', 'The publication actor must be the current user.', array( 'status' => 403 ) );
				throw new RuntimeException();
			}
			if ( $wpdb !== $database ) {
				throw new RuntimeException();
			}
			$persistence_store = new IARF_LMS_Publication_Persistence_Store( $database );
			$revision_id       = $persistence_store->insert_candidate_revision( $course_id, (int) $course->content_revision, $payload, $actor );
			if ( is_wp_error( $revision_id ) ) {
				$failure = $revision_id;
				throw new RuntimeException();
			}
			$job_types = $this->required_job_types( $course_id, $course );
			if ( is_wp_error( $job_types ) ) {
				$failure = $job_types;
				throw new RuntimeException();
			}
			if ( $wpdb !== $database || get_current_user_id() !== $actor ) {
				$failure = new WP_Error( 'publication_actor_mismatch', 'The publication actor must be the current user.', array( 'status' => 403 ) );
				throw new RuntimeException();
			}
			$job_ids = $persistence_store->insert_required_jobs( $course_id, $course, $revision_id, $job_types, $zoom_policy );
			if ( is_wp_error( $job_ids ) ) {
				$failure = $job_ids;
				throw new RuntimeException();
			}
			$updated = $this->publication_update_course(
				$database,
				array(
					'publication_state' => 'candidate',
					'sync_state'        => 'queued',
				),
				array(
					'id'               => $course_id,
					'content_revision' => (int) $course->content_revision,
				),
				array(
					'id'                    => $course_id,
					'content_revision'      => (int) $course->content_revision,
					'published_revision_id' => (int) $course->published_revision_id,
					'publication_state'     => 'candidate',
					'sync_state'            => 'queued',
				),
				$family
			);
			if ( is_wp_error( $updated ) ) {
				$failure = $updated;
				throw new RuntimeException();
			}
			if ( $wpdb !== $database ) {
				throw new RuntimeException();
			}
			if ( true !== ( new IARF_Database_Transaction_Control( $database ) )->transaction_state() ) {
				return $this->publication_completion_error( $family );
			}
			$commit_attempted = true;
			if ( true !== $transaction->commit() ) {
				return $this->publication_completion_error( $family );
			}
		} catch ( Throwable $error ) {
			if ( $commit_attempted ) {
				return $this->publication_completion_error( $family );
			}
			$aborted = $this->publication_abort( $database, $transaction, $failure, $family );
			if ( $aborted !== $failure || $winner_id < 1 ) {
				return $aborted;
			}
		}
		if ( $winner_id > 0 ) {
			$status = $this->publication_status( $course_id, $winner_id );
			if ( $explicit_policy && is_array( $status ) && $notification_policy !== $status['notification_policy'] ) {
				return new WP_Error( 'publication_notification_policy_conflict', 'This content revision already has a different immutable notification policy.', [ 'status' => 409, 'revision_id' => $winner_id ] );
			}
			return $status;
		}

		if ( $job_ids ) {
			$this->schedule_job( $job_ids[0], 0 );
		}
		$response = $this->publication_status( $course_id, $revision_id );
		if ( is_array( $response ) ) {
			$response['http_status'] = 202;
		}
		return $response;
	}

    public function publication_status( $course_id, $revision_id ) {
        global $wpdb;
        $revision = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, course_id, content_revision, revision_state, checksum, payload, failure_code, failure_message, created_at, published_at
             FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE id = %d AND course_id = %d",
            $revision_id, $course_id
        ), ARRAY_A );
        if ( ! $revision ) return new WP_Error( 'publication_not_found', 'Publication request not found.', [ 'status' => 404 ] );
        $jobs = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, job_type, job_order, job_status, attempts, next_attempt_at, last_error, completed_at, before_state
             FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE revision_id = %d ORDER BY job_order ASC, id ASC",
            $revision_id
        ), ARRAY_A );
        foreach ( $jobs as &$job ) {
            foreach ( [ 'id', 'job_order', 'attempts' ] as $key ) $job[$key] = (int) $job[$key];
            $job['blocks_publication'] = ! in_array( (string) $job['job_type'], [ 'caption_cleanup', self::DEFERRED_CAPTION_JOB_TYPE ], true );
        }
        $snapshot = json_decode( (string) ( $revision['payload'] ?? '' ), true );
        unset( $revision['payload'] );
        foreach ( [ 'id', 'course_id', 'content_revision' ] as $key ) $revision[$key] = (int) $revision[$key];
        $course = $wpdb->get_row( $wpdb->prepare( "SELECT content_revision, publication_state, sync_state, published_revision_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id ), ARRAY_A );
        $current = (int) ( $course['content_revision'] ?? 0 ) === (int) $revision['content_revision'];
        $can_retry = false;
        $next_attempt = null;
        $has_running = false;
        $failure_code = (string) ( $revision['failure_code'] ?? '' );
        $retryable = 'failed' === $revision['revision_state']
            && ( '' === $failure_code || $this->publication_error_is_retryable( $failure_code ) );
        foreach ( $jobs as &$job ) {
            $job['can_retry'] = $current && in_array( $revision['revision_state'], [ 'candidate', 'failed' ], true ) && in_array( $job['job_status'], [ 'failed', 'dead_letter' ], true );
            $job['retryable'] = $job['can_retry'] && $retryable;
            $job['can_retry_after_remediation'] = $job['can_retry'] && ! $retryable;
            $job['automatic_retry_scheduled'] = 'failed' === $job['job_status'] && ! empty( $job['next_attempt_at'] );
            if ( $job['can_retry'] ) $can_retry = true;
            if ( 'running' === $job['job_status'] ) $has_running = true;
            if ( in_array( $job['job_status'], [ 'queued', 'failed' ], true ) && ! empty( $job['next_attempt_at'] ) ) {
                $timestamp = strtotime( $job['next_attempt_at'] . ' UTC' );
                if ( $timestamp && ( null === $next_attempt || $timestamp < $next_attempt ) ) $next_attempt = $timestamp;
            }
        }
        unset( $job );
        $terminal = in_array( $revision['revision_state'], [ 'published', 'superseded', 'failed' ], true );
        $poll_after = null;
        if ( ! $terminal ) {
            $poll_after = $has_running ? 2 : ( null !== $next_attempt ? max( 1, min( 300, $next_attempt - time() ) ) : 2 );
        }
        // The published pointer (not the working draft) owns the optional
        // sync: it stays visible and pollable while a newer draft is edited.
        // The frontend polls the revision-specific route, so when the
        // requested revision is not the live published one, its own
        // caption_sync is empty and the live published summary is surfaced
        // instead (carrying its own revision_id for clarity).
        $is_published_revision = 'published' === $revision['revision_state']
            && (int) ( $course['published_revision_id'] ?? 0 ) === (int) $revision['id'];
        $caption_sync = $this->caption_sync_summary( (int) $course_id, (int) $revision_id, $jobs, $is_published_revision );
        if ( ! is_array( $caption_sync ) && ! $is_published_revision ) {
            $caption_sync = $this->published_revision_caption_sync( (int) $course_id, (int) ( $course['published_revision_id'] ?? 0 ) );
        }
        if ( is_array( $caption_sync ) && in_array( $caption_sync['status'] ?? '', [ 'pending', 'syncing', 'quota_wait' ], true )
            && null === $poll_after ) {
            $sync_next = isset( $caption_sync['next_attempt_at'] ) ? strtotime( (string) $caption_sync['next_attempt_at'] ) : false;
            $poll_after = $sync_next ? max( 1, min( 300, $sync_next - time() ) ) : 2;
        }
        $publication_options = is_array( $snapshot ) ? (array) ( $snapshot['publication_options'] ?? [] ) : [];
        $policy = IARF_LMS_Publication_Notification_Policy::from_snapshot( $snapshot );
        $notification_receipt = (array) ( $publication_options['notification_receipt'] ?? IARF_LMS_Publication_Notification_Policy::admission_receipt( $policy ) );
        $observed_reminders = 0;
        foreach ( $jobs as &$job ) {
            $journal = json_decode( (string) ( $job['before_state'] ?? '' ), true );
            unset( $job['before_state'] );
            if ( 'calendar_zoom' !== (string) ( $job['job_type'] ?? '' ) ) continue;
            foreach ( (array) ( $journal['integration_operations'] ?? [] ) as $operation ) {
                if ( 'completed' !== (string) ( $operation['status'] ?? '' ) ) continue;
                $actual = (array) ( $operation['notification_receipt'] ?? [] );
                if ( 'queued' === (string) ( $actual['announcements']['status'] ?? '' ) && 'suppress' !== $policy['announcements'] ) {
                    $notification_receipt['announcements'] = [ 'status' => 'queued' ];
                }
                if ( 'queued' === (string) ( $actual['reminders']['status'] ?? '' ) && 'suppress' !== $policy['reminders'] ) {
                    $count = (int) ( $actual['reminders']['count'] ?? 0 );
                    if ( $count > 0 ) $observed_reminders += $count;
                }
            }
        }
        unset( $job );
        if ( $observed_reminders > 0 ) $notification_receipt['reminders'] = [ 'status' => 'queued', 'count' => max( $observed_reminders, (int) ( $notification_receipt['reminders']['count'] ?? 0 ) ) ];
        foreach ( $jobs as &$job ) {
            if ( ! $job['blocks_publication'] ) {
                $job['effective_status'] = is_array( $caption_sync )
                    && (int) ( $caption_sync['job_id'] ?? 0 ) === (int) $job['id']
                    && (int) ( $caption_sync['revision_id'] ?? 0 ) === (int) $revision_id
                    ? (string) $caption_sync['status'] : (string) $job['job_status'];
            }
        }
        unset( $job );
        $preflight = (array) ( $publication_options['preflight'] ?? [] );
        $zoom_deferred = array_key_exists( 'zoom_deferred', $publication_options )
            ? ! empty( $publication_options['zoom_deferred'] )
            : ! empty( $preflight['zoom']['deferred'] );
        if ( 'published' === $revision['revision_state'] ) {
            $recommended_action = $zoom_deferred ? 'restore_zoom_then_publish_a_new_revision' : 'read_published_course';
        } elseif ( 'superseded' === $revision['revision_state'] ) {
            $recommended_action = 'request_publication_for_current_revision';
        } elseif ( 'failed' === $revision['revision_state'] && 'zoom_auth_required' === (string) $revision['failure_code'] ) {
            $recommended_action = 'restore_zoom_then_retry_failed_job_or_publish_new_revision_with_zoom_policy_defer';
        } elseif ( $can_retry ) {
            $recommended_action = 'retry_failed_job';
        } else {
            $recommended_action = $terminal ? 'inspect_publication_result' : 'poll';
        }
        return array_merge( $revision, [
            'revision_id' => (int) $revision['id'],
            'current' => $current,
            'terminal' => $terminal,
            'poll_after' => $poll_after,
            'recommended_action' => $recommended_action,
            'can_retry' => $can_retry,
            'retryable' => $retryable,
            'can_retry_after_remediation' => $can_retry && ! $retryable,
            'status_url' => $this->rest_status_url( "iarf-lms/v1/courses/{$course_id}/publication-requests/{$revision_id}" ),
            'publication_state' => $course['publication_state'] ?? $revision['revision_state'],
            'sync_state' => $course['sync_state'] ?? 'unknown',
            'published_revision' => (int) ( $course['published_revision_id'] ?? 0 ),
            'required_jobs' => $jobs,
            'blocking_jobs' => array_values( array_filter( $jobs, static function ( $job ) { return $job['blocks_publication']; } ) ),
            'background_jobs' => array_values( array_filter( $jobs, static function ( $job ) { return ! $job['blocks_publication']; } ) ),
            'caption_sync' => $caption_sync,
            'translation_workflow' => is_array( $snapshot ) ? (array) ( $snapshot['translation_workflow'] ?? [] ) : [],
            'zoom_policy' => (string) ( $publication_options['zoom_policy'] ?? 'required' ),
            'notification_policy' => $policy,
            'notification_receipt' => $notification_receipt,
            'preflight' => $preflight,
            'warnings' => $zoom_deferred ? (array) ( $preflight['warnings'] ?? [] ) : [],
        ] );
    }

    public function current_publication_status( $course_id ) {
        global $wpdb;
        $course_id = (int) $course_id;
        $course = $wpdb->get_row( $wpdb->prepare(
            "SELECT id,content_revision,publication_state,sync_state,published_revision_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
            $course_id
        ), ARRAY_A );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        $revision_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE course_id = %d AND content_revision = %d ORDER BY id DESC LIMIT 1",
            $course_id,
            (int) $course['content_revision']
        ) );
        if ( $revision_id ) {
            $status = $this->publication_status( $course_id, $revision_id );
            if ( is_array( $status ) && class_exists( 'IARF_LMS_Draft_Status' ) ) {
                $status['draft_status'] = IARF_LMS_Draft_Status::for_course( $course_id );
            }
            return $status;
        }
        $status = [
            'course_id' => $course_id,
            'content_revision' => (int) $course['content_revision'],
            'revision_id' => 0,
            'revision_state' => 'not_requested',
            'publication_state' => (string) $course['publication_state'],
            'sync_state' => (string) $course['sync_state'],
            'published_revision' => (int) $course['published_revision_id'],
            'caption_sync' => $this->published_revision_caption_sync( $course_id, (int) $course['published_revision_id'] ),
            'current' => true,
            'terminal' => true,
            'poll_after' => null,
            'can_retry' => false,
            'retryable' => false,
            'can_retry_after_remediation' => false,
            'recommended_action' => 'request_publication',
            'required_jobs' => [],
            'blocking_jobs' => [],
            'background_jobs' => [],
            'notification_policy' => IARF_LMS_Publication_Notification_Policy::defaults(),
            'notification_receipt' => IARF_LMS_Publication_Notification_Policy::admission_receipt( IARF_LMS_Publication_Notification_Policy::defaults() ),
            'status_url' => $this->rest_status_url( "iarf-lms/v1/courses/{$course_id}/publication" ),
        ];
        if ( class_exists( 'IARF_LMS_Draft_Status' ) ) {
            $status['draft_status'] = IARF_LMS_Draft_Status::for_course( $course_id );
        }
        return $status;
    }

    /** Load the optional sync summary for one published revision id. */
    private function published_revision_caption_sync( $course_id, $published_revision_id ) {
        global $wpdb;
        $published_revision_id = (int) $published_revision_id;
        if ( (int) $course_id < 1 || $published_revision_id < 1 ) return null;
        $state = (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT revision_state FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE id = %d AND course_id = %d",
            $published_revision_id,
            (int) $course_id
        ) );
        if ( 'published' !== $state ) return null;
        $jobs = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, job_type, job_order, job_status, attempts, next_attempt_at, last_error, completed_at
             FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE revision_id = %d ORDER BY job_order ASC, id ASC",
            $published_revision_id
        ), ARRAY_A );
        if ( ! is_array( $jobs ) ) return null;
        foreach ( $jobs as &$job ) {
            foreach ( [ 'id', 'job_order', 'attempts' ] as $key ) {
                if ( isset( $job[$key] ) ) $job[$key] = (int) $job[$key];
            }
        }
        unset( $job );
        return $this->caption_sync_summary( (int) $course_id, $published_revision_id, $jobs, true );
    }

    /**
     * Withdraw the live course while retaining its immutable last-public
     * revision as the comparison baseline for a later republication.
     */
    public function withdraw_publication( $course_id, $expected_revision, $actor_user_id ) {
        global $wpdb;
		$result = ( new IARF_LMS_Publication_Withdrawal_Service( $wpdb ) )->withdraw( $course_id, $expected_revision, $actor_user_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		do_action( 'iarf_lms_course_revision_advanced', $course_id, $result['content_revision'] );
		( new IARF_Course_Service() )->resync_publication_activity( $course_id );
		/** Fires after a published course has been withdrawn, keeping its last published revision. */
		do_action( 'iarf_lms_course_unpublished', $course_id, $result['published_revision'], $actor_user_id );
		if ( class_exists( 'IARF_LMS_Library_Gateway' ) ) IARF_LMS_Library_Gateway::forget_public_author_courses();
		// Postcommit caption cancellation remains an existing best-effort effect.
		$this->cancel_course_caption_sync_jobs( $course_id );
		return $result;
	}

    /** Cancel only an idle unpublished candidate; external compensation is separate. */
    public function cancel_publication_request( $course_id, $revision_id, $expected_revision, $actor_user_id ) {
        global $wpdb;
        $database = $wpdb;
        $course_id = (int) $course_id;
        $revision_id = (int) $revision_id;
        $family = 'publication_cancellation';
        $transaction = new IARF_LMS_Course_Lifecycle_Transaction( $database );
        $started = $transaction->start( 'cancel_publication_request' );
        if ( is_wp_error( $started ) ) return $started;
        $failure = $this->publication_persistence_error( $family );
        $cancelled_ids = [];
        $course_content_revision = 0;
        $commit_attempted = false;
        try {
            $course = $this->publication_owned_row( $database, 'courses', [ 'id' => $course_id ], $family );
            if ( is_wp_error( $course ) ) { $failure = $course; throw new RuntimeException(); }
            if ( null === $course ) { $failure = new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] ); throw new RuntimeException(); }
            $actor = $this->publication_integer( $actor_user_id );
            if ( null === $actor || $actor < 1 || get_current_user_id() !== $actor ) {
                $failure = new WP_Error( 'publication_actor_mismatch', 'The publication actor must be the current user.', [ 'status' => 403 ] ); throw new RuntimeException();
            }
            if ( ! IARF_LMS_Access_Policy::can_manage( (object) $course, $actor ) ) {
                $failure = new WP_Error( 'rest_forbidden', 'You cannot manage this course.', [ 'status' => 403 ] ); throw new RuntimeException();
            }
            $guard = ( new IARF_LMS_Localization_Service() )->assert_expected_revision( $course_id, $expected_revision, true );
            if ( is_wp_error( $guard ) ) { $failure = $guard; throw new RuntimeException(); }
            $revision = $this->publication_owned_row( $database, 'course_revisions', [ 'id' => $revision_id, 'course_id' => $course_id ], $family );
            if ( is_wp_error( $revision ) ) { $failure = $revision; throw new RuntimeException(); }
            if ( null === $revision ) { $failure = new WP_Error( 'publication_not_found', 'Publication request not found.', [ 'status' => 404 ] ); throw new RuntimeException(); }
            $replay = 'superseded' === $revision['revision_state'] && 'publication_cancelled' === $revision['failure_code'];
            $course_content_revision = (int) $course['content_revision'];
            if ( $revision_id === (int) $course['published_revision_id'] || 'published' === $revision['revision_state'] ) {
                $failure = new WP_Error( 'publication_cancellation_published', 'A published revision cannot be cancelled.', [ 'status' => 409 ] ); throw new RuntimeException();
            }
            if ( ! $replay && ( ! in_array( $revision['revision_state'], [ 'candidate', 'failed' ], true ) || (int) $revision['content_revision'] !== (int) $course['content_revision'] ) ) {
                $failure = new WP_Error( 'publication_cancellation_not_candidate', 'This revision is not the current publication candidate.', [ 'status' => 409 ] ); throw new RuntimeException();
            }
            // Lock every row, including completed and optional jobs, before inspecting effects.
            $jobs = $this->cancellation_owned_jobs( $database, $course_id, $revision_id );
            if ( is_wp_error( $jobs ) ) { $failure = $jobs; throw new RuntimeException(); }
            foreach ( $jobs as $job ) {
                if ( 'running' === $job['job_status'] ) {
                    $failure = new WP_Error( 'publication_cancellation_running', 'A publication job is running. Retry cancellation later.', [ 'status' => 409 ] ); throw new RuntimeException();
                }
                $journal = json_decode( (string) ( $job['before_state'] ?? '' ), true );
                if ( '' !== (string) ( $job['before_state'] ?? '' ) && ! is_array( $journal ) ) throw new RuntimeException();
                foreach ( (array) ( $journal['integration_operations'] ?? [] ) as $operation ) {
                    if ( in_array( (string) ( $operation['status'] ?? '' ), [ 'executing', 'completed', 'compensating' ], true ) ) {
                        $failure = new WP_Error( 'publication_cancellation_requires_compensation', 'External publication operations require compensation before cancellation.', [ 'status' => 409 ] ); throw new RuntimeException();
                    }
                }
            }
            if ( $replay ) {
                foreach ( $jobs as $job ) if ( 'cancelled' === $job['job_status'] ) $cancelled_ids[] = (int) $job['id'];
            }
            if ( ! $replay ) {
                $data = [ 'revision_state' => 'superseded', 'failure_code' => 'publication_cancelled', 'failure_message' => 'Publication request cancelled.' ];
                $database->last_error = '';
                $updated = $database->update( $database->prefix . 'iarf_lms_course_revisions', $data, [ 'id' => $revision_id, 'course_id' => $course_id, 'revision_state' => $revision['revision_state'] ] );
                if ( 1 !== $updated || '' !== $this->promotion_driver_error( $database ) ) throw new RuntimeException();
                $readback = $this->publication_owned_row( $database, 'course_revisions', [ 'id' => $revision_id, 'course_id' => $course_id ], $family );
                if ( ! is_array( $readback ) ) throw new RuntimeException();
                foreach ( $data as $field => $value ) if ( $value !== ( $readback[$field] ?? null ) ) throw new RuntimeException();
                foreach ( $jobs as &$job ) {
                    if ( ! in_array( $job['job_status'], [ 'queued', 'failed', 'dead_letter' ], true ) ) continue;
                    $job_data = [ 'job_status' => 'cancelled', 'next_attempt_at' => null, 'lease_token' => null, 'locked_at' => null, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ];
                    $database->last_error = '';
                    $updated = $database->update( $database->prefix . 'iarf_lms_sync_jobs', $job_data, [ 'id' => (int) $job['id'], 'course_id' => $course_id, 'revision_id' => $revision_id, 'job_status' => $job['job_status'] ] );
                    if ( 1 !== $updated || '' !== $this->promotion_driver_error( $database ) ) throw new RuntimeException();
                    $cancelled_ids[] = (int) $job['id'];
                    $job = array_merge( $job, $job_data );
                }
                unset( $job );
                $observed_jobs = $this->cancellation_owned_jobs( $database, $course_id, $revision_id );
                if ( is_wp_error( $observed_jobs ) || $jobs !== $observed_jobs ) throw new RuntimeException();
                // The cancelled request keeps its content revision, and a content revision holds only one
                // request. Advancing the revision lets the next publish request a new one, as withdrawal does.
                $course_content_revision = (int) $expected_revision + 1;
                $course_data = [ 'content_revision' => $course_content_revision, 'publication_state' => (int) $course['published_revision_id'] > 0 ? 'published' : 'draft', 'sync_state' => 'dirty' ];
                $updated = $this->publication_update_course( $database, $course_data,
                    [ 'id' => $course_id, 'content_revision' => (int) $expected_revision, 'published_revision_id' => (int) $course['published_revision_id'] ],
                    array_merge( [ 'id' => $course_id, 'published_revision_id' => (int) $course['published_revision_id'] ], $course_data ), $family );
                if ( is_wp_error( $updated ) ) { $failure = $updated; throw new RuntimeException(); }
            }
            if ( get_current_user_id() !== $actor ) {
                $failure = new WP_Error( 'publication_actor_mismatch', 'The publication actor must be the current user.', [ 'status' => 403 ] ); throw new RuntimeException();
            }
            if ( $wpdb !== $database || true !== ( new IARF_Database_Transaction_Control( $database ) )->transaction_state() ) throw new RuntimeException();
            $commit_attempted = true;
            if ( true !== $transaction->commit() ) return $this->publication_completion_error( $family );
        } catch ( Throwable $error ) {
            if ( $commit_attempted ) return $this->publication_completion_error( $family );
            return $this->publication_abort( $database, $transaction, $failure, $family );
        }
        foreach ( $cancelled_ids as $job_id ) $this->unschedule_job( $job_id );
        $status = $this->publication_status( $course_id, $revision_id );
        if ( is_array( $status ) ) $status['course_content_revision'] = $course_content_revision;
        return $status;
    }

    /** Checked current read of the complete candidate job set under row locks. */
    private function cancellation_owned_jobs( $database, $course_id, $revision_id ) {
        global $wpdb;
        $failure = $this->publication_persistence_error( 'publication_cancellation' );
        if ( $wpdb !== $database || true !== ( new IARF_Database_Transaction_Control( $database ) )->transaction_state() ) return $failure;
        $database->last_error = '';
        $sql = $database->prepare( "SELECT * FROM {$database->prefix}iarf_lms_sync_jobs WHERE revision_id = %d ORDER BY id ASC FOR UPDATE", $revision_id );
        if ( ! is_string( $sql ) || '' === $sql || '' !== $this->promotion_driver_error( $database ) ) return $failure;
        $database->last_error = '';
        $jobs = $database->get_results( $sql, ARRAY_A );
        if ( ! is_array( $jobs ) || '' !== $this->promotion_driver_error( $database ) || count( $jobs ) !== ( $database->num_rows ?? null ) ) return $failure;
        $seen = [];
        foreach ( $jobs as $job ) {
            $id = $this->publication_integer( $job['id'] ?? null );
            if ( null === $id || $id < 1 || isset( $seen[$id] ) || $course_id !== $this->publication_integer( $job['course_id'] ?? null ) || $revision_id !== $this->publication_integer( $job['revision_id'] ?? null ) || ! is_string( $job['job_status'] ?? null ) ) return $failure;
            $seen[$id] = true;
        }
        return $jobs;
    }

    private function rest_status_url( $path ) {
        $path = ltrim( (string) $path, '/' );
        return function_exists( 'rest_url' ) ? rest_url( $path ) : '/' . $path;
    }

    /**
     * A newer draft makes every older candidate/failure historical immediately.
     * Cancel its queued retries now instead of waiting for the next worker poll.
     */
    public function supersede_stale_candidates( $course_id, $content_revision ) {
        global $wpdb;
        $course_id = (int) $course_id;
        $content_revision = (int) $content_revision;
        if ( $course_id < 1 || $content_revision < 1 ) return 0;
        $revision_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_lms_course_revisions
             WHERE course_id = %d AND content_revision < %d AND revision_state IN ('candidate','failed')",
            $course_id,
            $content_revision
        ) ) );
        if ( ! $revision_ids ) return 0;

        $message = 'A newer draft superseded this publication candidate.';
        $superseded = 0;
        foreach ( $revision_ids as $revision_id ) {
            $updated = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->prefix}iarf_lms_course_revisions
                 SET revision_state = 'superseded', failure_code = 'stale_revision', failure_message = %s
                 WHERE id = %d AND course_id = %d AND revision_state IN ('candidate','failed')",
                $message,
                $revision_id,
                $course_id
            ) );
            if ( ! $updated ) continue;
            // A job whose journal records Zoom or calendar work stays runnable, so the worker
            // undoes that work before it sets the job aside.
            $job_ids = [];
            foreach ( (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT id, before_state FROM {$wpdb->prefix}iarf_lms_sync_jobs
                 WHERE revision_id = %d AND job_status IN ('queued','failed')",
                $revision_id
            ) ) as $job ) {
                if ( ! self::journal_records_external_effects( $job->before_state ) ) $job_ids[] = (int) $job->id;
            }
            $this->cancel_runnable_revision_jobs( $revision_id, $message, $job_ids );
            foreach ( $job_ids as $job_id ) $this->unschedule_job( $job_id );
            $superseded++;
        }
        if ( $superseded > 0 ) {
            $published_revision_id = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT published_revision_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
                $course_id
            ) );
            $wpdb->update( $wpdb->prefix . 'iarf_lms_courses', [
                'publication_state' => $published_revision_id > 0 ? 'published' : 'draft',
                'sync_state' => 'dirty',
                'updated_at' => gmdate( 'Y-m-d H:i:s' ),
            ], [
                'id' => $course_id,
                'content_revision' => $content_revision,
            ] );
        }
        return $superseded;
    }

    public function get_active_candidate_revision_id( $course_id ) {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_lms_course_revisions
             WHERE course_id = %d AND revision_state = 'candidate'
             ORDER BY id DESC LIMIT 1",
            (int) $course_id
        ) );
    }

    public function get_published_snapshot( $course_id ) {
        return $this->load_published_snapshot( $course_id, true );
    }

    public function get_published_snapshots( array $course_ids, $include_archived = false ) {
        return ( new IARF_LMS_Published_Snapshot_Reader() )->get_many( $course_ids, $include_archived );
    }

    /** Read-only publication preview using the exact candidate builder. */
    public function preview_publication( $course_id, $expected_revision, $include_values = false, $notification_policy = null, $zoom_policy = null ) {
        global $wpdb;
        $course_id = (int) $course_id;
        $localization = new IARF_LMS_Localization_Service();
        $guard = $localization->assert_expected_revision( $course_id, $expected_revision, false );
        if ( is_wp_error( $guard ) ) return $guard;
        $course = $wpdb->get_row( $wpdb->prepare( "SELECT content_revision,published_revision_id,status FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d", $course_id ), ARRAY_A );
        if ( ! empty( $wpdb->last_error ) ) return new WP_Error( 'publication_preview_read_failed', 'The course publication state could not be read.', [ 'status' => 503 ] );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        $existing_request = $wpdb->get_row( $wpdb->prepare(
            "SELECT id,payload FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE course_id = %d AND content_revision = %d LIMIT 1",
            $course_id,
            (int) $course['content_revision']
        ), ARRAY_A );
        if ( ! empty( $wpdb->last_error ) ) return new WP_Error( 'publication_preview_read_failed', 'The existing publication request could not be read.', [ 'status' => 503 ] );
        $frozen_snapshot = $existing_request ? json_decode( (string) ( $existing_request['payload'] ?? '' ), true ) : null;
        if ( $existing_request && ( ! is_array( $frozen_snapshot ) || ! is_array( $frozen_snapshot['course'] ?? null ) || empty( $frozen_snapshot['course'] ) ) ) {
            return new WP_Error( 'publication_preview_read_failed', 'The immutable publication request could not be read.', [ 'status' => 503 ] );
        }
        $explicit_zoom_policy = null !== $zoom_policy;
        $zoom_policy = in_array( (string) $zoom_policy, [ 'required', 'defer' ], true ) ? (string) $zoom_policy : 'required';
        if ( $existing_request ) {
            $frozen_zoom_policy = (string) ( $frozen_snapshot['publication_options']['zoom_policy'] ?? 'required' );
            if ( $explicit_zoom_policy && $zoom_policy !== $frozen_zoom_policy ) {
                return $this->zoom_policy_conflict( (int) $existing_request['id'] );
            }
            $zoom_policy = $frozen_zoom_policy;
        }
        $frozen_policy = $existing_request ? IARF_LMS_Publication_Notification_Policy::from_snapshot( $frozen_snapshot ) : null;
        $policy = null === $notification_policy
            ? ( $frozen_policy ?? IARF_LMS_Publication_Notification_Policy::defaults() )
            : IARF_LMS_Publication_Notification_Policy::normalize_request( $notification_policy );
        if ( is_wp_error( $policy ) ) return $policy;
        if ( null !== $frozen_policy && null !== $notification_policy && $policy !== $frozen_policy ) {
            return new WP_Error( 'publication_notification_policy_conflict', 'This content revision already has a different immutable notification policy.', [ 'status' => 409, 'revision_id' => (int) $existing_request['id'] ] );
        }
        $published = $this->get_last_published_snapshot( $course_id );
        if ( ! empty( $wpdb->last_error ) || ( (int) $course['published_revision_id'] > 0 && ! is_array( $published ) ) ) return new WP_Error( 'publication_preview_read_failed', 'The published snapshot could not be read.', [ 'status' => 503 ] );
        if ( $existing_request ) {
            $candidate = $frozen_snapshot;
            unset( $candidate['publication_options'] );
            $this->last_preview_build_metadata = [];
        } else {
            $candidate = $this->build_snapshot( $course_id, true );
            if ( is_wp_error( $candidate ) ) return $candidate;
        }
        $candidate_source = $existing_request ? 'immutable_request' : 'working_draft';
        $payload = wp_json_encode( $candidate, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $payload ) ) return new WP_Error( 'publication_preview_encoding_failed', 'The publication candidate could not be encoded.', [ 'status' => 500 ] );
        list( $changes, $unchanged ) = $this->diff_preview_snapshots( (array) $published, $candidate, (bool) $include_values );
        $calendar = ( new IARF_LMS_Course_Publication_Integration_Service( static function () { return null; } ) )
            ->preview_calendar_effects( $course_id, $candidate, $published );
        if ( is_wp_error( $calendar ) ) return $calendar;
        $required_jobs = $this->required_job_types( $course_id, (object) ( $candidate['course'] ?? [] ) );
        if ( is_wp_error( $required_jobs ) ) return $required_jobs;
        $selected_localizations = [];
        foreach ( (array) ( $candidate['localizations'] ?? [] ) as $row ) $selected_localizations[(int) ( $row['id'] ?? 0 )] = true;
        $working_rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id,entity_type,entity_id,language_code,workflow_status,is_stale FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id=%d ORDER BY id", $course_id
        ), ARRAY_A );
        if ( ! empty( $wpdb->last_error ) ) return new WP_Error( 'publication_preview_read_failed', 'The translation workflow could not be read.', [ 'status' => 503 ] );
        $promotions = [];
        $exclusions = [];
        foreach ( (array) $working_rows as $row ) {
            $id = (int) $row['id'];
            $identity = [ 'id' => $id, 'entity_type' => (string) $row['entity_type'], 'entity_id' => (int) $row['entity_id'], 'language' => (string) $row['language_code'] ];
            if ( isset( $selected_localizations[$id] ) && 'approved' === (string) $row['workflow_status'] ) $promotions[] = $identity + [ 'from' => 'approved', 'to' => 'published' ];
            if ( ! isset( $selected_localizations[$id] ) ) $exclusions[] = $identity + [ 'working_status' => (string) $row['workflow_status'], 'is_stale' => (bool) $row['is_stale'] ];
        }
        $selected_languages = [];
        foreach ( (array) ( $candidate['languages'] ?? [] ) as $row ) $selected_languages[(string) ( $row['language'] ?? $row['language_code'] ?? '' )] = true;
        $language_promotions = [];
        $language_exclusions = [];
        foreach ( (array) ( $candidate['translation_workflow']['working_languages'] ?? [] ) as $row ) {
            $language = (string) ( $row['language'] ?? '' );
            if ( ! empty( $selected_languages[$language] ) && 'approved' === (string) ( $row['status'] ?? '' ) ) $language_promotions[] = [ 'language' => $language, 'from' => 'approved', 'to' => 'published' ];
            if ( empty( $selected_languages[$language] ) ) $language_exclusions[] = [ 'language' => $language, 'working_status' => (string) ( $row['status'] ?? '' ) ];
        }
        $guard = $localization->assert_expected_revision( $course_id, $expected_revision, false );
        if ( is_wp_error( $guard ) ) return $guard;
        $final_course = $wpdb->get_row( $wpdb->prepare( "SELECT content_revision,published_revision_id,status FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d", $course_id ), ARRAY_A );
        if ( ! empty( $wpdb->last_error ) || ! $final_course ) return new WP_Error( 'publication_preview_read_failed', 'The final publication state could not be read.', [ 'status' => 503 ] );
        if ( (int) $final_course['content_revision'] !== (int) $expected_revision ) {
            return new WP_Error( 'course_revision_conflict', 'The course changed during preview.', [ 'status' => 409, 'content_revision' => (int) $final_course['content_revision'] ] );
        }
        if ( (int) $final_course['published_revision_id'] !== (int) $course['published_revision_id'] || (string) $final_course['status'] !== (string) $course['status'] ) {
            return new WP_Error( 'publication_preview_conflict', 'The published course changed during preview.', [ 'status' => 409 ] );
        }
        $caption_delivery_policy = $existing_request
            ? (string) ( $frozen_snapshot['publication_options']['caption_delivery_policy'] ?? 'all' ) : 'primary';
        $reviewed_scope = [
            'schema' => 1,
            'course_id' => $course_id,
            'content_revision' => (int) $expected_revision,
            'published_revision_id' => (int) $course['published_revision_id'],
            'course_status' => (string) $course['status'],
            'published' => $this->normalize_review_snapshot( (array) $published ),
            'candidate' => $this->normalize_review_snapshot( $candidate ),
            'notification_policy' => $policy,
            'zoom_policy' => $zoom_policy,
            'caption_delivery_policy' => $caption_delivery_policy,
        ];
        $review_json = wp_json_encode( $reviewed_scope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $review_json ) ) return new WP_Error( 'publication_preview_encoding_failed', 'The publication review could not be encoded.', [ 'status' => 500 ] );
        $review_token = hash( 'sha256', $review_json );
        return [
            'course_id' => $course_id,
            'content_revision' => (int) $expected_revision,
            'published_revision_id' => (int) $course['published_revision_id'],
            'candidate_revision_id' => null,
            'review_token' => $review_token,
            'reviewed_scope_checksum' => $review_token,
            'reviewed_scope' => [ 'schema' => 1, 'candidate_source' => $candidate_source, 'promotion' => 'entire_candidate', 'normalization' => 'preview_content_without_assessment_allocation_ids' ],
            'core_snapshot_checksum' => hash( 'sha256', $payload ),
            'checksum_scope' => $existing_request ? 'immutable request content without publication_options' : 'build_snapshot output before publication preflight and publication_options',
            'checksum_informational' => true,
            'preview_allocation' => $this->last_preview_build_metadata,
            'changes' => $changes,
            'draft_changes' => $changes,
            'required_jobs' => $required_jobs,
            'notification_policy' => $policy,
            'notification_receipt' => IARF_LMS_Publication_Notification_Policy::admission_receipt( $policy ),
            'publication_effects' => [
                'calendar' => $calendar,
                'required_jobs' => $required_jobs,
                'notification_policy' => $policy,
                'zoom_policy' => $zoom_policy,
                'caption_delivery_policy' => $caption_delivery_policy,
                'notification_receipt' => IARF_LMS_Publication_Notification_Policy::admission_receipt( $policy ),
            ],
            'unchanged_field_counts' => $unchanged,
            'workflow' => [
                'approved_to_published' => $promotions,
                'working_localizations_excluded' => $exclusions,
                'published_localizations_at_risk' => array_merge(
                    IARF_LMS_Publication_Translation_Loss_Guard::detect( (array) $published, $candidate ),
                    IARF_LMS_Publication_Translation_Loss_Guard::detect_pages( (array) $published, $candidate ),
                    IARF_LMS_Publication_Translation_Loss_Guard::detect_sections( (array) $published, $candidate )
                ),
                'language_promotions' => $language_promotions,
                'working_languages_excluded' => $language_exclusions,
            ],
            'excluded_bookkeeping_fields' => [ 'created_at', 'updated_at', 'published_at', 'content_revision', 'published_revision_id', 'sync_state', 'publication_state' ],
        ];
    }

    private function zoom_policy_conflict( $revision_id ) {
        return new WP_Error( 'publication_zoom_policy_conflict', 'This content revision already has a different immutable Zoom policy.', [ 'status' => 409, 'revision_id' => (int) $revision_id ] );
    }

    private function preview_conflict() {
        return new WP_Error( 'publication_preview_conflict', 'The reviewed publication scope changed. Refresh the preview.', [ 'status' => 409 ] );
    }

    private function assert_preview_token( $course_id, $expected_revision, $token, $policy, $zoom_policy ) {
        if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) return $this->preview_conflict();
        $preview = $this->preview_publication( $course_id, $expected_revision, false, $policy, $zoom_policy );
        if ( is_wp_error( $preview ) ) return $preview;
        return hash_equals( $preview['review_token'], $token ) ? $preview : $this->preview_conflict();
    }

    private function normalize_review_snapshot( array $snapshot ) {
        // Assessment content is identified by its assessment, revision number
        // and checksum; the auto-increment allocation is not reviewed content.
        if ( isset( $snapshot['learning_operations']['assessments'] ) ) {
            foreach ( $snapshot['learning_operations']['assessments'] as &$row ) unset( $row['assessment_revision_id'] );
            unset( $row );
        }
        if ( isset( $snapshot['learning_operations']['placements'] ) ) {
            foreach ( $snapshot['learning_operations']['placements'] as &$row ) {
                // The execution checksum includes the allocated revision id.
                // Recompute only this review copy from normalized content.
                unset( $row['assessment_revision_id'], $row['checksum'] );
                $row = $this->normalize_preview_value( $row );
                $row['checksum'] = hash( 'sha256', wp_json_encode( $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
            }
            unset( $row );
        }
        // Execution options describe an old published request, not its content.
        unset( $snapshot['publication_options'] );
        return $this->normalize_preview_value( $snapshot );
    }

    private function normalize_preview_value( $value ) {
        if ( ! is_array( $value ) ) return $value;
        $skip = [ 'created_at', 'updated_at', 'published_at', 'content_revision', 'published_revision_id', 'sync_state', 'publication_state' ];
        $result = [];
        foreach ( $value as $key => $child ) {
            if ( is_string( $key ) && in_array( $key, $skip, true ) ) continue;
            if ( is_string( $key ) && ! is_array( $child ) ) {
                if ( in_array( $key, [ 'id', 'course_id', 'parent_id', 'entity_id', 'sort_order', 'position', 'duration_minutes', 'library_item_id', 'library_version_id', 'calendar_event_id', 'source_id', 'source_sub_id', 'instructor_id', 'image_id', 'video_id', 'working_group_id', 'image_attachment_id', 'catalogue_image_attachment_id' ], true )
                    && is_string( $child ) && preg_match( '/^(?:0|[1-9][0-9]*)$/D', $child ) ) $child = (int) $child;
                if ( in_array( $key, [ 'image_position_x', 'image_position_y', 'catalogue_image_position_x', 'catalogue_image_position_y' ], true )
                    && ( is_int( $child ) || is_float( $child ) || ( is_string( $child ) && preg_match( '/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $child ) ) ) ) $child = (float) $child;
                if ( in_array( $key, [ 'is_default', 'is_stale', 'requires_enrollment', 'publish_to_calendar', 'show_in_library', 'all_day', 'login_not_required', 'requires_registration', 'enabled', 'required' ], true )
                    && ( is_bool( $child ) || 0 === $child || 1 === $child || '0' === $child || '1' === $child ) ) $child = (bool) $child;
            }
            $identity = $key;
            if ( is_int( $key ) && is_array( $child ) ) {
                if ( ! empty( $child['id'] ) ) $identity = 'id:' . (int) $child['id'];
                elseif ( isset( $child['language'] ) || isset( $child['language_code'] ) ) $identity = 'language:' . (string) ( $child['language'] ?? $child['language_code'] );
            }
            $result[$identity] = $this->normalize_preview_value( $child );
        }
        ksort( $result, SORT_NATURAL );
        return $result;
    }

    /**
     * Field-level and text-level differences between the published and candidate snapshots.
     *
     * @return array{0: array, 1: array} Changes and unchanged counts by section.
     */
    private function diff_preview_snapshots( array $published, array $candidate, $include_values ) {
        $changes = [ 'media' => [], 'text' => [], 'localization_workflow' => [], 'other' => [] ];
        $unchanged = [ 'media' => 0, 'text' => 0, 'localization_workflow' => 0, 'other' => 0 ];
        $before = $this->normalize_preview_value( $published );
        $after = $this->normalize_preview_value( $candidate );
        // Texts are compared by identity below, never as generic field paths.
        unset( $before['structure'], $after['structure'] );
        $this->diff_preview_values( $before, $after, '', $changes, $unchanged, (bool) $include_values );
        $texts = $this->diff_preview_texts( $published, $candidate );
        if ( null !== $texts ) {
            $changes['texts'] = $texts['changes'];
            $unchanged['texts'] = $texts['unchanged'];
        }
        $sections = $this->diff_preview_sections( $published, $candidate );
        if ( null !== $sections ) {
            $changes['sections'] = $sections['changes'];
            $unchanged['sections'] = $sections['unchanged'];
            $changes['no_meeting'] = $sections['no_meeting'];
            $unchanged['no_meeting'] = $sections['no_meeting_unchanged'];
            if ( isset( $sections['available_at'] ) ) {
                $changes['available_at'] = $sections['available_at'];
                $unchanged['available_at'] = $sections['available_at_unchanged'];
            }
        }
        return [ $changes, $unchanged ];
    }

    /**
     * Compare the native sections and "no live meeting" set of two snapshots.
     *
     * A section left out of the generic structure diff is named here, so a
     * heading change no longer moves the review token while `changes` is silent.
     * `change` is added, removed, renamed, regrouped or described; the first
     * difference in that order wins, and `before`/`after` carry the summary.
     *
     * @param array $published Published snapshot.
     * @param array $candidate Candidate snapshot.
     * @return array{changes:array,unchanged:int,no_meeting:array,no_meeting_unchanged:int}|null Null when neither snapshot has sections or marks.
     */
    private function diff_preview_sections( array $published, array $candidate ) {
        $has_before = is_array( $published['structure']['sections'] ?? null ) || is_array( $published['structure']['no_meeting'] ?? null ) || is_array( $published['structure']['available_at'] ?? null );
        $has_after = is_array( $candidate['structure']['sections'] ?? null ) || is_array( $candidate['structure']['no_meeting'] ?? null ) || is_array( $candidate['structure']['available_at'] ?? null );
        if ( ! $has_before && ! $has_after ) return null;
        $index = static function ( $snapshot ) {
            $sections = [];
            foreach ( (array) ( $snapshot['structure']['sections'] ?? [] ) as $section ) {
                if ( is_array( $section ) && (int) ( $section['id'] ?? 0 ) > 0 ) $sections[(int) $section['id']] = $section;
            }
            ksort( $sections );
            return $sections;
        };
        $summary = static function ( $section ) {
            return null === $section ? null : [
                'title' => (string) ( $section['title'] ?? '' ),
                'description' => (string) ( $section['description'] ?? '' ),
                'unit_ids' => array_values( array_map( 'intval', (array) ( $section['unit_ids'] ?? [] ) ) ),
            ];
        };
        $translations = static function ( $section ) {
            $list = [];
            foreach ( (array) ( $section['translations'] ?? [] ) as $row ) {
                if ( ! is_array( $row ) ) continue;
                $language = str_replace( '_', '-', strtolower( (string) ( $row['language'] ?? '' ) ) );
                if ( '' === $language ) continue;
                $list[ $language ] = [
                    'language' => $language,
                    'title' => (string) ( $row['title'] ?? '' ),
                    'description' => (string) ( $row['description'] ?? '' ),
                ];
            }
            ksort( $list );
            return $list;
        };
        $old = $index( $published );
        $new = $index( $candidate );
        $changes = [];
        $unchanged = 0;
        foreach ( array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) ) as $id ) {
            $was = $old[$id] ?? null;
            $now = $new[$id] ?? null;
            $changed_languages = [];
            if ( null === $was ) $kind = 'added';
            elseif ( null === $now ) $kind = 'removed';
            elseif ( (string) ( $was['title'] ?? '' ) !== (string) ( $now['title'] ?? '' ) ) $kind = 'renamed';
            elseif ( array_values( array_map( 'intval', (array) ( $was['unit_ids'] ?? [] ) ) ) !== array_values( array_map( 'intval', (array) ( $now['unit_ids'] ?? [] ) ) ) ) $kind = 'regrouped';
            elseif ( (string) ( $was['description'] ?? '' ) !== (string) ( $now['description'] ?? '' ) ) $kind = 'described';
            elseif ( $translations( $was ) !== $translations( $now ) ) {
                // A heading translation moved the review token, so name it.
                $kind    = 'translated';
                $before  = $translations( $was );
                $after   = $translations( $now );
                foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $language ) {
                    if ( ( $before[ $language ] ?? null ) !== ( $after[ $language ] ?? null ) ) $changed_languages[] = $language;
                }
            } else { ++$unchanged; continue; }
            $section = $now ?? $was;
            $entry   = [
                'section_id' => (int) $id,
                'title' => (string) ( $section['title'] ?? '' ),
                'change' => $kind,
                'path' => 'structure.sections.id:' . (int) $id,
                'before' => $summary( $was ),
                'after' => $summary( $now ),
            ];
            if ( 'translated' === $kind ) {
                $entry['before']['languages'] = $changed_languages;
                $entry['after']['languages']  = $changed_languages;
            }
            $changes[] = $entry;
        }
        $was_marked = array_values( array_map( 'intval', (array) ( $published['structure']['no_meeting'] ?? [] ) ) );
        $now_marked = array_values( array_map( 'intval', (array) ( $candidate['structure']['no_meeting'] ?? [] ) ) );
        $marks = [];
        foreach ( array_diff( $now_marked, $was_marked ) as $unit_id ) {
            $marks[] = [ 'syllabus_id' => (int) $unit_id, 'change' => 'added' ];
        }
        foreach ( array_diff( $was_marked, $now_marked ) as $unit_id ) {
            $marks[] = [ 'syllabus_id' => (int) $unit_id, 'change' => 'removed' ];
        }
        $result = [
            'changes' => $changes,
            'unchanged' => $unchanged,
            'no_meeting' => $marks,
            'no_meeting_unchanged' => count( array_intersect( $now_marked, $was_marked ) ),
        ];
        // Release dates move the review token like every structure change, so
        // name them here too: added, removed or changed per unit.
        $dates_index = static function ( $snapshot ) {
            $dates = [];
            foreach ( (array) ( $snapshot['structure']['available_at'] ?? [] ) as $entry ) {
                if ( is_array( $entry ) && (int) ( $entry['syllabus_id'] ?? 0 ) > 0 ) {
                    $dates[(int) $entry['syllabus_id']] = (string) ( $entry['at'] ?? '' );
                }
            }
            ksort( $dates );
            return $dates;
        };
        $was_dates = $dates_index( $published );
        $now_dates = $dates_index( $candidate );
        if ( $was_dates || $now_dates ) {
            $date_changes = [];
            $date_unchanged = 0;
            foreach ( array_unique( array_merge( array_keys( $was_dates ), array_keys( $now_dates ) ) ) as $unit_id ) {
                $was_at = $was_dates[$unit_id] ?? null;
                $now_at = $now_dates[$unit_id] ?? null;
                if ( $was_at === $now_at ) { ++$date_unchanged; continue; }
                $date_changes[] = [
                    'syllabus_id' => (int) $unit_id,
                    'change' => null === $was_at ? 'added' : ( null === $now_at ? 'removed' : 'changed' ),
                    'path' => 'structure.available_at.syllabus_id:' . (int) $unit_id,
                    'before' => null === $was_at ? null : [ 'at' => $was_at ],
                    'after' => null === $now_at ? null : [ 'at' => $now_at ],
                ];
            }
            $result['available_at'] = $date_changes;
            $result['available_at_unchanged'] = $date_unchanged;
        }
        return $result;
    }

    /**
     * Compare the native texts of two snapshots by page id.
     *
     * Each entry carries `path` and `before`/`after` summaries (null on the side
     * where the text does not exist) so that consumers written for generic field
     * changes keep working; `change` is added: added, removed, changed (body),
     * renamed (title only) or moved (unit or position only).
     *
     * @param array $published Published snapshot.
     * @param array $candidate Candidate snapshot.
     * @return array{changes: array, unchanged: int}|null Null when neither snapshot has texts.
     */
    private function diff_preview_texts( array $published, array $candidate ) {
        $has_before = is_array( $published['structure']['pages'] ?? null );
        $has_after = is_array( $candidate['structure']['pages'] ?? null );
        if ( ! $has_before && ! $has_after ) return null;
        $index = static function ( $snapshot ) {
            $pages = [];
            foreach ( (array) ( $snapshot['structure']['pages'] ?? [] ) as $page ) {
                if ( is_array( $page ) && (int) ( $page['id'] ?? 0 ) > 0 ) $pages[(int) $page['id']] = $page;
            }
            ksort( $pages );
            return $pages;
        };
        $old = $index( $published );
        $new = $index( $candidate );
        $summary = static function ( $page ) {
            return null === $page ? null : [
                'body_hash' => (string) ( $page['body_hash'] ?? '' ),
                'syllabus_id' => (int) ( $page['syllabus_id'] ?? 0 ),
                'sort_order' => (int) ( $page['sort_order'] ?? 0 ),
            ];
        };
        $changes = [];
        $unchanged = 0;
        foreach ( array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) ) as $id ) {
            $was = $old[$id] ?? null;
            $now = $new[$id] ?? null;
            if ( null === $was ) $kind = 'added';
            elseif ( null === $now ) $kind = 'removed';
            elseif ( (string) ( $was['body_hash'] ?? '' ) !== (string) ( $now['body_hash'] ?? '' ) ) $kind = 'changed';
            elseif ( (string) ( $was['title'] ?? '' ) !== (string) ( $now['title'] ?? '' ) ) $kind = 'renamed';
            elseif ( (int) ( $was['syllabus_id'] ?? 0 ) !== (int) ( $now['syllabus_id'] ?? 0 ) || (int) ( $was['sort_order'] ?? 0 ) !== (int) ( $now['sort_order'] ?? 0 ) ) $kind = 'moved';
            else { ++$unchanged; continue; }
            $page = $now ?? $was;
            $changes[] = [
                'page_id' => (int) $id,
                'title' => (string) ( $page['title'] ?? '' ),
                'change' => $kind,
                'word_count' => (int) ( $page['word_count'] ?? 0 ),
                'path' => 'structure.pages.id:' . (int) $id,
                'before' => $summary( $was ),
                'after' => $summary( $now ),
            ];
        }
        return [ 'changes' => $changes, 'unchanged' => $unchanged ];
    }

    private function diff_preview_values( $before, $after, $path, &$changes, &$unchanged, $include_values ) {
        if ( is_array( $before ) || is_array( $after ) ) {
            $before = is_array( $before ) ? $before : [];
            $after = is_array( $after ) ? $after : [];
            foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $key ) {
                $next = '' === $path ? (string) $key : $path . '.' . $key;
                $this->diff_preview_values( $before[$key] ?? null, $after[$key] ?? null, $next, $changes, $unchanged, $include_values );
            }
            return;
        }
        $section = 0 === strpos( $path, 'media_tracks.' ) ? 'media' : ( 0 === strpos( $path, 'localizations.' ) || 0 === strpos( $path, 'languages.' ) || 0 === strpos( $path, 'translation_workflow.' ) ? 'localization_workflow' : 'other' );
        $field = substr( $path, (int) strrpos( '.' . $path, '.' ) );
        $is_text = in_array( $field, [ 'title', 'custom_title', 'description' ], true );
        if ( $is_text ) $section = 'text';
        if ( $before === $after ) { ++$unchanged[$section]; return; }
        // A published copy may hold a biography its owner has hidden since: report the change, never the text.
        $is_biography = 'bio' === $field;
        $format = static function ( $value ) use ( $is_text, $is_biography, $include_values ) {
            if ( ! $is_text && ! $is_biography && ! is_array( $value ) && strlen( (string) $value ) <= 256 ) return $value;
            $encoded = is_string( $value ) ? $value : wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
            $result = [ 'sha256' => hash( 'sha256', (string) $encoded ), 'bytes' => strlen( (string) $encoded ) ];
            if ( $is_text && $include_values ) $result['value'] = $value;
            return $result;
        };
        $changes[$section][] = [ 'path' => $path, 'before' => $format( $before ), 'after' => $format( $after ) ];
    }

    /** Retained immutable history for publisher comparison/compensation only. */
    /** Revision id of the last release (0 when none), read with the same rule as get_last_published_snapshot(). */
    private function get_last_published_revision_id( $course_id ) {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT r.id FROM {$wpdb->prefix}iarf_lms_courses c INNER JOIN {$wpdb->prefix}iarf_lms_course_revisions r ON r.id = c.published_revision_id WHERE c.id = %d AND r.revision_state = 'published'",
            $course_id
        ) );
    }

    public function get_last_published_snapshot( $course_id ) {
        return $this->load_published_snapshot( $course_id, false );
    }

    private function load_published_snapshot( $course_id, $require_active_course ) {
        return ( new IARF_LMS_Published_Snapshot_Reader() )->get( $course_id, $require_active_course );
    }

	/**
	 * Read one plain owned course or revision with exact echoed identity.
	 *
	 * @param object             $database Bound connection.
	 * @param string             $suffix Finite courses or course_revisions suffix.
	 * @param array<string, int> $identity Exact lookup identity.
	 * @param string             $family Finite producer family.
	 * @return array<string, mixed>|WP_Error|null Verified complete row, clean absence, or failure.
	 */
	private function publication_owned_row( $database, string $suffix, array $identity, string $family ) {
		global $wpdb;
		if ( $wpdb !== $database || true !== ( new IARF_Database_Transaction_Control( $database ) )->transaction_state() ) {
			return $this->publication_persistence_error( $family );
		}
		$conditions = array();
		$arguments  = array( $database->prefix . 'iarf_lms_' . $suffix );
		foreach ( $identity as $field => $value ) {
			$conditions[] = $field . ' = %d';
			$arguments[]  = $value;
		}
		$sql                  = 'SELECT * FROM %i WHERE ' . implode( ' AND ', $conditions ) . ' LIMIT 1 FOR UPDATE';
		$database->last_error = '';
		$prepared             = $database->prepare( $sql, $arguments );
		if ( ! is_string( $prepared ) || '' === $prepared || '' !== $database->last_error ) {
			return $this->publication_persistence_error( $family );
		}
		$database->last_error = '';
		$row                  = $database->get_row( $prepared, ARRAY_A );
		if ( '' !== $database->last_error || ! in_array( $database->num_rows ?? null, array( 0, 1 ), true ) ) {
			return $this->publication_persistence_error( $family );
		}
		if ( null === $row && 0 === $database->num_rows ) {
			return null;
		}
		if ( ! is_array( $row ) || 1 !== $database->num_rows ) {
			return $this->publication_persistence_error( $family );
		}
		foreach ( $row as $field => $value ) {
			if ( ! is_string( $field ) || ( null !== $value && ! is_string( $value ) && ! is_int( $value ) ) ) {
				return $this->publication_persistence_error( $family );
			}
		}
		$integers = 'sync_jobs' === $suffix ? array( 'id', 'course_id', 'revision_id' ) : ( 'courses' === $suffix ? array( 'id', 'content_revision', 'published_revision_id', 'manager_user_id', 'instructor_id' ) : array( 'id', 'course_id', 'content_revision', 'author_user_id' ) );
		$strings  = 'sync_jobs' === $suffix ? array( 'job_type', 'job_status', 'lease_token' ) : ( 'courses' === $suffix ? array( 'status', 'publication_state', 'sync_state' ) : array( 'revision_state', 'payload', 'checksum', 'failure_code', 'created_at' ) );
		foreach ( $integers as $field ) {
			if ( null === $this->publication_integer( $row[ $field ] ?? null ) || ( 'id' === $field && $this->publication_integer( $row[ $field ] ) < 1 ) ) {
				return $this->publication_persistence_error( $family );
			}
		}
		if ( 'courses' === $suffix ) {
			foreach ( array( 'show_in_library', 'library_item_id' ) as $field ) {
				if ( ! array_key_exists( $field, $row ) || ( null !== $row[ $field ] && null === $this->publication_integer( $row[ $field ] ) ) ) {
					return $this->publication_persistence_error( $family );
				}
			}
		}
		foreach ( $strings as $field ) {
			if ( ! isset( $row[ $field ] ) || ! is_string( $row[ $field ] ) ) {
				return $this->publication_persistence_error( $family );
			}
		}
		if ( 'course_revisions' === $suffix && ( ! array_key_exists( 'failure_message', $row ) || ! array_key_exists( 'published_at', $row ) ) ) {
			return $this->publication_persistence_error( $family );
		}
		foreach ( $identity as $field => $value ) {
			if ( $value !== $this->publication_integer( $row[ $field ] ?? null ) ) {
				return $this->publication_persistence_error( $family );
			}
		}
		return $row;
	}

	/**
	 * Check the pointer/state compare-and-set and its exact current readback.
	 *
	 * @param object                    $database Bound connection.
	 * @param array<string, int|string> $data Exact mutation.
	 * @param array<string, int|string> $where Exact compare-and-set.
	 * @param array<string, int|string> $expected Exact current course proof.
	 * @param string                    $family Finite producer family.
	 * @return true|WP_Error Verified write or finite failure.
	 */
	private function publication_update_course( $database, array $data, array $where, array $expected, string $family ) {
		global $wpdb;
		if ( $wpdb !== $database || true !== ( new IARF_Database_Transaction_Control( $database ) )->transaction_state() ) {
			return $this->publication_persistence_error( $family );
		}
		$database->last_error = '';
		$data                += array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) );
		$updated              = $database->update( $database->prefix . 'iarf_lms_courses', $data, $where );
		if ( 1 !== $updated || '' !== $database->last_error ) {
			return $this->publication_persistence_error( $family );
		}
		$row = $this->publication_owned_row( $database, 'courses', array( 'id' => (int) $expected['id'] ), $family );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( null === $row ) {
			return $this->publication_persistence_error( $family );
		}
		foreach ( $expected as $field => $value ) {
			$observed = is_int( $value ) ? $this->publication_integer( $row[ $field ] ?? null ) : ( $row[ $field ] ?? null );
			if ( $value !== $observed ) {
				return $this->publication_persistence_error( $family );
			}
		}
		return true;
	}

	/**
	 * Preserve a finite refusal only after the owned active rollback is proven.
	 *
	 * @param object                                $database Original bound connection.
	 * @param IARF_LMS_Course_Lifecycle_Transaction $transaction Owned transaction.
	 * @param WP_Error                              $failure Original finite refusal.
	 * @param string                                $family Finite producer family.
	 * @return WP_Error Original refusal or unknown rollback outcome.
	 */
	private function publication_abort( $database, IARF_LMS_Course_Lifecycle_Transaction $transaction, WP_Error $failure, string $family ): WP_Error {
		if ( true === ( new IARF_Database_Transaction_Control( $database ) )->transaction_state() && true === $transaction->rollback() ) {
			return $failure;
		}
		return new WP_Error(
			$family . '_rollback_failed',
			'Could not verify the publication persistence rollback.',
			array(
				'status'                  => 503,
				'retryable'               => false,
				'outcome'                 => 'unknown',
				'reconciliation_required' => true,
				'original_error'          => $failure->get_error_code(),
			)
		);
	}

	/**
	 * Contain a failed or unacknowledged completion without compensating it.
	 *
	 * @param string $family Finite producer family.
	 * @return WP_Error Fixed unknown outcome.
	 */
	private function publication_completion_error( string $family ): WP_Error {
		$messages = array(
			'publication_cancellation'        => 'Publication cancellation completion could not be verified. Reconciliation is required.',
			'publication_promotion'           => 'Publication promotion completion could not be verified. Reconciliation is required.',
			'publication_candidate_preflight' => 'Publication candidate completion could not be verified. Reconciliation is required.',
		);
		$message  = $messages[ $family ] ?? ( 'baseline_revision' === $family ? 'The baseline publication revision could not be committed.' : 'Publication request could not be committed.' );
		return new WP_Error(
			$family . '_failed',
			$message,
			array(
				'status'                  => 503,
				'retryable'               => false,
				'outcome'                 => 'unknown',
				'reconciliation_required' => true,
			)
		);
	}

	/**
	 * Return the fixed finite producer failure without diagnostic disclosure.
	 *
	 * @param string $family Finite producer family.
	 * @return WP_Error Fixed persistence failure.
	 */
	private function publication_persistence_error( string $family ): WP_Error {
		$messages = array(
			'publication_cancellation'        => 'Publication cancellation could not be completed.',
			'publication_promotion'           => 'Publication promotion could not be completed.',
			'publication_candidate_preflight' => 'Publication candidate could not be checked.',
		);
		$message  = $messages[ $family ] ?? ( 'baseline_revision' === $family ? 'The baseline publication revision could not be saved.' : 'Publication request could not be saved.' );
		$data     = 'publication_candidate_preflight' === $family ? array(
			'status'    => 503,
			'retryable' => true,
		) : array( 'status' => 500 );
		return new WP_Error( $family . '_failed', $message, $data );
	}

	/**
	 * Accept only canonical nonnegative native integer scalars.
	 *
	 * @param mixed $value Native scalar.
	 * @return int|null Canonical integer or malformed evidence.
	 */
	private function publication_integer( $value ): ?int {
		if ( is_int( $value ) && $value >= 0 ) {
			return $value;
		}
		if ( is_string( $value ) && preg_match( '/^(?:0|[1-9][0-9]*)$/D', $value ) && (string) (int) $value === $value ) {
			return (int) $value;
		}
		return null;
	}

    /**
     * Select the earliest unfinished required job for a current failed
     * request. Optional caption_cleanup and caption_sync_deferred never
     * select recovery and never block it. Returns ['job' => $job] to retry,
     * ['job' => $job, 'wait' => true] when the caller should poll the fresh
     * status instead of requeueing, or WP_Error when there is genuinely no
     * required recovery job.
     */
    private function find_publish_recovery_job( $course_id, $revision_id ) {
        global $wpdb;
        $course_id = (int) $course_id;
        $revision_id = (int) $revision_id;
        if ( $course_id < 1 || $revision_id < 1 ) {
            return new WP_Error( 'publication_retry_required', 'This content revision already has a failed or superseded publication request. Inspect its jobs and retry the failed job, or save a new revision.', [
                'status' => 409,
                'revision_id' => $revision_id,
            ] );
        }
        $jobs = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, job_type, job_order, job_status, next_attempt_at
             FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE revision_id = %d ORDER BY job_order ASC, id ASC",
            $revision_id
        ), ARRAY_A );
        if ( ! is_array( $jobs ) ) $jobs = [];
        $required = [];
        foreach ( $jobs as $job ) {
            $job = (array) $job;
            $type = (string) ( $job['job_type'] ?? '' );
            if ( 'caption_cleanup' === $type || self::DEFERRED_CAPTION_JOB_TYPE === $type ) continue;
            $required[] = $job;
        }
        if ( ! $required ) {
            return new WP_Error( 'publication_retry_required', 'This content revision already has a failed or superseded publication request. Inspect its jobs and retry the failed job, or save a new revision.', [
                'status' => 409,
                'revision_id' => $revision_id,
            ] );
        }
        foreach ( $required as $job ) {
            if ( 'succeeded' === (string) ( $job['job_status'] ?? '' ) ) continue;
            $status = (string) ( $job['job_status'] ?? '' );
            // An earlier queued/running/cancelled step owns recovery. Never
            // skip it to retry a later failed job.
            if ( in_array( $status, [ 'queued', 'running' ], true ) ) {
                return [ 'job' => $job, 'wait' => true ];
            }
            if ( 'cancelled' === $status ) {
                return new WP_Error( 'publication_retry_required', 'This content revision already has a failed or superseded publication request. Inspect its jobs and retry the failed job, or save a new revision.', [
                    'status' => 409,
                    'revision_id' => $revision_id,
                ] );
            }
            if ( in_array( $status, [ 'failed', 'dead_letter' ], true ) ) {
                // A failed job still in provider-directed cooldown stays on
                // its schedule; Publish polls instead of forking the timer.
                if ( 'failed' === $status && ! empty( $job['next_attempt_at'] ) ) {
                    $due = strtotime( (string) $job['next_attempt_at'] . ' UTC' );
                    if ( $due && $due > time() ) {
                        return [ 'job' => $job, 'wait' => true ];
                    }
                }
                return [ 'job' => $job ];
            }
            return new WP_Error( 'publication_retry_required', 'This content revision already has a failed or superseded publication request. Inspect its jobs and retry the failed job, or save a new revision.', [
                'status' => 409,
                'revision_id' => $revision_id,
            ] );
        }
        return new WP_Error( 'publication_retry_required', 'This content revision already has a failed or superseded publication request. Inspect its jobs and retry the failed job, or save a new revision.', [
            'status' => 409,
            'revision_id' => $revision_id,
        ] );
    }

    public function retry_job( $course_id, $job_id ) {
        global $wpdb;
        $course_id = (int) $course_id;
        $job_id = (int) $job_id;
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'sync_job_retry_failed', 'Could not start the publication retry. Please retry.', [ 'status' => 500 ] );
        }
        try {
            $job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE id = %d AND course_id = %d FOR UPDATE", $job_id, $course_id ) );
            if ( ! $job ) throw new DomainException( 'sync_job_not_found|Sync job not found.' );
            // A later step cancelled by fail_revision is not itself the cause
            // and cannot be selected as a shortcut around the failed job.
            if ( ! in_array( $job->job_status, [ 'failed', 'dead_letter' ], true ) ) {
                throw new DomainException( 'sync_job_not_retryable|Only the failed or dead-letter job may be retried.' );
            }
            $revision = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE id = %d AND course_id = %d FOR UPDATE",
                (int) $job->revision_id,
                $course_id
            ) );
            $course = $wpdb->get_row( $wpdb->prepare(
                "SELECT id,content_revision,published_revision_id,status FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d FOR UPDATE",
                $course_id
            ) );
            // The optional post-publication caption sync is retried against
            // the currently published revision, independent of the newer
            // working draft. It never reopens the revision or touches
            // promotion/Zoom/calendar/activity state.
            if ( self::DEFERRED_CAPTION_JOB_TYPE === (string) ( $job->job_type ?? '' ) ) {
                if ( ! $revision || ! $course || 'published' !== (string) $revision->revision_state
                    || (int) $course->published_revision_id !== (int) $revision->id || 'published' !== (string) $course->status ) {
                    throw new DomainException( 'stale_publication_not_retryable|A different revision is published. The optional caption sync for this revision cannot be retried.' );
                }
                // A failed sync with a future due time is in automatic
                // cooldown; the worker owns the next attempt. Manual retry
                // before the cooldown lapses would fork the schedule.
                if ( 'failed' === (string) $job->job_status && ! empty( $job->next_attempt_at ) ) {
                    $due = strtotime( (string) $job->next_attempt_at . ' UTC' );
                    if ( $due && $due > time() ) {
                        throw new DomainException( 'sync_job_cooling_down|The caption sync is waiting for its scheduled attempt. Retry after ' . gmdate( 'c', $due ) . '.' );
                    }
                }
                $now = current_time( 'mysql', true );
                if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_sync_jobs', [
                    'job_status' => 'queued', 'attempts' => 0, 'last_error' => null,
                    'next_attempt_at' => $now, 'locked_at' => null, 'lease_token' => null, 'started_at' => null,
                    'completed_at' => null, 'duration_ms' => 0,
                    'updated_at' => $now,
                ], [ 'id' => $job_id, 'course_id' => $course_id ] ) ) {
                    throw new RuntimeException( 'Could not queue the caption sync job.' );
                }
                if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the caption sync retry.' );
                $this->schedule_job( $job_id, 0, true );
                return $this->publication_status( $course_id, (int) $job->revision_id );
            }
            $current_revision = (int) ( $course->content_revision ?? 0 );
            if ( ! $revision || ! $course || (int) $revision->content_revision !== $current_revision ) {
                throw new DomainException( 'stale_publication_not_retryable|A newer draft superseded this publication. Create a new publication request.' );
            }

            $now = current_time( 'mysql', true );
            $reset = [
                'job_status' => 'queued', 'attempts' => 0, 'last_error' => null,
                'next_attempt_at' => $now, 'locked_at' => null, 'lease_token' => null, 'started_at' => null,
                'completed_at' => null, 'duration_ms' => 0,
                'updated_at' => $now,
            ];
            if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_sync_jobs', $reset, [ 'id' => $job_id, 'course_id' => $course_id ] ) ) {
                throw new RuntimeException( 'Could not queue the failed publication job.' );
            }

            if ( 'caption_cleanup' !== (string) $job->job_type ) {
                if ( ! in_array( (string) $revision->revision_state, [ 'candidate', 'failed' ], true ) ) {
                    throw new DomainException( 'sync_job_not_retryable|This publication revision is no longer retryable.' );
                }
                // fail_revision terminalizes downstream work. Revive only the
                // cancelled continuation of this exact immutable revision; the
                // retried job will schedule it after succeeding.
                $revived = $wpdb->query( $wpdb->prepare(
                    "UPDATE {$wpdb->prefix}iarf_lms_sync_jobs
                     SET job_status = 'queued', attempts = 0, last_error = NULL,
                         next_attempt_at = %s, updated_at = UTC_TIMESTAMP(), locked_at = NULL, lease_token = NULL, started_at = NULL,
                         completed_at = NULL, duration_ms = 0
                     WHERE revision_id = %d AND job_order > %d AND job_status = 'cancelled'",
                    $now,
                    (int) $job->revision_id,
                    (int) $job->job_order
                ) );
                if ( false === $revived ) throw new RuntimeException( 'Could not revive the remaining publication jobs.' );
                if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_course_revisions', [ 'revision_state' => 'candidate', 'failure_code' => '', 'failure_message' => null ], [ 'id' => (int) $job->revision_id, 'course_id' => $course_id ] ) ) {
                    throw new RuntimeException( 'Could not reopen the failed publication revision.' );
                }
                if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_courses', [ 'publication_state' => 'candidate', 'sync_state' => 'queued', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $course_id, 'content_revision' => $current_revision ] ) ) {
                    throw new RuntimeException( 'Could not restore the publication candidate state.' );
                }
            }
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the publication retry.' );
        } catch ( DomainException $error ) {
            $wpdb->query( 'ROLLBACK' );
            [ $code, $message ] = array_pad( explode( '|', $error->getMessage(), 2 ), 2, 'Publication job is not retryable.' );
            $data = [ 'status' => 'sync_job_not_found' === $code ? 404 : 409 ];
            if ( 'stale_publication_not_retryable' === $code ) $data['content_revision'] = isset( $current_revision ) ? $current_revision : 0;
            return new WP_Error( sanitize_key( $code ), $message, $data );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'sync_job_retry_failed', $error->getMessage(), [ 'status' => 500 ] );
        }

        $this->schedule_job( $job_id, 0, true );
        return $this->publication_status( $course_id, (int) $job->revision_id );
    }

    public function process_job( $job_id ) {
        global $wpdb;
		$database = $wpdb;
		$idle = ( new IARF_LMS_Course_Lifecycle_Transaction( $database ) )->require_idle();
		if ( is_wp_error( $idle ) ) {
			// The job cannot run while a course transaction is open or its state is unknown. Schedule it again for a
			// minute later, so the wake-up does not depend on the sweeper.
			$this->schedule_job( (int) $job_id, 60 );
			return;
		}
		if ( $wpdb !== $database ) return;
        $job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE id = %d", $job_id ) );
        if ( ! $job || in_array( $job->job_status, [ 'succeeded', 'dead_letter', 'cancelled' ], true ) ) return;
        $revision = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE id = %d", $job->revision_id ) );
        $course = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $job->course_id ) );
        if ( ! $revision || ! $course ) {
            $lease_token = $this->claim_job( $job, false );
            if ( ! is_string( $lease_token ) ) return;
            $this->terminalize_job(
                $job_id,
                ! $course ? 'Course was deleted before this job could run.' : 'Publication revision no longer exists.',
                $lease_token
            );
            return;
        }
        if ( self::DEFERRED_CAPTION_JOB_TYPE === (string) ( $job->job_type ?? '' ) ) {
            $this->process_deferred_caption_sync( $job, $course, $revision );
            return;
        }
        // Action Scheduler and system cron run without a logged-in WordPress
        // user. Internal REST integrations must execute as the manager who
        // created the immutable publication request, otherwise their normal
        // capability checks reject every Library/calendar mutation. That goes
        // for undoing a request that failed as much as for carrying it out.
        $previous_user_id = get_current_user_id();
        $actor_user_id = (int) ( $revision->author_user_id ?? 0 );
        if ( $actor_user_id > 0 && function_exists( 'wp_set_current_user' ) ) wp_set_current_user( $actor_user_id );
        try {
            $this->process_revision_job( $job, $course, $revision );
        } finally {
            if ( function_exists( 'wp_set_current_user' ) ) wp_set_current_user( $previous_user_id );
        }
    }

    /** Run, undo or set aside one job of a publication request, as the manager who asked for it. */
    private function process_revision_job( $job, $course, $revision ) {
        global $wpdb;
        $job_id = (int) $job->id;
        // A crash after the publication transaction but before transport
        // acknowledgement is converged by a newly fenced worker.
        $published_promotion = 'published' === $revision->revision_state && 'promote' === $job->job_type;
        $published_cleanup = 'published' === $revision->revision_state && 'caption_cleanup' === $job->job_type;
        if ( $revision->revision_state !== 'candidate' && ! $published_cleanup && ! $published_promotion ) {
            // A delivery may already be present in Action Scheduler when an
            // earlier required job dead-letters or a candidate is superseded.
            // The outbox is authoritative, so converge that stale delivery to
            // a terminal state instead of leaving it rediscoverable forever.
            // A failed job that still owns Zoom or calendar work waits for its due time (see claim_stale_job).
            $lease_token = $this->claim_stale_job( $job );
            if ( null === $lease_token ) return;
            // An undo that ends without a result (a fatal error or a time limit) never reaches the error
            // path, so the attempt limit also applies before the undo runs again.
            if ( $job->attempts > count( self::RETRY_DELAYS ) + 1 ) {
                $this->dead_letter_undo_job( $job, $revision, $lease_token );
                return;
            }
            // Zoom meetings and calendar events this job made are undone before the job is set aside.
            $undone = $this->compensate_revision_integrations( $revision, (int) $job->id, $lease_token );
            if ( is_wp_error( $undone ) ) {
                if ( ! $this->is_job_lease_failure( $undone ) ) $this->retry_or_dead_letter_undo( $job, $revision, $lease_token, $undone );
                return;
            }
            $this->terminalize_job(
                $job_id,
                sprintf( 'Publication revision %d is %s; this job is no longer runnable.', (int) $revision->id, (string) $revision->revision_state ),
                $lease_token
            );
            return;
        }
        if ( ! $published_cleanup && ! $published_promotion && (int) $course->content_revision !== (int) $revision->content_revision ) {
            $lease_token = $this->claim_stale_job( $job );
            if ( null === $lease_token ) return;
            if ( $job->attempts > count( self::RETRY_DELAYS ) + 1 ) {
                $this->dead_letter_undo_job( $job, $revision, $lease_token );
                return;
            }
            $message = 'A newer draft superseded this candidate.';
            $cancelled = $this->cancel_stale_revision( $revision, $message, (int) $job->id, $lease_token );
            if ( is_wp_error( $cancelled ) ) {
                if ( ! $this->is_job_lease_failure( $cancelled ) ) $this->retry_or_dead_letter_undo( $job, $revision, $lease_token, $cancelled );
                return;
            }
            $this->terminalize_job( (int) $job->id, $message, $lease_token );
            return;
        }
        $previous_pending = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE revision_id = %d AND job_order < %d AND job_status <> 'succeeded'",
            $job->revision_id, $job->job_order
        ) );
        if ( $previous_pending ) return;

        // Duplicate transport deliveries must not bypass due times. The
        // atomic claim below repeats this predicate, so an early duplicate
        // neither increments attempts nor reaches provider work.
        if ( in_array( $job->job_status, [ 'queued', 'failed' ], true ) && ! empty( $job->next_attempt_at ) ) {
            $due = strtotime( (string) $job->next_attempt_at . ' UTC' );
            if ( $due && $due > time() + 1 ) {
                // An early wake-up (an earlier request replaced a later one) schedules again for the due time,
                // so the job does not wait for the sweeper.
                $this->schedule_job( (int) $job->id, $due - time() );
                return;
            }
        }

        $lease_token = $this->claim_job( $job, true );
        if ( ! is_string( $lease_token ) ) return;
        $job->lease_token = $lease_token;
        $job->attempts = (int) ( $job->attempts ?? 0 ) + 1;
        $started_at = microtime( true );
        if ( is_wp_error( $this->heartbeat_job_lease( $job_id, $lease_token ) ) ) return;
        // A run that ends in a fatal error or a time limit never reaches the error path below,
        // so the attempt limit is also applied to every claim.
        if ( $job->attempts > count( self::RETRY_DELAYS ) + 1 ) {
            $this->dead_letter_exhausted_job( $job, $revision, $lease_token );
            return;
        }
        $wpdb->update( $wpdb->prefix . 'iarf_lms_courses', [ 'sync_state' => 'running', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => (int) $job->course_id ] );

        $job_error = null;
        try {
            if ( $published_promotion ) {
                $guard = $this->heartbeat_job_lease( $job_id, $lease_token );
                if ( is_wp_error( $guard ) ) return;
                $cleanup = $this->finalize_revision_captions( $course, $revision );
                if ( is_wp_error( $cleanup ) ) {
                    $guard = $this->heartbeat_job_lease( $job_id, $lease_token );
                    if ( is_wp_error( $guard ) ) return;
                    $this->schedule_caption_cleanup_job( $course, $revision, $cleanup->get_error_message() );
                }
                // A worker may have crashed after the promotion transaction
                // committed but before activity transport completed. Re-run
                // the post-commit, revision-idempotent activity convergence.
                $this->sync_promotion_activities( $course, $revision );
                // The same crash window covers the deferred caption sync
                // insert, which runs post-commit. schedule_* is idempotent
                // and never rewrites an existing sync row, so converging it
                // here closes the gap without resurrecting settled state.
                if ( $this->is_deferred_caption_candidate( $course, $revision ) ) {
                    $guard = $this->heartbeat_job_lease( $job_id, $lease_token );
                    if ( is_wp_error( $guard ) ) return;
                    $this->schedule_deferred_caption_sync( $course, $revision );
                }
                $result = true;
            } else {
                $result = $this->execute_job( $job, $course, $revision, $lease_token );
            }
            if ( is_wp_error( $result ) ) {
				if ( 'promote' === $job->job_type && true === ( $result->get_error_data()['reconciliation_required'] ?? false ) ) {
					return;
				}
                if ( $this->is_job_lease_failure( $result ) ) return;
                $job_error = $result;
                throw new RuntimeException( $result->get_error_message() );
            }
            $duration_ms = IARF_LMS_Metrics_Service::elapsed_ms( $started_at );
            $completed = $this->finish_leased_job( $job_id, $lease_token, [
                'job_status' => 'succeeded', 'locked_at' => null, 'lease_token' => null, 'next_attempt_at' => null,
                'last_error' => null, 'completed_at' => current_time( 'mysql', true ), 'duration_ms' => $duration_ms,
            ] );
            if ( ! $completed ) return;
            IARF_LMS_Metrics_Service::record( 'publication_job', $duration_ms, (int) $job->course_id, [ 'job_type' => $job->job_type, 'status' => 'succeeded' ] );
            $next = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE revision_id = %d AND job_order > %d AND job_status = 'queued' ORDER BY job_order ASC, id ASC LIMIT 1",
                $job->revision_id, $job->job_order
            ) );
            if ( $next ) $this->schedule_job( $next, 0 );
        } catch ( Throwable $error ) {
            $duration_ms = IARF_LMS_Metrics_Service::elapsed_ms( $started_at );
            if ( is_wp_error( $this->heartbeat_job_lease( $job_id, $lease_token ) ) ) return;
            if ( $this->terminalize_superseded_running_job( (int) $revision->id, $job_id, $lease_token, $duration_ms ) ) {
                return;
            }
            $attempts = (int) $job->attempts;
            $error_code = $job_error ? (string) $job_error->get_error_code() : 'publication_job_failed';
            $error_data = $this->flatten_provider_error_data( $job_error && is_array( $job_error->get_error_data() ) ? $job_error->get_error_data() : [] );
            $retryable = $this->publication_error_is_retryable( $error_code, $error_data );
            $last_error = '[' . $error_code . '] ' . $error->getMessage();
            // A daily provider-quota pause is not an ordinary retry: wait
            // until reset+cushion without destructive compensation and
            // without dead-lettering before the reset. Bounded distinct
            // reset cycles end in a visible actionable failure.
            $quota = $this->quota_pause_plan( $job, $error_code, $error_data );
            if ( is_array( $quota ) && $retryable ) {
                if ( ! empty( $quota['exhausted'] ) ) {
                    // Terminal quota failure must fail the revision while
                    // this worker still owns the lease: finishing the job
                    // first would clear the fence and fail_revision() would
                    // always lose it. Staged caption drafts are retained
                    // rather than destructively compensated so a later
                    // manual retry (after quota restores) can resume them.
                    if ( 'caption_cleanup' !== $job->job_type ) {
                        $failed = $this->fail_revision( $revision, $error_code, $error->getMessage(), $job_id, $lease_token, [ 'skip_caption_compensation' => true ] );
                        if ( is_wp_error( $failed ) ) return;
                    }
                    $saved = $this->finish_leased_job( $job_id, $lease_token, [
                        'job_status' => 'dead_letter', 'locked_at' => null, 'lease_token' => null,
                        'last_error' => $last_error . ' Provider daily quota was exhausted repeatedly; staged captions were retained for resume. Restore quota or retry manually.',
                        'payload' => $quota['payload'],
                        'next_attempt_at' => null,
                        'completed_at' => current_time( 'mysql', true ),
                        'duration_ms' => $duration_ms,
                    ] );
                } else {
                    $saved = $this->finish_leased_job( $job_id, $lease_token, [
                        'job_status' => 'failed', 'locked_at' => null, 'lease_token' => null,
                        'last_error' => $last_error . ' Provider daily quota exhausted; resuming after reset.',
                        'payload' => $quota['payload'],
                        'next_attempt_at' => $quota['next_attempt_at'],
                        'completed_at' => null,
                        'duration_ms' => $duration_ms,
                    ] );
                    if ( ! empty( $saved ) ) $this->schedule_job( $job_id, max( 0, $quota['delay'] ), true );
                }
                if ( ! empty( $saved ) ) IARF_LMS_Metrics_Service::record( 'publication_job', $duration_ms, (int) $job->course_id, [
                    'job_type' => $job->job_type,
                    'status' => ! empty( $quota['exhausted'] ) ? 'dead_letter' : 'failed',
                    'error_code' => $error_code,
                    'retryable' => $retryable,
                ] );
                return;
            }
            // The first attempt plus all five documented retries are allowed.
            if ( ! $retryable || $attempts > count( self::RETRY_DELAYS ) ) {
                if ( 'caption_cleanup' !== $job->job_type ) {
                    $failed = $this->fail_revision( $revision, $error_code, $error->getMessage(), $job_id, $lease_token );
                    if ( is_wp_error( $failed ) ) return;
                }
                $saved = $this->finish_leased_job( $job_id, $lease_token, [
                    'job_status' => 'dead_letter', 'locked_at' => null, 'lease_token' => null,
                    'last_error' => $last_error, 'next_attempt_at' => null,
                    'completed_at' => current_time( 'mysql', true ), 'duration_ms' => $duration_ms,
                ] );
            } else {
                $delay = self::RETRY_DELAYS[min( count( self::RETRY_DELAYS ) - 1, max( 0, $attempts - 1 ) )];
                // A structured provider retry_at (rate/5xx Retry-After,
                // possibly nested under a Library wrapper) always wins over
                // the local backoff so the next attempt waits for the
                // provider-directed instant. The persisted row carries that
                // same future time.
                $directed = $this->provider_directed_retry_delay( $error_data, $delay );
                $next_time = gmdate( 'Y-m-d H:i:s', time() + $directed['delay'] );
                $job_data = [
                    'job_status' => 'failed', 'locked_at' => null, 'lease_token' => null,
                    'last_error' => $last_error, 'next_attempt_at' => $next_time, 'duration_ms' => $duration_ms,
                ];
                if ( $directed['retry_at'] > 0 ) {
                    $job_data['payload'] = $this->merge_provider_retry_status( $job, $error_code, $error_data, $directed );
                }
                $saved = $this->finish_leased_job( $job_id, $lease_token, $job_data );
                if ( $saved ) $this->schedule_job( $job_id, $directed['delay'], true );
            }
            if ( ! empty( $saved ) ) IARF_LMS_Metrics_Service::record( 'publication_job', $duration_ms, (int) $job->course_id, [
                'job_type' => $job->job_type,
                'status' => ( ! $retryable || $attempts > count( self::RETRY_DELAYS ) ) ? 'dead_letter' : 'failed',
                'error_code' => $error_code,
                'retryable' => $retryable,
            ] );
        }
    }

    private function publication_error_is_retryable( $code, $data = [] ) {
        if ( array_key_exists( 'retryable', (array) $data ) ) return (bool) $data['retryable'];
        return ! in_array( (string) $code, [
            'zoom_auth_required',
            'zoom_defer_unsafe',
            'zoom_start_time_required',
            'zoom_not_created_for_past_session',
            'calendar_start_required',
            'calendar_sessions_required',
            'derived_media_delivery_url',
            'unbound_target_subtitle_candidate',
            'stale_target_subtitle_candidate',
            'publication_snapshot_checksum_mismatch',
            'publication_snapshot_invalid',
            'publication_snapshot_course_mismatch',
            'publication_candidate_stale',
			'library_youtube_conversion_required',
        ], true );
    }

    private function execute_job( $job, $course, $revision, $lease_token ) {
        switch ( $job->job_type ) {
            case 'library_stage':
                $guard = $this->heartbeat_job_lease( (int) $job->id, $lease_token );
                if ( is_wp_error( $guard ) ) return $guard;
                return $this->stage_library_projection( $course, $revision );
            case 'media_validate':
                return $this->validate_delivery_requirements( (int) $course->id, $revision );
            case 'caption_publish':
                $guard = $this->heartbeat_job_lease( (int) $job->id, $lease_token );
                if ( is_wp_error( $guard ) ) return $guard;
                return $this->publish_staged_captions( $course, $revision );
            case 'calendar_zoom':
                $snapshot = $this->decode_revision_snapshot( $revision );
                return is_wp_error( $snapshot )
                    ? $snapshot
                    : ( new IARF_Course_Service() )->validate_publication_integrations(
                        (int) $course->id,
                        $snapshot,
                        $snapshot['publication_options']['zoom_policy'] ?? 'required'
                    );
            case 'promote':
                return $this->promote_revision( $course, $revision, $job, $lease_token );
            case 'caption_cleanup':
                $guard = $this->heartbeat_job_lease( (int) $job->id, $lease_token );
                if ( is_wp_error( $guard ) ) return $guard;
                return $this->finalize_revision_captions( $course, $revision );
        }
        return new WP_Error( 'unknown_publication_job', 'Unknown publication job type.' );
    }

	/**
	 * Promote a candidate under checked retention and completion ownership.
	 *
	 * @param object $course Canonical current course.
	 * @param object $revision Exact immutable candidate.
	 * @param object $job Exact promote job identity.
	 * @param string $lease_token Exact current worker fence.
	 * @return true|WP_Error Durable completion or finite refusal.
	 * @throws RuntimeException On a precommit internal refusal signal.
	 */
	private function promote_revision( $course, $revision, $job, $lease_token ) {
		global $wpdb;
		$database    = $wpdb;
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $database );
		$idle        = $transaction->require_idle();
		if ( is_wp_error( $idle ) ) {
			return $idle;
		}
		if ( $wpdb !== $database ) {
			return $this->publication_completion_error( 'publication_promotion' );
		}
		if ( null === $this->publication_integer( $course->id ?? null ) || $this->publication_integer( $course->id ) < 1 || null === $this->publication_integer( $revision->id ?? null ) || $this->publication_integer( $revision->id ) < 1 || null === $this->publication_integer( $job->id ?? null ) || $this->publication_integer( $job->id ) < 1 ) {
			return $this->publication_persistence_error( 'publication_promotion' );
		}
		$guard = $this->heartbeat_job_lease( (int) $job->id, $lease_token );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$candidate_snapshot = $this->decode_revision_snapshot( $revision );
		if ( is_wp_error( $candidate_snapshot ) ) {
			return $candidate_snapshot;
		}
		$current = $this->assert_candidate_current( (int) $course->id, $revision, $database );
		if ( is_wp_error( $current ) ) {
			return $current;
		}

		$detached = $this->promotion_detached_proof( $database );
		if ( is_wp_error( $detached ) ) {
			return $detached;
		}
		$previous_snapshot = $this->get_last_published_snapshot( (int) $course->id );
		$course_service    = new IARF_Course_Service();
		$guard             = $this->heartbeat_job_lease( (int) $job->id, $lease_token );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$caption_lease_guard = function () use ( $database, $job, $lease_token ) {
			$detached = $this->promotion_detached_proof( $database );
			if ( is_wp_error( $detached ) ) {
				return $detached;
			}
			return $this->heartbeat_job_lease( (int) $job->id, $lease_token );
		};
		$captions            = $this->activate_revision_captions( $course, $revision, $caption_lease_guard );
		if ( is_wp_error( $captions ) ) {
			if ( $this->is_job_lease_failure( $captions ) ) {
				return $captions;
			}
			$guard = $this->heartbeat_job_lease( (int) $job->id, $lease_token );
			if ( is_wp_error( $guard ) ) {
				return $guard;
			}
			$detached = $this->promotion_detached_proof( $database );
			if ( is_wp_error( $detached ) ) {
				return $detached;
			}
			$this->compensate_revision_captions( $course, $revision );
			return $captions;
		}

		// Provider payloads are built exclusively from the checksummed
		// candidate. A newer draft can race only after the short preflight CAS;
		// the final CAS below then compensates every external mutation.
		$lease_guard = function () use ( $database, $job, $lease_token ) {
			$detached = $this->promotion_detached_proof( $database );
			if ( is_wp_error( $detached ) ) {
				return $detached;
			}
			return $this->heartbeat_job_lease( (int) $job->id, $lease_token );
		};
		$detached    = $this->promotion_detached_proof( $database );
		if ( is_wp_error( $detached ) ) {
			return $detached;
		}
		$integrations = $course_service->reconcile_publication_integrations(
			(int) $course->id,
			$previous_snapshot,
			$candidate_snapshot,
			(int) $job->id,
			$lease_token,
			$lease_guard
		);
		if ( is_wp_error( $integrations ) ) {
			if ( $this->is_job_lease_failure( $integrations ) ) {
				return $integrations;
			}
			$detached = $this->promotion_detached_proof( $database );
			if ( is_wp_error( $detached ) ) {
				return $detached;
			}
			$compensated = $this->compensate_revision_integrations( $revision, (int) $job->id, $lease_token );
			if ( is_wp_error( $compensated ) ) {
				return $compensated;
			}
			$guard = $this->heartbeat_job_lease( (int) $job->id, $lease_token );
			if ( is_wp_error( $guard ) ) {
				return $guard;
			}
			$detached = $this->promotion_detached_proof( $database );
			if ( is_wp_error( $detached ) ) {
				return $detached;
			}
			$this->compensate_revision_captions( $course, $revision );
			return $integrations;
		}

		$detached = $this->promotion_detached_proof( $database );
		if ( is_wp_error( $detached ) ) {
			return $detached;
		}
		$uses_library = $this->promotion_has_library_job( $database, (int) $revision->id );
		if ( is_wp_error( $uses_library ) ) {
			return $this->publication_completion_error( 'publication_promotion' );
		}
		$projection_result    = null;
		$defer_captions       = false;
		$deferred_sync_job_id = 0;
		$failure              = null;
		$commit_attempted     = false;
		$failure              = $this->publication_persistence_error( 'publication_promotion' );
		$guard                = $this->heartbeat_job_lease( (int) $job->id, $lease_token );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		if ( $wpdb !== $database ) {
			return $this->publication_completion_error( 'publication_promotion' );
		}
		$started = $transaction->start( $uses_library ? 'promote_revision_with_library' : 'promote_revision' );
		if ( is_wp_error( $started ) ) {
			if ( true === ( $started->get_error_data()['reconciliation_required'] ?? false ) || $wpdb !== $database || is_wp_error( $transaction->require_idle() ) ) {
				return $this->publication_completion_error( 'publication_promotion' );
			}
			$detached = $this->promotion_detached_proof( $database );
			if ( is_wp_error( $detached ) ) {
				return $detached;
			}
			$compensated = $this->compensate_revision_integrations( $revision, (int) $job->id, $lease_token );
			if ( is_wp_error( $compensated ) ) {
				return $compensated;
			}
			$detached = $this->promotion_detached_proof( $database );
			if ( is_wp_error( $detached ) ) {
				return $detached;
			}
			$this->compensate_revision_captions( $course, $revision );
			return $started;
		}
		try {
			if ( $wpdb !== $database ) {
				throw new RuntimeException();
			}
			$references = ( new IARF_LMS_Publication_Reference_Admission( $database ) )->retain( $candidate_snapshot );
			if ( is_wp_error( $references ) ) {
				$failure = $references;
				throw new RuntimeException();
			}
			$this->promotion_owned_guard( $database );
			$locked_job = $this->publication_owned_row( $database, 'sync_jobs', array( 'id' => (int) $job->id ), 'publication_promotion' );
			if ( is_wp_error( $locked_job ) ) {
				$failure = $locked_job;
				throw new RuntimeException(); }
			if ( null === $locked_job || (int) $course->id !== $this->publication_integer( $locked_job['course_id'] ) || (int) $revision->id !== $this->publication_integer( $locked_job['revision_id'] ) || 'promote' !== $locked_job['job_type'] || 'running' !== $locked_job['job_status'] || $lease_token !== $locked_job['lease_token'] ) {
				$failure = new WP_Error( 'publication_job_lease_lost', 'The publication worker lease expired before promotion.', array( 'status' => 409 ) );
				throw new RuntimeException();
			}
			$locked_course   = $this->publication_owned_row( $database, 'courses', array( 'id' => (int) $course->id ), 'publication_promotion' );
			$locked_revision = $this->publication_owned_row(
				$database,
				'course_revisions',
				array(
					'id'        => (int) $revision->id,
					'course_id' => (int) $course->id,
				),
				'publication_promotion'
			);
			$checked         = $this->promotion_candidate_proof( $database, $locked_course, $locked_revision, $revision );
			if ( is_wp_error( $checked ) ) {
				$failure = $checked;
				throw new RuntimeException(); }
			$locked_course   = (object) $locked_course;
			$locked_revision = (object) $locked_revision;
			$this->promotion_owned_guard( $database );
			$database->last_error = '';
			$integration_mapping  = $course_service->apply_publication_integration_state( (int) $course->id, (array) $integrations );
			$this->promotion_owned_guard( $database, true );
			if ( true !== $integration_mapping ) {
				if ( is_wp_error( $integration_mapping ) ) {
					$failure = $integration_mapping;
				}
				throw new RuntimeException();
			}

			if ( $uses_library ) {
				if ( ! class_exists( 'Free_Library_LMS_Projection_Service' ) ) {
					throw new RuntimeException( 'The Library projection service is unavailable.' );
				}
				// Drive-first deferred candidates commit content/media without
				// marking pending captions active and without provider work.
				// Eligibility is verified automatically; no user checkbox.
				$defer_captions = $this->is_deferred_caption_candidate( $course, $revision );
				$this->promotion_owned_guard( $database );
				$database->last_error = '';
				$projection_service   = new Free_Library_LMS_Projection_Service();
				$projection_result    = $defer_captions
					? $projection_service->promote_projection( (int) $course->id, (int) $revision->id, array( 'defer_captions' => true ) )
					: $projection_service->promote_projection( (int) $course->id, (int) $revision->id );
				$this->promotion_owned_guard( $database, true );
				if ( ! is_array( $projection_result ) ) {
					if ( is_wp_error( $projection_result ) ) {
						$failure = $projection_result;
					}
					throw new RuntimeException();
				}
				$this->promotion_owned_guard( $database );
				$database->last_error = '';
				$mapped               = $this->apply_library_projection_mapping( (int) $course->id, $projection_result );
				$this->promotion_owned_guard( $database, true );
				if ( true !== $mapped ) {
					if ( is_wp_error( $mapped ) ) {
						$failure = $mapped;
					}
					throw new RuntimeException();
				}
			}

			$this->promotion_owned_guard( $database );
			$database->last_error = '';
			$published_snapshot   = $this->finalize_published_snapshot( $locked_revision, $projection_result, (array) $integrations );
			$this->promotion_owned_guard( $database, true );
			if ( is_wp_error( $published_snapshot ) ) {
				$failure = $published_snapshot;
				throw new RuntimeException( $published_snapshot->get_error_message() );
			}
			$payload = wp_json_encode( $published_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( ! is_string( $payload ) ) {
				throw new RuntimeException( 'Could not encode the finalized publication snapshot.' );
			}

			$this->promotion_owned_guard( $database );
			$database->last_error = '';
			$workflow             = $this->publish_snapshot_workflow( (int) $course->id, $published_snapshot );
			$this->promotion_owned_guard( $database, true );
			if ( true !== $workflow ) {
				if ( is_wp_error( $workflow ) ) {
					$failure = $workflow;
				}
				throw new RuntimeException();
			}
			$published_at  = current_time( 'mysql', true );
			$revision_data = array(
				'revision_state' => 'published',
				'payload'        => $payload,
				'checksum'       => hash( 'sha256', $payload ),
				'published_at'   => $published_at,
			);
			$written       = $this->promotion_update_revision( $database, $locked_revision, $revision_data, 'candidate' );
			if ( is_wp_error( $written ) ) {
				$failure = $written;
				throw new RuntimeException(); }
			if ( (int) $locked_course->published_revision_id > 0 ) {
				$previous = $this->publication_owned_row(
					$database,
					'course_revisions',
					array(
						'id'        => (int) $locked_course->published_revision_id,
						'course_id' => (int) $course->id,
					),
					'publication_promotion'
				);
				if ( is_wp_error( $previous ) || null === $previous || ! in_array( $previous['revision_state'], array( 'published', 'superseded' ), true ) ) {
					throw new RuntimeException();
				}
				$written = $this->promotion_update_revision( $database, (object) $previous, array( 'revision_state' => 'superseded' ), $previous['revision_state'] );
				if ( is_wp_error( $written ) ) {
					$failure = $written;
					throw new RuntimeException(); }
			}
			$course_data = array(
				'status'                => 'published',
				'published_revision_id' => (int) $revision->id,
				'publication_state'     => 'published',
				'sync_state'            => 'idle',
			);
			$updated     = $this->publication_update_course(
				$database,
				$course_data,
				array(
					'id'                    => (int) $course->id,
					'content_revision'      => (int) $revision->content_revision,
					'published_revision_id' => (int) $locked_course->published_revision_id,
					'publication_state'     => 'candidate',
				),
				array_merge(
					array(
						'id'               => (int) $course->id,
						'content_revision' => (int) $revision->content_revision,
					),
					$course_data
				),
				'publication_promotion'
			);
			if ( is_wp_error( $updated ) ) {
				$failure = $updated;
				throw new RuntimeException(); }
			// Sessions hidden by a withdrawal come back with their ids and reminders.
			if ( false === IARF_LMS_Course_Publication_Integration_Service::restore_course_sessions( $database, (int) $course->id ) ) {
				$failure = $this->publication_persistence_error( 'publication_promotion' );
				throw new RuntimeException();
			}
			// The optional sync outbox row is part of the publication's
			// durability: a checked insert failure rolls everything back so
			// promotion can never silently succeed without its outbox row.
			// Transport is scheduled only after commit, never inside the
			// transaction.
			if ( ! empty( $defer_captions ) ) {
				$deferred_sync_job_id = ( new IARF_LMS_Publication_Persistence_Store( $database ) )->insert_owned_deferred_caption_sync_job( $course, $revision, 30, self::DEFERRED_CAPTION_JOB_TYPE, self::DEFERRED_CAPTION_JOB_ORDER );
				if ( is_wp_error( $deferred_sync_job_id ) ) {
					$failure = $deferred_sync_job_id;
					throw new RuntimeException( 'Could not queue the deferred caption sync job.' );
				}
			}
			$this->promotion_owned_guard( $database );
			$commit_attempted = true;
			if ( true !== $transaction->commit() || $wpdb !== $database ) {
				return $this->publication_completion_error( 'publication_promotion' );
			}
		} catch ( Throwable $error ) {
			if ( $commit_attempted ) {
				return $this->publication_completion_error( 'publication_promotion' );
			}
			$aborted = $this->publication_abort( $database, $transaction, $failure, 'publication_promotion' );
			if ( $wpdb !== $database ) {
				return $this->publication_completion_error( 'publication_promotion' );
			}
			if ( $aborted !== $failure ) {
				return $aborted;
			}
			if ( $this->is_job_lease_failure( $failure ) ) {
				return $failure;
			}
			$guard = $this->heartbeat_job_lease( (int) $job->id, $lease_token );
			if ( is_wp_error( $guard ) ) {
				return $guard;
			}
			$detached = $this->promotion_detached_proof( $database );
			if ( is_wp_error( $detached ) ) {
				return $detached;
			}
			$compensated = $this->compensate_revision_integrations( $revision, (int) $job->id, $lease_token );
			if ( is_wp_error( $compensated ) ) {
				return $compensated;
			}
			$guard = $this->heartbeat_job_lease( (int) $job->id, $lease_token );
			if ( is_wp_error( $guard ) ) {
				return $guard;
			}
			$detached = $this->promotion_detached_proof( $database );
			if ( is_wp_error( $detached ) ) {
				return $detached;
			}
			$this->compensate_revision_captions( $course, $revision );
			return $failure;
		}

		$guard = $this->heartbeat_job_lease( (int) $job->id, $lease_token );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$cleanup = $this->finalize_revision_captions( $course, $revision );
		if ( is_wp_error( $cleanup ) ) {
			$guard = $this->heartbeat_job_lease( (int) $job->id, $lease_token );
			if ( is_wp_error( $guard ) ) {
				return $guard;
			}
			$this->schedule_caption_cleanup_job( $course, $revision, $cleanup->get_error_message() );
		}

		// Post-commit side effects are deliberately best-effort and cannot roll publication back.
		$this->sync_promotion_activities( $course, $revision, $published_snapshot );
		/** Fires after a new revision of a course has gone live and been committed. */
		do_action( 'iarf_lms_course_revision_published', (int) $course->id, (int) $revision->id );
		if ( class_exists( 'IARF_LMS_Library_Gateway' ) ) IARF_LMS_Library_Gateway::forget_public_author_courses();
		// A newly published revision supersedes any deferred caption sync
		// for an older revision, then queues its own optional sync. The
		// publication itself stays published whatever the sync later does.
		$this->cancel_superseded_caption_sync_jobs( (int) $course->id, (int) $revision->id );
		if ( ! empty( $defer_captions ) && $deferred_sync_job_id > 0 ) {
			$guard = $this->heartbeat_job_lease( (int) $job->id, $lease_token );
			// The outbox row committed with the publication; transport alone
			// is scheduled here. If this worker crashes first, the
			// published_promotion recovery branch and the sweeper converge
			// transport from the durable row.
			if ( is_wp_error( $guard ) ) {
				return $guard;
			}
			$this->schedule_job( $deferred_sync_job_id, 30, true );
		}
		return true;
	}

    /** Converge post-commit activity and reminder effects for normal promotion and recovery. */
    private function sync_promotion_activities( $course, $revision, ?array $published_snapshot = null ) {
        if ( null === $published_snapshot ) {
            $published_snapshot = $this->decode_revision_snapshot( $revision );
            if ( is_wp_error( $published_snapshot ) ) {
                error_log( '[IARF LMS] Could not decode the published snapshot while syncing promotion activity: ' . $published_snapshot->get_error_message() );
                return;
            }
        }
        $previous_snapshot = $this->get_previous_published_snapshot_for_revision( (int) $course->id, (int) $revision->id );
        $policy = IARF_LMS_Publication_Notification_Policy::from_snapshot( $published_snapshot );
        $course_service = new IARF_Course_Service();
        // A withdrawal removes the course's card, so a release from a draft finds no card to update.
        $card_missing = 'draft' === (string) ( $course->status ?? '' ) || null === $previous_snapshot;
        if ( 'suppress' === $policy['announcements'] || ! $card_missing ) {
            $course_service->sync_publication_activity( (int) $course->id, $published_snapshot );
        } else {
            $course_service->resync_publication_activity( (int) $course->id, $published_snapshot );
        }
        if ( 'suppress' !== $policy['announcements'] ) {
            $this->emit_recording_activity( (int) $course->id, (int) $revision->id, $previous_snapshot, $published_snapshot );
        }
        $this->sync_promotion_reminders( (int) $course->id, $previous_snapshot, $published_snapshot, $policy );
    }

    /** Rebuild eligible Calendar reminders when a published policy lifts suppression. */
    private function sync_promotion_reminders( $course_id, $previous_snapshot, $published_snapshot, array $current_policy ) {
        if ( ! is_array( $previous_snapshot ) || ! is_array( $published_snapshot ) ) return;
        $previous_policy = IARF_LMS_Publication_Notification_Policy::from_snapshot( $previous_snapshot );
        if ( 'suppress' !== $previous_policy['reminders'] || 'inherit' !== $current_policy['reminders'] ) return;
        if ( ! class_exists( 'IARF_Cal_Database' ) || ! class_exists( 'IARF_Cal_Helpers' ) ) {
            return;
        }

        $calendar_event_ids = [];
        foreach ( (array) ( $published_snapshot['syllabus'] ?? [] ) as $row ) {
            if ( ! is_array( $row ) || ! array_key_exists( 'parent_id', $row ) || 0 !== (int) $row['parent_id'] ) continue;
            if ( empty( $row['publish_to_calendar'] ) ) continue;
            $event_id = (int) ( $row['calendar_event_id'] ?? 0 );
            if ( $event_id > 0 ) $calendar_event_ids[$event_id] = true;
        }

        foreach ( array_keys( $calendar_event_ids ) as $event_id ) {
            try {
                $event = IARF_Cal_Database::get_event( (int) $event_id );
                if ( ! is_object( $event )
                    || 'approved' !== (string) ( $event->status ?? '' )
                    || 'iarf_lms' !== (string) ( $event->source_type ?? '' )
                    || (int) ( $event->source_id ?? 0 ) !== (int) $course_id ) {
                    continue;
                }
                // The immutable current revision is authoritative here; the
                // helper must not resolve the still-cached previous policy.
                IARF_Cal_Helpers::create_reminders_for_event( $event, $current_policy );
            } catch ( Throwable $error ) {
                error_log( '[IARF LMS] Calendar reminder reconciliation failed for event ' . (int) $event_id . ' after publication.' );
            }
        }
    }

    /** Load the immediately preceding immutable public revision for retries. */
    private function get_previous_published_snapshot_for_revision( $course_id, $revision_id ) {
        global $wpdb;
        $payload = $wpdb->get_var( $wpdb->prepare(
            "SELECT payload FROM {$wpdb->prefix}iarf_lms_course_revisions
             WHERE course_id = %d AND id < %d AND revision_state IN ('published','superseded')
               AND published_at IS NOT NULL
             ORDER BY id DESC LIMIT 1",
            (int) $course_id,
            (int) $revision_id
        ) );
        if ( ! $payload ) return null;
        $snapshot = json_decode( (string) $payload, true );
        return is_array( $snapshot ) ? $snapshot : null;
    }

    /** Load immutable Library media versions referenced by one or more snapshots. */
    private function media_version_map( array $snapshots ) {
        global $wpdb;
        $version_ids = [];
        foreach ( $snapshots as $snapshot ) {
            foreach ( (array) ( $snapshot['media_tracks'] ?? [] ) as $track ) {
                foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
                    if ( ! empty( $source['library_version_id'] ) ) $version_ids[] = (int) $source['library_version_id'];
                }
            }
        }
        $version_ids = array_values( array_unique( array_filter( $version_ids ) ) );
        if ( ! $version_ids ) return [];

        $versions = [];
        $rows = $wpdb->get_results(
            "SELECT id,author_id,source_type,source_value,version_role,language_code,timeline_group,readiness_status,playback_compatible,file_type,original_filename
             FROM {$wpdb->prefix}free_library_item_versions
             WHERE id IN (" . implode( ',', $version_ids ) . ')',
            ARRAY_A
        );
        foreach ( (array) $rows as $row ) $versions[(int) $row['id']] = $row;
        return $versions;
    }

    /** Apply the publication gate's playable-source rules to one media track. */
    private function usable_track_sources( array $track, array $versions ) {
        $usable = [];
        foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
            if ( 'ready' !== ( $source['readiness_status'] ?? '' ) || empty( $source['library_version_id'] ) ) continue;
            $version = $versions[(int) $source['library_version_id']] ?? null;
            if ( ! $version || 'ready' !== ( $version['readiness_status'] ?? '' ) ) continue;
            if ( sanitize_key( $version['version_role'] ?? 'main' ) !== sanitize_key( $track['role'] ?? '' ) ) continue;

            $version_language = class_exists( 'IARF_LMS_Localization_Service' )
                ? IARF_LMS_Localization_Service::normalize_language( $version['language_code'] ?? 'und' )
                : strtolower( trim( (string) ( $version['language_code'] ?? 'und' ) ) );
            $track_language = class_exists( 'IARF_LMS_Localization_Service' )
                ? IARF_LMS_Localization_Service::normalize_language( $track['language_code'] ?? 'und' )
                : strtolower( trim( (string) ( $track['language_code'] ?? 'und' ) ) );
            if ( $version_language !== $track_language ) continue;
            if ( ( sanitize_key( $version['timeline_group'] ?? 'original' ) ?: 'original' ) !== ( sanitize_key( $track['timeline_group'] ?? 'original' ) ?: 'original' ) ) continue;

            $type = sanitize_key( $version['source_type'] ?? '' );
            $value = trim( (string) ( $version['source_value'] ?? '' ) );
            if ( '' === $value || in_array( strtolower( $value ), [ '0', 'null', 'undefined' ], true ) ) continue;
            if ( 'youtube' === $type && ! preg_match( '/^[A-Za-z0-9_-]{11}$/', $value ) ) continue;
            if ( in_array( $track['role'] ?? '', [ 'main', 'dub' ], true ) && 'youtube' !== $type && empty( $version['playback_compatible'] ) ) continue;
            if ( 'subtitle' === ( $track['role'] ?? '' ) && ( 'local_file' !== $type || 'text/vtt' !== strtolower( (string) ( $version['file_type'] ?? '' ) ) || ! preg_match( '/\.vtt$/i', (string) ( $version['original_filename'] ?? '' ) ) ) ) continue;
            $usable[] = $source;
        }
        return $usable;
    }

    /**
     * Return deterministic playable recording identities keyed by immutable
     * Library versions. Mutable track/source metadata and row order are excluded.
     * Announcement preference and uploader provenance travel alongside the
     * identity, but never participate in its hash.
     */
    private function recording_identity_set( array $snapshot, $versions = null ) {
        if ( ! is_array( $versions ) ) $versions = $this->media_version_map( [ $snapshot ] );
        $identities = [];
        foreach ( (array) ( $snapshot['media_tracks'] ?? [] ) as $track ) {
            if ( 'syllabus' !== (string) ( $track['entity_type'] ?? '' ) ) continue;
            if ( 'main' !== (string) ( $track['role'] ?? '' ) || 'ready' !== (string) ( $track['readiness_status'] ?? '' ) ) continue;

            $language = (string) ( $track['language_code'] ?? $track['language'] ?? 'und' );
            if ( class_exists( 'IARF_LMS_Localization_Service' ) ) {
                $language = IARF_LMS_Localization_Service::normalize_language( $language ) ?: 'und';
            } else {
                $language = strtolower( trim( $language ) ) ?: 'und';
            }
            $timeline = strtolower( trim( (string) ( $track['timeline_group'] ?? 'original' ) ) );
            $timeline = preg_replace( '/[^a-z0-9_-]/', '', $timeline ) ?: 'original';

            $sources = [];
            $uploader_user_ids = [];
            foreach ( $this->usable_track_sources( (array) $track, $versions ) as $source ) {
                $version_id = (int) ( $source['library_version_id'] ?? 0 );
                $sources[] = [ 'library_version_id' => $version_id ];
                $uploader_user_id = (int) ( $versions[$version_id]['author_id'] ?? 0 );
                if ( $uploader_user_id > 0 ) $uploader_user_ids[] = $uploader_user_id;
            }
            if ( ! $sources ) continue;
            usort( $sources, static function ( $left, $right ) {
                return strcmp( (string) wp_json_encode( $left ), (string) wp_json_encode( $right ) );
            } );

            $identity = [
                'entity_id' => (int) ( $track['entity_id'] ?? 0 ),
                'language' => $language,
                'timeline_group' => $timeline,
                'sources' => $sources,
            ];
            $key = hash( 'sha256', (string) wp_json_encode( $identity ) );
            $identity['announce_on_publish'] = ! array_key_exists( 'announce_on_publish', $track ) || ! empty( $track['announce_on_publish'] );
            $identity['uploader_user_ids'] = array_values( array_unique( $uploader_user_ids ) );
            $identities[$key] = $identity;
        }
        ksort( $identities );
        return $identities;
    }

    /** Emit one hidden, course-tagged activity for announced recording deltas. */
    private function emit_recording_activity( $course_id, $revision_id, $previous_snapshot, $published_snapshot ) {
        // Initial publication already has one intentional course-level feed
        // event. Recording activities describe later additions/replacements.
        if ( ! is_array( $previous_snapshot ) || ! function_exists( 'iarf_ensure_resource_activity' ) || ! is_array( $published_snapshot ) ) return 0;

        $versions = $this->media_version_map( [ $previous_snapshot, $published_snapshot ] );
        $published_identities = $this->recording_identity_set( $published_snapshot, $versions );
        $previous_identities = $this->recording_identity_set( $previous_snapshot, $versions );
        $added = array_diff_key( $published_identities, $previous_identities );
        $added = array_filter( $added, static function ( $identity ) {
            return ! array_key_exists( 'announce_on_publish', (array) $identity ) || ! empty( $identity['announce_on_publish'] );
        } );
        if ( ! $added ) return 0;

        $course = (array) ( $published_snapshot['course'] ?? [] );
        $course_title = (string) ( $course['title'] ?? __( 'this course', 'iarf-network' ) );
        $course_url = class_exists( 'IARF_LMS_Permalink_Service' )
            ? IARF_LMS_Permalink_Service::course_url( (object) $course )
            : '';
        $course_label = $course_url
            ? '<a href="' . esc_url( $course_url ) . '">' . esc_html( $course_title ) . '</a>'
            : esc_html( $course_title );

        $syllabus_titles = [];
        foreach ( (array) ( $published_snapshot['syllabus'] ?? [] ) as $syllabus ) {
            $syllabus_titles[(int) ( $syllabus['id'] ?? 0 )] = (string) ( $syllabus['title'] ?? '' );
        }
        $affected_titles = [];
        $uploader_user_ids = [];
        foreach ( $added as $identity ) {
            $entity_id = (int) ( $identity['entity_id'] ?? 0 );
            $title = trim( (string) ( $syllabus_titles[$entity_id] ?? '' ) );
            $affected_titles[] = $title !== '' ? $title : sprintf(
                /* translators: %d: course session ID. */
                __( 'Session %d', 'iarf-network' ),
                $entity_id
            );
            foreach ( (array) ( $identity['uploader_user_ids'] ?? [] ) as $uploader_user_id ) {
                $uploader_user_id = (int) $uploader_user_id;
                if ( $uploader_user_id > 0 ) $uploader_user_ids[] = $uploader_user_id;
            }
        }
        $affected_titles = array_values( array_unique( $affected_titles ) );
        $uploader_user_ids = array_values( array_unique( $uploader_user_ids ) );
        $count = count( $added );

        $actor_user_id = (int) ( $uploader_user_ids[0] ?? 0 );
        if ( $actor_user_id < 1 ) {
            $actor_user_id = class_exists( 'IARF_LMS_Contributor_Service' )
                ? ( new IARF_LMS_Contributor_Service() )->public_actor_user_id( (int) $course_id )
                : 0;
        }
        $actor_labels = [];
        if ( function_exists( 'bp_core_get_userlink' ) ) {
            foreach ( $uploader_user_ids as $uploader_user_id ) {
                $actor_labels[] = bp_core_get_userlink( (int) $uploader_user_id );
            }
        }
        if ( ! $actor_labels ) {
            $actor_labels[] = $actor_user_id && function_exists( 'bp_core_get_userlink' )
                ? bp_core_get_userlink( $actor_user_id )
                : esc_html( iarf_network_short_name() );
        }
        if ( count( $actor_labels ) === 1 ) {
            $actor = $actor_labels[0];
        } else {
            $last_actor = array_pop( $actor_labels );
            $actor = implode( ', ', $actor_labels ) . ' ' . __( 'and', 'iarf-network' ) . ' ' . $last_actor;
        }

        $action = sprintf(
            /* translators: 1: member display name link, 2: course title link, 3: number of recordings. */
            _n( '%1$s added a recording to %2$s.', '%1$s added %3$d recordings to %2$s.', $count, 'iarf-network' ),
            $actor,
            $course_label,
            $count
        );
        $content = sprintf(
            /* translators: 1: comma-separated list of recording titles. */
            _n( 'A recording is now available for: %1$s.', 'Recordings are now available for: %1$s.', $count, 'iarf-network' ),
            implode( ', ', array_map( 'esc_html', $affected_titles ) )
        );

        try {
            $activity_id = iarf_ensure_resource_activity( [
                'type' => 'course_recording_added',
                'item_id' => (int) $course_id,
                'secondary_item_id' => (int) $revision_id,
                'user_id' => (int) $actor_user_id,
                'action' => $action,
                'content' => $content,
                'component' => 'iarf_rich_media',
                'hide_sitewide' => true,
                'iarf_activity_tags' => [ 'course-' . (int) $course_id ],
                'serialize_creation' => true,
                'ensure_activity_delivery' => true,
            ] );
        } catch ( Throwable $error ) {
            error_log( '[IARF LMS] Course recording activity transport failed for revision ' . (int) $revision_id . ': ' . $error->getMessage() );
            return new WP_Error( 'recording_activity_failed', $error->getMessage() );
        }
        if ( is_wp_error( $activity_id ) ) {
            error_log( '[IARF LMS] Course recording activity was not published for revision ' . (int) $revision_id . ': ' . $activity_id->get_error_message() );
            return $activity_id;
        }
        return (int) $activity_id;
    }

    /** Stage the immutable candidate without changing the public Library graph. */
    private function stage_library_projection( $course, $revision ) {
        global $wpdb;
        if ( ! class_exists( 'Free_Library_LMS_Projection_Service' ) ) {
            return new WP_Error( 'library_projection_unavailable', 'The compatible Library projection service is unavailable.' );
        }
        $payload = $this->build_library_projection_payload( $revision );
        if ( is_wp_error( $payload ) ) return $payload;

        $table = $wpdb->prefix . 'free_library_lms_projection_revisions';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
            return new WP_Error( 'library_projection_schema_missing', 'Deploy and migrate the Library plugin before enabling revisioned LMS publication.' );
        }
        $expected_active_revision = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT lms_revision_id FROM {$table} WHERE lms_course_id = %d AND projection_state = 'promoted' ORDER BY lms_revision_id DESC, id DESC LIMIT 1",
            (int) $course->id
        ) );
        $result = ( new Free_Library_LMS_Projection_Service() )->stage_projection(
            (int) $course->id,
            (int) $revision->id,
            $payload,
            '',
            $expected_active_revision
        );
        return is_wp_error( $result ) ? $result : true;
    }

    /** Run provider work through the staged Library contract; LMS owns retries. */
    private function publish_staged_captions( $course, $revision ) {
        // Drive-first deferred candidates perform no provider work here.
        // Native playback plus the canonical VTT publish immediately; the
        // YouTube upload runs later as an optional post-publication sync.
        if ( $this->is_deferred_caption_candidate( $course, $revision ) ) return true;
        if ( ! class_exists( 'Free_Library_LMS_Projection_Service' ) ) {
            return new WP_Error( 'library_projection_unavailable', 'The compatible Library projection service is unavailable.' );
        }
        $service = new Free_Library_LMS_Projection_Service();
        if ( ! method_exists( $service, 'publish_staged_captions' ) ) {
            return new WP_Error( 'library_caption_worker_unavailable', 'The installed Library version does not provide the revision-gated caption worker.' );
        }
        return $service->publish_staged_captions( (int) $course->id, (int) $revision->id );
    }

    /** Ensure retry-safe drafts exist, then activate them outside a SQL transaction. */
    private function activate_revision_captions( $course, $revision, $lease_guard = null ) {
        if ( ! $this->revision_has_job( (int) $revision->id, 'caption_publish' ) ) return true;
        if ( $this->is_deferred_caption_candidate( $course, $revision ) ) return true;
        if ( ! class_exists( 'Free_Library_LMS_Projection_Service' ) ) return new WP_Error( 'library_projection_unavailable', 'The compatible Library projection service is unavailable.' );
        $service = new Free_Library_LMS_Projection_Service();
        if ( ! method_exists( $service, 'activate_staged_captions' ) ) return new WP_Error( 'library_caption_activation_unavailable', 'The installed Library version cannot activate revisioned captions.' );
        // Compensation may have run after an earlier attempt. Preparation is
        // therefore idempotently repeated before every promotion attempt.
        if ( ! is_callable( $lease_guard ) ) return new WP_Error( 'publication_job_lease_lost', 'The caption activation lease guard is unavailable.', [ 'status' => 409 ] );
        $guarded = call_user_func( $lease_guard );
        if ( is_wp_error( $guarded ) ) return $guarded;
        $prepared = $service->publish_staged_captions( (int) $course->id, (int) $revision->id );
        if ( is_wp_error( $prepared ) ) return $prepared;
        $guarded = call_user_func( $lease_guard );
        if ( is_wp_error( $guarded ) ) return $guarded;
        return $service->activate_staged_captions( (int) $course->id, (int) $revision->id );
    }

    /** Delete only provider IDs recorded by this immutable caption saga. */
    private function compensate_revision_captions( $course, $revision ) {
        if ( ! $this->revision_has_job( (int) $revision->id, 'caption_publish' ) || ! class_exists( 'Free_Library_LMS_Projection_Service' ) ) return true;
        // A deferred candidate never created provider caption IDs, so there
        // is nothing to compensate and no provider call is warranted.
        if ( $this->is_deferred_caption_candidate( $course, $revision ) ) return true;
        $service = new Free_Library_LMS_Projection_Service();
        if ( ! method_exists( $service, 'compensate_staged_captions' ) ) return new WP_Error( 'library_caption_compensation_unavailable', 'The installed Library version cannot compensate revisioned captions.' );
        return $service->compensate_staged_captions( (int) $course->id, (int) $revision->id );
    }

    /** Compensate only provider operations proven by this promote lease's journal. */
    private function compensate_revision_integrations( $revision, $worker_job_id, $lease_token ) {
        global $wpdb;
        $job = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE revision_id = %d AND job_type = 'promote' ORDER BY id DESC LIMIT 1",
            (int) $revision->id
        ) );
        // A media/library/caption worker cannot authorize Calendar/Zoom
        // compensation. The promote job must be the currently leased worker.
        if ( ! $job || (int) $job->id !== (int) $worker_job_id ) return true;
        $journal = json_decode( (string) ( $job->before_state ?? '' ), true );
        $executed = array_filter( (array) ( is_array( $journal ) ? ( $journal['integration_operations'] ?? [] ) : [] ), static function ( $operation ) {
            $operation = (array) $operation;
            return in_array( (string) ( $operation['status'] ?? '' ), [ 'executing', 'completed', 'compensating' ], true );
        } );
        if ( ! $executed ) return true;
        $guard = $this->heartbeat_job_lease( (int) $worker_job_id, (string) $lease_token );
        if ( is_wp_error( $guard ) ) return $guard;
        $candidate = $this->decode_revision_snapshot( $revision );
        if ( is_wp_error( $candidate ) ) return $candidate;
        $service = new IARF_Course_Service();
        $marked = $service->mark_publication_integration_journal_compensating( (int) $job->id, (string) $lease_token );
        if ( is_wp_error( $marked ) ) return $marked;
        $state = $service->publication_integration_state_from_journal( (int) $revision->course_id, $candidate, (int) $job->id, (string) $lease_token );
        if ( is_wp_error( $state ) ) return $state;
        $lease_guard = function () use ( $worker_job_id, $lease_token ) {
            return $this->heartbeat_job_lease( (int) $worker_job_id, (string) $lease_token );
        };
        // The baseline's revision id is read first, so the snapshot and the id describe the same release; a release
        // that goes live in between makes the final write miss rather than overwrite it.
        $baseline_revision_id = $this->get_last_published_revision_id( (int) $revision->course_id );
        $compensated = $service->compensate_publication_integrations(
            (int) $revision->course_id,
            $this->get_last_published_snapshot( (int) $revision->course_id ),
            $state,
            $lease_guard,
            $baseline_revision_id
        );
        if ( is_wp_error( $compensated ) ) return $compensated;
        return $service->reset_publication_integration_journal( (int) $job->id, (string) $lease_token );
    }

    /** Remove captured predecessor tracks only after the DB publication commits. */
    private function finalize_revision_captions( $course, $revision ) {
        if ( ! $this->revision_has_job( (int) $revision->id, 'caption_publish' ) || ! class_exists( 'Free_Library_LMS_Projection_Service' ) ) return true;
        $service = new Free_Library_LMS_Projection_Service();
        if ( ! method_exists( $service, 'finalize_staged_captions' ) ) return new WP_Error( 'library_caption_cleanup_unavailable', 'The installed Library version cannot finalize revisioned captions.' );
        return $service->finalize_staged_captions( (int) $course->id, (int) $revision->id );
    }

    /** Best-effort cleanup is durable but can never roll back a published revision. */
    private function schedule_caption_cleanup_job( $course, $revision, $message = '' ) {
        global $wpdb;
        if ( ! $this->revision_has_job( (int) $revision->id, 'caption_publish' ) ) return;
        $key = hash( 'sha256', implode( '|', [ (int) $course->id, (int) $revision->id, (int) $revision->content_revision, 'caption_cleanup' ] ) );
        $table = $wpdb->prefix . 'iarf_lms_sync_jobs';
        $job_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE idempotency_key = %s", $key ) );
        if ( ! $job_id ) {
            $inserted = $wpdb->insert( $table, [
                'course_id' => (int) $course->id,
                'revision_id' => (int) $revision->id,
                'job_type' => 'caption_cleanup',
                'job_order' => 999,
                'job_status' => 'queued',
                'idempotency_key' => $key,
                'payload' => wp_json_encode( [ 'content_revision' => (int) $revision->content_revision ] ),
                'before_state' => null,
                'last_error' => $message ?: null,
                'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + 30 ),
                'created_at' => gmdate( 'Y-m-d H:i:s' ),
                'updated_at' => gmdate( 'Y-m-d H:i:s' ),
            ] );
            if ( false === $inserted ) return;
            $job_id = (int) $wpdb->insert_id;
        } else {
            $wpdb->update( $table, [
                'job_status' => 'queued',
                'last_error' => $message ?: null,
                'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + 30 ),
                'updated_at' => gmdate( 'Y-m-d H:i:s' ),
            ], [ 'id' => $job_id ] );
        }
        $this->schedule_job( $job_id, 30, true );
    }

    /**
     * Drive-first deferred-caption support. Capability is detected, never
     * assumed: an unavailable Library class, a missing method, or a thrown
     * error all mean the strict pre-publication caption path.
     */
    public function library_supports_deferred_captions() {
        try {
            if ( ! class_exists( 'Free_Library_LMS_Projection_Service' ) ) return false;
            $service = new Free_Library_LMS_Projection_Service();
            if ( ! method_exists( $service, 'supports_deferred_captions' ) ) return false;
            return true === $service->supports_deferred_captions();
        } catch ( Throwable $error ) {
            return false;
        }
    }

    /**
     * True when this candidate may publish Drive-first and sync YouTube
     * captions after publication. Verification is delegated to the Library:
     * native playback plus matching canonical VTT must already hold. Only
     * an explicit boolean true (or ['eligible' => true]) counts; any other
     * array shape, falsy value, or error stays on the strict path.
     */
    public function is_deferred_caption_candidate( $course, $revision ) {
        try {
            if ( ! is_object( $course ) || ! is_object( $revision ) ) return false;
            if ( ! $this->revision_has_job( (int) $revision->id, 'library_stage' ) ) return false;
            if ( ! $this->revision_has_job( (int) $revision->id, 'caption_publish' ) ) return false;
            if ( ! $this->library_supports_deferred_captions() ) return false;
            $service = new Free_Library_LMS_Projection_Service();
            if ( ! method_exists( $service, 'validate_deferred_caption_delivery' ) ) return false;
            $result = $service->validate_deferred_caption_delivery( (int) $course->id, (int) $revision->id );
            if ( is_wp_error( $result ) ) return false;
            if ( true === $result ) return true;
            if ( is_array( $result ) ) return true === ( $result['eligible'] ?? null );
            return false;
        } catch ( Throwable $error ) {
            return false;
        }
    }

    /**
     * Ensure the optional post-publication caption sync exists exactly once.
     * This is idempotent promotion recovery, not a retry: an existing job
     * row is never rewritten, resurrected, or rescheduled here. Queued and
     * failed rows keep their durable payload, cooldown, and error state;
     * only a missing row is inserted. Manual recovery uses retry_job().
     * Transport scheduling is deduped by schedule_job(), and the sweeper
     * re-schedules transport for due queued/failed rows, so re-running this
     * after a crash is safe. A false/0 return means the outbox write
     * failed and the caller must not treat the sync as queued.
     */
    public function schedule_deferred_caption_sync( $course, $revision, $delay = 30 ) {
        $job_id = $this->insert_deferred_caption_sync_job( $course, $revision, $delay );
        if ( $job_id > 0 ) $this->schedule_job( $job_id, max( 0, (int) $delay ), true );
        return $job_id;
    }

    /**
     * Durable outbox insert for the optional sync, without any transport
     * scheduling. Promotion calls this inside its transaction so a checked
     * failure rolls the publication back instead of succeeding without an
     * outbox row; transport is scheduled after commit (and re-converged by
     * the published_promotion crash-recovery branch and the sweeper).
     * Returns the job id, or 0 when the insert genuinely failed. A false
     * insert first reselects the exact idempotency key: a concurrent
     * worker may have won the duplicate race, in which case its existing
     * id is adopted instead of failing.
     */
    public function insert_deferred_caption_sync_job( $course, $revision, $delay = 30 ) {
        return ( new IARF_LMS_Publication_Persistence_Store() )->insert_deferred_caption_sync_job(
            $course,
            $revision,
            $delay,
            self::DEFERRED_CAPTION_JOB_TYPE,
            self::DEFERRED_CAPTION_JOB_ORDER
        );
    }

    /** Cancel deferred syncs for every revision except the one just published. */
    public function cancel_superseded_caption_sync_jobs( $course_id, $keep_revision_id ) {
        global $wpdb;
        $course_id = (int) $course_id;
        $keep_revision_id = (int) $keep_revision_id;
        if ( $course_id < 1 || $keep_revision_id < 1 ) return 0;
        $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_lms_sync_jobs
             WHERE course_id = %d AND job_type = %s AND revision_id <> %d AND job_status IN ('queued','failed')",
            $course_id,
            self::DEFERRED_CAPTION_JOB_TYPE,
            $keep_revision_id
        ) ) );
        if ( ! $ids ) return 0;
        $message = 'A different revision was published; this caption sync is no longer for the published revision.';
        foreach ( $ids as $job_id ) {
            $wpdb->update( $wpdb->prefix . 'iarf_lms_sync_jobs', [
                'job_status' => 'cancelled',
                'locked_at' => null,
                'lease_token' => null,
                'next_attempt_at' => null,
                'last_error' => $message,
                'completed_at' => current_time( 'mysql', true ),
                'updated_at' => gmdate( 'Y-m-d H:i:s' ),
            ], [ 'id' => $job_id ] );
            $this->unschedule_job( $job_id );
        }
        return count( $ids );
    }

    /** Cancel all runnable deferred syncs, e.g. on unpublish. */
    public function cancel_course_caption_sync_jobs( $course_id, $message = '' ) {
        global $wpdb;
        $course_id = (int) $course_id;
        if ( $course_id < 1 ) return 0;
        if ( '' === $message ) $message = 'The course is no longer published; the optional caption sync was cancelled.';
        $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_lms_sync_jobs
             WHERE course_id = %d AND job_type = %s AND job_status IN ('queued','failed')",
            $course_id,
            self::DEFERRED_CAPTION_JOB_TYPE
        ) ) );
        foreach ( $ids as $job_id ) {
            $wpdb->update( $wpdb->prefix . 'iarf_lms_sync_jobs', [
                'job_status' => 'cancelled',
                'locked_at' => null,
                'lease_token' => null,
                'next_attempt_at' => null,
                'last_error' => $message,
                'completed_at' => current_time( 'mysql', true ),
                'updated_at' => gmdate( 'Y-m-d H:i:s' ),
            ], [ 'id' => $job_id ] );
            $this->unschedule_job( $job_id );
        }
        return count( $ids );
    }

    /**
     * Optional post-publication sync driver. Runs only for the currently
     * published revision, never replays promotion/Zoom/calendar/activity,
     * and never changes revision or course lifecycle state on failure.
     */
    public function process_deferred_caption_sync( $job, $course, $revision ) {
        global $wpdb;
        $job_id = (int) $job->id;
        $course_id = (int) $job->course_id;
        $revision_id = (int) $job->revision_id;
        // A newer working draft never cancels this sync; only a moved
        // published pointer, an unpublished course, or a deleted course does.
        $pointer = $wpdb->get_row( $wpdb->prepare(
            "SELECT status, published_revision_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
            $course_id
        ) );
        $state = $revision ? (string) $revision->revision_state : '';
        if ( ! $pointer || ! $revision || 'published' !== $state || (int) $pointer->published_revision_id !== $revision_id || 'published' !== (string) $pointer->status ) {
            $lease_token = $this->claim_job( $job, false );
            if ( ! is_string( $lease_token ) ) return;
            $this->terminalize_job(
                $job_id,
                ! $pointer ? 'Course was deleted before the caption sync could run.'
                    : ( ! $revision || 'published' !== $state ? sprintf( 'Publication revision %d is %s; the caption sync is no longer for the published revision.', $revision_id, $state ?: 'missing' )
                    : 'A different revision is published; this caption sync is superseded.' ),
                $lease_token
            );
            return;
        }
        if ( in_array( $job->job_status, [ 'queued', 'failed' ], true ) && ! empty( $job->next_attempt_at ) ) {
            $due = strtotime( (string) $job->next_attempt_at . ' UTC' );
            if ( $due && $due > time() + 1 ) {
                // An early wake-up (an earlier request replaced a later one) schedules again for the due time,
                // so the job does not wait for the sweeper.
                $this->schedule_job( (int) $job->id, $due - time() );
                return;
            }
        }
        $lease_token = $this->claim_job( $job, true );
        if ( ! is_string( $lease_token ) ) return;
        $job->lease_token = $lease_token;
        $job->attempts = (int) ( $job->attempts ?? 0 ) + 1;
        $started_at = microtime( true );
        if ( is_wp_error( $this->heartbeat_job_lease( $job_id, $lease_token ) ) ) return;
        if ( $job->attempts > count( self::RETRY_DELAYS ) + 1 ) {
            $this->dead_letter_exhausted_job( $job, $revision, $lease_token );
            return;
        }
        // Deliberately no sync_state=running: the course is published and
        // this sync is optional. A sync failure must not mark the course.
        $previous_user_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
        $actor_user_id = (int) ( $revision->author_user_id ?? 0 );
        if ( $actor_user_id > 0 && function_exists( 'wp_set_current_user' ) ) wp_set_current_user( $actor_user_id );
        try {
            $result = $this->run_deferred_caption_sync( $course, $revision, $job, $lease_token );
            if ( is_wp_error( $result ) && 'publication_job_heartbeat_failed' === $result->get_error_code() ) return;
            if ( is_wp_error( $result ) ) throw new RuntimeException( $result->get_error_message() );
            $duration_ms = IARF_LMS_Metrics_Service::elapsed_ms( $started_at );
            $payload = $this->caption_sync_payload( $job, [ 'status' => 'complete', 'provider' => 'youtube' ], null );
            $completed = $this->finish_leased_job( $job_id, $lease_token, [
                'job_status' => 'succeeded', 'locked_at' => null, 'lease_token' => null, 'next_attempt_at' => null,
                'last_error' => null, 'payload' => $payload,
                'completed_at' => current_time( 'mysql', true ), 'duration_ms' => $duration_ms,
            ] );
            if ( $completed && class_exists( 'IARF_LMS_Metrics_Service' ) ) {
                IARF_LMS_Metrics_Service::record( 'publication_job', $duration_ms, $course_id, [ 'job_type' => self::DEFERRED_CAPTION_JOB_TYPE, 'status' => 'succeeded' ] );
            }
        } catch ( Throwable $error ) {
            $duration_ms = class_exists( 'IARF_LMS_Metrics_Service' ) ? IARF_LMS_Metrics_Service::elapsed_ms( $started_at ) : 0;
            if ( is_wp_error( $this->heartbeat_job_lease( $job_id, $lease_token ) ) ) {
                if ( function_exists( 'wp_set_current_user' ) ) wp_set_current_user( $previous_user_id );
                return;
            }
            // A publish/unpublish/delete that landed while syncing wins: the
            // stale sync converges to cancelled without mutating anything.
            $fresh_pointer = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT published_revision_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
                $course_id
            ) );
            $fresh_state = (string) $wpdb->get_var( $wpdb->prepare(
                "SELECT revision_state FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE id = %d",
                $revision_id
            ) );
            if ( $fresh_pointer !== $revision_id || 'published' !== $fresh_state ) {
                $this->finish_leased_job( $job_id, $lease_token, [
                    'job_status' => 'cancelled', 'locked_at' => null, 'lease_token' => null, 'next_attempt_at' => null,
                    'last_error' => 'A different revision was published while the caption sync was running; the stale sync was cancelled without changes.',
                    'completed_at' => current_time( 'mysql', true ), 'duration_ms' => (int) $duration_ms,
                ] );
                $this->unschedule_job( $job_id );
                if ( function_exists( 'wp_set_current_user' ) ) wp_set_current_user( $previous_user_id );
                return;
            }
            $sync_error = isset( $result ) && is_wp_error( $result ) ? $result : new WP_Error( 'caption_sync_failed', $error->getMessage() );
            $code = (string) $sync_error->get_error_code();
            $data = $this->flatten_provider_error_data( is_array( $sync_error->get_error_data() ) ? $sync_error->get_error_data() : [] );
            $quota = $this->quota_pause_plan( $job, $code, $data );
            $retryable = $this->publication_error_is_retryable( $code, $data );
            $message = $this->bounded_sync_message( '[' . $code . '] ' . $error->getMessage() );
            if ( is_array( $quota ) && $retryable ) {
                $payload = $this->caption_sync_payload( $job, $this->provider_status_from_error( $code, $data, $quota ), $quota );
                $saved = $this->finish_leased_job( $job_id, $lease_token, [
                    'job_status' => $quota['exhausted'] ? 'dead_letter' : 'failed',
                    'locked_at' => null, 'lease_token' => null,
                    'last_error' => $message . ( $quota['exhausted'] ? ' Provider daily quota was exhausted repeatedly; restore quota or retry manually.' : ' Provider daily quota exhausted; resuming after reset.' ),
                    'payload' => $payload,
                    'next_attempt_at' => $quota['exhausted'] ? null : $quota['next_attempt_at'],
                    'completed_at' => $quota['exhausted'] ? current_time( 'mysql', true ) : null,
                    'duration_ms' => (int) $duration_ms,
                ] );
                if ( ! empty( $quota['exhausted'] ) || ! empty( $saved ) ) {
                    if ( empty( $quota['exhausted'] ) && $saved ) $this->schedule_job( $job_id, max( 0, $quota['delay'] ), true );
                    if ( class_exists( 'IARF_LMS_Metrics_Service' ) ) IARF_LMS_Metrics_Service::record( 'publication_job', (int) $duration_ms, $course_id, [
                        'job_type' => self::DEFERRED_CAPTION_JOB_TYPE, 'status' => ! empty( $quota['exhausted'] ) ? 'dead_letter' : 'failed',
                        'error_code' => $code, 'retryable' => $retryable,
                    ] );
                }
            } elseif ( ! $retryable || (int) $job->attempts > count( self::RETRY_DELAYS ) ) {
                $payload = $this->caption_sync_payload( $job, $this->provider_status_from_error( $code, $data, null ), null );
                $this->finish_leased_job( $job_id, $lease_token, [
                    'job_status' => 'dead_letter', 'locked_at' => null, 'lease_token' => null,
                    'last_error' => $message, 'payload' => $payload, 'next_attempt_at' => null,
                    'completed_at' => current_time( 'mysql', true ), 'duration_ms' => (int) $duration_ms,
                ] );
            } else {
                $delay = self::RETRY_DELAYS[min( count( self::RETRY_DELAYS ) - 1, max( 0, (int) $job->attempts - 1 ) )];
                $directed = $this->provider_directed_retry_delay( $data, $delay );
                if ( $directed['retry_at'] > 0 ) {
                    $data = array_merge( $data, [ 'retry_at' => $directed['retry_at'], 'retry_at_source' => $directed['retry_at_source'] ] );
                }
                $payload = $this->caption_sync_payload( $job, $this->provider_status_from_error( $code, $data, null ), null );
                $saved = $this->finish_leased_job( $job_id, $lease_token, [
                    'job_status' => 'failed', 'locked_at' => null, 'lease_token' => null,
                    'last_error' => $message, 'payload' => $payload,
                    'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + $directed['delay'] ), 'duration_ms' => (int) $duration_ms,
                ] );
                if ( $saved ) $this->schedule_job( $job_id, $directed['delay'], true );
            }
        } finally {
            if ( function_exists( 'wp_set_current_user' ) ) wp_set_current_user( $previous_user_id );
        }
    }

    /**
     * Execute the Library sync under the active lease; no course/event work.
     * The lease guard re-verified on every Library invocation checks the
     * authoritative course row, not just the worker heartbeat: an unpublish
     * or a newly published revision must stop the next provider operation
     * and the binding commit, while a newer working draft never denies the
     * guard. Library projection state alone cannot reflect an unpublish.
     */
    private function run_deferred_caption_sync( $course, $revision, $job, $lease_token ) {
        if ( ! class_exists( 'Free_Library_LMS_Projection_Service' ) ) {
            return new WP_Error( 'library_projection_unavailable', 'The compatible Library projection service is unavailable.', [ 'status' => 503, 'retryable' => false, 'provider' => 'youtube' ] );
        }
        $service = new Free_Library_LMS_Projection_Service();
        if ( ! method_exists( $service, 'synchronize_published_captions' ) ) {
            return new WP_Error( 'library_caption_sync_unavailable', 'The installed Library version cannot synchronize published captions.', [ 'status' => 503, 'retryable' => false, 'provider' => 'youtube' ] );
        }
        $guard = $this->heartbeat_job_lease( (int) $job->id, $lease_token );
        if ( is_wp_error( $guard ) ) return $guard;
        $course_id = (int) $course->id;
        $revision_id = (int) $revision->id;
        // Keep the first denial for this delivery: a provider loop may wrap
        // the error or call again after the database briefly recovers.
        $guard_failure = null;
        $lease_guard = function () use ( $job, $lease_token, $course_id, $revision_id, &$guard_failure ) {
            if ( is_wp_error( $guard_failure ) ) return $guard_failure;
            $result = $this->deferred_caption_lease_guard( $job, $lease_token, $course_id, $revision_id );
            if ( is_wp_error( $result ) ) $guard_failure = $result;
            return $result;
        };
        try {
            $result = $service->synchronize_published_captions( $course_id, $revision_id, $lease_guard );
        } catch ( Throwable $error ) {
            return $guard_failure ?: new WP_Error( 'caption_sync_failed', $error->getMessage(), [ 'status' => 500, 'provider' => 'youtube' ] );
        }
        if ( is_wp_error( $guard_failure ) ) return $guard_failure;
        if ( is_wp_error( $result ) ) return $result;
        return true;
    }

    /**
     * Per-operation fence for the deferred caption sync. The worker lease
     * heartbeat alone cannot see lifecycle changes, so every guard
     * invocation re-reads the authoritative course row and requires
     * status='published' with the published pointer still on this
     * revision. content_revision is deliberately not compared: a newer
     * working draft must not stop the sync for the published revision.
     * Denial uses the lease-lost code so a long provider loop stops
     * before its next mutation and the driver converges the job to
     * cancelled instead of recording an ordinary failure.
     */
    private function deferred_caption_lease_guard( $job, $lease_token, $course_id, $revision_id ) {
        global $wpdb;
        $guard = $this->heartbeat_job_lease( (int) $job->id, $lease_token );
        if ( is_wp_error( $guard ) ) return $guard;
        $pointer = $wpdb->get_row( $wpdb->prepare(
            "SELECT status, published_revision_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
            (int) $course_id
        ) );
        if ( ! $pointer || 'published' !== (string) ( $pointer->status ?? '' ) || (int) ( $pointer->published_revision_id ?? 0 ) !== (int) $revision_id ) {
            return new WP_Error( 'publication_job_lease_lost', 'The course is no longer published at this revision; the caption sync stopped before its next provider operation.', [ 'status' => 409 ] );
        }
        return true;
    }

    /**
     * Bounded flatten of Library failure envelopes. Structured provider
     * fields (reason, quota_kind, retry_at, reset_at, ...) may arrive
     * nested under a wrapper key or inside a failures[] list whose entries
     * carry code/message/data (with further nesting possible inside each
     * entry's data). Allowlisted fields are hoisted so daily vs rate
     * classification and retry timing see them. Top-level explicit fields
     * always win over nested ones, and the retry_at_source enum is
     * restricted to provider|daily_reset_policy|backoff. Traversal is
     * bounded: one wrapper level, at most ten failures entries, one
     * wrapper level inside each entry's data.
     */
    private function flatten_provider_error_data( $data ) {
        $data = is_array( $data ) ? $data : [];
        $this->hoist_provider_error_fields( $data, $data );
        if ( isset( $data['failures'] ) && is_array( $data['failures'] ) ) {
            $scanned = 0;
            foreach ( $data['failures'] as $failure ) {
                if ( $scanned >= 10 ) break;
                if ( ! is_array( $failure ) ) continue;
                $scanned++;
                $this->hoist_provider_error_fields( $data, $failure );
                if ( isset( $failure['data'] ) ) $this->hoist_provider_error_fields( $data, $failure['data'] );
                if ( ! array_key_exists( 'reason', $data ) && isset( $failure['code'] ) && is_scalar( $failure['code'] ) ) {
                    $data['reason'] = $failure['code'];
                }
            }
        }
        foreach ( [ 'quotaKind' => 'quota_kind', 'retryAt' => 'retry_at', 'resetAt' => 'reset_at', 'retryAtSource' => 'retry_at_source' ] as $camel => $snake ) {
            if ( ! array_key_exists( $snake, $data ) && array_key_exists( $camel, $data ) ) {
                $data[$snake] = $data[$camel];
            }
        }
        if ( isset( $data['retry_at_source'] ) && ! in_array( (string) $data['retry_at_source'], [ 'provider', 'daily_reset_policy', 'backoff' ], true ) ) {
            unset( $data['retry_at_source'] );
        }
        return $data;
    }

    /** Hoist allowlisted provider fields from one nested scope or wrapper. */
    private function hoist_provider_error_fields( &$target, $source ) {
        if ( ! is_array( $source ) ) return;
        $fields = [ 'provider', 'reason', 'code', 'quota_kind', 'quotaKind', 'retryable', 'retry_at', 'retryAt', 'reset_at', 'resetAt', 'retry_at_source', 'retryAtSource', 'status' ];
        foreach ( [ 'provider_error', 'providerError', 'error', 'details', 'cause', 'provider_data' ] as $wrapper ) {
            if ( isset( $source[$wrapper] ) && is_array( $source[$wrapper] ) ) {
                foreach ( $fields as $field ) {
                    if ( ! array_key_exists( $field, $target ) && array_key_exists( $field, $source[$wrapper] ) ) {
                        $target[$field] = $source[$wrapper][$field];
                    }
                }
            }
        }
        foreach ( $fields as $field ) {
            if ( ! array_key_exists( $field, $target ) && array_key_exists( $field, $source ) ) {
                $target[$field] = $source[$field];
            }
        }
    }

    /**
     * Ordinary-retry delay honoring a structured provider retry_at. The
     * next attempt is max(local backoff, provider retry_at); a future
     * provider instant always wins so rate/5xx responses with Retry-After
     * are not retried early on RETRY_DELAYS alone.
     */
    private function provider_directed_retry_delay( $error_data, $fallback_delay ) {
        $error_data = $this->flatten_provider_error_data( $error_data );
        $retry_at = (int) ( $error_data['retry_at'] ?? 0 );
        $now = time();
        if ( $retry_at > $now ) {
            $source = (string) ( $error_data['retry_at_source'] ?? '' );
            if ( ! in_array( $source, [ 'provider', 'daily_reset_policy', 'backoff' ], true ) ) $source = 'provider';
            return [ 'delay' => $retry_at - $now, 'retry_at' => $retry_at, 'retry_at_source' => $source ];
        }
        return [ 'delay' => max( 0, (int) $fallback_delay ), 'retry_at' => 0, 'retry_at_source' => '' ];
    }

    /**
     * Daily-quota pause plan shared by strict and deferred caption jobs.
     * Returns null for non-quota errors. The payload carries a bounded
     * provider status plus the distinct-reset defer counter so a long daily
     * wait never dead-letters before its reset. reset_at (the daily reset
     * instant) and retry_at (the provider's already-cushioned instruction,
     * e.g. Retry-After) are tracked separately: the next attempt honors the
     * later of reset_at+cushion and retry_at, and retry_at is never
     * overwritten with reset_at.
     */
    public function quota_pause_plan( $job, $error_code, $error_data ) {
        $data = $this->flatten_provider_error_data( $error_data );
        $provider = strtolower( (string) ( $data['provider'] ?? '' ) );
        $reason = (string) ( $data['reason'] ?? '' );
        $quota_kind = strtolower( (string) ( $data['quota_kind'] ?? '' ) );
        $code = strtolower( (string) $error_code );
        $is_quota = ( 'youtube' === $provider || '' === $provider )
            && ( false !== strpos( strtolower( $reason ), 'quota' ) || false !== strpos( $code, 'quota' ) || 'quotaexceeded' === str_replace( [ '_', '-', ' ' ], '', strtolower( $reason ) ) );
        if ( ! $is_quota ) return null;
        if ( '' !== $quota_kind && 'daily' !== $quota_kind ) return null;
        $retry_at_source = (string) ( $data['retry_at_source'] ?? '' );
        $reset_at = (int) ( $data['reset_at'] ?? 0 );
        $retry_at = (int) ( $data['retry_at'] ?? 0 );
        if ( '' !== $retry_at_source && ! in_array( $retry_at_source, [ 'daily_reset_policy', 'provider', 'backoff' ], true ) ) {
            // An explicit non-daily source still counts as a quota pause only
            // when it carries a reset time; otherwise fall to ordinary retry.
            if ( $reset_at <= 0 && $retry_at <= 0 ) return null;
        }
        if ( $reset_at <= time() ) {
            // Never pretend an expected reset from a response that carries
            // none: without a future reset this is an ordinary retryable.
            return null;
        }
        // retry_at arrives already cushioned (e.g. Retry-After), so no
        // cushion is added on top; reset_at gets the policy cushion. The
        // provider may specify a later instant than the reset, which wins.
        $effective = max( $reset_at + self::DEFERRED_CAPTION_QUOTA_CUSHION_SECONDS, $retry_at );
        $delay = max( 60, $effective - time() );
        $stored = $this->decode_job_payload( $job );
        $sync = (array) ( $stored['caption_sync'] ?? [] );
        $defers = (int) ( $sync['daily_defers'] ?? 0 );
        $last_reset = (int) ( $sync['last_reset_at'] ?? 0 );
        if ( $reset_at !== $last_reset ) $defers++;
        $exhausted = $defers > self::DEFERRED_CAPTION_MAX_DAILY_DEFERS;
        $stored['caption_sync'] = array_merge( $sync, [
            'status' => $exhausted ? 'failed' : 'quota_wait',
            'provider' => 'youtube',
            'reason' => $reason !== '' ? substr( $reason, 0, 64 ) : 'quotaExceeded',
            'quota_kind' => 'daily',
            'retryable' => true,
            'retry_at' => $retry_at > 0 ? $retry_at : $effective,
            'reset_at' => $reset_at,
            'retry_at_source' => $retry_at_source !== '' ? substr( $retry_at_source, 0, 64 ) : 'daily_reset_policy',
            'daily_defers' => $defers,
            'last_reset_at' => $reset_at,
        ] );
        $payload = wp_json_encode( $stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $payload ) ) return null;
        return [
            'delay' => $delay,
            'reset_at' => $reset_at,
            'retry_at' => $retry_at > 0 ? $retry_at : $effective,
            'next_attempt_at_ts' => $effective,
            'daily_defers' => $defers,
            'exhausted' => $exhausted,
            'payload' => $payload,
            'next_attempt_at' => gmdate( 'Y-m-d H:i:s', $effective ),
        ];
    }

    /**
     * Diagnostic provider timing for strict-path ordinary retries. Stored
     * as an additive top-level key so existing strict payload readers are
     * unaffected; the row next_attempt_at remains operationally
     * authoritative.
     */
    private function merge_provider_retry_status( $job, $error_code, $error_data, $directed ) {
        $stored = $this->decode_job_payload( $job );
        $status = [
            'provider' => substr( strtolower( (string) ( $error_data['provider'] ?? 'youtube' ) ) ?: 'youtube', 0, 32 ),
            'reason' => substr( (string) ( $error_data['reason'] ?? $error_code ), 0, 64 ),
            'retry_at' => (int) $directed['retry_at'],
            'retry_at_source' => substr( (string) $directed['retry_at_source'], 0, 64 ),
        ];
        if ( isset( $error_data['quota_kind'] ) ) $status['quota_kind'] = substr( (string) $error_data['quota_kind'], 0, 32 );
        $stored['provider_retry'] = $status;
        $payload = wp_json_encode( $stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $payload ) ) return is_string( $job->payload ?? null ) ? (string) $job->payload : '{}';
        return $payload;
    }

    /** Bounded provider status persisted inside the existing job payload. */
    private function caption_sync_payload( $job, array $status, $quota ) {        $stored = $this->decode_job_payload( $job );
        $previous = (array) ( $stored['caption_sync'] ?? [] );
        $merged = array_merge( $previous, $status );
        if ( is_array( $quota ) ) {
            $merged['daily_defers'] = (int) $quota['daily_defers'];
            $merged['last_reset_at'] = (int) $quota['reset_at'];
            $merged['reset_at'] = (int) $quota['reset_at'];
            if ( isset( $quota['retry_at'] ) ) $merged['retry_at'] = (int) $quota['retry_at'];
        }
        $merged['provider'] = 'youtube';
        $stored['caption_sync'] = $this->bound_provider_status( $merged );
        $payload = wp_json_encode( $stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $payload ) ) return is_string( $job->payload ?? null ) ? (string) $job->payload : '{}';
        return $payload;
    }

    private function provider_status_from_error( $code, $data, $quota ) {
        $data = $this->flatten_provider_error_data( $data );
        $status = [
            'status' => 'failed',
            'provider' => 'youtube',
            'reason' => substr( (string) ( $data['reason'] ?? $code ), 0, 64 ),
        ];
        if ( isset( $data['reset_at'] ) ) $status['reset_at'] = (int) $data['reset_at'];
        if ( isset( $data['retry_at'] ) ) $status['retry_at'] = (int) $data['retry_at'];
        if ( isset( $data['retry_at_source'] ) ) $status['retry_at_source'] = substr( (string) $data['retry_at_source'], 0, 64 );
        if ( isset( $data['quota_kind'] ) ) $status['quota_kind'] = substr( (string) $data['quota_kind'], 0, 32 );
        if ( is_array( $quota ) ) {
            $status['status'] = $quota['exhausted'] ? 'failed' : 'quota_wait';
            $status['reset_at'] = (int) $quota['reset_at'];
            if ( isset( $quota['retry_at'] ) ) $status['retry_at'] = (int) $quota['retry_at'];
        }
        return $status;
    }

    private function bound_provider_status( array $status ) {
        $allowed = [ 'status', 'provider', 'message', 'reason', 'quota_kind', 'retryable', 'retry_at', 'reset_at', 'retry_at_source', 'daily_defers', 'last_reset_at' ];
        $bounded = [];
        foreach ( $allowed as $key ) {
            if ( array_key_exists( $key, $status ) ) $bounded[$key] = $status[$key];
        }
        $bounded['status'] = in_array( $bounded['status'] ?? '', [ 'pending', 'syncing', 'quota_wait', 'failed', 'complete' ], true ) ? $bounded['status'] : 'failed';
        $bounded['provider'] = 'youtube';
        foreach ( [ 'reason', 'quota_kind', 'retry_at_source' ] as $key ) {
            if ( isset( $bounded[$key] ) ) $bounded[$key] = substr( (string) $bounded[$key], 0, 64 );
        }
        foreach ( [ 'retry_at', 'reset_at', 'daily_defers', 'last_reset_at' ] as $key ) {
            if ( isset( $bounded[$key] ) ) $bounded[$key] = (int) $bounded[$key];
        }
        if ( isset( $bounded['message'] ) ) $bounded['message'] = mb_substr( (string) $bounded['message'], 0, self::CAPTION_SYNC_MESSAGE_MAX );
        return $bounded;
    }

    private function decode_job_payload( $job ) {
        $raw = is_object( $job ) ? (string) ( $job->payload ?? '' ) : '';
        if ( '' === $raw ) {
            global $wpdb;
            if ( is_object( $job ) && isset( $job->id ) ) {
                $raw = (string) $wpdb->get_var( $wpdb->prepare(
                    "SELECT payload FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE id = %d",
                    (int) $job->id
                ) );
            }
        }
        $decoded = json_decode( $raw, true );
        return is_array( $decoded ) ? $decoded : [];
    }

    private function bounded_sync_message( $message ) {
        return mb_substr( (string) $message, 0, self::CAPTION_SYNC_MESSAGE_MAX );
    }

    /**
     * Optional caption_sync contract for the frontend. Null when this
     * revision has no deferred sync job; publication lifecycle fields are
     * never rewritten by the optional sync outcome. $is_published_revision
     * tracks the published pointer (not the working draft), so the sync
     * stays visible and retryable while a newer draft is being edited. The
     * summary carries its own revision_id because publication_status() may
     * surface the live published sync while describing another revision.
     */
    private function caption_sync_summary( $course_id, $revision_id, array $jobs, $is_published_revision ) {
        $found = null;
        foreach ( $jobs as $job ) {
            if ( self::DEFERRED_CAPTION_JOB_TYPE === (string) ( $job['job_type'] ?? '' ) ) {
                $found = $job;
                break;
            }
        }
        if ( ! is_array( $found ) ) return null;
        $stored = [];
        global $wpdb;
        try {
            $raw = $wpdb->get_var( $wpdb->prepare(
                "SELECT payload FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE id = %d",
                (int) $found['id']
            ) );
            $decoded = json_decode( (string) $raw, true );
            if ( is_array( $decoded ) && is_array( $decoded['caption_sync'] ?? null ) ) $stored = $decoded['caption_sync'];
        } catch ( Throwable $error ) {
            $stored = [];
        }
        $job_status = (string) ( $found['job_status'] ?? '' );
        $status = 'pending';
        if ( 'succeeded' === $job_status ) $status = 'complete';
        elseif ( 'running' === $job_status ) $status = 'syncing';
        elseif ( 'failed' === $job_status ) $status = 'quota_wait' === ( $stored['status'] ?? '' ) ? 'quota_wait' : 'pending';
        elseif ( in_array( $job_status, [ 'dead_letter', 'cancelled' ], true ) ) $status = 'failed';
        elseif ( 'queued' === $job_status ) $status = 'pending';
        if ( 'complete' !== $status && 'failed' !== $status && isset( $stored['status'] ) && in_array( $stored['status'], [ 'quota_wait', 'failed' ], true ) ) {
            $status = (string) $stored['status'];
        }
        $next_ts = ! empty( $found['next_attempt_at'] ) ? strtotime( (string) $found['next_attempt_at'] . ' UTC' ) : false;
        $reset_ts = isset( $stored['reset_at'] ) ? (int) $stored['reset_at'] : ( isset( $stored['retry_at'] ) ? (int) $stored['retry_at'] : 0 );
        // Manual retry is unavailable while an automatic cooldown is armed;
        // the worker owns the next attempt until the due time passes.
        $cooling_down = 'failed' === $job_status && false !== $next_ts && $next_ts > time();
        $summary = [
            'status' => $status,
            'provider' => 'youtube',
            'revision_id' => (int) $revision_id,
            'message' => $this->bounded_sync_message( (string) ( $found['last_error'] ?? '' ) ),
            'job_id' => (int) $found['id'],
            'can_retry' => (bool) $is_published_revision && ! $cooling_down && in_array( $job_status, [ 'failed', 'dead_letter' ], true ),
            'automatic_retry_scheduled' => 'failed' === $job_status && ! empty( $found['next_attempt_at'] ),
        ];
        if ( '' !== (string) ( $stored['reason'] ?? '' ) ) $summary['reason'] = substr( (string) $stored['reason'], 0, 64 );
        if ( $reset_ts > 0 ) $summary['reset_at'] = gmdate( 'c', $reset_ts );
        if ( $next_ts ) $summary['next_attempt_at'] = gmdate( 'c', $next_ts );
        if ( '' !== (string) ( $stored['retry_at_source'] ?? '' ) ) $summary['retry_at_source'] = substr( (string) $stored['retry_at_source'], 0, 64 );
        return $summary;
    }

    /** Convert the internal revision schema into the Library's versioned contract. */
    private function build_library_projection_payload( $revision ) {
        $json = (string) ( $revision->payload ?? '' );
        $checksum = (string) ( $revision->checksum ?? '' );
        if ( ! $json || ! preg_match( '/^[a-f0-9]{64}$/', $checksum ) || ! hash_equals( $checksum, hash( 'sha256', $json ) ) ) {
            return new WP_Error( 'publication_snapshot_checksum_mismatch', 'The immutable LMS candidate checksum is invalid.' );
        }
        $snapshot = json_decode( $json, true );
        if ( ! is_array( $snapshot ) || empty( $snapshot['course'] ) ) {
            return new WP_Error( 'publication_snapshot_invalid', 'The immutable LMS candidate is not valid JSON.' );
        }
        $languages = array_values( array_filter( (array) ( $snapshot['languages'] ?? [] ), function( $row ) {
            return ! empty( $row['source'] ) || 'published' === ( $row['status'] ?? $row['workflow_status'] ?? '' );
        } ) );
        $tracks = [];
        foreach ( (array) ( $snapshot['media_tracks'] ?? [] ) as $track ) {
            if ( 'ready' !== ( $track['readiness_status'] ?? '' ) ) continue;
            $track['sources'] = array_values( array_filter( (array) ( $track['sources'] ?? [] ), function( $source ) {
                return 'ready' === ( $source['readiness_status'] ?? '' );
            } ) );
            if ( $track['sources'] ) $tracks[] = $track;
        }
        $course = (array) $snapshot['course'];
        $course['status'] = 'published';
        return [
            'schema' => 1,
            'course' => $course,
            'syllabus' => array_values( (array) ( $snapshot['syllabus'] ?? [] ) ),
            'attachments' => array_values( (array) ( $snapshot['attachments'] ?? [] ) ),
            'languages' => $languages,
            'localizations' => array_values( (array) ( $snapshot['localizations'] ?? [] ) ),
            'media_tracks' => $tracks,
            'course_relationships' => (array) ( $snapshot['course_relationships'] ?? [] ),
            'syllabus_relationships' => (array) ( $snapshot['syllabus_relationships'] ?? [] ),
        ];
    }

    /** Persist stable Library identities returned by the in-transaction promotion. */
    private function apply_library_projection_mapping( $course_id, $result ) {
        global $wpdb;
        if ( ! is_array( $result ) ) return new WP_Error( 'library_projection_result_invalid', 'The Library projection returned no stable identity map.' );
        $entities = (array) ( $result['entities'] ?? [] );
        $course_map = (array) ( $entities['course'] ?? [] );
        if ( isset( $course_map[(string) $course_id] ) ) {
            $saved = $wpdb->update( $wpdb->prefix . 'iarf_lms_courses', [ 'library_item_id' => (int) $course_map[(string) $course_id], 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => (int) $course_id ] );
            if ( false === $saved ) return new WP_Error( 'library_projection_mapping_failed', 'Could not retain the projected course Library identity.' );
        }
        foreach ( (array) ( $entities['syllabus'] ?? [] ) as $entity_id => $item_id ) {
            $saved = $wpdb->update( $wpdb->prefix . 'iarf_lms_syllabus', [ 'library_item_id' => (int) $item_id ], [ 'id' => (int) $entity_id, 'course_id' => (int) $course_id ] );
            if ( false === $saved ) return new WP_Error( 'library_projection_mapping_failed', 'Could not retain a projected syllabus Library identity.' );
        }
        foreach ( (array) ( $entities['attachment'] ?? [] ) as $entity_id => $item_id ) {
            $saved = $wpdb->update( $wpdb->prefix . 'iarf_lms_attachments', [ 'library_item_id' => (int) $item_id ], [ 'id' => (int) $entity_id, 'course_id' => (int) $course_id ] );
            if ( false === $saved ) return new WP_Error( 'library_projection_mapping_failed', 'Could not retain a projected material Library identity.' );
        }
        return true;
    }

    /**
     * Provider-created IDs are the only data allowed to finalize a candidate.
     * User-authored fields continue to come exclusively from the checksummed
     * request snapshot.
     */
    private function finalize_published_snapshot( $revision, $projection_result = null, array $integration_state = [] ) {
        global $wpdb;
        $json = (string) ( $revision->payload ?? '' );
        if ( ! hash_equals( (string) $revision->checksum, hash( 'sha256', $json ) ) ) {
            return new WP_Error( 'publication_snapshot_checksum_mismatch', 'The candidate changed before finalization.' );
        }
        $snapshot = json_decode( $json, true );
        if ( ! is_array( $snapshot ) || empty( $snapshot['course']['id'] ) ) return new WP_Error( 'publication_snapshot_invalid', 'The candidate snapshot is invalid.' );
        $course_id = (int) $snapshot['course']['id'];
        $current_course = $wpdb->get_row( $wpdb->prepare( "SELECT library_item_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id ), ARRAY_A );
        if ( $current_course ) $snapshot['course']['library_item_id'] = (int) $current_course['library_item_id'];

        $current_syllabus = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, library_item_id, calendar_event_id, zoom_meeting_id, zoom_join_url, zoom_passcode FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d",
            $course_id
        ), OBJECT_K );
        $provider_fields = [ 'library_item_id', 'calendar_event_id', 'zoom_meeting_id', 'zoom_join_url', 'zoom_passcode' ];
        $snapshot['syllabus'] = (array) ( $snapshot['syllabus'] ?? [] );
        foreach ( $snapshot['syllabus'] as &$row ) {
            $current = $current_syllabus[(int) $row['id']] ?? null;
            $provider = (array) ( $integration_state['syllabus'][(string) (int) $row['id']] ?? $integration_state['syllabus'][(int) $row['id']] ?? [] );
            foreach ( $provider_fields as $field ) {
                if ( 'library_item_id' !== $field && array_key_exists( $field, $provider ) ) $row[$field] = $provider[$field];
                elseif ( $current ) $row[$field] = $current->{$field};
            }
        }
        unset( $row );
        if ( empty( $snapshot['publication_options'] ) || ! is_array( $snapshot['publication_options'] ) ) $snapshot['publication_options'] = [];
        $policy = IARF_LMS_Publication_Notification_Policy::from_snapshot( $snapshot );
        $snapshot['publication_options']['notification_policy'] = $policy;
        $snapshot['publication_options']['notification_receipt'] = (array) ( $integration_state['notification_receipt'] ?? IARF_LMS_Publication_Notification_Policy::admission_receipt( $policy ) );
        $snapshot['publication_options']['zoom_deferred'] = ! empty( $integration_state['zoom']['deferred'] );
        $snapshot['publication_options']['integrations_reconciled_at'] = gmdate( 'c' );
        if ( ! empty( $integration_state['zoom']['deferred'] ) ) {
            $snapshot['publication_options']['zoom_deferred_code'] = (string) ( $integration_state['zoom']['code'] ?? 'zoom_unavailable' );
        } else {
            unset( $snapshot['publication_options']['zoom_deferred_code'] );
        }

        $current_attachments = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, library_item_id FROM {$wpdb->prefix}iarf_lms_attachments WHERE course_id = %d",
            $course_id
        ), OBJECT_K );
        $snapshot['attachments'] = (array) ( $snapshot['attachments'] ?? [] );
        $candidate_attachments = $snapshot['attachments'];
        foreach ( $snapshot['attachments'] as &$row ) {
            if ( isset( $current_attachments[(int) $row['id']] ) ) $row['library_item_id'] = (int) $current_attachments[(int) $row['id']]->library_item_id;
        }
        unset( $row );
        $resources = IARF_LMS_Resource_Publication_Service::finalize_snapshot(
            $course_id,
            $candidate_attachments,
            (array) ( $snapshot['media_tracks'] ?? [] ),
            (array) $projection_result
        );
        if ( is_wp_error( $resources ) ) return $resources;
        $snapshot['attachments'] = $resources['attachments'];
        $snapshot['media_tracks'] = $resources['media_tracks'];
        return $snapshot;
    }

    /** Publish only the exact approved rows captured by this candidate. */
    private function publish_snapshot_workflow( $course_id, array $snapshot ) {
        global $wpdb;
        foreach ( (array) ( $snapshot['localizations'] ?? [] ) as $row ) {
            if ( ! empty( $row['carried_forward'] ) ) continue;
            $id = (int) ( $row['id'] ?? 0 );
            if ( ! $id ) return new WP_Error( 'publication_localization_identity_missing', 'A candidate localization has no stable identity.' );
            $saved = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->prefix}iarf_lms_localizations
                 SET workflow_status = 'published', published_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
                 WHERE id = %d AND course_id = %d AND language_code = %s AND source_hash = %s
                   AND is_stale = 0 AND workflow_status IN ('approved','published')",
                $id,
                (int) $course_id,
                (string) ( $row['language'] ?? $row['language_code'] ?? '' ),
                (string) ( $row['source_hash'] ?? '' )
            ) );
            if ( false === $saved || 0 === $saved ) return new WP_Error( 'publication_localization_changed', 'An approved translation changed before publication.' );
        }
        foreach ( (array) ( $snapshot['languages'] ?? [] ) as $row ) {
            if ( ! empty( $row['source'] ) ) continue;
            if ( ! empty( $row['carried_forward'] ) ) continue;
            $language = (string) ( $row['language'] ?? $row['language_code'] ?? '' );
            $saved = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->prefix}iarf_lms_course_languages
                 SET workflow_status = 'published', updated_at = UTC_TIMESTAMP()
                 WHERE course_id = %d AND language_code = %s",
                (int) $course_id,
                $language
            ) );
            if ( false === $saved ) return new WP_Error( 'publication_language_changed', 'A language target changed before publication.' );
            $exists = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_course_languages WHERE course_id = %d AND language_code = %s AND workflow_status = 'published'",
                (int) $course_id,
                $language
            ) );
            if ( ! $exists ) return new WP_Error( 'publication_language_changed', 'A language target is no longer publishable.' );
        }
        return true;
    }

    private function revision_has_job( $revision_id, $job_type ) {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE revision_id = %d AND job_type = %s",
            (int) $revision_id,
            sanitize_key( $job_type )
        ) ) > 0;
    }

    private function validate_delivery_requirements( $course_id, $revision = null ) {
        $snapshot = null;
        if ( $revision && ! empty( $revision->payload ) && hash_equals( (string) $revision->checksum, hash( 'sha256', (string) $revision->payload ) ) ) {
            $decoded = json_decode( (string) $revision->payload, true );
            if ( is_array( $decoded ) ) $snapshot = $decoded;
        }
        if ( ! $snapshot ) return new WP_Error( 'publication_snapshot_invalid', 'Media validation requires the immutable candidate snapshot.' );

        $languages = (array) ( $snapshot['languages'] ?? [] );
        $tracks = (array) ( $snapshot['media_tracks'] ?? [] );
        $versions     = $this->media_version_map( [ $snapshot ] );
        $source_error = $this->validate_durable_media_sources( $tracks, $versions );
        if ( is_wp_error( $source_error ) ) return $source_error;
        $source_language = IARF_LMS_Localization_Service::normalize_language( $snapshot['course']['source_language'] ?? 'und' ) ?: 'und';
        $subtitle_binding_error = $this->validate_source_subtitle_bindings( $tracks, $source_language, $versions );
        if ( is_wp_error( $subtitle_binding_error ) ) return $subtitle_binding_error;

        $localization = new IARF_LMS_Localization_Service();
        $covered_languages = $localization->add_learning_content_coverage(
            (int) $course_id,
            $languages,
            false,
            (array) ( $snapshot['localizations'] ?? [] ),
            (array) ( $snapshot['syllabus'] ?? [] ),
            $tracks
        );
        foreach ( $covered_languages as $language ) {
            if ( ! empty( $language['source'] ) ) continue;
            $code = (string) ( $language['language'] ?? $language['language_code'] ?? '' );
            if ( 'published' !== ( $language['status'] ?? $language['workflow_status'] ?? '' ) ) {
                return new WP_Error( 'translation_not_approved', 'A target language in the publication candidate is not approved: ' . $code );
            }
            if ( empty( $language['has_translated_session'] ) ) {
                $delivery = (string) ( $language['delivery_level'] ?? 'text' );
                return new WP_Error(
                    'translation_no_learner_ready_session',
                    sprintf( 'Publish at least one complete session or occurrence for %s that satisfies its %s delivery level.', $code, $delivery )
                );
            }
        }
        return true;
    }

    /** Reject circular physical sources without rejecting request-time player URLs. */
    private function validate_durable_media_sources( array $tracks, array $versions ) {
        foreach ( $tracks as $track ) {
            if ( 'ready' !== ( $track['readiness_status'] ?? '' ) ) continue;
            foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
                if ( 'ready' !== ( $source['readiness_status'] ?? '' ) ) continue;
                $version_id = (int) ( $source['library_version_id'] ?? 0 );
                $version = $versions[$version_id] ?? null;
                $url = $version && 'url' === ( $version['source_type'] ?? '' )
                    ? (string) ( $version['source_value'] ?? '' )
                    : ( ! $version_id && 'url' === ( $source['provider'] ?? '' ) ? (string) ( $source['source_url'] ?? '' ) : '' );
                if ( IARF_LMS_Media_Source_URL_Policy::is_delivery_url( $url ) ) {
                    $file = (string) ( $version['original_filename'] ?? '' );
                    return new WP_Error( 'derived_media_delivery_url', $file ? sprintf( 'The file "%s" was added by a temporary download link. Upload the file itself before publishing.', $file ) : 'A file in this course was added by a temporary download link. Upload the file itself before publishing.', [
                        'status' => 409, 'library_version_id' => $version_id, 'params' => [ 'file' => $file ],
                        'entity_type' => (string) ( $track['entity_type'] ?? '' ), 'entity_id' => (int) ( $track['entity_id'] ?? 0 ),
                    ] );
                }
            }
        }
        return true;
    }

    /** The original file name of the first Library version a media track is built from, or ''. */
    private function track_file_name( array $track, array $versions ): string {
        foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
            $version_id = (int) ( $source['library_version_id'] ?? 0 );
            if ( $version_id && ! empty( $versions[ $version_id ]['original_filename'] ) ) return (string) $versions[ $version_id ]['original_filename'];
        }
        return '';
    }

    /**
     * A target subtitle can explicitly record the canonical source cue hash it
     * was translated from. A source revision never mutates a published
     * snapshot, so candidates with an old binding must be rebuilt/reviewed
     * rather than silently published against new timing or cues.
     */
    private function validate_source_subtitle_bindings( array $tracks, $source_language, array $versions = [] ) {
        $source_hashes = [];
        foreach ( $tracks as $track ) {
            if ( 'subtitle' !== ( $track['role'] ?? '' ) ) continue;
            if ( IARF_LMS_Localization_Service::normalize_language( $track['language_code'] ?? 'und' ) !== $source_language ) continue;
            $key = (string) ( $track['entity_type'] ?? '' ) . ':' . (int) ( $track['entity_id'] ?? 0 ) . ':' . ( sanitize_key( $track['timeline_group'] ?? 'original' ) ?: 'original' );
            foreach ( (array) ( $track['sources'] ?? [] ) as $media_source ) {
                if ( 'ready' !== ( $media_source['readiness_status'] ?? '' ) ) continue;
                $hash = strtolower( (string) ( $media_source['source_hash'] ?? '' ) );
                if ( preg_match( '/^[a-f0-9]{64}$/', $hash ) ) $source_hashes[$key][$hash] = true;
            }
        }
        foreach ( $tracks as $track ) {
            if ( 'subtitle' !== ( $track['role'] ?? '' ) ) continue;
            $language = IARF_LMS_Localization_Service::normalize_language( $track['language_code'] ?? 'und' );
            if ( ! $language || $language === $source_language ) continue;
            $binding = strtolower( (string) ( $track['source_hash'] ?? '' ) );
            $key = (string) ( $track['entity_type'] ?? '' ) . ':' . (int) ( $track['entity_id'] ?? 0 ) . ':' . ( sanitize_key( $track['timeline_group'] ?? 'original' ) ?: 'original' );
            if ( ! preg_match( '/^[a-f0-9]{64}$/', $binding ) ) {
                $file = $this->track_file_name( $track, $versions );
                return new WP_Error( 'unbound_target_subtitle_candidate', $file ? sprintf( 'The subtitles "%s" are not linked to the original subtitles any more. Import them again before publishing.', $file ) : 'Some subtitles are not linked to the original subtitles any more. Import them again before publishing.', [
                    'status' => 409, 'params' => [ 'file' => $file ],
                    'entity_type' => (string) ( $track['entity_type'] ?? '' ),
                    'entity_id' => (int) ( $track['entity_id'] ?? 0 ),
                    'language' => $language,
                    'timeline_group' => (string) ( $track['timeline_group'] ?? 'original' ),
                ] );
            }
            if ( empty( $source_hashes[$key][$binding] ) ) {
                $file = $this->track_file_name( $track, $versions );
                return new WP_Error( 'stale_target_subtitle_candidate', $file ? sprintf( 'The subtitles "%s" were made for an earlier version of the original subtitles. Open them, review them and save them before publishing.', $file ) : 'Some subtitles were made for an earlier version of the original subtitles. Open them, review them and save them before publishing.', [
                    'status' => 409, 'params' => [ 'file' => $file ],
                    'entity_type' => (string) ( $track['entity_type'] ?? '' ),
                    'entity_id' => (int) ( $track['entity_id'] ?? 0 ),
                    'language' => $language,
                    'timeline_group' => (string) ( $track['timeline_group'] ?? 'original' ),
                ] );
            }
        }
        return true;
    }

	/**
	 * Without the Library, a course that holds Library material is refused at request time, never inside a job.
	 *
	 * @param int    $course_id Course identity.
	 * @param object $course Current course row.
	 * @return WP_Error|null Refusal naming the first Library-linked material, or null when none is linked.
	 */
	private function library_material_refusal( int $course_id, object $course ): ?WP_Error {
		if ( IARF_LMS_Connections::library() ) {
			return null;
		}
		global $wpdb;
		$database = $wpdb;
		if ( ! empty( $course->show_in_library ) || ! empty( $course->library_item_id ) ) {
			return $this->library_material_error( (string) ( $course->title ?? '' ) );
		}
		$sql = $database->prepare(
			"SELECT title FROM {$database->prefix}iarf_lms_syllabus WHERE course_id = %d AND library_item_id > 0
			UNION ALL
			SELECT COALESCE(NULLIF(custom_title, ''), original_filename, '') FROM {$database->prefix}iarf_lms_attachments WHERE course_id = %d AND library_item_id > 0
			UNION ALL
			SELECT mt.label FROM {$database->prefix}iarf_lms_media_tracks mt INNER JOIN {$database->prefix}iarf_lms_media_sources ms ON ms.track_id = mt.id WHERE mt.course_id = %d AND ms.library_version_id > 0
			LIMIT 1",
			$course_id,
			$course_id,
			$course_id
		);
		$database->last_error = '';
		$material             = $database->get_var( $sql );
		if ( ! empty( $database->last_error ) ) {
			return $this->publication_persistence_error( 'publication_request' );
		}
		return null === $material ? null : $this->library_material_error( (string) $material );
	}

	private function library_material_error( string $material ): WP_Error {
		$name = '' !== $material ? $material : 'This course';
		return new WP_Error(
			'library_material_not_connected',
			sprintf( '%s is linked to the Library, which is not connected on this site, so the course cannot be published.', $name ),
			[ 'status' => 409, 'params' => [ 'material' => $name ] ]
		);
	}

	/**
	 * Select ordered jobs only from proved current association counts.
	 *
	 * @param int    $course_id Course identity.
	 * @param object $course Current course flags and Library association.
	 * @return array<int,string>|WP_Error Ordered jobs or fixed persistence failure.
	 */
	private function required_job_types( $course_id, $course ) {
		global $wpdb;
		$database = $wpdb;
		try {
			$jobs         = array();
			$uses_library = ! empty( $course->show_in_library ) || ! empty( $course->library_item_id );
			// Without the Library an owned address is published as it is, so only Library-linked attachments plan jobs.
			$attachment_filter = IARF_LMS_Connections::library() ? '' : ' AND library_item_id > 0';
			// Every material needs the projection: a linked one names its Library item,
			// and an owned one (file or external link) is mapped to a new or existing one.
			if ( ! $uses_library ) {
				$sql = $database->prepare(
					"SELECT
                    (SELECT COUNT(*) FROM {$database->prefix}iarf_lms_syllabus WHERE course_id = %d AND library_item_id > 0)
                    + (SELECT COUNT(*) FROM {$database->prefix}iarf_lms_attachments WHERE course_id = %d{$attachment_filter})
                    + (SELECT COUNT(*) FROM {$database->prefix}iarf_lms_media_sources ms INNER JOIN {$database->prefix}iarf_lms_media_tracks mt ON mt.id = ms.track_id WHERE mt.course_id = %d AND ms.library_version_id > 0)",
					$course_id,
					$course_id,
					$course_id
				);
				if ( '' !== $database->last_error ) {
					return $this->publication_persistence_error( 'publication_request' );
				}
				$count = $this->publication_dependency_count( $database, $sql );
				if ( null === $count ) {
					return $this->publication_persistence_error( 'publication_request' );
				}
				$uses_library = $count > 0;
			}
			if ( $uses_library ) {
				$jobs[] = 'library_stage';
			}
			$jobs[] = 'media_validate';
			if ( $uses_library ) {
				$jobs[] = 'caption_publish';
			}
			$sql = $database->prepare( "SELECT COUNT(*) FROM {$database->prefix}iarf_lms_syllabus WHERE course_id = %d AND (publish_to_calendar = 1 OR calendar_event_id > 0 OR zoom_mode <> 'none' OR zoom_meeting_id <> '')", $course_id );
			if ( '' !== $database->last_error ) {
				return $this->publication_persistence_error( 'publication_request' );
			}
			$count = $this->publication_dependency_count( $database, $sql );
			if ( null === $count ) {
				return $this->publication_persistence_error( 'publication_request' );
			}
			if ( $count > 0 ) {
				$jobs[] = 'calendar_zoom';
			}
			$jobs[] = 'promote';
			return $jobs;
		} catch ( Throwable $error ) {
			return $this->publication_persistence_error( 'publication_request' );
		}
	}

	/**
	 * Consume one dependency count and its current mutable driver diagnostic.
	 *
	 * @phpstan-impure
	 * @param wpdb  $database Captured publication connection.
	 * @param mixed $statement Fixed prepared dependency count statement.
	 * @return int|null Proved canonical count or unavailable evidence.
	 */
	private function publication_dependency_count( wpdb $database, $statement ): ?int {
		try {
			if ( ! is_string( $statement ) || '' === $statement ) {
				return null;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required dependency counts must consume the captured transaction connection's current state.
			$raw = $database->get_var( $statement );
			if ( '' !== $database->last_error ) {
				return null;
			}
			return $this->publication_integer( $raw );
		} catch ( Throwable $error ) {
			return null;
		}
	}

    private function build_snapshot( $course_id, $read_only = false ) {
        return ( new IARF_LMS_Publication_Snapshot_Builder() )->build( $course_id, $read_only, $this->last_preview_build_metadata );
    }

    /** Decode and authenticate the exact candidate used by every required job. */
    private function decode_revision_snapshot( $revision ) {
        $json = (string) ( $revision->payload ?? '' );
        $checksum = (string) ( $revision->checksum ?? '' );
        if ( ! $json || ! preg_match( '/^[a-f0-9]{64}$/', $checksum ) || ! hash_equals( $checksum, hash( 'sha256', $json ) ) ) {
            return new WP_Error( 'publication_snapshot_checksum_mismatch', 'The immutable LMS candidate checksum is invalid.' );
        }
        $snapshot = json_decode( $json, true );
        if ( ! is_array( $snapshot ) || empty( $snapshot['course']['id'] ) || (int) $snapshot['course']['id'] !== (int) $revision->course_id ) {
            return new WP_Error( 'publication_snapshot_invalid', 'The immutable LMS candidate is invalid or belongs to another course.' );
        }
        return $snapshot;
    }

	/** Short owned lease before provider work; the final transaction repeats this CAS.
	 *
	 * @param int         $course_id Canonical course identity.
	 * @param object      $revision Exact canonical candidate.
	 * @param object|null $database Original bound connection.
	 * @return true|WP_Error Checked candidate or finite refusal.
	 * @throws RuntimeException On a precommit internal refusal signal.
	 */
	private function assert_candidate_current( $course_id, $revision, $database = null ) {
		global $wpdb;
		$database    = null === $database ? $wpdb : $database;
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $database );
		if ( $wpdb !== $database ) {
			return $this->publication_completion_error( 'publication_candidate_preflight' );
		}
		$started = $transaction->start( 'promotion_preflight' );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$failure          = $this->publication_persistence_error( 'publication_candidate_preflight' );
		$commit_attempted = false;
		try {
			$course    = $this->publication_owned_row( $database, 'courses', array( 'id' => $course_id ), 'publication_candidate_preflight' );
			$candidate = $this->publication_owned_row(
				$database,
				'course_revisions',
				array(
					'id'        => (int) $revision->id,
					'course_id' => $course_id,
				),
				'publication_candidate_preflight'
			);
			$proof     = $this->promotion_candidate_proof( $database, $course, $candidate, $revision );
			if ( is_wp_error( $proof ) ) {
				$failure = $proof;
				throw new RuntimeException(); }
			$this->promotion_owned_guard( $database );
			$commit_attempted = true;
			if ( true !== $transaction->commit() || $wpdb !== $database ) {
				return $this->publication_completion_error( 'publication_candidate_preflight' );
			}
			return true;
		} catch ( Throwable $error ) {
			if ( $commit_attempted ) {
				return $this->publication_completion_error( 'publication_candidate_preflight' );
			}
			return $this->publication_abort( $database, $transaction, $failure, 'publication_candidate_preflight' );
		}
	}

	/** Prove exact candidate identity, bytes and the current explicit principal.
	 *
	 * @param object                            $database Original bound connection.
	 * @param array<string,mixed>|WP_Error|null $course Locked current course.
	 * @param array<string,mixed>|WP_Error|null $candidate Locked exact candidate.
	 * @param object                            $revision Original canonical candidate.
	 * @return true|WP_Error Current proof or finite refusal.
	 */
	private function promotion_candidate_proof( $database, $course, $candidate, $revision ) {
		if ( is_wp_error( $course ) ) {
			return $course;
		}
		if ( is_wp_error( $candidate ) ) {
			return $candidate;
		}
		if ( null === $course || null === $candidate || 'candidate' !== $course['publication_state'] || 'candidate' !== $candidate['revision_state'] ) {
			return new WP_Error( 'publication_candidate_stale', 'The publication candidate is no longer promotable.', array( 'status' => 409 ) );
		}
		foreach ( array( 'id', 'course_id', 'content_revision' ) as $field ) {
			$expected = $this->publication_integer( $revision->$field ?? null );
			if ( null === $expected || $expected !== $this->publication_integer( $candidate[ $field ] ) ) {
				return new WP_Error( 'publication_candidate_stale', 'The publication candidate changed.', array( 'status' => 409 ) );
			}
		}
		if ( $this->publication_integer( $course['id'] ) !== $this->publication_integer( $candidate['course_id'] ) || $this->publication_integer( $course['content_revision'] ) !== $this->publication_integer( $candidate['content_revision'] ) ) {
			return new WP_Error( 'publication_candidate_stale', 'A newer draft superseded this publication candidate.', array( 'status' => 409 ) );
		}
		if ( ! is_string( $revision->payload ?? null ) || ! is_string( $revision->checksum ?? null ) || $candidate['payload'] !== $revision->payload || $candidate['checksum'] !== $revision->checksum || ! preg_match( '/^[a-f0-9]{64}$/D', $candidate['checksum'] ) || ! hash_equals( $candidate['checksum'], hash( 'sha256', $candidate['payload'] ) ) ) {
			return new WP_Error( 'publication_snapshot_checksum_mismatch', 'The immutable LMS candidate checksum is invalid.', array( 'status' => 409 ) );
		}
		$actor = $this->publication_integer( $candidate['author_user_id'] );
		if ( null === $actor || $actor < 1 || $actor !== $this->publication_integer( $revision->author_user_id ?? null ) || get_current_user_id() !== $actor || ! IARF_LMS_Access_Policy::can_manage( (object) $course, $actor ) || get_current_user_id() !== $actor ) {
			return new WP_Error( 'publication_forbidden', 'You are not allowed to publish this course.', array( 'status' => 403 ) );
		}
		$this->promotion_owned_guard( $database );
		return true;
	}

	/** Guard the original binding and active owner around fixed borrowed helpers.
	 *
	 * @param object $database Original bound connection.
	 * @param bool   $diagnostic Also verify the immediate helper diagnostic.
	 * @return void
	 * @throws RuntimeException On uncertain owner evidence.
	 */
	private function promotion_owned_guard( $database, $diagnostic = false ) {
		global $wpdb;
		if ( $wpdb !== $database || ( $diagnostic && '' !== $database->last_error ) || true !== ( new IARF_Database_Transaction_Control( $database ) )->transaction_state() ) {
			throw new RuntimeException( 'Publication owner could not be verified.' );
		}
	}

	/** Refuse provider work or compensation on an uncertain detached connection.
	 *
	 * @param object $database Original bound connection.
	 * @return true|WP_Error Detached evidence or unknown outcome.
	 */
	private function promotion_detached_proof( $database ) {
		global $wpdb;
		if ( $wpdb !== $database || false !== ( new IARF_Database_Transaction_Control( $database ) )->transaction_state() ) {
			return $this->publication_completion_error( 'publication_promotion' );
		}
		return true;
	}

	/**
	 * Read the mutable immediate driver diagnostic before any state probe.
	 *
	 * @phpstan-impure
	 * @param object $database Original bound connection.
	 * @return mixed Immediate mutable diagnostic.
	 */
	private function promotion_driver_error( $database ) {
		return $database->last_error; }

	/** Checked finite count proof for the exact promotion write footprint.
	 *
	 * @param object $database Original bound connection.
	 * @param int    $revision_id Canonical immutable identity.
	 * @return bool|WP_Error Exact job presence or finite refusal.
	 */
	private function promotion_has_library_job( $database, $revision_id ) {
		global $wpdb;
		if ( $wpdb !== $database ) {
			return $this->publication_persistence_error( 'publication_promotion' );
		}
		try {
			$database->last_error = '';
			$sql                  = $database->prepare( 'SELECT COUNT(*) FROM %i WHERE revision_id = %d AND job_type = %s', $database->prefix . 'iarf_lms_sync_jobs', $revision_id, 'library_stage' );
			if ( ! is_string( $sql ) || '' === $sql || '' !== $this->promotion_driver_error( $database ) ) {
				return $this->publication_persistence_error( 'publication_promotion' );
			}
			$database->last_error = '';
			$count                = $database->get_var( $sql );
			if ( $wpdb !== $database || '' !== $this->promotion_driver_error( $database ) || null === $this->publication_integer( $count ) ) {
				return $this->publication_persistence_error( 'publication_promotion' );
			}
			return $this->publication_integer( $count ) > 0;
		} catch ( Throwable $error ) {
			return $this->publication_persistence_error( 'publication_promotion' );
		}
	}

	/** Check mandatory revision writes and preserve every immutable history field.
	 *
	 * @param object                        $database Original bound connection.
	 * @param object                        $revision Locked immutable preimage.
	 * @param array<string,int|string|null> $data Exact mandatory mutation.
	 * @param string                        $state Exact current state.
	 * @return true|WP_Error Exact current readback or finite refusal.
	 */
	private function promotion_update_revision( $database, $revision, array $data, $state ) {
		$this->promotion_owned_guard( $database );
		$database->last_error = '';
		$updated              = $database->update(
			$database->prefix . 'iarf_lms_course_revisions',
			$data,
			array(
				'id'             => (int) $revision->id,
				'course_id'      => (int) $revision->course_id,
				'revision_state' => $state,
			)
		);
		if ( '' !== $this->promotion_driver_error( $database ) || ! in_array( $updated, array( 0, 1 ), true ) || ( 0 === $updated && 'superseded' !== $state ) ) {
			return $this->publication_persistence_error( 'publication_promotion' );
		}
		$row = $this->publication_owned_row(
			$database,
			'course_revisions',
			array(
				'id'        => (int) $revision->id,
				'course_id' => (int) $revision->course_id,
			),
			'publication_promotion'
		);
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( null === $row ) {
			return $this->publication_persistence_error( 'publication_promotion' );
		}
		foreach ( array_merge( (array) $revision, $data ) as $field => $value ) {
			$actual = is_int( $value ) ? $this->publication_integer( $row[ $field ] ?? null ) : ( $row[ $field ] ?? null );
			if ( $actual !== $value ) {
				return $this->publication_persistence_error( 'publication_promotion' );
			}
		}
		return true;
	}
    private function schedule_job( $job_id, $delay, $force = false ) {
        $timestamp = time() + max( 0, (int) $delay );
        $args = [ 'job_id' => (int) $job_id ];
        // One pending delivery per job, forced or not. A second one would only double-execute, and the
        // atomic claim in process_job() decides which run does the work. A running delivery does not block
        // the delivery it schedules for its own next attempt.
        if ( false !== IARF_Pending_Action::schedule( self::ACTION_HOOK, $args, self::ACTION_GROUP, $timestamp ) ) return;
        if ( ! wp_next_scheduled( self::ACTION_HOOK, $args ) ) {
            wp_schedule_single_event( $timestamp, self::ACTION_HOOK, $args );
        }
    }

    private function unschedule_job( $job_id ) {
        $args = [ 'job_id' => (int) $job_id ];
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::ACTION_HOOK, $args, self::ACTION_GROUP );
        }
        if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
            wp_clear_scheduled_hook( self::ACTION_HOOK, $args );
        }
    }

    private function claim_job( $job, $enforce_due_time = true ) {
        return ( new IARF_LMS_Publication_Job_Lease_Store() )->claim( $job, $enforce_due_time );
    }

    /** Stop this delivery when lease ownership or renewal cannot be established. */
    private function is_job_lease_failure( $result ) {
        return is_wp_error( $result ) && in_array( $result->get_error_code(), [ 'publication_job_lease_lost', 'publication_job_heartbeat_failed' ], true );
    }

    /**
     * Stop a job that has used its documented attempts without a result. A publication
     * revision fails with it, except for the optional caption sync and cleanup jobs.
     */
    private function dead_letter_exhausted_job( $job, $revision, $lease_token ) {
        $message = 'The job has used all its attempts and its last run ended without a result, most likely a time limit or a fatal error. It was not run again.';
        if ( ! in_array( (string) $job->job_type, [ 'caption_cleanup', self::DEFERRED_CAPTION_JOB_TYPE ], true ) ) {
            $failed = $this->fail_revision( $revision, 'publication_attempts_exhausted', $message, (int) $job->id, $lease_token );
            if ( is_wp_error( $failed ) ) return;
        }
        $this->finish_leased_job( (int) $job->id, $lease_token, [
            'job_status' => 'dead_letter', 'locked_at' => null, 'lease_token' => null,
            'last_error' => $message, 'next_attempt_at' => null,
            'completed_at' => current_time( 'mysql', true ),
        ] );
    }

    /**
     * Claim a job that is being set aside. A failed job that still owns Zoom or calendar work is scheduled
     * like any other retry and waits for its due time; other stale jobs converge at once.
     */
    private function claim_stale_job( $job ) {
        $owns_external_work = 'failed' === (string) $job->job_status && self::journal_records_external_effects( $job->before_state ?? null );
        $lease_token = $this->claim_job( $job, $owns_external_work );
        if ( ! is_string( $lease_token ) ) return null;
        $job->attempts = (int) ( $job->attempts ?? 0 ) + 1;
        return $lease_token;
    }

    /** Retry a failed undo on the job's retry schedule. After the last attempt the job is set aside instead. */
    private function retry_or_dead_letter_undo( $job, $revision, $lease_token, WP_Error $error ) {
        if ( (int) $job->attempts > count( self::RETRY_DELAYS ) ) {
            $this->dead_letter_undo_job( $job, $revision, $lease_token );
            return;
        }
        $delay = self::RETRY_DELAYS[ min( count( self::RETRY_DELAYS ) - 1, max( 0, (int) $job->attempts - 1 ) ) ];
        $saved = $this->finish_leased_job( (int) $job->id, $lease_token, [
            'job_status' => 'failed', 'locked_at' => null, 'lease_token' => null,
            'last_error' => $error->get_error_message(), 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + $delay ),
        ] );
        if ( $saved ) $this->schedule_job( (int) $job->id, $delay, true );
    }

    /**
     * Set aside a job whose undo cannot finish. Its journal stays, so the Zoom meetings and calendar events
     * it left can be removed by hand. The revision it belongs to is not changed; the course's managers are told once.
     */
    private function dead_letter_undo_job( $job, $revision, $lease_token ) {
        $message = 'Removing the Zoom meetings and calendar events of this publication did not finish after all its attempts. It was not run again.';
        $saved = $this->finish_leased_job( (int) $job->id, $lease_token, [
            'job_status' => 'dead_letter', 'locked_at' => null, 'lease_token' => null,
            'last_error' => $message, 'next_attempt_at' => null, 'completed_at' => current_time( 'mysql', true ),
        ] );
        if ( ! $saved ) return;
        $this->unschedule_job( (int) $job->id );
        $this->notify_undo_left_items( $job, $revision );
    }

    /** Tell the course's managers which Zoom meetings and calendar events of this publication may still exist. */
    private function notify_undo_left_items( $job, $revision ) {
        global $wpdb;
        $journal = json_decode( (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT before_state FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE id = %d",
            (int) $job->id
        ) ), true );
        $course = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", (int) $revision->course_id ) );
        if ( ! $course || ! is_array( $journal ) ) return;
        $items = [];
        foreach ( (array) ( $journal['integration_operations'] ?? [] ) as $key => $operation ) {
            $operation = (array) $operation;
            if ( ! preg_match( '/^(zoom|calendar):create:\d+$/', (string) $key, $match ) ) continue;
            if ( ! in_array( (string) ( $operation['status'] ?? '' ), [ 'executing', 'completed', 'compensating' ], true ) ) continue;
            $before = (array) ( $operation['before'] ?? [] );
            $items[] = [ 'kind' => $match[1], 'title' => (string) ( $before['title'] ?? '' ) ];
        }
        if ( $items ) IARF_LMS_Publication_Notices::remaining_work( $course, $items, 'publication_undo_' . (int) $job->id );
    }

    private function heartbeat_job_lease( $job_id, $lease_token ) {
        return ( new IARF_LMS_Publication_Job_Lease_Store() )->heartbeat( $job_id, $lease_token );
    }

    private function finish_leased_job( $job_id, $lease_token, array $data ) {
        return ( new IARF_LMS_Publication_Job_Lease_Store() )->finish( $job_id, $lease_token, $data );
    }

    /**
     * A worker can already be executing when a newer draft supersedes its
     * revision. Once that worker returns, converge it to cancelled and never
     * recreate the retry that supersession just removed.
     */
    private function terminalize_superseded_running_job( $revision_id, $job_id, $lease_token, $duration_ms ) {
        global $wpdb;
        $state = (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT revision_state FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE id = %d",
            (int) $revision_id
        ) );
        if ( 'superseded' !== $state ) return false;
        $saved = $this->finish_leased_job( $job_id, $lease_token, [
            'job_status' => 'cancelled',
            'locked_at' => null,
            'lease_token' => null,
            'next_attempt_at' => null,
            'last_error' => 'A newer draft superseded this publication candidate while the job was running.',
            'completed_at' => current_time( 'mysql', true ),
            'duration_ms' => (int) $duration_ms,
        ] );
        if ( $saved ) $this->unschedule_job( $job_id );
        return $saved;
    }

    private function fail_revision( $revision, $code, $message, $job_id, $lease_token, $options = [] ) {
        global $wpdb;
        $skip_caption_compensation = ! empty( $options['skip_caption_compensation'] );
        $guard = $this->heartbeat_job_lease( $job_id, $lease_token );
        if ( is_wp_error( $guard ) ) return $guard;
        $integration_compensation = $this->compensate_revision_integrations( $revision, $job_id, $lease_token );
        if ( $this->is_job_lease_failure( $integration_compensation ) ) return $integration_compensation;
        $guard = $this->heartbeat_job_lease( $job_id, $lease_token );
        if ( is_wp_error( $guard ) ) return $guard;
        // Quota-exhausted terminal failures retain staged caption drafts
        // for resume instead of deleting resumable provider work while the
        // quota is still out. Ordinary failures compensate as before.
        $caption_compensation = $skip_caption_compensation
            ? true
            : $this->compensate_revision_captions( (object) [ 'id' => (int) $revision->course_id ], $revision );
        if ( $this->is_job_lease_failure( $caption_compensation ) ) return $caption_compensation;
        if ( is_wp_error( $integration_compensation ) || is_wp_error( $caption_compensation ) ) {
            $details = [];
            if ( is_wp_error( $integration_compensation ) ) $details[] = $integration_compensation->get_error_message();
            if ( is_wp_error( $caption_compensation ) ) $details[] = $caption_compensation->get_error_message();
            $code = 'compensation_failed';
            $message .= ' Required compensation needs manual retry: ' . implode( ' ', $details );
        }
        $guard = $this->heartbeat_job_lease( $job_id, $lease_token );
        if ( is_wp_error( $guard ) ) return $guard;
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) return new WP_Error( 'publication_failure_state_failed', 'The failed publication state could not be saved. Please retry.', [ 'status' => 503, 'retryable' => true ] );
        try {
            $owned = $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}iarf_lms_sync_jobs
                 WHERE id = %d AND lease_token = %s AND job_status = 'running' FOR UPDATE",
                (int) $job_id,
                (string) $lease_token
            ) );
            if ( ! $owned ) throw new DomainException( 'publication_job_lease_lost' );
            $revision_state = (string) $wpdb->get_var( $wpdb->prepare(
                "SELECT revision_state FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE id = %d FOR UPDATE",
                (int) $revision->id
            ) );
            if ( 'candidate' !== $revision_state ) {
                if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not release the terminal publication revision check.' );
                return true;
            }
            $course = $wpdb->get_row( $wpdb->prepare( "SELECT published_revision_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d FOR UPDATE", $revision->course_id ) );
            if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_course_revisions', [ 'revision_state' => 'failed', 'failure_code' => sanitize_key( $code ), 'failure_message' => $message ], [ 'id' => (int) $revision->id, 'revision_state' => 'candidate' ] ) ) throw new RuntimeException( 'Could not fail the publication revision.' );
            if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_courses', [ 'publication_state' => ! empty( $course->published_revision_id ) ? 'published' : 'draft', 'sync_state' => 'sync_failed', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => (int) $revision->course_id ] ) ) throw new RuntimeException( 'Could not retain the last-known-good course state.' );
            if ( false === $this->cancel_runnable_revision_jobs( (int) $revision->id, 'A required publication job dead-lettered; later jobs were cancelled.' ) ) throw new RuntimeException( 'Could not terminalize later publication jobs.' );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the failed publication state.' );
        } catch ( DomainException $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'publication_job_lease_lost', 'Another worker now owns this publication job.', [ 'status' => 409 ] );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'publication_failure_state_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        /**
         * Fires after a publication has failed for good and the failure has been saved.
         * The course keeps its last published version, or stays a draft if it has none.
         */
        do_action( 'iarf_lms_publication_failed', (int) $revision->course_id, (int) $revision->id, $code, $message );
        return true;
    }

    private function cancel_stale_revision( $revision, $message, $job_id, $lease_token ) {
        global $wpdb;
        $guard = $this->heartbeat_job_lease( $job_id, $lease_token );
        if ( is_wp_error( $guard ) ) return $guard;
        $integration_compensation = $this->compensate_revision_integrations( $revision, $job_id, $lease_token );
        if ( $this->is_job_lease_failure( $integration_compensation ) ) return $integration_compensation;
        $guard = $this->heartbeat_job_lease( $job_id, $lease_token );
        if ( is_wp_error( $guard ) ) return $guard;
        $caption_compensation = $this->compensate_revision_captions( (object) [ 'id' => (int) $revision->course_id ], $revision );
        if ( is_wp_error( $integration_compensation ) || is_wp_error( $caption_compensation ) ) {
            $details = [];
            if ( is_wp_error( $integration_compensation ) ) $details[] = $integration_compensation->get_error_message();
            if ( is_wp_error( $caption_compensation ) ) $details[] = $caption_compensation->get_error_message();
            return new WP_Error( 'publication_compensation_failed', implode( ' ', $details ) );
        }
        $guard = $this->heartbeat_job_lease( $job_id, $lease_token );
        if ( is_wp_error( $guard ) ) return $guard;
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) return new WP_Error( 'publication_stale_state_failed', 'The stale publication state could not be saved. Please retry.', [ 'status' => 503, 'retryable' => true ] );
        try {
            $owned = $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}iarf_lms_sync_jobs
                 WHERE id = %d AND lease_token = %s AND job_status = 'running' FOR UPDATE",
                (int) $job_id,
                (string) $lease_token
            ) );
            if ( ! $owned ) throw new DomainException( 'publication_job_lease_lost' );
            $course = $wpdb->get_row( $wpdb->prepare( "SELECT published_revision_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d FOR UPDATE", $revision->course_id ) );
            if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_course_revisions', [ 'revision_state' => 'superseded', 'failure_code' => 'stale_revision', 'failure_message' => $message ], [ 'id' => (int) $revision->id ] ) ) throw new RuntimeException( 'Could not supersede the stale publication revision.' );
            if ( false === $this->cancel_runnable_revision_jobs( (int) $revision->id, $message ) ) throw new RuntimeException( 'Could not terminalize stale publication jobs.' );
            if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_courses', [
                'publication_state' => ! empty( $course->published_revision_id ) ? 'published' : 'draft',
                'sync_state' => 'dirty',
                'updated_at' => gmdate( 'Y-m-d H:i:s' ),
            ], [ 'id' => (int) $revision->course_id ] ) ) throw new RuntimeException( 'Could not restore the course draft state.' );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit stale publication cancellation.' );
        } catch ( DomainException $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'publication_job_lease_lost', 'Another worker now owns this publication job.', [ 'status' => 409 ] );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'publication_stale_state_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        return true;
    }

    /** Terminalize one stale transport delivery without disturbing history. */
    private function terminalize_job( $job_id, $message, $lease_token ) {
        global $wpdb;
        return $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_lms_sync_jobs
             SET job_status = 'cancelled', locked_at = NULL, lease_token = NULL, next_attempt_at = NULL,
                 last_error = %s, completed_at = COALESCE(completed_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP()
             WHERE id = %d AND lease_token = %s AND job_status = 'running'",
            (string) $message,
            (int) $job_id,
            (string) $lease_token
        ) );
    }

    /**
     * A journal operation in these states may have left a Zoom meeting or a calendar
     * event behind. A journal that cannot be read counts as one, so the job is kept.
     */
    private static function journal_records_external_effects( $before_state ): bool {
        $before_state = (string) ( $before_state ?? '' );
        if ( '' === $before_state ) return false;
        $journal = json_decode( $before_state, true );
        if ( ! is_array( $journal ) ) return true;
        foreach ( (array) ( $journal['integration_operations'] ?? [] ) as $operation ) {
            if ( in_array( (string) ( (array) $operation )['status'] ?? '', [ 'executing', 'completed', 'compensating' ], true ) ) return true;
        }
        return false;
    }

    /**
     * Cancel only work that has not completed. Succeeded jobs remain immutable
     * audit evidence for the candidate; the dead-letter job also remains the
     * explicit failure record. A list of job ids limits the cancellation to them.
     */
    private function cancel_runnable_revision_jobs( $revision_id, $message, ?array $job_ids = null ) {
        global $wpdb;
        $scope  = '';
        $values = [ (string) $message, (int) $revision_id ];
        if ( null !== $job_ids ) {
            if ( [] === $job_ids ) return 0;
            $scope  = ' AND id IN (' . implode( ',', array_fill( 0, count( $job_ids ), '%d' ) ) . ')';
            $values = array_merge( $values, array_map( 'intval', $job_ids ) );
        }
        return $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_lms_sync_jobs
             SET job_status = 'cancelled', locked_at = NULL, next_attempt_at = NULL,
                 lease_token = NULL,
                 last_error = CASE WHEN last_error IS NULL OR last_error = '' THEN %s ELSE last_error END,
                 completed_at = COALESCE(completed_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP()
             WHERE revision_id = %d AND job_status IN ('queued','failed')" . $scope,
            ...$values
        ) );
    }
}
