<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Projects the member's email policy into a single, provider-neutral
 * resource and applies the small set of authenticated changes that resource
 * permits.  Existing notification preferences remain the source of truth
 * for preference-backed streams; suppression records are an additional
 * effective-delivery ceiling.
 */
final class IARF_Email_Member_Subscription_Service {
    const VERSION = 1;

    private $suppressions;

    public function __construct( $suppressions = null ) {
        $this->suppressions = $suppressions ?: new IARF_Email_Suppression_Repository();
    }

    public function get( $user_id, $preferences = null ) {
        $user_id = max( 0, (int) $user_id );
        $preferences = null === $preferences
            ? iarf_notification_get_preferences( $user_id, false )
            : iarf_notification_normalize_preferences( $preferences );
        $email = $this->user_email( $user_id );
        $email_hash = IARF_Email_Suppression_Repository::hash_email( $email );
        $rows = '' !== $email_hash ? $this->suppressions->active_for_member( $user_id, $email_hash ) : [];
        $available = '' !== $email_hash && null !== $rows && $this->suppressions->is_available();
        $manage_url = $this->manage_url();
        $calendar_url = function_exists( 'home_url' ) ? home_url( '/network/calendar' ) : '';
        $calendar_projection = $this->calendar_projection( $email );

        $definitions = [
            'account' => [
                'label' => 'Account email',
                'description' => 'Messages about your account and important service changes.',
                'optional' => false,
                'configurable' => false,
                'enabled' => true,
                'source' => 'mandatory',
                'reason' => 'required',
                'preference_key' => null,
                'manage_url' => $manage_url,
            ],
            'security' => [
                'label' => 'Security email',
                'description' => 'Sign-in, password, and other security notices cannot be disabled.',
                'optional' => false,
                'configurable' => false,
                'enabled' => true,
                'source' => 'mandatory',
                'reason' => 'required',
                'preference_key' => null,
                'manage_url' => $manage_url,
            ],
            'conversation' => [
                'label' => 'Conversations',
                'description' => 'Direct-message and chat email alerts.',
                'optional' => true,
                'configurable' => true,
                'enabled' => 'none' !== ( $preferences['messages']['email_frequency'] ?? 'none' ),
                'source' => 'preference',
                'reason' => 'messages.email_frequency',
                'preference_key' => 'messages.email_frequency',
                'manage_url' => $manage_url,
            ],
            'activity' => [
                'label' => 'Activity',
                'description' => 'Group, course, mention, and other network activity email.',
                'optional' => true,
                'configurable' => true,
                'enabled' => 'none' !== ( $preferences['email_frequency'] ?? 'none' ),
                'source' => 'preference',
                'reason' => 'email_frequency',
                'preference_key' => 'email_frequency',
                'manage_url' => $manage_url,
            ],
            'library_share' => [
                'label' => 'Library sharing',
                'description' => 'Immediate email when someone gives you access to a Library item or collection.',
                'optional' => true,
                'configurable' => true,
                'enabled' => 'none' !== ( $preferences['email_frequency'] ?? 'none' ) && ! empty( $preferences['library_sharing']['email_enabled'] ),
                'source' => 'preference',
                'reason' => 'library_sharing.email_enabled_and_global_email_switch',
                'preference_key' => 'library_sharing.email_enabled',
                'manage_url' => $manage_url,
            ],
            'coursework' => [
                'label' => 'Coursework',
                'description' => 'Email about coursework that is due, that has been graded or returned, and that waits for you to grade.',
                'optional' => true,
                'configurable' => true,
                'enabled' => 'none' !== ( $preferences['email_frequency'] ?? 'none' ) && ! empty( $preferences['coursework']['email_enabled'] ),
                'source' => 'preference',
                'reason' => 'coursework.email_enabled_and_global_email_switch',
                'preference_key' => 'coursework.email_enabled',
                'manage_url' => $manage_url,
            ],
            'reminder' => [
                'label' => 'Calendar and course reminders',
                'description' => 'Reminder email settings are managed in the existing Calendar and course notification settings.',
                'optional' => true,
                'configurable' => false,
                'enabled' => true,
                'source' => 'managed_elsewhere',
                'reason' => 'managed_elsewhere',
                'preference_key' => null,
                'manage_url' => $calendar_url,
            ],
            'scheduling_poll' => [
                'label' => 'Scheduling poll summaries',
                'description' => 'One email summary per scheduling poll you organise, at most once per hour.',
                'optional' => true,
                'configurable' => true,
                'enabled' => ! empty( $preferences['scheduling_poll_organizer']['email_enabled'] ),
                'source' => 'preference',
                'reason' => 'scheduling_poll_organizer.email_enabled',
                'preference_key' => 'scheduling_poll_organizer.email_enabled',
                'manage_url' => $manage_url,
            ],
            'digest' => [
                'label' => 'Network digest',
                'description' => 'A whole-email pause for the composite Digest. Network, message, group, meeting, course, and session sections retain their own cadence settings.',
                'optional' => true,
                'configurable' => true,
                // This flag represents the whole-envelope pause state. The
                // section cadences are projected separately below.
                'enabled' => true,
                'source' => 'preference',
                'reason' => 'digest_envelope',
                'preference_key' => null,
                'manage_url' => $manage_url,
            ],
            'calendar_subscription' => [
                'label' => 'Calendar announcements',
                'description' => 'Calendar criteria are managed in Calendar. This control pauses or resumes delivery without changing those criteria.',
                'optional' => true,
                'configurable' => $available,
                'enabled' => true,
                'source' => 'calendar',
                'reason' => 'calendar_criteria',
                'preference_key' => null,
                'manage_url' => $calendar_url,
            ],
            'newsletter' => [
                'label' => 'Receive the ' . iarf_network_short_name() . ' newsletter',
                'description' => iarf_network_short_name() . ' news and updates, usually once a month. You can unsubscribe here or through the link in any issue.',
                'optional' => true,
                'configurable' => false,
                'enabled' => false,
                'source' => 'unavailable',
                'reason' => 'provider_unavailable',
                'preference_key' => null,
                'manage_url' => $manage_url,
            ],
            'operational_roster' => [
                'label' => 'Operational roster notices',
                'description' => 'Operational notices needed for roster and service coordination cannot be disabled here.',
                'optional' => false,
                'configurable' => false,
                'enabled' => true,
                'source' => 'mandatory',
                'reason' => 'required',
                'preference_key' => null,
                'manage_url' => $manage_url,
            ],
        ];

        // The Library's sharing stream is listed only where the Library is installed.
        if ( ! class_exists( 'Free_Library', false ) ) {
            unset( $definitions['library_share'] );
        }
        // The newsletter switch is the Newsletter plugin's. A site without that plugin has no such switch to show.
        if ( ! class_exists( 'IARF_Registration_Newsletter_Service' ) || ! IARF_Registration_Newsletter_Service::is_installed() ) {
            unset( $definitions['newsletter'] );
        }
        $streams = [];
        foreach ( $definitions as $stream => $definition ) {
            $entry = $definition;
            $entry['mandatory'] = empty( $entry['optional'] );
            $entry['enabled'] = (bool) $entry['enabled'];
            $entry['effective_enabled'] = ! $available && ! empty( $entry['optional'] )
                ? false
                : $entry['enabled'];
            if ( ! $available ) {
                if ( ! empty( $entry['optional'] ) && $entry['enabled'] ) {
                    $entry['source'] = 'unavailable';
                    $entry['reason'] = 'suppression_repository_unavailable';
                }
            } elseif ( class_exists( 'IARF_Email_Stream_Registry' ) && IARF_Email_Stream_Registry::has( $stream ) ) {
                $suppression = $this->suppression_for_stream( $rows, $stream, ! empty( $entry['optional'] ) );
                if ( $suppression ) {
                    // An optional switch shows the real state: off while a refusal is in force.
                    if ( ! empty( $entry['optional'] ) ) $entry['enabled'] = false;
                    $entry['effective_enabled'] = false;
                    $entry['source'] = $this->safe_value( $suppression['source'] ?? '', 'suppression' );
                    $entry['reason'] = $this->safe_value( $suppression['reason'] ?? '', 'suppressed' );
                    $member_can_clear_stream = $this->is_member_reenableable_stream_suppression( $suppression, $stream, $user_id, $email_hash );
                    $member_can_clear_global = $this->is_member_reenableable_global_suppression( $suppression, $user_id );
                    if ( ! $member_can_clear_stream && ! $member_can_clear_global ) {
                        $entry['configurable'] = false;
                        $entry['protected'] = true;
                    }
                }
            }
            $streams[ $stream ] = $entry;
        }

        $streams['digest']['composite'] = $this->digest_composite_projection( $preferences, $rows, $available, $user_id );
        // `enabled` is the member-visible whole-envelope pause state. Section
        // cadence is intentionally carried only by the composite projection.
        $streams['digest']['enabled'] = $available
            ? ! (bool) $this->digest_suppression_for_projection( $rows )
            : true;
        if ( $streams['digest']['composite']['whole_envelope']['paused'] ) {
            $streams['digest']['source'] = $streams['digest']['composite']['whole_envelope']['source'];
            $streams['digest']['reason'] = $streams['digest']['composite']['whole_envelope']['reason'];
        }

        $streams['calendar_subscription'] = $this->decorate_calendar_projection(
            $streams['calendar_subscription'],
            $calendar_projection,
            $rows,
            $available,
            $user_id,
            $email_hash
        );

        if ( array_key_exists( 'newsletter', $streams ) ) {
            $streams['newsletter'] = array_merge(
                $streams['newsletter'],
                [ 'mandatory' => false, 'optional' => true ],
                IARF_Registration_Newsletter_Service::get_member_subscription( $user_id )
            );
        }

        $global = $this->global_optional_projection( $rows, $available, $streams, $manage_url, $user_id );
        return [
            'schema_version' => self::VERSION,
            'suppression_available' => $available,
            'global_optional' => $global,
            'streams' => $streams,
        ];
    }

