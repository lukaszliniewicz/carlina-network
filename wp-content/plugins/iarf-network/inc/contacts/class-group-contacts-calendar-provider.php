<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Due follow-ups in the lead's own calendar.
 *
 * A record's next step and due date become one all-day item in the calendar of
 * the person who leads it, and only there. Each group is read through the same
 * policy as the contacts routes, so a lead who has lost sight of a record, or a
 * group that hides it from agents, gets nothing. External copies of the
 * calendar (subscriptions, downloads, Google links) carry a neutral title and
 * never the contact's name, the next step or the record's address.
 */
final class IARF_Group_Contacts_Calendar_Provider {
    const PROVIDER_KEY = 'group-contacts';

    public static function register_hooks(): void {
        if ( ! class_exists( 'IARF_Personal_Calendar_Task_Provider_Registry' ) ) return;
        add_action(
            IARF_Personal_Calendar_Task_Provider_Registry::REGISTER_ACTION,
            [ __CLASS__, 'register_deadline_provider' ],
            10,
            1
        );
    }

    public static function register_deadline_provider( $registry_class ): void {
        if (
            ! is_string( $registry_class )
            || ! is_callable( [ $registry_class, 'register_provider' ] )
            || ! IARF_Group_Contacts_Settings::site_available()
        ) {
            return;
        }

        $registry_class::register_provider(
            self::PROVIDER_KEY,
            [
                'label'         => __( 'Group contacts', 'iarf-network' ),
                'list_callback' => [ __CLASS__, 'list_for_range' ],
            ]
        );
    }

    /**
     * The follow-ups this person leads and may see, due inside the UTC range.
     *
     * @return array<int,array<string,mixed>> Rows for the personal calendar registry.
     */
    public static function list_for_range( $user_id, $from_mysql, $to_mysql ): array {
        global $wpdb;

        $user_id = (int) $user_id;
        if ( $user_id <= 0 || ! IARF_Group_Contacts_Settings::site_available() ) return [];
        // Nothing is read from tables that are not at this version.
        if ( ! IARF_Group_Contacts_Schema::is_current() ) return [];

        $from = substr( (string) $from_mysql, 0, 10 );
        $to = substr( (string) $to_mysql, 0, 10 );
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );

        $group_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT group_id FROM %i WHERE lead_user_id = %d AND deleted_at IS NULL AND next_step_due IS NOT NULL AND next_step_due >= %s AND next_step_due <= %s ORDER BY group_id ASC",
            $contacts,
            $user_id,
            $from,
            $to
        ) ) );

        $rows = [];
        foreach ( $group_ids as $group_id ) {
            if ( ! IARF_Group_Contacts_Settings::available( $group_id ) ) continue;
            $settings = IARF_Group_Contacts_Settings::get( $group_id );
            if ( 'off' === $settings['calendar'] ) continue;

            // No third argument: the origin of this request is detected, so an
            // agent reading a calendar is held to the group's agent setting.
            $policy = IARF_Group_Contacts_Policy::for_user( $group_id, $user_id );
            if ( ! $policy->can_view() ) continue;

            $records = (array) $wpdb->get_results( $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The policy's own visibility fragment, appended to fixed SQL with bound values.
                "SELECT c.id, c.display_name, c.next_step, c.next_step_due FROM %i c WHERE c.group_id = %d AND c.lead_user_id = %d AND c.deleted_at IS NULL AND c.next_step_due IS NOT NULL AND c.next_step_due >= %s AND c.next_step_due <= %s AND " . $policy->visible_where( 'c' ) . " ORDER BY c.next_step_due ASC, c.id ASC",
                $contacts,
                $group_id,
                $user_id,
                $from,
                $to
            ), ARRAY_A );
            if ( ! $records ) continue;

            $contact_ids = array_map( static function ( $record ) {
                return (int) $record['id'];
            }, $records );
            $kept = self::kept_contact_ids( $policy->labels(), $contact_ids );
            $action_url = self::contact_url( $group_id );

            foreach ( $records as $record ) {
                $id = (int) $record['id'];
                /* translators: %s: name of a person or organisation in a group's contacts. */
                $title = sprintf( __( 'Follow up with %s', 'iarf-network' ), (string) $record['display_name'] );
                $rows[] = [
                    'external_id'     => 'contact-' . $id,
                    'user_id'         => $user_id,
                    'title'           => $title,
                    'description'     => (string) $record['next_step'],
                    'due_at'          => (string) $record['next_step_due'],
                    'all_day'         => true,
                    'status'          => 'open',
                    'action_url'      => '' !== $action_url ? $action_url . '/' . $id : '',
                    'external_title'  => __( 'Contact follow-up due', 'iarf-network' ),
                    'external_hidden' => isset( $kept[ $id ] ),
                ];
            }
        }

        return $rows;
    }

    /**
     * Records among these carrying a label the group keeps from external
     * services: one flagged so, or a level at or above the lowest flagged level.
     *
     * @param array<int,array<string,mixed>> $labels      The group's labels, keyed by id.
     * @param int[]                          $contact_ids Records of the same group.
     * @return array<int,bool> Contact id set.
     */
    private static function kept_contact_ids( array $labels, array $contact_ids ): array {
        global $wpdb;
        $label_ids = IARF_Group_Contacts_Policy::kept_label_ids( $labels );
        if ( ! $label_ids || ! $contact_ids ) return [];

        $map = IARF_Group_Contacts_Schema::table( 'label_map' );
        $in_contacts = implode( ',', array_map( 'intval', $contact_ids ) );
        $in_labels = implode( ',', array_map( 'intval', $label_ids ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name and lists of intval() ids; no request value reaches this SQL.
        $ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT contact_id FROM {$map} WHERE contact_id IN ( {$in_contacts} ) AND label_id IN ( {$in_labels} )" ) );
        return array_fill_keys( $ids, true );
    }

    /** The record's page in the app, or an empty string when the group has no slug. */
    private static function contact_url( int $group_id ): string {
        if ( ! function_exists( 'groups_get_group' ) ) return '';
        $group = groups_get_group( [ 'group_id' => $group_id ] );
        if ( empty( $group->slug ) ) return '';
        return home_url( '/network/groups/' . rawurlencode( (string) $group->slug ) . '/' . IARF_Group_Contacts_Settings::TAB_SLUG );
    }
}
