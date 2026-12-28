<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__, 5 ) . '/notifications/calendar-time.php';
require_once dirname( __DIR__, 5 ) . '/lms/services/class-publication-notification-policy.php';
require_once dirname( __DIR__, 5 ) . '/notifications/class-mail-locale.php';
require_once dirname( __DIR__, 5 ) . '/plain-text.php';

/** notification delivery and reminder orchestration. */
trait IARF_Cal_Notification_Reminders_Trait {
    private static function calendar_brand_name() {
        if ( class_exists( 'IARF_Email_Brand' ) && method_exists( 'IARF_Email_Brand', 'organisation_name' ) ) {
            $name = trim( (string) IARF_Email_Brand::organisation_name() );
            if ( '' !== $name ) return $name;
        }
        $name = function_exists( 'get_bloginfo' ) ? trim( (string) get_bloginfo( 'name' ) ) : '';
        return '' !== $name ? $name : 'Network';
    }

    private static function deliver_calendar_email($stream, $to, $subject, $html, $plain_text, $recipient_user_id = 0, $metadata = array()) {
        if ( ! class_exists( 'IARF_Email_Delivery_Service' ) || ! class_exists( 'IARF_Outbound_Email' ) ) return false;
        $metadata = is_array( $metadata ) ? $metadata : array();
        $metadata['calendar_email'] = true;
        $email = new IARF_Outbound_Email( array(
            'stream' => $stream,
            'to' => $to,
            'subject' => $subject,
            'html' => $html,
            'plain_text' => $plain_text,
            'recipient_user_id' => (int) $recipient_user_id,
            'metadata' => $metadata,
        ) );
        return IARF_Email_Delivery_Service::dispatch( $email );
    }