    /**
     * Apply a strict email_subscriptions patch and return the normalized
     * preference array.  Unknown categories and non-boolean values are
     * ignored; mandatory categories are never changed.
     */
    public function apply( $user_id, $preferences, $payload ) {
        $user_id = max( 0, (int) $user_id );
        $preferences = iarf_notification_normalize_preferences( $preferences );
        $payload = is_array( $payload ) ? $payload : [];
        $streams = isset( $payload['streams'] ) && is_array( $payload['streams'] ) ? $payload['streams'] : [];
        if ( array_key_exists( 'newsletter', $streams ) ) {
            if ( ! is_bool( $streams['newsletter'] ) ) {
                return new WP_Error( 'invalid_newsletter_preference', 'Newsletter preference must be a boolean.', [ 'status' => 400 ] );
            }
            if ( 1 !== count( $streams ) || array_key_exists( 'global_optional', $payload ) ) {
                return new WP_Error( 'invalid_newsletter_patch', 'Newsletter preferences must be changed separately.', [ 'status' => 400 ] );
            }
            if (
                ! class_exists( 'IARF_Registration_Newsletter_Service' )
                || ! is_callable( [ 'IARF_Registration_Newsletter_Service', 'update_member_subscription' ] )
            ) {
                return new WP_Error( 'newsletter_provider_unavailable', 'Newsletter preferences are temporarily unavailable.', [ 'status' => 503, 'retryable' => true ] );
            }
            $newsletter_result = IARF_Registration_Newsletter_Service::update_member_subscription( $user_id, $streams['newsletter'] );
            return is_wp_error( $newsletter_result ) ? $newsletter_result : iarf_notification_normalize_preferences( $preferences );
        }

        $email = $this->user_email( $user_id );
        $hash = IARF_Email_Suppression_Repository::hash_email( $email );
        if ( '' === $hash ) return new WP_Error( 'email_subscription_identity_unavailable', 'Your email subscription settings are temporarily unavailable.', [ 'status' => 503 ] );
        if ( ! $this->suppressions->is_available() ) return new WP_Error( 'email_suppression_unavailable', 'Email subscription settings are temporarily unavailable. Please try again.', [ 'status' => 503, 'retryable' => true ] );

        $global = $payload['global_optional'] ?? null;
        if ( null !== $global ) {
            $global = $this->nullable_bool( $global );
            if ( null !== $global ) {
                if ( $global ) {
                    $result = $this->suppressions->revoke_user_optional_opt_out( $user_id, $hash );
                    if ( false === $result ) return $this->unavailable_error();
                } else {
                    $existing = $this->has_member_optional_opt_out( $user_id, $hash );
                    if ( null === $existing ) return $this->unavailable_error();
                    // The member lifts a manual pause, so an administrator's block must not be stored with source manual.
                    if ( ! $existing && false === $this->suppressions->add( $email, 'global_optional', 'manual', 'manual', '', $user_id ) ) return $this->unavailable_error();
                }
            }
        }

        foreach ( [ 'conversation', 'activity', 'library_share', 'coursework', 'scheduling_poll', 'digest', 'calendar_subscription' ] as $stream ) {
            if ( ! array_key_exists( $stream, $streams ) ) continue;
            $enabled = $this->nullable_bool( $streams[ $stream ] );
            if ( null === $enabled ) continue;
            if ( $enabled ) {
                $revoked = $this->suppressions->revoke_user_stream_unsubscribe( $user_id, $hash, $stream );
                if ( false === $revoked ) return $this->unavailable_error();
            } elseif ( in_array( $stream, [ 'digest', 'calendar_subscription' ], true ) ) {
                $existing = $this->has_member_stream_unsubscribe( $user_id, $hash, $stream );
                if ( null === $existing ) return $this->unavailable_error();
                if ( ! $existing && false === $this->suppressions->add( $email, 'stream:' . $stream, 'unsubscribe', 'unsubscribe', '', $user_id ) ) {
                    return $this->unavailable_error();
                }
            }
            switch ( $stream ) {
                case 'conversation':
                    $preferences['messages']['email_frequency'] = $enabled ? 'immediate' : 'none';
                    break;
                case 'activity':
                    $preferences['email_frequency'] = $enabled ? 'immediate' : 'none';
                    break;
                case 'scheduling_poll':
                    $preferences['scheduling_poll_organizer']['email_enabled'] = $enabled;
                    break;
                case 'library_share':
                    $preferences['library_sharing']['email_enabled'] = $enabled;
                    break;
                case 'coursework':
                    $preferences['coursework']['email_enabled'] = $enabled;
                    break;
            }
        }

        return iarf_notification_normalize_preferences( $preferences );
    }

