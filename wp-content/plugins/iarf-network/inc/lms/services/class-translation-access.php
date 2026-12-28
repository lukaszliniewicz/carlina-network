<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The one answer to "what may this person do in this course's translation
 * workspace, in this language": read, save, submit for review, approve and
 * publish the course, and where that answer came from.
 *
 * Sources, weakest first as they combine: a shared review grant (reviewer or
 * editor role, course or session scope), a claimed invitation bound to this
 * person and in date, the language's assigned translator, its declared
 * reviewer, and finally network staff and the course's managers, who may do
 * everything including publishing the course.
 *
 * `save`, `submit` and `approve` are either "all" (every entity in the
 * course) or a list of entity keys (`course:<id>`, `syllabus:<id>`,
 * `attachment:<id>`); an empty list means nobody may. A session grant covers
 * its session's syllabus rows (the session and its occurrences) and the
 * attachments tied to them (`attachments.syllabus_id`); course-wide
 * attachments (`syllabus_id` 0) belong to the course entity only.
 *
 * A session-scoped holder's `read_entities` covers only that session's
 * entities: working translations on read paths are filtered to them, while
 * the course's source (published) content stays readable as context under
 * the visibility rule above. The other sources read every entity.
 *
 * Shared grants are asked through the vendored review helper only, with the
 * item `{language, owner: "network", kind, ref, within}`; its end dates and
 * ledger are honoured there. Actions map view/read, save/save,
 * submit/submit and publish/approve. A shared reviewer may save or submit
 * only inside an assignment they took (section 3.4 of the reviewer contract), so those
 * two actions additionally require a covering reviewer entry that carries
 * an assignment.
 */
final class IARF_LMS_Translation_Access {
	/** The review contract owner for course and session items. */
	const OWNER = 'network';

	/** @var array<string,array<string,mixed>> Per-request access cache. */
	private static $cache = array();

	/** @var array<int,array<string,mixed>> Per-request entity enumeration, by course. */
	private static $entities_cache = array();

	/** @var array<int,list<string>> Per-request target languages, by course. */
	private static $targets_cache = array();

	/** @var array<string,bool> Table readiness for this request, by table name. */
	private static $table_ready_cache = array();

	/** @var IARF_LMS_Translation_Invitation_Service|null One per request: its schema check reads the table list. */
	private static $invitation_service = null;

	/** Forget every cache. Tests and long-running processes call this between cases. */
	public static function reset_cache() {
		self::$cache           = array();
		self::$entities_cache  = array();
		self::$targets_cache   = array();
		self::$table_ready_cache = array();
		self::$invitation_service = null;
	}

	/** The canonical empty answer. */
	public static function empty_access() {
		return array(
			'read'           => false,
			'read_entities'  => array(),
			'save'           => array(),
			'submit'         => array(),
			'approve'        => array(),
			'publish_course' => false,
			'sources'        => array(),
		);
	}

	/** One entity key, as the workspace and the localizations table name it. */
	public static function entity_key( $entity_type, $entity_id ) {
		return sanitize_key( (string) $entity_type ) . ':' . (int) $entity_id;
	}

