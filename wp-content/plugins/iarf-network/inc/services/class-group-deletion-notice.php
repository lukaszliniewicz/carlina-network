<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * On BuddyPress's group delete confirmation screen, lists what deleting the groups takes along.
 * The numbers come from IARF_Group_Deletion_Service::impact(), which counts the rows the deletion
 * removes. The screen is recognised the way BuddyPress decides to show it, and only people who
 * may delete groups see the notice.
 */
final class IARF_Group_Deletion_Notice {
    public static function register_hooks(): void {
        add_action( 'admin_notices', [ __CLASS__, 'render' ] );
    }

    public static function render(): void {
        if ( ! self::is_confirmation_screen() ) return;
        if ( ! function_exists( 'groups_get_groups' ) || ! function_exists( 'bp_get_group_name' ) ) return;

        $group_ids = self::requested_group_ids();
        if ( ! $group_ids ) return;

        // The same lookup BuddyPress uses for its list of groups on this screen.
        $groups = groups_get_groups( [
            'include'     => $group_ids,
            'show_hidden' => true,
            'per_page'    => null,
        ] );
        $lines = [];
        foreach ( (array) ( $groups['groups'] ?? [] ) as $group ) {
            $counts = IARF_Group_Deletion_Service::impact( (int) $group->id );
            $lines[] = '<li>' . esc_html( self::line( (string) bp_get_group_name( $group ), $counts ) ) . '</li>';
        }
        if ( ! $lines ) return;

        echo '<div class="notice notice-warning"><ul>' . implode( '', $lines ) . '</ul><p>'
            . esc_html( __( 'The posts and these records are deleted for good, and files in the group\'s Google Drive folder stay in Google.', 'iarf-network' ) )
            . '</p></div>';
    }

    /** One group's line: its name and the counts that are not zero. */
    private static function line( string $name, array $counts ): string {
        $items = [];
        if ( $counts['meetings'] > 0 ) {
            $items[] = sprintf( _n( '%d meeting', '%d meetings', $counts['meetings'], 'iarf-network' ), $counts['meetings'] );
        }
        if ( $counts['events'] > 0 ) {
            /* translators: 1: number of calendar events the group owns, 2: how many of them start after now. */
            $items[] = $counts['events_to_come'] > 0
                ? sprintf( _n( '%1$d calendar event (%2$d still to come)', '%1$d calendar events (%2$d still to come)', $counts['events'], 'iarf-network' ), $counts['events'], $counts['events_to_come'] )
                : sprintf( _n( '%d calendar event', '%d calendar events', $counts['events'], 'iarf-network' ), $counts['events'] );
        }
        if ( $counts['rosters'] > 0 ) {
            $items[] = sprintf( _n( '%d roster', '%d rosters', $counts['rosters'], 'iarf-network' ), $counts['rosters'] );
        }
        if ( $counts['polls'] > 0 ) {
            $items[] = sprintf( _n( '%d poll', '%d polls', $counts['polls'], 'iarf-network' ), $counts['polls'] );
        }
        if ( $counts['guests'] > 0 ) {
            $items[] = sprintf( _n( '%d guest', '%d guests', $counts['guests'], 'iarf-network' ), $counts['guests'] );
        }
        if ( ! $items ) {
            return sprintf( __( '%s has no meetings, calendar events, rosters, polls or guests.', 'iarf-network' ), $name );
        }
        return sprintf( __( '%1$s has %2$s.', 'iarf-network' ), $name, wp_sprintf( '%l', $items ) );
    }

    /**
     * BuddyPress shows the confirmation for a delete on its groups page when the action is delete
     * and a gid is given. The action is read the way BuddyPress reads it, and the capability is the
     * one its delete confirmation checks.
     */
    private static function is_confirmation_screen(): bool {
        $page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        if ( 'bp-groups' !== $page || empty( $_GET['gid'] ) ) return false;
        if ( ! function_exists( 'bp_admin_list_table_current_bulk_action' ) ) return false;
        if ( 'delete' !== bp_admin_list_table_current_bulk_action() ) return false;
        return function_exists( 'bp_current_user_can' ) && bp_current_user_can( 'bp_moderate' );
    }

    /** The group ids as BuddyPress reads them: a comma-separated gid, or the array of gids a bulk action sends. */
    private static function requested_group_ids(): array {
        $gid = isset( $_REQUEST['gid'] ) ? wp_unslash( $_REQUEST['gid'] ) : 0;
        if ( ! is_array( $gid ) ) {
            $gid = explode( ',', (string) $gid );
        }
        return wp_parse_id_list( $gid );
    }
}