    /**
     * Lift the member's own one-click unsubscribe from one stream. Saving the
     * Calendar criteria does this, so that a member who pressed a link and
     * then chose again is sent the mail. True also when there is nothing to
     * lift; false when the lift cannot be stored.
     */
    public function lift_stream_unsubscribe( $user_id, $stream ) {
        $user_id = max( 0, (int) $user_id );
        $hash = IARF_Email_Suppression_Repository::hash_email( $this->user_email( $user_id ) );
        if ( $user_id <= 0 || '' === $hash ) return true;
        return false !== $this->suppressions->revoke_user_stream_unsubscribe( $user_id, $hash, $stream );
    }

    /**
     * Switching the scheduling-poll summary or coursework email on lifts the
     * unsubscribe that stopped it. Returns a WP_Error when that lift cannot be
     * stored.
     */
    public function lift_for_preferences( $user_id, $params ) {
        $categories = [
            'scheduling_poll' => is_array( $params['scheduling_poll_organizer'] ?? null ) ? $params['scheduling_poll_organizer'] : [],
            'coursework' => is_array( $params['coursework'] ?? null ) ? $params['coursework'] : [],
        ];
        foreach ( $categories as $stream => $category ) {
            if ( ! array_key_exists( 'email_enabled', $category ) || true !== $this->nullable_bool( $category['email_enabled'] ) ) continue;
            if ( ! $this->lift_stream_unsubscribe( $user_id, $stream ) ) return $this->unavailable_error();
        }
        return true;
    }

