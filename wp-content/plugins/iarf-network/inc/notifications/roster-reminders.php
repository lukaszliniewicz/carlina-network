<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Roster Reminders Cron Job
 * Checks for upcoming roster items and sends notifications to volunteers.
 */

// Register the hourly cron event if it doesn't exist
add_action( 'wp', 'iarf_schedule_roster_reminders_cron' );
function iarf_schedule_roster_reminders_cron() {
    if ( ! wp_next_scheduled( 'iarf_roster_reminders_cron' ) ) {
        wp_schedule_event( time(), 'hourly', 'iarf_roster_reminders_cron' );
    }
}

add_action( 'iarf_roster_reminders_cron', 'iarf_process_roster_reminders' );

function iarf_roster_reminder_parse_utc( $value ) {
    if ( ! is_string( $value ) || trim( $value ) === '' ) return null;

    try {
        return new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
    } catch ( Exception $e ) {
        return null;
    }
}

/**
 * Returns true when an item is inside its reminder window. An active time range
 * remains eligible so participants assigned after the range starts are not skipped.
 */
function iarf_roster_reminder_is_due( $item_date, $item_end_date, $reminder_hours, $now = null ) {
    $start = iarf_roster_reminder_parse_utc( $item_date );
    if ( ! $start ) return false;

    $now_timestamp = $now instanceof DateTimeInterface ? $now->getTimestamp() : time();
    $start_timestamp = $start->getTimestamp();

    if ( $start_timestamp > $now_timestamp ) {
        $seconds_until_start = $start_timestamp - $now_timestamp;
        return $seconds_until_start <= max( 0, (int) $reminder_hours ) * 3600;
    }

    $end = iarf_roster_reminder_parse_utc( $item_end_date );
    return $end && $end->getTimestamp() > $now_timestamp;
}

/**
 * Formats a duty period or an event time for one member. A duty is named by its
 * days in the item's zone, without clock times. An event time reads in the
 * member's zone, with the item's own clock time in brackets when it differs.
 */
function iarf_format_roster_reminder_period( $item_date, $item_end_date, $timezone = 'UTC', $container_type = 'schedule', $user_id = 0 ) {
    $start = iarf_roster_reminder_parse_utc( $item_date );
    if ( ! $start ) return (string) $item_date;

    $zone = iarf_canonical_iana_timezone( (string) $timezone );
    if ( '' === $zone ) $zone = 'UTC';
    $end = iarf_roster_reminder_parse_utc( $item_end_date );
    if ( $end && $end->getTimestamp() < $start->getTimestamp() ) $end = null;

    if ( in_array( $container_type, [ 'duty_roster', 'roster' ], true ) ) {
        $local_zone = new DateTimeZone( $zone );
        return iarf_calendar_time_wording(
            $start->setTimezone( $local_zone )->format( 'Y-m-d' ),
            true,
            $zone,
            (int) $user_id,
            $end ? $end->setTimezone( $local_zone )->format( 'Y-m-d' ) : ''
        );
    }

    return iarf_calendar_time_wording(
        $start->format( 'Y-m-d H:i:s' ),
        false,
        $zone,
        (int) $user_id,
        $end ? $end->format( 'Y-m-d H:i:s' ) : ''
    );
}

/**
 * Return the participant address only when the roster email can be handed to
 * the delivery kernel safely. Operational-roster mail is a mandatory stream,
 * so this intentionally does not consult optional/global notification
 * preferences; the email kernel remains responsible for protected safety
 * suppressions and transport policy.
 */
function iarf_roster_reminder_valid_email( $user_data ) {
    if ( ! is_array( $user_data ) || ! function_exists( 'is_email' ) ) return '';

    $email = trim( (string) ( $user_data['email'] ?? '' ) );
    if ( '' === $email ) return '';

    $validated = is_email( $email );
    return is_string( $validated ) ? $validated : '';
}

/** The start instant of a duty, in UTC. A notified mark and a ledger entry belong to this instant. */
function iarf_roster_reminder_start_key( $item_date ): string {
    $start = iarf_roster_reminder_parse_utc( $item_date );
    return $start ? $start->format( 'Y-m-d\TH:i:s\Z' ) : (string) $item_date;
}

/**
 * The delivery ledger identity of one duty reminder: the item, the role and the start
 * instant. A second role of the same person and a moved duty each get their own reminder.
 */
function iarf_roster_reminder_identity( int $item_id, string $role, string $start_key ): int {
    return hexdec( substr( hash( 'sha256', implode( '|', array( 'roster_reminder', $item_id, $role, $start_key ) ) ), 0, 15 ) );
}

