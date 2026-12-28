<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/after-response.php';
require_once dirname( __DIR__ ) . '/services/class-messaging-notice.php';

require_once dirname( __DIR__ ) . '/plain-text.php';
require_once __DIR__ . '/class-mail-locale.php';

/**
 * A withdrawn or pending account keeps its conversation rows, so membership
 * alone does not decide who is written to by email or push. A missing approval
 * check counts as no approval.
 */
function iarf_chat_recipient_may_be_notified( $user_id ) {
    return function_exists( 'iarf_user_is_approved' ) && iarf_user_is_approved( (int) $user_id );
}

/**
 * The title and body of a chat push. With the text switch off the push names the sender and leaves the
 * text out; a one-to-one push then has no body, because its title already says who wrote.
 */
function iarf_chat_push_copy( $is_group, $thread_subject, $sender_name, $snippet, $show_text ) {
    if ( $is_group ) {
        $title = $thread_subject ? $thread_subject : __( 'Group Message', 'iarf-network' );
        if ( ! $show_text ) {
            /* translators: %s: sender display name. */
            return [ 'title' => $title, 'body' => sprintf( __( 'New Message from %s', 'iarf-network' ), $sender_name ) ];
        }
        /* translators: 1: sender display name, 2: message snippet. */
        return [ 'title' => $title, 'body' => sprintf( __( '%1$s: "%2$s"', 'iarf-network' ), $sender_name, $snippet ) ];
    }
    /* translators: %s: sender display name. */
    return [ 'title' => sprintf( __( 'New Message from %s', 'iarf-network' ), $sender_name ), 'body' => $show_text ? $snippet : '' ];
}

/**
 * How long one chat push waits for each device. A device that does not answer in this time is sent
 * the message again by the retry worker, so one slow push service does not hold the queue.
 */
const IARF_CHAT_PUSH_TIMEOUT_SECONDS = 5;

/** The members of one push job. A message to a larger conversation is planned as several jobs. */
const IARF_CHAT_PUSH_BATCH_SIZE = 50;

/** Seconds before a batch's job runs. The run after the response sends the batch first; the job takes what it did not reach. */
const IARF_CHAT_PUSH_AFTER_RESPONSE_DELAY = 90;

/**
 * What the pushes about one message share: the sender, the excerpt and the conversation's name. Null when
 * the message is no longer in the conversation.
 */
function iarf_chat_push_facts( $thread_id, $msg_id ) {
    global $wpdb;

    $message = $wpdb->get_row( $wpdb->prepare(
        "SELECT sender_id, content, type FROM {$wpdb->prefix}iarf_chat_messages WHERE id = %d AND thread_id = %d",
        $msg_id,
        $thread_id
    ) );
    if ( ! $message ) return null;

    // The thread subject and the message itself are people's words, kept as written.
    $thread_subject = $wpdb->get_var( $wpdb->prepare( "SELECT subject FROM {$wpdb->prefix}iarf_chat_threads WHERE id = %d", $thread_id ) );
    $participant_count = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d",
        $thread_id
    ) );

    return [
        'thread_id'      => (int) $thread_id,
        'is_group'       => $participant_count > 2,
        'thread_subject' => $thread_subject,
        'sender_name'    => bp_core_get_user_displayname( (int) $message->sender_id ),
        // The text is taken from the stored message when the push is written, in each recipient's language.
        'message_type'   => (string) ( $message->type ?? '' ),
        'message_content' => $message->content,
        'link'           => home_url( '/network/messages/?thread_id=' . (int) $thread_id ),
        'icon'           => get_avatar_url( (int) $message->sender_id ),
    ];
}

/**
 * One member's push, written from the shared facts. The caller runs it inside the recipient's locale.
 */
function iarf_chat_push_payload_for( array $facts, $recipient_id ) {
    $show_text = iarf_member_shows_message_text( $recipient_id );
    $snippet = IARF_Messaging_Notice::snippet( $facts['message_type'], $facts['message_content'], 20 );
    $copy = iarf_chat_push_copy( $facts['is_group'], $facts['thread_subject'], $facts['sender_name'], $snippet, $show_text );
    return [
        'title' => $copy['title'],
        'body'  => $copy['body'],
        'url'   => $facts['link'],
        'icon'  => $facts['icon'],
        'tag'   => 'thread-' . $facts['thread_id'],
    ];
}

