<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** A meeting link independent of feed publication or calendar export. */
function iarf_meeting_reminder_url( $meeting ) {
    if ( ! is_object( $meeting ) || empty( $meeting->id ) || empty( $meeting->group_id ) ) return '';
    $group = groups_get_group( [ 'group_id' => (int) $meeting->group_id ] );
    if ( empty( $group->slug ) ) return '';
    return home_url( '/network/groups/' . rawurlencode( (string) $group->slug ) . '/meetings/' . (int) $meeting->id );
}

/** Channel transport; eligibility and once-only delivery are owned by the scheduler. */
function iarf_send_meeting_reminder_channel( $channel, $recipient_id, $meeting, $occurrence ) {
    $user = get_userdata( (int) $recipient_id );
    $url = iarf_meeting_reminder_url( $meeting );
    if ( ! $user || '' === $url ) return false;

    return IARF_Mail_Locale::in_locale( (int) $recipient_id, static function() use ( $channel, $recipient_id, $meeting, $occurrence, $user, $url ) {
        $title = wp_strip_all_tags( (string) $meeting->title );
        try {
            $when = iarf_calendar_time_wording( (string) $meeting->start_at, false, (string) $meeting->timezone, (int) $recipient_id );
        } catch ( Throwable $error ) {
            return false;
        }
        $starts = sprintf( __( '%1$s starts %2$s.', 'iarf-network' ), $title, $when );

        if ( 'push' === $channel ) {
            return function_exists( 'iarf_send_web_push' ) && iarf_send_web_push( (int) $recipient_id, [
                'title' => __( 'Meeting reminder', 'iarf-network' ), 'body' => $starts,
                'url' => $url, 'icon' => get_site_icon_url( 192 ),
                'tag' => 'meeting-reminder-' . (int) $occurrence->id,
            ] );
        }
        if ( 'in_app' === $channel ) {
            return function_exists( 'bp_notifications_add_notification' ) && (bool) bp_notifications_add_notification( [
                'user_id' => (int) $recipient_id, 'item_id' => (int) $meeting->id,
                'secondary_item_id' => (int) $occurrence->id, 'component_name' => 'groups',
                'component_action' => 'meeting_reminder', 'date_notified' => current_time( 'mysql', true ),
                'is_new' => 1, 'allow_duplicate' => true,
            ] );
        }
        if ( 'email' !== $channel || ! is_email( $user->user_email ) || ! class_exists( 'IARF_Email_Delivery_Service' ) ) return false;

        $content = '<p>' . sprintf( __( 'Hi %s,', 'iarf-network' ), esc_html( $user->display_name ) ) . '</p>'
            . '<p>' . sprintf( __( 'A reminder that %1$s starts %2$s.', 'iarf-network' ), '<strong>' . esc_html( $title ) . '</strong>', esc_html( $when ) ) . '</p>';
        if ( ! empty( $meeting->description ) ) $content .= wpautop( wp_kses_post( $meeting->description ) );
        $artifacts = ( new IARF_Meeting_Artifact_Read_Store() )->rows( (int) $meeting->id, (int) $meeting->group_id );
        if ( is_wp_error( $artifacts ) ) return false;
        $links = [];
        $service = new IARF_Meetings_Service();
        foreach ( $artifacts as $artifact ) {
            $payload = $service->get_artifact_payload( $artifact );
            // A file stored here is reached through the meeting's page, where each member's own access is checked.
            $link = ( $payload['url'] ?? '' ) ?: ( ( $payload['provider'] ?? '' ) === 'local' ? $url : '' );
            if ( '' === $link ) continue;
            $label = ( $payload['title'] ?? '' ) ?: ( ( $payload['file_name'] ?? '' ) ?: ( $payload['kind'] ?? __( 'Document', 'iarf-network' ) ) );
            $links[] = '<li><a href="' . esc_url( $link ) . '">' . esc_html( $label ) . '</a></li>';
        }
        if ( $links ) $content .= '<h3>' . esc_html( __( 'Meeting materials', 'iarf-network' ) ) . '</h3><ul>' . implode( '', $links ) . '</ul>';
        $join_link = (string) ( $meeting->zoom_join_url ?? '' );
        $join = '';
        if ( '' !== $join_link && strtotime( (string) $meeting->start_at . ' UTC' ) - time() <= HOUR_IN_SECONDS ) {
            $join = iarf_build_html_email_cta_row( esc_url( $join_link ), __( 'Join meeting', 'iarf-network' ) );
            if ( ! empty( $meeting->zoom_passcode ) ) {
                $join .= '<p>' . esc_html( sprintf( __( 'Passcode: %s', 'iarf-network' ), (string) $meeting->zoom_passcode ) ) . '</p>';
            }
        }
        $content .= $join . iarf_build_html_email_cta_row( $url, __( 'View meeting', 'iarf-network' ) );
        // The reply links sit under the button. A person who may not answer gets none, in the HTML or in the text part.
        $reply_html = iarf_email_meeting_reply_row( (int) $meeting->id, (int) $recipient_id, $url );
        $notice = '<p>' . esc_html( __( 'You received this reminder because the meeting organiser enabled automatic reminders. Your notification preferences apply.', 'iarf-network' ) ) . '</p>';
        // The addresses of the buttons and materials stand beside their words.
        $plain_text = IARF_Outbound_Email::plain_text_from_html( $content );
        if ( '' !== $reply_html ) $plain_text .= "\n\n" . iarf_build_plain_email_reply_text( $url );
        $plain_text .= "\n\n" . IARF_Outbound_Email::plain_text_from_html( $notice );
        $content .= $reply_html . $notice;
        $html = iarf_get_email_template( [
            'title' => $title, 'header_label' => __( 'Meeting reminder', 'iarf-network' ),
            'preheader' => $starts, 'content' => $content,
            'footer_link' => home_url( '/network/members/' . rawurlencode( $user->user_nicename ) . '/settings/notifications' ), 'footer_text' => __( 'Notification preferences', 'iarf-network' ),
        ] );
        $email = new IARF_Outbound_Email( [
            'stream' => 'reminder', 'to' => $user->user_email, 'subject' => sprintf( __( 'Reminder: %s', 'iarf-network' ), $title ),
            'html' => $html, 'plain_text' => $plain_text,
            'recipient_user_id' => (int) $recipient_id,
            'metadata' => [ 'meeting_reminder' => true, 'meeting_id' => (int) $meeting->id, 'reminder_id' => (int) $occurrence->id ],
        ] );
        return IARF_Email_Delivery_Service::dispatch( $email );
    } );
}
