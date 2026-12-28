<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-publication-notification-policy.php';
require_once __DIR__ . '/class-reminder-service.php';
require_once __DIR__ . '/../../class-course-tags.php';
require_once __DIR__ . '/../../notifications/calendar-time.php';

class IARF_LMS_Notification_Service {
    /** A reminder channel that has failed this many times is not tried again, and counts as finished. */
    const REMINDER_MAXIMUM_ATTEMPTS = 5;


    /**
     * Dispatch update notifications (Email/Push) to enrolled students
     */
    public function dispatch_course_update( $course, $events, $attempt = 0 ) {
        global $wpdb;
        if ( empty($events) ) return;

        $user_ids = $this->get_operational_recipient_ids( (int) $course->id );
        
        if ( empty($user_ids) ) return;

        $is_plural = count($events) > 1;
        $course_link = IARF_LMS_Permalink_Service::course_url( $course );
        
        // Each recipient's subject, text and push are written in their own locale (see the loop below).
        $email_brand = $this->email_brand();
        $icon = !empty($course->image_url) ? $course->image_url : '';

        $source_type = 'course_update_' . substr( sha1( wp_json_encode( $events ) ), 0, 40 );

        $delivery_failed = false;

        // Dispatch. Course syllabus changes still use the user's global channel
        // controls; course discussion relevance settings do not apply here.
        // The delivery facade owns the final HTML wrapper, identity, headers, suppression policy, and plain-text
        // alternative; this method only supplies course-specific content.
        foreach ($user_ids as $uid) {
            $uid = (int) $uid;
            $user = get_userdata( $uid );
            $text = $this->in_recipient_locale( $uid, function () use ( $course, $events, $is_plural, $email_brand, $uid ) {
                if ( $is_plural ) {
                    $push_body = sprintf( _n( '%d new item added to %s', '%d new items added to %s', count( $events ), 'iarf-network' ), count( $events ), $course->title );
                } elseif ( 'new_lesson' === $events[0]['type'] ) {
                    $push_body = sprintf( __( 'New Lesson: %s', 'iarf-network' ), $events[0]['title'] );
                } elseif ( 'new_session' === $events[0]['type'] ) {
                    $push_body = sprintf( __( 'New Session: %s', 'iarf-network' ), $events[0]['title'] );
                } else {
                    $push_body = sprintf( __( 'Scheduled: %s', 'iarf-network' ), $events[0]['title'] );
                }
                return array(
                    'subject'       => sprintf( __( 'Updates for course: %s', 'iarf-network' ), $course->title ),
                    'content'       => $this->course_update_content( $course, $events, $this->message_timezone( $uid ) ),
                    'preheader'     => sprintf( __( 'New content or scheduling updates in %s.', 'iarf-network' ), $course->title ),
                    'button_text'   => __( 'View Course', 'iarf-network' ),
                    'display_title' => __( 'Course updated', 'iarf-network' ),
                    'header_label'  => __( 'Course', 'iarf-network' ),
                    'footer_note'   => sprintf( __( 'You received this email based on your %s course notification settings.', 'iarf-network' ), $email_brand['organisation_name'] ),
                    'push_title'    => __( 'Course Update', 'iarf-network' ),
                    'push_body'     => $push_body,
                );
            } );

            if ( $user && iarf_notification_channel_is_enabled( $uid, 'email', 0, 'transactional' ) ) {
                if ( ! function_exists( 'iarf_send_notification_email' ) || ! class_exists( 'IARF_Email_Delivery_Service' ) || ! class_exists( 'IARF_Outbound_Email' ) ) {
                    error_log( 'iarf-network: course update notification failed: email kernel is unavailable.' );
                    $delivery_failed = true;
                } else {
                    $sent = iarf_notification_deliver_once( $source_type, (int) $course->id, $uid, 'email', function() use ( $user, $text, $course_link, $email_brand ) {
                        return iarf_send_notification_email( [
                            'stream' => 'activity',
                            'to' => $user->user_email,
                            'subject' => $text['subject'],
                            'display_title' => $text['display_title'],
                            'header_label' => $text['header_label'],
                            'preheader' => $text['preheader'],
                            'content' => $text['content'],
                            'link' => $course_link,
                            'button_text' => $text['button_text'],
                            'target_user' => $user,
                            'show_author_header' => false,
                            'footer_link' => $email_brand['preference_center_url'],
                            'footer_note' => $text['footer_note'],
                        ] );
                    } );
                    if ( ! $sent ) $delivery_failed = true;
                }
            }

            if ( function_exists('iarf_send_web_push') && iarf_notification_channel_is_enabled( $uid, 'push', 0, 'transactional' ) ) {
                $sent = iarf_notification_deliver_once( $source_type, (int) $course->id, $uid, 'push', function() use ( $uid, $text, $course_link, $icon ) {
                    return iarf_send_web_push($uid, [
                    'title' => $text['push_title'],
                    'body'  => $text['push_body'],
                    'url'   => $course_link,
                    'icon'  => $icon
                    ]);
                } );
                if ( ! $sent ) $delivery_failed = true;
            }

            if ( function_exists('bp_notifications_add_notification') && iarf_notification_channel_is_enabled( $uid, 'in_app', 0, 'transactional' ) ) {
                $sent = iarf_notification_deliver_once( $source_type, (int) $course->id, $uid, 'in_app', function() use ( $uid, $course ) {
                    return false !== bp_notifications_add_notification([
                    'user_id'           => $uid,
                    'item_id'           => $course->id,
                    'component_name'    => 'lms',
                    'component_action'  => 'course_update',
                    'date_notified'     => bp_core_current_time(),
                    'is_new'            => 1,
                    ]);
                } );
                if ( ! $sent ) $delivery_failed = true;
            }
        }

        if ( $delivery_failed ) {
            iarf_notification_schedule_retry(
                'iarf_async_course_update_retry',
                [ (int) $course->id, $events, (int) $attempt + 1 ],
                $attempt
            );
        }

        return ! $delivery_failed;
    }

