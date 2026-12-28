<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/services/class-quote-heading.php';

require_once __DIR__ . '/member-view.php';
require_once __DIR__ . '/class-mail-locale.php';
require_once __DIR__ . '/mention-audience.php';

/**
 * -----------------------------------------------------------------------
 *  ACTIVITY TRIGGERS & HOOKS
 * -----------------------------------------------------------------------
 */

// Trigger Custom Hook for Standard BP Updates (Named function so it can be unhooked during custom REST saves)
function iarf_trigger_new_activity_from_bp( $content, $user_id, $activity_id ) {
    do_action( 'iarf_new_activity', $activity_id );
}
add_action( 'bp_activity_posted_update', 'iarf_trigger_new_activity_from_bp', 10, 3 );

add_action( 'bp_activity_screen_notification_settings', function() {
    $send_post_shared = bp_get_user_meta( bp_displayed_user_id(), 'notification_activity_post_shared', true );
    if ( ! $send_post_shared ) {
        $send_post_shared = 'yes';
    }
    ?>
    <tr>
        <td></td>
        <td>A member shares one of your posts</td>
        <td class="yes"><input type="radio" name="notifications[notification_activity_post_shared]" id="notification-activity-post-shared-yes" value="yes" <?php checked( $send_post_shared, 'yes', true ); ?>/></td>
        <td class="no"><input type="radio" name="notifications[notification_activity_post_shared]" id="notification-activity-post-shared-no" value="no" <?php checked( $send_post_shared, 'no', true ); ?>/></td>
    </tr>
    <?php
} );

const IARF_ACTIVITY_NOTIFICATION_MEDIA_RETRY_LIMIT = 5;
const IARF_ACTIVITY_NOTIFICATION_MEDIA_RETRY_DELAY = 15;
const IARF_ACTIVITY_NOTIFICATION_OCCURRENCE_CONTEXT_VERSION = 3;
/** How many members one group post batch mails. A batch that dies part-way is taken up again by its watchdog. */
const IARF_GROUP_NOTIFICATION_BATCH_SIZE = 50;

function iarf_activity_notification_occurrence_context_version() {
    return IARF_ACTIVITY_NOTIFICATION_OCCURRENCE_CONTEXT_VERSION;
}

/**
 * A queued job cannot carry a long announcement. Action Scheduler refuses arguments over 8,000 characters,
 * and a non-Latin announcement passes that limit once JSON-encoded. The text is kept with its activity under
 * its own digest, and the job carries only the digest.
 */
function iarf_announcement_snapshot_meta_key( string $digest ): string {
    return '_iarf_announcement_snapshot_' . $digest;
}

function iarf_store_notification_announcement( int $activity_id, array $context ): array {
    if ( ! isset( $context['announcement_snapshot'] ) || ! is_string( $context['announcement_snapshot'] ) ) return $context;
    $snapshot = $context['announcement_snapshot'];
    $digest = hash( 'sha256', $snapshot );
    bp_activity_update_meta( $activity_id, iarf_announcement_snapshot_meta_key( $digest ), $snapshot );
    // If the text did not persist, the job keeps it inline and the queue refuses an oversized job visibly.
    if ( $snapshot !== bp_activity_get_meta( $activity_id, iarf_announcement_snapshot_meta_key( $digest ), true ) ) return $context;

    unset( $context['announcement_snapshot'] );
    $context['announcement_snapshot_key'] = $digest;
    return $context;
}

/**
 * The context a queued job works from, with its announcement read back from the activity. A job queued
 * before announcements were stored carries its text and is returned unchanged. Null when the stored text is
 * missing or no longer matches its digest, so nothing is sent with an announcement other than the one queued.
 */
function iarf_restore_notification_announcement( int $activity_id, array $context ): ?array {
    if ( array_key_exists( 'announcement_snapshot', $context ) || ! isset( $context['announcement_snapshot_key'] ) ) return $context;
    $digest = (string) $context['announcement_snapshot_key'];
    if ( 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $digest ) ) return null;
    $snapshot = bp_activity_get_meta( $activity_id, iarf_announcement_snapshot_meta_key( $digest ), true );
    if ( ! is_string( $snapshot ) || '' === $snapshot || ! hash_equals( $digest, hash( 'sha256', $snapshot ) ) ) return null;

    unset( $context['announcement_snapshot_key'] );
    $context['announcement_snapshot'] = $snapshot;
    return $context;
}

function iarf_schedule_activity_notification_action( $hook, $activity_id, $attempt = 0, $delay = 0, $occurrence_context = [], $recipient_batch = null ) {
    $hook = sanitize_key( (string) $hook );
    $activity_id = (int) $activity_id;
    $attempt = max( 0, (int) $attempt );
    $delay = max( 0, (int) $delay );
    $occurrence_context = is_array( $occurrence_context ) ? $occurrence_context : [];
    if ( '' === $hook || $activity_id <= 0 ) return false;
    $occurrence_context = iarf_store_notification_announcement( $activity_id, $occurrence_context );

    $args = [ $activity_id, $attempt ];
    if ( null !== $recipient_batch ) {
        // A batch keeps its place in the arguments: the context slot is empty when there is no context.
        $args[] = $occurrence_context;
        $args[] = array_values( array_map( 'intval', (array) $recipient_batch ) );
    } elseif ( ! empty( $occurrence_context ) ) {
        $args[] = $occurrence_context;
    }
    if ( $delay > 0 && function_exists( 'as_schedule_single_action' ) ) {
        return as_schedule_single_action( time() + $delay, $hook, $args, 'iarf-network' );
    }
    if ( 0 === $delay && function_exists( 'as_enqueue_async_action' ) ) {
        return as_enqueue_async_action( $hook, $args, 'iarf-network' );
    }

    return wp_schedule_single_event( time() + max( 2, $delay ), $hook, $args );
}

function iarf_activity_notification_media_ready( $activity_id ) {
    if ( ! function_exists( 'iarf_get_activity_attachment_ids' )
        || ! class_exists( 'IARF_Media_Registry' )
        || ! class_exists( 'IARF_Media_Derivative_Service' )
        || ! class_exists( 'IARF_Email_Media_Service' )
    ) {
        return true;
    }

    $attachment_ids = iarf_get_activity_attachment_ids( (int) $activity_id );
    if ( function_exists( 'iarf_activity_inline_attachment_ids' ) && class_exists( 'BP_Activity_Activity' ) ) {
        $activity = new BP_Activity_Activity( (int) $activity_id );
        if ( ! empty( $activity->id ) ) {
            $inline_ids = iarf_activity_inline_attachment_ids( (string) $activity->content );
            if ( function_exists( 'iarf_activity_can_reference_inline_attachment' ) ) {
                $inline_ids = array_values( array_filter( $inline_ids, function( $attachment_id ) use ( $activity ) {
                    return iarf_activity_can_reference_inline_attachment( $attachment_id, (int) $activity->id, (int) $activity->user_id );
                } ) );
            }
            $attachment_ids = array_merge( $attachment_ids, $inline_ids );
        }
    }
    $attachment_ids = array_values( array_unique( array_map( 'intval', $attachment_ids ) ) );

    $checked = 0;
    foreach ( $attachment_ids as $attachment_id ) {
        if ( strpos( (string) get_post_mime_type( $attachment_id ), 'image/' ) !== 0 ) continue;
        if ( $checked >= IARF_Email_Media_Service::MAX_IMMEDIATE_IMAGES ) break;
        $checked++;

        $object = IARF_Media_Registry::get_object_by_attachment_id( (int) $attachment_id );
        $variant = is_array( $object ) && ! empty( $object['id'] )
            ? IARF_Media_Registry::get_variant( (int) $object['id'], 'email' )
            : null;
        $derivative_audit = IARF_Media_Derivative_Service::get_audit_payload( (int) $attachment_id );
        $ready = ( $derivative_audit['status'] ?? '' ) === 'ready'
            && is_array( $object )
            && ( $object['state'] ?? '' ) === 'ready'
            && is_array( $variant )
            && ( $variant['state'] ?? '' ) === 'ready'
            && (int) ( $variant['source_generation'] ?? 0 ) === (int) ( $object['source_generation'] ?? 1 )
            && (int) ( $variant['bytes'] ?? 0 ) > 0;

        if ( ! $ready ) {
            IARF_Media_Derivative_Service::queue_attachment( (int) $attachment_id, 'notification_email_variant_missing', false );
            return false;
        }
    }

    return true;
}

function iarf_defer_activity_notification_for_media( $hook, $activity_id, $attempt = 0, $occurrence_context = [], $recipient_batch = null ) {
    $attempt = max( 0, (int) $attempt );
    if ( iarf_activity_notification_media_ready( (int) $activity_id )
        || $attempt >= IARF_ACTIVITY_NOTIFICATION_MEDIA_RETRY_LIMIT
    ) {
        return false;
    }

    iarf_schedule_activity_notification_action(
        $hook,
        (int) $activity_id,
        $attempt + 1,
        IARF_ACTIVITY_NOTIFICATION_MEDIA_RETRY_DELAY,
        $occurrence_context,
        $recipient_batch
    );
    return true;
}

// Unified New Activity Handler
add_action( 'iarf_new_activity', function( $activity_id ) {
    $activity = new BP_Activity_Activity( $activity_id );
    if ( empty( $activity->id ) ) return;
    if ( function_exists( 'iarf_notification_activity_is_suppressed' ) && iarf_notification_activity_is_suppressed( $activity ) ) return;
    if ( $activity->type === 'activity_comment' ) return;

    // 1. Handle Group Notifications (Heavy lifting moved to Async)
    $allowed_types = ['activity_update', 'new_scheduling_poll', 'iarf_poll', 'new_course', 'new_session', 'new_recommendation', 'activity_share', 'new_group_meeting', 'iarf_cal_new_event'];
    if ( $activity->component === 'groups' && in_array( $activity->type, $allowed_types, true ) ) {
        iarf_schedule_activity_notification_action( 'iarf_async_group_notification', $activity_id );
    }

    // 2. Handle Global Theme Subscriptions (Only for non-group posts)
    // Group posts are handled inside iarf_async_group_notification to allow logic merging
    if ( $activity->component !== 'groups' ) {
        iarf_schedule_activity_notification_action( 'iarf_async_theme_notification', $activity_id );
    }
} );

add_action( 'iarf_async_theme_notification', function( $activity_id, $attempt = 0 ) {
    $quiet_state = function_exists( 'iarf_notification_defer_until_activity_quiet' )
        ? iarf_notification_defer_until_activity_quiet(
            $activity_id,
            'iarf_async_theme_notification',
            [ (int) $activity_id, (int) $attempt ]
        )
        : 'ready';
    if ( 'ready' !== $quiet_state ) return;

    $activity = new BP_Activity_Activity( (int) $activity_id );
    if ( empty( $activity->id ) || $activity->component === 'groups' ) return;
    if ( function_exists( 'iarf_notification_activity_is_suppressed' ) && iarf_notification_activity_is_suppressed( $activity ) ) return;
    if ( function_exists( 'iarf_handle_mentions' ) ) {
        iarf_handle_mentions( $activity );
        $activity = new BP_Activity_Activity( (int) $activity_id );
        if ( empty( $activity->id ) ) return;
    }
    if ( iarf_defer_activity_notification_for_media( 'iarf_async_theme_notification', $activity_id, $attempt ) ) return;
    $sent = iarf_notify_theme_subscribers( $activity );
    if ( false === $sent ) {
        iarf_notification_schedule_retry( 'iarf_async_theme_notification', [ (int) $activity_id, (int) $attempt + 1 ], $attempt );
    }
}, 10, 2 );

// Trigger for Comments (Replies). Queueing removes notification work from the
// publishing request and guarantees selective-audience metadata is available.
add_action( 'bp_activity_comment_posted', function( $comment_id ) {
    iarf_notification_schedule_action( 'iarf_async_reply_notification', [ (int) $comment_id, 0 ], 3 );
}, 10, 1 );

add_action( 'iarf_async_reply_notification', function( $comment_id, $attempt = 0 ) {
    iarf_process_reply_notifications( (int) $comment_id, null, null, (int) $attempt );
}, 10, 2 );

