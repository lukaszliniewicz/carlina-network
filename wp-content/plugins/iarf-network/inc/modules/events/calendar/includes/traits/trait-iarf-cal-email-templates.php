<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__, 5 ) . '/notifications/calendar-time.php';

/** Calendar and roster email composition. */
trait IARF_Cal_Email_Templates_Trait {
    /**
     * Resolve display-only email branding without coupling calendar templates
     * to a site. The central email kernel remains authoritative
     * when available; the fallbacks are derived from the current WordPress
     * site and contain no provider or deployment identity.
     */
    private static function email_brand() {
        $site_name = function_exists( 'get_bloginfo' ) ? trim( (string) get_bloginfo( 'name' ) ) : '';
        if ( '' === $site_name ) $site_name = 'Network';
        $home_url = function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';
        $brand = array(
            'organisation_name' => $site_name,
            'legal_name' => $site_name,
            'postal_address' => '',
            'logo_url' => function_exists( 'get_site_icon_url' ) ? (string) get_site_icon_url( 192 ) : '',
            'support_email' => function_exists( 'get_option' ) ? (string) get_option( 'admin_email', '' ) : '',
            'preference_center_url' => $home_url,
        );
        if ( class_exists( 'IARF_Email_Brand' ) && method_exists( 'IARF_Email_Brand', 'effective' ) ) {
            $configured = IARF_Email_Brand::effective();
            if ( is_array( $configured ) ) $brand = array_merge( $brand, $configured );
        }
        foreach ( $brand as $key => $value ) $brand[ $key ] = trim( (string) $value );
        if ( '' === $brand['organisation_name'] ) $brand['organisation_name'] = $site_name;
        if ( '' === $brand['legal_name'] ) $brand['legal_name'] = $brand['organisation_name'];
        if ( '' === $brand['preference_center_url'] ) $brand['preference_center_url'] = $home_url;
        return $brand;
    }

    private static function get_roster_email_template($title, $content_lines, $items_html = '', $action_button = null, $header_label = 'Roster') {
        $brand = self::email_brand();
        $is_calendar = 'Calendar' === $header_label;
        $content_html = '';
        foreach ( (array) $content_lines as $line ) {
            $content_html .= "<p style='font-size:15px; line-height:1.6; margin:0 0 15px;'>" . $line . "</p>";
        }
        if ( ! empty( $items_html ) ) {
            $content_html .= "<ul style='margin:15px 0; padding-left:20px;'>" . $items_html . "</ul>";
        }
        if ( $action_button && ! empty( $action_button['url'] ) && ! empty( $action_button['label'] ) ) {
            $content_html .= function_exists( 'iarf_build_html_email_cta_row' )
                ? iarf_build_html_email_cta_row( $action_button['url'], $action_button['label'] )
                : "<p><a href='" . esc_url( $action_button['url'] ) . "'>" . esc_html( $action_button['label'] ) . "</a></p>";
        }
        return iarf_get_email_template( [
            'title' => $title,
            'preheader' => $title,
            'header_label' => $is_calendar ? __('Calendar', 'iarf-network') : __('Roster', 'iarf-network'),
            'content' => $content_html,
            'footer_text' => $is_calendar
                ? sprintf( /* translators: %s: organisation name. */ __('%s Calendar', 'iarf-network'), $brand['organisation_name'] )
                : sprintf( /* translators: %s: organisation name. */ __('%s Roster', 'iarf-network'), $brand['organisation_name'] ),
            'footer_note' => $is_calendar
                ? sprintf( /* translators: %s: organisation name. */ __('This is a transactional email from %s.', 'iarf-network'), $brand['organisation_name'] )
                : sprintf( /* translators: %s: organisation name. */ __('This message was sent by a roster workflow from %s.', 'iarf-network'), $brand['organisation_name'] ),
        ] );
    }

    /** A roster item's start in its own zone, in the words of the mail's locale. */
    private static function format_roster_item_date($item) {
        if (empty($item->date)) return __('N/A', 'iarf-network');
        try {
            return iarf_calendar_time_wording((string) $item->date, false, (string) ($item->timezone ?? ''), 0);
        } catch (Exception $e) {
            return $item->date;
        }
    }