/**
 * 1. TRIGGER (runs in the message request). It only plans the work, so the request answers before any push
 * goes out. The members with push on are planned in batches of fifty, one job per batch. Each member who
 * wants each message mailed at once is planned one mail check per conversation, not one per message.
 */
function iarf_chat_trigger_notifications($thread_id, $msg_id, $sender_id) {
    global $wpdb;
    $thread_id = (int) $thread_id;
    $msg_id = (int) $msg_id;

    $recipients = $wpdb->get_col( $wpdb->prepare(
        "SELECT user_id FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d AND user_id != %d",
        $thread_id, (int) $sender_id
    ));

    $push_ids = [];
    $mail_ids = [];
    foreach ( $recipients as $recipient_id ) {
        $recipient_id = (int) $recipient_id;
        if ( ! iarf_chat_recipient_may_be_notified( $recipient_id ) ) continue;

        if ( iarf_notification_channel_is_enabled( $recipient_id, 'push', 0, 'message' ) ) {
            $push_ids[] = $recipient_id;
        }
        $message_prefs = iarf_notification_resolve_channel_preferences( $recipient_id, 0, 'message' );
        if ( 'immediate' === $message_prefs['email_frequency'] ) {
            $mail_ids[] = $recipient_id;
        }
    }

    // A. WEB PUSH. Each batch is also collected for the run after the response (after-response.php). Its job, due 90
    // seconds later, is the fallback for the members that run does not reach. The ledger keeps one push per message and
    // member, so whichever run reaches a member first sends it, and the other skips it.
    foreach ( array_chunk( $push_ids, IARF_CHAT_PUSH_BATCH_SIZE ) as $batch ) {
        $job_args = [ $thread_id, $msg_id, $batch ];
        $after_response = iarf_run_after_response( static function () use ( $job_args ) {
            iarf_process_chat_push( $job_args[0], $job_args[1], $job_args[2], true );
        } );
        iarf_notification_schedule_action( 'iarf_async_chat_push', $job_args, $after_response ? IARF_CHAT_PUSH_AFTER_RESPONSE_DELAY : 0 );
    }

    // B. MAIL CHECK (5 minute delay). It reads the unread messages when it runs, so a message that arrives
    // while it waits is mailed by it. One check stays pending per member and conversation.
    foreach ( $mail_ids as $recipient_id ) {
        iarf_notification_schedule_action( 'iarf_async_chat_mail_check', [ $thread_id, $recipient_id, 0 ], 5 * MINUTE_IN_SECONDS );
    }
}

/**
 * 2. PUSH JOB. Sends one message's push to each member of a batch, each once, through the delivery ledger.
 * While it runs, the batch keeps a watchdog queued, so a run that dies part-way is taken up again. The watchdog
 * also stays when a member could not be claimed in the ledger, so that member is taken up again.
 *
 * The run after the response ($after_response) does the same work, but it stops between two members when the
 * shared budget is used up, and it arms no watchdog: the job planned for the batch is its fallback. It returns
 * true only when the whole batch was handled, and then it removes that job.
 */
function iarf_process_chat_push( $thread_id, $msg_id, $recipient_ids = [], $after_response = false ) {
    $thread_id = (int) $thread_id;
    $msg_id = (int) $msg_id;
    $recipient_ids = array_values( array_map( 'intval', (array) $recipient_ids ) );
    $job_args = [ $thread_id, $msg_id, $recipient_ids ];

    $watchdog_armed = ! $after_response && iarf_notification_batch_watchdog_start( 'iarf_async_chat_push', $job_args );
    $complete = true;
    $facts = iarf_chat_push_facts( $thread_id, $msg_id );
    if ( null !== $facts && $recipient_ids !== [] ) {
        foreach ( iarf_chat_still_in_thread( $thread_id, $recipient_ids ) as $recipient_id ) {
            if ( $after_response && iarf_after_response_budget_left() <= 0 ) {
                $complete = false;
                break;
            }
            if ( ! iarf_chat_push_to_member( $facts, $msg_id, $recipient_id ) ) {
                $complete = false;
            }
        }
    }

    if ( $complete ) {
        if ( $watchdog_armed ) iarf_notification_batch_watchdog_stop( 'iarf_async_chat_push', $job_args );
        // Removes the job that was planned for this batch (the earliest pending job with these arguments).
        if ( $after_response ) iarf_notification_batch_watchdog_stop( 'iarf_async_chat_push', $job_args );
    }
    return $complete;
}