    private function global_optional_projection( $rows, $available, $streams, $manage_url, $user_id ) {
        $row = null;
        if ( is_array( $rows ) ) {
            foreach ( $rows as $candidate ) {
                if ( ! in_array( IARF_Email_Suppression_Repository::valid_scope( $candidate['scope'] ?? '' ), [ 'global_all', 'global_optional' ], true ) ) continue;
                if ( null === $row || $this->suppression_priority( $candidate ) > $this->suppression_priority( $row ) ) $row = $candidate;
            }
        }
        $protected = $row && ! $this->is_member_reenableable_global_suppression( $row, $user_id );
        $enabled = ! $row;
        // Optional delivery fails closed while suppression storage is
        // unavailable, even though the member has not opted out.
        $effective = $available ? $enabled : false;
        $source = $enabled ? 'preference' : $this->safe_value( $row['source'] ?? '', 'suppression' );
        $reason = $enabled ? 'enabled' : $this->safe_value( $row['reason'] ?? '', 'suppressed' );
        if ( ! $available ) {
            $source = 'unavailable';
            $reason = 'suppression_repository_unavailable';
        }
        return [
            'label' => 'Optional Network email',
            'description' => 'Pause optional Network email' . ( array_key_exists( 'newsletter', $streams ) ? ' without changing your ' . iarf_network_short_name() . ' newsletter subscription' : '' ) . '. Account, security, and operational messages remain available where required.',
            'optional' => true,
            'mandatory' => false,
            'configurable' => $available && ! $protected,
            'enabled' => $enabled,
            'effective_enabled' => $effective,
            'source' => $source,
            'reason' => $reason,
            'preference_key' => null,
            'manage_url' => $manage_url,
            'protected' => (bool) $protected,
        ];
    }

