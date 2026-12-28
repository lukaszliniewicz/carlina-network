<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../activity-share-core.php';

// Load Library
if ( file_exists( dirname( dirname( __DIR__ ) ) . '/vendor/autoload.php' ) ) {
    require_once dirname( dirname( __DIR__ ) ) . '/vendor/autoload.php';
}

/**
 * Stop BuddyPress from processing mentions natively.
 * This prevents the native email AND the native 'Red Bubble' notification.
 * 
 * Since your 'iarf_handle_mentions' function handles both the custom email
 * and adds the notification manually, this prevents duplicates.
 */
add_filter( 'bp_activity_at_name_do_notifications', '__return_false' );

/**
 * Remove Native BuddyPress Message and Activity Handling.
 * 
 * We unhook the native functions because 'iarf_custom_smart_notifications'
 * and 'iarf_process_reply_notifications' handle everything.
 */
add_action( 'bp_init', function() {
    // Stop "Welcome / Account Activated" email (Sent after bp_core_activate_signup)
    remove_action( 'bp_core_activated_user', 'bp_send_welcome_email' );

    // Stop "Verify Your Email" (Sent on registration if activation not auto)
    remove_action( 'bp_core_signup_user', 'bp_core_activation_signup_user_notification', 10 );

    // Stop BP from sending the native "New Message" email.
    remove_action( 'messages_message_sent', 'messages_notification_new_message', 10 );

    // Stop BP from adding the native "New Message" notification (Red Bubble).
    remove_action( 'messages_message_sent', 'bp_messages_message_sent_add_notification', 10 );

    // Stop BP from processing "New Reply/Comment" notifications.
    remove_action( 'bp_activity_comment_posted', 'bp_activity_new_comment_notification_helper', 10 );
    
    // Safety check: In some rare configs/versions, the main function might be hooked directly.
    remove_action( 'bp_activity_comment_posted', 'bp_activity_new_comment_notification', 10 );
}, 20 );

/**
 * Manual Fallback Formatter for Core BuddyPress Components. The sentence is built in the current locale.
 */