    private static function get_html_email_template($event_title, $event_start_date, $event_description, $event_url, $unsubscribe_url, $sessions = array(), $subscriber_timezone = 'UTC', $event_timezone_string = 'UTC', $recipient_user_id = 0) {
        $brand = self::email_brand();
        $content_html = '<p>' . esc_html( __( 'A new event has been posted in a category you are subscribed to.', 'iarf-network' ) ) . '</p>'
            . "<div style='font-size:17px; font-weight:700; color:#111827; margin:18px 0 8px;'>" . esc_html( $event_title ) . "</div>";
        if ( ! empty( $sessions ) ) {
            $content_html .= "<p style='margin-bottom:8px;'>" . esc_html( __( 'Sessions:', 'iarf-network' ) ) . "</p><ul style='margin:0 0 18px; padding-left:20px;'>";
            foreach ( $sessions as $session ) {
                $session_date = self::format_date_for_timezone( $session->start_date, $subscriber_timezone, $event_timezone_string, self::is_all_day_event( $session ), (int) $recipient_user_id );
                $content_html .= "<li style='margin-bottom:8px;'><strong>" . esc_html( $session->title ) . "</strong><br><span style='font-size:13px; color:#6B7280;'>" . esc_html( $session_date ) . "</span></li>";
            }
            $content_html .= '</ul>';
        } else {
            $content_html .= '<p><strong>' . esc_html( __( 'Date:', 'iarf-network' ) ) . '</strong> ' . esc_html( $event_start_date ) . '</p>';
        }
        if ( '' !== trim( (string) $event_description ) ) {
            $content_html .= "<p>" . nl2br( esc_html( $event_description ) ) . "</p>";
        }
        $view_label = __( 'View Event', 'iarf-network' );
        $content_html .= function_exists( 'iarf_build_html_email_cta_row' )
            ? iarf_build_html_email_cta_row( $event_url, $view_label )
            : "<p><a href='" . esc_url( $event_url ) . "'>" . esc_html( $view_label ) . "</a></p>";
        return iarf_get_email_template( [
            'title' => __( 'New event', 'iarf-network' ),
            'preheader' => $event_title . ' · ' . $event_start_date,
            'header_label' => __( 'Calendar', 'iarf-network' ),
            'content' => $content_html,
            'footer_link' => $unsubscribe_url,
            'footer_text' => __( 'Unsubscribe from event notifications', 'iarf-network' ),
            'footer_note' => sprintf(
                /* translators: %s: organisation name. */
                __( 'You received this email because you subscribed to %s event notifications.', 'iarf-network' ),
                $brand['organisation_name']
            ),
        ] );
    }

    private static function get_html_group_notification_template($event, $event_title, $event_start_date, $event_description, $event_url, $group_name, $group_url, $sessions = array(), $user_timezone_pref = 'UTC', $event_timezone_string = 'UTC', $recipient_user_id = 0) {
        $brand = self::email_brand();
        $content_html = '<p>' . sprintf(
            /* translators: %s: group name, already in bold. */
            esc_html__( 'A new event has been posted in %s.', 'iarf-network' ),
            '<strong>' . esc_html( $group_name ) . '</strong>'
        ) . '</p>'
            . "<div style='font-size:17px; font-weight:700; color:#111827; margin:18px 0 8px;'>" . esc_html( $event_title ) . "</div>";
        if ( ! empty( $sessions ) ) {
            $content_html .= "<p style='margin-bottom:8px;'>" . esc_html( __( 'Sessions:', 'iarf-network' ) ) . "</p><ul style='margin:0 0 18px; padding-left:20px;'>";
            foreach ( $sessions as $session ) {
                $session_date = self::format_date_for_timezone( $session->start_date, $user_timezone_pref, $event_timezone_string, self::is_all_day_event( $session ), (int) $recipient_user_id );
                $title_parts = explode( ': ', (string) $session->title, 2 );
                $session_title = count( $title_parts ) > 1 ? $title_parts[1] : $title_parts[0];
                $content_html .= "<li style='margin-bottom:8px;'><strong>" . esc_html( $session_title ) . "</strong><br><span style='font-size:13px; color:#6B7280;'>" . esc_html( $session_date ) . "</span></li>";
            }
            $content_html .= '</ul>';
        } else {
            if ( ! empty( $event->recurrence_id ) ) $content_html .= "<p><em>" . esc_html( __( 'This is the first occurrence of a recurring event.', 'iarf-network' ) ) . "</em></p>";
            $content_html .= '<p><strong>' . esc_html( __( 'Date:', 'iarf-network' ) ) . '</strong> ' . esc_html( $event_start_date ) . '</p>';
        }
        if ( '' !== trim( (string) $event_description ) ) {
            $content_html .= "<p>" . nl2br( esc_html( $event_description ) ) . "</p>";
        }
        $view_label = __( 'View Event', 'iarf-network' );
        $content_html .= function_exists( 'iarf_build_html_email_cta_row' )
            ? iarf_build_html_email_cta_row( $event_url, $view_label )
            : "<p><a href='" . esc_url( $event_url ) . "'>" . esc_html( $view_label ) . "</a></p>";
        return iarf_get_email_template( [
            'title' => __( 'New group event', 'iarf-network' ),
            'preheader' => $event_title . ' · ' . $event_start_date,
            'header_label' => __( 'Calendar', 'iarf-network' ),
            'content' => $content_html,
            'footer_link' => $brand['preference_center_url'],
            'footer_text' => __( 'Manage Notification Settings', 'iarf-network' ),
            'footer_note' => sprintf(
                /* translators: 1: group name, 2: organisation name. */
                __( 'You received this email because you are a member of %1$s on %2$s.', 'iarf-network' ),
                $group_name,
                $brand['organisation_name']
            ),
        ] );
    }

