<?php
/**
 * BuddyPress integration for the Calendar.
 *
 * @package IARF_Calendar
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__, 4 ) . '/plain-text.php';

// ========================================================================
// 1. GROUP EXTENSIONS (Only load if BP Groups are active & class exists)
// ========================================================================
if ( class_exists( 'BP_Group_Extension' ) ) {

    /**
     * Calendar BuddyPress Group Extension.
     */
    class IARF_Cal_BP_Group_Extension extends BP_Group_Extension {
        public function __construct() {
            $args = array(
                'slug'              => 'events',
                'name'              => __( 'Events', 'iarf-network' ),
                'nav_item_position' => 105,
                'show_tab_callback' => array( $this, 'check_visibility' ),
                'screens'           => array(
                    'create' => array( 'enabled' => false ),
                    'edit'   => array( 'enabled' => true ),
                ),
            );
            parent::init( $args );
        }

        public function check_visibility( $group_id = null ) {
            if ( ! $group_id ) {
                if ( function_exists('bp_is_group') && bp_is_group() ) {
                    $group_id = bp_get_current_group_id();
                } else {
                    return 'noone';
                }
            }
            $is_enabled = groups_get_groupmeta( $group_id, 'iarf_cal_enabled', true );
            return $is_enabled ? 'anyone' : 'noone';
        }

        public function display( $group_id = null ) {
            if ( ! $group_id && function_exists('bp_get_current_group_id') ) {
                $group_id = bp_get_current_group_id();
            }
            echo '<h3>' . esc_html__('Group Events', 'iarf-network') . '</h3>';
            echo do_shortcode('[iarf-calendar working_group="' . esc_attr($group_id) . '"]');
        }

        public function edit_screen( $group_id = null ) {
            if ( ! $group_id && function_exists('bp_get_current_group_id') ) {
                $group_id = bp_get_current_group_id();
            }
            $is_enabled = groups_get_groupmeta($group_id, 'iarf_cal_enabled', true);
            ?>
            <h4><?php esc_html_e('Events Calendar Settings', 'iarf-network'); ?></h4>
            <p><?php esc_html_e("Check the box below to enable an events calendar for this group. A new \"Events\" tab will be added to the group's navigation.", 'iarf-network'); ?></p>
            <fieldset>
                <legend class="screen-reader-text"><?php esc_html_e('Events Calendar', 'iarf-network'); ?></legend>
                <div class="field-group">
                    <div class="checkbox">
                        <label for="iarf-cal-enabled">
                            <input type="checkbox" name="iarf_cal_enabled" id="iarf-cal-enabled" value="1" <?php checked($is_enabled, 1); ?>>
                            <?php esc_html_e('Enable group events calendar', 'iarf-network'); ?>
                        </label>
                    </div>
                </div>
            </fieldset>
            <?php
            wp_nonce_field('groups_edit_save_' . $this->slug, 'iarf_cal_bp_nonce');
        }

        public function edit_screen_save( $group_id = null ) {
            if ( ! $group_id && function_exists('bp_get_current_group_id') ) {
                $group_id = bp_get_current_group_id();
            }
            check_admin_referer('groups_edit_save_' . $this->slug, 'iarf_cal_bp_nonce');
            $is_enabled = isset($_POST['iarf_cal_enabled']) ? (int) $_POST['iarf_cal_enabled'] : 0;
            $previous = (int) groups_get_groupmeta( $group_id, 'iarf_cal_enabled', true );
            $saved = $previous === $is_enabled || groups_update_groupmeta( $group_id, 'iarf_cal_enabled', $is_enabled );

            if ( $saved ) {
                bp_core_add_message(esc_html__('Settings saved successfully.', 'iarf-network'));
            } else {
                bp_core_add_message(esc_html__('There was an error saving your settings. Please try again.', 'iarf-network'), 'error');
            }

            $group = groups_get_group( array( 'group_id' => $group_id ) );
            bp_core_redirect(bp_get_group_url($group) . 'admin/' . $this->slug);
        }
    }

    function iarf_cal_register_buddypress_extension() {
        bp_register_group_extension('IARF_Cal_BP_Group_Extension');
    }
    add_action('bp_init', 'iarf_cal_register_buddypress_extension');

} // End class_exists() check


// ========================================================================
// 2. ACTIVITY STREAM INTEGRATION (Always Available)
// ========================================================================

/**
 * Register the shortcode so it works in standard WordPress Posts and Pages.
 */