function iarf_format_notification_manual( $component, $action, $item_id, $sec_id, $notification_id = 0 ) {
    $text = '';
    $link = '';

    switch ( $component ) {
        // --- PERSONAL CALENDAR ---
        case 'members':
            if ( 'personal_calendar_reminder' === $action ) {
                $snapshot = class_exists( 'IARF_Personal_Calendar_Reminder_Service' )
                    ? IARF_Personal_Calendar_Reminder_Service::notification_snapshot( $sec_id )
                    : null;
                $title = ! empty( $snapshot['title'] )
                    ? sanitize_text_field( (string) $snapshot['title'] )
                    : __( 'calendar item', 'iarf-network' );
                $text = sprintf( __( 'Reminder: “%s” is coming up', 'iarf-network' ), $title );
                $link = ! empty( $snapshot['url'] )
                    ? esc_url_raw( (string) $snapshot['url'] )
                    : home_url( '/network/calendar' );
            } elseif ( 'personal_meeting_invited' === $action ) {
                $meeting = class_exists( 'IARF_Personal_Meetings_Service' )
                    ? ( new IARF_Personal_Meetings_Service() )->get( (int) $item_id )
                    : null;
                $title = is_array( $meeting ) && ! empty( $meeting['title'] )
                    ? sanitize_text_field( (string) $meeting['title'] )
                    : __( 'a private meeting', 'iarf-network' );
                $actor_name = $sec_id && function_exists( 'bp_core_get_user_displayname' )
                    ? bp_core_get_user_displayname( (int) $sec_id )
                    : __( 'Someone', 'iarf-network' );
                $text = sprintf( __( '%1$s invited you to “%2$s”', 'iarf-network' ), $actor_name, $title );
                $current_user = wp_get_current_user();
                $slug = ! empty( $current_user->user_nicename ) ? (string) $current_user->user_nicename : 'me';
                $link = home_url( '/network/members/' . rawurlencode( $slug ) . '/meetings' );
            } elseif ( 'personal_meeting_moved' === $action || 'personal_meeting_cancelled' === $action ) {
                $details    = class_exists( 'IARF_Personal_Meeting_Notices' ) ? IARF_Personal_Meeting_Notices::details( (int) $notification_id ) : null;
                $actor_name = $sec_id && function_exists( 'bp_core_get_user_displayname' )
                    ? bp_core_get_user_displayname( (int) $sec_id )
                    : __( 'Someone', 'iarf-network' );
                if ( $details ) {
                    $title = sanitize_text_field( $details['title'] );
                    $when  = IARF_Personal_Meeting_Notices::format_start( $details['start'], (int) get_current_user_id() );
                    if ( 'personal_meeting_moved' === $action ) {
                        /* translators: 1: name of the member who moved a private meeting, 2: the meeting's title, 3: its new start, with the reader's time zone named. */
                        $text = sprintf( __( '%1$s moved “%2$s” to %3$s', 'iarf-network' ), $actor_name, $title, $when );
                    } else {
                        /* translators: 1: name of the member who cancelled a private meeting, 2: the meeting's title, 3: the start it was planned for, with the reader's time zone named. */
                        $text = sprintf( __( '%1$s cancelled “%2$s”, planned for %3$s', 'iarf-network' ), $actor_name, $title, $when );
                    }
                }
                $current_user = wp_get_current_user();
                $slug         = ! empty( $current_user->user_nicename ) ? (string) $current_user->user_nicename : 'me';
                $link         = home_url( '/network/members/' . rawurlencode( $slug ) . '/meetings' );
            } elseif ( is_string( $action ) && str_starts_with( $action, 'pandrator_subtitle_' ) ) {
                $formatted = class_exists( 'IARF_Pandrator_Subtitle_Notices' )
                    ? IARF_Pandrator_Subtitle_Notices::format_snapshot( (int) $notification_id, $action )
                    : null;
                if ( is_array( $formatted ) && ! empty( $formatted['text'] ) ) {
                    $text = $formatted['text'];
                    $link = $formatted['link'];
                }
            } elseif ( is_string( $action ) && str_starts_with( $action, 'translation_work_' ) ) {
                $formatted = class_exists( 'IARF_Translation_Work_Notifications' )
                    ? IARF_Translation_Work_Notifications::format_snapshot( (int) $notification_id, $action )
                    : null;
                if ( is_array( $formatted ) && ! empty( $formatted['text'] ) ) {
                    $text = $formatted['text'];
                    $link = $formatted['link'];
                }
            }
            break;

        // --- FRIENDS ---
        case 'friends':
            $friend_id = $item_id; // The user who sent request or accepted
            $name = bp_core_get_user_displayname( $friend_id );
            $link = bp_members_get_user_url( $friend_id );
            
            if ( 'friendship_request' === $action ) {
                $text = sprintf(
                    /* translators: 1: a person's name. */
                    __( '%1$s wants to be friends with you', 'iarf-network' ),
                    $name
                );
            } elseif ( 'friendship_accepted' === $action ) {
                $text = sprintf(
                    /* translators: 1: a person's name. */
                    __( '%1$s accepted your friendship request', 'iarf-network' ),
                    $name
                );
            }
            break;

        // --- GROUPS ---
        case 'groups':
            if ( 'contacts_request' === $action || 'contacts_steward_shared' === $action || 'contacts_request_decided' === $action ) {
                // A notice about an official group: named while the row is
                // still what it announced, else settled. The first two go to
                // site administrators and link to Admin > Contacts; the
                // decision goes to the steward who asked and links to the
                // group's own steward page.
                $snapshot = class_exists( 'IARF_Group_Contacts_Official_Notices' )
                    ? IARF_Group_Contacts_Official_Notices::snapshot( (string) $action, (int) $item_id, (int) $sec_id, get_current_user_id() )
                    : null;
                if ( 'contacts_request_decided' === $action ) {
                    if ( null !== $snapshot && 'approved' === ( $snapshot['decision'] ?? null ) ) {
                        /* translators: 1: the administrator's name, 2: the record's name, 3: the group's name. */
                        $text = sprintf( __( '%1$s approved your request to include %2$s in %3$s.', 'iarf-network' ), $snapshot['actor'], $snapshot['record'], $snapshot['group'] );
                    } elseif ( null !== $snapshot && 'declined' === ( $snapshot['decision'] ?? null ) ) {
                        /* translators: 1: the administrator's name, 2: the record's name, 3: the group's name. */
                        $text = sprintf( __( '%1$s declined your request to include %2$s in %3$s.', 'iarf-network' ), $snapshot['actor'], $snapshot['record'], $snapshot['group'] );
                    } else {
                        $text = __( 'A request about group contacts has changed since.', 'iarf-network' );
                    }
                    $group = ( $sec_id && function_exists( 'groups_get_group' ) ) ? groups_get_group( [ 'group_id' => (int) $sec_id ] ) : null;
                    $group_slug = $group && ! empty( $group->slug ) ? (string) $group->slug : '';
                    $link = '' !== $group_slug
                        ? home_url( '/network/groups/' . rawurlencode( $group_slug ) . '/address-book/official' )
                        : home_url( '/network/groups/' );
                } elseif ( 'contacts_request' === $action ) {
                    $text = null !== $snapshot
                        /* translators: 1: the steward's name, 2: the record's name, 3: the group's name. */
                        ? sprintf( __( '%1$s asks to include %2$s in %3$s.', 'iarf-network' ), $snapshot['actor'], $snapshot['record'], $snapshot['group'] )
                        : __( 'A steward\'s request about group contacts has been dealt with.', 'iarf-network' );
                    $link = home_url( '/network/admin/contacts/' );
                } else {
                    $text = null !== $snapshot
                        /* translators: 1: the steward's name, 2: the record's name, 3: the group's name. */
                        ? sprintf( __( '%1$s included %2$s in %3$s.', 'iarf-network' ), $snapshot['actor'], $snapshot['record'], $snapshot['group'] )
                        : __( 'A record a steward included has been reviewed.', 'iarf-network' );
                    $link = home_url( '/network/admin/contacts/' );
                }
                break;
            } elseif ( 'meeting_reminder' === $action ) {
                $snapshot = IARF_Meeting_Reminder_Service::notification_snapshot( (int) $sec_id, get_current_user_id() );
                if ( is_wp_error( $snapshot ) ) $snapshot = [];
                $text = ! empty( $snapshot['title'] ) ? sprintf( __( 'Reminder: “%s” is coming up', 'iarf-network' ), $snapshot['title'] ) : __( 'Meeting reminder', 'iarf-network' );
                $link = $snapshot['url'] ?? home_url( '/network/calendar' );
                break;
            } elseif ( 'new_group_event_iarf_cal' === $action ) {
                $activity = class_exists( 'BP_Activity_Activity' ) ? new BP_Activity_Activity( $item_id ) : null;
                $group_id = $sec_id;
                if ( $activity && ! empty( $activity->id ) && ! empty( $activity->item_id ) ) {
                    $group_id = (int) $activity->item_id;
                }

                $group = $group_id ? groups_get_group( [ 'group_id' => $group_id ] ) : null;
                $group_name = $group ? $group->name : __( 'your group', 'iarf-network' );
                $actor_id = ( $activity && ! empty( $activity->user_id ) ) ? (int) $activity->user_id : $sec_id;
                $actor_name = $actor_id ? bp_core_get_user_displayname( $actor_id ) : __( 'Someone', 'iarf-network' );
                $event_title = '';

                if ( $activity && ! empty( $activity->content ) && preg_match( '/event_id=.*?(\d+)/is', $activity->content, $matches ) ) {
                    $event_id = (int) $matches[1];
                    if ( $event_id && class_exists( 'IARF_Cal_Database' ) && method_exists( 'IARF_Cal_Database', 'get_viewable_event' ) ) {
                        $event = IARF_Cal_Database::get_viewable_event( $event_id );
                        if ( $event && ! empty( $event->title ) ) {
                            $event_title = sanitize_text_field( $event->title );
                        }
                    }
                }

                if ( $activity && ! empty( $activity->primary_link ) ) {
                    $link = $activity->primary_link;
                } elseif ( $activity && ! empty( $activity->id ) ) {
                    $link = home_url( '/network/activity/' . (int) $activity->id . '/' );
                } elseif ( $group ) {
                    $link = bp_get_group_url( $group );
                }

                if ( $event_title ) {
                    $text = sprintf(
                        /* translators: 1: a person's name. 2: an event's title. 3: a group's name. */
                        __( '%1$s posted the event "%2$s" in "%3$s"', 'iarf-network' ),
                        $actor_name,
                        $event_title,
                        $group_name
                    );
                } else {
                    $text = sprintf(
                        /* translators: 1: a person's name. 2: a group's name. */
                        __( '%1$s posted a new event in "%2$s"', 'iarf-network' ),
                        $actor_name,
                        $group_name
                    );
                }
                break;
            }

            $group = groups_get_group( [ 'group_id' => $item_id ] );
            if ( $group ) {
                $group_name = $group->name;
                $group_link = bp_get_group_url( $group );
                
                if ( 'new_membership_request' === $action ) {
                    $user_id = $sec_id;
                    $user_name = bp_core_get_user_displayname( $user_id );
                    $text = sprintf(
                        /* translators: 1: a person's name. 2: a group's name. */
                        __( '%1$s requested to join the group "%2$s"', 'iarf-network' ),
                        $user_name,
                        $group_name
                    );
                    $link = $group_link . 'admin/membership-requests/';
                } elseif ( 'membership_request_accepted' === $action ) {
                    $text = sprintf(
                        /* translators: 1: a group's name. */
                        __( 'Your membership request for "%1$s" was accepted', 'iarf-network' ),
                        $group_name
                    );
                    $link = $group_link;
                } elseif ( 'membership_request_rejected' === $action ) {
                    $text = sprintf(
                        /* translators: 1: a group's name. */
                        __( 'Your membership request for "%1$s" was rejected', 'iarf-network' ),
                        $group_name
                    );
                    $link = $group_link;
                } elseif ( 'group_invite' === $action ) {
                    $inviter_id = $sec_id;
                    $inviter_name = bp_core_get_user_displayname( $inviter_id );
                    $text = sprintf(
                        /* translators: 1: a person's name. 2: a group's name. */
                        __( '%1$s invited you to join "%2$s"', 'iarf-network' ),
                        $inviter_name,
                        $group_name
                    );
                    $link = bp_loggedin_user_domain() . 'groups/invites/';
                } elseif ( 'member_added_by_admin' === $action ) {
                    $inviter_id = $sec_id;
                    $inviter_name = bp_core_get_user_displayname( $inviter_id );
                    $text = sprintf(
                        /* translators: 1: a person's name. 2: a group's name. */
                        __( '%1$s added you to the group "%2$s"', 'iarf-network' ),
                        $inviter_name,
                        $group_name
                    );
                    $link = $group_link;
                } elseif ( 'roster_reminder' === $action ) {
                    $text = sprintf( __( 'Reminder: You have an upcoming volunteer duty in "%s"', 'iarf-network' ), $group_name );
                    $link = $group_link . 'roster/';
                }
            }
            break;

        // --- ACTIVITY ---
        case 'activity':
            $activity_id = $item_id;
            $user_id = $sec_id; // The person who acted
            $name = bp_core_get_user_displayname( $user_id );
            
            // Default Link: The Activity Permalnk (Redirects to App)
            $link = home_url( '/network/activity/' . $activity_id . '/' );

            if ( 'new_at_mention' === $action ) {
                $text = sprintf(
                    /* translators: 1: a person's name. */
                    __( '%1$s mentioned you in an update', 'iarf-network' ),
                    $name
                );
            } elseif ( 'topic_discussion_invite' === $action ) {
                $activity = new BP_Activity_Activity( $activity_id );
                $group_name = '';
                if ( !empty($activity->id) && $activity->component === 'groups' ) {
                    $group = groups_get_group( [ 'group_id' => $activity->item_id ] );
                    if ( $group ) {
                        $group_name = $group->name;
                    }
                }

                if ( $group_name ) {
                    $text = sprintf(
                        /* translators: 1: a person's name. 2: a group's name. */
                        __( '%1$s invited you to a discussion in "%2$s"', 'iarf-network' ),
                        $name,
                        $group_name
                    );
                } else {
                    $text = sprintf(
                        /* translators: 1: a person's name. */
                        __( '%1$s invited you to a discussion', 'iarf-network' ),
                        $name
                    );
                }
            } elseif ( 'meeting_invite' === $action ) {
                $activity = new BP_Activity_Activity( $activity_id );
                $meeting_id = ! empty( $activity->id )
                    ? (int) bp_activity_get_meta( (int) $activity->id, 'iarf_meeting_id', true )
                    : 0;
                $group = ( ! empty( $activity->id ) && $activity->component === 'groups' )
                    ? groups_get_group( [ 'group_id' => (int) $activity->item_id ] )
                    : null;
                $group_name = $group && ! empty( $group->name ) ? (string) $group->name : '';
                if ( $group && ! empty( $group->slug ) && $meeting_id > 0 ) {
                    $meeting_path = '/network/groups/' . rawurlencode( (string) $group->slug ) . '/meetings/' . $meeting_id;
                    global $wpdb;
                    $meeting_state = $wpdb->get_row( $wpdb->prepare(
                        "SELECT status, scheduling_poll_id FROM {$wpdb->prefix}iarf_group_meetings WHERE id = %d AND group_id = %d LIMIT 1",
                        $meeting_id,
                        (int) $activity->item_id
                    ) );
                    if (
                        $meeting_state
                        && (string) ( $meeting_state->status ?? '' ) === 'polling'
                        && (int) ( $meeting_state->scheduling_poll_id ?? 0 ) > 0
                    ) {
                        $meeting_path .= '/scheduling';
                    }
                    $link = home_url( $meeting_path );
                }
                $text = $group_name
                    ? sprintf(
                        /* translators: 1: a person's name. 2: a group's name. */
                        __( '%1$s invited you to a meeting in "%2$s"', 'iarf-network' ),
                        $name,
                        $group_name
                    )
                    : sprintf(
                        /* translators: 1: a person's name. */
                        __( '%1$s invited you to a meeting', 'iarf-network' ),
                        $name
                    );
            } elseif ( 'new_group_mention' === $action ) {
                $activity = new BP_Activity_Activity( $activity_id );
                if ( !empty($activity->id) && $activity->component === 'groups' ) {
                    $group = groups_get_group( [ 'group_id' => $activity->item_id ] );
                    $group_name = $group->name;
                    $text = sprintf(
                        /* translators: 1: a person's name. 2: a group's name. */
                        __( '%1$s mentioned the group in "%2$s"', 'iarf-network' ),
                        $name,
                        $group_name
                    );
                } else {
                    $text = sprintf(
                        /* translators: 1: a person's name. */
                        __( '%1$s mentioned the group', 'iarf-network' ),
                        $name
                    );
                }
            } elseif ( 'update_reply' === $action ) {
                $text = sprintf(
                    /* translators: 1: a person's name. */
                    __( '%1$s commented on an update', 'iarf-network' ),
                    $name
                );
            } elseif ( 'comment_reply' === $action ) {
                $text = sprintf(
                    /* translators: 1: a person's name. */
                    __( '%1$s replied to a comment', 'iarf-network' ),
                    $name
                );
            } elseif ( 'new_group_update' === $action ) {
                $activity = new BP_Activity_Activity( $activity_id );
                if ( !empty($activity->id) && $activity->component === 'groups' ) {
                    $group = groups_get_group( [ 'group_id' => $activity->item_id ] );
                    $group_name = $group ? $group->name : __( 'Group', 'iarf-network' );
                    if ( $activity->type === 'iarf_cal_new_event' ) {
                        $event_title = '';
                        if ( preg_match( '/event_id=.*?(\d+)/is', (string) $activity->content, $matches ) ) {
                            $event_id = (int) $matches[1];
                            if ( $event_id && class_exists( 'IARF_Cal_Database' ) && method_exists( 'IARF_Cal_Database', 'get_viewable_event' ) ) {
                                $event = IARF_Cal_Database::get_viewable_event( $event_id );
                                if ( $event && ! empty( $event->title ) ) $event_title = sanitize_text_field( $event->title );
                            }
                        }
                        if ( ! empty( $activity->primary_link ) ) $link = $activity->primary_link;
                        $text = $event_title
                            ? sprintf(
                                /* translators: 1: a person's name. 2: an event's title. 3: a group's name. */
                                __( '%1$s posted the event "%2$s" in "%3$s"', 'iarf-network' ),
                                $name,
                                $event_title,
                                $group_name
                            )
                            : sprintf(
                                /* translators: 1: a person's name. 2: a group's name. */
                                __( '%1$s posted a new event in "%2$s"', 'iarf-network' ),
                                $name,
                                $group_name
                            );
                    } elseif ( $activity->type === 'new_group_meeting' ) {
                        $meeting_id = (int) bp_activity_get_meta( $activity_id, 'iarf_meeting_id', true );
                        $group_slug = ( $group && ! empty( $group->slug ) ) ? $group->slug : '';
                        $meeting = function_exists( 'iarf_meetings_get_activity_card_data' ) ? iarf_meetings_get_activity_card_data( $meeting_id ) : null;
                        $meeting_title = ! empty( $meeting['title'] ) ? sanitize_text_field( (string) $meeting['title'] ) : 'meeting';
                        $poll_id = ! empty( $meeting['scheduling_poll_id'] ) ? (int) $meeting['scheduling_poll_id'] : 0;
                        $polling_open = $poll_id > 0 && empty( $meeting['start_at'] );
                        $utc_label = '';
                        if ( ! empty( $meeting['start_at'] ) ) {
                            $ts = strtotime( (string) $meeting['start_at'] );
                            if ( $ts ) $utc_label = gmdate( 'Y-m-d H:i', $ts ) . ' UTC';
                        }
                        if ( $group_slug && $meeting_id ) {
                            $link = home_url( '/network/groups/' . $group_slug . '/meetings/' . $meeting_id );
                        }
                        if ( $polling_open ) {
                            if ( $group_slug && $meeting_id ) {
                                $link = home_url( '/network/groups/' . $group_slug . '/meetings/' . $meeting_id . '/scheduling' );
                            }
                            $text = sprintf(
                                /* translators: 1: a person's name. 2: a meeting's title. 3: a group's name. */
                                __( '%1$s opened a scheduling poll for "%2$s" in "%3$s"', 'iarf-network' ),
                                $name,
                                $meeting_title,
                                $group_name
                            );
                        } elseif ( $utc_label ) {
                            $text = sprintf(
                                /* translators: 1: a person's name. 2: a meeting's title. 3: a group's name. 4: the date and time with its zone, such as 2026-12-31 18:00 UTC. */
                                __( '%1$s scheduled "%2$s" in "%3$s" [%4$s]', 'iarf-network' ),
                                $name,
                                $meeting_title,
                                $group_name,
                                $utc_label
                            );
                        } else {
                            $text = sprintf(
                                /* translators: 1: a person's name. 2: a meeting's title. 3: a group's name. */
                                __( '%1$s created "%2$s" in "%3$s"', 'iarf-network' ),
                                $name,
                                $meeting_title,
                                $group_name
                            );
                        }
                    } elseif ( $activity->type === 'activity_share' ) {
                        $text = sprintf(
                            /* translators: 1: a person's name. 2: a group's name. */
                            __( '%1$s shared a post in "%2$s"', 'iarf-network' ),
                            $name,
                            $group_name
                        );
                    } else {
                        $text = sprintf(
                            /* translators: 1: a person's name. 2: a group's name. */
                            __( '%1$s posted in "%2$s"', 'iarf-network' ),
                            $name,
                            $group_name
                        );
                    }
                } else {
                    $text = sprintf(
                        /* translators: 1: a person's name. */
                        __( '%1$s posted an update', 'iarf-network' ),
                        $name
                    );
                }
            }
            elseif ( 'scheduling_poll_response' === $action ) {
                $snapshot = class_exists( 'IARF_Scheduling_Poll_Notification_Service' )
                    ? IARF_Scheduling_Poll_Notification_Service::notification_snapshot( $activity_id )
                    : null;
                if ( $snapshot ) {
                    $text = IARF_Scheduling_Poll_Notification_Service::event_text( $snapshot );
                    $link = ! empty( $snapshot['link'] ) ? (string) $snapshot['link'] : home_url( '/network/' );
                }
            }
            // --- NEW: COURSE UPDATE HANDLER ---
            elseif ( 'new_course_update' === $action || 'course_announcement' === $action ) {
                global $wpdb;
                $course_name = "Class";
                $course_id = 0;

                // Match complete course tags, not arbitrary text containing course-N.
                $course_id = iarf_activity_course_id_from_tags( bp_activity_get_meta( $activity_id, 'iarf_activity_tags', true ) );

                // 2. Fetch Course Title
                if ( $course_id ) {
                    $c_title = $wpdb->get_var( $wpdb->prepare("SELECT title FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id) );
                    if ($c_title) $course_name = $c_title;
                    
                    // Update Link to point directly to Course Discussion
                    $link = IARF_LMS_Permalink_Service::course_url( $course_id, 'discussion' );
                }

                $activity = new BP_Activity_Activity( $activity_id );
                if ( 'activity_share' === (string) ( $activity->type ?? '' ) ) {
                    $text = sprintf(
                            /* translators: 1: a person's name. 2: a course's name. */
                            __( '%1$s shared to a course: "%2$s"', 'iarf-network' ),
                            $name,
                            $course_name
                        );
                } elseif ( 'course_announcement' === $action ) {
                    $text = sprintf(
                            /* translators: 1: a person's name. 2: a course's name. */
                            __( '%1$s posted an announcement in "%2$s"', 'iarf-network' ),
                            $name,
                            $course_name
                        );
                } else {
                    $text = sprintf(
                            /* translators: 1: a person's name. 2: a course's name. */
                            __( '%1$s posted in "%2$s"', 'iarf-network' ),
                            $name,
                            $course_name
                        );
                }
            }
            // --- NEW FIX FOR LIKES ---
            elseif ( 'new_like' === $action ) {
                // Check if it was a comment or a main post
                $activity = new BP_Activity_Activity( $activity_id );
                if ( ! empty( $activity->id ) ) {
                    if ( $activity->type === 'activity_comment' ) {
                        $text = sprintf(
                            /* translators: 1: a person's name. */
                            __( '%1$s liked your comment', 'iarf-network' ),
                            $name
                        );
                    } else {
                        // Optional: Check if it was a group post
                        if ( $activity->component === 'groups' ) {
                            $group = groups_get_group( [ 'group_id' => $activity->item_id ] );
                            if ( $group ) {
                                $text = sprintf(
                                    /* translators: 1: a person's name. 2: a group's name. */
                                    __( '%1$s liked your post in "%2$s"', 'iarf-network' ),
                                    $name,
                                    $group->name
                                );
                            } else {
                                $text = sprintf(
                                    /* translators: 1: a person's name. */
                                    __( '%1$s liked your post', 'iarf-network' ),
                                    $name
                                );
                            }
                        } else {
                            $text = sprintf(
                                /* translators: 1: a person's name. */
                                __( '%1$s liked your post', 'iarf-network' ),
                                $name
                            );
                        }
                    }
                } else {
                    $text = sprintf(
                        /* translators: 1: a person's name. */
                        __( '%1$s liked your post', 'iarf-network' ),
                        $name
                    );
                }
            }
            elseif ( 'post_shared' === $action ) {
                $activity = new BP_Activity_Activity( $item_id );
                if ( empty( $activity->id ) ) {
                    $text = __( 'Your post was shared', 'iarf-network' );
                } else {
                    $sharer_name = bp_core_get_user_displayname( $activity->user_id );
                    if ( iarf_activity_share_course_id( $activity ) ) {
                        $text = sprintf(
                            /* translators: 1: a person's name. */
                            __( '%1$s shared your post to a course', 'iarf-network' ),
                            $sharer_name
                        );
                    } elseif ( $activity->component === 'groups' && ! empty( $activity->item_id ) ) {
                        $group = groups_get_group( [ 'group_id' => $activity->item_id ] );
                        $text = $group
                            ? sprintf(
                                /* translators: 1: a person's name. 2: a group's name. */
                                __( '%1$s shared your post to "%2$s"', 'iarf-network' ),
                                $sharer_name,
                                $group->name
                            )
                            : sprintf(
                                /* translators: 1: a person's name. */
                                __( '%1$s shared your post', 'iarf-network' ),
                                $sharer_name
                            );
                    } else {
                        $text = sprintf(
                            /* translators: 1: a person's name. */
                            __( '%1$s shared your post to their profile', 'iarf-network' ),
                            $sharer_name
                        );
                    }
                }
                $link = home_url( '/network/activity/' . $item_id . '/' );
            }
            elseif ( 'subscribed_discussion' === $action ) {
                $activity = new BP_Activity_Activity( $activity_id );
                $text = 'activity_share' === (string) ( $activity->type ?? '' )
                    ? sprintf(
                        /* translators: 1: a person's name. */
                        __( '%1$s shared a post', 'iarf-network' ),
                        $name
                    )
                    : sprintf(
                        /* translators: 1: a person's name. */
                        __( '%1$s posted an update', 'iarf-network' ),
                        $name
                    );
            }
            break;

        // --- LMS SYSTEM ALERTS ---
        case 'lms':
            if ( 'course_update' === $action ) {
                // $item_id is course_id here
                global $wpdb;
                $course_name = $wpdb->get_var( $wpdb->prepare("SELECT title FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $item_id) );
                $text = sprintf(
                    /* translators: 1: a course's name. */
                    __( 'Updates available in "%1$s"', 'iarf-network' ),
                    $course_name
                );
                $link = IARF_LMS_Permalink_Service::course_url( $item_id );
            } elseif ( 'course_added' === $action ) {
                $course = IARF_LMS_Access_Policy::course( $item_id );
                /* translators: %s: course title. */
                $text = sprintf( __( 'You have been added to "%s"', 'iarf-network' ), $course ? $course->title : '' );
                $link = IARF_LMS_Permalink_Service::course_url( $item_id );
            } elseif ( str_starts_with( (string) $action, 'coursework_' ) ) {
                return IARF_LMS_Course_Work_Notice_Text::bell( (string) $action, (int) $item_id, (int) $sec_id ) ?? false;
            } elseif ( 'publication_failed' === $action ) {
                global $wpdb;
                $course = $wpdb->get_row( $wpdb->prepare( "SELECT id,slug,title FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $item_id ) );
                if ( $course ) {
                    /* translators: %s: course title. */
                    $text = sprintf( __( 'Publishing "%s" did not finish', 'iarf-network' ), $course->title );
                    $link = IARF_LMS_Publication_Notices::course_editor_url( $course );
                } else {
                    $text = __( 'A publication did not finish', 'iarf-network' );
                    $link = IARF_LMS_Permalink_Service::course_url( $item_id );
                }
            } elseif ( 'course_reminder' === $action || 'course_reminder_hour_before' === $action ) {
                $link = IARF_LMS_Permalink_Service::course_url( $item_id, 'content' );

                global $wpdb;
                // Fetch Session Title
                $session_title = $wpdb->get_var( $wpdb->prepare("SELECT title FROM {$wpdb->prefix}iarf_lms_syllabus WHERE id = %d", $sec_id) );
                // Fetch Course Title
                $course_title = $wpdb->get_var( $wpdb->prepare("SELECT title FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $item_id) );

                if ( 'course_reminder_hour_before' === $action ) {
                    // A separate action so this item is distinguishable from the
                    // 24-hour reminder in the member's notifications.
                    if ( $session_title && $course_title ) {
                        /* translators: 1: session title, 2: course title. */
                        $text = sprintf( __( 'Session starting soon: "%1$s" in "%2$s"', 'iarf-network' ), $session_title, $course_title );
                    } else {
                        $text = __( 'Course session starting soon', 'iarf-network' );
                    }
                } elseif ( $session_title && $course_title ) {
                    // The reminder can go out later than 24 hours before (a member who
                    // enrols the evening before), and this text is built whenever it is
                    // read, so it makes no claim about time. The email and push give it.
                    /* translators: 1: session title, 2: course title. */
                    $text = sprintf( __( 'Session reminder: "%1$s" in "%2$s"', 'iarf-network' ), $session_title, $course_title );
                } else {
                    $text = __( 'Course session reminder', 'iarf-network' );
                }
            }
            break;

        // --- MESSAGES ---
        case 'messages':
            if ( 'new_message' === $action ) {
                $sender_id = $sec_id;
                $name = bp_core_get_user_displayname( $sender_id );
                $text = sprintf(
                    /* translators: 1: a person's name. */
                    __( '%1$s sent you a new private message', 'iarf-network' ),
                    $name
                );
                
                // Get thread ID for direct link
                $thread_id = 0;
                if ( class_exists( 'BP_Messages_Message' ) ) {
                    $msg = new BP_Messages_Message( $item_id );
                    if ( !empty($msg->thread_id) ) {
                        $thread_id = $msg->thread_id;
                    }
                }

                if ( $thread_id ) {
                    $link = home_url( '/network/messages/?thread_id=' . $thread_id );
                } else {
                    $link = home_url( '/network/messages/' );
                }
            }
            break;
    }

    if ( ! empty( $text ) ) {
        return [ 'text' => $text, 'link' => $link ];
    }
    
    return false;
}

/**
 * The sentence and link of a notification for the person reading it, in that person's language. A mail
 * that is already being written in its recipient's language keeps that language.
 */
function iarf_format_notification_for_reader( $component, $action, $item_id, $sec_id, $notification_id = 0 ) {
    $reader_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
    if ( $reader_id <= 0 || ! class_exists( 'IARF_Mail_Locale' ) || IARF_Mail_Locale::in_mail_switch() ) {
        return iarf_format_notification_manual( $component, $action, $item_id, $sec_id, $notification_id );
    }

    return IARF_Mail_Locale::in_locale(
        $reader_id,
        static fn() => iarf_format_notification_manual( $component, $action, $item_id, $sec_id, $notification_id )
    );
}

/** Format private-meeting invitations for BuddyPress' native notification UI. */
function iarf_format_personal_meeting_bp_notification( $action, $item_id, $secondary_item_id, $total_items, $format, $component_action, $component_name, $notification_id = 0 ) {
    unset( $total_items );
    if ( 'members' !== $component_name || ! in_array( $component_action, [ 'personal_meeting_invited', 'personal_meeting_moved', 'personal_meeting_cancelled' ], true ) ) return $action;
    $formatted = iarf_format_notification_for_reader( $component_name, $component_action, $item_id, $secondary_item_id, (int) $notification_id );
    if ( ! is_array( $formatted ) || empty( $formatted['text'] ) ) return $action;
    if ( 'string' === $format ) {
        return sprintf( '<a href="%1$s">%2$s</a>', esc_url( $formatted['link'] ), esc_html( $formatted['text'] ) );
    }
    return $formatted;
}
add_filter( 'bp_notifications_get_notifications_for_user', 'iarf_format_personal_meeting_bp_notification', 10, 8 );

function iarf_format_group_meeting_reminder_bp_notification( $action, $item_id, $secondary_item_id, $total_items, $format, $component_action, $component_name, $notification_id = 0 ) {
    if ( 'groups' !== $component_name || 'meeting_reminder' !== $component_action ) return $action;
    $formatted = iarf_format_notification_for_reader( $component_name, $component_action, $item_id, $secondary_item_id );
    if ( ! is_array( $formatted ) ) return $action;
    return 'string' === $format ? sprintf( '<a href="%1$s">%2$s</a>', esc_url( $formatted['link'] ), esc_html( $formatted['text'] ) ) : $formatted;
}
add_filter( 'bp_notifications_get_notifications_for_user', 'iarf_format_group_meeting_reminder_bp_notification', 10, 8 );

// Translation work notices are formatted only through the manual
// formatter above (via REST enrichment): the members component registers
// its own notification callback, so a
// bp_notifications_get_notifications_for_user filter for members is never
// applied and would be dead code here.