    /**
     * The subject, plain-text part and HTML part of an event reminder, in the reader's language. The start is the calendar
     * wording of format_date_for_timezone(): a member reads it in their own zone, and a subscriber without an account in
     * the zone of their reminder.
     */
    private static function compose_reminder_mail($event, $event_url, $reader_zone_preference, $recipient_user_id, $set_by_group, $unsubscribe_reminders_url) {
        $all_day = self::is_all_day_event($event);
        $event_timezone = !empty($event->event_timezone) ? $event->event_timezone : 'UTC';
        $when = self::format_date_for_timezone($event->start_date, $reader_zone_preference, $event_timezone, $all_day, $recipient_user_id);
        $subject = sprintf( /* translators: 1: event title, 2: the start of the event, as a date for an all-day event or a date, time and zone. */ __('Reminder: %1$s, %2$s', 'iarf-network'), $event->title, $when );

        $message_text  = __('Hello,', 'iarf-network') . "\n\n";
        $message_text .= sprintf( /* translators: %s: event title, in single quotes. */ __("This is a reminder for the upcoming event: '%s'.", 'iarf-network'), $event->title ) . "\n\n";
        $message_text .= ( $all_day
            ? sprintf( /* translators: %s: the date of an all-day event, in its own calendar day. */ __('The event date is: %s.', 'iarf-network'), $when )
            : sprintf( /* translators: %s: the start of the event, with its date, time and zone. */ __('The event is scheduled to start on: %s.', 'iarf-network'), $when )
        ) . "\n\n";

        if (!empty($event->online_link)) {
            $message_text .= __('Join Online:', 'iarf-network') . ' ' . esc_url($event->online_link) . "\n\n";
        }

        $message_text .= __('For more details, visit the event page:', 'iarf-network') . "\n";
        $message_text .= $event_url . "\n\n";
        $brand = ( class_exists( 'IARF_Email_Brand' ) && method_exists( 'IARF_Email_Brand', 'organisation_name' ) )
            ? IARF_Email_Brand::organisation_name()
            : ( function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : 'Network' );
        $message_text .= __('Thank you,', 'iarf-network') . "\n" . $brand . "\n\n";

        if ($unsubscribe_reminders_url) {
            $message_text .= "-------------------------------------\n";
            $message_text .= __('To stop receiving all automatic reminders for future events, click here:', 'iarf-network') . ' ' . $unsubscribe_reminders_url . "\n";
        }

        return array(
            'subject' => $subject,
            'plain' => $message_text,
            'html' => self::get_html_reminder_email_template(
                $event->title,
                $when,
                $event_url,
                $event->online_link,
                $unsubscribe_reminders_url,
                $set_by_group
            ),
        );
    }

    private static function get_html_reminder_email_template($event_title, $event_start_time, $event_url, $online_link, $unsubscribe_reminders_url, $set_by_group = false) {
        $brand = self::email_brand();
        $content_html = '<p>' . esc_html( __( 'This is a reminder for the upcoming event:', 'iarf-network' ) ) . '</p>'
            . "<div style='font-size:17px; font-weight:700; color:#111827; margin:18px 0 8px;'>" . esc_html( $event_title ) . "</div>"
            . '<p><strong>' . esc_html( __( 'Date:', 'iarf-network' ) ) . '</strong> ' . esc_html( $event_start_time ) . '</p>';
        $secondary_button = [];
        $primary_link = $event_url;
        $primary_text = __( 'View Event', 'iarf-network' );
        if ( ! empty( $online_link ) ) {
            $primary_link = $online_link;
            $primary_text = __( 'Join Online', 'iarf-network' );
            $secondary_button = [ 'text' => __( 'View Event', 'iarf-network' ), 'link' => $event_url ];
        }
        $content_html .= function_exists( 'iarf_build_html_email_cta_row' )
            ? iarf_build_html_email_cta_row( $primary_link, $primary_text, $secondary_button )
            : "<p><a href='" . esc_url( $primary_link ) . "'>" . esc_html( $primary_text ) . "</a></p>";
        return iarf_get_email_template( [
            'title' => __( 'Event reminder', 'iarf-network' ),
            'preheader' => $event_title . ' · ' . $event_start_time,
            'header_label' => __( 'Calendar', 'iarf-network' ),
            'content' => $content_html,
            'footer_link' => $unsubscribe_reminders_url ?: '',
            'footer_text' => $unsubscribe_reminders_url ? __( 'Unsubscribe from automatic reminders', 'iarf-network' ) : sprintf(
                /* translators: %s: organisation name. */
                __( '%s Calendar', 'iarf-network' ),
                $brand['organisation_name']
            ),
            'footer_note' => $set_by_group
                ? sprintf(
                    /* translators: %s: organisation name. */
                    __( 'You received this email because an administrator of your group set a reminder for this event on %s.', 'iarf-network' ),
                    $brand['organisation_name']
                )
                : sprintf(
                    /* translators: %s: organisation name. */
                    __( 'You received this email because you asked to be reminded about this event on %s.', 'iarf-network' ),
                    $brand['organisation_name']
                ),
        ] );
    }

}