    public static function send_new_event_notifications($event, $after_subscription_id = 0, $limit = 0) {
        $page = array('last' => (int) $after_subscription_id, 'count' => 0, 'more' => false);
        if (!$event) {
            return $page;
        }
        if ( 'suppress' === IARF_LMS_Publication_Notification_Policy::for_event( $event )['announcements'] ) return $page;
        if (get_option('iarf_cal_notifications_disabled', 0)) {
            return $page;
        }

        // Don't send notifications to general subscribers for private group events.
        // Group notifications are handled separately.
        if (!empty($event->working_group_id)) {
            return $page;
        }

        $all_sessions = array();
        $is_parent_event = $event->event_type === 'parent';
        $event_title_for_email = $event->title;
        $event_description_for_email = $event->description;

        if ($is_parent_event) {
            $all_sessions = self::announcement_sessions($event);
        }

        $subscribers = IARF_Cal_Database::get_subscribers_for_event($event, (int) $after_subscription_id, (int) $limit);
        if (false === $subscribers) {
            error_log('Calendar: the announcement recipients could not be read.');
            $page['error'] = true;
            return $page;
        }
        $page['more'] = $limit > 0 && count($subscribers) >= $limit;

        if (empty($subscribers)) {
            return $page;
        }

        $event_url = self::get_event_url($event);

        foreach ($subscribers as $subscriber) {
            $page['last'] = (int) $subscriber->id;
            $recipient = IARF_Cal_Database::calendar_mail_recipient($subscriber->user_id ?? 0, $subscriber->email);
            if (null === $recipient || !IARF_Cal_Database::user_can_view_event($event, (int) $recipient['user_id'])) {
                continue;
            }
            $handled = self::deliver_announcement_once(
                (int) $event->id,
                (int) $recipient['user_id'],
                function () use ($event, $subscriber, $recipient, $all_sessions, $event_url, $event_title_for_email, $event_description_for_email) {
                    // The mail is written in the recipient's language, so its words and its dates follow that language.
                    return IARF_Mail_Locale::in_locale(
                        (int) $recipient['user_id'],
                        static function () use ($event, $subscriber, $recipient, $all_sessions, $event_url, $event_title_for_email, $event_description_for_email) {
                            $unsubscribe_token = IARF_Cal_Database::issue_unsubscribe_token('publication', (int) ($subscriber->id ?? 0));
                            $unsubscribe_url = self::get_unsubscribe_url($recipient['email'], $unsubscribe_token);
                            $subject = sprintf( /* translators: 1: site name, 2: event title. */ __('New %1$s event: %2$s', 'iarf-network'), self::calendar_brand_name(), $event_title_for_email );

                            // Prepare data for the templates
                            $event_description_plain = iarf_plain_text(self::truncate_text($event_description_for_email, 300), false);

                            // Format date based on subscriber's timezone preference
                            $subscriber_timezone = !empty($subscriber->timezone) ? $subscriber->timezone : 'UTC';
                            $event_timezone = !empty($event->event_timezone) ? $event->event_timezone : 'UTC';
                            $formatted_date = self::format_date_for_timezone($event->start_date, $subscriber_timezone, $event_timezone, self::is_all_day_event($event), (int) $recipient['user_id']);

                            // Plain text part
                            $message_text  = __('Dear event subscriber,', 'iarf-network') . "\n\n";
                            $message_text .= __('A new event has been posted in a category you are subscribed to.', 'iarf-network') . "\n\n";
                            $message_text .= __('Event:', 'iarf-network') . ' ' . $event_title_for_email . "\n";

                            if (!empty($all_sessions)) {
                                $message_text .= __('This event has multiple sessions:', 'iarf-network') . "\n";
                                foreach ($all_sessions as $session) {
                                    $session_formatted_date = self::format_date_for_timezone($session->start_date, $subscriber_timezone, $event_timezone, self::is_all_day_event($session), (int) $recipient['user_id']);
                                    $message_text .= '- ' . $session->title . ': ' . $session_formatted_date . "\n";
                                }
                                $message_text .= "\n";
                            } else {
                                $message_text .= __('Date:', 'iarf-network') . ' ' . $formatted_date . "\n\n";
                            }

                            $message_text .= __('Description:', 'iarf-network') . "\n" . $event_description_plain . "\n\n";
                            $message_text .= __('View the full event details here:', 'iarf-network') . "\n" . $event_url . "\n\n";
                            $message_text .= "-------------------------------------\n";
                            $message_text .= __('To unsubscribe from all future event notifications, click here:', 'iarf-network') . "\n";
                            $message_text .= $unsubscribe_url . "\n";

                            // Create HTML part to be used as the main body of the email.
                            $message_html = self::get_html_email_template(
                                $event_title_for_email,
                                $formatted_date,
                                $event_description_plain,
                                $event_url,
                                $unsubscribe_url,
                                $all_sessions,
                                $subscriber_timezone,
                                $event_timezone,
                                (int) $recipient['user_id']
                            );

                            return self::deliver_calendar_email(
                                'calendar_subscription',
                                $recipient['email'],
                                $subject,
                                $message_html,
                                $message_text,
                                $recipient['user_id'],
                                array( 'legacy_subscription' => true, 'legacy_unsubscribe_url' => $unsubscribe_url )
                            );
                        }
                    );
                }
            );
            if ($handled) {
                ++$page['count'];
            }
        }
        return $page;
    }