add_shortcode( 'iarf-cal-activity-card', 'iarf_cal_activity_card_shortcode' );
function iarf_cal_activity_card_shortcode( $atts ) {
    $atts = shortcode_atts( array( 'event_id' => 0 ), $atts, 'iarf-cal-activity-card' );

    $event_id = intval( $atts['event_id'] );
    if ( ! $event_id ) {
        return '';
    }

    return iarf_cal_get_activity_card_html( $event_id );
}

/**
 * Filter BuddyPress activity content to render the rich card.
 */
function iarf_cal_render_activity_content( $content ) {
    if ( strpos( $content, '[iarf-cal-activity-card' ) !== false ) {

        // Find the event ID. We use a loose regex to bypass BP's quote encoding (e.g. &#8221;)
        if ( preg_match( '/event_id=.*?(\d+)/is', $content, $matches ) ) {
            $event_id = intval( $matches[1] );
            $card_html = iarf_cal_get_activity_card_html( $event_id );

            if ( $card_html ) {
                // Return ONLY the card HTML, destroying any surrounding <p> tags WP added
                return $card_html;
            }
        }

        // If event was deleted or parsing failed, return empty string so broken shortcodes don't display
        return '';
    }
    return $content;
}
add_filter( 'bp_get_activity_content_body', 'iarf_cal_render_activity_content', 10, 1 );

/**
 * Generates the HTML for an event card in BuddyPress.
 * Uses the dedicated activity stylesheet loaded by the plugin bootstrap.
 */
function iarf_cal_get_activity_card_html( $event_id ) {
    $event = IARF_Cal_Database::get_viewable_event($event_id);
    if (!$event) return '';

    $event = IARF_Cal_Helpers::prepare_event_for_display($event);
    $event_url = IARF_Cal_Helpers::get_event_url($event);

    // Format start date safely
    $date_string = __('TBA', 'iarf-network');
    /* translators: Date format for an all-day event on an activity card, see https://www.php.net/manual/datetime.format.php */
    $all_day_date_format = __('F j, Y', 'iarf-network');
    /* translators: Date and time format for an event on an activity card, see https://www.php.net/manual/datetime.format.php */
    $date_time_format = __('F j, Y @ g:i A', 'iarf-network');
    try {
        if (!empty($event->start_date)) {
            $start_date = new DateTime($event->start_date, new DateTimeZone('UTC'));
            $date_string = !empty($event->all_day)
                ? wp_date($all_day_date_format, $start_date->getTimestamp(), $start_date->getTimezone())
                : wp_date($date_time_format, $start_date->getTimestamp(), $start_date->getTimezone()) . ' UTC';

            if (!empty($event->event_timezone)) {
                $tz = new DateTimeZone($event->event_timezone);
                $local_date = clone $start_date;
                $local_date->setTimezone($tz);
                $date_string = !empty($event->all_day)
                    ? wp_date($all_day_date_format, $local_date->getTimestamp(), $local_date->getTimezone())
                    : wp_date($date_time_format, $local_date->getTimestamp(), $local_date->getTimezone()) . ' (' . str_replace('_', ' ', $event->event_timezone) . ')';
            }
        }
    } catch (Exception $e) {
        $date_string = !empty($event->start_date) ? $event->start_date : __('TBA', 'iarf-network');
    }

    $location_text = ucfirst($event->location_type);
    if ($event->location_type === 'online') {
        $location_text = __('Online Event', 'iarf-network');
    } else {
        if ($event->location_type === 'physical') {
            $location_text = _x('Physical', 'event location type', 'iarf-network');
        } elseif ($event->location_type === 'hybrid') {
            $location_text = _x('Hybrid', 'event location type', 'iarf-network');
        }
        if (!empty($event->country)) {
            $location_text .= ' (' . $event->country . ')';
        }
    }

    // Determine Image
    $image_sizes = !empty($event->image_sizes) ? (array) $event->image_sizes : array();
    $card_image = !empty($image_sizes['card']) ? (array) $image_sizes['card'] : array();
    $image_url = !empty($card_image['url']) ? $card_image['url'] : ($event->image_url ?? '');

    // Build HTML string
    $html = '<div class="iarf-cal-bp-card">';

    // --- CHANGED: Image Column now uses a background div ---
    $html .= '<a href="' . esc_url($event_url) . '" class="iarf-cal-bp-card-thumb" aria-label="' . esc_attr($event->title) . '">';
    if ( $image_url ) {
        $html .= '<div class="iarf-cal-bp-card-bg" style="background-image: url(\'' . esc_url($image_url) . '\');"></div>';
    } else {
        $html .= '<div class="iarf-cal-bp-card-placeholder"><span class="iarf-cal-icon iarf-cal-icon--calendar-alt" aria-hidden="true"></span></div>';
    }
    $html .= '</a>';

    // Content Column
    $html .= '<div class="iarf-cal-bp-card-content">';
    $html .= '<span class="iarf-cal-bp-card-badge">' . esc_html__('Event', 'iarf-network') . '</span>';
    $html .= '<h4 class="iarf-cal-bp-card-title"><a href="' . esc_url($event_url) . '">' . esc_html($event->title) . '</a></h4>';

    $html .= '<div class="iarf-cal-bp-card-meta">';
    $html .= '<div style="margin-bottom: 4px;"><span class="iarf-cal-icon iarf-cal-icon--clock" aria-hidden="true"></span> ' . esc_html($date_string) . '</div>';
    $html .= '<div><span class="iarf-cal-icon iarf-cal-icon--map-marker-alt" aria-hidden="true"></span> ' . esc_html($location_text) . '</div>';
    $html .= '</div>';

    $html .= '<div class="iarf-cal-bp-card-desc">';
    $html .= esc_html( iarf_plain_text_excerpt( $event->description, 25 ) );
    $html .= '</div>';

    $html .= '</div></div>';

    return $html;
}

