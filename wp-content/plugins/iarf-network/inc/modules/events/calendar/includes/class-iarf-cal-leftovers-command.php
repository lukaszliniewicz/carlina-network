<?php
/**
 * Leftovers of calendar deletions that did not go through IARF_Cal_Database::delete_event(), such as whole series
 * deleted before that path was used: public posts, activity cards, notification rows and tag rows of events that
 * no longer exist. An activity card that names no event at all is left alone.
 *
 *   wp iarf-cal leftovers           Counts them and changes nothing.
 *   wp iarf-cal leftovers --apply   Removes them.
 */
class IARF_Cal_Leftovers_Command {

    /**
     * @param array $args       Positional arguments; none are used.
     * @param array $assoc_args Associative arguments; `apply` removes what is counted.
     */
    public function __invoke($args, $assoc_args) {
        $apply = isset($assoc_args['apply']);
        $found = self::count();
        foreach ($found as $kind => $number) {
            if (null === $number) {
                self::line(sprintf('%s: not counted (BuddyPress is not active)', $kind));
                continue;
            }
            self::line(sprintf('%s: %d', $kind, $number));
        }

        if (!$apply) {
            self::line('Nothing was changed. Run again with --apply to remove them.');
            return;
        }
        $left = false;
        foreach (self::remove() as $kind => $number) {
            $left = $left || $number < (int) $found[$kind];
            self::line(sprintf('Removed %s: %d', $kind, $number));
        }
        if ($left) {
            self::line('Some could not be removed. Run the command again to count them.');
        }
    }

    /**
     * Counts the leftovers by kind. A kind is null when it cannot be counted in this installation.
     *
     * @return array<string, int|null>
     */
    public static function count() {
        global $wpdb;
        $events = $wpdb->prefix . 'iarf_cal_events';
        $activity = self::activity_table();

        return array(
            'public posts of deleted events' => (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE p.post_type = 'iarf_event' AND NOT EXISTS (SELECT 1 FROM {$events} e WHERE e.wp_post_id = p.ID)"
            ),
            'activity cards of deleted events' => '' === $activity ? null : (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$activity} a WHERE a.type IN ('iarf_cal_new_event', 'iarf_cal_new_event_sitewide') AND a.secondary_item_id > 0 AND NOT EXISTS (SELECT 1 FROM {$events} e WHERE e.id = a.secondary_item_id)"
            ),
            'notification rows of deleted events' => (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_cal_notifications n WHERE NOT EXISTS (SELECT 1 FROM {$events} e WHERE e.id = n.event_id)"
            ),
            'tag rows of deleted events' => (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_cal_event_tags t WHERE NOT EXISTS (SELECT 1 FROM {$events} e WHERE e.id = t.event_id)"
            ),
        );
    }

    /**
     * Removes the leftovers and returns how many of each kind went. Public posts and activity cards go through the
     * same functions the live deletion uses; the rows of notifications and tags have no other owner.
     *
     * @return array<string, int>
     */
    public static function remove() {
        global $wpdb;
        $events = $wpdb->prefix . 'iarf_cal_events';
        $activity = self::activity_table();

        $post_ids = $wpdb->get_col(
            "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'iarf_event' AND NOT EXISTS (SELECT 1 FROM {$events} e WHERE e.wp_post_id = p.ID)"
        );
        $posts = 0;
        foreach ((array) $post_ids as $post_id) {
            $posts += wp_delete_post((int) $post_id, true) ? 1 : 0;
        }

        $cards = 0;
        if ('' !== $activity && function_exists('iarf_delete_resource_activities')) {
            $pairs = $wpdb->get_results(
                "SELECT DISTINCT a.type, a.secondary_item_id FROM {$activity} a WHERE a.type IN ('iarf_cal_new_event', 'iarf_cal_new_event_sitewide') AND a.secondary_item_id > 0 AND NOT EXISTS (SELECT 1 FROM {$events} e WHERE e.id = a.secondary_item_id)"
            );
            foreach ((array) $pairs as $pair) {
                $cards += iarf_delete_resource_activities((string) $pair->type, (int) $pair->secondary_item_id);
            }
        }

        $notifications = (int) $wpdb->query("DELETE n FROM {$wpdb->prefix}iarf_cal_notifications n WHERE NOT EXISTS (SELECT 1 FROM {$events} e WHERE e.id = n.event_id)");
        $tags = (int) $wpdb->query("DELETE t FROM {$wpdb->prefix}iarf_cal_event_tags t WHERE NOT EXISTS (SELECT 1 FROM {$events} e WHERE e.id = t.event_id)");

        return array(
            'public posts of deleted events' => $posts,
            'activity cards of deleted events' => $cards,
            'notification rows of deleted events' => $notifications,
            'tag rows of deleted events' => $tags,
        );
    }

    /** The BuddyPress activity table, or an empty string when BuddyPress is not active. */
    private static function activity_table() {
        if (!function_exists('buddypress')) {
            return '';
        }
        $bp = buddypress();
        return empty($bp->activity->table_name) ? '' : (string) $bp->activity->table_name;
    }

    private static function line($text) {
        if (class_exists('WP_CLI')) {
            WP_CLI::line($text);
        }
    }
}