    public static function send_new_group_event_notification($event, $after_user_id = 0, $limit = 0) {
        $page = array('last' => (int) $after_user_id, 'count' => 0, 'more' => false);
        if (!$event || empty($event->working_group_id)) {
            return $page;
        }
        if ( 'suppress' === IARF_LMS_Publication_Notification_Policy::for_event( $event )['announcements'] ) return $page;
        if (get_option('iarf_cal_notifications_disabled', 0)) {
            return $page;
        }

        $group = groups_get_group(array('group_id' => $event->working_group_id));
        if (!$group) {
            return $page;
        }

        $all_sessions = array();
        $is_session_group = !empty($event->recurrence_id) && empty($event->recurrence_type);
        $event_title_for_email = $event->title;
        $event_description_for_email = $event->description;

        if ($is_session_group) {
            $all_sessions = IARF_Cal_Database::get_events_with_categories(array(
                'status' => 'approved',
                'upcoming' => null, // all
                'recurrence_id' => $event->recurrence_id
            ));

            if (!empty($all_sessions)) {
                $first_session = $all_sessions[0];
                $title_parts = explode(': ', $first_session->title, 2);
                $event_title_for_email = $title_parts[0];
                $event_description_for_email = $first_session->description;
            }
        } elseif ('parent' === $event->event_type) {
            $all_sessions = self::announcement_sessions($event);
        }

        $member_ids = IARF_Cal_Database::get_group_member_ids_after((int) $event->working_group_id, (int) $after_user_id, (int) $limit);
        if (false === $member_ids) {
            error_log('Calendar: the group members for an announcement could not be read.');
            $page['error'] = true;
            return $page;
        }
        $page['more'] = $limit > 0 && count($member_ids) >= $limit;
        if (empty($member_ids)) {
            return $page;
        }

        $event_url = self::get_event_url($event);
        $group_url = bp_get_group_url($group);

        foreach ($member_ids as $user_id) {
            $page['last'] = (int) $user_id;
            $user = get_userdata((int) $user_id);
            if (!$user) continue;
            if (!IARF_Cal_Database::user_can_view_event($event, (int) $user->ID)) continue;

            // Group-event announcements are activity mail. Preserve the
            // group-member audience, but honour the member/group email
            // ceiling before doing any rendering or central dispatch.
            if (
                function_exists('iarf_notification_channel_is_enabled')
                && !iarf_notification_channel_is_enabled(
                    (int) $user->ID,
                    'email',
                    (int) $event->working_group_id,
                    'activity'
                )
            ) {
                continue;
            }

            $handled = self::deliver_announcement_once(
                (int) $event->id,
                (int) $user->ID,
                function () use ($event, $user, $group, $all_sessions, $event_url, $group_url, $event_title_for_email, $event_description_for_email) {
                    // The mail is written in the member's language, so its words and its dates follow that language.
                    return IARF_Mail_Locale::in_locale(
                        (int) $user->ID,
                        static function () use ($event, $user, $group, $all_sessions, $event_url, $group_url, $event_title_for_email, $event_description_for_email) {
                            $subject = sprintf( /* translators: 1: group name, 2: event title. */ __('New event in %1$s: %2$s', 'iarf-network'), $group->name, $event_title_for_email );
                            $user_timezone_pref = 'UTC'; // Members read times in their own calendar zone, which the user id selects.
                            $event_timezone = !empty($event->event_timezone) ? $event->event_timezone : 'UTC';
                            $formatted_date = self::format_date_for_timezone($event->start_date, $user_timezone_pref, $event_timezone, self::is_all_day_event($event), (int) $user->ID);

                            $plain_text_desc = iarf_plain_text(self::truncate_text($event_description_for_email, 300), false);

                            $message_text  = sprintf( /* translators: %s: the member's display name. */ __('Dear %s,', 'iarf-network'), $user->display_name ) . "\n\n";
                            $message_text .= sprintf( /* translators: %s: group name, in single quotes. */ __("A new event has been posted in your group '%s':", 'iarf-network'), $group->name ) . "\n\n";

                            if (!empty($all_sessions)) {
                                $message_text .= __('This event has multiple sessions:', 'iarf-network') . "\n";
                                foreach ($all_sessions as $session) {
                                    $session_formatted_date = self::format_date_for_timezone($session->start_date, $user_timezone_pref, $event_timezone, self::is_all_day_event($session), (int) $user->ID);
                                    $title_parts = explode(': ', $session->title, 2);
                                    $session_title = count($title_parts) > 1 ? $title_parts[1] : $title_parts[0];
                                    $message_text .= '- ' . $session_title . ': ' . $session_formatted_date . "\n";
                                }
                                $message_text .= "\n";
                            } elseif (!empty($event->recurrence_id)) { // This is for recurring, not session groups
                                $message_text .= __('This is the first occurrence of a recurring event.', 'iarf-network') . "\n\n";
                                $message_text .= __('Event:', 'iarf-network') . ' ' . $event_title_for_email . "\n";
                                $message_text .= __('Date:', 'iarf-network') . ' ' . $formatted_date . "\n\n";
                            } else {
                                $message_text .= __('Event:', 'iarf-network') . ' ' . $event_title_for_email . "\n";
                                $message_text .= __('Date:', 'iarf-network') . ' ' . $formatted_date . "\n\n";
                            }

                            $message_text .= __('Description:', 'iarf-network') . "\n" . $plain_text_desc . "\n\n";
                            $message_text .= __('View the full event details here:', 'iarf-network') . "\n" . $event_url . "\n\n";
                            $message_text .= __('View the group page:', 'iarf-network') . "\n" . $group_url . "\n\n";

                            $message_html = self::get_html_group_notification_template(
                                $event, // Pass original event object for links etc.
                                $event_title_for_email,
                                $formatted_date,
                                $plain_text_desc,
                                $event_url,
                                $group->name,
                                $group_url,
                                $all_sessions,
                                $user_timezone_pref,
                                $event_timezone,
                                (int) $user->ID
                            );

                            return self::deliver_calendar_email(
                                // Group membership, not a category/organiser publication
                                // criterion, determines this audience. Keep it on the
                                // activity stream so Calendar subscription controls do not
                                // unexpectedly suppress group announcements.
                                'activity',
                                $user->user_email,
                                $subject,
                                $message_html,
                                $message_text,
                                $user->ID,
                                array( 'legacy_group_membership' => true )
                            );
                        }
                    );
                }
            );
            if ($handled) {
                ++$page['count'];
            }
        }
        return $page;
    }

