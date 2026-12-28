<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * LMS-owned authority boundary for Library projections.
 *
 * This deliberately exposes decisions rather than LMS records so a consumer
 * never needs to couple itself to LMS tables, mutable course rows, or the
 * publication lifecycle.
 */
final class IARF_LMS_Library_Gateway {
    public const CONTRACT_VERSION = 1;

    /** @var array<string,mixed>|null */
    private static $readiness_cache = null;

    public static function contract_version() {
        return self::CONTRACT_VERSION;
    }

    /**
     * Report whether the immutable LMS publication authority can be used.
     * This method is read-only: migrations remain an explicit operator action.
     */
    public static function readiness() {
        if ( null !== self::$readiness_cache ) {
            return self::$readiness_cache;
        }

        $installed_version = '';
        $required_version = '';

        try {
            $dependency = self::dependency_status();
            if ( ! $dependency['ready'] ) {
                return self::$readiness_cache = self::readiness_result( false, 'incompatible', $dependency['reason'], $installed_version, $required_version );
            }

            $required_version = (string) IARF_LMS_DB_Installer::db_version();
            if ( '' === $required_version || ! function_exists( 'get_option' ) ) {
                return self::$readiness_cache = self::readiness_result( false, 'degraded', 'runtime_unavailable', $installed_version, $required_version );
            }

            $installed_version = (string) get_option( 'iarf_lms_db_version', '0' );
            if ( ! version_compare( $installed_version, $required_version, '>=' ) ) {
                return self::$readiness_cache = self::readiness_result( false, 'schema_unready', 'db_version_behind', $installed_version, $required_version );
            }

            foreach ( [
                'iarf_lms_localization_migration_pending',
                'iarf_lms_state_migration_pending',
                'iarf_lms_learning_migration_pending',
            ] as $option_name ) {
                if ( self::option_is_pending( get_option( $option_name, '1' ) ) ) {
                    return self::$readiness_cache = self::readiness_result( false, 'migration_pending', 'migration_pending', $installed_version, $required_version );
                }
            }

            $schema_ready = self::schema_ready();
            if ( null === $schema_ready ) {
                return self::$readiness_cache = self::readiness_result( false, 'degraded', 'database_unavailable', $installed_version, $required_version );
            }
            if ( ! $schema_ready ) {
                return self::$readiness_cache = self::readiness_result( false, 'schema_unready', 'schema_missing', $installed_version, $required_version );
            }

            return self::$readiness_cache = self::readiness_result( true, 'ready', 'ready', $installed_version, $required_version );
        } catch ( Throwable $error ) {
            return self::$readiness_cache = self::readiness_result( false, 'degraded', 'readiness_failed', $installed_version, $required_version );
        }
    }

    /**
     * Authorize a Library projection without disclosing LMS records.
     */
    public static function authorize_projection( $course_id, $action, $user_id = null ) {
        $normalized_course_id = 0;

        try {
            $normalized_course_id = self::course_id( $course_id );
            $user_id = self::user_id( $user_id );
            $action = (string) $action;

            if ( ! in_array( $action, [ 'overview', 'content' ], true ) ) {
                return self::decision_result( 'unavailable', 'invalid_action', $normalized_course_id, 0 );
            }

            $readiness = self::readiness();
            if ( empty( $readiness['ready'] ) ) {
                return self::decision_result( 'unavailable', (string) $readiness['status'], $normalized_course_id, 0 );
            }

            $current_course = IARF_LMS_Access_Policy::course( $normalized_course_id );
            if ( ! is_object( $current_course ) || $normalized_course_id < 1 || (int) ( $current_course->id ?? 0 ) !== $normalized_course_id ) {
                return self::decision_result( 'not_published', 'course_not_found', $normalized_course_id, 0 );
            }

            $status = (string) ( $current_course->status ?? '' );
            if ( ! in_array( $status, [ 'published', 'archived' ], true ) ) {
                return self::decision_result( 'not_published', 'lifecycle_not_published', $normalized_course_id, 0 );
            }

            $published_revision_id = (int) ( $current_course->published_revision_id ?? 0 );
            if ( $published_revision_id < 1 ) {
                return self::decision_result( 'not_published', 'published_revision_missing', $normalized_course_id, 0 );
            }

            $publication = new IARF_LMS_Publication_Service();
            $snapshot = 'archived' === $status
                ? $publication->get_last_published_snapshot( $normalized_course_id )
                : $publication->get_published_snapshot( $normalized_course_id );
            $snapshot_course = self::snapshot_course( $snapshot, $normalized_course_id, $status, $published_revision_id );
            if ( ! $snapshot_course ) {
                return self::decision_result( 'not_published', 'published_snapshot_unavailable', $normalized_course_id, $published_revision_id );
            }

            // Working readers keep the existing LMS-only content bypass: assigned
            // translators, declared reviewers and claimed invitations, in the
            // languages translation access grants them. The Library receives
            // only this decision, never the assignment data.
            if ( self::is_working_reader( $current_course, $normalized_course_id, $user_id ) ) {
                return self::decision_result( 'allow', 'translator_assigned', $normalized_course_id, $published_revision_id );
            }

            $allowed = 'overview' === $action
                ? IARF_LMS_Access_Policy::can_view_overview( $snapshot_course, $user_id )
                : IARF_LMS_Access_Policy::can_view_content( $snapshot_course, $user_id );

            return self::decision_result(
                $allowed ? 'allow' : 'deny',
                $allowed ? 'policy_allowed' : 'policy_denied',
                $normalized_course_id,
                $published_revision_id
            );
        } catch ( Throwable $error ) {
            return self::decision_result( 'unavailable', 'authorization_failed', $normalized_course_id, 0 );
        }
    }