/**
 * The members of a batch who are still in the conversation, read in one query. A member who left after
 * the batch was planned is not sent the message, and nor is a member whose approval has gone.
 */
function iarf_chat_still_in_thread( $thread_id, array $recipient_ids ) {
    global $wpdb;

    $placeholders = implode( ',', array_fill( 0, count( $recipient_ids ), '%d' ) );
    $in_thread = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
        "SELECT user_id FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d AND user_id IN ({$placeholders})",
        $thread_id,
        ...$recipient_ids
    ) ) );

    return array_values( array_filter( $recipient_ids, static fn( int $id ): bool => in_array( $id, $in_thread, true ) ) );
}

/**
 * Sends one member the push of one message, through the ledger. Once the devices have been tried the member is
 * settled: a later run skips it, and only the devices that did not accept the message are sent it again, by the
 * retry. Returns false when the ledger could not be written, so nothing was sent and the batch keeps its watchdog.
 */
function iarf_chat_push_to_member( array $facts, $msg_id, $recipient_id ) {
    if ( ! iarf_chat_recipient_may_be_notified( $recipient_id ) ) return true;
    if ( ! iarf_notification_channel_is_enabled( $recipient_id, 'push', 0, 'message' ) ) return true;

    $push_failed = [];
    $push_accepted = [];
    // Written in the recipient's language inside the step that sends it, as the immediate push always was.
    $sent = iarf_notification_deliver_once( 'chat_message', $msg_id, $recipient_id, 'push', function() use ( $facts, $recipient_id, &$push_failed, &$push_accepted ) {
        return IARF_Mail_Locale::in_locale( $recipient_id, static function() use ( $facts, $recipient_id, &$push_failed, &$push_accepted ) {
            $result = iarf_web_push_deliver( $recipient_id, iarf_chat_push_payload_for( $facts, $recipient_id ), [], IARF_CHAT_PUSH_TIMEOUT_SECONDS );
            $push_failed = $result['failed'];
            $push_accepted = $result['accepted'];
            return true;
        } );
    } );

    if ( $push_failed !== [] ) {
        if ( $push_accepted === [] ) {
            // No device has the message yet. The row is settled as skipped, which the ledger never reclaims, so a later
            // run cannot send the devices a second copy while their retries are still queued.
            iarf_notification_finish_delivery( 'chat_message', $msg_id, $recipient_id, 'push', true, 'No device accepted the push yet; the device retries carry it.', 'skipped' );
        }
        iarf_notification_schedule_retry( 'iarf_async_chat_push_retry', [ $facts['thread_id'], $msg_id, $recipient_id, 1, $push_failed ], 0 );
    }
    return (bool) $sent;
}
add_action( 'iarf_async_chat_push', 'iarf_process_chat_push', 10, 3 );

add_action( 'iarf_async_chat_push_retry', 'iarf_process_chat_push_retry', 10, 5 );

/**
 * 3. PUSH RETRY. Sends the chat push again to the devices in $device_ids, the ones that did not accept it. An empty
 * list sends nothing: the retry names the devices that failed, and an empty list would reach every device of the
 * member past the ledger.
 */
function iarf_process_chat_push_retry( $thread_id, $msg_id, $recipient_id, $attempt = 0, $device_ids = [] ) {
    global $wpdb;

    if ( ! is_array( $device_ids ) || [] === $device_ids ) return;

    if ( ! iarf_chat_recipient_may_be_notified( $recipient_id ) ) return;

    $is_participant = $wpdb->get_var( $wpdb->prepare(
        "SELECT 1 FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d AND user_id = %d LIMIT 1",
        $thread_id,
        $recipient_id
    ) );
    if ( ! $is_participant || ! iarf_notification_channel_is_enabled( $recipient_id, 'push', 0, 'message' ) ) return;

    $facts = iarf_chat_push_facts( (int) $thread_id, (int) $msg_id );
    if ( null === $facts ) return;

    // The retry goes straight to the devices, not through the delivery ledger: the ledger already
    // holds the first attempt's result, and it must not block the devices that still need the message.
    $result = IARF_Mail_Locale::in_locale( (int) $recipient_id, static function() use ( $facts, $recipient_id, $device_ids ) {
        return iarf_web_push_deliver(
            (int) $recipient_id,
            iarf_chat_push_payload_for( $facts, (int) $recipient_id ),
            is_array( $device_ids ) ? $device_ids : [],
            IARF_CHAT_PUSH_TIMEOUT_SECONDS
        );
    } );

    if ( $result['accepted'] !== [] ) {
        iarf_notification_finish_delivery( 'chat_message', (int) $msg_id, (int) $recipient_id, 'push', true );
    }
    if ( $result['failed'] ) {
        iarf_notification_schedule_retry(
            'iarf_async_chat_push_retry',
            [ (int) $thread_id, (int) $msg_id, (int) $recipient_id, (int) $attempt + 1, $result['failed'] ],
            $attempt
        );
    }
}