/**
 * Where an event's activity card belongs: the feed of its working group, or the author's own feed when the
 * event has no group. Null when the group no longer exists, because the card then has nowhere to go.
 *
 * @param object $event Event row.
 * @return array{component: string, type: string, item_id: int, group: object|null}|null
 */
function iarf_cal_activity_card_scope($event) {
    if (!empty($event->working_group_id) && function_exists('groups_get_group')) {
        $group = groups_get_group(array('group_id' => $event->working_group_id));
        if (!$group) return null;
        return array('component' => 'groups', 'type' => 'iarf_cal_new_event', 'item_id' => (int) $group->id, 'group' => $group);
    }
    $user_id = $event->created_by ? $event->created_by : get_current_user_id();
    return array('component' => 'activity', 'type' => 'iarf_cal_new_event_sitewide', 'item_id' => (int) $user_id, 'group' => null);
}

/**
 * Post or update an event's activity card in the BuddyPress stream. An event has one card, updated in place.
 * Pass $notify as false when a card moves to another feed, so its audience is not told about it again.
 *
 * @param object $event  Event row.
 * @param bool   $notify Whether a new card goes through the iarf_new_activity notification pipeline.
 * @return int|false Activity ID, or false when the card cannot be posted.
 */
function iarf_cal_post_event_activity($event, $notify = true) {
    if (!function_exists('bp_activity_add')) {
        return false;
    }

    // 1. Prepare Data
    $user_id = $event->created_by ? $event->created_by : get_current_user_id();
    $user_link = bp_core_get_userlink($user_id);
    $event_url = IARF_Cal_Helpers::get_event_url($event);
    $content = '[iarf-cal-activity-card event_id="' . intval($event->id) . '"]';

    // 2. Determine Scope (Group vs Sitewide)
    $scope = iarf_cal_activity_card_scope($event);
    if (!$scope) return false;

    $component = $scope['component'];
    $type      = $scope['type'];
    $item_id   = $scope['item_id'];
    $group     = $scope['group'];
    if ($group) {
        /* translators: 1: member display name link, 2: group name link. */
        $action    = sprintf(__( '%1$s posted a new event in the group %2$s', 'iarf-network' ), $user_link, '<a href="' . esc_url(bp_get_group_url($group)) . '">' . esc_html($group->name) . '</a>');
        $hide_sitewide = ('public' !== $group->status);
    } else {
        /* translators: %1$s: member display name link. */
        $action    = sprintf(__( '%1$s posted a new event', 'iarf-network' ), $user_link);
        $hide_sitewide = false;
    }

    // 3. Check for existing activity to update
    // We map the Event ID to 'secondary_item_id' to enforce 1-to-1 relationship
    $existing_activity_id = bp_activity_get_activity_id(array(
        'component'         => $component,
        'type'              => $type,
        'item_id'           => $item_id,
        'secondary_item_id' => $event->id,
    ));

    $activity_args = array(
        'id'                => $existing_activity_id, // If set, this becomes an update
        'action'            => $action,
        'content'           => $content,
        'component'         => $component,
        'type'              => $type,
        'primary_link'      => $event_url,
        'user_id'           => $user_id,
        'item_id'           => $item_id,
        'secondary_item_id' => $event->id,
        'hide_sitewide'     => $hide_sitewide
    );

    // 4. Record Activity
    // Note: groups_record_activity is a wrapper, but bp_activity_add handles everything if args are correct.
    // We use bp_activity_add directly here for consistency in 14+.
    $activity_id = bp_activity_add($activity_args);

    // 5. Handle Notifications & Metadata (only on a new card that is meant to notify)
    if ( $notify && !empty($activity_id) && empty($existing_activity_id) ) {
        // Bump group "last active"
        if ($group) {
            groups_update_groupmeta($group->id, 'last_activity', bp_core_current_time());
        }
        // Use the shared asynchronous notification pipeline so Calendar honors
        // the same audience, privacy, preference, and idempotency rules as all
        // other Network activity types.
        /**
         * Fires when a new activity post has been recorded.
         * The activity ID is passed as the only argument.
         */
        do_action( 'iarf_new_activity', (int) $activity_id );
    }

    return $activity_id;
}