// Handle Likes
add_action('bp_activity_add_user_favorite', function($activity_id, $user_id) {
    $activity = new BP_Activity_Activity($activity_id);
    if (empty($activity->id)) return;
    if ($activity->user_id == $user_id) return;

    // Track favoriters in Activity Meta for performance
    $favoriters = bp_activity_get_meta($activity_id, 'iarf_favoriters', true);
    if (!is_array($favoriters)) $favoriters = [];
    if (!in_array($user_id, $favoriters)) {
        array_unshift($favoriters, $user_id); // Add to beginning (most recent)
        bp_activity_update_meta($activity_id, 'iarf_favoriters', $favoriters);
    }

    $like_group_id = ( $activity->component === 'groups' ) ? (int) $activity->item_id : 0;
    $like_force_notify_all = iarf_notification_activity_is_force_notify_all( $activity );
    $like_source_type = 'like_actor_' . (int) $user_id;

    // In-App
    if ( iarf_notification_channel_is_enabled( $activity->user_id, 'in_app', $like_group_id, 'activity', $like_force_notify_all ) ) {
        iarf_notification_deliver_once( $like_source_type, $activity_id, $activity->user_id, 'in_app', function() use ( $activity, $activity_id, $user_id ) {
            return bp_notifications_add_notification([
                'user_id'           => $activity->user_id,
                'item_id'           => $activity_id,
                'secondary_item_id' => $user_id,
                'component_name'    => 'activity',
                'component_action'  => 'new_like',
                'date_notified'     => bp_core_current_time(),
                'is_new'            => 1,
            ]);
        } );
    }

    // Push, written in the liked post author's language.
    $liker_name = bp_core_get_user_displayname($user_id);
    $link = home_url('/network/activity/' . $activity_id . '/');
    $icon = get_avatar_url($user_id);

    if ( iarf_notification_channel_is_enabled( $activity->user_id, 'push', $like_group_id, 'activity', $like_force_notify_all ) ) {
        iarf_notification_deliver_once( $like_source_type, $activity_id, $activity->user_id, 'push', function() use ( $activity, $liker_name, $link, $icon, $activity_id ) {
            return IARF_Mail_Locale::in_locale( (int) $activity->user_id, static function() use ( $activity, $liker_name, $link, $icon, $activity_id ) {
                $cleaned_txt = iarf_clean_notification_snippet( IARF_Quote_Heading::without_quotes( (string) $activity->content ) );
                $is_book_recommendation = in_array(
                    $cleaned_txt,
                    [ 'a book recommendation', function_exists( '__' ) ? __( 'a book recommendation', 'iarf-network' ) : '' ],
                    true
                );
                $snippet = $is_book_recommendation ? __( 'a book recommendation', 'iarf-network' ) : wp_trim_words($cleaned_txt, 10, '...');
                if ( 'activity_share' === $activity->type ) {
                    $shared_payload = iarf_shared_post_notification_payload( $activity, (int) $activity->user_id, false );
                    $snippet = wp_trim_words( $shared_payload['text'], 10, '...' );
                }
                return iarf_send_web_push($activity->user_id, [
                    'title' => __( 'New Like', 'iarf-network' ),
                    /* translators: 1: display name of the member who liked the post, 2: snippet of the post. */
                    'body'  => sprintf( __( '%1$s liked your post: %2$s', 'iarf-network' ), $liker_name, $snippet ),
                    'url'   => $link,
                    'icon'  => $icon,
                    'tag'   => 'activity-like-' . (int) $activity_id,
                ]);
            } );
        } );
    }
}, 10, 2);

add_action('bp_activity_remove_user_favorite', function($activity_id, $user_id) {
    $activity = new BP_Activity_Activity($activity_id);
    if (empty($activity->id)) return;

    $favoriters = bp_activity_get_meta($activity_id, 'iarf_favoriters', true);
    if (is_array($favoriters)) {
        $favoriters = array_diff($favoriters, [$user_id]);
        bp_activity_update_meta($activity_id, 'iarf_favoriters', array_values($favoriters));
    }
    
    bp_notifications_delete_notifications_by_item_id(
        $activity->user_id,
        $activity_id,
        'activity',
        'new_like',
        $user_id
    );
}, 10, 2);

/**
 * -----------------------------------------------------------------------
 *  LOGIC HANDLERS
 * -----------------------------------------------------------------------
 */

/**
 * Handle Global Theme Subscriptions (Main Feed - Non Group)
 */
function iarf_notify_theme_subscribers($activity) {
    global $wpdb;
    
    // Groups and course shares have their own recipient and preference workers.
    if ( $activity->component === 'groups' || iarf_activity_share_course_id( $activity ) ) return true;

    $theme_slug = bp_activity_get_meta($activity->id, 'iarf_theme_slug', true);
    $audience = iarf_notification_get_activity_audience( $activity->id );
    $force_notify_all = iarf_notification_activity_is_force_notify_all( $activity );
    if ( ! $theme_slug && 'only' !== $audience['mode'] && ! $force_notify_all ) return true;

    $context = 'global';
    $key = $context . ':' . $theme_slug;

    $user_ids = [];
    if ( $theme_slug ) {
        // LIKE only narrows the rows: 'global:art' also occurs inside 'global:arts' in a stored list.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = 'iarf_theme_subscriptions' AND meta_value LIKE %s",
            '%' . $wpdb->esc_like($key) . '%'
        ));
        foreach ( (array) $rows as $row ) {
            $subscriptions = maybe_unserialize( $row->meta_value );
            if ( is_array( $subscriptions ) && in_array( $key, $subscriptions, true ) ) {
                $user_ids[] = (int) $row->user_id;
            }
        }
    }
    if ( $force_notify_all ) {
        $user_ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE user_status = 0" );
    }

    $author_id = $activity->user_id;
    // Remove author from notification list
    $targets = iarf_notification_filter_audience_candidates( $activity->id, $user_ids, $force_notify_all, true );
    $targets = array_diff($targets, [$author_id]);
    $targets = array_diff( $targets, iarf_mention_publication_reached_ids( $activity->id ) );
    
    if (empty($targets)) return true;

    $author_name = bp_core_get_user_displayname($author_id);
    $link = home_url('/network/activity/' . $activity->id . '/');
    $icon = get_avatar_url($author_id);
    $is_share = 'activity_share' === $activity->type;
    $reply_audience = iarf_email_reply_audience( $activity, (int) $author_id, (string) $author_name );

    // One written copy per language: the chrome (title, subject, verb,
    // buttons, labels and the enriched post) is built once for each
    // recipient locale, inside that locale, and reused for every
    // recipient who shares it. The post itself is people's words.
    $copy_by_locale = [];
    $copy_for = function( int $recipient_id ) use ( &$copy_by_locale, $activity, $theme_slug, $author_name, $is_share ) {
        $locale = IARF_Mail_Locale::locale_for_user( $recipient_id );
        if ( isset( $copy_by_locale[ $locale ] ) ) return $copy_by_locale[ $locale ];
        $copy_by_locale[ $locale ] = IARF_Mail_Locale::in_locale( $recipient_id, static function() use ( $activity, $theme_slug, $author_name, $is_share ) {
            // The book-recommendation label is itself translated by the
            // cleaner, so it is recognised here, inside the switch,
            // where cleaner and label share one language.
            $cleaned_txt = iarf_clean_notification_snippet( IARF_Quote_Heading::without_quotes( (string) $activity->content ) );
            $is_book_recommendation = in_array(
                $cleaned_txt,
                [ 'a book recommendation', function_exists( '__' ) ? __( 'a book recommendation', 'iarf-network' ) : '' ],
                true
            );
            $base_snippet = $is_book_recommendation ? '' : wp_trim_words($cleaned_txt, 15, '...');
            if ( $theme_slug ) {
                $title = $is_share
                    ? sprintf(
                        /* translators: %s: theme name. */
                        __( 'Shared post in %s', 'iarf-network' ),
                        ucfirst( str_replace( '-', ' ', $theme_slug ) )
                    )
                    : sprintf(
                        /* translators: %s: theme name. */
                        __( 'New post in %s', 'iarf-network' ),
                        ucfirst( str_replace( '-', ' ', $theme_slug ) )
                    );
            } else {
                $title = $is_share ? __( 'Shared Post', 'iarf-network' ) : __( 'New Post', 'iarf-network' );
            }
            $subject = sprintf(
                /* translators: 1: post title, 2: author display name. */
                __( '%1$s by %2$s', 'iarf-network' ),
                $title,
                $author_name
            );
            if ( function_exists( 'iarf_notification_activity_email_subject' ) ) {
                $subject = iarf_notification_activity_email_subject( (int) $activity->id, $subject );
            }
            return [
                'title' => $title,
                'subject' => $subject,
                'author_verb' => $is_share ? __( 'shared:', 'iarf-network' ) : __( 'posted:', 'iarf-network' ),
                'header_label' => __( 'Discussion', 'iarf-network' ),
                'button_text' => __( 'View Post', 'iarf-network' ),
                'snippet' => $is_book_recommendation ? __( 'a book recommendation', 'iarf-network' ) : $base_snippet,
                'enriched_content' => $is_share ? '' : IARF_Quote_Heading::for_mail( iarf_enrich_email_content( $activity->id, $activity->content ) ),
            ];
        } );
        return $copy_by_locale[ $locale ];
    };

    $delivery_failed = false;
    $course_readers = iarf_notification_activity_course_readers( $activity, $targets );
    foreach ($targets as $uid) {
        $uid = (int) $uid;
        if ( ! iarf_notification_recipient_can_view_activity( $uid, $activity, $course_readers ) ) continue;

        $copy = $copy_for( $uid );
        $snippet = $copy['snippet'];
        $enriched_content = $copy['enriched_content'];
        if ( $is_share ) {
            $shared_payload = IARF_Mail_Locale::in_locale( $uid, static function() use ( $activity, $uid ) {
                $payload = iarf_shared_post_notification_payload( $activity, $uid );
                if ( is_array( $payload ) && isset( $payload['html'] ) ) $payload['html'] = IARF_Quote_Heading::for_mail( (string) $payload['html'] );
                return $payload;
            } );
            $enriched_content = $shared_payload['html'];
            $snippet = wp_trim_words( $shared_payload['text'], 15, '...' );
        }

        if ( iarf_notification_channel_is_enabled( $uid, 'push', 0, 'activity', $force_notify_all ) ) {
            $delivery_failed = ! iarf_notification_deliver_once( 'activity', $activity->id, $uid, 'push', function() use ( $uid, $copy, $author_name, $snippet, $link, $icon, $activity ) {
                return IARF_Mail_Locale::in_locale( $uid, static function() use ( $uid, $copy, $author_name, $snippet, $link, $icon, $activity ) {
                    return iarf_send_web_push($uid, [
                        'title' => $copy['title'],
                        'body'  => "{$author_name}: {$snippet}",
                        'url'   => $link,
                        'icon'  => $icon,
                        'tag'   => 'activity-' . (int) $activity->id,
                    ]);
                } );
            } ) || $delivery_failed;
        }

        if ( iarf_notification_channel_is_enabled( $uid, 'in_app', 0, 'activity', $force_notify_all ) ) {
            $delivery_failed = ! iarf_notification_deliver_once( 'activity', $activity->id, $uid, 'in_app', function() use ( $uid, $activity, $author_id ) {
                return bp_notifications_add_notification([
                    'user_id'           => $uid,
                    'item_id'           => $activity->id,
                    'secondary_item_id' => $author_id,
                    'component_name'    => 'activity',
                    'component_action'  => 'subscribed_discussion',
                    'date_notified'     => bp_core_current_time(),
                    'is_new'            => 1,
                ]);
            } ) || $delivery_failed;
        }

        $user = get_userdata($uid);
        if ($user && iarf_notification_channel_is_enabled( $uid, 'email', 0, 'activity', $force_notify_all )) {
            $reply_to = iarf_generate_reply_to( $uid, 'activity', $activity->id );
            $delivery_failed = ! iarf_notification_deliver_once( 'activity', $activity->id, $uid, 'email', function() use ( $user, $copy, $author_name, $snippet, $enriched_content, $link, $reply_to, $reply_audience, $uid ) {
                return IARF_Mail_Locale::in_locale( $uid, static function() use ( $user, $copy, $author_name, $snippet, $enriched_content, $link, $reply_to, $reply_audience ) {
                    return iarf_send_notification_email( [
                        'stream' => 'activity',
                        'to' => $user->user_email,
                        'subject' => $copy['subject'],
                        'display_title' => $copy['title'],
                        'header_label' => $copy['header_label'],
                        'preheader' => $snippet,
                        'author_name' => $author_name,
                        'author_verb' => $copy['author_verb'],
                        'content' => $enriched_content,
                        'link' => $link,
                        'button_text' => $copy['button_text'],
                        'target_user' => $user,
                        'reply_to' => $reply_to,
                        'reply_audience' => $reply_audience,
                    ] );
                } );
            } ) || $delivery_failed;
        }
    }

    return ! $delivery_failed;
}