	/**
	 * Optional v1 authority for one canonical published Library media version.
	 * This does not inherit the projection translator or archived bypasses.
	 *
	 * @param mixed $course_id Course identifier.
	 * @param mixed $library_version_id Canonical version identifier.
	 * @param mixed $user_id Explicit principal; zero is anonymous.
	 * @return array<string,mixed>
	 */
	public static function authorize_published_media_read( $course_id, $library_version_id, $user_id = null ) {
		$course_id  = max( 0, self::media_integer( $course_id, 1 ) );
		$version_id = max( 0, self::media_integer( $library_version_id, 1 ) );
		try {
			if ( null === $user_id && function_exists( 'get_current_user_id' ) ) {
				$user_id = get_current_user_id();
			}
			$user_id = self::media_integer( $user_id, 0 );
			if ( $course_id < 1 || $version_id < 1 || $user_id < 0 ) {
				return self::media_result( 'deny', 'invalid_request', $course_id, $version_id );
			}
			$readiness = self::readiness();
			if ( empty( $readiness['ready'] ) ) {
				return self::media_result( 'unavailable', (string) $readiness['status'], $course_id, $version_id );
			}
			$course = IARF_LMS_Access_Policy::course( $course_id );
			if ( ! is_object( $course ) || self::media_integer( $course->id ?? null, 1 ) !== $course_id ) {
				return self::media_result( 'deny', 'course_not_found', $course_id, $version_id );
			}
			if ( 'published' !== ( $course->status ?? null ) ) {
				return self::media_result( 'deny', 'lifecycle_not_published', $course_id, $version_id );
			}
			$revision_id = self::media_integer( $course->published_revision_id ?? null, 1 );
			if ( $revision_id < 1 ) {
				return self::media_result( 'deny', 'published_revision_missing', $course_id, $version_id );
			}
			global $wpdb;
			try {
				$snapshot = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( $course_id );
			} catch ( Throwable $error ) {
				return self::media_result( 'unavailable', 'publication_read_failed', $course_id, $version_id );
			}
			if ( ! empty( $wpdb->last_error ) ) {
				return self::media_result( 'unavailable', 'publication_read_failed', $course_id, $version_id );
			}
			$snapshot_course = self::snapshot_course( $snapshot, $course_id, 'published', $revision_id );
			if ( ! $snapshot_course || self::media_integer( $snapshot['course']['id'] ?? null, 1 ) !== $course_id || ! is_array( $snapshot['media_tracks'] ?? null ) || ! array_is_list( $snapshot['media_tracks'] ) ) {
				return self::media_result( 'deny', 'published_snapshot_unavailable', $course_id, $version_id );
			}
			$found  = false;
			$ready  = false;
			$usable = array();
			foreach ( $snapshot['media_tracks'] as $track ) {
				if ( ! is_array( $track ) || self::media_integer( $track['course_id'] ?? null, 1 ) < 1 || ! is_string( $track['readiness_status'] ?? null ) || ! is_array( $track['sources'] ?? null ) || ! array_is_list( $track['sources'] ) ) {
					return self::media_result( 'deny', 'published_snapshot_unavailable', $course_id, $version_id );
				}
				foreach ( $track['sources'] as $source ) {
					if ( ! is_array( $source ) || self::media_integer( $source['library_version_id'] ?? null, 0 ) < 0 || ! is_string( $source['readiness_status'] ?? null ) ) {
						return self::media_result( 'deny', 'published_snapshot_unavailable', $course_id, $version_id );
					}
					if ( self::media_integer( $track['course_id'] ?? null, 1 ) !== $course_id || self::media_integer( $source['library_version_id'] ?? null, 1 ) !== $version_id ) {
						continue;
					}
					$found = true;
					if ( 'ready' === $track['readiness_status'] && 'ready' === $source['readiness_status'] ) {
						$ready    = true;
						$usable[] = $track;
					}
				}
			}
			if ( ! $found || ! $ready ) {
				return self::media_result( 'deny', $found ? 'published_source_unready' : 'published_source_not_found', $course_id, $version_id );
			}
			$allowed = IARF_LMS_Access_Policy::can_view_content( $snapshot_course, $user_id );
			if ( ! $allowed && class_exists( 'IARF_LMS_Share_Access' ) ) {
				// The Library knows one reason to allow, so a share link gives the same one.
				$share   = IARF_LMS_Share_Access::grant_for( $course_id, $snapshot );
				$allowed = $share && array() !== array_filter( $usable, array( $share, 'opens_track' ) );
			}
			if ( ! empty( $wpdb->last_error ) ) {
				return self::media_result( 'unavailable', 'authorization_failed', $course_id, $version_id );
			}
			return self::media_result( $allowed ? 'allow' : 'deny', $allowed ? 'published_content_allowed' : 'policy_denied', $course_id, $version_id );
		} catch ( Throwable $error ) {
			return self::media_result( 'unavailable', 'authorization_failed', $course_id, $version_id );
		}
	}