/**
 * 4. MAIL CHECK, from checks queued before the check became one per member and conversation. Those
 * carry a message and a send time, which the check no longer needs: it reads the conversation itself.
 */
add_action( 'iarf_async_chat_email_check', 'iarf_process_delayed_chat_email', 10, 5 );
add_action( 'iarf_async_chat_mail_check', 'iarf_process_chat_mail_check', 10, 3 );

function iarf_process_delayed_chat_email( $thread_id, $msg_id, $recipient_id, $sent_timestamp, $attempt = 0 ) {
    iarf_process_chat_mail_check( $thread_id, $recipient_id, $attempt );
}

/**
 * The messages from other members that a member has not read and has not been mailed yet, oldest first.
 */
function iarf_chat_pending_messages( $thread_id, $recipient_id, $last_read_mysql, $last_notified_msg_id, $last_notified ) {
    global $wpdb;

    $pending_sql = "SELECT m.*, u.display_name AS sender_name
        FROM {$wpdb->prefix}iarf_chat_messages m
        LEFT JOIN {$wpdb->users} u ON m.sender_id = u.ID
        WHERE m.thread_id = %d
        AND m.sender_id != %d
        AND m.created_at > %s";
    $pending_args = [ $thread_id, $recipient_id, $last_read_mysql ];

    if ( $last_notified_msg_id > 0 ) {
        $pending_sql .= " AND m.id > %d";
        $pending_args[] = $last_notified_msg_id;
    } elseif ( $last_notified ) {
        // Legacy fallback for users who received a single-message notification before per-message tracking existed.
        $pending_sql .= " AND m.created_at > %s";
        $pending_args[] = gmdate( 'Y-m-d H:i:s', (int) $last_notified );
    }

    $pending_sql .= " ORDER BY m.id ASC";

    return $wpdb->get_results( $wpdb->prepare( $pending_sql, ...$pending_args ) );
}

/**
 * Plans the mail check again. A check that keeps waiting ends six hours after the newest unread message was sent.
 */
function iarf_chat_mail_check_again( $thread_id, $recipient_id, $attempt, $delay, $newest_sent ) {
    $delay = max( 1, (int) $delay );
    if ( time() + $delay > (int) $newest_sent + 6 * HOUR_IN_SECONDS ) return false;

    return iarf_notification_schedule_action(
        'iarf_async_chat_mail_check',
        [ (int) $thread_id, (int) $recipient_id, (int) $attempt ],
        $delay
    );
}

/**
 * 5. MAIL CHECK. Mails a member the unread messages of one conversation as they stand when the check
 * runs. The check is planned once per member and conversation, so it finds every message that arrived
 * since the member last read the conversation, not only the message that planned it.
 */