/**
 * Deliver the original-author notification for a shared activity.
 *
 * The source and original are rebuilt in the worker so a deferred share uses
 * the persisted activity and the same access, preference, and ledger checks
 * as the original request path.
 */
function iarf_process_share_notification( $activity_id, $attempt = 0 ) {
    $quiet_state = function_exists( 'iarf_notification_defer_until_activity_quiet' )
        ? iarf_notification_defer_until_activity_quiet(
            $activity_id,
            'iarf_async_share_notification',
            [ (int) $activity_id, (int) $attempt ]
        )
        : 'ready';
    if ( 'ready' !== $quiet_state ) return;

    $share_activity = new BP_Activity_Activity( (int) $activity_id );
    if (
        empty( $share_activity->id )
        || 'activity_share' !== (string) ( $share_activity->type ?? '' )
    ) return;

    $original_activity_id = ! empty( $share_activity->secondary_item_id )
        ? (int) $share_activity->secondary_item_id
        : 0;
    if ( $original_activity_id <= 0 ) return;

    $original_activity = new BP_Activity_Activity( $original_activity_id );
    $user_id = (int) $share_activity->user_id;
    if ( empty( $original_activity->id ) || (int) $original_activity->user_id === $user_id ) return;

    $send_post_shared = bp_get_user_meta( $original_activity->user_id, 'notification_activity_post_shared', true );
    $force_notify_all = function_exists( 'iarf_notification_activity_is_force_notify_all' )
        ? iarf_notification_activity_is_force_notify_all( $share_activity )
        : false;
    $share_targets = function_exists( 'iarf_notification_filter_audience_candidates' )
        ? iarf_notification_filter_audience_candidates( $activity_id, [ (int) $original_activity->user_id ], $force_notify_all, false )
        : [ (int) $original_activity->user_id ];

    if (
        ( $send_post_shared !== 'no' || $force_notify_all )
        && ! empty( $share_targets )
        && iarf_user_can_view_activity( $share_activity, (int) $original_activity->user_id )
    ) {
        $share_target_id = (int) $original_activity->user_id;
        $share_group_id = 'groups' === (string) $share_activity->component
            ? (int) $share_activity->item_id
            : 0;
        $share_source_type = iarf_activity_share_delivery_source_type( $share_activity );
        $delivery_failed = false;

        if (
            function_exists( 'bp_notifications_add_notification' )
            && iarf_notification_channel_is_enabled( $share_target_id, 'in_app', $share_group_id, 'activity', $force_notify_all )
        ) {
            $delivery_failed = ! iarf_notification_deliver_once( $share_source_type, $activity_id, $share_target_id, 'in_app', function() use ( $share_target_id, $activity_id, $original_activity_id ) {
                return bp_notifications_add_notification([
                    'user_id'           => $share_target_id,
                    'item_id'           => $activity_id,
                    'secondary_item_id' => $original_activity_id,
                    'component_name'    => 'activity',
                    'component_action'  => 'post_shared',
                    'date_notified'     => bp_core_current_time(),
                    'is_new'            => 1,
                ]);
            } ) || $delivery_failed;
        }

        if (
            function_exists( 'iarf_send_html_email' )
            && iarf_notification_channel_is_enabled( $share_target_id, 'email', $share_group_id, 'activity', $force_notify_all )
        ) {
            $author = get_userdata( $original_activity->user_id );
            $sharer_name = bp_core_get_user_displayname( $user_id );

            if ( $author ) {
                $group = 'groups' === (string) $share_activity->component
                    ? groups_get_group( [ 'group_id' => (int) $share_activity->item_id ] )
                    : null;
                $link = home_url( '/network/activity/' . $activity_id . '/' );
                $is_course_share = (bool) iarf_activity_share_course_id( $share_activity );
                $group_name = 'groups' === (string) $share_activity->component && ! empty( $group ) ? (string) $group->name : '';

                $shared_payload = IARF_Mail_Locale::in_locale( $share_target_id, static fn() => iarf_shared_post_notification_payload( $share_activity, $share_target_id ) );

                $delivery_failed = ! iarf_notification_deliver_once( $share_source_type, $activity_id, $share_target_id, 'email', function() use ( $author, $sharer_name, $shared_payload, $link, $activity_id, $is_course_share, $group_name, $share_target_id ) {
                    return IARF_Mail_Locale::in_locale( $share_target_id, static function() use ( $author, $sharer_name, $shared_payload, $link, $activity_id, $is_course_share, $group_name ) {
                        if ( $is_course_share ) {
                            /* translators: %s: display name of the member who shared the post. */
                            $subject = sprintf( __( '%s shared your post to a course', 'iarf-network' ), $sharer_name );
                        } elseif ( '' !== $group_name ) {
                            /* translators: 1: display name of the member who shared the post, 2: group name. */
                            $subject = sprintf( __( '%1$s shared your post to “%2$s”', 'iarf-network' ), $sharer_name, $group_name );
                        } else {
                            /* translators: %s: display name of the member who shared the post. */
                            $subject = sprintf( __( '%s shared your post', 'iarf-network' ), $sharer_name );
                        }
                        $email_subject = function_exists( 'iarf_notification_activity_email_subject' )
                            ? iarf_notification_activity_email_subject( $activity_id, $subject )
                            : $subject;
                        $email_content = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'iarf-network' ), $author->first_name ) ) . '</p><p>' . esc_html( $subject ) . '.</p>';
                        $email_content .= $shared_payload['html'];
                        return iarf_send_notification_email( [
                            'stream' => 'activity',
                            'to' => $author->user_email,
                            'subject' => $email_subject,
                            'display_title' => __( 'Your post was shared', 'iarf-network' ),
                            'header_label' => __( 'Discussion', 'iarf-network' ),
                            'preheader' => $subject,
                            'author_name' => $sharer_name,
                            'content' => $email_content,
                            'link' => $link,
                            'button_text' => __( 'View Post', 'iarf-network' ),
                            'target_user' => $author,
                            'show_author_header' => false,
                        ] );
                    } );
                } ) || $delivery_failed;
            }
        }

        if ( $delivery_failed ) {
            iarf_notification_schedule_retry(
                'iarf_async_share_notification',
                [ (int) $activity_id, (int) $attempt + 1 ],
                $attempt
            );
        }
    }
}
add_action( 'iarf_async_share_notification', 'iarf_process_share_notification', 10, 2 );

/**
 * Handle Replies (Comments) - Full Chronological History & Contextual Subjects
 */