	/**
	 * What one user may do in one course in one language.
	 *
	 * @param int         $user_id  User ID.
	 * @param int         $course_id Course ID.
	 * @param string      $language Target language tag.
	 * @param object|null $course   Course row when the caller already has it.
	 * @return array{read:bool,read_entities:array|string,save:array|string,submit:array|string,approve:array|string,publish_course:bool,sources:list<string>}
	 */
	public static function access( $user_id, $course_id, $language, $course = null ) {
		$user_id   = (int) $user_id;
		$course_id = (int) $course_id;
		$language  = self::normalize_language( $language );
		if ( $user_id < 1 || $course_id < 1 || '' === $language || 'und' === $language ) return self::empty_access();

		$cache_key = $user_id . '|' . $course_id . '|' . $language;
		if ( isset( self::$cache[ $cache_key ] ) ) return self::$cache[ $cache_key ];

		$result   = self::empty_access();
		$sources  = array();
		$merge_to_all = static function ( array &$target, array &$sources, $source, $key ) {
			$target[ $key ] = 'all';
			if ( ! in_array( $source, $sources, true ) ) $sources[] = $source;
		};
		$merge_list = static function ( array &$target, array &$sources, $source, $key, array $keys ) {
			if ( 'all' === $target[ $key ] ) return;
			$target[ $key ] = array_values( array_unique( array_merge( (array) $target[ $key ], $keys ) ) );
			if ( ! in_array( $source, $sources, true ) ) $sources[] = $source;
		};
		$mark_read_all = static function ( $source ) use ( &$result, &$sources ) {
			$result['read']          = true;
			$result['read_entities'] = 'all';
			if ( ! in_array( $source, $sources, true ) ) $sources[] = $source;
		};

		$course_row = $course;
		if ( ! is_object( $course_row ) && class_exists( 'IARF_LMS_Access_Policy' ) ) {
			$course_row = IARF_LMS_Access_Policy::course( $course_id );
		}

		// Network staff and the course's managers may do everything here.
		$is_staff = function_exists( 'user_can' ) && user_can( $user_id, 'manage_options' );
		$is_manager = $is_staff
			|| ( is_object( $course_row ) && class_exists( 'IARF_LMS_Access_Policy' ) && IARF_LMS_Access_Policy::can_manage( $course_row, $user_id ) );
		if ( $is_manager ) {
			$source = $is_staff ? 'network_staff' : 'course_manager';
			$mark_read_all( $source );
			$result['save']           = 'all';
			$result['submit']         = 'all';
			$result['approve']        = 'all';
			$result['publish_course'] = true;
			$result['sources']        = $sources;
			self::$cache[ $cache_key ] = $result;
			return $result;
		}

		// The language's assigned translator and declared reviewer.
		$assignment = self::language_assignment( $course_id, $language );
		if ( null !== $assignment ) {
			if ( (int) ( $assignment['translator_user_id'] ?? 0 ) === $user_id ) {
				$mark_read_all( 'assigned_translator' );
				$merge_to_all( $result, $sources, 'assigned_translator', 'save' );
				$merge_to_all( $result, $sources, 'assigned_translator', 'submit' );
			}
			if ( (int) ( $assignment['reviewer_user_id'] ?? 0 ) === $user_id ) {
				$mark_read_all( 'declared_reviewer' );
				$merge_to_all( $result, $sources, 'declared_reviewer', 'approve' );
			}
		}

		// A claimed invitation bound to this person and still in date. The
		// invitation service owns the binding and the end date; a claimed
		// invitation made before they existed keeps granting access.
		if ( class_exists( 'IARF_LMS_Translation_Invitation_Service' ) ) {
			$capabilities = self::invitations()->capabilities_for_user( $course_id, $language, $user_id );
			if ( in_array( IARF_LMS_Translation_Invitation_Service::CAPABILITY_TARGET_TRANSLATION, (array) $capabilities, true ) ) {
				$mark_read_all( 'invitation' );
				$merge_to_all( $result, $sources, 'invitation', 'save' );
				$merge_to_all( $result, $sources, 'invitation', 'submit' );
			} elseif ( ! empty( $capabilities ) ) {
				// A subtitle-only invitation still admits its holder to the
				// working read (the subtitle workspace), as before; it does
				// not make them a translator of the course texts.
				$mark_read_all( 'invitation' );
			}
		}

		// Shared review grants, through the vendored helper only. A right
		// from a shared grant alone never opens a course the person may not
		// already see (contract 3.4): staff, managers, the assigned
		// translator, the declared reviewer and invitations each name the
		// course themselves and are unaffected.
		if ( class_exists( 'IARF_Translation_Review_V1' ) && method_exists( 'IARF_Translation_Review_V1', 'can' ) ) {
			self::apply_shared_grants( $user_id, $course_id, $language, $course_row, $result, $sources, $mark_read_all, $merge_to_all, $merge_list );
		}

		foreach ( [ 'save', 'submit', 'approve' ] as $key ) {
			if ( is_array( $result[ $key ] ) ) {
				$result[ $key ] = array_values( array_unique( $result[ $key ] ) );
				sort( $result[ $key ], SORT_STRING );
			}
		}
		if ( is_array( $result['read_entities'] ) ) {
			$result['read_entities'] = array_values( array_unique( $result['read_entities'] ) );
			sort( $result['read_entities'], SORT_STRING );
		}
		$result['sources'] = $sources;
		self::$cache[ $cache_key ] = $result;
		return $result;
	}