/**
 * Sends one participant's duty reminder by each enabled channel, in the recipient's
 * language. Returns true when a channel is still owed, so the duty stays unmarked for
 * the next run. Call it inside the recipient's mail locale.
 */
function iarf_deliver_roster_reminder( $item, string $role, array $user_data, array $context ): bool {
    $user_id = (int) $context['user_id'];
    $identity = (int) $context['identity'];
    // The name and the address are the account's own, as they are now: a copy made when the duty was assigned
    // goes stale when the member changes either. A role without an account is never reached here.
    $account = get_userdata( $user_id );
    $user_data['name'] = $account && '' !== (string) ( $account->display_name ?? '' ) ? (string) $account->display_name : (string) ( $user_data['name'] ?? '' );
    $item_name = '' !== $context['item_name']
        ? $context['item_name']
        : (string) ( $item->item_name_singular ?: __( 'Roster item', 'iarf-network' ) );
    $group_name = '' !== $context['group_name'] ? $context['group_name'] : __( 'the group', 'iarf-network' );
    $roster_link = $context['roster_link'];
    $date_label = ! empty( $item->item_end_date ) ? __( 'Date range', 'iarf-network' ) : __( 'Date', 'iarf-network' );
    $date_string = iarf_format_roster_reminder_period( $item->item_date, $item->item_end_date, $item->timezone, $item->container_type, $user_id );

    // 1. Email
    $subject = sprintf( __( 'Upcoming Volunteer Roster: %s', 'iarf-network' ), wp_strip_all_tags( $item_name ) );
    $brand = function_exists( 'iarf_email_effective_brand' )
        ? iarf_email_effective_brand()
        : [ 'organisation_name' => 'Network' ];
    $organisation_name = trim( (string) ( $brand['organisation_name'] ?? 'Network' ) ) ?: 'Network';
    $author_name = $organisation_name . ' Roster System';

    $content = sprintf(
        '<p style="font-size: 16px; margin-bottom: 20px;">%1$s</p>'
        . '<p>%2$s</p>'
        . '<div style="background-color:#F9FAFB; border-left: 4px solid ' . IARF_Email_Brand::accent_colour() . '; padding:15px; margin: 25px 0; color: #374151;">'
        . '<strong>%3$s</strong> %4$s<br>'
        . '<strong>%5$s:</strong> %6$s<br>'
        . '</div>'
        . '<p>%7$s</p>',
        esc_html( sprintf( __( 'Dear %s,', 'iarf-network' ), (string) ( $user_data['name'] ?? '' ) ) ),
        sprintf(
            __( 'This is a reminder that you are scheduled for the role of %1$s in %2$s\'s "%3$s" roster.', 'iarf-network' ),
            '<strong>' . esc_html( $role ) . '</strong>',
            '<strong>' . esc_html( $group_name ) . '</strong>',
            esc_html( (string) $item->roster_name )
        ),
        esc_html( __( 'Item:', 'iarf-network' ) ),
        esc_html( $item_name ),
        esc_html( $date_label ),
        esc_html( $date_string ),
        esc_html( __( 'Thank you for volunteering!', 'iarf-network' ) )
    );

    // The roster email is mandatory. An absent/invalid address or an
    // unavailable mail pipeline must leave the participant retryable;
    // otherwise a later address correction would never be picked up.
    $email_delivery_complete = false;
    $roster_email = iarf_roster_reminder_valid_email( [ 'email' => $account ? (string) $account->user_email : '' ] );
    $email_attempts_exhausted = function_exists( 'iarf_notification_delivery_attempts_exhausted' )
        && iarf_notification_delivery_attempts_exhausted( 'roster_reminder', $identity, $user_id, 'email', 5 );
    if (
        function_exists('iarf_send_html_email')
        && '' !== $roster_email
        && ! $email_attempts_exhausted
    ) {
        $target_user = get_userdata( $user_id );
        $email_delivery_complete = iarf_notification_deliver_once( 'roster_reminder', $identity, $user_id, 'email', function() use ( $roster_email, $subject, $author_name, $content, $roster_link, $target_user, $organisation_name ) {
            return iarf_send_notification_email( [
                'stream' => 'operational_roster',
                'to' => $roster_email,
                'subject' => $subject,
                'display_title' => __( 'Upcoming roster duty', 'iarf-network' ),
                'header_label' => __( 'Roster', 'iarf-network' ),
                'preheader' => sprintf( __( 'A reminder about your upcoming %s roster commitment.', 'iarf-network' ), $organisation_name ),
                'author_name' => $author_name,
                'content' => $content,
                'link' => $roster_link,
                'button_text' => __( 'View Roster', 'iarf-network' ),
                'target_user' => $target_user,
                'show_author_header' => false,
            ] );
        } );
    }
    $delivery_failed = ! $email_delivery_complete;

    // 2. Send Push Notification
    if ( function_exists('iarf_send_web_push') && iarf_notification_channel_is_enabled( $user_id, 'push', (int) $item->group_id, 'transactional' ) ) {
        $push_payload = array(
            'title' => __( 'Upcoming Roster Duty', 'iarf-network' ),
            'body' => sprintf(
                __( 'Reminder: You are %1$s for %2$s in %3$s.', 'iarf-network' ),
                wp_strip_all_tags( $role ),
                wp_strip_all_tags( $item_name ),
                wp_strip_all_tags( $group_name )
            ),
            'url' => $roster_link,
            'icon' => get_site_icon_url(192)
        );
        $delivery_failed = ! iarf_notification_deliver_once( 'roster_reminder', $identity, $user_id, 'push', function() use ( $user_id, $push_payload ) {
            return iarf_send_web_push( $user_id, $push_payload );
        } ) || $delivery_failed;
    }

    // 3. BuddyPress In-App Notification
    if ( function_exists('bp_notifications_add_notification') && iarf_notification_channel_is_enabled( $user_id, 'in_app', (int) $item->group_id, 'transactional' ) ) {
        $delivery_failed = ! iarf_notification_deliver_once( 'roster_reminder', $identity, $user_id, 'in_app', function() use ( $user_id, $item ) {
            return bp_notifications_add_notification( array(
                'user_id'           => $user_id,
                'item_id'           => $item->group_id,
                'secondary_item_id' => $item->id,
                'component_name'    => 'groups',
                'component_action'  => 'roster_reminder',
                'date_notified'     => bp_core_current_time(),
                'is_new'            => 1,
            ) );
        } ) || $delivery_failed;
    }

    return $delivery_failed;
}