function iarf_process_reply_notifications( $comment_id, $params = null, $root_activity = null, $attempt = 0 ) {
    global $wpdb;

    $quiet_state = function_exists( 'iarf_notification_defer_until_activity_quiet' )
        ? iarf_notification_defer_until_activity_quiet(
            $comment_id,
            'iarf_async_reply_notification',
            [ (int) $comment_id, (int) $attempt ]
        )
        : 'ready';
    if ( 'ready' !== $quiet_state ) return;

    $comment_activity = new BP_Activity_Activity( (int) $comment_id );
    if ( empty( $comment_activity->id ) ) return;
    $suppress_delivery = function_exists( 'iarf_notification_activity_is_suppressed' )
        && iarf_notification_activity_is_suppressed( $comment_activity );
    if ( ! $suppress_delivery && function_exists( 'iarf_handle_mentions' ) ) {
        iarf_handle_mentions( $comment_activity );
    }

    // Deferred workers always rebuild their payload from the current activity
    // row. The optional arguments remain for the established function shape,
    // but are not trusted as a stale content snapshot.
    $params = [
        'user_id'  => (int) $comment_activity->user_id,
        'content'  => (string) $comment_activity->content,
        'parent_id'=> ! empty( $comment_activity->secondary_item_id )
            ? (int) $comment_activity->secondary_item_id
            : (int) $comment_activity->item_id,
    ];
    $root_activity = new BP_Activity_Activity( (int) $comment_activity->item_id );
    if ( empty( $root_activity->id ) ) return;
    
    // 1. Setup Basic Data
    $commenter_id   = $params['user_id'];
    $commenter_name = bp_core_get_user_displayname( $commenter_id );
    $comment_content = $params['content']; 
    
    // Context Data
    $topic_title = bp_activity_get_meta( $root_activity->id, 'iarf_topic_title', true );
    $root_id     = $root_activity->id;
    $bp          = buddypress();

    // Determine Group Context
    $group_id = 0;
    $group_name = '';
    if ( $root_activity->component === 'groups' ) {
        $group_id = $root_activity->item_id;
        $group = groups_get_group( [ 'group_id' => $group_id ] );
        if ( $group ) $group_name = $group->name;
    }

    // --- BUMP ROOT POST TIMESTAMP (The Timestamp Swap) ---
    // Save original creation date if not already saved
    $original_date = bp_activity_get_meta( $root_id, 'iarf_created_at', true );
    if ( ! $original_date ) {
        bp_activity_update_meta( $root_id, 'iarf_created_at', $root_activity->date_recorded );
    }
    
    // Update date_recorded to now so it bumps to the top of the Activity Feed
    $now_mysql = current_time( 'mysql', 1 );
    $wpdb->update(
        $bp->activity->table_name,
        [ 'date_recorded' => $now_mysql ],
        [ 'id' => $root_id ]
    );
    
    // Keep BuddyPress's native activity tracker in sync
    bp_activity_update_meta( $root_id, 'last_activity', $now_mysql );
    
    // Aggressively clear stream caches so feeds re-query in the correct order
    wp_cache_delete( $root_id, 'bp_activity' );
    wp_cache_delete( 'bp_activity_sitewide', 'bp_activity' );
    wp_cache_delete( 'bp_activity_user_' . $root_activity->user_id, 'bp_activity' );
    
    if ( $group_id > 0 ) {
        wp_cache_delete( 'bp_activity_group_' . $group_id, 'bp_activity' );
    }
    
    if ( function_exists( 'bp_activity_reset_cache_incrementor' ) ) {
        bp_activity_reset_cache_incrementor();
    } elseif ( function_exists( 'bp_core_reset_incrementor' ) ) {
        bp_core_reset_incrementor( 'bp_activity' );
    }
    
    do_action( 'rest_cache_flush' );

    // notification_mode=none suppresses delivery, not the ordinary reply
    // behavior that bumps the discussion and refreshes its feed caches.
    if ( $suppress_delivery ) return;
    
    // Identify Immediate Parent (What are we replying TO?)
    $parent_id = $params['parent_id'];
    
    if ( $parent_id === $root_id ) {
        $parent_obj = $root_activity;
        $parent_type = 'post';
    } else {
        $parent_obj = new BP_Activity_Activity( $parent_id );
        $parent_type = 'comment';
    }

    // --- 2. FETCH FULL CONVERSATION HISTORY ---
    // Goal: Root Post + ALL comments recursively, flattened, chronological.
    
    $history_activities = [];
    $history_activities[] = $root_activity; // Always start with Root

    // FIX: To fetch ALL comments regardless of nesting depth, we ask for:
    // - action: 'activity_comment'
    // - primary_id: The Root Activity ID (BuddyPress stores the Root ID in item_id column for all comments)
    // - display_comments: 'stream' (Returns a flat array, ignoring the tree structure)
    // - per_page: false (Returns all results, no pagination)
    
    $comments_query = iarf_notification_read_as_member( static fn() => bp_activity_get( [
        'display_comments' => 'stream', // Forces flat list
        'show_hidden'      => true,     // Include private group comments if authorized context (handled by loop)
        'per_page'         => false,    // Get everything
        'sort'             => 'ASC',    // Oldest first
        'spam'             => 'ham_only', // Exclude spam
        'filter'           => [
            'action'       => 'activity_comment', // Only comments
            'primary_id'   => $root_id,           // ALL comments for this Root Activity
        ],
    ] ) );

    if ( ! empty( $comments_query['activities'] ) ) {
        $history_activities = array_merge( $history_activities, $comments_query['activities'] );
    }

    // Process & Deduplicate
    // (Ensure the NEW comment is included in case of race conditions with DB indexing)
    $has_new = false;
    $history_map = [];
    
    foreach ( $history_activities as $act ) {
        $history_map[ $act->id ] = $act;
        if ( $act->id == $comment_id ) $has_new = true;
    }

    if ( ! $has_new ) {
        $new_reply = new stdClass();
        $new_reply->id = $comment_id;
        $new_reply->user_id = $commenter_id;
        $new_reply->content = $comment_content;
        $new_reply->secondary_item_id = (int) $parent_id;
        $new_reply->date_recorded = bp_core_current_time();
        $new_reply->is_new_injection = true;
        $history_map[ $comment_id ] = $new_reply;
    }

    // Sort by Date (Strict Chronological)
    usort( $history_map, function( $a, $b ) {
        return strtotime( $a->date_recorded ) - strtotime( $b->date_recorded );
    } );
    // What an approved member can see, whoever runs this job.
    $history_map = iarf_notification_member_visible_thread( $history_map, (int) $root_id );

    // History facts. Dates are formatted when the history is written
    // for a recipient, in that recipient's language and time zone; the items
    // themselves stay as written.
    $history_items = [];
    foreach ( $history_map as $act ) {
        $act_author = bp_core_get_user_displayname( $act->user_id );
        $history_items[] = [
            'id'      => $act->id,
            'activity_type' => (string) ( $act->type ?? '' ),
            'name'    => $act_author,
            'content' => $act->content,
            'timestamp' => strtotime( $act->date_recorded ),
            'is_root' => ( $act->id == $root_id ),
            'is_new'  => ( $act->id == $comment_id )
        ];
    }
    $history_with_dates = static function( int $target_id ) use ( $history_items ) {
        $dated = [];
        foreach ( $history_items as $item ) {
            $item['date'] = iarf_mail_moment_wording( (int) $item['timestamp'], $target_id );
            $dated[] = $item;
        }
        return $dated;
    };

    $parent_author_name = bp_core_get_user_displayname( $parent_obj->user_id );
    $is_share_root = 'activity_share' === (string) ( $root_activity->type ?? '' );

    // Written copy, once per language (and, for the subject, once per
    // possessive variant: your post, or another member's post).
    $chrome_by_key = [];
    $common_by_locale = [];
    $chrome_for = function( int $target_id, string $possessive ) use ( &$chrome_by_key, &$common_by_locale, $commenter_name, $topic_title, $group_name, $parent_obj, $parent_type, $parent_author_name, $comment_id, $comment_content ) {
        $locale = IARF_Mail_Locale::locale_for_user( $target_id );
        $key = $locale . '|' . $possessive;
        if ( ! isset( $chrome_by_key[ $key ] ) ) {
        $chrome_by_key[ $key ] = IARF_Mail_Locale::in_locale( $target_id, static function() use ( $possessive, $commenter_name, $topic_title, $group_name, $parent_obj, $parent_type, $parent_author_name, $comment_id ) {
            // Recognised here, inside the switch, where the cleaner's
            // book-recommendation label and this label share a language.
            $parent_txt = iarf_clean_notification_snippet( $parent_obj->content );
            $parent_is_book = in_array(
                $parent_txt,
                [ 'a book recommendation', function_exists( '__' ) ? __( 'a book recommendation', 'iarf-network' ) : '' ],
                true
            );
            $parent_snippet = $parent_is_book ? '' : wp_trim_words( $parent_txt, 10, '...' );
            $variant = ! empty( $topic_title ) ? 'topic' : ( $parent_is_book ? 'book' : ( 'comment' === $parent_type ? 'comment' : 'post' ) );
            $snippet = '' !== $parent_snippet ? $parent_snippet : ( 'comment' === $variant ? __( 'comment', 'iarf-network' ) : __( 'post', 'iarf-network' ) );
            if ( 'topic' === $variant ) {
                /* translators: 1: commenter display name, 2: topic title. */
                $subject = sprintf( __( '%1$s replied under the topic “%2$s”', 'iarf-network' ), $commenter_name, $topic_title );
            } elseif ( 'book' === $variant ) {
                if ( 'your' === $possessive ) {
                    /* translators: %s: commenter display name. */
                    $subject = sprintf( __( '%s replied to your book recommendation', 'iarf-network' ), $commenter_name );
                } else {
                    /* translators: 1: commenter display name, 2: parent author display name. */
                    $subject = sprintf( __( '%1$s replied to %2$s’s book recommendation', 'iarf-network' ), $commenter_name, $parent_author_name );
                }
            } elseif ( 'comment' === $variant ) {
                if ( 'your' === $possessive ) {
                    /* translators: 1: commenter display name, 2: snippet of the comment replied to. */
                    $subject = sprintf( __( '%1$s replied to your comment “%2$s”', 'iarf-network' ), $commenter_name, $snippet );
                } else {
                    /* translators: 1: commenter display name, 2: parent author display name, 3: snippet of the comment replied to. */
                    $subject = sprintf( __( '%1$s replied to %2$s’s comment “%3$s”', 'iarf-network' ), $commenter_name, $parent_author_name, $snippet );
                }
            } else {
                if ( 'your' === $possessive ) {
                    /* translators: 1: commenter display name, 2: snippet of the post replied to. */
                    $subject = sprintf( __( '%1$s replied to your post “%2$s”', 'iarf-network' ), $commenter_name, $snippet );
                } else {
                    /* translators: 1: commenter display name, 2: parent author display name, 3: snippet of the post replied to. */
                    $subject = sprintf( __( '%1$s replied to %2$s’s post “%3$s”', 'iarf-network' ), $commenter_name, $parent_author_name, $snippet );
                }
            }
            if ( ! empty( $group_name ) ) {
                /* translators: %s: group name. */
                $subject .= sprintf( __( ' in the group “%s”', 'iarf-network' ), $group_name );
            }
            $email_subject = function_exists( 'iarf_notification_activity_email_subject' )
                ? iarf_notification_activity_email_subject( (int) $comment_id, $subject )
                : $subject;
            return [
                'subject' => $subject,
                'email_subject' => $email_subject,
            ];
        } );
        }
        // The words shared by every variant are written once per
        // language, not once per subject variant.
        $locale_key = $locale;
        if ( ! isset( $common_by_locale[ $locale_key ] ) ) {
            $common_by_locale[ $locale_key ] = IARF_Mail_Locale::in_locale( $target_id, static function() use ( $commenter_name, $comment_content ) {
                return [
                    'push_snippet' => wp_trim_words( iarf_clean_notification_snippet( $comment_content ), 12, '...' ),
                    'preheader_snippet' => wp_trim_words( iarf_clean_notification_snippet( $comment_content ), 18, '...' ),
                    'display_title' => __( 'New reply', 'iarf-network' ),
                    'header_label' => __( 'Discussion', 'iarf-network' ),
                    'author_verb' => __( 'replied:', 'iarf-network' ),
                    'button_text' => sprintf(
                        /* translators: %s: commenter display name. */
                        __( 'Reply to %s', 'iarf-network' ),
                        $commenter_name
                    ),
                ];
            } );
        }
        return array_merge( $chrome_by_key[ $key ], $common_by_locale[ $locale_key ] );
    };

    // The enriched comment and (for ordinary roots) the history are
    // the same for every recipient in one language and time zone, so
    // each is written once for them. A shared root's history quotes the
    // original per recipient, so it stays per recipient below.
    $render_by_reader = [];
    $render_for = function( int $target_id ) use ( &$render_by_reader, $history_with_dates, $comment_id, $comment_content, $is_share_root ) {
        $reader = IARF_Mail_Locale::locale_for_user( $target_id ) . '|' . iarf_calendar_member_zone( $target_id, '' );
        if ( isset( $render_by_reader[ $reader ] ) ) return $render_by_reader[ $reader ];
        $render_by_reader[ $reader ] = IARF_Mail_Locale::in_locale( $target_id, static function() use ( $target_id, $history_with_dates, $comment_id, $comment_content, $is_share_root ) {
            return [
                'history_html' => $is_share_root ? '' : iarf_build_conversation_history_html( $history_with_dates( $target_id ) ),
                'formatted_content' => IARF_Quote_Heading::for_mail( iarf_enrich_email_content( $comment_id, stripslashes( $comment_content ) ) ),
            ];
        } );
        return $render_by_reader[ $reader ];
    };

    // --- 4. DETERMINE RECIPIENTS & PREVENT DUPLICATION ---
    // We use User ID as the array key. This automatically deduplicates users.
    $targets = []; // [ user_id => reason ]

    // A. Immediate Parent Author
    if ( $parent_obj->user_id != $commenter_id ) {
        $targets[ $parent_obj->user_id ] = 'parent_author';
    }

    // B. Root Post Author
    if ( $root_activity->user_id != $commenter_id ) {
        // If Root Author is NOT the Parent Author, add them. 
        // If they ARE the Parent Author, they are already in $targets, preventing duplication.
        if ( ! isset( $targets[ $root_activity->user_id ] ) ) {
            $targets[ $root_activity->user_id ] = 'root_author';
        }
    }

    // C. Subscribers (Topic Followers)
    // Users who clicked "Subscribe" on the main post
    $subscribers = bp_activity_get_meta( $root_id, 'iarf_activity_subscribers', true );
    if ( is_array( $subscribers ) ) {
        foreach ( $subscribers as $sub_uid ) {
            if ( $sub_uid != $commenter_id && ! isset( $targets[ $sub_uid ] ) ) {
                $targets[ $sub_uid ] = 'subscriber';
            }
        }
    }

    // D. "Notify All" Topic or Post Override
    $is_notify_all = (bool) bp_activity_get_meta( $root_id, '_iarf_notify_all', true );

    if ( !$is_notify_all && $group_id && ! empty( $topic_title ) ) {
        $notifies = groups_get_groupmeta( $group_id, 'iarf_notify_all_topics', true ) ?: [];
        if ( in_array( $topic_title, $notifies ) ) {
            $is_notify_all = true;
        }
    }

    if ( $is_notify_all ) {
        $members = groups_get_group_members( [ 'group_id' => $group_id, 'per_page' => -1, 'exclude_admins_mods' => false ] );
        foreach ( $members['members'] as $member ) {
            if ( $member->id != $commenter_id && ! isset( $targets[ $member->id ] ) ) {
                $targets[ $member->id ] = 'notify_all';
            }
        }

        if ( ! empty( $topic_title ) && function_exists( 'iarf_get_topic_guest_user_ids' ) ) {
            foreach ( iarf_get_topic_guest_user_ids( $group_id, $topic_title ) as $guest_id ) {
                if ( $guest_id != $commenter_id && ! isset( $targets[ $guest_id ] ) ) {
                    $targets[ $guest_id ] = 'notify_all';
                }
            }
        }
    }

    $filtered_target_ids = iarf_notification_filter_audience_candidates(
        $comment_id,
        array_keys( $targets ),
        $is_notify_all,
        true
    );
    $filtered_targets = [];
    foreach ( $filtered_target_ids as $target_id ) {
        $filtered_targets[ (int) $target_id ] = $targets[ (int) $target_id ] ?? 'selective';
    }
    $targets = $filtered_targets;

    // Link setup
    $link = home_url( '/network/activity/' . $root_id . '/' ); 
    $icon = get_avatar_url( $commenter_id );
    $reply_audience = iarf_email_reply_audience( $root_activity, (int) $commenter_id, (string) $commenter_name );

    // --- 5. DISPATCH ---
    
    $delivery_failed = false;
    $course_readers = iarf_notification_activity_course_readers( $comment_activity, array_keys( $targets ) );
    foreach ( $targets as $target_id => $reason ) {
        $target_id = (int) $target_id;
        if ( ! iarf_notification_recipient_can_view_activity( $target_id, $comment_activity, $course_readers ) ) continue;

        // A. Subject Line per User, in their language. Is this user the
        // author of the thing being replied to? The variant (topic,
        // book, post or comment) is derived inside the switch builder.
        $possessive = $target_id == $parent_obj->user_id ? 'your' : 'other';
        $chrome = $chrome_for( $target_id, $possessive );
        $render = $render_for( $target_id );
        $history_html = $render['history_html'];
        if ( $is_share_root ) {
            $history_html = IARF_Mail_Locale::in_locale( $target_id, static function() use ( $history_with_dates, $target_id ) {
                return iarf_build_conversation_history_html( $history_with_dates( $target_id ), $target_id );
            } );
        }

        // B. Push Notification. Its title is the mail subject, so it
        // shares the mail's switch (the persisted subject override
        // stays mail-only, as before).
        $push_body = "{$commenter_name}: " . $chrome['push_snippet'];
        if ( iarf_notification_channel_is_enabled( $target_id, 'push', $group_id, 'activity', $is_notify_all ) ) {
            $delivery_failed = ! iarf_notification_deliver_once( 'activity', $comment_id, $target_id, 'push', function() use ( $target_id, $chrome, $push_body, $link, $icon, $comment_id ) {
                return IARF_Mail_Locale::in_locale( $target_id, static function() use ( $target_id, $chrome, $push_body, $link, $icon, $comment_id ) {
                    return iarf_send_web_push( $target_id, [
                        'title' => $chrome['subject'],
                        'body'  => $push_body,
                        'url'   => $link,
                        'icon'  => $icon,
                        'tag'   => 'activity-' . (int) $comment_id,
                    ]);
                } );
            } ) || $delivery_failed;
        }

        // C. In-App Notification
        $bp_action = 'update_reply'; 
        if ( $reason === 'parent_author' ) $bp_action = 'comment_reply';
        if ( $reason === 'subscriber' ) $bp_action = 'subscribed_discussion';

        if ( iarf_notification_channel_is_enabled( $target_id, 'in_app', $group_id, 'activity', $is_notify_all ) ) {
            $delivery_failed = ! iarf_notification_deliver_once( 'activity', $comment_id, $target_id, 'in_app', function() use ( $target_id, $comment_id, $commenter_id, $bp_action ) {
                return bp_notifications_add_notification( [
                    'user_id'           => $target_id,
                    'item_id'           => $comment_id,
                    'secondary_item_id' => $commenter_id,
                    'component_name'    => 'activity',
                    'component_action'  => $bp_action,
                    'date_notified'     => bp_core_current_time(),
                    'is_new'            => 1,
                ] );
            } ) || $delivery_failed;
        }

        // D. Email Notification
        $allow_email = iarf_notification_channel_is_enabled( $target_id, 'email', $group_id, 'activity', $is_notify_all );

        if ( $allow_email ) {
            $user = get_userdata( $target_id );

            $main_content = "
                <div style='background: #fff; padding: 0; color: #333;'>
                    {$render['formatted_content']}
                </div>
                {$history_html}
            ";

            $reply_to = iarf_generate_reply_to( $target_id, 'activity', $root_id );

            $delivery_failed = ! iarf_notification_deliver_once( 'activity', $comment_id, $target_id, 'email', function() use ( $user, $chrome, $commenter_name, $main_content, $link, $reply_to, $reply_audience, $target_id ) {
                return IARF_Mail_Locale::in_locale( $target_id, static function() use ( $user, $chrome, $commenter_name, $main_content, $link, $reply_to, $reply_audience ) {
                    return iarf_send_notification_email( [
                        'stream' => 'activity',
                        'to' => $user->user_email,
                        'subject' => $chrome['email_subject'],
                        'display_title' => $chrome['display_title'],
                        'header_label' => $chrome['header_label'],
                        'preheader' => $chrome['preheader_snippet'],
                        'author_name' => $commenter_name,
                        'author_verb' => $chrome['author_verb'],
                        'content' => $main_content,
                        'link' => $link,
                        'button_text' => $chrome['button_text'],
                        'target_user' => $user,
                        'reply_to' => $reply_to,
                        'reply_audience' => $reply_audience,
                    ] );
                } );
            } ) || $delivery_failed;
        }
    }

    if ( $delivery_failed ) {
        iarf_notification_schedule_retry( 'iarf_async_reply_notification', [ (int) $comment_id, (int) $attempt + 1 ], $attempt );
    }
}