    /**
     * Process 24h reminders via Cron, plus each course's optional
     * hour-before reminder.
     */
    public function process_reminders() {
        global $wpdb;
        $sessions = IARF_LMS_Reminder_Service::due_sessions();

        foreach ( $sessions as $session ) {
            if ( $this->send_session_reminder( $session ) ) {
                // One reminder covers every time slot it listed.
                foreach ( $this->reminder_slots( $session ) as $slot ) {
                    $wpdb->update(
                        "{$wpdb->prefix}iarf_lms_syllabus",
                        array( 'reminder_sent' => 1 ),
                        array(
                            'id'         => (int) $slot['id'],
                            'course_id'  => (int) $session->course_id,
                            'start_date' => (string) $slot['start_date'],
                        ),
                        array( '%d' ),
                        array( '%d', '%d', '%s' )
                    );
                }
            }
        }

        // The hour-before pass is per course: due_hour_before_sessions only
        // selects courses whose published snapshot switches it on.
        foreach ( IARF_LMS_Reminder_Service::due_hour_before_sessions() as $session ) {
            // Deliberately do not set reminder_sent here. That flag belongs
            // to the 24-hour reminder above; the hour-before reminder
            // deduplicates through its own 60-minute delivery identity.
            $this->send_session_reminder( $session, 60 );
        }
    }

    /** Bound recurring reminder retries per recipient and transactional channel. */
    private function deliver_reminder_once( $source_type, $source_id, $user_id, $channel, callable $delivery ) {
        if ( ! function_exists( 'iarf_notification_delivery_attempts_exhausted' ) ) return false;
        if ( iarf_notification_delivery_attempts_exhausted( $source_type, (int) $source_id, (int) $user_id, $channel, self::REMINDER_MAXIMUM_ATTEMPTS ) ) return false;
        return iarf_notification_deliver_once( $source_type, (int) $source_id, (int) $user_id, $channel, $delivery );
    }

