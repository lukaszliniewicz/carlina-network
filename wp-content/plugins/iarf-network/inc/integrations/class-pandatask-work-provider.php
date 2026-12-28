<?php

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Pandatask_Work_Provider {
    const PROVIDER_KEY = 'iarf_network_meetings';

    public static function register_hooks() {
        add_action( 'plugins_loaded', array( __CLASS__, 'register_with_pandatask' ), 30 );
        add_filter( 'pandatask_group_work_log_settings_url', array( __CLASS__, 'group_work_log_settings_url' ), 10, 2 );
    }

    /**
     * Point Pandatask's work-log settings link at this group's page in the
     * Network app, where a group admin turns shared work logs on (the
     * Shared work logs feature toggle on the Manage tab). Pandatask calls
     * this only for a viewer who can manage the group, with its BuddyPress
     * admin screen URL or null, and the ID of that group. When the group
     * cannot be resolved the incoming value stands unchanged.
     *
     * @param string|null $admin_url Pandatask's default settings URL.
     * @param int         $group_id  Group ID.
     * @return string|null Absolute Network group Manage URL, or the input.
     */
    public static function group_work_log_settings_url( $admin_url, $group_id ) {
        $group_id = (int) $group_id;
        if ( $group_id < 1 || ! function_exists( 'groups_get_group' ) ) return $admin_url;

        $group = groups_get_group( array( 'group_id' => $group_id ) );
        $slug = is_object( $group ) ? (string) ( $group->slug ?? '' ) : '';
        if ( '' === $slug ) return $admin_url;

        // The app lives at /network under the site home, as the
        // route-loading helpers in iarf-network.php assume; home_url()
        // adds any subdirectory the site is served from, once.
        return home_url( '/network/groups/' . rawurlencode( $slug ) . '/manage' );
    }

    public static function register_with_pandatask() {
        if ( ! function_exists( 'pandatask_register_work_suggestion_provider' ) ) return;

        pandatask_register_work_suggestion_provider(
            self::PROVIDER_KEY,
            array(
                'label'            => iarf_network_name() . ' meetings',
                'list_callback'    => array( __CLASS__, 'list_suggestions' ),
                'resolve_callback' => array( __CLASS__, 'resolve_suggestion' ),
            )
        );
    }

    public static function list_suggestions( $user_id, array $context = array() ) {
        $user_id = absint( $user_id );
        if ( $user_id <= 0 ) return array();

        $end_date = self::valid_date( $context['end_date'] ?? '' ) ?: wp_date( 'Y-m-d' );
        $start_date = self::valid_date( $context['start_date'] ?? '' );
        if ( ! $start_date ) {
            $start_date = ( new DateTimeImmutable( $end_date, wp_timezone() ) )->modify( '-29 days' )->format( 'Y-m-d' );
        }
        if ( $start_date > $end_date ) return array();

        $rows = self::query_rows( $user_id, $start_date, $end_date, 0 );
        return self::suggestions_from_rows( $user_id, $rows );
    }

    public static function resolve_suggestion( $user_id, $external_key ) {
        $user_id = absint( $user_id );
        $meeting_id = absint( $external_key );
        if ( $user_id <= 0 || $meeting_id <= 0 ) {
            return new WP_Error( 'iarf_pandatask_meeting_not_found', 'The meeting work suggestion is no longer available.', array( 'status' => 404 ) );
        }

        $rows = self::query_rows( $user_id, '', '', $meeting_id );
        $suggestions = self::suggestions_from_rows( $user_id, $rows );
        return $suggestions[0] ?? new WP_Error(
            'iarf_pandatask_meeting_not_found',
            'The meeting work suggestion is no longer available.',
            array( 'status' => 404 )
        );
    }

    private static function query_rows( $user_id, $start_date, $end_date, $meeting_id ) {
        global $wpdb;
        $meetings = $wpdb->prefix . 'iarf_group_meetings';
        $participants = $wpdb->prefix . 'iarf_group_meeting_participants';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $meetings ) ) !== $meetings ) return array();
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $participants ) ) !== $participants ) return array();

        $where = array(
            'm.start_at IS NOT NULL',
            "m.status NOT IN ('cancelled', 'draft', 'trash')",
            $wpdb->prepare(
                'TIMESTAMPADD(MINUTE, GREATEST(COALESCE(m.duration_minutes, 60), 1), m.start_at) <= %s',
                current_time( 'mysql', true )
            ),
        );
        if ( $meeting_id > 0 ) {
            $where[] = $wpdb->prepare( 'm.id = %d', $meeting_id );
        } else {
            $site_timezone = wp_timezone();
            $utc_timezone = new DateTimeZone( 'UTC' );
            $range_start = ( new DateTimeImmutable( $start_date . ' 00:00:00', $site_timezone ) )
                ->setTimezone( $utc_timezone )
                ->format( 'Y-m-d H:i:s' );
            $range_end = ( new DateTimeImmutable( $end_date . ' 00:00:00', $site_timezone ) )
                ->modify( '+1 day' )
                ->setTimezone( $utc_timezone )
                ->format( 'Y-m-d H:i:s' );
            $where[] = $wpdb->prepare( 'm.start_at >= %s', $range_start );
            $where[] = $wpdb->prepare( 'm.start_at < %s', $range_end );
        }

        return (array) $wpdb->get_results(
            "SELECT m.*,
                    (SELECT COUNT(*) FROM {$participants} p_all WHERE p_all.meeting_id = m.id) AS participant_count,
                    (SELECT p_user.status FROM {$participants} p_user WHERE p_user.meeting_id = m.id AND p_user.user_id = " . (int) $user_id . " LIMIT 1) AS participant_status
             FROM {$meetings} m
             WHERE " . implode( ' AND ', $where ) . "
             ORDER BY m.start_at DESC, m.id DESC
             LIMIT 200"
        );
    }

    private static function suggestions_from_rows( $user_id, array $rows ) {
        $group_ids = self::group_ids_for_user( $user_id );
        $suggestions = array();
        foreach ( $rows as $meeting ) {
            $group_id = (int) $meeting->group_id;
            $is_group_member = in_array( $group_id, $group_ids, true );
            $participant_status = sanitize_key( (string) ( $meeting->participant_status ?? '' ) );
            $is_participant = in_array( $participant_status, array( 'invited', 'accepted', 'active' ), true );
            $has_explicit_participants = (int) ( $meeting->participant_count ?? 0 ) > 0;
            $is_creator = (int) ( $meeting->created_by ?? 0 ) === (int) $user_id;

            if ( ! $is_creator && ! $is_participant && ( $has_explicit_participants || ! $is_group_member ) ) {
                continue;
            }

            $duration_minutes = max( 1, (int) ( $meeting->duration_minutes ?: 60 ) );
            $duration_seconds = $duration_minutes * MINUTE_IN_SECONDS;
            $start_timestamp = strtotime( (string) $meeting->start_at . ' UTC' );
            if ( false === $start_timestamp ) continue;
            $end_timestamp = $start_timestamp + $duration_seconds;
            $group = function_exists( 'groups_get_group' ) ? groups_get_group( array( 'group_id' => $group_id ) ) : null;
            $group_name = $group && ! empty( $group->name ) ? (string) $group->name : iarf_network_short_name() . ' group';
            $group_slug = $group && ! empty( $group->slug ) ? (string) $group->slug : '';

            if ( $is_creator ) {
                $reason = sprintf( 'You organised this meeting · %s', $group_name );
            } elseif ( $is_participant ) {
                $reason = sprintf( 'You were invited to this meeting · %s', $group_name );
            } else {
                $reason = sprintf( 'Meeting of %s', $group_name );
            }

            $can_allocate_to_group = $is_group_member || user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'bp_moderate' );
            $allocations = $can_allocate_to_group
                ? array( array( 'board_name' => 'group_' . $group_id, 'seconds' => $duration_seconds ) )
                : array();

            $source_url = $group_slug
                ? home_url( '/network/groups/' . rawurlencode( $group_slug ) . '/meetings/' . (int) $meeting->id )
                : '';

            $suggestions[] = array(
                'external_key'     => (string) (int) $meeting->id,
                'title'            => sanitize_text_field( (string) $meeting->title ),
                'reason'           => $reason,
                'activity_type'    => 'meeting',
                'work_date'        => wp_date( 'Y-m-d', $start_timestamp, wp_timezone() ),
                'started_at_utc'   => gmdate( 'c', $start_timestamp ),
                'ended_at_utc'     => gmdate( 'c', $end_timestamp ),
                'timezone'         => sanitize_text_field( (string) ( $meeting->timezone ?: 'UTC' ) ),
                'duration_seconds' => $duration_seconds,
                'source_url'       => $source_url,
                'visibility'       => 'private',
                'allocations'      => $allocations,
                'metadata'         => array(
                    'meeting_id'              => (int) $meeting->id,
                    'group_id'                => $group_id,
                    'group_name'              => $group_name,
                    'participant_status'      => $participant_status,
                    'scheduled_duration_minutes' => $duration_minutes,
                ),
            );
        }
        return $suggestions;
    }

    private static function group_ids_for_user( $user_id ) {
        if ( ! function_exists( 'groups_get_user_groups' ) ) return array();
        $groups = groups_get_user_groups( (int) $user_id );
        return array_values( array_unique( array_filter( array_map( 'absint', (array) ( $groups['groups'] ?? array() ) ) ) ) );
    }

    private static function valid_date( $value ) {
        $value = sanitize_text_field( (string) $value );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) return '';
        $date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
        return $date && $date->format( 'Y-m-d' ) === $value ? $value : '';
    }
}