// The Async Worker for Group Posts
/**
 * The members a group post is announced to: the group, the participants of a meeting, and external topic
 * guests when Notify All is on, after the audience filter. Only the planning run asks for it.
 */
function iarf_group_notification_audience( $activity, $activity_id, $group_id, $topic, $is_topic_notify_all, $is_post_notify_all ) {
    // Iterate group members, plus external topic guests when Notify All is active.
    $recipient_ids = [];
    $members = groups_get_group_members( [ 'group_id' => $group_id, 'per_page' => -1, 'exclude_admins_mods' => false ] );
    foreach ( $members['members'] as $member ) {
        $recipient_ids[ (int) $member->id ] = (int) $member->id;
    }

    if ( $activity->type === 'new_group_meeting' && function_exists( 'iarf_meetings_get_participant_user_ids' ) ) {
        $meeting_id = (int) bp_activity_get_meta( $activity_id, 'iarf_meeting_id', true );
        foreach ( iarf_meetings_get_participant_user_ids( $meeting_id, $group_id ) as $participant_id ) {
            $recipient_ids[ (int) $participant_id ] = (int) $participant_id;
        }
    }

    if ( ( $is_topic_notify_all || $is_post_notify_all ) && ! empty( $topic ) && function_exists( 'iarf_get_topic_guest_user_ids' ) ) {
        foreach ( iarf_get_topic_guest_user_ids( $group_id, $topic ) as $guest_id ) {
            $recipient_ids[ (int) $guest_id ] = (int) $guest_id;
        }
    }

    $force_notify_all = ( $is_topic_notify_all || $is_post_notify_all );
    return iarf_notification_filter_audience_candidates(
        $activity_id,
        array_values( $recipient_ids ),
        $force_notify_all,
        true
    );
}

