<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Read-only per-course draft preview policy and grant lifecycle.
 *
 * Grants name approved Network accounts only, expire, and are revocable.
 * A grant alone never confers edit, publish, translation, analytics,
 * participants, discussion, enrollment, progress, subtitle, or media-write
 * ability: it only permits a learner-safe read of the working draft through
 * the explicit ?view=working_draft path.
 */
final class IARF_LMS_Course_Preview_Service {
    const VIEW_DRAFT = 'working_draft';
    const DEFAULT_DURATION_DAYS = 7;
    const MAX_DURATION_DAYS = 30;

    private static function allowed_durations() {
        return [ 1, 7, 30 ];
    }

    private function grants() {
        return new IARF_LMS_Course_Preview_Grant_Repository();
    }

    /**
     * Normalize the explicit view selector. Unknown values are declined with
     * a 400 rather than silently falling back to the published read.
     */
    public function normalize_view( $raw ) {
        $view = is_string( $raw ) ? trim( $raw ) : '';
        if ( '' === $view ) return '';
        if ( self::VIEW_DRAFT === $view ) return self::VIEW_DRAFT;
        return new WP_Error( 'invalid_view', 'Unknown course view. Omit view for the default read or use view=working_draft for an authorized draft preview.', [ 'status' => 400 ] );
    }

    public function is_preview_request( $view ) {
        return self::VIEW_DRAFT === $view;
    }

    /**
     * Resolve preview intent for a read. Returns array with keys:
     * is_preview (bool), use_draft (bool), error (WP_Error|null).
     *
     * Managers always satisfy preview intent. Named grantees with an active
     * unexpired unrevoked grant satisfy it. Everyone else receives an error
     * and must never silently fall back to the published revision.
     */
    public function resolve_for_read( $course, $user_id, $view ) {
        if ( ! $this->is_preview_request( $view ) ) {
            return [ 'is_preview' => false, 'use_draft' => false, 'error' => null ];
        }
        $user_id = absint( $user_id );
        if ( $user_id < 1 || ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
            return [ 'is_preview' => true, 'use_draft' => false, 'error' => new WP_Error( 'preview_login_required', 'Sign in with a granted account to preview this working draft.', [ 'status' => 401 ] ) ];
        }
        if ( ! is_object( $course ) ) {
            return [ 'is_preview' => true, 'use_draft' => false, 'error' => new WP_Error( 'not_found', 'Course not found.', [ 'status' => 404 ] ) ];
        }
        if ( ! IARF_LMS_Access_Policy::is_network_member( $user_id ) ) {
            return [ 'is_preview' => true, 'use_draft' => false, 'error' => new WP_Error( 'preview_forbidden', 'This working draft preview is not available to your account.', [ 'status' => 403 ] ) ];
        }
        if ( IARF_LMS_Access_Policy::can_manage( $course, $user_id ) ) {
            return [ 'is_preview' => true, 'use_draft' => true, 'error' => null ];
        }
        if ( $this->grants()->has_active_grant( (int) ( $course->id ?? 0 ), $user_id ) ) {
            return [ 'is_preview' => true, 'use_draft' => true, 'error' => null ];
        }
        return [ 'is_preview' => true, 'use_draft' => false, 'error' => new WP_Error( 'preview_forbidden', 'This working draft preview is not available to your account.', [ 'status' => $user_id ? 403 : 401 ] ) ];
    }

    public function can_grant( $course, $actor_id ) {
        if ( ! is_object( $course ) || ! absint( $actor_id ) ) return false;
        return IARF_LMS_Access_Policy::can_manage_course_staff( $course, absint( $actor_id ) );
    }