	/** Whether the LMS's own policy lets this person view the course at all. */
	private static function shared_grant_course_visible( $course_row, $user_id ) {
		if ( ! is_object( $course_row ) || ! class_exists( 'IARF_LMS_Access_Policy' ) ) return false;
		try {
			return (bool) IARF_LMS_Access_Policy::can_view_content( $course_row, (int) $user_id );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Fold shared-grant answers into $result. Asked per item (the course and
	 * each session), never per entity row: the session's entities are
	 * enumerated once per course.
	 *
	 * @param array<string,mixed> $result    Access being built, by reference.
	 * @param list<string>        $sources   Sources so far, by reference.
	 */
	private static function apply_shared_grants( $user_id, $course_id, $language, $course_row, array &$result, array &$sources, callable $mark_read_all, callable $merge_to_all, callable $merge_list ) {
		// Without a shared grant every right below is refused, so the course and session lookups are skipped.
		if ( [] === IARF_Translation_Review_V1::grants( $user_id ) ) return;
		if ( ! self::shared_grant_course_visible( $course_row, $user_id ) ) return;
		$can = static function ( $action, array $item ) use ( $user_id ) {
			return IARF_Translation_Review_V1::can( $user_id, $action, $item );
		};
		$role_of = static function () use ( $user_id, $language ) {
			$role = method_exists( 'IARF_Translation_Review_V1', 'role' )
				? IARF_Translation_Review_V1::role( $user_id, $language, self::OWNER )
				: null;
			return 'editor' === $role ? 'shared_grant_editor' : 'shared_grant_reviewer';
		};
		// A reviewer changes text only inside work they took (contract 3.4):
		// a covering reviewer entry must carry an assignment. Editors need none.
		$may_work = static function ( array $item ) use ( $user_id ) {
			foreach ( IARF_Translation_Review_V1::grants( $user_id ) as $entry ) {
				if ( ! IARF_Translation_Review_V1::covers( $entry, $item ) ) continue;
				if ( 'editor' === ( $entry['role'] ?? null ) ) return true;
				if ( 'reviewer' === ( $entry['role'] ?? null ) && null !== ( $entry['assignment'] ?? null ) ) return true;
			}
			return false;
		};

		$course_item = array(
			'language' => $language,
			'owner'    => self::OWNER,
			'kind'     => 'course',
			'ref'      => 'course.' . $course_id,
			'within'   => array(),
		);
		$any = false;
		if ( $can( 'view', $course_item ) ) {
			$mark_read_all( $role_of() );
			$any = true;
		}
		if ( $can( 'save', $course_item ) && $may_work( $course_item ) ) {
			$merge_to_all( $result, $sources, $role_of(), 'save' );
			$any = true;
		}
		if ( $can( 'submit', $course_item ) && $may_work( $course_item ) ) {
			$merge_to_all( $result, $sources, $role_of(), 'submit' );
			$any = true;
		}
		if ( $can( 'publish', $course_item ) ) {
			$merge_to_all( $result, $sources, $role_of(), 'approve' );
			$any = true;
		}
		if ( 'all' === $result['save'] && 'all' === $result['submit'] && 'all' === $result['approve'] && $result['read'] ) {
			return;
		}

		// One session at a time: a grant on the course reaches its sessions
		// through `within`; a grant on a session reaches only its entities.
		$entities = self::course_entities( $course_id );
		foreach ( $entities['sessions'] as $session_id => $session_keys ) {
			$item = array(
				'language' => $language,
				'owner'    => self::OWNER,
				'kind'     => 'session',
				'ref'      => 'session.' . (int) $session_id,
				'within'   => array( 'course.' . $course_id ),
			);
			if ( $can( 'view', $item ) ) {
				$result['read'] = true;
				if ( 'all' !== $result['read_entities'] ) {
					$result['read_entities'] = array_merge( (array) $result['read_entities'], $session_keys );
				}
				if ( ! in_array( $role_of(), $sources, true ) ) $sources[] = $role_of();
				$any = true;
			}
			if ( $can( 'save', $item ) && $may_work( $item ) ) {
				$merge_list( $result, $sources, $role_of(), 'save', $session_keys );
				$any = true;
			}
			if ( $can( 'submit', $item ) && $may_work( $item ) ) {
				$merge_list( $result, $sources, $role_of(), 'submit', $session_keys );
				$any = true;
			}
			if ( $can( 'publish', $item ) ) {
				$merge_list( $result, $sources, $role_of(), 'approve', $session_keys );
				$any = true;
			}
		}
		unset( $any );
	}

	/** Whether the user may read the course's working text in this language. */
	public static function can_read( $user_id, $course_id, $language, $course = null ) {
		return (bool) self::access( $user_id, $course_id, $language, $course )['read'];
	}

	/** Whether the user may save this entity's text in this language. */
	public static function can_save_entity( $user_id, $course_id, $language, $entity_type, $entity_id, $course = null ) {
		return self::covers_entity( self::access( $user_id, $course_id, $language, $course )['save'], $entity_type, $entity_id, $course_id );
	}

	/** Whether the user may hand this entity in for review in this language. */
	public static function can_submit_entity( $user_id, $course_id, $language, $entity_type, $entity_id, $course = null ) {
		return self::covers_entity( self::access( $user_id, $course_id, $language, $course )['submit'], $entity_type, $entity_id, $course_id );
	}

	/** Whether the user may approve this entity in this language. */
	public static function can_approve_entity( $user_id, $course_id, $language, $entity_type, $entity_id, $course = null ) {
		return self::covers_entity( self::access( $user_id, $course_id, $language, $course )['approve'], $entity_type, $entity_id, $course_id );
	}

	/** Whether the user may read this entity's working text in this language. */
	public static function can_read_entity( $user_id, $course_id, $language, $entity_type, $entity_id, $course = null ) {
		return self::covers_entity( self::access( $user_id, $course_id, $language, $course )['read_entities'], $entity_type, $entity_id, $course_id );
	}

	/** Whether the user may publish the course (staff and managers only). */
	public static function can_publish_course( $user_id, $course_id, $course = null ) {
		$user_id   = (int) $user_id;
		$course_id = (int) $course_id;
		if ( $user_id < 1 || $course_id < 1 ) return false;
		if ( function_exists( 'user_can' ) && user_can( $user_id, 'manage_options' ) ) return true;
		$course_row = $course;
		if ( ! is_object( $course_row ) && class_exists( 'IARF_LMS_Access_Policy' ) ) {
			$course_row = IARF_LMS_Access_Policy::course( $course_id );
		}
		return is_object( $course_row ) && class_exists( 'IARF_LMS_Access_Policy' )
			&& IARF_LMS_Access_Policy::can_manage( $course_row, $user_id );
	}

	/** Whether an "all"-or-list answer covers one entity. */
	public static function covers_entity( $answer, $entity_type, $entity_id, $course_id = 0 ) {
		if ( 'all' === $answer ) return true;
		if ( ! is_array( $answer ) ) return false;
		return in_array( self::entity_key( $entity_type, $entity_id ), $answer, true );
	}

	/**
	 * The course's target languages the user may read the working text in.
	 *
	 * @return list<string>
	 */
	public static function read_languages( $course_id, $user_id, $course = null ) {
		return self::languages_where( $course_id, $user_id, 'read', $course );
	}

	/**
	 * The course's target languages this user may save some text in.
	 *
	 * @return list<string>
	 */
	public static function save_languages( $course_id, $user_id, $course = null ) {
		return self::languages_where( $course_id, $user_id, 'save', $course );
	}

	/**
	 * Languages of one course a user may act in, by the named answer key.
	 * For save/submit/approve any non-empty answer counts.
	 *
	 * @return list<string>
	 */
	private static function languages_where( $course_id, $user_id, $key, $course = null ) {
		$out = array();
		foreach ( self::target_languages( $course_id ) as $language ) {
			$answer = self::access( $user_id, $course_id, $language, $course )[ $key ] ?? null;
			$ok = 'read' === $key ? (bool) $answer : ( 'all' === $answer || ( is_array( $answer ) && [] !== $answer ) );
			if ( $ok ) $out[] = $language;
		}
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * A per-user course map for listings: for every course the user is tied
	 * to (direct assignment, invitation, management or a named shared
	 * grant), the language answers. Staff and holders of a whole-kind shared
	 * grant are reported as `all` with the languages that unbounded answer
	 * covers, because their course set is every course.
	 *
	 * @return array{courses:array<int,array<string,array<string,mixed>>>,all_languages:list<string>}
	 */
	public static function catalogue_access( $user_id ) {
		$user_id = (int) $user_id;
		$out = array( 'courses' => array(), 'all_languages' => array() );
		if ( $user_id < 1 ) return $out;
		if ( function_exists( 'user_can' ) && user_can( $user_id, 'manage_options' ) ) {
			$out['all_languages'] = self::all_target_languages();
			return $out;
		}
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) ) return $out;

		$candidate_ids = array();
		$add = static function ( $course_id ) use ( &$candidate_ids ) {
			$course_id = (int) $course_id;
			if ( $course_id > 0 ) $candidate_ids[ $course_id ] = true;
		};

		// Direct translator/reviewer rows.
		if ( self::table_ready( 'iarf_lms_course_languages' ) ) {
			foreach ( (array) $wpdb->get_col( $wpdb->prepare(
				"SELECT DISTINCT course_id FROM {$wpdb->prefix}iarf_lms_course_languages WHERE translator_user_id = %d OR reviewer_user_id = %d",
				$user_id, $user_id
			) ) as $course_id ) $add( $course_id );
		}
		// Courses this user manages.
		foreach ( (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}iarf_lms_courses WHERE manager_user_id = %d OR instructor_id = %d",
			$user_id, $user_id
		) ) as $course_id ) $add( $course_id );
		if ( self::table_ready( 'iarf_lms_course_staff' ) ) {
			foreach ( (array) $wpdb->get_col( $wpdb->prepare(
				"SELECT DISTINCT course_id FROM {$wpdb->prefix}iarf_lms_course_staff WHERE user_id = %d AND status = 'active'",
				$user_id
			) ) as $course_id ) $add( $course_id );
		}
		// Claimed invitations (still in date when the column exists).
		if ( class_exists( 'IARF_LMS_Translation_Invitation_Service' ) && self::table_ready( 'iarf_lms_translation_grants' ) && self::table_ready( 'iarf_lms_translation_invites' ) ) {
			$access_until = '';
			if ( class_exists( 'IARF_LMS_DB_Installer' ) && IARF_LMS_DB_Installer::translation_access_column_ready( 'iarf_lms_translation_invites', 'access_until' ) ) {
				$access_until = ' AND (i.access_until IS NULL OR i.access_until > UTC_TIMESTAMP())';
			}
			foreach ( (array) $wpdb->get_col( $wpdb->prepare(
				"SELECT DISTINCT g.course_id FROM {$wpdb->prefix}iarf_lms_translation_grants g INNER JOIN {$wpdb->prefix}iarf_lms_translation_invites i ON i.id = g.invite_id WHERE g.user_id = %d AND g.revoked_at IS NULL AND i.status = 'claimed' AND i.claimed_by_user_id = %d AND i.revoked_at IS NULL{$access_until}",
				$user_id, $user_id
			) ) as $course_id ) $add( $course_id );
		}
		// Shared grants: named course/session refs name their courses; a
		// whole-kind or unbounded scope names every course in its language.
		if ( class_exists( 'IARF_Translation_Review_V1' ) && method_exists( 'IARF_Translation_Review_V1', 'grants' ) ) {
			foreach ( IARF_Translation_Review_V1::grants( $user_id ) as $entry ) {
				$scope = is_array( $entry['scope'] ?? null ) ? $entry['scope'] : array();
				$scope_owner = $scope['owner'] ?? null;
				if ( null !== $scope_owner && self::OWNER !== $scope_owner ) continue;
				$language = self::normalize_language( $entry['language'] ?? '' );
				if ( '' === $language ) continue;
				if ( ! isset( $scope['kind'] ) && ! isset( $scope['refs'] ) ) {
					if ( ! in_array( $language, $out['all_languages'], true ) ) $out['all_languages'][] = $language;
					continue;
				}
				if ( isset( $scope['kind'] ) ) {
					// Only a course or session kind covers courses; an
					// activity or event kind grant names no course at all.
					if ( in_array( $scope['kind'], [ 'course', 'session' ], true ) && ! in_array( $language, $out['all_languages'], true ) ) $out['all_languages'][] = $language;
					continue;
				}
				foreach ( (array) ( $scope['refs'] ?? [] ) as $ref ) {
					if ( ! is_string( $ref ) || ! preg_match( '/^(?:course|session)\.([1-9][0-9]*)$/D', $ref, $match ) ) continue;
					if ( str_starts_with( $ref, 'course.' ) ) {
						$add( (int) $match[1] );
						continue;
					}
					$session_course = self::course_of_session( (int) $match[1] );
					if ( $session_course > 0 ) $add( $session_course );
				}
			}
		}

