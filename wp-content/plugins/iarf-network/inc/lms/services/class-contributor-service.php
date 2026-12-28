<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-added-participants.php';
require_once __DIR__ . '/class-contributor-classification-admission.php';
require_once __DIR__ . '/class-lms-connections.php';
require_once dirname( __DIR__, 2 ) . '/profiles/class-profile-public-biography.php';

/**
 * Canonical bridge between LMS course roles and Library authors.
 *
 * The manager is deliberately absent from this service: managers are private
 * WordPress users stored on the course, while every row here is a public
 * Library-backed identity.
 */
class IARF_LMS_Contributor_Service {
    private static $resync_suspended = false;

    const ROLE_ORGANISER = 'organiser';

    public static function public_roles() {
        return [ 'instructor', 'speaker', 'host', 'assistant', 'leader', 'facilitator', 'moderator', 'guest', 'author', 'editor', 'translator', 'translation_editor', 'compiler', 'contributor', 'corporate_author', 'illustrator' ];
    }

    public static function register_hooks() {
        add_filter( 'free_library_author_merge_preview', [ __CLASS__, 'add_merge_preview' ], 10, 3 );
        add_filter( 'free_library_author_merge_references', [ __CLASS__, 'rewrite_merged_author' ], 10, 3 );
        add_filter( 'free_library_author_delete_guard', [ __CLASS__, 'guard_author_delete' ], 10, 2 );
        add_action( 'free_library_author_updated', [ __CLASS__, 'resync_author_courses' ] );
        add_action( 'free_library_authors_merged', [ __CLASS__, 'resync_merged_author_courses' ], 10, 3 );
    }

	/**
	 * Replace course relationships and required access in one active boundary.
	 *
	 * @param int        $course_id Course ID.
	 * @param array|null $contributors Replacement public contributors.
	 * @param array|null $organisers Replacement organisers.
	 * @param bool       $manage_transaction Whether this save owns transaction controls.
	 * @param array|null $classification_profiles Internal raw canonical facts admitted immediately by the PHP caller in this transaction; never a request, cache, or serialized grant.
	 * @return true|WP_Error
	 * @throws RuntimeException When post-commit cache cleanup throws this exception.
	 */
	public function save_for_course( $course_id, $contributors = null, $organisers = null, $manage_transaction = true, $classification_profiles = null ) {
		global $wpdb;
		$course_id = (int) $course_id;
		if ( $course_id <= 0 ) {
			return new WP_Error( 'invalid_course', 'A valid course is required.', array( 'status' => 400 ) );
		}

		$groups = $this->normalize_course_groups( $contributors, $organisers );
		if ( is_wp_error( $groups ) ) {
			return $groups;
		}
		if ( empty( $groups ) ) {
			return true;
		}

		$entry_state = $this->course_transaction_state();
		if ( ( $manage_transaction && false !== $entry_state ) || ( ! $manage_transaction && true !== $entry_state ) ) {
			return $this->course_transaction_error( 'contributors_transaction_unavailable' );
		}
		if ( ! $this->course_transaction_tables_ready() ) {
			return $this->course_transaction_error( 'contributors_transaction_unavailable' );
		}
		if ( $manage_transaction ) {
			$started = $this->course_transaction_control( 'START TRANSACTION' );
			$state   = $this->course_transaction_state();
			if ( ! $started || true !== $state ) {
				if ( false !== $state && ! $this->rollback_course_transaction() ) {
					return $this->course_transaction_error( 'contributors_rollback_failed' );
				}
				return $this->course_transaction_error( 'contributors_transaction_unavailable' );
			}
		}

		$table = $wpdb->prefix . 'iarf_lms_course_contributors';
		try {
			if ( $manage_transaction ) {
				$classification_profiles = $this->admit_course_profiles( $contributors, $organisers );
			} else {
				$classification_profiles = $this->validate_course_profiles( $groups, $classification_profiles );
			}
			if ( is_wp_error( $classification_profiles ) ) {
				if ( $manage_transaction && ! $this->rollback_course_transaction() ) {
					return $this->course_transaction_error( 'contributors_rollback_failed' );
				}
				return $classification_profiles;
			}
			$groups = $this->normalize_course_groups( $contributors, $organisers, $classification_profiles );
			if ( is_wp_error( $groups ) ) {
				if ( $manage_transaction && ! $this->rollback_course_transaction() ) {
					return $this->course_transaction_error( 'contributors_rollback_failed' );
				}
				return $groups;
			}
			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Course-first lock serializes contributor replacement and enrollment work.
			$locked_id   = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', $wpdb->prefix . 'iarf_lms_courses', $course_id ) );
			$verified_id = filter_var( $locked_id, FILTER_VALIDATE_INT );
			if ( ! empty( $wpdb->last_error ) || false === $verified_id || $verified_id <= 0 || $verified_id !== $course_id ) {
				throw new RuntimeException( 'Could not lock the course contributors.' );
			}
			if ( ! IARF_LMS_Connections::library() && $this->stored_roster_row_count( array( $course_id ) ) > 0 ) {
				// Stored rows name Library authors. Without the Library they must not be replaced.
				if ( $manage_transaction && ! $this->rollback_course_transaction() ) {
					return $this->course_transaction_error( 'contributors_rollback_failed' );
				}
				return new WP_Error( 'contributors_library_required', 'Course contributors can only be changed while the Library is connected.', array( 'status' => 409 ) );
			}
			if ( isset( $groups['contributors'] ) ) {
				$wpdb->last_error = '';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required replacement inside the locked transaction.
				$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE course_id = %d AND role != %s', $table, $course_id, self::ROLE_ORGANISER ) );
				if ( false === $deleted || ! empty( $wpdb->last_error ) ) {
					throw new RuntimeException( 'Could not replace course contributors.' );
				}
				$this->insert_rows( $table, $course_id, $groups['contributors'] );
			}
			if ( isset( $groups['organisers'] ) ) {
				$wpdb->last_error = '';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required replacement inside the locked transaction.
				$deleted = $wpdb->delete(
					$table,
					array(
						'course_id' => $course_id,
						'role'      => self::ROLE_ORGANISER,
					),
					array( '%d', '%s' )
				);
				if ( false === $deleted || ! empty( $wpdb->last_error ) ) {
					throw new RuntimeException( 'Could not replace course organisers.' );
				}
				$this->insert_rows( $table, $course_id, $groups['organisers'] );
			}
			$this->update_legacy_projection( $course_id, $classification_profiles );
			$this->sync_contributor_access( $course_id, $classification_profiles );
		} catch ( Throwable $error ) {
			if ( $manage_transaction && ! $this->rollback_course_transaction() ) {
				return $this->course_transaction_error( 'contributors_rollback_failed' );
			}
			return new WP_Error( 'contributors_save_failed', $error->getMessage(), array( 'status' => 500 ) );
		}

		if ( true !== $this->course_transaction_state() ) {
			if ( $manage_transaction && ! $this->rollback_course_transaction() ) {
				return $this->course_transaction_error( 'contributors_rollback_failed' );
			}
			return $this->course_transaction_error( 'contributors_transaction_unavailable' );
		}
		if ( $manage_transaction ) {
			$committed = $this->course_transaction_control( 'COMMIT AND NO CHAIN NO RELEASE' );
			$idle      = false === $this->course_transaction_state();
			if ( ! $committed || ! $idle ) {
				return $this->course_transaction_error( $this->rollback_course_transaction() ? 'contributors_commit_failed' : 'contributors_rollback_failed' );
			}
		}
		clean_post_cache( $course_id );
		return true;
	}