function iarf_process_chat_mail_check( $thread_id, $recipient_id, $attempt = 0 ) {
    global $wpdb;

    $thread_id = (int) $thread_id;
    $recipient_id = (int) $recipient_id;
    if ( ! iarf_chat_recipient_may_be_notified( $recipient_id ) ) return;

    // --- CHECK 0: EMAIL FREQUENCY PREFERENCE ---
    $message_prefs = iarf_notification_resolve_channel_preferences( $recipient_id, 0, 'message' );

    // If set to 'daily' or 'none', do NOT send the immediate email.
    // The 'daily' case will be handled by the digest cron.
    if ( $message_prefs['email_frequency'] !== 'immediate' ) {
        return;
    }

    // --- CHECK 1: WHAT IS STILL UNREAD? ---
    // Fetch the user's last_read_at timestamp for this thread
    $last_read = $wpdb->get_var( $wpdb->prepare(
        "SELECT last_read_at FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d AND user_id = %d",
        $thread_id, $recipient_id
    ));
    if ( null === $last_read ) return;
    $last_read_mysql = $last_read ? $last_read : '1970-01-01 00:00:00';

    $last_notified_msg_key = 'iarf_chat_last_notified_msg_' . $thread_id;
    $last_notified_msg_id = (int) get_user_meta( $recipient_id, $last_notified_msg_key, true );
    $throttle_key = 'iarf_chat_cooldown_' . $thread_id;
    $last_notified = get_user_meta( $recipient_id, $throttle_key, true );

    $pending_messages = iarf_chat_pending_messages( $thread_id, $recipient_id, $last_read_mysql, $last_notified_msg_id, $last_notified );
    if ( empty( $pending_messages ) ) return; // Read, or already mailed.

    $newest_message = $pending_messages[ array_key_last( $pending_messages ) ];
    $newest_sent = strtotime( $newest_message->created_at . ' UTC' );

    // --- CHECK 2: IS USER CURRENTLY ONLINE? ---
    // If they are active on the socket right now, they see the toast/counter.
    // They may leave a little later, so the check comes back for them.
    if ( function_exists('iarf_is_user_online') && iarf_is_user_online($recipient_id) ) {
        iarf_chat_mail_check_again( $thread_id, $recipient_id, $attempt, 5 * MINUTE_IN_SECONDS, $newest_sent );
        return; // Abort
    }

    // --- CHECK 3: THROTTLING (Prevent Spam) ---
    // Don't send more than 1 email per 30 mins for the SAME thread.
    // NOTE: We clear this key via the API when the user opens the thread (in api-routes.php).
    if ( $last_notified && ( time() - $last_notified < 1800 ) ) {
        // A message sent during the pause is mailed once the pause is over.
        iarf_chat_mail_check_again( $thread_id, $recipient_id, $attempt, (int) $last_notified + 1800 - time(), $newest_sent );
        return; // Abort
    }

    // Everything from here is written in the recipient's language, inside
    // the switch, and the switch always restores before the retry below.
    $sent = IARF_Mail_Locale::in_locale( (int) $recipient_id, function() use ( $thread_id, $recipient_id, $throttle_key, $last_read_mysql, $last_notified_msg_key, $pending_messages ) {
        global $wpdb;
        // --- SEND EMAIL ---

        // Fetch Data
        $user = get_userdata( $recipient_id );
        if ( ! $user ) return true; // Nothing to send: the recipient is gone.
        $show_text = iarf_member_shows_message_text( $recipient_id );

        $latest_msg = end( $pending_messages );
        reset( $pending_messages );

        $first_msg = reset( $pending_messages );
        $thread = $wpdb->get_row( $wpdb->prepare( "SELECT subject FROM {$wpdb->prefix}iarf_chat_threads WHERE id = %d", $thread_id ) );

        if ( ! $latest_msg || ! $first_msg ) return true; // Nothing to send.

        $sender_name = $latest_msg->sender_name ? $latest_msg->sender_name : bp_core_get_user_displayname( $latest_msg->sender_id );
        $link = home_url( '/network/messages/?thread_id=' . $thread_id );

        $pending_count = count( $pending_messages );
        // With the text switch off the mail carries no words of the messages, attachments included.
        $pending_messages_html = $show_text ? "<div style='margin: 15px 0;'>" : '';
        $authorized_email_attachment_ids = [];

        foreach ( $show_text ? $pending_messages : [] as $pending_msg ) {
            $pending_sender_name = $pending_msg->sender_name ? $pending_msg->sender_name : bp_core_get_user_displayname( $pending_msg->sender_id );
            $pending_time = iarf_mail_moment_wording( (int) strtotime( $pending_msg->created_at . ' UTC' ), (int) $recipient_id );
            $pending_content = IARF_Messaging_Notice::row_html( (string) ( $pending_msg->type ?? '' ), $pending_msg->content ) ?? wpautop( wp_kses_post( IARF_Quote_Heading::for_mail( (string) $pending_msg->content ) ) );
            $pending_content = iarf_prepare_chat_email_content( $pending_content, (int) $pending_msg->sender_id, $authorized_email_attachment_ids );

            $pending_messages_html .= "
                <div style='background: #f9f9f9; padding: 15px; border-left: 4px solid " . IARF_Email_Brand::accent_colour() . "; margin-bottom: 12px; color: #374151;'>
                    <div style='font-size: 12px; font-weight: bold; color: #111827; margin-bottom: 6px;'>
                        " . esc_html( $pending_sender_name ) . " <span style='font-weight: normal; color: #9CA3AF; font-size: 11px;'>&bull; " . esc_html( $pending_time ) . "</span>
                    </div>
                    <div style='font-size: 15px; color: #374151; line-height: 1.6;'>
                        {$pending_content}
                    </div>
                </div>";
        }

        if ( $show_text ) $pending_messages_html .= "</div>";
    
        // --- NEW: FETCH HISTORY ---
        // Get 10 messages BEFORE the first pending unread message.
        // Earlier messages are written out only when the member has not read them, as context for the new
        // ones, and never while the text stays out of mail.
        $history_rows = [];
        if ( $show_text ) {
            $history_rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_chat_messages
                 WHERE thread_id = %d AND id < %d AND created_at > %s
                 ORDER BY created_at DESC LIMIT 10",
                $thread_id, $first_msg->id, $last_read_mysql
            ));
        }

        // Sort chronologically (Oldest -> Newest)
        $history_rows = array_reverse( $history_rows );
        $history_items = [];

        foreach ( $history_rows as $row ) {
            $is_me = ( $row->sender_id == $recipient_id ); // "Me" is the recipient of the email
            $name = $is_me ? __( 'You', 'iarf-network' ) : bp_core_get_user_displayname( $row->sender_id );
        
            $history_items[] = [
                'name' => $name,
                'content' => IARF_Messaging_Notice::row_html( (string) ( $row->type ?? '' ), $row->content ) ?? IARF_Quote_Heading::for_mail( (string) $row->content ),
                'date' => iarf_mail_moment_wording( (int) strtotime( $row->created_at . ' UTC' ), (int) $recipient_id ),
                'is_me' => $is_me
            ];
        }

        $history_html = iarf_build_conversation_history_html( $history_items );

        // --- DETERMINE GROUP SIZING FOR EMAIL SUBJECT/INTRO ---
        $participant_count = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d",
            $thread_id
        ));
        $is_group = $participant_count > 2;

        if ($is_group) {
            $thread_subject = ( $thread && $thread->subject ) ? (string) $thread->subject : '';
            $group_name_display = '' !== $thread_subject ? $thread_subject : __( 'your group', 'iarf-network' );
            if ( 1 === $pending_count ) {
                $subject = '' !== $thread_subject
                    ? sprintf(
                        /* translators: %s: conversation subject, as written by members. */
                        __( 'New message in %s', 'iarf-network' ),
                        $thread_subject
                    )
                    : sprintf(
                        /* translators: %s: sender display name. */
                        __( '%s sent a group message', 'iarf-network' ),
                        $sender_name
                    );
                /* translators: 1: sender display name, 2: conversation subject. */
                $intro_text = '<p>' . sprintf( __( '<strong>%1$s</strong> sent a message to %2$s:', 'iarf-network' ), esc_html( $sender_name ), esc_html( $group_name_display ) ) . '</p>';
            } else {
                $subject = '' !== $thread_subject
                    ? sprintf(
                        /* translators: 1: number of unread messages, 2: conversation subject. */
                        _n( '%d unread message in %s', '%d unread messages in %s', $pending_count, 'iarf-network' ),
                        $pending_count,
                        $thread_subject
                    )
                    : sprintf(
                        /* translators: %d: number of unread messages. */
                        _n( '%d unread message in a group conversation', '%d unread messages in a group conversation', $pending_count, 'iarf-network' ),
                        $pending_count
                    );
                /* translators: 1: number of unread messages, 2: conversation subject. */
                $intro_text = '<p>' . sprintf( _n( 'You have <strong>%1$d unread message</strong> in %2$s:', 'You have <strong>%1$d unread messages</strong> in %2$s:', $pending_count, 'iarf-network' ), $pending_count, esc_html( $group_name_display ) ) . '</p>';
            }
        } elseif ( 1 === $pending_count ) {
            /* translators: %s: sender display name. */
            $subject = sprintf( __( '%s sent you a message', 'iarf-network' ), $sender_name );
            /* translators: %s: sender display name. */
            $intro_text = '<p>' . sprintf( __( '<strong>%s</strong> sent you a message:', 'iarf-network' ), esc_html( $sender_name ) ) . '</p>';
        } else {
            /* translators: 1: number of unread messages, 2: sender display name. */
            $subject = sprintf( _n( '%1$d unread message from %2$s', '%1$d unread messages from %2$s', $pending_count, 'iarf-network' ), $pending_count, $sender_name );
            /* translators: 1: sender display name, 2: number of unread messages. */
            $intro_text = '<p>' . sprintf( _n( '<strong>%1$s</strong> sent you <strong>%2$d unread message</strong>:', '<strong>%1$s</strong> sent you <strong>%2$d unread messages</strong>:', $pending_count, 'iarf-network' ), esc_html( $sender_name ), $pending_count ) . '</p>';
        }

        if ( ! $show_text ) {
            // The subject already names the sender or the group and the count, so it stands in for the intro.
            $intro_text = '<p>' . esc_html( $subject ) . '</p>';
        }

        $reply_to = iarf_generate_reply_to( $recipient_id, 'message', $thread_id );

        $reply_tip_html = '';
        if ( $reply_to ) {
            if ( function_exists( 'iarf_build_html_email_reply_tip' ) ) {
                $reply_tip_html = iarf_build_html_email_reply_tip();
            }
        }
        $reply_button_html = function_exists( 'iarf_build_html_email_cta_row' )
            ? iarf_build_html_email_cta_row( $link, __( 'Reply in App', 'iarf-network' ) )
            : "<p><a href='" . esc_url( $link ) . "'>" . esc_html( __( 'Reply in App', 'iarf-network' ) ) . "</a></p>";
        $email_brand = function_exists( 'iarf_email_effective_brand' ) ? iarf_email_effective_brand() : [];
        $preference_center_url = ! empty( $email_brand['preference_center_url'] )
            ? $email_brand['preference_center_url']
            : home_url('/network/members/me/settings/notifications');

        $email_html = iarf_get_email_template([
            'title' => $is_group ? __( 'Group message', 'iarf-network' ) : __( 'New message', 'iarf-network' ),
            'preheader' => $subject,
            'header_label' => _x( 'Message', 'noun: chat email header label', 'iarf-network' ),
            'content' => "
                {$intro_text}

                {$pending_messages_html}

                {$reply_tip_html}
            
                {$reply_button_html}
            
                {$history_html}

                <p style='font-size:11px; color:#999; margin-top:30px; border-top:1px solid #eee; padding-top:10px;'>
                    " . esc_html( __( "You received this email because you were away. We won't email you again for this conversation for 30 minutes unless you reply.", 'iarf-network' ) ) . "
                </p>
            ",
            'footer_link' => $preference_center_url,
            'footer_text' => __( 'Manage Notification Settings', 'iarf-network' )
        ]);

        $headers = [ 'Content-Type: text/html; charset=UTF-8' ];

        $sent = iarf_notification_deliver_once( 'chat_message', (int) $latest_msg->id, $recipient_id, 'email', function() use ( $user, $subject, $email_html, $headers, $recipient_id, $authorized_email_attachment_ids, $reply_to ) {
            if ( ! class_exists( 'IARF_Email_Delivery_Service' ) || ! class_exists( 'IARF_Outbound_Email' ) ) {
                error_log( 'Email delivery kernel unavailable; chat notification was not submitted.' );
                return false;
            }
            return IARF_Email_Delivery_Service::dispatch( new IARF_Outbound_Email( [
                'stream' => 'conversation',
                'to' => $user->user_email,
                'subject' => $subject,
                'html' => $email_html,
                'headers' => $headers,
                'recipient_user_id' => $recipient_id,
                'reply_to' => $reply_to,
                'media' => [
                    'digest' => false,
                    'authorized_attachment_ids' => $authorized_email_attachment_ids,
                ],
            ] ) );
        } );
        if ( $sent ) {
            // Set Throttle
            update_user_meta( $recipient_id, $throttle_key, time() );
            update_user_meta( $recipient_id, $last_notified_msg_key, (int) $latest_msg->id );
        }
        return $sent;
    } );

    if ( ! $sent ) {
        iarf_notification_schedule_retry(
            'iarf_async_chat_mail_check',
            [ (int) $thread_id, (int) $recipient_id, (int) $attempt + 1 ],
            $attempt
        );
    }
}