    /**
     * The (recipient, channel) pairs of one reminder that were already sent or
     * skipped, or failed with its attempts used up, read in one query. Those
     * recipients are passed over: the ledger would refuse them again, and an
     * exhausted refusal must not hold the session open. Failed rows with attempts
     * left and in-flight rows still go through the ledger, which decides them.
     *
     * @param string $source_type Ledger source type of the reminder.
     * @param int    $source_id   Ledger source id of the reminder.
     * @return array<int,array<string,bool>> Recipient id => channel => true.
     */
    private function finished_reminder_deliveries( $source_type, $source_id ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT recipient_id, channel FROM {$wpdb->prefix}iarf_notification_deliveries
             WHERE source_type = %s AND source_id = %d
               AND (status IN ('sent', 'skipped') OR (status = 'failed' AND attempts >= %d))",
            sanitize_key( (string) $source_type ),
            (int) $source_id,
            self::REMINDER_MAXIMUM_ATTEMPTS
        ), ARRAY_A );
        $finished = array();
        foreach ( (array) $rows as $row ) {
            $finished[ (int) $row['recipient_id'] ][ (string) $row['channel'] ] = true;
        }
        return $finished;
    }

    /**
     * Return the time slots one reminder covers, ordered by start.
     *
     * A repeated session's due item carries its grouped occurrences; any other
     * session is its own single slot.
     */
    private function reminder_slots( $session ) {
        $rows = is_array( $session->occurrences ?? null ) && ! empty( $session->occurrences )
            ? $session->occurrences
            : array( get_object_vars( $session ) );
        $slots = array();
        foreach ( $rows as $row ) {
            $row = is_object( $row ) ? get_object_vars( $row ) : $row;
            if ( ! is_array( $row ) || empty( $row['start_date'] ) ) continue;
            $slots[] = array(
                'id'               => (int) ( $row['id'] ?? 0 ),
                'title'            => trim( (string) ( $row['title'] ?? '' ) ),
                'start_date'       => (string) $row['start_date'],
                'duration_minutes' => max( 0, (int) ( $row['duration_minutes'] ?? 0 ) ),
                'zoom_join_url'    => trim( (string) ( $row['zoom_join_url'] ?? '' ) ),
                'zoom_passcode'    => trim( (string) ( $row['zoom_passcode'] ?? '' ) ),
            );
        }
        return $slots;
    }

    /** List the course updates for one recipient, with times in their message time zone. */
    private function course_update_content( $course, array $events, array $timezone ) {
        $email_list_html = '<ul style="padding-left: 20px; color: #555;">';
        foreach ($events as $evt) {
            $desc = '';
            if ($evt['type'] === 'new_lesson') {
                $desc = '<strong>' . esc_html__( 'New Lesson:', 'iarf-network' ) . '</strong> ' . esc_html( $evt['title'] );
            } elseif ($evt['type'] === 'new_session' || $evt['type'] === 'scheduled') {
                $date_display = esc_html( $this->reminder_time_for_timezone( $evt['date'], $timezone['zone'] ) );
                $prefix = ($evt['type'] === 'new_session') ? esc_html__( 'New Session:', 'iarf-network' ) : esc_html__( 'Session Scheduled:', 'iarf-network' );
                $desc = '<strong>' . $prefix . '</strong> ' . esc_html( $evt['title'] ) . " <br/><span style='font-size:12px; color:#888;'>{$date_display}</span>";
            }
            $email_list_html .= "<li style='margin-bottom: 10px;'>{$desc}</li>";
        }
        $email_list_html .= '</ul>';

        return '<p>' . sprintf( __( 'The following updates have been made to the course %s:', 'iarf-network' ), '<strong>' . esc_html( $course->title ) . '</strong>' ) . '</p>'
            . $email_list_html
            . "<p style='font-size:12px; color:#777; margin-top:15px;'>" . esc_html( self::timezone_footer( $timezone ) ) . "</p>";
    }

    /** The recipient's zone for message times (Calendar, last visit, else UTC). */
    private function message_timezone( $user_id ) {
        return function_exists( 'iarf_member_message_timezone' )
            ? iarf_member_message_timezone( (int) $user_id )
            : array( 'zone' => 'UTC', 'source' => 'utc' );
    }

    /** Say which time zone an email's times use and where to change it. */
    public static function timezone_footer( array $timezone ) {
        $zone = str_replace( '_', ' ', (string) $timezone['zone'] );
        if ( 'calendar' === $timezone['source'] ) {
            /* translators: %s: time zone name, such as Europe/London. */
            return sprintf( __( 'Times are shown in your Calendar time zone (%s). You can change it in your Calendar.', 'iarf-network' ), $zone );
        }
        if ( 'device' === $timezone['source'] ) {
            /* translators: %s: time zone name, such as Europe/London. */
            return sprintf( __( 'Times are shown in your device\'s time zone (%s), from your last visit to the Network. To use another, choose a time zone in your Calendar.', 'iarf-network' ), $zone );
        }
        return __( 'Times are shown in UTC. Open the Network once, or choose a time zone in your Calendar, to see them in your own time zone.', 'iarf-network' );
    }

    /** Run one recipient's wording in that recipient's mail locale, when the mail kernel is loaded. */
    private function in_recipient_locale( int $user_id, callable $compose ) {
        return class_exists( 'IARF_Mail_Locale' ) ? IARF_Mail_Locale::in_locale( $user_id, $compose ) : $compose();
    }

    /** One UTC start in a time zone, written as the calendar writes times in mail. Call it inside the recipient's locale. */
    private function reminder_time_for_timezone( $start_date, $timezone ) {
        try {
            $from = new DateTimeImmutable( (string) $start_date, new DateTimeZone( 'UTC' ) );
            return iarf_calendar_span_wording( $from, null, new DateTimeZone( (string) $timezone ) );
        } catch ( Exception $error ) {
            return (string) $start_date . ' UTC';
        }
    }

    private function send_session_reminder( $session, $lead_minutes = 1440 ) {
        global $wpdb;
        $lead_minutes = max( 1, (int) $lead_minutes );
        $is_hour_before = 60 === $lead_minutes;
        $course_id = $session->course_id;
        if ( 'suppress' === IARF_LMS_Publication_Notification_Policy::for_course( (int) $course_id )['reminders'] ) return false;
        $has_published_source = ! empty( $session->reminder_source_kind ) && (int) ( $session->reminder_source_id ?? 0 ) > 0;
        $source_kind = $has_published_source
            ? (string) $session->reminder_source_kind
            : ( ! empty( $session->calendar_event_id ) ? 'event' : 'course_session' );
        $source_id = $has_published_source
            ? (int) $session->reminder_source_id
            : ( ! empty( $session->calendar_event_id ) ? (int) $session->calendar_event_id : (int) $session->id );
        // A repeated session's group is keyed by its first slot, which is the
        // key the first slot's own reminder used before slots were grouped.
        $identity = function_exists( 'iarf_calendar_timed_delivery_identity' )
            ? iarf_calendar_timed_delivery_identity(
                $source_kind,
                $source_id,
                (string) $session->start_date,
                $lead_minutes
            )
            : array(
                'source_type' => $is_hour_before ? 'course_reminder_hour_before' : 'course_reminder',
                'source_id' => (int) $session->id,
            );
        
        $user_ids = $this->get_operational_recipient_ids( (int) $course_id );

        if ( empty($user_ids) ) return true;
        // Channels already sent or skipped for this session, read once for the whole run. The ledger
        // would refuse each of them again, so they are passed over here without its statements.
        $finished = $this->finished_reminder_deliveries( $identity['source_type'], (int) $identity['source_id'] );

        $series = is_array( $session->series ?? null ) ? $session->series : null;
        $slots = $this->reminder_slots( $session );
        $slot_count = count( $slots );
        $is_repeated = $slot_count > 1;
        $series_title = $series ? trim( (string) ( $series['title'] ?? '' ) ) : '';
        $session_title = '' !== $series_title ? $series_title : (string) $session->title;
        $link_target = $series && ! empty( $series['slug'] ) ? (object) $series : $session;
        $course_link = IARF_LMS_Permalink_Service::course_url( $course_id, 'content', $link_target );

        // When every slot uses one meeting, keep the single Join button;
        // otherwise each slot carries its own link and passcode.
        $join_urls = array();
        foreach ( $slots as $slot ) {
            if ( '' !== $slot['zoom_join_url'] && ! in_array( $slot['zoom_join_url'], $join_urls, true ) ) $join_urls[] = $slot['zoom_join_url'];
        }
        $zoom_link = 1 === count( $join_urls ) ? $join_urls[0] : '';
        foreach ( $slots as $slot ) {
            if ( $slot['zoom_join_url'] !== $zoom_link ) $zoom_link = '';
        }
        $zoom_passcode = '';
        if ( ! $is_repeated || $zoom_link ) {
            foreach ( $slots as $slot ) {
                if ( '' !== $slot['zoom_passcode'] ) {
                    $zoom_passcode = $slot['zoom_passcode'];
                    break;
                }
            }
        }
        $email_brand = $this->email_brand();

        $session_description = (string) ( $session->description ?? '' );
        $series_description = $series ? (string) ( $series['description'] ?? '' ) : '';
        $description = $is_repeated
            ? ( '' !== trim( wp_strip_all_tags( $series_description ) ) ? $series_description : $session_description )
            : ( '' !== trim( wp_strip_all_tags( $session_description ) ) ? $session_description : $series_description );
        $clean_desc = iarf_plain_text_excerpt( $description, 25 );
        
        $in_app_session_id = $has_published_source ? (int) $session->reminder_source_id : (int) $session->id;

        $delivery_failed = false;
        foreach ( $user_ids as $user_id ) {
            $user_id = (int) $user_id;
            $message_timezone = $this->message_timezone( $user_id );
            $user_timezone = $message_timezone['zone'];
            $user = get_userdata( $user_id );
            // Every word of this reminder, and every time in it, is written in the recipient's own locale and zone.
            $text = $this->in_recipient_locale( $user_id, function () use ( $session, $session_title, $is_hour_before, $is_repeated, $slots, $slot_count, $zoom_link, $zoom_passcode, $course_link, $clean_desc, $email_brand, $message_timezone, $user_timezone, $user ) {
                $user_date_str = $this->reminder_time_for_timezone( $session->start_date, $user_timezone );
                $display_name = $user ? (string) $user->display_name : '';
                $email_subject = $is_hour_before
                    ? sprintf( __( 'Starting soon: Session "%1$s" in "%2$s"', 'iarf-network' ), $session_title, $session->course_title )
                    : sprintf( __( 'Reminder: Session "%1$s" in "%2$s"', 'iarf-network' ), $session_title, $session->course_title );
                $push_title = $is_hour_before ? __( 'Session starting soon', 'iarf-network' ) : __( 'Upcoming Session Reminder', 'iarf-network' );
                $display_title = $is_hour_before ? __( 'Starting soon', 'iarf-network' ) : __( 'Upcoming session', 'iarf-network' );
                if ( $is_hour_before && ! $is_repeated ) {
                    $push_body = sprintf( __( 'Course: %s', 'iarf-network' ), $session->course_title ) . " \n"
                        . sprintf( __( 'Session: %1$s starts in about an hour, at %2$s.', 'iarf-network' ), $session_title, $user_date_str );
                } elseif ( $is_repeated ) {
                    $push_body = sprintf( __( 'Course: %s', 'iarf-network' ), $session->course_title ) . " \n"
                        . sprintf( _n( 'Session: %1$s, first of %3$d time slot, starts at %2$s.', 'Session: %1$s, first of %3$d time slots, starts at %2$s.', $slot_count, 'iarf-network' ), $session_title, $user_date_str, $slot_count );
                } else {
                    $push_body = sprintf( __( 'Course: %s', 'iarf-network' ), $session->course_title ) . " \n"
                        . sprintf( __( 'Session: %1$s starts at %2$s.', 'iarf-network' ), $session_title, $user_date_str );
                }

                $passcode_style = 'background:#fff; padding:3px 7px; border-radius:4px; border:1px solid #cbd5e1; font-family:monospace;';
                $passcode_html = $zoom_passcode
                    ? "<div style='margin-top:10px; font-size:13px; color:#475569;'><strong>" . esc_html__( 'Passcode:', 'iarf-network' ) . "</strong> <code style='{$passcode_style}'>" . esc_html( $zoom_passcode ) . "</code></div>"
                    : '';
                if ( $is_repeated ) {
                    $slot_items = '';
                    foreach ( $slots as $slot ) {
                        $details = array( esc_html( $this->reminder_time_for_timezone( $slot['start_date'], $user_timezone ) ) );
                        if ( $slot['duration_minutes'] > 0 ) {
                            /* translators: %d: length of one time slot in minutes. */
                            $details[] = esc_html( sprintf( _n( '%d minute', '%d minutes', $slot['duration_minutes'], 'iarf-network' ), $slot['duration_minutes'] ) );
                        }
                        $slot_html = implode( ' &middot; ', $details );
                        if ( '' !== $slot['title'] && $slot['title'] !== $session_title ) {
                            $slot_html = '<strong>' . esc_html( $slot['title'] ) . '</strong><br>' . $slot_html;
                        }
                        if ( ! $zoom_link ) {
                            $slot_url = '' !== $slot['zoom_join_url'] ? esc_url( $slot['zoom_join_url'] ) : '';
                            if ( '' !== $slot_url ) {
                                $slot_html .= "<br><a href='{$slot_url}' style='color:" . IARF_Email_Brand::accent_colour() . "; font-weight:600;'>" . esc_html__( 'Join this time slot', 'iarf-network' ) . '</a>';
                            }
                            if ( '' !== $slot['zoom_passcode'] ) {
                                $slot_html .= ( '' !== $slot_url ? ' ' : '<br>' ) . "<span style='font-size:13px; color:#475569;'>" . sprintf(
                                    /* translators: %s: meeting passcode. */
                                    esc_html__( 'Passcode: %s', 'iarf-network' ),
                                    "<code style='{$passcode_style}'>" . esc_html( $slot['zoom_passcode'] ) . '</code>'
                                ) . '</span>';
                            }
                        }
                        $slot_items .= "<li style='margin:0 0 10px;'>{$slot_html}</li>";
                    }
                    $time_html = "<div style='font-size:16px; color:#555; margin-bottom:5px;'><strong>" . esc_html( sprintf(
                        /* translators: %d: number of time slots. */
                        _n( 'This session is offered at %d time:', 'This session is offered at %d times:', $slot_count, 'iarf-network' ),
                        $slot_count
                    ) ) . "</strong></div><ul style='margin:0 0 10px; padding-left:20px; font-size:15px; color:#555;'>{$slot_items}</ul>";
                } else {
                    $slot_label = isset( $slots[0] ) && '' !== $slots[0]['title'] && $slots[0]['title'] !== $session_title
                        ? ' &middot; ' . esc_html( $slots[0]['title'] )
                        : '';
                    $time_html = "<div style='font-size:16px; color:#555; margin-bottom:5px;'><strong>" . esc_html__( 'Time:', 'iarf-network' ) . "</strong> " . esc_html( $user_date_str ) . $slot_label . "</div>";
                }
                $course_name = '<strong>' . esc_html( $session->course_title ) . '</strong>';
                $email_intro = $is_hour_before
                    ? '<p>' . sprintf( __( 'This session starts in about an hour, in the course %s.', 'iarf-network' ), $course_name ) . '</p>'
                    : '<p>' . sprintf( __( 'This is a reminder for your upcoming session in the course %s.', 'iarf-network' ), $course_name ) . '</p>';
                $email_content = "
                    <p>" . sprintf( __( 'Hi %s,', 'iarf-network' ), esc_html( $display_name ) ) . "</p>
                    {$email_intro}
                    <div style='border-left:4px solid " . IARF_Email_Brand::accent_colour() . "; padding-left:15px; margin:20px 0;'>
                        <h3 style='margin:0 0 5px; color:#333;'>" . esc_html( $session_title ) . "</h3>
                        {$time_html}
                        " . ( $clean_desc ? "<div style='font-size:14px; color:#666;'>" . esc_html( $clean_desc ) . "</div>" : '' ) . "
                        {$passcode_html}
                    </div>
                    <p style='font-size:12px; color:#777; margin-top:15px;'>" . esc_html( self::timezone_footer( $message_timezone ) ) . "</p>
                ";

                $primary_link = $zoom_link ?: $course_link;
                $primary_text = $zoom_link ? __( 'Join Session', 'iarf-network' ) : __( 'View Course', 'iarf-network' );
                $secondary_button = $zoom_link
                    ? array( 'text' => __( 'View Course', 'iarf-network' ), 'link' => $course_link )
                    : array();
                if ( $is_hour_before && ! $is_repeated ) {
                    $preheader = sprintf( __( '%1$s starts in about an hour, at %2$s.', 'iarf-network' ), $session_title, $user_date_str );
                } elseif ( $is_repeated ) {
                    $preheader = sprintf( _n( '%1$s starts %2$s, first of %3$d time slot.', '%1$s starts %2$s, first of %3$d time slots.', $slot_count, 'iarf-network' ), $session_title, $user_date_str, $slot_count );
                } else {
                    $preheader = sprintf( __( '%1$s starts %2$s.', 'iarf-network' ), $session_title, $user_date_str );
                }

                return array(
                    'push_title'       => $push_title,
                    'push_body'        => $push_body,
                    'subject'          => $email_subject,
                    'display_title'    => $display_title,
                    'header_label'     => __( 'Course', 'iarf-network' ),
                    'preheader'        => $preheader,
                    'content'          => $email_content,
                    'primary_link'     => $primary_link,
                    'primary_text'     => $primary_text,
                    'secondary_button' => $secondary_button,
                    'footer_note'      => sprintf( __( 'You received this reminder based on your %s notification settings.', 'iarf-network' ), $email_brand['organisation_name'] ),
                );
            } );

            if ( function_exists('iarf_send_web_push') && empty( $finished[ $user_id ]['push'] ) && iarf_notification_channel_is_enabled( $user_id, 'push', 0, 'transactional' ) ) {
                $sent = $this->deliver_reminder_once( $identity['source_type'], $identity['source_id'], $user_id, 'push', function() use ( $user_id, $text, $course_link, $session ) {
                    return iarf_send_web_push( $user_id, [
                    'title' => $text['push_title'],
                    'body'  => $text['push_body'],
                    'url'   => $course_link,
                    'icon'  => $session->course_image
                    ]);
                } );
                if ( ! $sent ) $delivery_failed = true;
            }

            if ( function_exists( 'bp_notifications_add_notification' ) && empty( $finished[ $user_id ]['in_app'] ) && iarf_notification_channel_is_enabled( $user_id, 'in_app', 0, 'transactional' ) ) {
                $sent = $this->deliver_reminder_once( $identity['source_type'], $identity['source_id'], $user_id, 'in_app', function() use ( $user_id, $course_id, $in_app_session_id, $is_hour_before ) {
                    return false !== bp_notifications_add_notification([
                    'user_id'           => $user_id,
                    'item_id'           => $course_id,
                    'secondary_item_id' => $in_app_session_id,
                    'component_name'    => 'lms',
                    'component_action'  => $is_hour_before ? 'course_reminder_hour_before' : 'course_reminder',
                    'date_notified'     => bp_core_current_time(),
                    'is_new'            => 1,
                    // The delivery ledger already allows each reminder once. A
                    // later reminder for the same session (another group, or a
                    // rescheduled first slot) must not be refused because an
                    // earlier one is still unread.
                    'allow_duplicate'   => true,
                    ]);
                } );
                if ( ! $sent ) $delivery_failed = true;
            }

            if ( $user && iarf_notification_channel_is_enabled( $user_id, 'email', 0, 'transactional' ) ) {
                if ( ! function_exists( 'iarf_send_notification_email' ) || ! class_exists( 'IARF_Email_Delivery_Service' ) || ! class_exists( 'IARF_Outbound_Email' ) ) {
                    error_log( 'iarf-network: course reminder failed: email kernel is unavailable.' );
                    $delivery_failed = true;
                } elseif ( empty( $finished[ $user_id ]['email'] ) ) {
                    $sent = $this->deliver_reminder_once( $identity['source_type'], $identity['source_id'], $user_id, 'email', function() use ( $user, $text, $email_brand ) {
                        return iarf_send_notification_email( [
                            'stream' => 'reminder',
                            'to' => $user->user_email,
                            'subject' => $text['subject'],
                            'display_title' => $text['display_title'],
                            'header_label' => $text['header_label'],
                            'preheader' => $text['preheader'],
                            'author_name' => '',
                            'content' => $text['content'],
                            'link' => $text['primary_link'],
                            'button_text' => $text['primary_text'],
                            'secondary_button' => $text['secondary_button'],
                            'target_user' => $user,
                            'show_author_header' => false,
                            'footer_link' => $email_brand['preference_center_url'],
                            'footer_note' => $text['footer_note'],
                        ] );
                    } );
                    if ( ! $sent ) $delivery_failed = true;
                }
            }
        }

        return ! $delivery_failed;
    }

    /**
     * Handle new activity post in course (Async worker)
     */
    public function notify_course_post( $activity_id, $course_id, $attempt = 0 ) {
        global $wpdb;
        $activity = new BP_Activity_Activity( $activity_id );
        if ( empty( $activity->id ) ) return;

        // Waits out the publication quiet window, as group posts do, so that the mentions of this post are settled first.
        $quiet_state = function_exists( 'iarf_notification_defer_until_activity_quiet' )
            ? iarf_notification_defer_until_activity_quiet( (int) $activity_id, 'iarf_async_course_notification', [ (int) $activity_id, (int) $course_id, (int) $attempt ] )
            : 'ready';
        if ( 'ready' !== $quiet_state ) return true;
        if ( function_exists( 'iarf_handle_mentions' ) ) iarf_handle_mentions( $activity );
        $mention_reached = function_exists( 'iarf_mention_publication_reached_ids' ) ? iarf_mention_publication_reached_ids( (int) $activity_id ) : [];

        $author_id = $activity->user_id;
        $course = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id));
        if ( ! $course ) return;

        // --- BUG FIX: Safely check tags to prevent PHP 8.1 TypeError ---
        $tags = bp_activity_get_meta( $activity_id, 'iarf_activity_tags', true );
        if ( is_array($tags) ) $tags = implode(',', $tags);
        $is_announcement = IARF_Course_Tags::has_tag( $tags, 'type:announcement' );
        $is_share = 'activity_share' === $activity->type;
        $topic = bp_activity_get_meta( $activity_id, 'iarf_topic_title', true );

        $author_name = bp_core_get_user_displayname( $author_id );
        $link = IARF_LMS_Permalink_Service::course_url( $course_id, 'discussion' );
        // Shared originals are resolved inside the recipient loop below.
        $notification_content = $activity->content;
        $snippet = wp_trim_words( iarf_clean_notification_snippet( $notification_content ), 20, '...' );

        // Prepare enriched content for emails to support attachments and proper formatting
        $formatted_content = wpautop( stripslashes( $notification_content ) );
        if ( function_exists('iarf_enrich_email_content') ) {
            $enriched_content = iarf_enrich_email_content( $activity_id, $formatted_content );
        } else {
            $enriched_content = $formatted_content;
        }
        
        // Participants + Instructor
        $participant_ids = $this->get_operational_recipient_ids( (int) $course_id );

        $force_notify_all = iarf_notification_activity_is_force_notify_all( $activity );
        $participant_ids = iarf_notification_filter_audience_candidates( $activity_id, $participant_ids, $force_notify_all, true );
        // Course discussions, including BuddyPress activity comments, remain
        // in the activity stream. The conversation stream is reserved for
        // direct/private chat; post-by-reply is independently supported by
        // both streams.
        $email_stream = 'activity';
        $email_brand = $this->email_brand();

        $delivery_failed = false;
        $course_readers = iarf_notification_course_readers( (int) $course_id, $participant_ids );
        foreach ( $participant_ids as $target_id ) {
            $target_id = (int) $target_id;
            if ( $target_id == $author_id ) continue;
            if ( ! iarf_notification_recipient_can_view_activity( $target_id, $activity, $course_readers ) ) continue;

            // A member that a mention of this post reached is told by the mention, not again.
            if ( in_array( $target_id, $mention_reached, true ) ) continue;

            $prefs = iarf_notification_get_preferences( $target_id );
            $course_pref = $prefs['courses'][ $course_id ] ?? 'all_posts';
            if ( ! IARF_Course_Tags::takes_post_at_once( $course_pref, $is_announcement ) && ! $force_notify_all ) continue;

            if ( $is_share ) {
                $shared_payload = iarf_shared_post_notification_payload( $activity, $target_id );
                $enriched_content = $shared_payload['html'];
                $snippet = wp_trim_words( $shared_payload['text'], 20, '...' );
            }

            // Each recipient's subject, labels and banner are written in that recipient's locale.
            $text = $this->in_recipient_locale( $target_id, function () use ( $course, $activity_id, $is_announcement, $is_share, $topic, $email_brand ) {
                $type_label = $is_announcement ? __( 'Announcement', 'iarf-network' ) : ( $is_share ? __( 'Shared post', 'iarf-network' ) : __( 'Discussion', 'iarf-network' ) );
                if ( ! empty( $topic ) ) {
                    $email_subject = sprintf( __( '[Course: %1$s] %2$s', 'iarf-network' ), $course->title, $topic );
                    $push_title = ( $is_announcement ? __( 'Announcement: ', 'iarf-network' ) : '' ) . $topic . ' (' . $course->title . ')';
                } else {
                    $email_subject = sprintf( __( '[Course: %1$s] %2$s', 'iarf-network' ), $course->title, $type_label );
                    $push_title = sprintf( __( '%1$s in %2$s', 'iarf-network' ), $type_label, $course->title );
                }
                if ( function_exists( 'iarf_notification_activity_email_subject' ) ) {
                    $email_subject = iarf_notification_activity_email_subject( (int) $activity_id, $email_subject );
                }
                return array(
                    'type_label'    => $type_label,
                    'push_title'    => $push_title,
                    'email_subject' => $email_subject,
                    'banner'        => __( 'Announcement', 'iarf-network' ),
                    'display_title' => $is_share ? __( 'Shared to a course', 'iarf-network' ) : ( $is_announcement ? __( 'Course announcement', 'iarf-network' ) : __( 'Course discussion', 'iarf-network' ) ),
                    'header_label'  => __( 'Course', 'iarf-network' ),
                    'author_verb'   => $is_share ? __( 'shared to a course:', 'iarf-network' ) : ( $is_announcement ? __( 'announced:', 'iarf-network' ) : __( 'posted:', 'iarf-network' ) ),
                    'button_text'   => sprintf( __( 'View %s', 'iarf-network' ), $type_label ),
                    'context'       => sprintf( __( 'Course: %s', 'iarf-network' ), $course->title ),
                    'footer_note'   => sprintf( __( 'You received this %1$s based on your %2$s notification settings.', 'iarf-network' ), $is_announcement ? __( 'announcement', 'iarf-network' ) : __( 'course update', 'iarf-network' ), $email_brand['organisation_name'] ),
                );
            } );
            $type_label    = $text['type_label'];
            $push_title    = $text['push_title'];
            $email_subject = $text['email_subject'];

            // Push
            if ( function_exists('iarf_send_web_push') && iarf_notification_channel_is_enabled( $target_id, 'push', 0, 'activity', $force_notify_all ) ) {
                $sent = iarf_notification_deliver_once( 'course_activity', $activity_id, $target_id, 'push', function() use ( $target_id, $push_title, $author_name, $snippet, $link, $author_id ) {
                    return iarf_send_web_push($target_id, [
                    'title' => $push_title, // Uses newly generated Push Title
                    'body'  => "{$author_name}: {$snippet}",
                    'url'   => $link,
                    'icon'  => get_avatar_url($author_id)
                    ]);
                } );
                if ( ! $sent ) $delivery_failed = true;
            }

            // In-App
            if ( function_exists('bp_notifications_add_notification') && iarf_notification_channel_is_enabled( $target_id, 'in_app', 0, 'activity', $force_notify_all ) ) {
                $sent = iarf_notification_deliver_once( 'course_activity', $activity_id, $target_id, 'in_app', function() use ( $target_id, $activity_id, $author_id, $is_announcement ) {
                    return false !== bp_notifications_add_notification( [
                    'user_id'           => $target_id,
                    'item_id'           => $activity_id,
                    'secondary_item_id' => $author_id,
                    'component_name'    => 'activity',
                    'component_action'  => $is_announcement ? 'course_announcement' : 'new_course_update', 
                    'date_notified'     => bp_core_current_time(),
                    'is_new'            => 1,
                    ] );
                } );
                if ( ! $sent ) $delivery_failed = true;
            }

            // Email
            $user = get_userdata( $target_id );
            $course_email_enabled = $force_notify_all || 'none' !== $prefs['email_frequency'];
            if ( $user && $course_email_enabled ) {
                $final_email_content = $enriched_content;

                if ($is_announcement) {
                    $context_html = "<div style='background:#fff3cd; color:#856404; padding:5px 10px; border-radius:4px; font-weight:bold; display:inline-block; margin-bottom:10px; font-size:11px; text-transform:uppercase;'>" . esc_html( $text['banner'] ) . "</div>";
                    $final_email_content = $context_html . $final_email_content;
                }

                $reply_to = function_exists('iarf_generate_reply_to') ? iarf_generate_reply_to( $target_id, 'activity', $activity_id ) : null;

                if ( ! function_exists( 'iarf_send_notification_email' ) || ! class_exists( 'IARF_Email_Delivery_Service' ) || ! class_exists( 'IARF_Outbound_Email' ) ) {
                    error_log( 'iarf-network: course activity notification failed: email kernel is unavailable.' );
                    $delivery_failed = true;
                } else {
                    $sent = iarf_notification_deliver_once( 'course_activity', $activity_id, $target_id, 'email', function() use ( $text, $user, $email_subject, $author_name, $final_email_content, $link, $reply_to, $snippet, $email_stream, $email_brand ) {
                        return iarf_send_notification_email( [
                            'stream' => $email_stream,
                            'to' => $user->user_email,
                            'subject' => $email_subject,
                            'display_title' => $text['display_title'],
                            'header_label' => $text['header_label'],
                            'preheader' => $snippet,
                            'author_name' => $author_name,
                            'author_verb' => $text['author_verb'],
                            'content' => $final_email_content,
                            'link' => $link,
                            'button_text' => $text['button_text'],
                            'context' => $text['context'],
                            'target_user' => $user,
                            'reply_to' => $reply_to,
                            'footer_link' => $email_brand['preference_center_url'],
                            'footer_note' => $text['footer_note'],
                        ] );
                    } );
                    if ( ! $sent ) $delivery_failed = true;
                }
            }
        }

        if ( $delivery_failed ) {
            iarf_notification_schedule_retry(
                'iarf_async_course_notification',
                [ (int) $activity_id, (int) $course_id, (int) $attempt + 1 ],
                $attempt
            );
        }

        return ! $delivery_failed;
    }

    /**
     * Resolve display-only email brand data without coupling LMS workers to
     * the optional admin/settings layer.
     */
    private function email_brand() {
        $brand = [];
        if ( class_exists( 'IARF_Email_Brand' ) && method_exists( 'IARF_Email_Brand', 'effective' ) ) {
            try {
                $resolved = IARF_Email_Brand::effective();
                if ( is_array( $resolved ) ) $brand = $resolved;
            } catch ( Throwable $error ) {
                // Optional branding must not block a course notification.
            }
        }

        $organisation = trim( (string) ( $brand['organisation_name'] ?? '' ) );
        if ( '' === $organisation && function_exists( 'get_bloginfo' ) ) $organisation = trim( (string) get_bloginfo( 'name' ) );
        if ( '' === $organisation ) $organisation = 'Network';

        $preference = trim( (string) ( $brand['preference_center_url'] ?? '' ) );
        if ( '' === $preference && function_exists( 'home_url' ) ) $preference = rtrim( (string) home_url(), '/' ) . '/network/members/me/settings/notifications';

        return [
            'organisation_name' => $organisation,
            'legal_name' => trim( (string) ( $brand['legal_name'] ?? $organisation ) ),
            'logo_url' => trim( (string) ( $brand['logo_url'] ?? '' ) ),
            'support_email' => trim( (string) ( $brand['support_email'] ?? '' ) ),
            'preference_center_url' => $preference,
        ];
    }

    private function get_operational_recipient_ids( $course_id ) {
        global $wpdb;
        $participant_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$wpdb->prefix}iarf_lms_enrollment WHERE course_id = %d AND status IN ('active', 'completed')",
            $course_id
        ) ) );
        $relationships = ( new IARF_LMS_Contributor_Service() )->get_for_course( $course_id );
        $contributor_ids = [];
        $notification_ids = [];
        foreach ( $relationships['contributors'] as $contributor ) {
            $user_id = (int) $contributor['network_user_id'];
            if ( ! $user_id ) continue;
            $contributor_ids[] = $user_id;
            if ( ! empty( $contributor['receive_notifications'] ) ) $notification_ids[] = $user_id;
        }

        // A contributor's explicit notification toggle takes precedence over
        // access enrollment created by the contributor grant.
        $recipient_ids = array_values( array_diff( $participant_ids, $contributor_ids ) );
        $recipient_ids = array_merge( $recipient_ids, $notification_ids, $this->notification_staff_ids( $course_id ) );
        $manager_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT manager_user_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
            $course_id
        ) );
        if ( $manager_id ) $recipient_ids[] = $manager_id;
        $recipient_ids = array_values( array_unique( array_filter( array_map( 'intval', $recipient_ids ) ) ) );
        // A notice can carry a session's meeting link and passcode, so a person the site refuses the course's content gets none.
        return IARF_LMS_Access_Policy::unrefused_user_ids( $course_id, $recipient_ids );
    }

    /** Active course staff who chose to receive the course's operational notifications. */
    private function notification_staff_ids( $course_id ) {
        global $wpdb;
        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$wpdb->prefix}iarf_lms_course_staff WHERE course_id = %d AND status = 'active' AND receive_notifications = 1",
            $course_id
        ) ) );
    }
}