	/**
	 * Admit transaction-local canonical facts before any course/item locks.
	 *
	 * @param array|null $contributors Replacement public contributors.
	 * @param array|null $organisers Replacement organisers.
	 * @return array<int,array<string,int|string>>|WP_Error
	 */
	public function admit_course_profiles( $contributors = null, $organisers = null ) {
		$groups = $this->normalize_course_groups( $contributors, $organisers );
		if ( is_wp_error( $groups ) ) {
			return $groups;
		}
		$ids = array();
		foreach ( $groups as $rows ) {
			foreach ( $rows as $row ) {
				$ids[] = $row['library_author_id'];
			}
		}
		return IARF_LMS_Contributor_Classification_Admission::capture( $ids );
	}

	/**
	 * Preserve group validation and the sole flag derivation in normalize_rows.
	 *
	 * @param array|null $contributors Replacement public contributors.
	 * @param array|null $organisers Replacement organisers.
	 * @param array|null $classification_profiles Admitted canonical facts.
	 * @return array<string,array>|WP_Error
	 */
	private function normalize_course_groups( $contributors, $organisers, $classification_profiles = null ) {
		$groups = array();
		if ( is_array( $contributors ) ) {
			$groups['contributors'] = $this->normalize_rows( $contributors, false, $classification_profiles );
		}
		if ( is_array( $organisers ) ) {
			$groups['organisers'] = $this->normalize_rows( $organisers, true, $classification_profiles );
		}
		foreach ( $groups as $rows ) {
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
		}
		return $groups;
	}

	/**
	 * Require supplied facts for known replacements without acquiring late locks.
	 *
	 * @param array $groups Validated replacement groups.
	 * @param mixed $profiles Internal transaction-local facts from the PHP caller.
	 * @return array<int,array<string,int|string>>|WP_Error
	 */
	private function validate_course_profiles( array $groups, $profiles ) {
		$known = array();
		foreach ( $groups as $rows ) {
			foreach ( $rows as $row ) {
				$known[ $row['library_author_id'] ] = $row['library_author_id'];
			}
		}
		if ( empty( $known ) && null === $profiles ) {
			return array();
		}
		if ( ! is_array( $profiles ) ) {
			return new WP_Error( 'contributors_classification_unavailable', 'Course contributor classification is unavailable.', array( 'status' => 503 ) );
		}
		$validated = array();
		foreach ( $known as $id ) {
			$profile = IARF_LMS_Contributor_Classification_Admission::required_profile( $profiles[ $id ] ?? null, $id );
			if ( null === $profile ) {
				return new WP_Error( 'contributors_classification_unavailable', 'Course contributor classification is unavailable.', array( 'status' => 503 ) );
			}
			$validated[ $id ] = $profile;
		}
		return $validated;
	}