    public function list_grants( $course_id, $actor_id ) {
        $course_id = absint( $course_id );
        $actor_id = absint( $actor_id );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! $this->can_grant( $course, $actor_id ) ) {
            return new WP_Error( 'preview_access_forbidden', 'Only a course manager may manage draft preview access.', [ 'status' => 403 ] );
        }
        $rows = $this->grants()->list_for_course( $course_id );
        $grants = [];
        foreach ( (array) $rows as $row ) {
            $row = (array) $row;
            $user_id = (int) ( $row['user_id'] ?? 0 );
            if ( $user_id < 1 ) continue;
            $grants[] = $this->present_grant( $row );
        }
        return [ 'course_id' => $course_id, 'grants' => $grants ];
    }

    public function grant_access( $course_id, $target_user_id, $actor_id, $duration_days = self::DEFAULT_DURATION_DAYS ) {
        $course_id = absint( $course_id );
        $target_user_id = absint( $target_user_id );
        $actor_id = absint( $actor_id );
        $duration_days = absint( $duration_days ?: self::DEFAULT_DURATION_DAYS );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( $actor_id < 1 ) return new WP_Error( 'preview_login_required', 'Sign in before managing draft preview access.', [ 'status' => 401 ] );
        if ( ! $this->can_grant( $course, $actor_id ) ) {
            return new WP_Error( 'preview_access_forbidden', 'Only a course manager may grant draft preview access.', [ 'status' => 403 ] );
        }
        if ( $target_user_id < 1 ) return new WP_Error( 'preview_user_required', 'A target user is required.', [ 'status' => 400 ] );
        if ( ! in_array( $duration_days, self::allowed_durations(), true ) ) {
            return new WP_Error( 'preview_duration_invalid', 'Duration must be one of 1, 7, or 30 days.', [ 'status' => 400 ] );
        }
        $target = function_exists( 'get_userdata' ) ? get_userdata( $target_user_id ) : null;
        if ( ! $target ) return new WP_Error( 'preview_user_unknown', 'That user does not exist.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Access_Policy::is_network_member( $target_user_id ) ) {
            return new WP_Error( 'preview_user_unapproved', 'Only approved Network accounts may receive draft preview access.', [ 'status' => 403 ] );
        }
        $repository = $this->grants();
        if ( ! $repository->is_available() ) {
            return new WP_Error( 'preview_access_unavailable', 'Draft preview access is currently unavailable.', [ 'status' => 503 ] );
        }
        $expires_at = gmdate( 'Y-m-d H:i:s', time() + $duration_days * DAY_IN_SECONDS );
        if ( ! $repository->grant( $course_id, $target_user_id, $actor_id, $expires_at ) ) {
            return new WP_Error( 'preview_grant_failed', 'Could not record the preview grant.', [ 'status' => 500 ] );
        }
        if ( class_exists( 'IARF_LMS_Learning_Audit_Service' ) ) {
            IARF_LMS_Learning_Audit_Service::record( 'course_preview_grant_issued', $course_id, 'course_preview_grant', $target_user_id, [ 'expires_at' => $expires_at, 'duration_days' => $duration_days ], '', null, [ 'expires_at' => $expires_at ], $actor_id );
        }
        $active = $repository->get_active( $course_id, $target_user_id );
        return [ 'grant' => $this->present_grant( $active ?: [ 'course_id' => $course_id, 'user_id' => $target_user_id, 'granted_by' => $actor_id, 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'expires_at' => $expires_at, 'revoked_at' => null ] ) ];
    }

    public function revoke_access( $course_id, $target_user_id, $actor_id ) {
        $course_id = absint( $course_id );
        $target_user_id = absint( $target_user_id );
        $actor_id = absint( $actor_id );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( $actor_id < 1 ) return new WP_Error( 'preview_login_required', 'Sign in before managing draft preview access.', [ 'status' => 401 ] );
        if ( ! $this->can_grant( $course, $actor_id ) ) {
            return new WP_Error( 'preview_access_forbidden', 'Only a course manager may revoke draft preview access.', [ 'status' => 403 ] );
        }
        if ( $target_user_id < 1 ) return new WP_Error( 'preview_user_required', 'A target user is required.', [ 'status' => 400 ] );
        $repository = $this->grants();
        if ( ! $repository->is_available() ) {
            return new WP_Error( 'preview_access_unavailable', 'Draft preview access is currently unavailable.', [ 'status' => 503 ] );
        }
        if ( ! $repository->revoke( $course_id, $target_user_id ) ) {
            return new WP_Error( 'preview_grant_missing', 'No active preview grant was found for that user.', [ 'status' => 404 ] );
        }
        if ( class_exists( 'IARF_LMS_Learning_Audit_Service' ) ) {
            IARF_LMS_Learning_Audit_Service::record( 'course_preview_grant_revoked', $course_id, 'course_preview_grant', $target_user_id, [], '', null, null, $actor_id );
        }
        return [ 'success' => true, 'course_id' => $course_id, 'user_id' => $target_user_id ];
    }

    /**
     * Minimal grant payload: identities and lifecycle only, never emails,
     * rosters, or course content.
     */
    private function present_grant( array $row ) {
        $user_id = (int) ( $row['user_id'] ?? 0 );
        $display_name = '';
        if ( $user_id > 0 && function_exists( 'get_userdata' ) ) {
            $user = get_userdata( $user_id );
            if ( $user && isset( $user->display_name ) ) $display_name = (string) $user->display_name;
        }
        $revoked = ! empty( $row['revoked_at'] );
        $expired = ! $revoked && '' !== (string) ( $row['expires_at'] ?? '' ) && strtotime( (string) $row['expires_at'] . ' UTC' ) <= time();
        return [
            'course_id' => (int) ( $row['course_id'] ?? 0 ),
            'user_id' => $user_id,
            'display_name' => $display_name,
            'granted_by' => (int) ( $row['granted_by'] ?? 0 ),
            'created_at' => (string) ( $row['created_at'] ?? '' ),
            'expires_at' => (string) ( $row['expires_at'] ?? '' ),
            'revoked_at' => isset( $row['revoked_at'] ) ? (string) $row['revoked_at'] : null,
            'status' => $revoked ? 'revoked' : ( $expired ? 'expired' : 'active' ),
        ];
    }

    /**
     * Append the explicit preview selector to gated draft URLs so follow-up
     * reads recheck the grant instead of falling back to published content.
     */
    public function preview_url( $url ) {
        if ( ! is_string( $url ) || '' === $url ) return $url;
        if ( ! function_exists( 'add_query_arg' ) ) {
            return $url . ( strpos( $url, '?' ) === false ? '?' : '&' ) . 'view=' . self::VIEW_DRAFT;
        }
        return add_query_arg( 'view', self::VIEW_DRAFT, $url );
    }

    /**
     * Whether localization working reads (languages, tracks, localizations)
     * may resolve from the working tables for this response. Managers and
     * assigned translators keep the existing behavior; an authorized explicit
     * draft preview is included without widening any edit, translation, or
     * global content gate.
     */
    public function working_content_included( $can_edit, $can_translate, $is_draft_preview ) {
        return (bool) ( $can_edit || $can_translate || $is_draft_preview );
    }

    /**
     * Manager-only raw provider identities and draft-internal metadata that
     * must never reach a grantee preview. Learner-visible Library/version
     * identities (library_item_id, file_version_id, subtitle_version_id)
     * are intentionally retained: the reader and download gates need them,
     * and ordinary published learner reads carry them too.
     */
    private static function grantee_denied_fields() {
        return [
            'youtube_id', 'gdrive_file_id', 'subtitle_gdrive_id', 'recording_url',
            'zoom_meeting_id', 'zoom_join_url', 'zoom_passcode',
            'manual_zoom_url', 'manual_zoom_passcode',
            'calendar_event_id', 'library_sync_mode', 'library_sync_error',
            'manager_user_id', 'is_encrypted',
        ];
    }

    /**
     * Strip raw provider identities and draft-internal metadata from a
     * grantee preview while keeping learner-safe derived delivery URLs.
     * Managers keep the ordinary manager default and bypass this redaction.
     * Syllabus rows, materials, contributors, and media structures may be
     * objects or associative arrays; both shapes are redacted in place.
     */
    public function redact_grantee_preview( $course ) {
        if ( ! is_object( $course ) && ! is_array( $course ) ) return $course;
        $denied = self::grantee_denied_fields();
        $redact_node = static function( &$node ) use ( &$redact_node, $denied ) {
            if ( is_object( $node ) ) {
                foreach ( $denied as $field ) unset( $node->{$field} );
            } elseif ( is_array( $node ) ) {
                $is_list = array_is_list( $node );
                if ( ! $is_list ) {
                    foreach ( $denied as $field ) unset( $node[$field] );
                }
            } else {
                return;
            }
            foreach ( [ 'course_materials', 'syllabus', 'attachments', 'occurrences', 'contributors', 'organisers', 'effective_contributors' ] as $child ) {
                if ( is_object( $node ) && isset( $node->{$child} ) && is_array( $node->{$child} ) ) {
                    foreach ( $node->{$child} as &$entry ) $redact_node( $entry );
                    unset( $entry );
                } elseif ( is_array( $node ) && isset( $node[$child] ) && is_array( $node[$child] ) ) {
                    foreach ( $node[$child] as &$entry ) $redact_node( $entry );
                    unset( $entry );
                }
            }
            if ( is_object( $node ) && isset( $node->media_tracks ) && is_array( $node->media_tracks ) ) {
                foreach ( $node->media_tracks as &$track ) $redact_node( $track );
                unset( $track );
            } elseif ( is_array( $node ) && isset( $node['media_tracks'] ) && is_array( $node['media_tracks'] ) ) {
                foreach ( $node['media_tracks'] as &$track ) $redact_node( $track );
                unset( $track );
            }
        };
        $redact_node( $course );
        return $course;
    }

    /**
     * Append the explicit preview selector to gated draft delivery URLs so
     * follow-up reads recheck the live grant instead of falling back to
     * published content. Handles object and associative-array rows.
     */
    public function decorate_preview_urls( $course ) {
        $decorate_value = function( $url ) {
            return $this->preview_url( $url );
        };
        $decorate_node = static function( &$node ) use ( &$decorate_node, $decorate_value ) {
            if ( is_object( $node ) ) {
                foreach ( [ 'url', 'download_url', 'media_url', 'subtitle_url' ] as $field ) {
                    if ( isset( $node->{$field} ) && is_string( $node->{$field} ) && '' !== $node->{$field} ) {
                        $node->{$field} = $decorate_value( $node->{$field} );
                    }
                }
            } elseif ( is_array( $node ) ) {
                if ( ! array_is_list( $node ) ) {
                    foreach ( [ 'url', 'download_url', 'media_url', 'subtitle_url' ] as $field ) {
                        if ( isset( $node[$field] ) && is_string( $node[$field] ) && '' !== $node[$field] ) {
                            $node[$field] = $decorate_value( $node[$field] );
                        }
                    }
                }
            } else {
                return;
            }
            foreach ( [ 'course_materials', 'syllabus', 'attachments', 'occurrences' ] as $child ) {
                if ( is_object( $node ) && isset( $node->{$child} ) && is_array( $node->{$child} ) ) {
                    foreach ( $node->{$child} as &$entry ) $decorate_node( $entry );
                    unset( $entry );
                } elseif ( is_array( $node ) && isset( $node[$child] ) && is_array( $node[$child] ) ) {
                    foreach ( $node[$child] as &$entry ) $decorate_node( $entry );
                    unset( $entry );
                }
            }
        };
        $decorate_node( $course );
        return $course;
    }

    /**
     * Combined grantee read projection: decorate gated delivery URLs, then
     * strip provider identities and credentials while keeping learner URLs.
     */
    public function apply_grantee_read_projection( $course ) {
        $course = $this->decorate_preview_urls( $course );
        $course = $this->redact_grantee_preview( $course );
        return $course;
    }
}