    private function suppression_for_stream( $rows, $stream, $optional ) {
        if ( ! is_array( $rows ) ) return null;
        $matches = [];
        foreach ( $rows as $row ) {
            $scope = IARF_Email_Suppression_Repository::valid_scope( $row['scope'] ?? '' );
            if (
                'global_all' === $scope
                || ( $optional && ( 'global_optional' === $scope || 'stream:' . $stream === $scope ) )
            ) $matches[] = $row;
        }
        usort( $matches, function( $left, $right ) {
            return $this->suppression_priority( $right ) <=> $this->suppression_priority( $left );
        } );
        return $matches[0] ?? null;
    }

    private function suppression_priority( $row ) {
        $scope = IARF_Email_Suppression_Repository::valid_scope( $row['scope'] ?? '' );
        $reason = IARF_Email_Suppression_Repository::valid_reason( $row['reason'] ?? '' );
        // Surface the strongest restriction, not merely the broadest one.
        // Otherwise a reversible global opt-out could conceal a protected
        // stream complaint and make the category appear re-enableable.
        $reason_weight = [ 'hard_bounce' => 500, 'complaint' => 400, 'provider' => 300, 'unsubscribe' => 200, 'manual' => 100 ][ $reason ] ?? 0;
        $scope_weight = 'global_all' === $scope ? 30 : ( 'global_optional' === $scope ? 20 : 10 );
        return $reason_weight + $scope_weight;
    }

    /**
     * A one-click unsubscribe the member may lift: made on their account, or
     * on their present address before any account was recorded for it.
     */
    private function is_member_reenableable_stream_suppression( $row, $stream, $user_id, $email_hash ) {
        $owner = (int) ( $row['user_id'] ?? 0 );
        $owned = ( $owner > 0 && $owner === (int) $user_id )
            || ( 0 === $owner && '' !== $email_hash && (string) ( $row['email_hash'] ?? '' ) === $email_hash );
        return (
            $owned
            && IARF_Email_Suppression_Repository::valid_scope( $row['scope'] ?? '' ) === 'stream:' . $stream
            && IARF_Email_Suppression_Repository::valid_reason( $row['reason'] ?? '' ) === 'unsubscribe'
            && IARF_Email_Suppression_Repository::valid_source( $row['source'] ?? '' ) === 'unsubscribe'
        );
    }

    private function is_member_reenableable_global_suppression( $row, $user_id ) {
        return (
            (int) ( $row['user_id'] ?? 0 ) > 0
            && (int) ( $row['user_id'] ?? 0 ) === (int) $user_id
            && 'global_optional' === IARF_Email_Suppression_Repository::valid_scope( $row['scope'] ?? '' )
            && in_array( IARF_Email_Suppression_Repository::valid_reason( $row['reason'] ?? '' ), [ 'manual', 'unsubscribe' ], true )
            && in_array( IARF_Email_Suppression_Repository::valid_source( $row['source'] ?? '' ), [ 'manual', 'unsubscribe' ], true )
        );
    }

    private function user_email( $user_id ) {
        $user = function_exists( 'get_userdata' ) ? get_userdata( (int) $user_id ) : null;
        return is_object( $user ) ? IARF_Email_Suppression_Repository::normalize_email( $user->user_email ?? '' ) : '';
    }