		foreach ( array_keys( $candidate_ids ) as $course_id ) {
			foreach ( self::target_languages( $course_id ) as $language ) {
				$access = self::access( $user_id, $course_id, $language );
				if ( ! $access['read'] ) continue;
				$out['courses'][ $course_id ][ $language ] = array(
					'read'             => true,
					'can_translate'    => 'all' === $access['save'] || ( is_array( $access['save'] ) && [] !== $access['save'] ),
					'can_submit_review' => 'all' === $access['submit'] || ( is_array( $access['submit'] ) && [] !== $access['submit'] ),
					'can_approve'      => 'all' === $access['approve'] || ( is_array( $access['approve'] ) && [] !== $access['approve'] ),
					'editable'         => $access['save'],
					'read_entities'    => $access['read_entities'],
					'submittable'      => $access['submit'],
					'approvable'       => $access['approve'],
				);
			}
		}
		sort( $out['all_languages'], SORT_STRING );
		return $out;
	}

	/**
	 * Whether anything in the LMS could give this user translation access, as
	 * catalogue_access() reads it: a course language they translate or review,
	 * a course they manage or teach, an active staff place, or an invitation
	 * grant not revoked. Over-inclusive on purpose (catalogue_access() decides).
	 * One query once the LMS schema has every one of those tables; true where it
	 * cannot ask in one, so nobody is left out; false where the LMS is not installed.
	 */
	public static function may_grant_access( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id < 1 ) return false;
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) ) return false;
		$version = function_exists( 'get_option' ) ? (string) get_option( 'iarf_lms_db_version', '' ) : '';
		if ( '' === $version ) return false;
		if ( version_compare( $version, '1.14.0', '<' ) ) return true;
		$p = $wpdb->prefix;
		$previous_error = (string) ( $wpdb->last_error ?? '' );
		try {
			$wpdb->last_error = '';
			$found = $wpdb->get_var( $wpdb->prepare(
				"SELECT EXISTS (SELECT 1 FROM {$p}iarf_lms_course_languages WHERE translator_user_id = %d OR reviewer_user_id = %d)"
				. " OR EXISTS (SELECT 1 FROM {$p}iarf_lms_courses WHERE manager_user_id = %d OR instructor_id = %d)"
				. " OR EXISTS (SELECT 1 FROM {$p}iarf_lms_course_staff WHERE user_id = %d AND status = 'active')"
				. " OR EXISTS (SELECT 1 FROM {$p}iarf_lms_translation_grants WHERE user_id = %d AND revoked_at IS NULL)",
				$user_id, $user_id, $user_id, $user_id, $user_id, $user_id
			) );
			$error = (string) ( $wpdb->last_error ?? '' );
			$wpdb->last_error = $previous_error;
			return '' !== $error || 1 === (int) $found;
		} catch ( Throwable $error ) {
			$wpdb->last_error = $previous_error;
			return true;
		}
	}

	/** Every distinct target language any course declares. */
	private static function all_target_languages() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! self::table_ready( 'iarf_lms_course_languages' ) ) return array();
		$out = array();
		foreach ( (array) $wpdb->get_col( "SELECT DISTINCT language_code FROM {$wpdb->prefix}iarf_lms_course_languages" ) as $language ) {
			$code = self::normalize_language( $language );
			if ( '' !== $code && 'und' !== $code ) $out[] = $code;
		}
		$out = array_values( array_unique( $out ) );
		sort( $out, SORT_STRING );
		return $out;
	}

	/** The course a syllabus row (session or occurrence) belongs to. */
	private static function course_of_session( $session_id ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! self::table_ready( 'iarf_lms_syllabus' ) ) return 0;
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT course_id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE id = %d",
			(int) $session_id
		) );
	}

	/** The direct assignment row of one course language, or null. */
	private static function language_assignment( $course_id, $language ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! self::table_ready( 'iarf_lms_course_languages' ) ) return null;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT translator_user_id,reviewer_user_id FROM {$wpdb->prefix}iarf_lms_course_languages WHERE course_id = %d AND language_code = %s",
			(int) $course_id, $language
		), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** The course's enabled target language tags, normalised and sorted. */
	public static function target_languages( $course_id ) {
		$course_id = (int) $course_id;
		if ( isset( self::$targets_cache[ $course_id ] ) ) return self::$targets_cache[ $course_id ];
		$out = array();
		global $wpdb;
		if ( $course_id > 0 && is_object( $wpdb ) && self::table_ready( 'iarf_lms_course_languages' ) ) {
			foreach ( (array) $wpdb->get_col( $wpdb->prepare(
				"SELECT language_code FROM {$wpdb->prefix}iarf_lms_course_languages WHERE course_id = %d",
				$course_id
			) ) as $language ) {
				$code = self::normalize_language( $language );
				if ( '' !== $code && 'und' !== $code ) $out[] = $code;
			}
		}
		$out = array_values( array_unique( $out ) );
		sort( $out, SORT_STRING );
		self::$targets_cache[ $course_id ] = $out;
		return $out;
	}

	/**
	 * One course's entities grouped for session grants: top-level session
	 * ID => its entity keys (the session row, its occurrence rows, and the
	 * attachments tied to any of them), plus the course-level keys (the
	 * course entity and course-wide attachments).
	 *
	 * @return array{sessions:array<int,list<string>>,course_keys:list<string>}
	 */
	public static function course_entities( $course_id ) {
		$course_id = (int) $course_id;
		if ( isset( self::$entities_cache[ $course_id ] ) ) return self::$entities_cache[ $course_id ];
		$entities = array(
			'sessions'     => array(),
			'course_keys'  => array( self::entity_key( 'course', $course_id ) ),
		);
		global $wpdb;
		if ( $course_id > 0 && is_object( $wpdb ) ) {
			$top_of = array();
			if ( self::table_ready( 'iarf_lms_syllabus' ) ) {
				foreach ( (array) $wpdb->get_results( $wpdb->prepare(
					"SELECT id,parent_id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d ORDER BY id ASC",
					$course_id
				), ARRAY_A ) as $row ) {
					$id = (int) ( $row['id'] ?? 0 );
					if ( $id < 1 ) continue;
					$parent = (int) ( $row['parent_id'] ?? 0 );
					$top = $parent > 0 ? $parent : $id;
					$top_of[ $id ] = $top;
					$entities['sessions'][ $top ][] = self::entity_key( 'syllabus', $id );
				}
			}
			if ( self::table_ready( 'iarf_lms_attachments' ) ) {
				foreach ( (array) $wpdb->get_results( $wpdb->prepare(
					"SELECT id,syllabus_id FROM {$wpdb->prefix}iarf_lms_attachments WHERE course_id = %d ORDER BY id ASC",
					$course_id
				), ARRAY_A ) as $row ) {
					$id = (int) ( $row['id'] ?? 0 );
					if ( $id < 1 ) continue;
					$key = self::entity_key( 'attachment', $id );
					$syllabus_id = (int) ( $row['syllabus_id'] ?? 0 );
					if ( $syllabus_id > 0 && isset( $top_of[ $syllabus_id ] ) ) {
						$entities['sessions'][ $top_of[ $syllabus_id ] ][] = $key;
					} elseif ( $syllabus_id > 0 ) {
						// Tied to a syllabus row this enumeration did not see
						// (deleted session): the tie itself names the session.
						$entities['sessions'][ $syllabus_id ][] = $key;
					} else {
						$entities['course_keys'][] = $key;
					}
				}
			}
		}
		foreach ( $entities['sessions'] as &$keys ) {
			$keys = array_values( array_unique( $keys ) );
			sort( $keys, SORT_STRING );
		}
		unset( $keys );
		$entities['course_keys'] = array_values( array_unique( $entities['course_keys'] ) );
		sort( $entities['course_keys'], SORT_STRING );
		self::$entities_cache[ $course_id ] = $entities;
		return $entities;
	}

	/** The request's invitation service. */
	private static function invitations() {
		if ( null === self::$invitation_service ) self::$invitation_service = new IARF_LMS_Translation_Invitation_Service();
		return self::$invitation_service;
	}

	/**
	 * Whether a table exists, without throwing on a bare test double. The answer is kept for the request, so
	 * each language of a page does not ask the database for the same table list again. A thrown error is not kept.
	 */
	private static function table_ready( $suffix ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) ) return false;
		$table = $wpdb->prefix . $suffix;
		if ( array_key_exists( $table, self::$table_ready_cache ) ) return self::$table_ready_cache[ $table ];
		$previous_error = (string) ( $wpdb->last_error ?? '' );
		try {
			$wpdb->last_error = '';
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
			$error = (string) ( $wpdb->last_error ?? '' );
			$wpdb->last_error = $previous_error;
			self::$table_ready_cache[ $table ] = $found === $table && '' === $error;
		} catch ( Throwable $error ) {
			$wpdb->last_error = $previous_error;
			return false;
		}
		return self::$table_ready_cache[ $table ];
	}

	/** Normalise a language tag the way the course tables store it. */
	private static function normalize_language( $language ) {
		if ( class_exists( 'IARF_LMS_Localization_Service' ) && method_exists( 'IARF_LMS_Localization_Service', 'normalize_language' ) ) {
			$code = IARF_LMS_Localization_Service::normalize_language( (string) $language );
			return is_string( $code ) ? trim( $code ) : '';
		}
		if ( class_exists( 'IARF_LMS_Language_Registry' ) && method_exists( 'IARF_LMS_Language_Registry', 'normalize_language' ) ) {
			$code = IARF_LMS_Language_Registry::normalize_language( (string) $language );
			return is_string( $code ) ? trim( $code ) : '';
		}
		return strtolower( trim( (string) $language ) );
	}
}