/**
 * The activity cards posted for an event in either feed, with each card's ID, component, type and item ID.
 *
 * @param int $event_id Event ID.
 * @return array<int, object>
 */
function iarf_cal_event_activity_cards($event_id) {
    global $wpdb;
    if (!function_exists('buddypress')) return array();
    $bp = buddypress();
    if (empty($bp->activity->table_name)) return array();

    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id, component, type, item_id FROM {$bp->activity->table_name} WHERE type IN (%s, %s) AND secondary_item_id = %d",
        'iarf_cal_new_event',
        'iarf_cal_new_event_sitewide',
        (int) $event_id
    ));
    return is_array($rows) ? $rows : array();
}

/**
 * Remove an event's activity cards from either feed. Cards are matched by type and event ID, so a card left in
 * a feed the event no longer belongs to goes as well.
 *
 * @param int $event_id Event ID.
 */
function iarf_cal_remove_event_activity_cards($event_id) {
    if (!function_exists('iarf_delete_resource_activities')) return;
    foreach (array('iarf_cal_new_event', 'iarf_cal_new_event_sitewide') as $type) {
        iarf_delete_resource_activities($type, (int) $event_id);
    }
}

/**
 * An activity card follows its event. It is removed when the event is deleted, trashed, no longer approved or
 * restricted to some people: a card cannot be shown to some people only, so it would be an empty shell for the
 * rest. A card that is still due stays with its event, or moves to the feed the event belongs to now, and takes
 * the privacy of its group. A card is never created here: the approval paths post one and notify.
 *
 * @param int $event_id Event ID, as reported by iarf_calendar_event_changed.
 */
function iarf_cal_sync_event_activity_card($event_id) {
    $event_id = (int) $event_id;
    if ($event_id <= 0 || !function_exists('bp_activity_add')) return;

    $event = IARF_Cal_Database::get_event($event_id);
    $scope = null;
    if ($event && 'approved' === (string) $event->status && '' === trim((string) $event->allowed_users)) {
        $scope = iarf_cal_activity_card_scope($event);
    }
    if (!$scope) {
        iarf_cal_remove_event_activity_cards($event_id);
        return;
    }

    $cards = iarf_cal_event_activity_cards($event_id);
    if (empty($cards)) return;

    foreach ($cards as $card) {
        if ((string) $card->component !== $scope['component'] || (string) $card->type !== $scope['type'] || (int) $card->item_id !== $scope['item_id']) {
            iarf_cal_remove_event_activity_cards($event_id);
            break;
        }
    }
    iarf_cal_post_event_activity($event, false);
}

/**
 * Re-scope the cards of a group's events when the group changes, for example when it goes private, so each card
 * keeps the audience of its group.
 *
 * @param object|int $group Group object, as groups_group_after_save passes it, or its ID.
 */
function iarf_cal_sync_group_activity_cards($group) {
    global $wpdb;
    $group_id = (int) (is_object($group) ? $group->id : $group);
    if ($group_id <= 0 || !function_exists('buddypress')) return;
    $bp = buddypress();
    if (empty($bp->activity->table_name)) return;
    if (!is_object($group)) {
        $group = function_exists('groups_get_group') ? groups_get_group(array('group_id' => $group_id)) : null;
    }
    if (!is_object($group) || !isset($group->status)) return;

    // A group's cards are hidden from the sitewide stream unless the group is public, as iarf_cal_post_event_activity
    // sets them. Only the cards whose flag differs are selected, so saving a group that is already right costs this query alone.
    $hide_sitewide = ('public' !== $group->status) ? 1 : 0;
    $event_ids = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT secondary_item_id FROM {$bp->activity->table_name} WHERE type = %s AND component = %s AND item_id = %d AND COALESCE(hide_sitewide, 0) <> %d",
        'iarf_cal_new_event',
        'groups',
        $group_id,
        $hide_sitewide
    ));
    if (!is_array($event_ids)) return;
    foreach ($event_ids as $event_id) {
        iarf_cal_sync_event_activity_card((int) $event_id);
    }
}