	/**
	 * Normalize an exact nonnegative identifier without overflow or coercion.
	 *
	 * @param mixed $value Identifier input.
	 * @param int   $minimum Smallest accepted value.
	 * @return int
	 */
	private static function media_integer( $value, $minimum ) {
		if ( ! is_int( $value ) && ( ! is_string( $value ) || ! preg_match( '/^(?:0|[1-9][0-9]*)$/', $value ) ) ) {
			return -1;
		}
		$value = filter_var( $value, FILTER_VALIDATE_INT );
		return false !== $value && $value >= $minimum ? $value : -1;
	}

	/**
	 * Return the exact version authority envelope.
	 *
	 * @param string $decision Decision.
	 * @param string $reason Finite reason.
	 * @param int    $course_id Course identifier.
	 * @param int    $version_id Version identifier.
	 * @return array<string,mixed>
	 */
	private static function media_result( $decision, $reason, $course_id, $version_id ) {
		return array(
			'decision'           => $decision,
			'reason'             => $reason,
			'course_id'          => $course_id,
			'library_version_id' => $version_id,
			'contract_version'   => self::CONTRACT_VERSION,
		);
	}

    /**
     * Resolve a canonical LMS course URL only after overview authority allows it.
     */
    public static function canonical_url( $course_id, $user_id = 0 ) {
        $normalized_course_id = 0;
        $authorization = self::decision_result( 'unavailable', 'canonical_url_unavailable', $normalized_course_id, 0 );

        try {
            $normalized_course_id = self::course_id( $course_id );
            $authorization = self::authorize_projection( $normalized_course_id, 'overview', $user_id );
            $authorization['url'] = '';
            if ( 'allow' !== $authorization['decision'] ) {
                return $authorization;
            }

            $course = IARF_LMS_Access_Policy::course( $normalized_course_id );
            if ( ! is_object( $course ) || (int) ( $course->id ?? 0 ) !== $normalized_course_id ) {
                return self::canonical_unavailable( $authorization, 'canonical_course_unavailable' );
            }

            $url = IARF_LMS_Permalink_Service::course_url( $course );
            if ( ! is_string( $url ) || '' === $url ) {
                return self::canonical_unavailable( $authorization, 'canonical_url_unavailable' );
            }

            $authorization['url'] = $url;
            return $authorization;
        } catch ( Throwable $error ) {
            return self::canonical_unavailable( $authorization, 'canonical_url_unavailable' );
        }
    }

