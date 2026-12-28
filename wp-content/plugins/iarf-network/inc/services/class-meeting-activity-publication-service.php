<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-activity-service.php';

/** Own the meeting activity projection and its postcommit notification handoff. */
final class IARF_Meeting_Activity_Publication_Service {
    /** Called only after a complete canonical meeting has been committed. */
    public function publish_created( $group_id, $meeting_id, array $payload, $operation_id ) {
        $meeting = ( new IARF_Meeting_Read_Store() )->find_for_group( (int) $group_id, (int) $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( empty( $payload['publish_activity'] ) ) return [ 'activity_id' => 0, 'email_notification_requested' => false ];
        $group = groups_get_group( [ 'group_id' => (int) $group_id ] );
        if ( empty( $group->id ) ) return new WP_Error( 'meeting_group_missing', __( 'The linked meeting group is unavailable.', 'iarf-network' ), [ 'status' => 404, 'retryable' => false ] );
        $notify = ! empty( $payload['send_notifications'] );
        $email = $notify && ! empty( $payload['send_email_notifications'] );
        $context = [
            'occurrence_kind' => 'meeting_publish',
            'meeting_id' => (int) $meeting_id,
            'publication_operation_id' => (int) $operation_id,
            'notification_subject' => (string) ( $payload['notification_subject'] ?? '' ),
        ];
        $result = $this->create(
            $group, (int) $meeting_id, ! empty( $payload['notify_all'] ), ! $email,
            $context, $notify, (int) ( $meeting->created_by ?? 0 ), null,
            $notify ? $context['notification_subject'] : '',
            [ 'suppress_notifications' => ! $notify ]
        );
        if ( is_wp_error( $result ) ) return $result;
        $activity_id = (int) $result['activity_id'];
        if ( $activity_id && function_exists( 'iarf_topic_access_subscribe_user_to_root' ) ) {
            foreach ( (array) ( $payload['participant_user_ids'] ?? [] ) as $user_id ) {
                iarf_topic_access_subscribe_user_to_root( $activity_id, (int) $user_id );
            }
        }
        return [ 'activity_id' => $activity_id, 'email_notification_requested' => $email ];
    }

    public function create( $group, $meeting_id, $notify_all = false, $suppress_email = false, $occurrence_context = [], $dispatch_notification = true, $actor_user_id = 0, $meeting_snapshot = null, $notification_subject = '', array $preparation = [] ) {
        $after_projection = $preparation['after_projection'] ?? null;
        $project_existing = $preparation['project_existing'] ?? true;
        $projection = function( $canonical ) use ( $meeting_snapshot, $meeting_id, $group ) {
            return is_object( $meeting_snapshot )
                && (int) ( $meeting_snapshot->id ?? 0 ) === (int) $meeting_id
                && (int) ( $meeting_snapshot->group_id ?? 0 ) === (int) $group->id
                ? clone $meeting_snapshot
                : clone $canonical;
        };
        $user_id = (int) $actor_user_id > 0 ? (int) $actor_user_id : get_current_user_id();
        return ( new IARF_Meeting_Activity_Service() )->prepare(
            (int) $group->id,
            $meeting_id,
            function( $canonical ) use ( $projection, $group, $meeting_id, $user_id, $preparation ) {
                if ( isset( $preparation['allow_create'] ) && ! $preparation['allow_create'] ) {
                    return new WP_Error( 'meeting_activity_suppressed', __( 'The meeting activity cannot be created while publication is disabled.', 'iarf-network' ) );
                }
                $meeting = $projection( $canonical );
                $action = sprintf(
                    '%s created a meeting in the group <a href="%s">%s</a>: %s',
                    bp_core_get_userlink( $user_id ),
                    esc_url( bp_get_group_url( $group ) ),
                    esc_html( $group->name ),
                    esc_html( $meeting->title )
                );
                return bp_activity_add( [
                    'action' => $action,
                    'content' => $meeting->announcement ?? '',
                    'component' => 'groups',
                    'type' => 'new_group_meeting',
                    'item_id' => (int) $group->id,
                    'secondary_item_id' => (int) $meeting_id,
                    'user_id' => $user_id,
                    'hide_sitewide' => true,
                ] );
            },
            function( $prepared ) use ( $projection, $group, $meeting_id, $notify_all, $suppress_email, $occurrence_context, $dispatch_notification, $notification_subject, $after_projection, $project_existing, $preparation ) {
                $meeting = $projection( $prepared['meeting'] );
                $activity_id = $prepared['activity_id'];
                $meeting->activity_id = $activity_id;
                if ( ! $prepared['created'] && ( $project_existing || $prepared['linked'] ) ) {
                    $updated = $this->update( $meeting );
                    if ( is_wp_error( $updated ) ) return $updated;
                }
                if ( $prepared['created'] || $prepared['linked'] ) {
                    $saved = IARF_Resource_Activity_Service::write_meta( (int) $activity_id, 'iarf_meeting_id', (int) $meeting_id );
                    if ( is_wp_error( $saved ) ) return $saved;
                    $saved = IARF_Resource_Activity_Service::write_meta( (int) $activity_id, 'iarf_topic_title', sanitize_text_field( $meeting->title ) );
                    if ( is_wp_error( $saved ) ) return $saved;
                    $forum_themes = groups_get_groupmeta( (int) $group->id, 'iarf_forum_themes', true ) ?: [];
                    foreach ( $forum_themes as $theme ) {
                        if ( isset( $theme['slug'] ) && ( $theme['slug'] === 'meetings' || $theme['slug'] === 'meeting' ) ) {
                            $saved = IARF_Resource_Activity_Service::write_meta( (int) $activity_id, 'iarf_theme_slug', $theme['slug'] );
                            if ( is_wp_error( $saved ) ) return $saved;
                            break;
                        }
                    }
                    if ( $notify_all ) {
                        $saved = IARF_Resource_Activity_Service::write_meta( (int) $activity_id, '_iarf_notify_all', 1 );
                        if ( is_wp_error( $saved ) ) return $saved;
                    }
                    if ( $suppress_email ) {
                        $saved = IARF_Resource_Activity_Service::write_meta( (int) $activity_id, '_iarf_suppress_email', 1 );
                        if ( is_wp_error( $saved ) ) return $saved;
                    }
                    if ( $prepared['created'] && function_exists( 'iarf_trigger_index_sync_for_activity' ) ) {
                        $saved = iarf_trigger_index_sync_for_activity( $activity_id );
                        if ( is_wp_error( $saved ) ) return $saved;
                    }
                }
                if ( ! empty( $preparation['suppress_notifications'] ) ) {
                    $saved = IARF_Resource_Activity_Service::write_meta( (int) $activity_id, '_iarf_notification_mode_requested', 'none' );
                    if ( is_wp_error( $saved ) ) return $saved;
                }
                if ( $prepared['created'] && function_exists( 'iarf_schedule_mention_scan' ) ) {
                    iarf_schedule_mention_scan( $activity_id );
                }
                if ( is_callable( $after_projection ) ) {
                    $result = $after_projection( $prepared, $meeting );
                    if ( is_wp_error( $result ) || false === $result ) return $result;
                }
                if ( $dispatch_notification ) {
                    if (
                        '' !== $notification_subject
                        && is_string( $notification_subject )
                        && empty( $occurrence_context )
                        && function_exists( 'iarf_normalize_meeting_notification_subject' )
                        && function_exists( 'iarf_activity_notification_occurrence_context_version' )
                        && iarf_activity_notification_occurrence_context_version() >= 3
                    ) {
                        $normalized_subject = iarf_normalize_meeting_notification_subject( $notification_subject );
                        if ( ! is_wp_error( $normalized_subject ) && '' !== $normalized_subject ) {
                            // Per-send subject stays out of meeting and activity storage.
                            $occurrence_context = [
                                'occurrence_kind' => 'meeting_publish',
                                'meeting_id' => (int) $meeting_id,
                                'notification_subject' => $normalized_subject,
                            ];
                        }
                    }
                    return $this->dispatch( $activity_id, $occurrence_context );
                }
                return true;
            },
            $preparation['reference_data'] ?? [],
            $preparation['retryable'] ?? false,
            static fn( $canonical ) => sanitize_text_field( (string) ( $projection( $canonical )->title ?? '' ) )
        );
    }

    public function dispatch( $activity_id, $occurrence_context = [] ) {
        if (
            ! empty( $occurrence_context )
            && function_exists( 'iarf_activity_notification_occurrence_context_version' )
            && iarf_activity_notification_occurrence_context_version() >= 3
            && function_exists( 'iarf_schedule_activity_notification_action' )
        ) {
            $scheduled = iarf_schedule_activity_notification_action(
                'iarf_async_group_notification',
                (int) $activity_id,
                0,
                0,
                $occurrence_context
            );
            if ( ! $scheduled ) {
                return new WP_Error( 'notification_enqueue_failed', __( 'The meeting notification could not be queued.', 'iarf-network' ), [ 'status' => 500, 'retryable' => true ] );
            }
            return true;
        }

        if ( ! empty( $occurrence_context ) ) {
            return new WP_Error( 'notification_unavailable', __( 'The meeting notification worker is unavailable.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false ] );
        }

        do_action( 'iarf_new_activity', (int) $activity_id );
        return true;
    }

    public function update( $meeting ) {
        if ( empty( $meeting->activity_id ) ) return true;
        $activity = new BP_Activity_Activity( (int) $meeting->activity_id );
        if (
            (int) $activity->id !== (int) $meeting->activity_id
            || 'groups' !== $activity->component
            || 'new_group_meeting' !== $activity->type
            || (int) $activity->item_id !== (int) $meeting->group_id
            || (int) $activity->secondary_item_id !== (int) $meeting->id
        ) {
            return new WP_Error( 'meeting_activity_missing', __( 'The linked meeting activity is missing.', 'iarf-network' ), [ 'status' => 500, 'retryable' => true ] );
        }

        $group = groups_get_group( [ 'group_id' => (int) $meeting->group_id ] );
        $activity->content = $meeting->announcement ?? '';
        if ( ! empty( $group->id ) ) {
            $activity->action = sprintf(
                '%s created a meeting in the group <a href="%s">%s</a>: %s',
                bp_core_get_userlink( (int) $activity->user_id ),
                esc_url( bp_get_group_url( $group ) ),
                esc_html( $group->name ),
                esc_html( $meeting->title )
            );
        }
        $old_topic = IARF_Resource_Activity_Service::read_meta( (int) $activity->id, 'iarf_topic_title' );
        if ( is_wp_error( $old_topic ) ) return $old_topic;

        // Derived topic/theme state must not change if BuddyPress rejects the primary save.
        $saved = $activity->save();
        if ( true !== $saved ) {
            return new WP_Error( 'meeting_activity_save_failed', __( 'The meeting activity could not be updated.', 'iarf-network' ), [ 'status' => 500, 'retryable' => true ] );
        }

        if ( ! empty( $group->id ) ) {
            // Sync 'meetings' theme if it exists in the group
            $forum_themes = groups_get_groupmeta( (int) $group->id, 'iarf_forum_themes', true ) ?: [];
            $meetings_theme_slug = '';
            foreach ( $forum_themes as $theme ) {
                if ( isset( $theme['slug'] ) && ( $theme['slug'] === 'meetings' || $theme['slug'] === 'meeting' ) ) {
                    $meetings_theme_slug = $theme['slug'];
                    break;
                }
            }
            if ( $meetings_theme_slug ) {
                $saved = IARF_Resource_Activity_Service::write_meta( (int) $activity->id, 'iarf_theme_slug', $meetings_theme_slug );
            } else {
                $saved = IARF_Resource_Activity_Service::write_meta( (int) $activity->id, 'iarf_theme_slug', null );
            }

            if ( is_wp_error( $saved ) ) return $saved;

            // Sync topic title metadata and propagate to child comments if changed
            $new_topic = sanitize_text_field( $meeting->title );

            if ( $new_topic !== $old_topic ) {
                $saved = IARF_Resource_Activity_Service::write_meta( (int) $activity->id, 'iarf_topic_title', $new_topic );
                if ( is_wp_error( $saved ) ) return $saved;

                global $wpdb;
                $wpdb->last_error = '';
                $comments = bp_activity_get([
                    'display_comments' => 'stream',
                    'filter' => ['primary_id' => $activity->id, 'object' => 'activity', 'action' => 'activity_comment'],
                    'show_hidden' => true,
                    'per_page' => false
                ]);

                if ( ! is_array( $comments ) || ! empty( $wpdb->last_error ) ) return new WP_Error( 'meeting_activity_projection_failed', __( 'The meeting topic needs reconciliation.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false ] );
                if ( ! empty( $comments['activities'] ) ) {
                    foreach ( $comments['activities'] as $comment ) {
                        if ( 'activity_comment' !== ( $comment->type ?? '' ) || (int) ( $comment->item_id ?? 0 ) !== (int) $activity->id ) return new WP_Error( 'meeting_activity_projection_failed', __( 'The meeting topic needs reconciliation.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false ] );
                        $saved = IARF_Resource_Activity_Service::write_meta( (int) $comment->id, 'iarf_topic_title', $new_topic );
                        if ( is_wp_error( $saved ) ) return $saved;
                    }
                }

                if ( ! empty( $old_topic ) ) {
                    if ( function_exists( 'iarf_topic_access_rename_topic' ) ) {
                        $wpdb->last_error = '';
                        $saved = iarf_topic_access_rename_topic( (int) $group->id, $old_topic, $new_topic, (int) $activity->id );
                        if ( false === $saved || is_wp_error( $saved ) || ! empty( $wpdb->last_error ) ) return new WP_Error( 'meeting_activity_projection_failed', __( 'The meeting topic needs reconciliation.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false ] );
                    }
                    if ( function_exists( 'iarf_recalculate_topic_index' ) ) {
                        $saved = iarf_recalculate_topic_index( $old_topic, (int) $group->id );
                        if ( is_wp_error( $saved ) ) return $saved;
                    }
                }
            }
        }

        if ( function_exists( 'iarf_trigger_index_sync_for_activity' ) ) {
            $saved = iarf_trigger_index_sync_for_activity( $activity->id );
            if ( is_wp_error( $saved ) ) return $saved;
        }

        if ( ! empty( $meeting->notify_all ) ) {
            $saved = IARF_Resource_Activity_Service::write_meta( (int) $activity->id, '_iarf_notify_all', 1 );
        } else {
            $saved = IARF_Resource_Activity_Service::write_meta( (int) $activity->id, '_iarf_notify_all', null );
        }
        return is_wp_error( $saved ) ? $saved : true;
    }
}