function iarf_process_roster_reminders() {
    $items = class_exists( 'IARF_Events_Repository' )
        ? IARF_Events_Repository::roster_items_due_for_reminders()
        : array();
    if ( empty( $items ) ) return;

    $now = new DateTime('now', new DateTimeZone('UTC'));

    foreach ( $items as $item ) {
        // Parse participants JSON
        $participants = json_decode( $item->participants, true );
        if ( empty( $participants ) || ! is_array( $participants ) ) continue;

        $reminder_hours = isset( $item->reminder_hours_before ) ? (int) $item->reminder_hours_before : 24;

        if ( iarf_roster_reminder_is_due( $item->item_date, $item->item_end_date, $reminder_hours, $now ) ) {
            $group = function_exists('groups_get_group') ? groups_get_group( array( 'group_id' => $item->group_id ) ) : null;
            $group_name = $group ? (string) $group->name : '';

            // Build the roster link
            $roster_link = '';
            if ( $group && function_exists('bp_get_group_url') ) {
                $roster_link = bp_get_group_url( $group ) . 'roster/';
            } else {
                $roster_link = home_url( '/network/' );
            }

            $item_name = trim( (string) $item->item_name );

            // A duty is reminded for the start it has now; a moved duty is reminded again.
            $start_key = iarf_roster_reminder_start_key( $item->item_date );
            $reminded = array();
            foreach ( $participants as $role => $user_data ) {
                if ( ! is_array( $user_data ) || empty( $user_data['id'] ) ) continue;

                // A mark made for an earlier start does not stand. A mark without a start predates the
                // check and stands, so a deploy does not repeat reminders already sent.
                if ( ! empty( $user_data['notified'] ) && ( ! isset( $user_data['notified_for'] ) || (string) $user_data['notified_for'] === $start_key ) ) continue;

                $user_id = (int) $user_data['id'];
                $role_name = (string) $role;
                $delivery_failed = IARF_Mail_Locale::in_locale( $user_id, static function() use ( $item, $role_name, $user_data, $user_id, $group_name, $item_name, $roster_link, $start_key ) {
                    return iarf_deliver_roster_reminder( $item, $role_name, $user_data, array(
                        'user_id'     => $user_id,
                        'identity'    => iarf_roster_reminder_identity( (int) $item->id, $role_name, $start_key ),
                        'group_name'  => $group_name,
                        'item_name'   => $item_name,
                        'roster_link' => $roster_link,
                    ) );
                } );
                if ( ! $delivery_failed ) {
                    $reminded[ $role_name ] = $user_id;
                }
            }

            // The marks go onto the duties as they stand now, not as they were read at the start of the run.
            if ( $reminded ) {
                IARF_Events_Repository::mark_roster_roles_notified( (int) $item->id, $reminded, $start_key );
            }
        }
    }
}