    public static function get_unsubscribe_url($email, $token) {
        if (!self::is_valid_calendar_unsubscribe_token($token)) {
            return '';
        }

        return add_query_arg(array(
            'iarf_cal_action' => 'unsubscribe',
            'token' => $token,
        ), home_url('/'));
    }

    public static function get_unsubscribe_reminders_url($email, $token) {
        if (!self::is_valid_calendar_unsubscribe_token($token)) {
            return '';
        }

        return add_query_arg(array(
            'iarf_cal_action' => 'unsubscribe_reminders',
            'token' => $token,
        ), home_url('/'));
    }

    private static function is_valid_calendar_unsubscribe_token($token) {
        if (class_exists('IARF_Cal_Database') && method_exists('IARF_Cal_Database', 'is_valid_unsubscribe_token')) {
            return IARF_Cal_Database::is_valid_unsubscribe_token($token);
        }

        return 1 === preg_match('/\A[A-Za-z0-9_-]{32,64}\z/D', (string) $token);
    }

    /**
     * For a multi-session event, determines the best session for a user in a given timezone.
     * The "best" session is one that falls between 8 AM and 9 PM in the user's timezone.
     * If multiple are convenient, the one closest to 8 AM is chosen.
     * If none are convenient, the one with a start time closest to 8 AM is chosen.
     *
     * @param object $parent_event The parent event object.
     * @param string $target_timezone_str The IANA timezone string for the user.
     * @return object The chosen session event object, or the parent event as a fallback.
     */
    public static function get_best_session_for_timezone($parent_event, $target_timezone_str) {
        global $wpdb;
        $events_table = $wpdb->prefix . 'iarf_cal_events';

        $sessions = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $events_table WHERE parent_id = %d AND event_type = 'session' ORDER BY start_date ASC",
            $parent_event->id
        ));

        if (empty($sessions)) {
            return $parent_event; // Fallback to parent if no sessions found
        }

        $sessions = array_values(array_filter($sessions, function($session) {
            return !empty($session->start_date);
        }));

        if (empty($sessions)) {
            return $parent_event;
        }

        // If no timezone is provided or it's invalid, return the first session.
        try {
            $target_tz = new DateTimeZone($target_timezone_str);
        } catch (Exception $e) {
            return $sessions[0];
        }

        $convenient_sessions = [];
        $other_sessions = [];
        $convenience_start_hour = 8;  // 8 AM
        $convenience_end_hour = 21; // 9 PM

        foreach ($sessions as $session) {
            $start_utc = new DateTime($session->start_date, new DateTimeZone('UTC'));
            $start_local = clone $start_utc;
            $start_local->setTimezone($target_tz);

            $hour = (int) $start_local->format('H');

            if ($hour >= $convenience_start_hour && $hour < $convenience_end_hour) {
                // This session is in a convenient time slot.
                $convenient_sessions[] = $session;
            } else {
                // This session is outside the convenient time slot.
                $other_sessions[] = $session;
            }
        }

        if (!empty($convenient_sessions)) {
            // If there's only one convenient session, use it.
            if (count($convenient_sessions) === 1) {
                return $convenient_sessions[0];
            }
            // If multiple are convenient, pick the one closest to 8 AM.
            // This will be the one with the earliest hour.
            usort($convenient_sessions, function($a, $b) use ($target_tz) {
                $a_local = new DateTime($a->start_date, new DateTimeZone('UTC'));
                $a_local->setTimezone($target_tz);
                $b_local = new DateTime($b->start_date, new DateTimeZone('UTC'));
                $b_local->setTimezone($target_tz);
                return (int)$a_local->format('H') <=> (int)$b_local->format('H');
            });
            return $convenient_sessions[0];
        }

        // If no sessions are convenient, find the one closest to 8 AM.
        if (!empty($other_sessions)) {
            usort($other_sessions, function($a, $b) use ($target_tz, $convenience_start_hour) {
                $a_local = new DateTime($a->start_date, new DateTimeZone('UTC'));
                $a_local->setTimezone($target_tz);
                $b_local = new DateTime($b->start_date, new DateTimeZone('UTC'));
                $b_local->setTimezone($target_tz);

                $a_hour = (int)$a_local->format('H');
                $b_hour = (int)$b_local->format('H');

                // Calculate distance from 8 AM, wrapping around the 24-hour clock
                $a_dist = min(abs($a_hour - $convenience_start_hour), 24 - abs($a_hour - $convenience_start_hour));
                $b_dist = min(abs($b_hour - $convenience_start_hour), 24 - abs($b_hour - $convenience_start_hour));

                return $a_dist <=> $b_dist;
            });
            return $other_sessions[0];
        }

        // Final fallback to first chronological session if something went wrong
        return $sessions[0];
    }

    public static function create_reminders_for_event($event, $request_policy = null) {
        if (!$event) {
            return 0;
        }
        $policy = is_array( $request_policy ) ? $request_policy : IARF_LMS_Publication_Notification_Policy::for_event( $event );
        if ( 'suppress' === $policy['reminders'] ) return 0;
        if (get_option('iarf_cal_notifications_disabled', 0)) {
            return 0;
        }

        // Don't create automatic reminders for private group events.
        // Group reminders can be sent manually by a group admin.
        if (!empty($event->working_group_id)) {
            return 0;
        }

        $reminder_subscriptions = IARF_Cal_Database::get_reminder_subscriptions_for_event($event);

        if (empty($reminder_subscriptions)) {
            return 0;
        }

        $queued = 0;
        $restricted = !empty(trim((string) ($event->allowed_users ?? '')));
        foreach ($reminder_subscriptions as $subscription) {
            // A reminder for a restricted event is queued only for a subscriber who may see it, and it is checked again when it is sent.
            if ($restricted && !IARF_Cal_Database::user_can_view_event($event, (int) ($subscription->user_id ?? 0))) {
                continue;
            }
            $event_for_reminder = $event;
            if ($event->event_type === 'parent') {
                $user_timezone = $subscription->timezone;
                if ($user_timezone === 'event_local') {
                    $user_timezone = $event->event_timezone ?: 'UTC';
                }
                $event_for_reminder = self::get_best_session_for_timezone($event, $user_timezone);
            }

            try {
                if (empty($event_for_reminder->start_date)) {
                    continue;
                }

                $event_start_date = new DateTime($event_for_reminder->start_date, new DateTimeZone('UTC'));

                $remind_before_minutes = (int) $subscription->remind_before;
                if ($remind_before_minutes <= 0) continue;

                $notify_at_str = IARF_Cal_Database::reminder_notify_at($event_start_date->format('Y-m-d H:i:s'), $remind_before_minutes);

                // Don't set reminder if it's already in the past
                if (strtotime($notify_at_str . ' UTC') < time()) {
                    continue;
                }

                // Note: The notification is associated with the specific session ID now
                $saved = IARF_Cal_Database::add_notification(
                    $event_for_reminder->id,
                    $subscription->email,
                    $subscription->user_id,
                    $notify_at_str,
                    'individual',
                    $remind_before_minutes,
                    true
                );
                if ( false !== $saved ) ++$queued;

            } catch (Exception $e) {
                // Keep this diagnostic bounded: subscriber identity and raw
                // exception text must never enter logs.
                $event_id = !empty($event_for_reminder->id) ? (int) $event_for_reminder->id : 0;
                error_log('Calendar: reminder scheduling failed (reminder_schedule_failed)' . ($event_id > 0 ? ' event=' . $event_id : ''));
            }
        }
        return $queued;
    }

    /**
     * Start the announcements of an approved event. Each kind keeps its cursor in an option of its own, which the batch
     * job moves on a page at a time. A large audience therefore goes out through the queue in batches and resumes after
     * an interrupted run, and one event's run never rewrites another event's state.
     *
     * @param object        $event Event row.
     * @param string[]|null $kinds Kinds to start; null starts each kind that applies to the event.
     * @return string[] The kinds started.
     */
    public static function start_event_announcements($event, $kinds = null) {
        if (!$event || 'approved' !== (string) ($event->status ?? '') || get_option('iarf_cal_notifications_disabled', 0)) {
            return array();
        }
        if ('suppress' === IARF_LMS_Publication_Notification_Policy::for_event($event)['announcements']) {
            return array();
        }
        $applicable = array();
        // A restricted event is announced to the subscribers who may see it; each recipient is checked again when its mail goes.
        if (!empty($event->working_group_id)) {
            $applicable[] = 'group';
        } else {
            $applicable[] = 'category';
        }
        $started = null === $kinds ? $applicable : array_values(array_intersect($applicable, (array) $kinds));
        foreach ($started as $kind) {
            update_option(self::announcement_option((int) $event->id, $kind), array('cursor' => 0, 'updated' => time()), false);
            self::schedule_announcement_batch((int) $event->id, $kind);
        }
        return $started;
    }

    /**
     * Send the next page of one announcement and queue the following page while recipients remain.
     *
     * @param int    $event_id Event ID.
     * @param string $kind     category or group.
     * @param int    $limit    Recipients per page.
     * @return string idle when nothing is pending, stopped when the event no longer qualifies, failed when a page
     *                could not be read, continued when another page is queued, or done.
     */
    public static function run_announcement_batch($event_id, $kind, $limit = 50) {
        $event_id = (int) $event_id;
        $kind = (string) $kind;
        $option = self::announcement_option($event_id, $kind);
        $state = get_option($option, false);
        if (!is_array($state)) {
            return 'idle';
        }
        $event = IARF_Cal_Database::get_event($event_id);
        if (!$event || 'approved' !== (string) ($event->status ?? '') || get_option('iarf_cal_notifications_disabled', 0)
            || 'suppress' === IARF_LMS_Publication_Notification_Policy::for_event($event)['announcements']) {
            delete_option($option);
            return 'stopped';
        }
        $page = 'group' === $kind
            ? self::send_new_group_event_notification($event, (int) ($state['cursor'] ?? 0), $limit)
            : self::send_new_event_notifications($event, (int) ($state['cursor'] ?? 0), $limit);
        if (!empty($page['error'])) {
            return 'failed';
        }
        if ($page['more']) {
            update_option($option, array('cursor' => (int) $page['last'], 'updated' => time()), false);
            self::schedule_announcement_batch($event_id, $kind);
            return 'continued';
        }
        delete_option($option);
        return 'done';
    }

    /** Queue again any announcement whose page has not moved for fifteen minutes, such as one whose run was lost. */
    public static function resume_stalled_announcements() {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, option_value FROM $wpdb->options WHERE option_name LIKE %s",
            'iarf_cal_announcement_%'
        ));
        if (!is_array($rows)) {
            return;
        }
        foreach ($rows as $row) {
            if (!preg_match('/^iarf_cal_announcement_(\d+)_(category|group)$/', (string) $row->option_name, $match)) {
                continue;
            }
            $state = maybe_unserialize($row->option_value);
            if (!is_array($state) || time() - (int) ($state['updated'] ?? 0) < 15 * 60) {
                continue;
            }
            self::schedule_announcement_batch((int) $match[1], $match[2]);
            update_option($row->option_name, array('cursor' => (int) ($state['cursor'] ?? 0), 'updated' => time()), false);
        }
    }

    /** Remove the announcement state of an event that is being deleted. */
    public static function forget_event_announcements($event_id) {
        foreach (array('category', 'group') as $kind) {
            delete_option(self::announcement_option((int) $event_id, $kind));
        }
    }

    private static function announcement_option($event_id, $kind) {
        return 'iarf_cal_announcement_' . (int) $event_id . '_' . ('group' === $kind ? 'group' : 'category');
    }

    private static function schedule_announcement_batch($event_id, $kind) {
        $args = array((int) $event_id, (string) $kind);
        if (function_exists('iarf_notification_schedule_action')) {
            iarf_notification_schedule_action('iarf_cal_announce_batch', $args, 0, 'iarf-calendar');
            return;
        }
        if (!wp_next_scheduled('iarf_cal_announce_batch', $args)) {
            wp_schedule_single_event(time(), 'iarf_cal_announce_batch', $args);
        }
    }

    /**
     * Send through the delivery ledger when the recipient has an account, so a page that runs again does not send the
     * same announcement twice. Anonymous category subscribers have no account to key on, so they are sent directly.
     */
    private static function deliver_announcement_once($event_id, $recipient_user_id, $callback) {
        if ((int) $recipient_user_id > 0 && function_exists('iarf_notification_deliver_once')) {
            return (bool) iarf_notification_deliver_once('calendar_announcement', (int) $event_id, (int) $recipient_user_id, 'email', $callback);
        }
        return (bool) $callback();
    }

    /**
     * Reminders from the member's automatic rule belong to the calendar stream, which one click stops. A reminder the
     * member set for one event, and a group's reminder, are ordinary reminders, so an earlier unsubscribe from
     * calendar mail does not swallow them.
     */
    public static function reminder_mail_stream( $notification, $rule ) {
        $from_rule = 'individual' === (string) ( $notification->type ?? '' )
            && is_object( $rule ) && 'active' === (string) ( $rule->status ?? '' )
            && (int) ( $notification->remind_before ?? 0 ) === (int) ( $rule->remind_before ?? 0 );
        return $from_rule ? 'calendar_subscription' : 'reminder';
    }

    public static function send_event_reminder_notification($notification, $event) {
        if ( 'suppress' === IARF_LMS_Publication_Notification_Policy::for_event( $event )['reminders'] ) return false;
        if (empty($event->start_date)) {
            return false;
        }

        $recipient = IARF_Cal_Database::calendar_mail_recipient($notification->user_id ?? 0, $notification->email);
        if (null === $recipient) {
            return false;
        }
        $to = $recipient['email'];
        $event_url = self::get_event_url($event);

        // A subscriber without an account reads the start in the zone of their reminder. A member reads it in their own
        // calendar zone (format_date_for_timezone()).
        $reminder_subscription = IARF_Cal_Database::get_reminder_rule($recipient['user_id'], $to);
        $reader_zone_preference = $reminder_subscription ? (string) ($reminder_subscription->timezone ?? '') : '';

        // The link stops the member's own automatic reminders, which a group's reminder is not.
        $set_by_group = 'group' === (string) ($notification->type ?? '');
        $unsubscribe_reminders_url = null;
        if (!$set_by_group && $reminder_subscription && $reminder_subscription->status === 'active') {
            $unsubscribe_token = IARF_Cal_Database::issue_unsubscribe_token('reminder', (int) ($reminder_subscription->id ?? 0));
            $unsubscribe_reminders_url = self::get_unsubscribe_reminders_url($reminder_subscription->email, $unsubscribe_token);
        }

        $reminder_stream = self::reminder_mail_stream( $notification, $reminder_subscription );
        return IARF_Mail_Locale::in_locale(
            (int) $recipient['user_id'],
            static function () use ($event, $event_url, $reader_zone_preference, $recipient, $set_by_group, $unsubscribe_reminders_url, $reminder_stream, $reminder_subscription, $to) {
                $mail = self::compose_reminder_mail($event, $event_url, $reader_zone_preference, (int) $recipient['user_id'], $set_by_group, $unsubscribe_reminders_url);
                return self::deliver_calendar_email(
                    $reminder_stream,
                    $to,
                    $mail['subject'],
                    $mail['html'],
                    $mail['plain'],
                    $recipient['user_id'],
                    array( 'legacy_subscription' => (bool) $reminder_subscription, 'legacy_unsubscribe_url' => $unsubscribe_reminders_url )
                );
            }
        );
    }

}