	/**
	 * Require current transactional engines for the complete LMS write boundary.
	 *
	 * @return bool Whether each exact table currently uses InnoDB.
	 */
	private function course_transaction_tables_ready() {
		global $wpdb;
		foreach ( array( 'iarf_lms_courses', 'iarf_lms_course_contributors', 'iarf_lms_enrollment' ) as $suffix ) {
			try {
				$wpdb->last_error = '';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current engine admission cannot use a cached table snapshot.
				$engine      = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',
						$wpdb->prefix . $suffix
					)
				);
				$query_error = $wpdb->last_error;
			} catch ( Throwable $error ) {
				return false;
			}
			if ( ! is_string( $query_error ) || '' !== $query_error || 'InnoDB' !== $engine ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Reuse Library's established transaction probe.
	 *
	 * @return bool|null Active, idle, or unavailable.
	 */
	private function course_transaction_state() {
		global $wpdb;
		try {
			$state = is_callable( array( 'Free_Library_Transaction_State', 'is_active' ) )
				? Free_Library_Transaction_State::is_active( $wpdb )
				: IARF_LMS_Connections::network_transaction_state( $wpdb );
			return is_bool( $state ) ? $state : null;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Check one fixed transaction control immediately, including driver diagnostics.
	 *
	 * @param string $command Fixed service-owned SQL control.
	 * @return bool
	 */
	private function course_transaction_control( $command ) {
		global $wpdb;
		try {
			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Only fixed START/COMMIT/ROLLBACK controls from this service.
			$result = $wpdb->query( $command );
			return false !== $result && empty( $wpdb->last_error );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Prove one owned rollback has left the connection idle.
	 *
	 * @return bool Whether the control and idle proof both succeed.
	 */
	private function rollback_course_transaction() {
		$rolled_back = $this->course_transaction_control( 'ROLLBACK AND NO CHAIN NO RELEASE' );
		$idle        = false === $this->course_transaction_state();
		return $rolled_back && $idle;
	}

	/**
	 * Return a finite transaction infrastructure error without claiming persistence.
	 *
	 * @param string $code Finite error code.
	 * @return WP_Error
	 */
	private function course_transaction_error( $code ) {
		$messages = array(
			'contributors_transaction_unavailable' => 'The course contributor transaction is unavailable.',
			'contributors_commit_failed'           => 'Could not commit the course contributors.',
			'contributors_rollback_failed'         => 'Could not roll back the course contributors.',
		);
		return new WP_Error( $code, $messages[ $code ], array( 'status' => 503 ) );
	}

    /**
     * Replace the explicit ordered public identities for one syllabus item.
     *
     * This is intentionally independent from course access/notification flags:
     * those remain course-level policy on iarf_lms_course_contributors. Every
     * session identity must already be present in the course's public roster.
     */
    public function save_for_syllabus( $course_id, $syllabus_id, $contributors, $manage_transaction = true ) {
        global $wpdb;
        $course_id = (int) $course_id;
        $syllabus_id = (int) $syllabus_id;
        if ( $course_id <= 0 || $syllabus_id <= 0 || ! is_array( $contributors ) ) {
            return new WP_Error( 'invalid_syllabus_contributors', 'A course, syllabus item, and complete contributors array are required.', [ 'status' => 400 ] );
        }
        $belongs = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE id = %d AND course_id = %d",
            $syllabus_id,
            $course_id
        ) );
        if ( ! $belongs ) {
            return new WP_Error( 'foreign_syllabus_id', 'Syllabus item does not belong to this course.', [ 'status' => 400, 'syllabus_id' => $syllabus_id ] );
        }

        // Without the Library, stored session rows name Library authors and cannot be replaced.
        if ( ! IARF_LMS_Connections::library() ) {
            $stored = $this->stored_syllabus_row_count( $course_id, $syllabus_id );
            if ( null === $stored ) return new WP_Error( 'session_contributors_save_failed', 'Could not read session contributors.', [ 'status' => 500 ] );
            if ( $stored > 0 ) return new WP_Error( 'contributors_library_required', 'Course contributors can only be changed while the Library is connected.', [ 'status' => 409 ] );
        }

        $rows = $this->normalize_rows( $contributors, false );
        if ( is_wp_error( $rows ) ) return $rows;

        $roster_ids = array_map( 'intval', wp_list_pluck( $this->get_for_course( $course_id )['contributors'], 'library_author_id' ) );
        foreach ( $rows as $row ) {
            if ( ! in_array( (int) $row['library_author_id'], $roster_ids, true ) ) {
                return new WP_Error(
                    'session_contributor_not_on_course',
                    'Every session contributor must also be present in the course public contributor roster.',
                    [ 'status' => 400, 'library_author_id' => (int) $row['library_author_id'], 'syllabus_id' => $syllabus_id ]
                );
            }
        }

        $table = $wpdb->prefix . 'iarf_lms_syllabus_contributors';
        if ( $manage_transaction ) $wpdb->query( 'START TRANSACTION' );
        try {
            if ( false === $wpdb->delete( $table, [ 'course_id' => $course_id, 'syllabus_id' => $syllabus_id ], [ '%d', '%d' ] ) ) {
                throw new RuntimeException( 'Could not replace session contributors.' );
            }
            foreach ( $rows as $row ) {
                $inserted = $wpdb->insert( $table, [
                    'course_id'         => $course_id,
                    'syllabus_id'       => $syllabus_id,
                    'library_author_id' => $row['library_author_id'],
                    'role'              => $row['role'],
                    'display_name'      => $row['display_name'] ?: null,
                    'sort_order'        => $row['sort_order'],
                    'created_at' => gmdate( 'Y-m-d H:i:s' ),
                    'updated_at' => gmdate( 'Y-m-d H:i:s' ),
                ], [ '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s' ] );
                if ( false === $inserted ) throw new RuntimeException( 'Could not save a session contributor.' );
            }
            if ( $manage_transaction ) $wpdb->query( 'COMMIT' );
        } catch ( Throwable $error ) {
            if ( $manage_transaction ) $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'session_contributors_save_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        return true;
    }

	/**
	 * Normalize existing roles and derive flags from the sole registered-person predicate.
	 *
	 * @param array      $rows Raw replacement rows.
	 * @param bool       $organisers Whether this is an organiser group.
	 * @param array|null $classification_profiles Transaction-local admitted canonical facts, or the retained ordinary preflight read.
	 * @return array|WP_Error
	 */
	private function normalize_rows( $rows, $organisers, $classification_profiles = null ) {
        global $wpdb;
        // Speakers are Library authors: without the Library none can be named, so none is accepted.
        if ( ! empty( $rows ) && ! IARF_LMS_Connections::library() ) {
            return new WP_Error( 'contributors_library_required', 'Course contributors can only be changed while the Library is connected.', [ 'status' => 409 ] );
        }
        $normalized = [];
        $seen = [];
        $authors_table = $wpdb->prefix . 'free_library_authors';

        foreach ( array_values( $rows ) as $index => $row ) {
            $row = is_array( $row ) ? $row : [];
            $author_id = (int) ( $row['library_author_id'] ?? $row['author_id'] ?? 0 );
            if ( $author_id <= 0 ) {
                return new WP_Error( 'missing_library_author', 'Every public course identity must reference a Library author.', [ 'status' => 400, 'index' => $index ] );
            }
			if ( null !== $classification_profiles ) {
				$profile = IARF_LMS_Contributor_Classification_Admission::profile( $classification_profiles[ $author_id ] ?? null, $author_id );
				if ( null === $profile ) {
					return new WP_Error( 'contributors_classification_unavailable', 'Course contributor classification is unavailable.', array( 'status' => 503 ) );
				}
				$author = (object) $profile;
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retained ordinary validation preflight; active writes subsequently use admitted current facts.
				$author = $wpdb->get_row( $wpdb->prepare( 'SELECT id, author_type, entity_type, network_user_id FROM %i WHERE id = %d', $authors_table, $author_id ) );
			}
            if ( ! $author ) {
                return new WP_Error( 'invalid_library_author', 'The selected Library author does not exist.', [ 'status' => 400, 'library_author_id' => $author_id ] );
            }

            $role = $organisers ? self::ROLE_ORGANISER : sanitize_key( $row['role'] ?? 'instructor' );
            if ( ! $organisers && ! in_array( $role, self::public_roles(), true ) ) {
                return new WP_Error( 'invalid_contributor_role', 'Unsupported public contributor role.', [ 'status' => 400, 'role' => $role, 'library_author_id' => $author_id ] );
            }
            $unique = $author_id . ':' . $role;
            if ( isset( $seen[$unique] ) ) {
                return new WP_Error( 'duplicate_course_contributor', 'The same author and role may only be added once.', [ 'status' => 409, 'library_author_id' => $author_id, 'role' => $role ] );
            }
            $seen[$unique] = true;

            $registered_person = $author->author_type === 'network' && (int) $author->network_user_id > 0 && $author->entity_type === 'person';
            $default_enabled = ! $organisers && $registered_person;
            $normalized[] = [
                'library_author_id'    => $author_id,
                'role'                 => $role,
                'display_name'         => sanitize_text_field( $row['display_name'] ?? '' ),
                'sort_order'           => isset( $row['sort_order'] ) ? (int) $row['sort_order'] : $index,
                'grant_access'         => $registered_person && ( array_key_exists( 'grant_access', $row ) ? ! empty( $row['grant_access'] ) : $default_enabled ),
                'receive_notifications'=> $registered_person && ( array_key_exists( 'receive_notifications', $row ) ? ! empty( $row['receive_notifications'] ) : $default_enabled ),
            ];
        }
        return $normalized;
    }

    private function insert_rows( $table, $course_id, $rows ) {
        global $wpdb;
        foreach ( $rows as $row ) {
            $inserted = $wpdb->insert( $table, [
                'course_id'             => $course_id,
                'library_author_id'     => $row['library_author_id'],
                'role'                  => $row['role'],
                'display_name'          => $row['display_name'] ?: null,
                'sort_order'            => $row['sort_order'],
                'grant_access'          => $row['grant_access'] ? 1 : 0,
                'receive_notifications' => $row['receive_notifications'] ? 1 : 0,
                'created_at' => gmdate( 'Y-m-d H:i:s' ),
                'updated_at' => gmdate( 'Y-m-d H:i:s' ),
            ], [ '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%s' ] );
            if ( false === $inserted ) throw new RuntimeException( 'Could not save a course contributor.' );
        }
    }

    public function get_for_course( $course_id ) {
        $map = $this->get_for_courses( [ (int) $course_id ] );
        return $map[(int) $course_id] ?? [ 'contributors' => [], 'organisers' => [] ];
    }

	/**
	 * Get course contributors and organisers keyed by course ID.
	 *
	 * @param mixed $course_ids Course IDs to read.
	 * @return array
	 */
	public function get_for_courses( $course_ids ) {
		return $this->read_course_relationships( $course_ids );
	}

	/**
	 * Load course relationships, optionally requiring a clean database result.
	 *
	 * The public projection keeps its established unchecked read behavior.
	 * Writes that consume this roster use the required path so a failed join
	 * cannot be mistaken for an empty contributor list.
	 *
	 * @param mixed $course_ids Course IDs to read.
	 * @param bool  $required_read Whether database failures must throw.
	 * @param array|null $classification_profiles Transaction-local canonical facts; only required reads overlay canonical author inputs for admitted replacement IDs.
	 * @return array
	 * @throws RuntimeException When a required roster read fails.
	 */
	private function read_course_relationships( $course_ids, $required_read = false, $classification_profiles = null ) {
        global $wpdb;
        $course_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $course_ids ) ) ) );
        $result = [];
        foreach ( $course_ids as $course_id ) $result[$course_id] = [ 'contributors' => [], 'organisers' => [] ];
        if ( empty( $course_ids ) ) return $result;
        if ( ! IARF_LMS_Connections::library() ) {
            return $this->read_roster_without_library( $course_ids, $required_read, $result );
        }

        $placeholders = implode( ',', array_fill( 0, count( $course_ids ), '%d' ) );
		if ( $required_read ) {
			$wpdb->last_error = '';
		}
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT r.*, a.name, a.slug, a.author_type, a.entity_type, a.network_user_id, a.bio,
                    a.override_bio, a.photo_path, a.override_photo
             FROM {$wpdb->prefix}iarf_lms_course_contributors r
             INNER JOIN {$wpdb->prefix}free_library_authors a ON a.id = r.library_author_id
             WHERE r.course_id IN ({$placeholders})
            ORDER BY r.course_id ASC, r.sort_order ASC, r.id ASC",
            $course_ids
        ) );
		if ( $required_read && ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) ) {
			throw new RuntimeException( 'Could not read course contributors.' );
		}
        foreach ( $rows as $row ) {
			if ( $required_read && isset( $classification_profiles[ (int) $row->library_author_id ] ) ) {
				$facts = $classification_profiles[ (int) $row->library_author_id ];
				foreach ( array( 'name', 'slug', 'author_type', 'entity_type', 'network_user_id', 'bio', 'override_bio', 'photo_path', 'override_photo' ) as $field ) {
					$row->$field = $facts[ $field ];
				}
			}
            $profile = $this->format_row( $row );
            $key = $row->role === self::ROLE_ORGANISER ? 'organisers' : 'contributors';
            $result[(int) $row->course_id][$key][] = $profile;
        }
        return $result;
    }

    /**
     * Without the Library no roster row can name an author, so there is nothing to join.
     * A required read still refuses when stored rows exist, because it cannot read them.
     *
     * @param array $course_ids Normalized course identities.
     * @param bool  $required_read Whether an unreadable roster must throw.
     * @param array $result Empty roster for each course.
     * @return array
     * @throws RuntimeException When a required read meets stored rows.
     */
    private function read_roster_without_library( array $course_ids, bool $required_read, array $result ): array {
        if ( $required_read && $this->stored_roster_row_count( $course_ids ) > 0 ) {
            throw new RuntimeException( 'Course contributors cannot be read without the Library.' );
        }
        return $result;
    }

    /**
     * Stored session roster rows, or null when the count cannot be proved.
     *
     * @param int $course_id Course identity.
     * @param int $syllabus_id Session identity.
     * @return int|null
     */
    private function stored_syllabus_row_count( $course_id, $syllabus_id ) {
        global $wpdb;
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts stored rows only; their authors are not needed.
        $count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_syllabus_contributors WHERE course_id = %d AND syllabus_id = %d", (int) $course_id, (int) $syllabus_id ) );
        if ( ! empty( $wpdb->last_error ) || ! is_numeric( $count ) ) return null;
        return (int) $count;
    }

    /**
     * Count stored roster rows without reading their authors.
     *
     * @param array $course_ids Normalized course identities.
     * @return int
     * @throws RuntimeException When the count cannot be proved.
     */
    private function stored_roster_row_count( array $course_ids ): int {
        global $wpdb;
        $placeholders     = implode( ',', array_fill( 0, count( $course_ids ), '%d' ) );
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts stored rows only; their authors are not needed.
        $count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_course_contributors WHERE course_id IN ({$placeholders})", $course_ids ) );
        if ( ! empty( $wpdb->last_error ) || ! is_numeric( $count ) ) {
            throw new RuntimeException( 'Could not read course contributors.' );
        }
        return (int) $count;
    }

    /**
     * Return explicit session assignments only. Callers decide the appropriate
     * legacy fallback (parent assignment or full course roster).
     */
    public function get_for_syllabus_ids( $course_id, $syllabus_ids ) {
        global $wpdb;
        $course_id = (int) $course_id;
        $syllabus_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $syllabus_ids ) ) ) );
        $result = [];
        foreach ( $syllabus_ids as $syllabus_id ) $result[$syllabus_id] = [];
        if ( ! $course_id || empty( $syllabus_ids ) ) return $result;
        // Without the Library no session speaker can be named, so the read answers empty rather than joining its table.
        if ( ! IARF_LMS_Connections::library() ) return $result;

        $placeholders = implode( ',', array_fill( 0, count( $syllabus_ids ), '%d' ) );
        $args = array_merge( [ $course_id ], $syllabus_ids );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT r.*, 0 AS grant_access, 0 AS receive_notifications,
                    a.name, a.slug, a.author_type, a.entity_type, a.network_user_id, a.bio,
                    a.override_bio, a.photo_path, a.override_photo
             FROM {$wpdb->prefix}iarf_lms_syllabus_contributors r
             INNER JOIN {$wpdb->prefix}free_library_authors a ON a.id = r.library_author_id
             WHERE r.course_id = %d AND r.syllabus_id IN ({$placeholders})
             ORDER BY r.syllabus_id ASC, r.sort_order ASC, r.id ASC",
            $args
        ) );
        foreach ( $rows as $row ) $result[(int) $row->syllabus_id][] = $this->format_row( $row );
        return $result;
    }

    public function get_for_syllabus( $course_id, $syllabus_id ) {
        $map = $this->get_for_syllabus_ids( $course_id, [ $syllabus_id ] );
        return $map[(int) $syllabus_id] ?? [];
    }

    private function format_row( $row ) {
        $network_user_id = (int) $row->network_user_id;
        $name = $row->display_name ?: $row->name;
        $bio = (string) $row->bio;
        $photo_url = '';

        if ( $row->author_type === 'network' && $network_user_id > 0 ) {
            $user = get_userdata( $network_user_id );
            if ( $user && ! $row->display_name ) $name = $row->name ?: $user->display_name;
            if ( empty( $row->override_bio ) ) {
                $bio = IARF_Profile_Public_Biography::for_user( $network_user_id );
            }
            if ( empty( $row->override_photo ) ) $photo_url = get_avatar_url( $network_user_id, [ 'size' => 300 ] );
        }
        if ( ! $photo_url && ! empty( $row->photo_path ) && function_exists( 'free_library_get_local_file_url' ) ) {
            $photo_url = free_library_get_local_file_url( $row->photo_path );
        }

        $profile_url = function_exists( 'free_library_get_author_permalink' )
            ? free_library_get_author_permalink( $row->slug )
            : home_url( '/library/authors/' . rawurlencode( $row->slug ) . '/' );
        $network_profile_url = '';
        if ( $network_user_id > 0 ) {
            if ( function_exists( 'bp_members_get_user_url' ) ) {
                $network_profile_url = bp_members_get_user_url( $network_user_id );
            } elseif ( function_exists( 'bp_core_get_user_domain' ) ) {
                $network_profile_url = bp_core_get_user_domain( $network_user_id );
            } else {
                $user = isset( $user ) ? $user : get_userdata( $network_user_id );
                if ( $user ) $network_profile_url = home_url( '/network/members/' . rawurlencode( $user->user_nicename ) . '/' );
            }
        }
        return [
            'library_author_id'    => (int) $row->library_author_id,
            'role'                 => sanitize_key( $row->role ),
            'name'                 => sanitize_text_field( $name ),
            'display_name'         => sanitize_text_field( $row->display_name ?: '' ),
            'photo_url'            => esc_url_raw( $photo_url ),
            'bio'                  => wp_kses_post( $bio ),
            'profile_url'          => esc_url_raw( $profile_url ),
            'network_profile_url'  => esc_url_raw( $network_profile_url ),
            'author_type'          => sanitize_key( $row->author_type ),
            'entity_type'          => sanitize_key( $row->entity_type ),
            'network_user_id'      => $network_user_id,
            'sort_order'           => (int) $row->sort_order,
            'grant_access'         => ! empty( $row->grant_access ),
            'receive_notifications'=> ! empty( $row->receive_notifications ),
        ];
    }

    public function attach_to_courses( $courses, $viewer_user_id ) {
        $courses = is_array( $courses ) ? $courses : [];
        $working_ids = [];
        foreach ( $courses as $course ) {
            if ( ! isset( $course->_iarf_published_relationships ) ) $working_ids[] = (int) $course->id;
        }
        $map = $this->get_for_courses( $working_ids );
        foreach ( $courses as $course ) {
            $relationships = isset( $course->_iarf_published_relationships )
                ? IARF_Profile_Public_Biography::refresh_lists( (array) $course->_iarf_published_relationships )
                : ( $map[(int) $course->id] ?? null );
            unset( $course->_iarf_published_relationships );
            $this->attach_to_course( $course, $viewer_user_id, $relationships );
        }
        return $courses;
    }

    /**
     * A speaker as a reader who cannot manage the course sees them: no internal flags. The account id stays
     * for a signed-in reader, because the speaker card offers a message to it.
     */
    private function public_speaker( array $speaker, $viewer_user_id ) {
        unset( $speaker['grant_access'], $speaker['receive_notifications'] );
        if ( (int) $viewer_user_id <= 0 ) $speaker['network_user_id'] = 0;
        return $speaker;
    }

    public function attach_to_course( $course, $viewer_user_id, $relationships = null ) {
        if ( ! is_object( $course ) ) return $course;
        $relationships = $relationships ?: $this->get_for_course( $course->id );
        $manages = IARF_LMS_Access_Policy::can_manage( $course, $viewer_user_id );
        $speaker_view = fn( array $speaker ) => $manages ? $speaker : $this->public_speaker( $speaker, $viewer_user_id );
        $course->contributors = array_map( $speaker_view, $relationships['contributors'] );
        $course->organisers = array_map( $speaker_view, $relationships['organisers'] );
        if ( ! $manages ) unset( $course->sync_state );

        $first = $course->contributors[0] ?? null;
        $course->instructor = $first ? [
            'id'       => (int) $first['network_user_id'],
            'author_id'=> (int) $first['library_author_id'],
            'name'     => $first['name'],
            'avatar'   => $first['photo_url'],
            'bio'      => wp_trim_words( wp_strip_all_tags( $first['bio'] ), 50, '...' ),
            'full_bio' => $first['bio'],
            'slug'     => '',
            'profile_url' => $first['profile_url'],
            'role'     => $first['role'],
        ] : null;
        $course->instructor_id = $first ? (int) $first['network_user_id'] : 0;
        // A contributor without an account here has the user id 0, and so has a visitor.
        $course->is_instructor = $first && (int) $viewer_user_id > 0 && (int) $first['network_user_id'] === (int) $viewer_user_id;
        $course->is_manager = IARF_LMS_Access_Policy::is_course_manager( $course, $viewer_user_id );

        if ( IARF_LMS_Access_Policy::can_manage( $course, $viewer_user_id ) ) {
            $manager_id = (int) ( $course->manager_user_id ?? 0 );
            $manager = $manager_id ? get_userdata( $manager_id ) : null;
            $course->manager_user_id = $manager_id;
            $course->manager = $manager ? [
                'id' => $manager_id,
                'name' => $manager->display_name,
                'avatar' => get_avatar_url( $manager_id, [ 'size' => 96 ] ),
            ] : null;
        } else {
            unset( $course->manager_user_id, $course->manager );
        }
        return $course;
    }

    public function calendar_snapshot( $course_id, $syllabus_id = 0 ) {
        $relationships = $this->get_for_course( $course_id );
        $contributors = (int) $syllabus_id > 0 ? $this->get_for_syllabus( $course_id, $syllabus_id ) : [];
        if ( empty( $contributors ) ) $contributors = $relationships['contributors'];
        return array_map( static function ( $row ) {
            return [
                'library_author_id' => $row['library_author_id'],
                'role' => $row['role'],
                'name' => $row['name'],
                'photo_url' => $row['photo_url'],
                'bio' => $row['bio'],
                'profile_url' => $row['profile_url'],
                'network_profile_url' => $row['network_profile_url'] ?? '',
            ];
        }, $contributors );
    }

    /**
     * Read the complete canonical assignment for an owned Library replacement.
     * Keep dangling references visible so the consumer can refuse them instead
     * of losing assignments through a public profile INNER JOIN.
     *
     * @return array
     * @throws RuntimeException When the current assignment is unavailable or malformed.
     */
    public function required_course_library_relationship_payload( $course_id ) {
        global $wpdb;
        $wpdb->last_error = '';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT library_author_id, role, display_name FROM {$wpdb->prefix}iarf_lms_course_contributors
             WHERE course_id = %d
             ORDER BY CASE WHEN role = %s THEN 0 ELSE 1 END, sort_order ASC, id ASC LOCK IN SHARE MODE",
            (int) $course_id,
            self::ROLE_ORGANISER
        ) );
        if ( ! is_array( $rows ) || $this->required_assignment_database_has_error() ) throw new RuntimeException( 'Could not read course contributors.' );
        $payload = [];
        foreach ( $rows as $row ) {
            if ( ! is_object( $row ) ) throw new RuntimeException( 'Could not read course contributors.' );
            $author_id = filter_var( $row->library_author_id ?? null, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
            $role = $row->role ?? null;
            $display_name = $row->display_name ?? '';
            if ( false === $author_id || ! is_string( $role ) || ! in_array( $role, array_merge( [ self::ROLE_ORGANISER ], self::public_roles() ), true ) || ! is_string( $display_name ) ) {
                throw new RuntimeException( 'Could not read course contributors.' );
            }
            $payload[] = [ 'author_id' => $author_id, 'role' => $role, 'display_name' => $display_name ];
        }
        return $payload;
    }

    /** @phpstan-impure */
    private function required_assignment_database_has_error(): bool {
        global $wpdb;
        return '' !== $wpdb->last_error;
    }

    public function public_actor_user_id( $course_id ) {
        foreach ( $this->get_for_course( $course_id )['contributors'] as $row ) {
            if ( (int) $row['network_user_id'] > 0 ) return (int) $row['network_user_id'];
        }
        return 0;
    }

	/**
	 * Update and verify the legacy single-instructor course projection.
	 *
	 * @param int $course_id LMS course ID.
	 * @param array|null $classification_profiles Admitted transaction-local canonical classification and profile inputs.
	 * @return void
	 * @throws RuntimeException When a required roster read or projection write fails.
	 */
	private function update_legacy_projection( $course_id, $classification_profiles = null ) {
		global $wpdb;

		$relationships = $this->read_course_relationships( array( (int) $course_id ), true, $classification_profiles );

		$relationships = $relationships[ (int) $course_id ] ?? array(
			'contributors' => array(),
			'organisers'   => array(),
		);

		$first = $relationships['contributors'][0] ?? null;

		$data = array(
			'instructor_id'             => $first ? (int) $first['network_user_id'] : 0,
			'instructor_name_override'  => $first && empty( $first['network_user_id'] ) ? $first['name'] : '',
			'instructor_bio_override'   => $first && empty( $first['network_user_id'] ) ? $first['bio'] : '',
			'instructor_image_override' => $first && empty( $first['network_user_id'] ) ? $first['photo_url'] : '',
		);

		$wpdb->last_error = '';

		$updated = $wpdb->update(
			$wpdb->prefix . 'iarf_lms_courses',
			$data,
			array( 'id' => $course_id ),
			array( '%d', '%s', '%s', '%s' ),
			array( '%d' )
		);
		if ( false === $updated || ! empty( $wpdb->last_error ) ) {
			throw new RuntimeException( 'Could not update the course instructor.' );
		}
		// updated_at moves only when the projection changed a stored value, as the database's own ON UPDATE rule did.
		if ( $updated > 0 ) {
			$wpdb->last_error = '';
			$stamped          = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET updated_at = UTC_TIMESTAMP() WHERE id = %d', $wpdb->prefix . 'iarf_lms_courses', $course_id ) );
			if ( false === $stamped || ! empty( $wpdb->last_error ) ) {
				throw new RuntimeException( 'Could not update the course instructor.' );
			}
		}

		$wpdb->last_error = '';

		// This is the write postcondition for the legacy instructor projection.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This required read verifies the write before later queries clear diagnostics.
		$course = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, instructor_id, instructor_name_override, instructor_bio_override, instructor_image_override
				FROM %i WHERE id = %d',
				$wpdb->prefix . 'iarf_lms_courses',
				$course_id
			),
			ARRAY_A
		);

		$projection_fields = array(
			'instructor_id',
			'instructor_name_override',
			'instructor_bio_override',
			'instructor_image_override',
		);

		$valid_course = is_array( $course )
			&& empty( $wpdb->last_error )
			&& isset( $course['id'] )
			&& (int) $course['id'] > 0
			&& (int) $course['id'] === (int) $course_id;
		if ( $valid_course ) {
			foreach ( $projection_fields as $field ) {
				if ( ! array_key_exists( $field, $course ) || null === $course[ $field ] ) {
					$valid_course = false;
					break;
				}
			}
		}
		if ( $valid_course ) {
			$verified_instructor_id = filter_var( $course['instructor_id'], FILTER_VALIDATE_INT );

			$valid_course = false !== $verified_instructor_id
				&& $verified_instructor_id === (int) $data['instructor_id']
				&& (string) $course['instructor_name_override'] === (string) $data['instructor_name_override']
				&& (string) $course['instructor_bio_override'] === (string) $data['instructor_bio_override']
				&& (string) $course['instructor_image_override'] === (string) $data['instructor_image_override'];
		}
		if ( ! $valid_course ) {
			throw new RuntimeException( 'Could not verify the course instructor.' );
		}
	}

	/**
	 * Require persisted enrollment access for every granted Network contributor.
	 *
	 * @param int $course_id Course ID inside the caller's active transaction.
	 * @param array|null $classification_profiles Admitted transaction-local canonical facts for required current principal/type projection.
	 * @return void
	 * @throws RuntimeException When required enrollment persistence fails.
	 */
	public function sync_contributor_access( $course_id, $classification_profiles = null ) {
		global $wpdb;
		$relationships = $this->read_course_relationships( array( $course_id ), true, $classification_profiles );
		foreach ( $relationships[ (int) $course_id ]['contributors'] ?? array() as $row ) {
			$user_id = (int) $row['network_user_id'];
			if ( $user_id <= 0 || empty( $row['grant_access'] ) ) {
				continue;
			}
			$existing = $this->read_contributor_enrollment( $course_id, $user_id );
			if ( null !== $existing ) {
				// Relationship synchronization may repair pending/staff-dropped
				// access under its established policy, but must preserve a
				// participant's explicit voluntary leave and all learning state.
				if ( in_array( $existing['status'], array( 'active', 'completed', 'withdrawn', 'withdrawn_completed' ), true ) ) {
					continue;
				}
				$wpdb->last_error = '';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact locked enrollment status-only repair.
				$updated = $wpdb->update( $wpdb->prefix . 'iarf_lms_enrollment', array( 'status' => 'active' ), array( 'id' => (int) $existing['id'] ), array( '%s' ), array( '%d' ) );
				if ( false === $updated || ! empty( $wpdb->last_error ) ) {
					throw new RuntimeException( 'Could not update contributor enrollment.' );
				}
				$verified = $this->read_contributor_enrollment( $course_id, $user_id );
				if ( null === $verified || (int) $verified['id'] !== (int) $existing['id'] || 'active' !== $verified['status'] || $verified['progress'] !== $existing['progress'] || $verified['date_enrolled'] !== $existing['date_enrolled'] ) {
					throw new RuntimeException( 'Could not verify contributor enrollment.' );
				}
			} else {
				$enrolled_at      = current_time( 'mysql', true );
				$wpdb->last_error = '';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique enrollment upsert changes only status on a concurrent winner.
				$inserted = $wpdb->query(
					$wpdb->prepare(
						"INSERT INTO %i (course_id, user_id, status, progress, date_enrolled)
					 VALUES (%d, %d, 'active', %s, %s)
						 ON DUPLICATE KEY UPDATE status = IF(status IN ('completed', 'withdrawn', 'withdrawn_completed'), status, 'active')",
						$wpdb->prefix . 'iarf_lms_enrollment',
						$course_id,
						$user_id,
						wp_json_encode( array() ),
						$enrolled_at
					)
				);
				if ( false === $inserted || ! empty( $wpdb->last_error ) ) {
					throw new RuntimeException( 'Could not insert contributor enrollment.' );
				}
				$verified = $this->read_contributor_enrollment( $course_id, $user_id );
				$valid    = null !== $verified && in_array( $verified['status'], array( 'active', 'completed', 'withdrawn', 'withdrawn_completed' ), true );
				if ( 1 === $inserted ) {
					$valid = $valid && 'active' === $verified['status'] && '[]' === $verified['progress'] && $enrolled_at === $verified['date_enrolled'];
				} elseif ( 0 !== $inserted && 2 !== $inserted ) {
					$valid = false;
				}
				if ( ! $valid ) {
					throw new RuntimeException( 'Could not verify contributor enrollment.' );
				}
				// Somebody else named this person, so the course team does not get their email address.
				if ( 1 === $inserted && get_current_user_id() !== $user_id && ! IARF_LMS_Added_Participants::record( (int) $course_id, (int) $verified['id'], get_current_user_id() ) ) {
					throw new RuntimeException( 'Could not record who added the contributor.' );
				}
			}
		}
	}

	/**
	 * Read the exact current locked enrollment and validate its complete shape.
	 *
	 * @param int $course_id Expected course ID.
	 * @param int $user_id Expected WordPress principal.
	 * @return array|null Stored row or a clean absence.
	 * @throws RuntimeException When the required current read is invalid.
	 */
	private function read_contributor_enrollment( $course_id, $user_id ) {
		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current enrollment lock and required persistence postcondition.
		$enrollment = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, user_id, course_id, status, progress, date_enrolled FROM %i WHERE course_id = %d AND user_id = %d LIMIT 1 FOR UPDATE',
				$wpdb->prefix . 'iarf_lms_enrollment',
				$course_id,
				$user_id
			),
			ARRAY_A
		);
		if ( ! empty( $wpdb->last_error ) || ( null !== $enrollment && ! is_array( $enrollment ) ) ) {
			throw new RuntimeException( 'Could not read contributor enrollment.' );
		}
		if ( null === $enrollment ) {
			return null;
		}
		foreach ( array( 'id', 'user_id', 'course_id', 'status', 'progress', 'date_enrolled' ) as $field ) {
			if ( ! array_key_exists( $field, $enrollment ) ) {
				throw new RuntimeException( 'Could not read contributor enrollment.' );
			}
		}
		foreach ( array( 'id', 'user_id', 'course_id' ) as $field ) {
			if ( ! is_int( $enrollment[ $field ] ) && ! is_string( $enrollment[ $field ] ) ) {
				throw new RuntimeException( 'Could not read contributor enrollment.' );
			}
		}
		$id            = filter_var( $enrollment['id'], FILTER_VALIDATE_INT );
		$stored_user   = filter_var( $enrollment['user_id'], FILTER_VALIDATE_INT );
		$stored_course = filter_var( $enrollment['course_id'], FILTER_VALIDATE_INT );
		if ( false === $id || $id <= 0 || false === $stored_user || $stored_user !== (int) $user_id || false === $stored_course || $stored_course !== (int) $course_id ) {
			throw new RuntimeException( 'Could not read contributor enrollment.' );
		}
		foreach ( array( 'status', 'progress', 'date_enrolled' ) as $field ) {
			if ( null !== $enrollment[ $field ] && ! is_string( $enrollment[ $field ] ) ) {
				throw new RuntimeException( 'Could not read contributor enrollment.' );
			}
		}
		return $enrollment;
	}

    public function search_authors( $term, $limit = 20 ) {
        global $wpdb;
        $term = trim( sanitize_text_field( $term ) );
        if ( '' === $term ) return new WP_Error( 'missing_author_search_term', 'A non-empty author search term is required.', [ 'status' => 400 ] );
        $like = '%' . $wpdb->esc_like( $term ) . '%';
        $wpdb->last_error = '';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT a.id AS library_author_id, a.name, a.slug, a.author_type, a.entity_type, a.network_user_id, a.bio, a.override_bio,
                    a.photo_path, a.override_photo, 0 AS course_id,
                    '' AS role, '' AS display_name, 0 AS sort_order, 0 AS grant_access, 0 AS receive_notifications
             FROM {$wpdb->prefix}free_library_authors a
             WHERE a.name LIKE %s OR a.slug LIKE %s OR a.id IN (
                 SELECT aa.author_id FROM {$wpdb->prefix}free_library_author_aliases aa WHERE aa.alias_name LIKE %s
             )
             ORDER BY a.name ASC, a.id ASC LIMIT %d",
            $like,
            $like,
            $like,
            max( 1, min( 50, (int) $limit ) )
        ) );
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'lms_author_search_failed', 'Canonical Library authors could not be searched.', [ 'status' => 500 ] );
        }
        return array_map( [ $this, 'format_row' ], $rows );
    }

    /**
     * Return bounded, private-safe WordPress candidates for identity linking.
     * Email addresses, roles and profile/provider fields are intentionally not
     * selected, and the sign-in name is not searched: it can be an address. The canonical author mapping is nullable and never created by
     * this read operation.
     */
    public function search_network_candidates( $term, $limit = 20 ) {
        global $wpdb;
        $term = trim( sanitize_text_field( $term ) );
        if ( '' === $term ) return new WP_Error( 'missing_author_search_term', 'A non-empty author search term is required.', [ 'status' => 400 ] );
        $limit = max( 1, min( 50, (int) $limit ) );
        $like = '%' . $wpdb->esc_like( $term ) . '%';
        $users_table = ! empty( $wpdb->users ) ? $wpdb->users : $wpdb->prefix . 'users';
        $authors_table = $wpdb->prefix . 'free_library_authors';
        $wpdb->last_error = '';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT u.ID AS network_user_id, u.display_name, linked.sole_network_author_id AS library_author_id,
                    linked.mapping_status
             FROM {$users_table} u
             LEFT JOIN (
                 SELECT network_user_id,
                        COUNT(*) AS mapping_count,
                        SUM(CASE WHEN author_type = 'network' THEN 1 ELSE 0 END) AS network_mapping_count,
                        MAX(CASE WHEN author_type = 'network' THEN id ELSE NULL END) AS sole_network_author_id,
                        CASE
                            WHEN COUNT(*) = 1 AND SUM(CASE WHEN author_type = 'network' THEN 1 ELSE 0 END) = 1 THEN 'linked'
                            ELSE 'conflict'
                        END AS mapping_status
                 FROM {$authors_table}
                 WHERE network_user_id > 0
                 GROUP BY network_user_id
             ) linked ON linked.network_user_id = u.ID
             WHERE u.display_name LIKE %s
             ORDER BY u.display_name ASC, u.ID ASC
             LIMIT %d",
            $like,
            $limit
        ) );
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'lms_network_author_search_failed', 'Network author candidates could not be searched.', [ 'status' => 500 ] );
        }
        $candidates = [];
        foreach ( (array) $rows as $row ) {
            $row = is_array( $row ) ? (object) $row : $row;
            $network_user_id = (int) ( $row->network_user_id ?? 0 );
            if ( $network_user_id < 1 ) continue;
            $library_author_id = null;
            if ( null !== ( $row->library_author_id ?? null ) && '' !== (string) ( $row->library_author_id ?? '' ) ) {
                $library_author_id = (int) $row->library_author_id;
                if ( $library_author_id < 1 ) $library_author_id = null;
            }
            $mapping_status = (string) ( $row->mapping_status ?? 'unlinked' );
            if ( ! in_array( $mapping_status, [ 'linked', 'conflict' ], true ) ) $mapping_status = 'unlinked';
            if ( 'linked' !== $mapping_status ) $library_author_id = null;
            $candidates[] = [
                'network_user_id' => $network_user_id,
                'display_name' => sanitize_text_field( (string) ( $row->display_name ?? '' ) ),
                'library_author_id' => $library_author_id,
                'mapping_status' => $mapping_status,
                'match_basis' => 'display_name',
            ];
        }
        return $candidates;
    }

    public function preview_author_creation( $data ) {
        global $wpdb;
        $name = sanitize_text_field( $data['name'] ?? '' );
        $network_user_id = (int) ( $data['network_user_id'] ?? 0 );
        $duplicates = [];
        if ( $name ) {
            $needle = '%' . $wpdb->esc_like( $name ) . '%';
            $duplicates = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, name, slug, author_type, network_user_id FROM {$wpdb->prefix}free_library_authors
                 WHERE name LIKE %s OR id IN (
                    SELECT author_id FROM {$wpdb->prefix}free_library_author_aliases WHERE alias_name LIKE %s
                 ) ORDER BY name LIMIT 10",
                $needle,
                $needle
            ), ARRAY_A );
        }
        $network_conflict = $network_user_id ? $wpdb->get_row( $wpdb->prepare(
            "SELECT id, name, slug FROM {$wpdb->prefix}free_library_authors WHERE network_user_id = %d LIMIT 1",
            $network_user_id
        ), ARRAY_A ) : null;
        return [
            'dry_run' => true,
            'would_create' => empty( $network_conflict ),
            'network_mapping_conflict' => $network_conflict,
            'likely_duplicates' => $duplicates,
            'proposed' => [
                'name' => $name,
                'author_type' => $network_user_id ? 'network' : 'custom',
                'network_user_id' => $network_user_id,
                'entity_type' => sanitize_key( $data['entity_type'] ?? 'person' ),
            ],
        ];
    }

    public static function add_merge_preview( $preview, $target_id, $source_ids ) {
        global $wpdb;
        $source_ids = array_filter( array_map( 'intval', (array) $source_ids ) );
        if ( empty( $source_ids ) ) return $preview;
        $placeholders = implode( ',', array_fill( 0, count( $source_ids ), '%d' ) );
        $preview['lms_course_contributors'] = [
            'rows' => (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_course_contributors WHERE library_author_id IN ({$placeholders})",
                $source_ids
            ) ),
            'target_author_id' => (int) $target_id,
        ];
        $preview['lms_syllabus_contributors'] = [
            'rows' => (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_syllabus_contributors WHERE library_author_id IN ({$placeholders})",
                $source_ids
            ) ),
            'target_author_id' => (int) $target_id,
        ];
        return $preview;
    }

    public static function rewrite_merged_author( $result, $target_id, $source_ids ) {
        global $wpdb;
        if ( is_wp_error( $result ) || false === $result ) return $result;
        $target_id = (int) $target_id;
        $source_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $source_ids ) ) ) );
        if ( $target_id < 1 || empty( $source_ids ) ) return true;
        $table = $wpdb->prefix . 'iarf_lms_course_contributors';
        foreach ( $source_ids as $source_id ) {
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE library_author_id = %d ORDER BY id ASC FOR UPDATE", $source_id ) );
            if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) return self::author_merge_write_error();
            foreach ( $rows as $row ) {
                $existing = $wpdb->get_row( $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE course_id = %d AND library_author_id = %d AND role = %s LIMIT 1 FOR UPDATE",
                    $row->course_id,
                    $target_id,
                    $row->role
                ) );
                if ( false === $existing || ! empty( $wpdb->last_error ) ) return self::author_merge_write_error();
                if ( $existing ) {
                    $updated = $wpdb->update( $table, [
                        'sort_order' => min( (int) $existing->sort_order, (int) $row->sort_order ),
                        'grant_access' => (int) ( $existing->grant_access || $row->grant_access ),
                        'receive_notifications' => (int) ( $existing->receive_notifications || $row->receive_notifications ),
                        'updated_at' => gmdate( 'Y-m-d H:i:s' ),
                    ], [ 'id' => (int) $existing->id ] );
                    if ( false === $updated || false === $wpdb->delete( $table, [ 'id' => (int) $row->id ] ) ) return self::author_merge_write_error();
                } else {
                    if ( false === $wpdb->update( $table, [ 'library_author_id' => $target_id, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => (int) $row->id ] ) ) return self::author_merge_write_error();
                }
            }

            $session_table = $wpdb->prefix . 'iarf_lms_syllabus_contributors';
            $session_rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$session_table} WHERE library_author_id = %d ORDER BY id ASC FOR UPDATE", $source_id ) );
            if ( ! is_array( $session_rows ) || ! empty( $wpdb->last_error ) ) return self::author_merge_write_error();
            foreach ( $session_rows as $row ) {
                $existing = $wpdb->get_row( $wpdb->prepare(
                    "SELECT * FROM {$session_table} WHERE syllabus_id = %d AND library_author_id = %d AND role = %s LIMIT 1 FOR UPDATE",
                    $row->syllabus_id,
                    $target_id,
                    $row->role
                ) );
                if ( false === $existing || ! empty( $wpdb->last_error ) ) return self::author_merge_write_error();
                if ( $existing ) {
                    $updated = $wpdb->update( $session_table, [
                        'sort_order' => min( (int) $existing->sort_order, (int) $row->sort_order ),
                        'updated_at' => gmdate( 'Y-m-d H:i:s' ),
                    ], [ 'id' => (int) $existing->id ] );
                    if ( false === $updated || false === $wpdb->delete( $session_table, [ 'id' => (int) $row->id ] ) ) return self::author_merge_write_error();
                } else {
                    if ( false === $wpdb->update( $session_table, [ 'library_author_id' => $target_id, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => (int) $row->id ] ) ) return self::author_merge_write_error();
                }
            }
        }
        return true;
    }

    private static function author_merge_write_error() {
        return new WP_Error( 'lms_author_merge_failed', __( 'LMS contributor references could not be reconciled.', 'iarf-network' ), [ 'status' => 500 ] );
    }

    public static function guard_author_delete( $result, $author_id ) {
        global $wpdb;
        if ( is_wp_error( $result ) || false === $result ) return $result;
        $author_id = (int) $author_id;
        if ( $author_id < 1 ) return $result;

        $course_count = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_course_contributors WHERE library_author_id = %d",
            $author_id
        ) );
        if ( false === $course_count || ! empty( $wpdb->last_error ) ) return self::author_delete_guard_error();
        $session_count = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_syllabus_contributors WHERE library_author_id = %d",
            $author_id
        ) );
        if ( false === $session_count || ! empty( $wpdb->last_error ) ) return self::author_delete_guard_error();
        if ( (int) $course_count > 0 || (int) $session_count > 0 ) {
            return new WP_Error( 'lms_author_in_use', __( 'This author is still referenced by LMS contributor records. Merge or detach those references before deletion.', 'iarf-network' ), [ 'status' => 409 ] );
        }
        return $result;
    }

    private static function author_delete_guard_error() {
        return new WP_Error( 'lms_author_reference_check_failed', __( 'LMS contributor references could not be checked before author deletion.', 'iarf-network' ), [ 'status' => 503 ] );
    }

    public static function resync_author_courses( $author_id ) {
        if ( self::$resync_suspended ) return;
        self::resync_courses_for_author_ids( [ (int) $author_id ] );
    }

    public static function resync_merged_author_courses( $target_id, $source_ids = [], $preview = [] ) {
        if ( self::$resync_suspended ) return;
        self::resync_courses_for_author_ids( [ (int) $target_id ] );
    }

    public static function suspend_resync( $suspend = true ) {
        self::$resync_suspended = (bool) $suspend;
    }

    private static function resync_courses_for_author_ids( $author_ids ) {
        global $wpdb;
        $author_ids = array_filter( array_map( 'intval', $author_ids ) );
        if ( empty( $author_ids ) ) return;
        $placeholders = implode( ',', array_fill( 0, count( $author_ids ), '%d' ) );
        $course_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT course_id FROM (
                SELECT course_id FROM {$wpdb->prefix}iarf_lms_course_contributors WHERE library_author_id IN ({$placeholders})
                UNION
                SELECT course_id FROM {$wpdb->prefix}iarf_lms_syllabus_contributors WHERE library_author_id IN ({$placeholders})
             ) affected_courses",
            array_merge( $author_ids, $author_ids )
        ) );
        foreach ( $course_ids as $course_id ) {
            // The card and the calendar show the published revision only, so an author edit never publishes
            // working text. A course without a published revision keeps what is public.
            $published = class_exists( 'IARF_LMS_Publication_Service' )
                ? ( new IARF_LMS_Publication_Service() )->get_published_snapshot( (int) $course_id )
                : null;
            $published = is_array( $published ) ? $published : null;
            $course_service = new IARF_Course_Service();
            $course_service->sync_publication_activity( (int) $course_id, $published );
            if ( null !== $published ) $course_service->resync_calendar_snapshots( (int) $course_id, $published );
        }
    }
}