add_action( 'iarf_async_group_notification', function( $activity_id, $attempt = 0, $occurrence_context = [], $recipient_batch = null ) {
    $activity = new BP_Activity_Activity( $activity_id );
    if ( empty( $activity->id ) ) return;
    // Every re-queue below keeps the compact context; the restored copy serves this run only.
    $queued_context = is_array( $occurrence_context ) ? $occurrence_context : [];
    // A run with a batch mails those members only. A run without one is the planning run (see below).
    $recipient_batch = is_array( $recipient_batch ) ? array_values( array_map( 'intval', $recipient_batch ) ) : null;
    $requeue_args = [ (int) $activity_id, (int) $attempt, $queued_context ];
    if ( null !== $recipient_batch ) $requeue_args[] = $recipient_batch;
    $occurrence_context = iarf_restore_notification_announcement( (int) $activity_id, $queued_context );
    if ( null === $occurrence_context ) return;
    if ( function_exists( 'iarf_notification_activity_is_suppressed' ) && iarf_notification_activity_is_suppressed( $activity, $occurrence_context ) ) return;

    if (
        function_exists( 'iarf_notification_activity_uses_publication_quiet_window' )
        && iarf_notification_activity_uses_publication_quiet_window( $activity )
    ) {
        $quiet_state = iarf_notification_defer_until_activity_quiet(
            $activity_id,
            'iarf_async_group_notification',
            $requeue_args
        );
        if ( 'ready' !== $quiet_state ) return;
        $activity = new BP_Activity_Activity( (int) $activity_id );
        if ( empty( $activity->id ) ) return;
    }

    // A run arms its watchdog once the quiet window has passed, the planning run included: a run that dies from here on
    // is taken up again when the watchdog fires, and the ledger keeps what the dead run already sent from being sent again.
    $watchdog_armed = iarf_notification_batch_watchdog_start( 'iarf_async_group_notification', $requeue_args, 'iarf-network' );

    // Mentions are handled once, by the planning run.
    if ( null === $recipient_batch && function_exists( 'iarf_handle_mentions' ) ) {
        iarf_handle_mentions( $activity );
        $activity = new BP_Activity_Activity( (int) $activity_id );
        if ( empty( $activity->id ) ) return;
    }

    $delivery_source_type = iarf_activity_share_delivery_source_type( $activity );
    $delivery_source_id = (int) $activity_id;
    $meeting_notification_occurrence_kind = '';
    $is_scheduled_meeting_occurrence = false;
    $scheduled_meeting_start_at = '';
    $meeting_announcement_snapshot = null;
    if ( ! empty( $occurrence_context ) ) {
        $context_meeting_id = is_array( $occurrence_context ) ? absint( $occurrence_context['meeting_id'] ?? 0 ) : 0;
        $context_kind = is_array( $occurrence_context ) ? sanitize_key( $occurrence_context['occurrence_kind'] ?? '' ) : '';
        $activity_meeting_id = $activity->type === 'new_group_meeting'
            ? (int) bp_activity_get_meta( $activity_id, 'iarf_meeting_id', true )
            : 0;
        if ( 'meeting_publish' === $context_kind ) {
            // Initial publication carries its per-send subject in the queued
            // occurrence. The ledger identity stays the legacy activity one
            // so retries and dedupe behave exactly as before.
            if ( $context_meeting_id <= 0 || $activity_meeting_id <= 0 || $context_meeting_id !== $activity_meeting_id ) {
                error_log( sprintf(
                    'iarf-network: skipped invalid meeting notification occurrence: activity=%d kind=%s context_meeting=%d activity_meeting=%d',
                    (int) $activity_id,
                    $context_kind,
                    $context_meeting_id,
                    $activity_meeting_id
                ) );
                return;
            }
            $notification_identity = [
                'source_type' => 'activity',
                'source_id' => (int) $activity_id,
                'canonical' => 'activity|' . (int) $activity_id,
                'occurrence_kind' => 'meeting_publish',
                'meeting_id' => $context_meeting_id,
            ];
            if ( is_array( $occurrence_context ) && array_key_exists( 'notification_subject', $occurrence_context ) ) {
                $notification_identity['notification_subject'] = $occurrence_context['notification_subject'];
            }
        } else {
            $notification_identity = function_exists( 'iarf_resolve_meeting_notification_occurrence_identity' )
                ? iarf_resolve_meeting_notification_occurrence_identity( $occurrence_context, $activity_meeting_id )
                : null;
            if ( ! is_array( $notification_identity ) ) {
                error_log( sprintf(
                    'iarf-network: skipped invalid meeting notification occurrence: activity=%d kind=%s context_meeting=%d activity_meeting=%d',
                    (int) $activity_id,
                    $context_kind,
                    $context_meeting_id,
                    $activity_meeting_id
                ) );
                return;
            }
        }
        $delivery_source_type = $notification_identity['source_type'];
        $delivery_source_id = (int) $notification_identity['source_id'];
        $meeting_notification_occurrence_kind = (string) ( $notification_identity['occurrence_kind'] ?? '' );
        $is_scheduled_meeting_occurrence = 'meeting_schedule' === $meeting_notification_occurrence_kind;
        if ( $is_scheduled_meeting_occurrence ) {
            $scheduled_meeting_start_at = (string) $notification_identity['start_at'];
        }
        if ( array_key_exists( 'announcement_snapshot', $notification_identity ) ) {
            $meeting_announcement_snapshot = (string) $notification_identity['announcement_snapshot'];
        }
    }
    // A per-send email subject travels immutably with the queued occurrence.
    // It overrides only the inbox subject; push titles and the email body
    // heading below keep their generated values. Nothing is persisted on the
    // meeting or its activity, so a later send with a blank or omitted
    // subject falls back to the newly generated default.
    $meeting_occurrence_email_subject = function_exists( 'iarf_meeting_occurrence_notification_subject' )
        ? iarf_meeting_occurrence_notification_subject( $notification_identity ?? $occurrence_context )
        : '';

    if ( iarf_defer_activity_notification_for_media( 'iarf_async_group_notification', $activity_id, $attempt, $queued_context, $recipient_batch ) ) {
        if ( $watchdog_armed ) iarf_notification_batch_watchdog_stop( 'iarf_async_group_notification', $requeue_args, 'iarf-network' );
        return;
    }

    $group_id = $activity->item_id;
    $author_id = $activity->user_id;
    $group = groups_get_group( ['group_id' => $group_id] );
    
    if ( ! $group ) return;

    $author_name = bp_core_get_user_displayname( $author_id );
    $link = home_url( '/network/activity/' . $activity_id . '/' );
    
    $formatted_content = wpautop( stripslashes( $activity->content ) );

    $attachments = iarf_get_activity_attachments( $activity_id );
    $topic = bp_activity_get_meta( $activity_id, 'iarf_topic_title', true );
    $theme_slug = bp_activity_get_meta( $activity_id, 'iarf_theme_slug', true );

    // Check Notify All Status for this Topic
    $notifies = groups_get_groupmeta($group_id, 'iarf_notify_all_topics', true) ?: [];
    $is_topic_notify_all = ! empty( $topic ) && in_array( $topic, (array) $notifies, true );
    $is_post_notify_all = (bool) bp_activity_get_meta( $activity_id, '_iarf_notify_all', true );
    $suppress_email = iarf_notification_email_is_suppressed( $activity_id, $meeting_notification_occurrence_kind );

    // The theme, as those who follow it in this group have stored it, and its name.
    $theme_group_key = $theme_slug ? "group_{$group_id}:{$theme_slug}" : null;
    $group_themes = array_column( (array) groups_get_groupmeta( $group_id, 'iarf_forum_themes', true ), 'label', 'slug' );
    $theme_name = (string) ( $group_themes[ $theme_slug ] ?? ucfirst( (string) $theme_slug ) );

    $has_video = false;
    $has_image = false;
    $has_diagram = false;
    if ( is_array( $attachments ) ) {
        foreach ( $attachments as $att ) {
            if ( isset($att['type']) ) {
                if ( strpos($att['type'], 'video') !== false ) $has_video = true;
                if ( strpos($att['type'], 'image') !== false ) $has_image = true;
                if ( ( $att['media_kind'] ?? '' ) === 'diagram' || $att['type'] === 'image/svg+xml' ) $has_diagram = true;
            }
        }
    }
    $notification_identity = $notification_identity ?? null;
    $base_link = $link;

    // One written copy per language for the whole group fan-out: the
    // subject, titles, buttons, meeting card and enriched post are
    // built once for each recipient locale, inside that locale. A
    // shared post's own content is still resolved per recipient below.
    $copy_by_locale = [];
    $copy_for = function( int $recipient_id ) use ( &$copy_by_locale, $activity, $activity_id, $group, $group_id, $topic, $formatted_content, $attachments, $has_video, $has_image, $has_diagram, $base_link, $meeting_notification_occurrence_kind, $is_scheduled_meeting_occurrence, $scheduled_meeting_start_at, $meeting_announcement_snapshot, $meeting_occurrence_email_subject, $notification_identity, $occurrence_context ) {
        // Poll and calendar-event copies are TR-52b mail: write them
        // under English, never half in the recipient's language.
        $mail_user_id = in_array( $activity->type, [ 'new_scheduling_poll', 'iarf_poll', 'iarf_cal_new_event' ], true ) ? 0 : $recipient_id;
        $locale = IARF_Mail_Locale::locale_for_user( $mail_user_id );
        if ( isset( $copy_by_locale[ $locale ] ) ) return $copy_by_locale[ $locale ];
        $copy_by_locale[ $locale ] = IARF_Mail_Locale::in_locale( $mail_user_id, static function() use ( $activity, $activity_id, $group, $group_id, $topic, $formatted_content, $attachments, $has_video, $has_image, $has_diagram, $base_link, $meeting_notification_occurrence_kind, $is_scheduled_meeting_occurrence, $scheduled_meeting_start_at, $meeting_announcement_snapshot, $meeting_occurrence_email_subject, $notification_identity, $occurrence_context ) {
            $link = $base_link;
        $enriched_content = IARF_Quote_Heading::for_mail( iarf_enrich_email_content( $activity_id, $formatted_content ) );
        // Poll and calendar-event posts are TR-52b mail and keep their
        // English wording here; the in-scope group labels are written in
        // the recipient's language.
        $is_poll = in_array( $activity->type, [ 'new_scheduling_poll', 'iarf_poll' ], true );
        $is_localized_label = ! $is_poll && 'iarf_cal_new_event' !== $activity->type;
        $post_type_label = $is_poll ? 'Poll' : 'Event';
        $is_share_type = 'activity_share' === $activity->type;
        $is_meeting_type = 'new_group_meeting' === $activity->type;

        // Subject construction, whole sentences per type so each
        // language agrees in gender and word order.
        if ( $is_localized_label ) {
            if ( ! empty( $topic ) ) {
                if ( $is_share_type ) {
                    /* translators: 1: topic title, 2: group name. */
                    $email_subject = sprintf( __( 'New shared post “%1$s” in “%2$s”', 'iarf-network' ), $topic, $group->name );
                } elseif ( $is_meeting_type ) {
                    /* translators: 1: topic title, 2: group name. */
                    $email_subject = sprintf( __( 'New meeting “%1$s” in “%2$s”', 'iarf-network' ), $topic, $group->name );
                } else {
                    /* translators: 1: topic title, 2: group name. */
                    $email_subject = sprintf( __( 'New post “%1$s” in “%2$s”', 'iarf-network' ), $topic, $group->name );
                }
            } elseif ( $is_share_type ) {
                /* translators: %s: group name. */
                $email_subject = sprintf( __( 'New shared post in “%s”', 'iarf-network' ), $group->name );
            } elseif ( $is_meeting_type ) {
                /* translators: %s: group name. */
                $email_subject = sprintf( __( 'New meeting in “%s”', 'iarf-network' ), $group->name );
            } else {
                /* translators: %s: group name. */
                $email_subject = sprintf( __( 'New post in “%s”', 'iarf-network' ), $group->name );
            }
        } elseif ( ! empty( $topic ) ) {
            $email_subject = "New {$post_type_label} \"{$topic}\" in \"{$group->name}\"";
        } else {
            $email_subject = "New {$post_type_label} in \"{$group->name}\"";
        }

        // Recognised here, inside the switch (see the theme handler).
        $cleaned_txt = iarf_clean_notification_snippet( IARF_Quote_Heading::without_quotes( (string) $activity->content ) );
        $is_book_recommendation = in_array(
            $cleaned_txt,
            [ 'a book recommendation', function_exists( '__' ) ? __( 'a book recommendation', 'iarf-network' ) : '' ],
            true
        );
        $base_snippet = $is_book_recommendation ? '' : wp_trim_words($cleaned_txt, 20, '...');
        $snippet = $is_book_recommendation ? __( 'a book recommendation', 'iarf-network' ) : $base_snippet;
        $button_text = __( 'View Post', 'iarf-network' );
        $email_display_title = $is_localized_label
            ? ( $is_share_type ? __( 'New shared post', 'iarf-network' ) : ( $is_meeting_type ? __( 'New meeting', 'iarf-network' ) : __( 'New post', 'iarf-network' ) ) )
            : "New {$post_type_label}";
        $email_header_label = __( 'Discussion', 'iarf-network' );
        $email_preheader = $snippet;
        $email_author_verb = __( 'posted:', 'iarf-network' );
        $meeting = null;
        $push_title_override = '';
        $push_body_override = '';

        if ( $activity->type === 'iarf_cal_new_event' ) {
            $button_text = "View Event";
            $email_display_title = 'New event';
            $email_header_label = 'Calendar';
            if ( ! empty( $activity->primary_link ) ) {
                $link = $activity->primary_link;
            }
            if ( empty( $snippet ) || $snippet === '...' || $snippet === 'an event' ) {
                $snippet = "Shared a new event";
            }
            $email_preheader = $snippet;
        } elseif ( $activity->type === 'new_scheduling_poll' ) {
            $button_text = "Vote Now";
            $email_display_title = 'New scheduling poll';
            $email_header_label = 'Poll';
            $email_preheader = 'Select your availability in a new scheduling poll.';
            $snippet = "Created a new scheduling poll";
            $enriched_content = "<div style='background:#f0f9ff; border:1px solid #bae6fd; padding:15px; border-radius:8px; margin-bottom:15px; text-align:center;'>Please select your availability using the button below.</div>" . $enriched_content;
        } elseif ( $activity->type === 'iarf_poll' ) {
            $button_text = "Vote Now";
            $email_display_title = 'New poll';
            $email_header_label = 'Poll';
            $email_preheader = 'A new poll is ready for your vote.';
            $snippet = "Created a new poll";
            $enriched_content = "<div style='background:#f0f9ff; border:1px solid #bae6fd; padding:15px; border-radius:8px; margin-bottom:15px; text-align:center;'>Please cast your vote using the button below.</div>" . $enriched_content;
        } elseif ( $activity->type === 'activity_share' ) {
            $email_display_title = __( 'Shared post', 'iarf-network' );
            $email_author_verb = __( 'shared:', 'iarf-network' );
            // Content and previews are resolved per recipient below.
        } elseif ( $activity->type === 'new_group_meeting' ) {
            $button_text = __( 'View Meeting', 'iarf-network' );
            $email_header_label = __( 'Meeting', 'iarf-network' );
            $meeting_id = (int) bp_activity_get_meta( $activity_id, 'iarf_meeting_id', true );
            $meeting_link = $meeting_id > 0 ? home_url( '/network/groups/' . $group->slug . '/meetings/' . $meeting_id ) : '';
            if ( $meeting_link ) {
                $link = $meeting_link;
            }

            $fallback_title = '';
            $action_plain = trim( wp_strip_all_tags( (string) $activity->action ) );
            if ( preg_match( '/:\s*(.+)$/', $action_plain, $matches ) ) {
                $fallback_title = sanitize_text_field( $matches[1] );
            }

            $meeting = function_exists( 'iarf_meetings_get_activity_card_data' ) ? iarf_meetings_get_activity_card_data( $meeting_id ) : null;
            $meeting_title = $fallback_title ?: __( 'Meeting', 'iarf-network' );
            $utc_label = '';
            $poll_link = '';
            $polling_open = false;

            if ( $meeting ) {
                // The queued occurrence captures its selected instant. Use that
                // immutable value in the notification payload if a later
                // reschedule updated the meeting record before this worker ran.
                if ( $is_scheduled_meeting_occurrence && $scheduled_meeting_start_at ) {
                    $meeting['start_at'] = $scheduled_meeting_start_at;
                }
                $meeting_announcement = null !== $meeting_announcement_snapshot
                    ? $meeting_announcement_snapshot
                    : ( function_exists( 'iarf_normalize_meeting_announcement_snapshot' )
                        ? iarf_normalize_meeting_announcement_snapshot( $meeting['announcement'] ?? '' )
                        : trim( wp_kses_post( $meeting['announcement'] ?? '' ) ) );
                $meeting_title = ! empty( $meeting['title'] ) ? sanitize_text_field( (string) $meeting['title'] ) : $meeting_title;
                $meeting_timezone = ! empty( $meeting['timezone'] ) ? sanitize_text_field( (string) $meeting['timezone'] ) : ( wp_timezone_string() ?: 'UTC' );
                $meeting_tz_obj = wp_timezone();
                try {
                    $meeting_tz_obj = new DateTimeZone( $meeting_timezone );
                } catch ( Exception $e ) {
                    $meeting_timezone = wp_timezone_string() ?: 'UTC';
                    $meeting_tz_obj = wp_timezone();
                }

                if ( ! empty( $meeting['scheduling_poll_id'] ) && $meeting_link ) {
                    // Meeting-linked polls live in the meeting workspace so invited
                    // meeting participants can vote without group-wide access.
                    $poll_link = $meeting_link . '/scheduling';
                }
                $polling_open = ! empty( $meeting['scheduling_poll_id'] ) && empty( $meeting['start_at'] );

                $date = __( 'Scheduling poll open [UTC TBD]', 'iarf-network' );
                if ( ! empty( $meeting['start_at'] ) ) {
                    $start_ts = strtotime( (string) $meeting['start_at'] );
                    if ( $start_ts ) {
                        $utc_label = gmdate( 'Y-m-d H:i', $start_ts ) . ' UTC';
                        $event_date = wp_date( function_exists( '_x' ) ? _x( 'M j, Y g:i a', 'meeting date and time in a group meeting notice', 'iarf-network' ) : 'M j, Y g:i a', $start_ts, $meeting_tz_obj );
                        $event_label = str_replace( '_', ' ', $meeting_timezone );
                        $date = $event_date . ' (' . $event_label . ') [' . $utc_label . ']';
                    }
                }

                if ( $polling_open && $poll_link ) {
                    if ( 'meeting_republish' === $meeting_notification_occurrence_kind ) {
                        /* translators: 1: meeting title, 2: group name. */
                        $email_subject = sprintf( __( 'Scheduling reminder: %1$s (%2$s)', 'iarf-network' ), $meeting_title, $group->name );
                        $email_display_title = __( 'Scheduling reminder', 'iarf-network' );
                        /* translators: %s: meeting title. */
                        $email_preheader = sprintf( __( 'Reminder to choose a time for %s.', 'iarf-network' ), $meeting_title );
                        /* translators: %s: meeting title. */
                        $snippet = sprintf( __( 'Scheduling reminder for %s', 'iarf-network' ), $meeting_title );
                        $push_title_override = __( 'Scheduling reminder', 'iarf-network' );
                    } else {
                        /* translators: 1: meeting title, 2: group name. */
                        $email_subject = sprintf( __( 'Choose a meeting time: %1$s (%2$s)', 'iarf-network' ), $meeting_title, $group->name );
                        $email_display_title = __( 'Choose a meeting time', 'iarf-network' );
                        /* translators: %s: meeting title. */
                        $email_preheader = sprintf( __( 'Vote on candidate times for %s.', 'iarf-network' ), $meeting_title );
                        /* translators: %s: meeting title. */
                        $snippet = sprintf( __( 'Vote on scheduling poll for %s', 'iarf-network' ), $meeting_title );
                        $push_title_override = __( 'Choose a meeting time', 'iarf-network' );
                    }
                    $button_text = __( 'Vote on Meeting Time', 'iarf-network' );
                    $link = $poll_link;
                    /* translators: 1: meeting title, 2: group name. */
                    $push_body_override = sprintf( __( '%1$s in %2$s', 'iarf-network' ), $meeting_title, $group->name );
                } elseif ( $utc_label ) {
                    if ( 'meeting_republish' === $meeting_notification_occurrence_kind ) {
                        /* translators: 1: meeting title, 2: group name. */
                        $email_subject = sprintf( __( 'Meeting reminder: %1$s (%2$s)', 'iarf-network' ), $meeting_title, $group->name );
                        $email_display_title = __( 'Meeting reminder', 'iarf-network' );
                        /* translators: 1: meeting title, 2: scheduled date and time. */
                        $email_preheader = sprintf( __( 'Reminder: %1$s is scheduled for %2$s.', 'iarf-network' ), $meeting_title, $date );
                        /* translators: %s: meeting title. */
                        $snippet = sprintf( __( 'Reminder for %s', 'iarf-network' ), $meeting_title );
                        $push_title_override = __( 'Meeting reminder', 'iarf-network' );
                        /* translators: 1: meeting title, 2: group name, 3: UTC date and time. */
                        $push_body_override = sprintf( __( '%1$s in %2$s [%3$s]', 'iarf-network' ), $meeting_title, $group->name, $utc_label );
                    } else {
                        /* translators: 1: meeting title, 2: group name. */
                        $email_subject = sprintf( __( 'Meeting scheduled: %1$s (%2$s)', 'iarf-network' ), $meeting_title, $group->name );
                        $email_display_title = __( 'Meeting scheduled', 'iarf-network' );
                        /* translators: 1: meeting title, 2: scheduled date and time. */
                        $email_preheader = sprintf( __( '%1$s is scheduled for %2$s.', 'iarf-network' ), $meeting_title, $date );
                        $snippet = $meeting_title;
                        $push_title_override = __( 'Meeting scheduled', 'iarf-network' );
                        /* translators: 1: meeting title, 2: group name, 3: UTC date and time. */
                        $push_body_override = sprintf( __( '%1$s in %2$s [%3$s]', 'iarf-network' ), $meeting_title, $group->name, $utc_label );
                    }
                } else {
                    /* translators: 1: meeting title, 2: group name. */
                    $email_subject = sprintf( __( 'Meeting created: %1$s - %2$s', 'iarf-network' ), $meeting_title, $group->name );
                    $email_display_title = __( 'Meeting created', 'iarf-network' );
                    /* translators: %s: meeting title. */
                    $email_preheader = sprintf( __( 'Meeting details for %s.', 'iarf-network' ), $meeting_title );
                    /* translators: %s: meeting title. */
                    $snippet = sprintf( __( 'Created a new group meeting: %s', 'iarf-network' ), $meeting_title );
                    $push_title_override = __( 'New Meeting Created', 'iarf-network' );
                    /* translators: 1: meeting title, 2: group name. */
                    $push_body_override = sprintf( __( '%1$s in %2$s', 'iarf-network' ), $meeting_title, $group->name );
                }

                if ( '' !== $meeting_occurrence_email_subject ) {
                    $email_subject = $meeting_occurrence_email_subject;
                }

                $date_block = $polling_open
                    ? "<div style='margin-top:12px;'><strong>" . esc_html( __( 'Meeting time', 'iarf-network' ) ) . "</strong><div style='margin-top:4px; color:#1f2937;'>" . esc_html( __( 'To be decided by the scheduling poll', 'iarf-network' ) ) . "</div></div>"
                    : "<div style='margin-top:12px;'><strong>" . esc_html( __( 'Date & Time', 'iarf-network' ) ) . "</strong><div style='margin-top:4px; color:#1f2937;'>" . esc_html( $date ) . "</div></div>";
                $description = ! empty( $meeting['description'] ) ? wpautop( wp_kses_post( $meeting['description'] ) ) : '';
                $description_block = $description
                    ? "<div style='margin-top:8px; color:#1f2937; line-height:1.55;'>{$description}</div>"
                    : '';
                $announcement_block = $meeting_announcement !== ''
                    ? "<div style='margin:0 0 14px; padding:12px 14px; border-left:4px solid " . IARF_Email_Brand::accent_colour() . "; background:#eff6ff; color:#1f2937; line-height:1.55;'>" . wpautop( wp_kses_post( $meeting_announcement ) ) . "</div>"
                    : '';

                $resource_links = [];
                if ( ! empty( $meeting['artifacts'] ) && is_array( $meeting['artifacts'] ) ) {
                    foreach ( $meeting['artifacts'] as $artifact ) {
                        $artifact_url = esc_url( ! empty( $artifact['url'] ) ? (string) $artifact['url'] : (string) ( $artifact['download_url'] ?? '' ) );
                        if ( '' === $artifact_url ) continue;

                        $artifact_title = trim( (string) ( $artifact['title'] ?? '' ) );
                        if ( '' === $artifact_title ) {
                            $artifact_title = trim( (string) ( $artifact['file_name'] ?? '' ) );
                        }
                        if ( '' === $artifact_title ) {
                            $artifact_title = ucfirst( (string) ( $artifact['kind'] ?? 'document' ) ) ?: __( 'Document', 'iarf-network' );
                        }
                        $resource_links[] = "<li><a href='" . $artifact_url . "' style='color:" . IARF_Email_Brand::accent_colour() . "; font-weight:600;'>" . esc_html( $artifact_title ) . "</a></li>";
                    }
                }
                $meeting_resources = $resource_links
                    ? "<div style='margin-top:12px;'><strong>" . esc_html( __( 'Meeting resources', 'iarf-network' ) ) . "</strong><ul style='margin:6px 0 0 18px; padding:0;'>" . implode( '', $resource_links ) . "</ul></div>"
                    : '';

                $gcal_link = '';
                $ics_link = '';
                if ( ! empty( $meeting['start_at'] ) ) {
                    $gcal_link = ( new IARF_Meetings_Service() )->generate_gcal_export_link( $meeting );
                    $token = function_exists( 'iarf_generate_meeting_ics_token' )
                        ? iarf_generate_meeting_ics_token( (int) $group->id, (int) $meeting['id'] )
                        : '';
                    if ( $token ) {
                        $ics_link = home_url( '/wp-json/iarf/v1/groups/' . (int) $group->id . '/meetings/' . (int) $meeting['id'] . '/ics?token=' . rawurlencode( $token ) );
                    }
                }

                $calendar_links = '';
                if ( ! $polling_open && ( $gcal_link || $ics_link ) ) {
                    $calendar_links = "<div style='margin-top:12px;'><strong>" . esc_html( __( 'Add to calendar', 'iarf-network' ) ) . "</strong><ul style='margin:6px 0 0 18px; padding:0;'>" .
                        ( $gcal_link ? "<li><a href='" . esc_url( $gcal_link ) . "' target='_blank' style='color:" . IARF_Email_Brand::accent_colour() . ";'>Google Calendar</a></li>" : '' ) .
                        ( $ics_link ? "<li><a href='" . esc_url( $ics_link ) . "' style='color:" . IARF_Email_Brand::accent_colour() . ";'>" . esc_html( __( 'ICS file', 'iarf-network' ) ) . "</a></li>" : '' ) .
                        "</ul></div>";
                }
                $timezone_hint = "<p style='margin:12px 0 0; color:#475569; font-size:13px;'>" . esc_html( __( 'Times in your local timezone are available on the meeting page.', 'iarf-network' ) ) . "</p>";
                $enriched_content = $announcement_block . "<div style='background:#f8fafc; border:1px solid #dbeafe; padding:15px; border-radius:8px; margin-bottom:15px;'><div style='font-size:16px; font-weight:700; color:#111827; margin-bottom:8px;'>" . esc_html( $meeting_title ) . "</div>" . $description_block . $date_block . $calendar_links . $meeting_resources . $timezone_hint . "</div>";
            } else {
                /* translators: 1: meeting title, 2: group name. */
                $email_subject = sprintf( __( 'Meeting created: %1$s - %2$s', 'iarf-network' ), $meeting_title, $group->name );
                $email_display_title = __( 'Meeting created', 'iarf-network' );
                $email_header_label = __( 'Meeting', 'iarf-network' );
                /* translators: %s: meeting title. */
                $email_preheader = sprintf( __( 'Meeting details for %s.', 'iarf-network' ), $meeting_title );
                /* translators: %s: meeting title. */
                $snippet = sprintf( __( 'Created a new group meeting: %s', 'iarf-network' ), $meeting_title );
                $enriched_content = "<div style='background:#f8fafc; border:1px solid #dbeafe; padding:15px; border-radius:8px; margin-bottom:15px;'><strong>" . esc_html( $meeting_title ) . "</strong><p style='margin:10px 0 0; color:#475569; font-size:13px;'>" . esc_html( __( 'Times in your local timezone are available on the meeting page.', 'iarf-network' ) ) . "</p></div>";
                $push_title_override = __( 'New Meeting Created', 'iarf-network' );
                /* translators: 1: meeting title, 2: group name. */
                $push_body_override = sprintf( __( '%1$s in %2$s', 'iarf-network' ), $meeting_title, $group->name );
            }
        }

        if ( ! empty( $attachments ) && is_array( $attachments ) ) {
            if ( empty( $snippet ) || $snippet === '...' ) {
                if ($has_video) $snippet = __( 'Shared a video', 'iarf-network' );
                elseif ($has_diagram) $snippet = __( 'Shared a diagram', 'iarf-network' );
                elseif ($has_image) $snippet = __( 'Shared a photo', 'iarf-network' );
                else $snippet = __( 'Shared a file', 'iarf-network' );
            }
        }

        if ( $has_video ) $button_text = __( 'Watch Video', 'iarf-network' );
        elseif ( $has_diagram ) $button_text = __( 'View Diagram', 'iarf-network' );
        elseif ( $has_image ) $button_text = __( 'View Photo', 'iarf-network' );
        if ( $activity->type === 'new_scheduling_poll' ) $button_text = "Vote Now";
        if ( $activity->type === 'new_group_meeting' && $button_text === __( 'View Post', 'iarf-network' ) ) $button_text = __( 'View Meeting', 'iarf-network' );

        if ( $activity->type === 'new_group_meeting' && function_exists( 'iarf_notification_meeting_email_subject' ) ) {
            $email_subject = iarf_notification_meeting_email_subject(
                $notification_identity ?? $occurrence_context,
                (int) $activity_id,
                $email_subject
            );
        } elseif ( function_exists( 'iarf_notification_activity_email_subject' ) ) {
            $email_subject = iarf_notification_activity_email_subject( (int) $activity_id, $email_subject );
        }

        $push_title = $push_title_override ?: ( $is_localized_label
            ? ( $is_share_type
                ? sprintf(
                    /* translators: %s: group name. */
                    __( 'New shared post in %s', 'iarf-network' ),
                    $group->name
                )
                : ( $is_meeting_type
                    ? sprintf(
                        /* translators: %s: group name. */
                        __( 'New meeting in %s', 'iarf-network' ),
                        $group->name
                    )
                    : sprintf(
                        /* translators: %s: group name. */
                        __( 'New post in %s', 'iarf-network' ),
                        $group->name
                    ) ) )
            : "New {$post_type_label} in {$group->name}" );

        return [
            'subject' => $email_subject,
            'display_title' => $email_display_title,
            'header_label' => $email_header_label,
            'preheader' => $email_preheader,
            'author_verb' => $email_author_verb,
            'button_text' => $button_text,
            'enriched_content' => $enriched_content,
            'snippet' => $snippet,
            'link' => $link,
            'push_title' => $push_title,
            'push_body_override' => $push_body_override,
            'meeting' => $meeting,
        ];
        } );
        return $copy_by_locale[ $locale ];
    };

    // A meeting's schedule and republish are new notices, so the mentions made in its announcement leave nobody out of them.
    $excluded_users = in_array( $meeting_notification_occurrence_kind, [ 'meeting_schedule', 'meeting_republish' ], true )
        ? []
        : iarf_mention_publication_reached_ids( $activity_id );

    if ( $activity->type === 'activity_share' ) {
        $sec_id = !empty($activity->secondary_item_id) ? (int)$activity->secondary_item_id : 0;
        if ( $sec_id ) {
            $orig_act = new BP_Activity_Activity( $sec_id );
            if ( !empty($orig_act->id) && $orig_act->user_id ) {
                $excluded_users[] = $orig_act->user_id;
            }
        }
    }

    $force_notify_all = ( $is_topic_notify_all || $is_post_notify_all );
    if ( null === $recipient_batch ) {
        // Planning: the audience is split into batches, each queued as its own run. This run sends nothing.
        $planned = true;
        $audience = iarf_group_notification_audience( $activity, $activity_id, $group_id, $topic, $is_topic_notify_all, $is_post_notify_all );
        foreach ( array_chunk( $audience, IARF_GROUP_NOTIFICATION_BATCH_SIZE ) as $batch ) {
            if ( ! iarf_notification_schedule_action( 'iarf_async_group_notification', [ (int) $activity_id, (int) $attempt, $queued_context, $batch ], 0, 'iarf-network' ) ) {
                $planned = false;
            }
        }
        $continued = $planned;
        if ( ! $planned ) {
            $continued = (bool) iarf_notification_schedule_retry( 'iarf_async_group_notification', [ (int) $activity_id, (int) $attempt + 1, $queued_context ], $attempt );
        }
        // The batches (or the retry that takes their place) are queued, so the planning run's watchdog can go. When neither
        // was queued, the watchdog stays and plans the audience again when it fires.
        if ( $watchdog_armed && $continued ) {
            iarf_notification_batch_watchdog_stop( 'iarf_async_group_notification', $requeue_args, 'iarf-network' );
        }
        return;
    }
    $recipient_ids = $recipient_batch;

    $reply_audience = iarf_email_reply_audience( $activity, (int) $author_id, (string) $author_name );

    $delivery_failed = false;
    $course_readers = iarf_notification_activity_course_readers( $activity, $recipient_ids );
    foreach ( $recipient_ids as $recipient_id ) {
        $recipient_id = (int) $recipient_id;
        if ( $recipient_id == $author_id ) continue;
        if ( in_array( $recipient_id, array_map( 'intval', $excluded_users ), true ) ) continue;
        if ( ! iarf_notification_recipient_can_view_activity( $recipient_id, $activity, $course_readers ) ) continue;

        $copy = $copy_for( $recipient_id );
        // Poll and calendar-event mail is written under English (see the copy builder).
        $mail_user_id = in_array( $activity->type, [ 'new_scheduling_poll', 'iarf_poll', 'iarf_cal_new_event' ], true ) ? 0 : $recipient_id;
        $enriched_content = $copy['enriched_content'];
        $snippet = $copy['snippet'];
        $email_preheader = $copy['preheader'];
        $link = $copy['link'];
        if ( 'activity_share' === $activity->type ) {
            $shared_payload = IARF_Mail_Locale::in_locale( $recipient_id, static fn() => iarf_shared_post_notification_payload( $activity, $recipient_id ) );
            $enriched_content = $shared_payload['html'];
            $snippet = wp_trim_words( $shared_payload['text'], 20, '...' );
            $email_preheader = $snippet;
        }

        // Whoever follows the theme in this group hears of each post in it, also with a digest or with the group switched off.
        $follows_theme = $theme_group_key && in_array( $theme_group_key, (array) get_user_meta( $recipient_id, 'iarf_theme_subscriptions', true ), true );
        $wants = static fn( string $channel ): bool => iarf_notification_channel_is_enabled( $recipient_id, $channel, $group_id, 'activity', $force_notify_all );
        $hears = static fn( string $channel ): bool => $wants( $channel ) || ( $follows_theme && iarf_notification_channel_is_allowed( $recipient_id, $channel ) );

        if ( $hears( 'push' ) ) {
            $push_title = $copy['push_title'];
            $push_body = $copy['push_body_override'] ?: "{$author_name}: {$snippet}";
            $push_tag = 'activity-' . (int) $activity_id;
            if ( 'meeting_schedule' === $meeting_notification_occurrence_kind ) {
                $push_tag = 'meeting-schedule-' . $delivery_source_id;
            } elseif ( 'meeting_republish' === $meeting_notification_occurrence_kind ) {
                $push_tag = 'meeting-republish-' . $delivery_source_id;
            }
            $delivery_failed = ! iarf_notification_deliver_once( $delivery_source_type, $delivery_source_id, $recipient_id, 'push', function() use ( $recipient_id, $mail_user_id, $push_title, $push_body, $link, $author_id, $push_tag ) {
                return IARF_Mail_Locale::in_locale( $mail_user_id, static function() use ( $recipient_id, $push_title, $push_body, $link, $author_id, $push_tag ) {
                    return iarf_send_web_push($recipient_id, [
                        'title' => $push_title,
                        'body'  => $push_body,
                        'url'   => $link,
                        'icon'  => get_avatar_url($author_id),
                        'tag'   => $push_tag,
                    ]);
                } );
            } ) || $delivery_failed;
        }

        // A new or newly dated meeting offers its reply links to the people who may answer it. A date poll asks the
        // same question, so while it is open the mail carries none.
        $reply_meeting = is_array( $copy['meeting'] ?? null ) ? $copy['meeting'] : null;
        $reply_meeting_id = $reply_meeting && ! ( ! empty( $reply_meeting['scheduling_poll_id'] ) && empty( $reply_meeting['start_at'] ) )
            ? (int) ( $reply_meeting['id'] ?? 0 )
            : 0;

        if ( ! $suppress_email && $hears( 'email' ) ) {
            $user = get_userdata( $recipient_id );
            // The footer names the theme only when the mail would not have come without it.
            $is_theme_footer = ! $wants( 'email' );

            $reply_to = iarf_generate_reply_to( $recipient_id, 'activity', $activity_id );

            $zoom_join_url = $activity->type === 'new_group_meeting' && ! empty( $copy['meeting']['zoom_join_url'] )
                ? (string) $copy['meeting']['zoom_join_url']
                : '';

            $delivery_failed = ! iarf_notification_deliver_once( $delivery_source_type, $delivery_source_id, $recipient_id, 'email', function() use ( $user, $copy, $author_name, $enriched_content, $email_preheader, $link, $reply_to, $reply_audience, $activity, $mail_user_id, $is_theme_footer, $theme_name, $zoom_join_url, $reply_meeting_id, $recipient_id ) {
                return IARF_Mail_Locale::in_locale( $mail_user_id, static function() use ( $user, $copy, $author_name, $enriched_content, $email_preheader, $link, $reply_to, $reply_audience, $activity, $is_theme_footer, $theme_name, $zoom_join_url, $reply_meeting_id, $recipient_id ) {
                    $footer_context = "";
                    if ( $is_theme_footer ) {
                        /* translators: %s: theme name. */
                        $footer_context = "<br><span style='font-size:11px; color:#888;'>" . sprintf( __( 'You received this email immediately because you are subscribed to the <strong>%s</strong> theme.', 'iarf-network' ), esc_html( $theme_name ) ) . "</span>";
                    }
                    // Written inside the reader's locale switch, for someone who may answer the meeting.
                    $reply_html = $reply_meeting_id > 0
                        ? iarf_email_meeting_reply_row( $reply_meeting_id, $recipient_id, $link )
                        : '';
                    $secondary_button = [];
                    if ( '' !== $zoom_join_url ) {
                        $secondary_button = [
                            'text' => __( 'Join Meeting', 'iarf-network' ),
                            'link' => $zoom_join_url,
                        ];
                    }
                    return iarf_send_notification_email( [
                        'stream' => 'activity',
                        'to' => $user->user_email,
                        'subject' => $copy['subject'],
                        'display_title' => $copy['display_title'],
                        'header_label' => $copy['header_label'],
                        'preheader' => $email_preheader,
                        'author_name' => $author_name,
                        'author_verb' => $copy['author_verb'],
                        'content' => $enriched_content . $footer_context,
                        'link' => $link,
                        'button_text' => $copy['button_text'],
                        'target_user' => $user,
                        'show_author_header' => $activity->type !== 'new_group_meeting',
                        'reply_to' => $reply_to,
                        'reply_audience' => $reply_audience,
                        'show_reply_tip' => $activity->type !== 'new_group_meeting',
                        'secondary_button' => $secondary_button,
                        'cta_placement' => 'bottom',
                        'reply_html' => $reply_html,
                    ] );
                } );
            } ) || $delivery_failed;
        }

        if ( $hears( 'in_app' ) ) {
            $allow_occurrence_duplicate = in_array(
                $meeting_notification_occurrence_kind,
                [ 'meeting_schedule', 'meeting_republish' ],
                true
            );
            $delivery_failed = ! iarf_notification_deliver_once( $delivery_source_type, $delivery_source_id, $recipient_id, 'in_app', function() use ( $recipient_id, $activity_id, $author_id, $allow_occurrence_duplicate ) {
                return bp_notifications_add_notification( [
                    'user_id'           => $recipient_id,
                    'item_id'           => $activity_id,
                    'secondary_item_id' => $author_id,
                    'component_name'    => 'activity',
                    'component_action'  => 'new_group_update',
                    'date_notified'     => bp_core_current_time(),
                    'is_new'            => 1,
                    'allow_duplicate'   => $allow_occurrence_duplicate,
                ] );
            } ) || $delivery_failed;
        }
    }

    if ( $delivery_failed ) {
        $retry_args = [ (int) $activity_id, (int) $attempt + 1 ];
        if ( ! empty( $queued_context ) || null !== $recipient_batch ) {
            $retry_args[] = $queued_context;
        }
        if ( null !== $recipient_batch ) {
            $retry_args[] = $recipient_batch;
        }
        iarf_notification_schedule_retry( 'iarf_async_group_notification', $retry_args, $attempt );
    }
    // The retry, if there is one, is queued before the watchdog goes, so the batch is never left with neither.
    if ( $watchdog_armed ) {
        iarf_notification_batch_watchdog_stop( 'iarf_async_group_notification', $requeue_args, 'iarf-network' );
    }
}, 10, 4 );