add_action( 'iarf_calendar_event_changed', 'iarf_cal_sync_event_activity_card', 20, 1 );
add_action( 'groups_group_after_save', 'iarf_cal_sync_group_activity_cards', 10, 1 );

/**
 * Format the on-site notification for a new group event.
 *
 * @param string $action The notification action.
 * @param int $item_id The activity ID.
 * @param int $secondary_item_id The group ID.
 * @param int $total_items The total number of notifications for this action.
 * @param string $format 'string' for plain text, 'array' for rich.
 * @param string $component_action The action that triggered the notification.
 * @param string $component_name The component name.
 * @param int $notification_id The notification ID.
 * @return string The formatted notification string.
 */
function iarf_cal_format_group_event_bp_notifications($action, $item_id, $secondary_item_id, $total_items, $format, $component_action, $component_name, $notification_id) {
    if ('new_group_event_iarf_cal' === $component_action) {

        $activity = new BP_Activity_Activity($item_id);
        if (empty($activity->id)) {
            // Fallback in case activity was deleted.
            $group = groups_get_group(array('group_id' => $secondary_item_id));
            $group_link = $group ? bp_get_group_url($group) : '#';
            $notification_text = $group
                ? sprintf(
                    /* translators: %s: group name. */
                    __('A new event was posted in %s', 'iarf-network'),
                    esc_html($group->name)
                )
                : __('A new event was posted in your group', 'iarf-network');
            if ($format === 'string') {
                return $notification_text;
            }
            return '<a href="' . esc_url($group_link) . '">' . $notification_text . '</a>';
        }

        $notification_text = $activity->action;

        if ('string' === $format) {
            // For plain text (like email subjects), we strip the HTML.
            return strip_tags($notification_text);
        } else {
            // For rich notifications (the dropdown), we return the HTML.
            // The entire notification will be wrapped in a link to the event itself by BP.
            return $notification_text;
        }
    }
    return $action;
}
add_filter('bp_notifications_get_notifications_for_user', 'iarf_cal_format_group_event_bp_notifications', 10, 8);


/**
 * Registers custom activity actions with BuddyPress.
 */
function iarf_cal_register_buddypress_actions() {
    if ( function_exists( 'bp_activity_set_action' ) ) {
        // Groups stream event action
        $groups_id = function_exists('buddypress') && isset(buddypress()->groups->id) ? buddypress()->groups->id : 'groups';
        bp_activity_set_action(
            $groups_id,
            'iarf_cal_new_event',
            __( 'A new event was posted in a group', 'iarf-network' ),
            'iarf_cal_format_buddypress_activity_action',
            __( 'New Events', 'iarf-network' ),
            array( 'activity', 'group', 'member', 'member_groups' )
        );

        // Sitewide stream event action
        $activity_id = function_exists('buddypress') && isset(buddypress()->activity->id) ? buddypress()->activity->id : 'activity';
        bp_activity_set_action(
            $activity_id,
            'iarf_cal_new_event_sitewide',
            __( 'A new event was posted', 'iarf-network' ),
            'iarf_cal_format_buddypress_activity_action',
            __( 'New Events', 'iarf-network' ),
            array( 'activity', 'member' )
        );
    }
}
add_action( 'bp_register_activity_actions', 'iarf_cal_register_buddypress_actions' );

/**
 * Format callback for BuddyPress activity actions.
 *
 * @param string $action   The default action string.
 * @param object $activity The activity item object.
 * @return string The formatted action string.
 */
function iarf_cal_format_buddypress_activity_action( $action, $activity ) {
    if ( ! function_exists( 'bp_core_get_userlink' ) ) {
        return $action;
    }

    $user_link = bp_core_get_userlink( $activity->user_id );

    if ( 'iarf_cal_new_event' === $activity->type ) {
        if ( function_exists( 'groups_get_group' ) ) {
            $group = groups_get_group( array( 'group_id' => $activity->item_id ) );
            if ( $group ) {
                $group_link = '<a href="' . esc_url( bp_get_group_url( $group ) ) . '">' . esc_html( stripslashes( (string) $group->name ) ) . '</a>';
                /* translators: 1: member display name link, 2: group name link. */
                return sprintf( __( '%1$s posted a new event in the group %2$s', 'iarf-network' ), $user_link, $group_link );
            }
        }
    }

    /* translators: %1$s: member display name link. */
    return sprintf( __( '%1$s posted a new event', 'iarf-network' ), $user_link );
}