    /** @var array<int,array<string,mixed>> */
    private static $public_author_courses_cache = [];

    /** Seconds a stored author map may serve; publish, withdraw and delete clear it at once. */
    const PUBLIC_AUTHOR_COURSES_TTL = 300;

    /** Option that numbers the generation every stored author map is keyed by. */
    const PUBLIC_AUTHOR_COURSES_GENERATION = 'iarf_lms_public_author_courses_generation';

    /** @var int */
    private static $public_author_scan_max_pages = 10000;

    /** The generation that stored author maps are keyed by; see forget_public_author_courses(). */
    private static function public_author_courses_generation() {
        return function_exists( 'get_option' ) ? (int) get_option( self::PUBLIC_AUTHOR_COURSES_GENERATION, 0 ) : 0;
    }

    /**
     * Forget every author map a later read may serve. Called when a course is
     * published, withdrawn or deleted: the only changes that move a course in or
     * out of an author's list. The stored maps are keyed by the generation, so
     * bumping it makes them unreachable at once.
     */
    public static function forget_public_author_courses() {
        self::$public_author_courses_cache = [];
        if ( function_exists( 'update_option' ) ) {
            update_option( self::PUBLIC_AUTHOR_COURSES_GENERATION, self::public_author_courses_generation() + 1, 'yes' );
        }
    }

    private static function public_author_courses_store_key( $author_id, $generation ) {
        return 'iarf_lms_author_courses_' . (int) $generation . '_' . (int) $author_id;
    }

    /** A stored map for this author and generation, or null. Only successful maps are stored. */
    private static function stored_public_author_courses( $author_id, $generation ) {
        if ( ! function_exists( 'get_transient' ) ) {
            return null;
        }
        $stored = get_transient( self::public_author_courses_store_key( $author_id, $generation ) );
        if ( ! is_array( $stored ) || (int) ( $stored['author_id'] ?? 0 ) !== (int) $author_id || ! array_key_exists( 'courses', $stored ) ) {
            return null;
        }
        return $stored;
    }

    private static function store_public_author_courses( $author_id, $generation, array $result ) {
        if ( empty( $result['ready'] ) || ! function_exists( 'set_transient' ) ) {
            return;
        }
        set_transient( self::public_author_courses_store_key( $author_id, $generation ), $result, self::PUBLIC_AUTHOR_COURSES_TTL );
    }