    private function manage_url() {
        if ( class_exists( 'IARF_Email_Brand' ) && method_exists( 'IARF_Email_Brand', 'preference_center_url' ) ) {
            $configured = trim( (string) IARF_Email_Brand::preference_center_url() );
            if ( '' !== $configured && filter_var( $configured, FILTER_VALIDATE_URL ) ) {
                $parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $configured ) : parse_url( $configured );
                if (
                    is_array( $parts )
                    && in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true )
                    && '' !== (string) ( $parts['host'] ?? '' )
                    && empty( $parts['user'] )
                    && empty( $parts['pass'] )
                ) return $configured;
            }
        }
        return function_exists( 'home_url' ) ? rtrim( home_url(), '/' ) . '/network/members/me/settings/notifications' : '';
    }

    private function has_member_optional_opt_out( $user_id, $email_hash ) {
        $rows = $this->suppressions->active_for_member( $user_id, $email_hash );
        if ( null === $rows ) return null;
        foreach ( $rows as $row ) {
            if (
                (int) ( $row['user_id'] ?? 0 ) === (int) $user_id
                && 'global_optional' === IARF_Email_Suppression_Repository::valid_scope( $row['scope'] ?? '' )
                && 'manual' === IARF_Email_Suppression_Repository::valid_reason( $row['reason'] ?? '' )
                && 'manual' === IARF_Email_Suppression_Repository::valid_source( $row['source'] ?? '' )
            ) return true;
        }
        return false;
    }

    private function has_member_stream_unsubscribe( $user_id, $email_hash, $stream ) {
        $rows = $this->suppressions->active_for_member( $user_id, $email_hash );
        if ( null === $rows ) return null;
        $scope = 'stream:' . sanitize_key( (string) $stream );
        foreach ( $rows as $row ) {
            if (
                (int) ( $row['user_id'] ?? 0 ) === (int) $user_id
                && IARF_Email_Suppression_Repository::valid_scope( $row['scope'] ?? '' ) === $scope
                && 'unsubscribe' === IARF_Email_Suppression_Repository::valid_reason( $row['reason'] ?? '' )
                && 'unsubscribe' === IARF_Email_Suppression_Repository::valid_source( $row['source'] ?? '' )
            ) return true;
        }
        return false;
    }

    private function calendar_projection( $email ) {
        if (
            class_exists( 'IARF_Cal_Database' )
            && method_exists( 'IARF_Cal_Database', 'get_subscription_projection_by_email' )
            && isset( $GLOBALS['wpdb'] )
            && is_object( $GLOBALS['wpdb'] )
        ) {
            $projection = IARF_Cal_Database::get_subscription_projection_by_email( $email );
            return is_array( $projection ) ? $projection : [];
        }
        return [
            'present' => false,
            'status' => null,
            'criteria_active' => false,
            'category_ids' => [],
            'organiser_names' => [],
            'timezone' => 'UTC',
            'category_count' => 0,
            'organiser_count' => 0,
            'selection_summary' => [
                'category_count' => 0,
                'organiser_count' => 0,
                'selected_count' => 0,
                'categories_selected' => false,
                'organisers_selected' => false,
            ],
        ];
    }

    private function decorate_calendar_projection( $entry, $projection, $rows, $available, $user_id, $email_hash ) {
        $projection = is_array( $projection ) ? $projection : [];
        $criteria_active = ! empty( $projection['criteria_active'] );
        $suppression = $available ? $this->suppression_for_stream( $rows, 'calendar_subscription', true ) : null;
        // As in the generic streams: a refusal the member can lift, at stream or
        // optional-global level, is not a protected block.
        $protected = $suppression
            && ! $this->is_member_reenableable_stream_suppression( $suppression, 'calendar_subscription', $user_id, $email_hash )
            && ! $this->is_member_reenableable_global_suppression( $suppression, $user_id );

        $entry['status'] = $projection['status'] ?? null;
        $entry['criteria_active'] = $criteria_active;
        $entry['category_ids'] = array_values( array_slice( is_array( $projection['category_ids'] ?? null ) ? $projection['category_ids'] : [], 0, 100 ) );
        $entry['organiser_names'] = array_values( array_slice( is_array( $projection['organiser_names'] ?? null ) ? $projection['organiser_names'] : [], 0, 100 ) );
        $entry['timezone'] = (string) ( $projection['timezone'] ?? 'UTC' );
        $entry['category_count'] = (int) ( $projection['category_count'] ?? count( $entry['category_ids'] ) );
        $entry['organiser_count'] = (int) ( $projection['organiser_count'] ?? count( $entry['organiser_names'] ) );
        $entry['selection_summary'] = is_array( $projection['selection_summary'] ?? null ) ? $projection['selection_summary'] : [
            'category_count' => $entry['category_count'],
            'organiser_count' => $entry['organiser_count'],
            'selected_count' => $entry['category_count'] + $entry['organiser_count'],
            'categories_selected' => $entry['category_count'] > 0,
            'organisers_selected' => $entry['organiser_count'] > 0,
        ];
        $entry['calendar'] = [
            'status' => $entry['status'],
            'criteria_active' => $entry['criteria_active'],
            'category_ids' => $entry['category_ids'],
            'organiser_names' => $entry['organiser_names'],
            'timezone' => $entry['timezone'],
            'category_count' => $entry['category_count'],
            'organiser_count' => $entry['organiser_count'],
            'selection_summary' => $entry['selection_summary'],
        ];
        $entry['protected'] = (bool) $protected;
        $entry['configurable'] = $available && ! $protected;
        $entry['enabled'] = ! $suppression;
        $entry['effective_enabled'] = $available && $criteria_active && ! $suppression;
        $entry['delivery_effective'] = $entry['effective_enabled'];

        if ( ! $available ) {
            $entry['source'] = 'unavailable';
            $entry['reason'] = 'suppression_repository_unavailable';
            $entry['delivery_pause_reason'] = 'suppression_repository_unavailable';
        } elseif ( $suppression ) {
            $entry['source'] = $this->safe_value( $suppression['source'] ?? '', 'suppression' );
            $entry['reason'] = $this->safe_value( $suppression['reason'] ?? '', 'suppressed' );
            $entry['delivery_pause_reason'] = $this->safe_value( $suppression['reason'] ?? '', 'suppressed' );
        } elseif ( ! $criteria_active ) {
            $entry['source'] = 'calendar';
            $entry['reason'] = 'criteria_inactive';
            $entry['delivery_pause_reason'] = 'criteria_inactive';
        } else {
            $entry['source'] = 'calendar';
            $entry['reason'] = 'calendar_criteria';
            $entry['delivery_pause_reason'] = '';
        }
        return $entry;
    }

    /**
     * Explain the Digest envelope from normalized preference state only. This
     * deliberately reports policy configuration and aggregate counts, not
     * private group/course names or content eligibility from domain queries.
     */
    private function digest_composite_projection( $preferences, $rows, $available, $user_id ) {
        $network_cadence = (string) ( $preferences['network_digest_frequency'] ?? 'never' );
        $message_cadence = (string) ( $preferences['messages']['email_frequency'] ?? 'none' );
        $global_cadence = (string) ( $preferences['email_frequency'] ?? 'none' );
        $network_enabled = 'never' !== $network_cadence;
        $messages_enabled = 'none' !== $message_cadence;

        $group_cadences = [];
        foreach ( (array) ( $preferences['groups'] ?? [] ) as $override ) {
            $cadence = (string) ( $override['email_frequency'] ?? 'inherit' );
            if ( 'inherit' === $cadence ) continue;
            $group_cadences[ $cadence ] = (int) ( $group_cadences[ $cadence ] ?? 0 ) + 1;
        }
        $configured_groups = array_sum( $group_cadences );
        $groups_enabled = 'none' !== $global_cadence;

        $course_cadences = [];
        foreach ( (array) ( $preferences['courses'] ?? [] ) as $course_frequency ) {
            $cadence = sanitize_key( (string) $course_frequency );
            $course_cadences[ $cadence ] = (int) ( $course_cadences[ $cadence ] ?? 0 ) + 1;
        }
        $configured_courses = 0;
        foreach ( $course_cadences as $cadence => $count ) {
            if ( 'none' !== $cadence ) $configured_courses += (int) $count;
        }
        $courses_enabled = $network_enabled || ( 'none' !== $global_cadence && $configured_courses > 0 );
        // This is preference-policy eligibility only. It does not claim that
        // authorized domain queries will find content for the next run.
        $content_policy_enabled = $network_enabled || $messages_enabled || $groups_enabled || $courses_enabled;
        $content_policy_reason = $content_policy_enabled ? '' : 'section_cadence_or_eligibility';

        $suppression = $available ? $this->digest_suppression_for_projection( $rows ) : null;
        $pause_reason = '';
        $pause_source = 'preference';
        $effective_enabled = false;
        if ( ! $available ) {
            $pause_reason = 'suppression_repository_unavailable';
            $pause_source = 'unavailable';
        } elseif ( $suppression ) {
            $pause_reason = $this->safe_value( $suppression['reason'] ?? '', 'suppressed' );
            $pause_source = $this->safe_value( $suppression['source'] ?? '', 'suppression' );
        } else {
            $effective_enabled = true;
        }

        $scope = $suppression ? IARF_Email_Suppression_Repository::valid_scope( $suppression['scope'] ?? '' ) : '';
        $precedence = [
            'global_all/provider_safety',
            'global_optional',
            'stream:digest',
            'section_cadence/eligibility',
        ];
        if ( 'global_all' === $scope || ( $suppression && in_array( $suppression['reason'] ?? '', [ 'hard_bounce', 'complaint', 'provider' ], true ) && 'stream:digest' !== $scope ) ) {
            $pause_reason = $pause_reason ?: 'provider_safety';
        } elseif ( 'global_optional' === $scope ) {
            $pause_reason = $pause_reason ?: 'global_optional';
        } elseif ( 'stream:digest' === $scope ) {
            $pause_reason = $pause_reason ?: 'stream_digest';
        } elseif ( ! $network_enabled && ! $messages_enabled && ! $groups_enabled && ! $courses_enabled ) {
            $pause_reason = 'section_cadence_or_eligibility';
        }

        return [
            'whole_envelope' => [
                'paused' => ! $effective_enabled,
                'effective_enabled' => $effective_enabled,
                'delivery_allowed' => $effective_enabled,
                'content_policy_enabled' => $content_policy_enabled,
                'content_policy_reason' => $content_policy_reason,
                'reason' => $pause_reason,
                'source' => $pause_source,
                'precedence' => $precedence,
            ],
            'contributors' => [
                'network' => [
                    'policy_enabled' => $network_enabled,
                    'reason' => $network_enabled ? 'network_digest_frequency' : 'network_digest_disabled',
                    'preference_key' => 'network_digest_frequency',
                    'cadence' => $network_cadence,
                ],
                'messages' => [
                    'policy_enabled' => $messages_enabled,
                    'reason' => $messages_enabled ? 'messages.email_frequency' : 'messages_email_disabled',
                    'preference_key' => 'messages.email_frequency',
                    'cadence' => $message_cadence,
                ],
                'groups_meetings' => [
                    'policy_enabled' => $groups_enabled,
                    'reason' => $groups_enabled ? 'email_frequency' : 'email_disabled',
                    'preference_key' => 'email_frequency',
                    'cadence' => $global_cadence,
                    'configured_count' => $configured_groups,
                    'configured_cadences' => $group_cadences,
                ],
                'courses_sessions' => [
                    'policy_enabled' => $courses_enabled,
                    'reason' => $network_enabled ? 'network_digest_frequency' : ( $courses_enabled ? 'courses' : 'courses_disabled' ),
                    'preference_key' => $network_enabled ? 'network_digest_frequency' : 'courses',
                    'cadence' => $network_enabled ? $network_cadence : 'per_course',
                    'configured_count' => $configured_courses,
                    'configured_cadences' => $course_cadences,
                ],
            ],
        ];
    }

    /**
     * Select the Digest pause reason using the public precedence contract:
     * provider/global safety first, then the optional global switch, then the
     * member's exact Digest unsubscribe. Generic stream projection keeps its
     * historical strongest-reason ordering for the other categories.
     */
    private function digest_suppression_for_projection( $rows ) {
        if ( ! is_array( $rows ) ) return null;
        $matches = [];
        foreach ( $rows as $row ) {
            $scope = IARF_Email_Suppression_Repository::valid_scope( $row['scope'] ?? '' );
            if ( in_array( $scope, [ 'global_all', 'global_optional', 'stream:digest' ], true ) ) {
                $row['_digest_precedence'] = 'global_all' === $scope || in_array( IARF_Email_Suppression_Repository::valid_reason( $row['reason'] ?? '' ), [ 'hard_bounce', 'complaint', 'provider' ], true )
                    ? 0
                    : ( 'global_optional' === $scope ? 1 : 2 );
                $matches[] = $row;
            }
        }
        usort( $matches, function( $left, $right ) {
            $precedence = (int) ( $left['_digest_precedence'] ?? 9 ) <=> (int) ( $right['_digest_precedence'] ?? 9 );
            return 0 !== $precedence ? $precedence : $this->suppression_priority( $right ) <=> $this->suppression_priority( $left );
        } );
        return $matches[0] ?? null;
    }

    private function nullable_bool( $value ) {
        if ( is_bool( $value ) ) return $value;
        if ( is_int( $value ) || is_float( $value ) ) {
            if ( 0.0 === (float) $value ) return false;
            if ( 1.0 === (float) $value ) return true;
            return null;
        }
        if ( ! is_string( $value ) ) return null;
        $value = strtolower( trim( $value ) );
        if ( in_array( $value, [ '1', 'true', 'yes', 'on', 'enabled' ], true ) ) return true;
        if ( in_array( $value, [ '0', 'false', 'no', 'off', 'disabled' ], true ) ) return false;
        return null;
    }

    private function safe_value( $value, $fallback ) {
        $value = sanitize_key( (string) $value );
        return '' === $value ? $fallback : $value;
    }

    private function unavailable_error() {
        return new WP_Error( 'email_suppression_unavailable', 'Email subscription settings are temporarily unavailable. Please try again.', [ 'status' => 503, 'retryable' => true ] );
    }
}