    /**
     * List every published-course public card credited to one Library author.
     *
     * Optional v1 capability for Library author profiles. Public only:
     * matched candidates are gated through actor-0 overview and canonical
     * authority, drafts are excluded, and working contributor tables are never
     * treated as the candidate filter. Discovery flags such as
     * show_in_library are ignored. Returns only the whitelisted card fields.
     *
     * Revision note: get_published_snapshot()/get_last_published_snapshot()
     * decode the join-current revision payload; no checksum validation is
     * claimed here. The race guard is agreement on course_id AND
     * published_revision_id across the captured current row, the overview
     * decision, and the canonical decision.
     */
    public static function public_author_courses( $author_id ) {
        $normalized_author_id = 0;

        try {
            $normalized_author_id = self::public_author_id( $author_id );
            if ( $normalized_author_id < 1 ) {
                return self::public_author_courses_result( true, 'invalid_author', 0, [] );
            }

            if ( isset( self::$public_author_courses_cache[ $normalized_author_id ] ) ) {
                return self::$public_author_courses_cache[ $normalized_author_id ];
            }

            $readiness = self::readiness();
            if ( empty( $readiness['ready'] ) ) {
                $reason = (string) ( $readiness['reason'] ?? $readiness['status'] ?? 'unavailable' );
                if ( '' === $reason ) {
                    $reason = 'unavailable';
                }
                return self::$public_author_courses_cache[ $normalized_author_id ] = self::public_author_courses_result( false, $reason, $normalized_author_id, [] );
            }

            // The generation is read before the scan, so a publication that lands during it
            // leaves this map under the old generation, where no later read looks.
            $generation = self::public_author_courses_generation();
            $stored = self::stored_public_author_courses( $normalized_author_id, $generation );
            if ( null !== $stored ) {
                return self::$public_author_courses_cache[ $normalized_author_id ] = $stored;
            }

            global $wpdb;
            if (
                ! is_object( $wpdb ) || ! isset( $wpdb->prefix )
                || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_col' )
            ) {
                return self::$public_author_courses_cache[ $normalized_author_id ] = self::public_author_courses_result( false, 'database_unavailable', $normalized_author_id, [] );
            }

            $courses_table = (string) $wpdb->prefix . 'iarf_lms_courses';
            $batch_size = 200;
            $max_pages = (int) self::$public_author_scan_max_pages;
            if ( $max_pages < 1 ) {
                $max_pages = 1;
            }
            $last_id = 0;
            $cards = [];
            $seen = [];

            for ( $page = 0; $page < $max_pages; $page++ ) {
                $query = $wpdb->prepare(
                    "SELECT id FROM {$courses_table} WHERE id > %d AND status IN ('published','archived') AND published_revision_id > 0 ORDER BY id ASC LIMIT %d",
                    $last_id,
                    $batch_size
                );
                if ( ! is_string( $query ) || '' === $query ) {
                    return self::$public_author_courses_cache[ $normalized_author_id ] = self::public_author_courses_result( false, 'database_unavailable', $normalized_author_id, [] );
                }

                $ids = $wpdb->get_col( $query );
                if ( ! is_array( $ids ) ) {
                    return self::$public_author_courses_cache[ $normalized_author_id ] = self::public_author_courses_result( false, 'database_unavailable', $normalized_author_id, [] );
                }
                if ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) {
                    return self::$public_author_courses_cache[ $normalized_author_id ] = self::public_author_courses_result( false, 'database_unavailable', $normalized_author_id, [] );
                }
                if ( empty( $ids ) ) {
                    break;
                }

                $previous_last_id = $last_id;
                foreach ( $ids as $candidate ) {
                    $course_id = self::course_id( $candidate );
                    if ( $course_id < 1 || isset( $seen[ $course_id ] ) ) {
                        continue;
                    }
                    $seen[ $course_id ] = true;
                    if ( $course_id > $last_id ) {
                        $last_id = $course_id;
                    }

                    $card = self::public_author_course_card( $course_id, $normalized_author_id );
                    if ( null !== $card ) {
                        $cards[] = $card;
                    }
                }

                if ( $last_id <= $previous_last_id ) {
                    return self::$public_author_courses_cache[ $normalized_author_id ] = self::public_author_courses_result( false, 'scan_cursor_stalled', $normalized_author_id, [] );
                }

                if ( count( $ids ) < $batch_size ) {
                    break;
                }

                if ( $page + 1 >= $max_pages ) {
                    return self::$public_author_courses_cache[ $normalized_author_id ] = self::public_author_courses_result( false, 'scan_limit_exceeded', $normalized_author_id, [] );
                }
            }

            $reason = $cards ? 'ready' : 'no_courses';
            $result = self::public_author_courses_result( true, $reason, $normalized_author_id, $cards );
            self::store_public_author_courses( $normalized_author_id, $generation, $result );
            return self::$public_author_courses_cache[ $normalized_author_id ] = $result;
        } catch ( Throwable $error ) {
            return self::public_author_courses_result( false, 'authorization_failed', $normalized_author_id, [] );
        }
    }

    private static function dependency_status() {
        foreach ( [
            [ 'IARF_LMS_DB_Installer', 'db_version', true, 0 ],
            [ 'IARF_LMS_Access_Policy', 'course', true, 1 ],
            [ 'IARF_LMS_Access_Policy', 'can_view_overview', true, 2 ],
            [ 'IARF_LMS_Access_Policy', 'can_view_content', true, 2 ],
            [ 'IARF_LMS_Permalink_Service', 'course_url', true, 1 ],
            [ 'IARF_LMS_Publication_Service', 'get_published_snapshot', false, 1 ],
            [ 'IARF_LMS_Publication_Service', 'get_last_published_snapshot', false, 1 ],
        ] as $requirement ) {
            [ $class, $method, $static, $argument_count ] = $requirement;
            if ( ! class_exists( $class ) || ! method_exists( $class, $method ) ) {
                return [ 'ready' => false, 'reason' => 'service_unavailable' ];
            }

            $reflection = new ReflectionMethod( $class, $method );
            if (
                ! $reflection->isPublic()
                || $reflection->isStatic() !== $static
                || $reflection->getNumberOfRequiredParameters() > $argument_count
                || ( ! $reflection->isVariadic() && $reflection->getNumberOfParameters() < $argument_count )
            ) {
                return [ 'ready' => false, 'reason' => 'service_incompatible' ];
            }
        }

        $publication = new ReflectionClass( 'IARF_LMS_Publication_Service' );
        $constructor = $publication->getConstructor();
        if ( ! $publication->isInstantiable() || ( $constructor && $constructor->getNumberOfRequiredParameters() > 0 ) ) {
            return [ 'ready' => false, 'reason' => 'service_incompatible' ];
        }

        return [ 'ready' => true, 'reason' => 'ready' ];
    }

    private static function schema_ready() {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) {
            return null;
        }

        foreach ( [
            'iarf_lms_courses',
            'iarf_lms_course_revisions',
            'iarf_lms_enrollment',
            'iarf_lms_course_languages',
            'iarf_lms_course_staff',
        ] as $suffix ) {
            $table = (string) $wpdb->prefix . $suffix;
            $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
            if ( $found !== $table ) {
                return false;
            }
        }

        return true;
    }

    private static function snapshot_course( $snapshot, $course_id, $status, $published_revision_id ) {
        if ( ! is_array( $snapshot ) || ! isset( $snapshot['course'] ) || ! is_array( $snapshot['course'] ) ) {
            return null;
        }

        $snapshot_course = (object) $snapshot['course'];
        if ( (int) ( $snapshot_course->id ?? 0 ) !== (int) $course_id ) {
            return null;
        }
        $access_mode = (string) ( $snapshot_course->access_mode ?? '' );
        if ( isset( $snapshot_course->access_mode ) && ! in_array( $access_mode, [ 'enrollment', 'members', 'public' ], true ) ) {
            return null;
        }
        if ( ! isset( $snapshot_course->access_mode ) && ! isset( $snapshot_course->requires_enrollment ) ) {
            return null;
        }

        // Immutable publication data controls access. Current row identity and
        // lifecycle remain authoritative so an archived course stays archived.
        $snapshot_course->id = (int) $course_id;
        $snapshot_course->status = (string) $status;
        $snapshot_course->published_revision_id = (int) $published_revision_id;
        return $snapshot_course;
    }

    /**
     * Whether the reader works the course's text in full: an assigned
     * translation, a declared review or a claimed invitation, in at least one
     * target language. Translation access gives the same answers the course
     * download methods use. Managers and staff keep the policy answer, and a
     * shared grant (which never opens a course on its own) does not count.
     */
    private static function is_working_reader( $course, $course_id, $user_id ) {
        if ( $course_id < 1 || $user_id < 1 || ! class_exists( 'IARF_LMS_Translation_Access' ) ) {
            return false;
        }

        $working_sources = array( 'assigned_translator', 'declared_reviewer', 'invitation' );
        foreach ( IARF_LMS_Translation_Access::target_languages( $course_id ) as $language ) {
            $access = IARF_LMS_Translation_Access::access( $user_id, $course_id, $language, $course );
            if ( ! empty( $access['read'] ) && array_intersect( (array) ( $access['sources'] ?? array() ), $working_sources ) ) {
                return true;
            }
        }

        return false;
    }

    private static function option_is_pending( $value ) {
        return true === $value || 1 === $value || '1' === (string) $value;
    }

    private static function course_id( $course_id ) {
        return function_exists( 'absint' ) ? absint( $course_id ) : abs( (int) $course_id );
    }

    private static function user_id( $user_id ) {
        if ( null === $user_id && function_exists( 'get_current_user_id' ) ) {
            $user_id = get_current_user_id();
        }
        return self::course_id( $user_id );
    }

    private static function readiness_result( $ready, $status, $reason, $installed_version, $required_version ) {
        return [
            'ready' => (bool) $ready,
            'status' => (string) $status,
            'reason' => (string) $reason,
            'installed_db_version' => (string) $installed_version,
            'required_db_version' => (string) $required_version,
            'contract_version' => self::CONTRACT_VERSION,
        ];
    }

    private static function decision_result( $decision, $reason, $course_id, $published_revision_id ) {
        return [
            'decision' => (string) $decision,
            'reason' => (string) $reason,
            'course_id' => (int) $course_id,
            'published_revision_id' => (int) $published_revision_id,
        ];
    }

    private static function canonical_unavailable( array $authorization, $reason ) {
        $authorization['decision'] = 'unavailable';
        $authorization['reason'] = (string) $reason;
        $authorization['url'] = '';
        return $authorization;
    }

    private static function public_author_courses_result( $ready, $reason, $author_id, array $courses ) {
        return [
            'contract_version' => self::CONTRACT_VERSION,
            'ready' => (bool) $ready,
            'author_id' => (int) $author_id,
            'courses' => array_values( $courses ),
            'reason' => (string) $reason,
        ];
    }

    /**
     * Build one whitelisted public card, or null when the course must stay
     * hidden from anonymous author profiles.
     *
     * Cheap snapshot match runs first so unrelated courses never pay for
     * authority checks; a match is still gated by explicit actor-0 overview
     * and canonical decisions afterwards. course_id AND published_revision_id
     * must agree across the captured current row and both decisions, guarding
     * races across these independent reads. Snapshot payloads are
     * join-current decodes, not checksum-verified revisions.
     */
    private static function public_author_course_card( $course_id, $author_id ) {
        $course_id = self::course_id( $course_id );
        if ( $course_id < 1 ) {
            return null;
        }

        $current_course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! is_object( $current_course ) || (int) ( $current_course->id ?? 0 ) !== $course_id ) {
            return null;
        }

        $status = (string) ( $current_course->status ?? '' );
        if ( ! in_array( $status, [ 'published', 'archived' ], true ) ) {
            return null;
        }

        $published_revision_id = (int) ( $current_course->published_revision_id ?? 0 );
        if ( $published_revision_id < 1 ) {
            return null;
        }

        $publication = new IARF_LMS_Publication_Service();
        $snapshot = 'archived' === $status
            ? $publication->get_last_published_snapshot( $course_id )
            : $publication->get_published_snapshot( $course_id );
        $snapshot_course = self::snapshot_course( $snapshot, $course_id, $status, $published_revision_id );
        if ( ! $snapshot_course ) {
            return null;
        }
        if ( ! is_array( $snapshot ) || ! self::public_author_matches_snapshot( $snapshot, $author_id ) ) {
            return null;
        }

        // Public only: actor 0, so even admin callers never widen this path.
        $authorization = self::authorize_projection( $course_id, 'overview', 0 );
        if ( ! is_array( $authorization ) || 'allow' !== ( $authorization['decision'] ?? '' ) ) {
            return null;
        }
        if ( (int) ( $authorization['course_id'] ?? 0 ) !== $course_id ) {
            return null;
        }
        if ( (int) ( $authorization['published_revision_id'] ?? 0 ) !== $published_revision_id ) {
            return null;
        }

        $canonical = self::canonical_url( $course_id, 0 );
        if ( ! is_array( $canonical ) || 'allow' !== ( $canonical['decision'] ?? '' ) ) {
            return null;
        }
        if ( (int) ( $canonical['course_id'] ?? 0 ) !== $course_id ) {
            return null;
        }
        if ( (int) ( $canonical['published_revision_id'] ?? 0 ) !== $published_revision_id ) {
            return null;
        }
        $url = (string) ( $canonical['url'] ?? '' );
        if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
            return null;
        }

        $snapshot_row = is_array( $snapshot['course'] ) ? $snapshot['course'] : [];
        $title = self::public_author_plain_text( $snapshot_row['title'] ?? '' );
        if ( '' === $title ) {
            return null;
        }

        // A linked root is independently owned by the Library and must remain
        // an ordinary resource reference: never surface it as this course's
        // de-dupeable root identity. Owned (and legacy snapshots without a
        // mode, defaulting to owned) keep the positive snapshot root.
        // library_sync_mode is part of the published snapshot course row
        // (SELECT * over iarf_lms_courses at build_snapshot time).
        $sync_mode = isset( $snapshot_row['library_sync_mode'] ) ? (string) $snapshot_row['library_sync_mode'] : 'owned';
        $library_item_id = 'linked' === $sync_mode ? 0 : self::course_id( $snapshot_row['library_item_id'] ?? 0 );

        return [
            'course_id' => (int) $course_id,
            'published_revision_id' => (int) $published_revision_id,
            'library_item_id' => (int) $library_item_id,
            'title' => $title,
            'description' => self::public_author_bounded_description( $snapshot_row['description'] ?? '' ),
            'type' => self::public_author_key( $snapshot_row['type'] ?? '' ),
            'url' => $url,
        ];
    }

    /**
     * Match any credited role: course contributors, organisers, and explicit
     * session/occurrence relationships. Only snapshot data is inspected.
     */
    private static function public_author_matches_snapshot( array $snapshot, $author_id ) {
        $author_id = (int) $author_id;
        if ( $author_id < 1 ) {
            return false;
        }

        $relationships = $snapshot['course_relationships'] ?? null;
        if ( is_array( $relationships ) ) {
            foreach ( [ 'contributors', 'organisers' ] as $group ) {
                if ( isset( $relationships[ $group ] ) && is_array( $relationships[ $group ] ) ) {
                    foreach ( $relationships[ $group ] as $row ) {
                        if ( self::public_author_row_matches( $row, $author_id ) ) {
                            return true;
                        }
                    }
                }
            }
            if ( isset( $relationships[0] ) ) {
                foreach ( $relationships as $row ) {
                    if ( self::public_author_row_matches( $row, $author_id ) ) {
                        return true;
                    }
                }
            }
        }

        $sessions = $snapshot['syllabus_relationships'] ?? [];
        if ( is_array( $sessions ) ) {
            foreach ( $sessions as $list ) {
                if ( self::public_author_row_matches( $list, $author_id ) ) {
                    return true;
                }
                if ( is_array( $list ) ) {
                    foreach ( $list as $row ) {
                        if ( self::public_author_row_matches( $row, $author_id ) ) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /**
     * Strict positive author identity for this optional method only.
     *
     * Accepts a positive int or a decimal numeric string. Anything else
     * (negatives, floats, alphanumeric, overflow) yields 0 so malformed input
     * can never absint-collapse into a different author. The base gateway's
     * course_id()/user_id() semantics are deliberately untouched.
     */
    private static function public_author_id( $value ) {
        if ( is_int( $value ) ) {
            return $value > 0 ? $value : 0;
        }
        if ( is_string( $value ) ) {
            $trimmed = trim( $value );
            if ( '' === $trimmed || ! preg_match( '/^[0-9]+$/D', $trimmed ) ) {
                return 0;
            }
            $digits = ltrim( $trimmed, '0' );
            if ( '' === $digits ) {
                return 0;
            }
            $maximum = (string) PHP_INT_MAX;
            if ( strlen( $digits ) > strlen( $maximum ) || ( strlen( $digits ) === strlen( $maximum ) && strcmp( $digits, $maximum ) > 0 ) ) {
                return 0;
            }
            return (int) $digits;
        }
        return 0;
    }

    private static function public_author_row_matches( $row, $author_id ) {        if ( ! is_array( $row ) ) {
            return false;
        }
        $candidate = 0;
        if ( isset( $row['library_author_id'] ) ) {
            $candidate = (int) $row['library_author_id'];
        } elseif ( isset( $row['author_id'] ) ) {
            $candidate = (int) $row['author_id'];
        } else {
            return false;
        }
        return $candidate > 0 && $candidate === (int) $author_id;
    }

    private static function public_author_plain_text( $value ) {
        $text = is_scalar( $value ) ? (string) $value : '';
        if ( function_exists( 'wp_strip_all_tags' ) ) {
            $text = wp_strip_all_tags( $text );
        } else {
            $text = strip_tags( $text );
        }
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = (string) preg_replace( '/\s+/u', ' ', $text );
        return trim( $text );
    }

    /**
     * Course-level snapshot description only: plain text, at most 45 words
     * and 280 characters. Never session, Zoom, credential, role, enrollment,
     * or personal data.
     */
    private static function public_author_bounded_description( $value ) {
        $text = self::public_author_plain_text( $value );
        if ( '' === $text ) {
            return '';
        }

        $words = preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
        if ( is_array( $words ) && count( $words ) > 45 ) {
            $text = implode( ' ', array_slice( $words, 0, 45 ) );
        }

        if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
            if ( mb_strlen( $text, 'UTF-8' ) > 280 ) {
                $text = rtrim( mb_substr( $text, 0, 277, 'UTF-8' ) ) . '...';
            }
        } elseif ( strlen( $text ) > 280 ) {
            $text = rtrim( substr( $text, 0, 277 ) ) . '...';
        }

        return $text;
    }

    private static function public_author_key( $value ) {
        $value = is_scalar( $value ) ? (string) $value : '';
        if ( function_exists( 'sanitize_key' ) ) {
            return sanitize_key( $value );
        }
        $value = strtolower( (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) ) );
        return (string) $value;
    }
}
