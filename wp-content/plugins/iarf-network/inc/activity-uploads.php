<?php
if ( ! defined( 'ABSPATH' ) ) exit;

const IARF_ACTIVITY_ATTACHMENT_META = 'iarf_activity_attachments';
const IARF_ACTIVITY_ATTACHMENT_NAMES_META = 'iarf_activity_attachment_names';
const IARF_ACTIVITY_ATTACHMENT_REFS_META = '_iarf_activity_refs';
const IARF_ACTIVITY_ATTACHMENT_REFS_CHECKED_META = '_iarf_activity_refs_checked';
const IARF_ACTIVITY_INLINE_ATTACHMENT_META = 'iarf_activity_inline_attachments';
const IARF_ACTIVITY_UPLOAD_PENDING_META = '_iarf_activity_upload_pending';
const IARF_NETWORK_MEDIA_OWNER_META = '_iarf_network_media_owner_user_id';
const IARF_NETWORK_MEDIA_USAGE_META = '_iarf_network_media_usage';
const IARF_NETWORK_MEDIA_VISIBILITY_META = '_iarf_network_media_visibility';
const IARF_NETWORK_MEDIA_GROUP_META = '_iarf_network_media_group_id';
const IARF_NETWORK_MEDIA_OBJECT_META = '_iarf_network_media_object_id';
const IARF_NETWORK_MEDIA_CLASSIFIED_META = '_iarf_network_media_classified_at';

/**
 * File types that may be attached to activity posts.
 */
function iarf_activity_allowed_mimes() {
    return [
        'jpg|jpeg|jpe' => 'image/jpeg',
        'png'          => 'image/png',
        'gif'          => 'image/gif',
        'webp'         => 'image/webp',
        'svg'          => 'image/svg+xml',
        'pdf'          => 'application/pdf',
        'doc'          => 'application/msword',
        'docx'         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls'          => 'application/vnd.ms-excel',
        'xlsx'         => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt'          => 'application/vnd.ms-powerpoint',
        'pptx'         => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'txt'          => 'text/plain',
        'csv'          => 'text/csv',
        'zip'          => 'application/zip',
        'mp4'          => 'video/mp4',
        'mov'          => 'video/quicktime',
        'webm'         => 'video/webm',
    ];
}

function iarf_activity_upload_max_bytes() {
    return min( 100 * MB_IN_BYTES, (int) wp_max_upload_size() );
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command( 'iarf-network-media audit-app-media', function( $args, $assoc_args ) {
        unset( $args );
        $limit = isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : 50;
        $cursor = isset( $assoc_args['cursor'] ) ? (int) $assoc_args['cursor'] : 0;
        $write = ! empty( $assoc_args['write'] );
        $force = ! empty( $assoc_args['force'] );
        $stats = iarf_network_audit_app_media( [
            'limit'             => $limit,
            'cursor'            => $cursor,
            'write'             => $write,
            'force'             => $force,
            'attachment_id'     => isset( $assoc_args['attachment-id'] ) ? (int) $assoc_args['attachment-id'] : 0,
            'status_filter'     => $assoc_args['status'] ?? '',
            'derivative_filter' => $assoc_args['derivative-status'] ?? '',
            'visibility_filter' => $assoc_args['visibility'] ?? '',
            'usage_filter'      => $assoc_args['usage'] ?? '',
        ] );
        WP_CLI::line( wp_json_encode( $stats, JSON_PRETTY_PRINT ) );
    } );
}

function iarf_network_update_attachment_media_metadata( $attachment_id, $metadata ) {
    $attachment_id = (int) $attachment_id;
    if ( $attachment_id <= 0 || get_post_type( $attachment_id ) !== 'attachment' ) {
        return false;
    }

    $defaults = [
        'owner_user_id' => 0,
        'usage'         => 'media_library',
        'visibility'    => 'user_private',
        'group_id'      => 0,
        'object_id'     => 0,
    ];
    $metadata = array_merge( $defaults, is_array( $metadata ) ? $metadata : [] );

    update_post_meta( $attachment_id, '_iarf_app_media', '1' );
    update_post_meta( $attachment_id, IARF_NETWORK_MEDIA_OWNER_META, (string) max( 0, (int) $metadata['owner_user_id'] ) );
    update_post_meta( $attachment_id, IARF_NETWORK_MEDIA_USAGE_META, sanitize_key( (string) $metadata['usage'] ) );
    update_post_meta( $attachment_id, IARF_NETWORK_MEDIA_VISIBILITY_META, sanitize_key( (string) $metadata['visibility'] ) );
    update_post_meta( $attachment_id, IARF_NETWORK_MEDIA_GROUP_META, (string) max( 0, (int) $metadata['group_id'] ) );
    update_post_meta( $attachment_id, IARF_NETWORK_MEDIA_OBJECT_META, (string) max( 0, (int) $metadata['object_id'] ) );
    update_post_meta( $attachment_id, IARF_NETWORK_MEDIA_CLASSIFIED_META, (string) time() );

    $is_visual_media = wp_attachment_is_image( $attachment_id ) || get_post_mime_type( $attachment_id ) === 'image/svg+xml';
    if ( $is_visual_media && class_exists( 'IARF_Media_Derivative_Service' ) ) {
        IARF_Media_Derivative_Service::queue_attachment( $attachment_id, 'network_media_classified' );
    }
    if ( class_exists( 'IARF_Media_Attachment_Bridge' ) ) {
        IARF_Media_Attachment_Bridge::sync_attachment_references( $attachment_id );
    }

    return true;
}

function iarf_network_activity_media_context( $activity_id ) {
    $activity_id = (int) $activity_id;
    $context = [
        'owner_user_id' => 0,
        'usage'         => 'activity_attachment',
        'visibility'    => 'user_private',
        'group_id'      => 0,
        'object_id'     => $activity_id,
        'root_activity_id' => 0,
    ];

    if ( $activity_id <= 0 || ! class_exists( 'BP_Activity_Activity' ) ) {
        return $context;
    }

    $activity = new BP_Activity_Activity( $activity_id );
    if ( (int) $activity->id !== $activity_id || ! empty( $activity->is_spam ) ) {
        return $context;
    }

    $context['owner_user_id'] = (int) $activity->user_id;
    $root_activity = $activity;

    if ( (string) $activity->type === 'activity_comment' ) {
        $root_activity_id = (int) $activity->item_id;
        if ( $root_activity_id <= 0 || $root_activity_id === $activity_id ) {
            return $context;
        }

        $root_activity = new BP_Activity_Activity( $root_activity_id );
        if ( (int) $root_activity->id !== $root_activity_id
            || ! empty( $root_activity->is_spam )
            || (string) $root_activity->type === 'activity_comment'
        ) {
            return $context;
        }
    }

    $context['root_activity_id'] = (int) $root_activity->id;
    if ( (string) $root_activity->component !== 'groups' ) {
        $context['visibility'] = 'members';
        return $context;
    }

    $group_id = (int) $root_activity->item_id;
    if ( $group_id <= 0 || ! function_exists( 'groups_get_group' ) ) {
        return $context;
    }

    $group = groups_get_group( [ 'group_id' => $group_id ] );
    if ( empty( $group->id ) || (int) $group->id !== $group_id ) {
        return $context;
    }
    $group_status = (string) ( $group->status ?? '' );
    if ( ! in_array( $group_status, [ 'public', 'private', 'hidden' ], true ) ) {
        return $context;
    }

    $context['group_id'] = $group_id;
    $context['visibility'] = 'public' === $group_status ? 'group_public' : 'group_private';

    return $context;
}

function iarf_network_set_activity_attachment_media_metadata( $attachment_id, $activity_id ) {
    $context = iarf_network_activity_media_context( $activity_id );
    $attachment = get_post( (int) $attachment_id );
    if ( $attachment && empty( $context['owner_user_id'] ) ) {
        $context['owner_user_id'] = (int) $attachment->post_author;
    }

    return iarf_network_update_attachment_media_metadata( $attachment_id, $context );
}

function iarf_network_refresh_attachment_media_metadata( $attachment_id ) {
    $attachment_id = (int) $attachment_id;
    $attachment = get_post( $attachment_id );
    if ( ! $attachment || $attachment->post_type !== 'attachment' ) {
        return false;
    }

    $refs = iarf_get_attachment_activity_refs( $attachment_id );
    if ( $refs ) {
        return iarf_network_set_activity_attachment_media_metadata( $attachment_id, (int) $refs[0] );
    }

    $usage = get_post_meta( $attachment_id, IARF_ACTIVITY_UPLOAD_PENDING_META, true )
        ? 'activity_pending'
        : 'media_library';

    return iarf_network_update_attachment_media_metadata( $attachment_id, [
        'owner_user_id' => (int) $attachment->post_author,
        'usage'         => $usage,
        'visibility'    => 'user_private',
        'group_id'      => 0,
        'object_id'     => 0,
    ] );
}

function iarf_network_get_attachment_media_metadata( $attachment_id ) {
    $attachment_id = (int) $attachment_id;
    $classified = (string) get_post_meta( $attachment_id, '_iarf_app_media', true ) === '1';

    return [
        'classified'    => $classified,
        'owner_user_id' => (int) get_post_meta( $attachment_id, IARF_NETWORK_MEDIA_OWNER_META, true ),
        'usage'         => sanitize_key( (string) get_post_meta( $attachment_id, IARF_NETWORK_MEDIA_USAGE_META, true ) ),
        'visibility'    => sanitize_key( (string) get_post_meta( $attachment_id, IARF_NETWORK_MEDIA_VISIBILITY_META, true ) ),
        'group_id'      => (int) get_post_meta( $attachment_id, IARF_NETWORK_MEDIA_GROUP_META, true ),
        'object_id'     => (int) get_post_meta( $attachment_id, IARF_NETWORK_MEDIA_OBJECT_META, true ),
        'classified_at' => (string) get_post_meta( $attachment_id, IARF_NETWORK_MEDIA_CLASSIFIED_META, true ),
    ];
}

function iarf_network_normalize_attachment_media_context( $context ) {
    $defaults = [
        'owner_user_id' => 0,
        'usage'         => 'media_library',
        'visibility'    => 'user_private',
        'group_id'      => 0,
        'object_id'     => 0,
    ];
    $context = array_merge( $defaults, is_array( $context ) ? $context : [] );

    return [
        'owner_user_id' => max( 0, (int) $context['owner_user_id'] ),
        'usage'         => sanitize_key( (string) $context['usage'] ),
        'visibility'    => sanitize_key( (string) $context['visibility'] ),
        'group_id'      => max( 0, (int) $context['group_id'] ),
        'object_id'     => max( 0, (int) $context['object_id'] ),
    ];
}

function iarf_network_attachment_media_diff( $attachment_id, $context ) {
    $attachment_id = (int) $attachment_id;
    $current = iarf_network_get_attachment_media_metadata( $attachment_id );
    $expected = iarf_network_normalize_attachment_media_context( $context );
    $diff = [];

    if ( ! $current['classified'] ) {
        $diff[] = 'classified';
    }
    if ( $current['classified_at'] === '' ) {
        $diff[] = 'classified_at';
    }

    foreach ( [ 'owner_user_id', 'usage', 'visibility', 'group_id', 'object_id' ] as $field ) {
        if ( $current[ $field ] !== $expected[ $field ] ) {
            $diff[] = $field;
        }
    }

    return [
        'current'  => $current,
        'expected' => $expected,
        'diff'     => array_values( array_unique( $diff ) ),
    ];
}

function iarf_network_attachment_derivative_status( $attachment_id ) {
    $attachment_id = (int) $attachment_id;
    if ( $attachment_id <= 0 || ! class_exists( 'IARF_Media_Derivative_Service' ) ) {
        return '';
    }

    $audit = IARF_Media_Derivative_Service::get_audit_payload( $attachment_id );
    return sanitize_key( (string) ( $audit['status'] ?? '' ) );
}

function iarf_network_parse_audit_filter_values( $values ) {
    if ( is_array( $values ) ) {
        $raw_values = $values;
    } else {
        $raw_values = preg_split( '/[\s,]+/', (string) $values );
    }

    return array_values( array_unique( array_filter( array_map(
        static function( $value ) {
            return sanitize_key( (string) $value );
        },
        (array) $raw_values
    ) ) ) );
}

function iarf_network_audit_filter_matches( $value, $allowed ) {
    $allowed = is_array( $allowed ) ? $allowed : [];
    if ( empty( $allowed ) ) {
        return true;
    }

    return in_array( sanitize_key( (string) $value ), $allowed, true );
}

function iarf_network_attachment_audit_status( $needs_metadata_write, $derivative_status ) {
    $derivative_status = sanitize_key( (string) $derivative_status );
    if ( $needs_metadata_write ) {
        return 'needs_write';
    }

    if ( $derivative_status === 'queued' ) {
        return 'queued';
    }

    if ( $derivative_status !== ''
        && ! in_array( $derivative_status, [ 'ready', 'not_applicable', 'unsupported' ], true ) ) {
        return 'needs_derivative_backfill';
    }

    return 'current';
}

function iarf_network_query_app_media_attachment_ids( $limit = 50, $cursor = 0 ) {
    global $wpdb;

    $limit = max( 1, min( 500, (int) $limit ) );
    $cursor = max( 0, (int) $cursor );

    return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
        "SELECT p.ID
         FROM {$wpdb->posts} p
         WHERE p.post_type = 'attachment'
           AND p.ID > %d
           AND (
                EXISTS (
                    SELECT 1 FROM {$wpdb->postmeta} app
                    WHERE app.post_id = p.ID AND app.meta_key = '_iarf_app_media'
                    LIMIT 1
                )
                OR EXISTS (
                    SELECT 1 FROM {$wpdb->postmeta} attached
                    WHERE attached.post_id = p.ID
                      AND attached.meta_key = '_wp_attached_file'
                      AND (
                            attached.meta_value LIKE %s
                         OR attached.meta_value LIKE %s
                      )
                    LIMIT 1
                )
           )
         ORDER BY p.ID ASC
         LIMIT %d",
        $cursor,
        $wpdb->esc_like( 'iarf-app-media/' ) . '%',
        $wpdb->esc_like( 'iarf-activity/' ) . '%',
        $limit
    ) ) );
}

function iarf_network_audit_app_media( $args = [] ) {
    $args = is_array( $args ) ? $args : [];
    $limit = isset( $args['limit'] ) ? (int) $args['limit'] : 50;
    $cursor = isset( $args['cursor'] ) ? (int) $args['cursor'] : 0;
    $write = ! empty( $args['write'] );
    $force = ! empty( $args['force'] );
    $attachment_id = isset( $args['attachment_id'] ) ? (int) $args['attachment_id'] : 0;
    $status_filter = iarf_network_parse_audit_filter_values( $args['status_filter'] ?? '' );
    $derivative_filter = iarf_network_parse_audit_filter_values( $args['derivative_filter'] ?? '' );
    $visibility_filter = iarf_network_parse_audit_filter_values( $args['visibility_filter'] ?? '' );
    $usage_filter = iarf_network_parse_audit_filter_values( $args['usage_filter'] ?? '' );

    if ( $attachment_id > 0 ) {
        $ids = get_post_type( $attachment_id ) === 'attachment' ? [ $attachment_id ] : [];
    } else {
        $ids = iarf_network_query_app_media_attachment_ids( $limit, $cursor );
    }
    $stats = [
        'success'               => true,
        'dry_run'               => ! $write,
        'force'                 => $force,
        'attachment_id'         => $attachment_id,
        'cursor'                => max( 0, $cursor ),
        'next_cursor'           => $attachment_id > 0 ? $attachment_id : ( $ids ? max( $ids ) : max( 0, $cursor ) ),
        'done'                  => $attachment_id > 0 ? true : count( $ids ) < max( 1, min( 500, $limit ) ),
        'attachments_scanned'   => count( $ids ),
        'attachments_classified'=> 0,
        'attachments_matched'   => 0,
        'attachments_current'   => 0,
        'attachments_needing_write' => 0,
        'attachments_needing_derivative_backfill' => 0,
        'attachments_written'   => 0,
        'attachments_queued_for_derivatives' => 0,
        'filters'               => [
            'status'            => $status_filter,
            'derivative_status' => $derivative_filter,
            'visibility'        => $visibility_filter,
            'usage'             => $usage_filter,
        ],
        'status'                => [],
        'visibility'            => [],
        'usage'                 => [],
        'derivative_status'     => [],
        'sample'                => [],
    ];

    foreach ( $ids as $attachment_id ) {
        $attachment = get_post( $attachment_id );
        if ( ! $attachment || $attachment->post_type !== 'attachment' ) {
            continue;
        }

        $refs = iarf_get_attachment_activity_refs( $attachment_id );
        if ( $refs ) {
            $context = iarf_network_activity_media_context( (int) $refs[0] );
            if ( empty( $context['owner_user_id'] ) ) {
                $context['owner_user_id'] = (int) $attachment->post_author;
            }
        } else {
            $context = [
                'owner_user_id' => (int) $attachment->post_author,
                'usage'         => get_post_meta( $attachment_id, IARF_ACTIVITY_UPLOAD_PENDING_META, true ) ? 'activity_pending' : 'media_library',
                'visibility'    => 'user_private',
                'group_id'      => 0,
                'object_id'     => 0,
            ];
        }

        $visibility = sanitize_key( (string) $context['visibility'] );
        $usage = sanitize_key( (string) $context['usage'] );
        $diff = iarf_network_attachment_media_diff( $attachment_id, $context );
        $needs_metadata_write = $force || ! empty( $diff['diff'] );
        $derivative_status = iarf_network_attachment_derivative_status( $attachment_id );
        $row_status = iarf_network_attachment_audit_status( $needs_metadata_write, $derivative_status );
        $needs_derivative_backfill = $row_status === 'needs_derivative_backfill';
        $matches_filter = iarf_network_audit_filter_matches( $row_status, $status_filter )
            && iarf_network_audit_filter_matches( $derivative_status, $derivative_filter )
            && iarf_network_audit_filter_matches( $visibility, $visibility_filter )
            && iarf_network_audit_filter_matches( $usage, $usage_filter );

        $stats['visibility'][ $visibility ] = ( $stats['visibility'][ $visibility ] ?? 0 ) + 1;
        $stats['usage'][ $usage ] = ( $stats['usage'][ $usage ] ?? 0 ) + 1;
        if ( $derivative_status !== '' ) {
            $stats['derivative_status'][ $derivative_status ] = ( $stats['derivative_status'][ $derivative_status ] ?? 0 ) + 1;
        }
        $stats['status'][ $row_status ] = ( $stats['status'][ $row_status ] ?? 0 ) + 1;
        $stats['attachments_classified']++;
        if ( $needs_metadata_write ) {
            $stats['attachments_needing_write']++;
        }
        if ( $needs_derivative_backfill ) {
            $stats['attachments_needing_derivative_backfill']++;
        }
        if ( $row_status === 'current' ) {
            $stats['attachments_current']++;
        }

        if ( $matches_filter ) {
            $stats['attachments_matched']++;
        }

        if ( $matches_filter && count( $stats['sample'] ) < 10 ) {
            $derivative_audit = class_exists( 'IARF_Media_Derivative_Service' )
                ? IARF_Media_Derivative_Service::get_audit_payload( $attachment_id )
                : [];
            $stats['sample'][] = [
                'attachment_id' => $attachment_id,
                'status'        => $row_status,
                'diff'          => $diff['diff'],
                'owner_user_id' => (int) $context['owner_user_id'],
                'usage'         => $usage,
                'visibility'    => $visibility,
                'group_id'      => (int) $context['group_id'],
                'object_id'     => (int) $context['object_id'],
                'derivative_status' => $derivative_status,
                // The status says that the picture waits; only the queue knows whether a job will still come for it.
                'queued'        => $derivative_audit && IARF_Media_Job_Dispatcher::has_media_derivative( $attachment_id ),
                'registry_ready'=> ! empty( $derivative_audit['registry_ready'] ),
                'fingerprint_matches' => ! empty( $derivative_audit['fingerprint_matches'] ),
                'derivative_error' => (string) ( $derivative_audit['error'] ?? '' ),
            ];
        }

        if ( $write && $matches_filter ) {
            if ( $needs_metadata_write ) {
                if ( iarf_network_update_attachment_media_metadata( $attachment_id, $context ) ) {
                    $stats['attachments_written']++;
                }
            }

            $is_visual_media = wp_attachment_is_image( $attachment_id ) || get_post_mime_type( $attachment_id ) === 'image/svg+xml';
            $should_queue_derivative = class_exists( 'IARF_Media_Derivative_Service' )
                && $is_visual_media
                && $derivative_status !== 'missing_source'
                && $derivative_status !== 'unsupported'
                && $derivative_status !== 'not_applicable';

            if ( $should_queue_derivative && ( $force || ( ! $needs_metadata_write && $needs_derivative_backfill ) ) ) {
                $queued = $force
                    ? IARF_Media_Derivative_Service::queue_attachment_for_refresh( $attachment_id, 'audit_backfill_force' )
                    : IARF_Media_Derivative_Service::queue_attachment( $attachment_id, 'audit_backfill', false );

                if ( $queued ) {
                    $stats['attachments_queued_for_derivatives']++;
                }
            }
        }
    }

    ksort( $stats['status'] );
    ksort( $stats['derivative_status'] );
    ksort( $stats['visibility'] );
    ksort( $stats['usage'] );

    return $stats;
}

function iarf_activity_upload_accept() {
    $extensions = [];
    foreach ( array_keys( iarf_activity_allowed_mimes() ) as $group ) {
        foreach ( explode( '|', $group ) as $extension ) {
            $extensions[] = '.' . $extension;
        }
    }
    return implode( ',', array_values( array_unique( $extensions ) ) );
}

function iarf_resolve_activity_attachment_id( $url ) {
    $url = html_entity_decode( (string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    if ( preg_match( '#/iarf/v1/assets/([a-f0-9-]{36})/[a-z0-9_-]+#i', $url, $matches )
        && class_exists( 'IARF_Media_Registry' )
    ) {
        $object = IARF_Media_Registry::get_object_by_uuid( strtolower( $matches[1] ) );
        if ( is_array( $object ) && ! empty( $object['legacy_attachment_id'] ) ) {
            return (int) $object['legacy_attachment_id'];
        }
    }

    if ( preg_match( '#/iarf/v1/media/(\d+)/(?:file|derivative(?:/[a-z0-9_-]+)?)#i', $url, $matches ) ) {
        return (int) $matches[1];
    }

    $clean = preg_replace( '/[#?].*$/', '', (string) $url );
    if ( ! $clean ) {
        return 0;
    }

    $attachment_id = (int) attachment_url_to_postid( $clean );
    if ( $attachment_id > 0 ) {
        return $attachment_id;
    }

    $normalized = preg_replace( '/-\d+x\d+(?=\.[A-Za-z0-9]+$)/', '', $clean );
    $normalized = preg_replace( '/-scaled(?=\.[A-Za-z0-9]+$)/', '', $normalized );
    return $normalized !== $clean ? (int) attachment_url_to_postid( $normalized ) : 0;
}

function iarf_is_network_app_media_attachment( $attachment_id ) {
    $attachment_id = (int) $attachment_id;
    if ( $attachment_id <= 0 || get_post_type( $attachment_id ) !== 'attachment' ) {
        return false;
    }

    if ( (string) get_post_meta( $attachment_id, '_iarf_app_media', true ) === '1' ) {
        return true;
    }

    $relative_path = ltrim( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ), '/' );
    return strpos( $relative_path, 'iarf-app-media/' ) === 0 || strpos( $relative_path, 'iarf-activity/' ) === 0;
}

function iarf_activity_inline_attachment_ids( $html ) {
    $html = (string) $html;
    if ( $html === '' || (
        strpos( $html, '/iarf-app-media/' ) === false
        && strpos( $html, '/iarf-activity/' ) === false
        && strpos( $html, '/iarf/v1/media/' ) === false
        && strpos( $html, '/iarf/v1/assets/' ) === false
        && strpos( $html, 'data-iarf-attachment-id' ) === false
    ) ) {
        return [];
    }

    $attachment_ids = [];
    preg_match_all( '#<img\b[^>]*\bdata-iarf-attachment-id\s*=\s*(["\'])(\d+)\1#is', $html, $id_matches );
    foreach ( $id_matches[2] ?? [] as $attachment_id ) {
        if ( iarf_is_network_app_media_attachment( (int) $attachment_id ) ) {
            $attachment_ids[] = (int) $attachment_id;
        }
    }

    preg_match_all( '#<img\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\1#is', $html, $matches );
    foreach ( $matches[2] ?? [] as $url ) {
        $attachment_id = iarf_resolve_activity_attachment_id( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        if ( iarf_is_network_app_media_attachment( $attachment_id ) ) {
            $attachment_ids[] = $attachment_id;
        }
    }

    return array_values( array_unique( array_map( 'intval', $attachment_ids ) ) );
}

function iarf_authorize_activity_inline_media_html( $html ) {
    $html = (string) $html;
    if ( $html === '' || (
        strpos( $html, '/iarf-app-media/' ) === false
        && strpos( $html, '/iarf-activity/' ) === false
        && strpos( $html, '/iarf/v1/media/' ) === false
        && strpos( $html, '/iarf/v1/assets/' ) === false
        && strpos( $html, 'data-iarf-attachment-id' ) === false
    ) ) {
        return $html;
    }

    if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
        $processor = new WP_HTML_Tag_Processor( $html );
        while ( $processor->next_tag( 'IMG' ) ) {
            $source_url = html_entity_decode( (string) $processor->get_attribute( 'src' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
            $attachment_id = (int) $processor->get_attribute( 'data-iarf-attachment-id' );
            if ( $attachment_id <= 0 ) {
                $attachment_id = iarf_resolve_activity_attachment_id( $source_url );
            }
            if ( ! iarf_is_network_app_media_attachment( $attachment_id ) ) {
                continue;
            }

            $attachment = iarf_prepare_activity_attachment( $attachment_id );
            if ( empty( $attachment['url'] ) ) {
                continue;
            }

            $processor->set_attribute( 'src', $attachment['url'] );
            $processor->set_attribute( 'data-iarf-attachment-id', (string) $attachment_id );
            $processor->set_attribute( 'data-iarf-media-kind', (string) ( $attachment['media_kind'] ?? 'photo' ) );
            $processor->set_attribute( 'data-iarf-viewer-url', (string) ( $attachment['viewer_url'] ?? $attachment['original_url'] ?? $attachment['url'] ) );
            $processor->set_attribute( 'data-iarf-download-url', (string) ( $attachment['download_url'] ?? $attachment['original_url'] ?? $attachment['url'] ) );
            if ( ( $attachment['media_kind'] ?? '' ) === 'diagram' ) {
                $processor->set_attribute( 'role', 'img' );
                if ( ! empty( $attachment['width'] ) && ! empty( $attachment['height'] ) ) {
                    $processor->set_attribute( 'width', (string) (int) $attachment['width'] );
                    $processor->set_attribute( 'height', (string) (int) $attachment['height'] );
                }
            }
            if ( ! $processor->get_attribute( 'alt' ) && ! empty( $attachment['alt_text'] ) ) {
                $processor->set_attribute( 'alt', (string) $attachment['alt_text'] );
            }
            if ( ! $processor->get_attribute( 'title' ) && ! empty( $attachment['caption'] ) ) {
                $processor->set_attribute( 'title', (string) $attachment['caption'] );
            }
            $processor->remove_attribute( 'srcset' );
            $processor->remove_attribute( 'sizes' );
        }

        return $processor->get_updated_html();
    }

    return preg_replace_callback( '#(<img\b[^>]*\bsrc\s*=\s*)(["\'])(.*?)\2#is', function( $match ) {
        $attachment_id = iarf_resolve_activity_attachment_id( html_entity_decode( $match[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        if ( ! iarf_is_network_app_media_attachment( $attachment_id ) ) {
            return $match[0];
        }

        $attachment = iarf_prepare_activity_attachment( $attachment_id );
        return empty( $attachment['url'] )
            ? $match[0]
            : $match[1] . $match[2] . esc_url( $attachment['url'] ) . $match[2];
    }, $html );
}

add_filter( 'bp_get_activity_content_body', function( $content ) {
    return iarf_authorize_activity_inline_media_html( $content );
}, 999 );

/**
 * Convert a WordPress attachment into the stable activity API shape.
 */
function iarf_prepare_activity_attachment( $attachment_id ) {
    $attachment_id = (int) $attachment_id;
    $attachment = get_post( $attachment_id );
    if ( ! $attachment || $attachment->post_type !== 'attachment' ) {
        return null;
    }

    $url = class_exists( 'IARF_Media_Derivative_Service' )
        ? IARF_Media_Derivative_Service::get_file_url( $attachment_id )
        : wp_get_attachment_url( $attachment_id );
    if ( ! $url ) return null;

    $attached_file = get_attached_file( $attachment_id );
    $name = '';
    if ( class_exists( 'IARF_Media_Registry' ) && method_exists( 'IARF_Media_Registry', 'get_object_by_attachment_id' ) ) {
        $registry_object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        if ( is_array( $registry_object ) ) {
            $name = (string) ( $registry_object['original_name'] ?? '' );
        } elseif ( is_object( $registry_object ) ) {
            $name = (string) ( $registry_object->original_name ?? '' );
        }
    }
    $name = trim( sanitize_text_field( $name ) );
    if ( '' === $name ) {
        $name = $attached_file ? wp_basename( $attached_file ) : $attachment->post_title;
    }
    $name = sanitize_text_field( $name );

    $thumbnail = null;
    if ( wp_attachment_is_image( $attachment_id ) ) {
        $thumb = wp_get_attachment_image_src( $attachment_id, 'medium' );
        if ( ! empty( $thumb[0] ) ) {
            $thumbnail = $thumb[0];
        }
    }

    $derivative_fields = [
        'url' => esc_url_raw( $url ),
        'original_url' => esc_url_raw( $url ),
        'card_url' => esc_url_raw( $url ),
        'thumbnail' => $thumbnail ? esc_url_raw( $thumbnail ) : null,
        'derivative_status' => '',
        'derivative_profiles' => [],
        'viewer_url' => esc_url_raw( $url ),
        'download_url' => esc_url_raw( $url ),
        'media_kind' => get_post_mime_type( $attachment_id ) === 'image/svg+xml' ? 'diagram' : 'photo',
        'width' => 0,
        'height' => 0,
        'aspect_ratio' => null,
    ];
    $is_visual_media = wp_attachment_is_image( $attachment_id ) || get_post_mime_type( $attachment_id ) === 'image/svg+xml';
    if ( $is_visual_media && class_exists( 'IARF_Media_Derivative_Service' ) ) {
        $derivative_fields = IARF_Media_Derivative_Service::get_activity_attachment_fields( $attachment_id, $url, $thumbnail );
    }

    return [
        'url'           => esc_url_raw( $derivative_fields['url'] ),
        'original_url'  => esc_url_raw( $derivative_fields['original_url'] ?? $derivative_fields['url'] ),
        'card_url'      => esc_url_raw( $derivative_fields['card_url'] ?? $derivative_fields['url'] ),
        'viewer_url'    => esc_url_raw( $derivative_fields['viewer_url'] ?? $derivative_fields['original_url'] ?? $derivative_fields['url'] ),
        'download_url'  => esc_url_raw( $derivative_fields['download_url'] ?? $derivative_fields['original_url'] ?? $derivative_fields['url'] ),
        'media_kind'    => sanitize_key( (string) ( $derivative_fields['media_kind'] ?? 'photo' ) ),
        'type'          => (string) get_post_mime_type( $attachment_id ),
        'name'          => $name,
        'filename'      => $name,
        'alt_text'      => sanitize_text_field( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) ),
        'caption'       => sanitize_text_field( (string) ( $attachment->post_excerpt ?? '' ) ),
        'thumbnail'     => ! empty( $derivative_fields['thumbnail'] ) ? esc_url_raw( $derivative_fields['thumbnail'] ) : null,
        'attachment_id' => $attachment_id,
        'width'         => max( 0, (int) ( $derivative_fields['width'] ?? 0 ) ),
        'height'        => max( 0, (int) ( $derivative_fields['height'] ?? 0 ) ),
        'aspect_ratio'  => ! empty( $derivative_fields['aspect_ratio'] ) ? (float) $derivative_fields['aspect_ratio'] : null,
        'derivative_status' => sanitize_key( (string) ( $derivative_fields['derivative_status'] ?? '' ) ),
        'derivative_profiles' => isset( $derivative_fields['derivative_profiles'] ) && is_array( $derivative_fields['derivative_profiles'] )
            ? array_values( array_map( 'sanitize_key', $derivative_fields['derivative_profiles'] ) )
            : [],
    ];
}

/**
 * Read attachment IDs from both the new ID-only format and legacy rich payloads.
 */
function iarf_get_activity_attachment_ids( $activity_id ) {
    $raw = bp_activity_get_meta( (int) $activity_id, IARF_ACTIVITY_ATTACHMENT_META, true );
    if ( ! is_array( $raw ) ) {
        return [];
    }

    $ids = [];
    foreach ( $raw as $item ) {
        $attachment_id = 0;
        if ( is_numeric( $item ) ) {
            $attachment_id = (int) $item;
        } elseif ( is_array( $item ) ) {
            $attachment_id = ! empty( $item['attachment_id'] ) ? (int) $item['attachment_id'] : 0;
            if ( $attachment_id <= 0 && ! empty( $item['url'] ) ) {
                $attachment_id = iarf_resolve_activity_attachment_id( $item['url'] );
            }
        }

        if ( $attachment_id > 0 && get_post_type( $attachment_id ) === 'attachment' ) {
            $ids[] = $attachment_id;
        }
    }

    $ids = array_values( array_unique( $ids ) );
    foreach ( $ids as $attachment_id ) {
        $refs = iarf_get_attachment_activity_refs( $attachment_id );
        if ( (int) $activity_id > 0 && ! in_array( (int) $activity_id, $refs, true ) ) {
            $refs[] = (int) $activity_id;
            update_post_meta( $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_META, array_values( array_unique( $refs ) ) );
        }
    }

    return $ids;
}

/**
 * Return rich attachment objects for API, email, and display consumers.
 */
function iarf_get_activity_attachments( $activity_id ) {
    $attachments = [];
    $labels = bp_activity_get_meta( (int) $activity_id, IARF_ACTIVITY_ATTACHMENT_NAMES_META, true );
    $labels = is_array( $labels ) ? $labels : [];
    foreach ( iarf_get_activity_attachment_ids( $activity_id ) as $attachment_id ) {
        $prepared = iarf_prepare_activity_attachment( $attachment_id );
        if ( $prepared ) {
            $label = $labels[ $attachment_id ] ?? '';
            if ( is_string( $label ) ) {
                $label = trim( sanitize_text_field( $label ) );
            }
            if ( is_string( $label ) && '' !== $label ) {
                $prepared['name'] = $label;
            }
            $attachments[] = $prepared;
        }
    }

    return $attachments;
}

/**
 * Inline image metadata is client-controlled. Only let an activity claim an
 * attachment owned by its author (or one already linked to that activity).
 */
function iarf_activity_can_reference_inline_attachment( $attachment_id, $activity_id, $activity_user_id ) {
    $attachment_id = (int) $attachment_id;
    $activity_id = (int) $activity_id;
    $activity_user_id = (int) $activity_user_id;
    if ( ! iarf_is_network_app_media_attachment( $attachment_id ) ) return false;

    if ( $activity_user_id > 0 && (int) get_post_field( 'post_author', $attachment_id ) === $activity_user_id ) {
        return true;
    }
    if ( $activity_id > 0 && in_array( $activity_id, iarf_get_attachment_activity_refs( $attachment_id ), true ) ) {
        return true;
    }

    return current_user_can( 'manage_options' ) || ( function_exists( 'is_super_admin' ) && is_super_admin() );
}

function iarf_sync_activity_inline_media( $activity_id, $content = null ) {
    $activity_id = (int) $activity_id;
    if ( $activity_id <= 0 ) {
        return [];
    }

    $activity = class_exists( 'BP_Activity_Activity' ) ? new BP_Activity_Activity( $activity_id ) : null;
    if ( null === $content ) {
        $content = $activity && ! empty( $activity->id ) ? $activity->content : '';
    }

    $old_ids = bp_activity_get_meta( $activity_id, IARF_ACTIVITY_INLINE_ATTACHMENT_META, true );
    $old_ids = is_array( $old_ids ) ? array_values( array_unique( array_map( 'intval', $old_ids ) ) ) : [];
    $new_ids = iarf_activity_inline_attachment_ids( $content );
    $activity_user_id = $activity && ! empty( $activity->id ) ? (int) $activity->user_id : 0;
    $new_ids = array_values( array_filter( $new_ids, function( $attachment_id ) use ( $activity_id, $activity_user_id ) {
        return iarf_activity_can_reference_inline_attachment( $attachment_id, $activity_id, $activity_user_id );
    } ) );
    $structured_ids = iarf_get_activity_attachment_ids( $activity_id );

    foreach ( array_diff( $old_ids, $new_ids ) as $attachment_id ) {
        if ( in_array( $attachment_id, $structured_ids, true ) ) {
            continue;
        }

        $refs = array_values( array_diff( iarf_get_attachment_activity_refs( $attachment_id ), [ $activity_id ] ) );
        if ( $refs ) {
            update_post_meta( $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_META, $refs );
        } else {
            delete_post_meta( $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_META );
        }
        update_post_meta( $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_CHECKED_META, '1' );
        iarf_network_refresh_attachment_media_metadata( $attachment_id );
    }

    foreach ( $new_ids as $attachment_id ) {
        $refs = iarf_get_attachment_activity_refs( $attachment_id );
        if ( ! in_array( $activity_id, $refs, true ) ) {
            $refs[] = $activity_id;
            update_post_meta( $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_META, array_values( array_unique( $refs ) ) );
        }
        update_post_meta( $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_CHECKED_META, '1' );
        // A picture in the text belongs to the post, so it is no longer a pending upload.
        delete_post_meta( $attachment_id, IARF_ACTIVITY_UPLOAD_PENDING_META );
        iarf_network_set_activity_attachment_media_metadata( $attachment_id, $activity_id );
    }

    if ( $new_ids ) {
        bp_activity_update_meta( $activity_id, IARF_ACTIVITY_INLINE_ATTACHMENT_META, $new_ids );
    } else {
        bp_activity_delete_meta( $activity_id, IARF_ACTIVITY_INLINE_ATTACHMENT_META );
    }

    return $new_ids;
}

add_action( 'bp_activity_after_save', function( $activity ) {
    if ( is_object( $activity ) && ! empty( $activity->id ) ) {
        iarf_sync_activity_inline_media( (int) $activity->id, (string) $activity->content );
    }
}, 20 );

/**
 * Deleting a post releases the pictures it tied. BuddyPress runs this hook after it removes the post's row and before
 * it removes the post's meta, so the pictures are still listed here. Refreshing them drops the deleted post from their
 * references, and the registry forgets the reference, so a picture that no other post uses can be swept.
 */
function iarf_release_deleted_activity_attachments( $activities ) {
    foreach ( (array) $activities as $activity ) {
        $activity_id = (int) ( is_object( $activity ) ? ( $activity->id ?? 0 ) : $activity );
        if ( $activity_id <= 0 ) {
            continue;
        }
        $attachment_ids = array_merge(
            (array) bp_activity_get_meta( $activity_id, IARF_ACTIVITY_INLINE_ATTACHMENT_META, true ),
            iarf_get_activity_attachment_ids( $activity_id )
        );
        foreach ( array_unique( array_map( 'intval', $attachment_ids ) ) as $attachment_id ) {
            if ( $attachment_id > 0 ) {
                iarf_network_refresh_attachment_media_metadata( $attachment_id );
            }
        }
    }
}
add_action( 'bp_activity_after_delete', 'iarf_release_deleted_activity_attachments', 10, 1 );

function iarf_get_attachment_activity_refs( $attachment_id ) {
    $refs = get_post_meta( (int) $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_META, true );
    $refs_checked = (bool) get_post_meta( (int) $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_CHECKED_META, true );
    if ( ! is_array( $refs ) ) {
        $refs = [];
    }

    if ( empty( $refs ) && ! $refs_checked && function_exists( 'buddypress' ) ) {
        global $wpdb;
        $bp = buddypress();
        if ( ! empty( $bp->activity->table_name_meta ) ) {
            $needle = '%i:' . (int) $attachment_id . ';%';
            $refs = $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT activity_id
                 FROM {$bp->activity->table_name_meta}
                 WHERE meta_key = %s AND meta_value LIKE %s",
                IARF_ACTIVITY_ATTACHMENT_META,
                $needle
            ) );
        }
    }

    $refs = array_values( array_unique( array_filter( array_map( 'intval', $refs ) ) ) );
    if ( class_exists( 'BP_Activity_Activity' ) ) {
        $refs = array_values( array_filter( $refs, function( $activity_id ) {
            $activity = new BP_Activity_Activity( $activity_id );
            return ! empty( $activity->id );
        } ) );
    }

    if ( $refs ) {
        update_post_meta( (int) $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_META, $refs );
    } else {
        delete_post_meta( (int) $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_META );
    }
    update_post_meta( (int) $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_CHECKED_META, '1' );

    return $refs;
}

function iarf_attachment_has_embedded_usage( $attachment_id ) {
    global $wpdb;

    $attachment_id = (int) $attachment_id;
    $url = wp_get_attachment_url( $attachment_id );
    if ( ! $url ) {
        return false;
    }

    $like_url = '%' . $wpdb->esc_like( $url ) . '%';
    $used_in_post = (bool) $wpdb->get_var( $wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts}
         WHERE ID != %d AND post_content LIKE %s
         LIMIT 1",
        $attachment_id,
        $like_url
    ) );
    if ( $used_in_post ) {
        return true;
    }

    $used_as_thumbnail = (bool) $wpdb->get_var( $wpdb->prepare(
        "SELECT meta_id FROM {$wpdb->postmeta}
         WHERE meta_key = '_thumbnail_id' AND meta_value = %d
         LIMIT 1",
        $attachment_id
    ) );
    if ( $used_as_thumbnail ) {
        return true;
    }

    // Certificate templates and issued-award evidence freeze their artwork in
    // JSON snapshots rather than post content. Keep referenced logos and
    // signatures protected from media-library deletion as well.
    foreach ( [
        [ $wpdb->prefix . 'iarf_lms_certificate_templates', 'issuer_snapshot' ],
        [ $wpdb->prefix . 'iarf_lms_certificate_awards', 'evidence_snapshot' ],
    ] as $certificate_reference ) {
        [ $table, $column ] = $certificate_reference;
        $table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        if ( $table_exists === $table ) {
            $used_in_certificate = (bool) $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$table} WHERE {$column} LIKE %s LIMIT 1",
                $like_url
            ) );
            if ( $used_in_certificate ) return true;
        }
    }

    if ( function_exists( 'buddypress' ) ) {
        $bp = buddypress();
        if ( ! empty( $bp->activity->table_name ) ) {
            return (bool) $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$bp->activity->table_name}
                 WHERE content LIKE %s
                 LIMIT 1",
                $like_url
            ) );
        }
    }

    return false;
}

/**
 * Save ID-only activity metadata and keep reverse references synchronized.
 */
function iarf_set_activity_attachments( $activity_id, $attachment_ids, $raw_attachments = null ) {
    $activity_id = (int) $activity_id;
    $old_ids = iarf_get_activity_attachment_ids( $activity_id );
    $new_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $attachment_ids ) ) ) );
    $labels = bp_activity_get_meta( $activity_id, IARF_ACTIVITY_ATTACHMENT_NAMES_META, true );
    $labels = is_array( $labels ) ? $labels : [];

    // Labels belong to this activity and follow the validated attachment set.
    // Omitted names preserve existing labels; an explicit blank removes one.
    $labels = array_intersect_key( $labels, array_fill_keys( $new_ids, true ) );
    if ( null !== $raw_attachments && is_array( $raw_attachments ) ) {
        foreach ( $raw_attachments as $raw_attachment ) {
            if ( ! is_array( $raw_attachment ) || ! array_key_exists( 'name', $raw_attachment ) || ! is_string( $raw_attachment['name'] ) ) {
                continue;
            }

            $raw_attachment_id = 0;
            if ( array_key_exists( 'attachment_id', $raw_attachment ) ) {
                $raw_attachment_id = (int) $raw_attachment['attachment_id'];
            }
            if ( $raw_attachment_id <= 0 && array_key_exists( 'id', $raw_attachment ) ) {
                $raw_attachment_id = (int) $raw_attachment['id'];
            }
            if ( $raw_attachment_id <= 0 && ! empty( $raw_attachment['url'] ) ) {
                $raw_attachment_id = iarf_resolve_activity_attachment_id( $raw_attachment['url'] );
            }
            if ( ! in_array( $raw_attachment_id, $new_ids, true ) ) {
                continue;
            }

            $label = trim( sanitize_text_field( $raw_attachment['name'] ) );
            if ( '' === $label ) {
                unset( $labels[ $raw_attachment_id ] );
            } else {
                $labels[ $raw_attachment_id ] = $label;
            }
        }
    }

    foreach ( array_diff( $old_ids, $new_ids ) as $attachment_id ) {
        $refs = array_values( array_diff( iarf_get_attachment_activity_refs( $attachment_id ), [ $activity_id ] ) );
        if ( $refs ) {
            update_post_meta( $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_META, $refs );
        } else {
            delete_post_meta( $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_META );
        }
        update_post_meta( $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_CHECKED_META, '1' );
        iarf_network_refresh_attachment_media_metadata( $attachment_id );
    }

    foreach ( $new_ids as $attachment_id ) {
        $refs = iarf_get_attachment_activity_refs( $attachment_id );
        if ( ! in_array( $activity_id, $refs, true ) ) {
            $refs[] = $activity_id;
            update_post_meta( $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_META, $refs );
        }
        update_post_meta( $attachment_id, IARF_ACTIVITY_ATTACHMENT_REFS_CHECKED_META, '1' );
        delete_post_meta( $attachment_id, IARF_ACTIVITY_UPLOAD_PENDING_META );
        iarf_network_set_activity_attachment_media_metadata( $attachment_id, $activity_id );
    }

    if ( $new_ids ) {
        bp_activity_update_meta( $activity_id, IARF_ACTIVITY_ATTACHMENT_META, $new_ids );
    } else {
        bp_activity_delete_meta( $activity_id, IARF_ACTIVITY_ATTACHMENT_META );
    }

    if ( $labels ) {
        bp_activity_update_meta( $activity_id, IARF_ACTIVITY_ATTACHMENT_NAMES_META, $labels );
    } else {
        bp_activity_delete_meta( $activity_id, IARF_ACTIVITY_ATTACHMENT_NAMES_META );
    }
}

function iarf_detach_activity_attachments( $activity_id ) {
    iarf_set_activity_attachments( (int) $activity_id, [] );
}

add_action( 'rest_api_init', function() {
    register_rest_route( 'iarf/v1', '/link-preview/image', [
        'methods'             => 'POST',
        'callback'            => 'iarf_handle_link_preview_image',
        'permission_callback' => function() { return is_user_logged_in(); },
    ] );

    register_rest_route( 'iarf/v1', '/media/upload', [
        'methods'             => 'POST',
        'callback'            => 'iarf_handle_app_media_upload',
        'permission_callback' => function() {
            return is_user_logged_in()
                && ( ! function_exists( 'iarf_user_can_manage_own_app_media' ) || iarf_user_can_manage_own_app_media() );
        },
    ] );

    register_rest_field( 'attachment', 'iarf_activity_ref_count', [
        'get_callback' => function( $object ) {
            return count( iarf_get_attachment_activity_refs( (int) $object['id'] ) );
        },
        'schema' => [
            'type'    => 'integer',
            'context' => [ 'view', 'edit' ],
        ],
    ] );
} );

/**
 * Whether WordPress is building MIME groups for a read-only app media query.
 *
 * The WordPress REST attachments controller derives its `media_type=image`
 * query from get_allowed_mime_types(). SVG stays disabled for generic uploads,
 * but sanitized SVG attachments must remain discoverable in the app picker.
 */
function iarf_is_svg_media_library_read_request() {
    if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) return false;
    if ( strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) !== 'GET' ) return false;

    $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
    return '' !== $request_uri && false !== strpos( $request_uri, '/wp/v2/media' );
}

add_filter( 'upload_mimes', function( $mimes ) {
    // SVG is intentionally available only through the Network-owned upload
    // endpoints, where it is sanitized before being stored. Remove it for
    // every caller so another plugin or unauthenticated path cannot re-enable
    // the generic WordPress upload route.
    foreach ( array_keys( $mimes ) as $extension_pattern ) {
        if ( in_array( 'svg', explode( '|', strtolower( (string) $extension_pattern ) ), true ) ) {
            unset( $mimes[ $extension_pattern ] );
        }
    }

    if ( is_user_logged_in() ) {
        $network_mimes = iarf_activity_allowed_mimes();
        if ( ! iarf_is_svg_media_library_read_request() ) {
            unset( $network_mimes['svg'] );
        }
        $mimes = array_merge( $mimes, $network_mimes );
    }
    return $mimes;
} );

/**
 * Re-enable SVG only while the Network's sanitized upload is passing through
 * WordPress's final allowed-MIME check.
 *
 * WordPress 7.0 verifies a detected MIME against get_allowed_mime_types(), even
 * when wp_handle_upload() receives a private MIME allow-list. The global filter
 * above deliberately removes SVG from that list for every generic upload path,
 * so this callback must only be attached around the already-sanitized upload.
 */
function iarf_allow_scoped_svg_upload_mime( $mimes ) {
    $mimes['svg'] = IARF_Network_Media_SVG_Helper::MIME_TYPE;
    return $mimes;
}

/**
 * Upload an app file and register it in the user's WordPress media library.
 */
/**
 * The 429 refusal once the author has 50 pending uploads, or null while there is room for another.
 */
function iarf_activity_upload_pending_limit_error( $mark_activity_pending ) {
    if ( ! $mark_activity_pending ) {
        return null;
    }

    $pending_uploads = get_posts( [
        'post_type'      => 'attachment',
        'post_status'    => 'inherit',
        'author'         => get_current_user_id(),
        'posts_per_page' => 51,
        'fields'         => 'ids',
        'meta_key'       => IARF_ACTIVITY_UPLOAD_PENDING_META,
    ] );
    if ( count( $pending_uploads ) >= 50 ) {
        return new WP_Error(
            'too_many_pending_uploads',
            'Please finish or wait for cleanup of existing uploads before adding more files.',
            [ 'status' => 429 ]
        );
    }

    return null;
}

function iarf_create_app_media_attachment( $request ) {
    $files = $request->get_file_params();
    if ( empty( $files['file'] ) || ! is_array( $files['file'] ) ) {
        return new WP_Error( 'no_file', 'No file provided', [ 'status' => 400 ] );
    }

    return iarf_store_app_media_file( $files['file'] );
}

/**
 * Stores a file as an attachment of the current user, with the checks every upload gets. The file is the request's
 * file, or a temporary file the server has fetched; the caller removes its own temporary file.
 */
function iarf_store_app_media_file( array $file, $mark_activity_pending = false ) {
    if ( ! function_exists( 'wp_handle_upload' ) ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }
    if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
        require_once ABSPATH . 'wp-admin/includes/image.php';
    }

    if ( ! empty( $file['error'] ) ) {
        return new WP_Error( 'upload_error', 'The file upload did not complete.', [ 'status' => 400 ] );
    }

    $file['name'] = sanitize_file_name( $file['name'] ?? '' );
    if ( $file['name'] === '' || empty( $file['tmp_name'] ) ) {
        return new WP_Error( 'invalid_file', 'The uploaded file is invalid.', [ 'status' => 400 ] );
    }

    $is_svg = 'svg' === strtolower( (string) pathinfo( $file['name'], PATHINFO_EXTENSION ) );
    if ( $is_svg && (int) ( $file['size'] ?? 0 ) > IARF_Network_Media_SVG_Helper::max_bytes() ) {
        return new WP_Error( 'svg_too_large', 'SVG files may be at most ' . (int) ceil( IARF_Network_Media_SVG_Helper::max_bytes() / MB_IN_BYTES ) . ' MB.', [ 'status' => 400 ] );
    }
    if ( (int) ($file['size'] ?? 0) > iarf_activity_upload_max_bytes() ) {
        return new WP_Error( 'file_too_large', 'File exceeds the upload size limit.', [ 'status' => 400 ] );
    }

    $allowed_mimes = iarf_activity_allowed_mimes();
    $checked_type = $is_svg
        ? [ 'ext' => 'svg', 'type' => IARF_Network_Media_SVG_Helper::MIME_TYPE, 'proper_filename' => false ]
        : wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], $allowed_mimes );
    if ( empty( $checked_type['ext'] ) || empty( $checked_type['type'] ) ) {
        return new WP_Error( 'invalid_type', __( 'File type not allowed.', 'iarf-network' ), [ 'status' => 400 ] );
    }

    $svg_result = null;
    if ( $is_svg ) {
        $svg_result = IARF_Network_Media_SVG_Helper::sanitize_upload( $file['tmp_name'] );
        if ( is_wp_error( $svg_result ) ) {
            return new WP_Error( $svg_result->get_error_code(), $svg_result->get_error_message(), [ 'status' => 400 ] );
        }
        $file['size'] = (int) filesize( $file['tmp_name'] );
        $file['type'] = IARF_Network_Media_SVG_Helper::MIME_TYPE;
    }

    $width = 0;
    $height = 0;
    if ( $is_svg && is_array( $svg_result ) ) {
        $width = max( 0, (int) ( $svg_result['width'] ?? 0 ) );
        $height = max( 0, (int) ( $svg_result['height'] ?? 0 ) );
    } elseif ( 0 === strpos( (string) $checked_type['type'], 'image/' ) ) {
        $image_info = @getimagesize( $file['tmp_name'] );
        if ( is_array( $image_info ) ) {
            $width = max( 0, (int) ( $image_info[0] ?? 0 ) );
            $height = max( 0, (int) ( $image_info[1] ?? 0 ) );
        }
    }

    if ( ! class_exists( 'IARF_Protected_Media_Ingest_Service' ) ) {
        return new WP_Error( 'private_storage_failed', 'Protected media ingestion is unavailable.', [ 'status' => 503 ] );
    }
    $upload_checksum = hash_file( 'sha256', $file['tmp_name'] );
    if ( ! is_string( $upload_checksum ) || ! preg_match( '/^[a-f0-9]{64}$/', $upload_checksum ) ) {
        return new WP_Error( 'upload_checksum_failed', __( 'The uploaded file could not be verified.', 'iarf-network' ), [ 'status' => 400 ] );
    }
    $ingested = IARF_Protected_Media_Ingest_Service::ingest_file( $file['tmp_name'], [
        'filename'       => $file['name'],
        'mime_type'      => (string) $checked_type['type'],
        'title'          => pathinfo( $file['name'], PATHINFO_FILENAME ),
        'owner_user_id'  => get_current_user_id(),
        'kind'           => 0 === strpos( (string) $checked_type['type'], 'image/' ) ? 'image' : 'app_media',
        'usage'          => $mark_activity_pending ? 'activity_pending' : 'media_library',
        'visibility'     => 'user_private',
        'reference_type' => $mark_activity_pending ? 'activity_pending' : 'user_library',
        'reference_id'   => $mark_activity_pending ? 0 : get_current_user_id(),
        'role'           => 'attachment',
        'width'          => $width,
        'height'         => $height,
        'checksum_sha256'=> $upload_checksum,
        'metadata'       => [
            'import_source' => 'multipart',
        ],
    ] );
    if ( is_wp_error( $ingested ) ) {
        // A picture over a size limit keeps its own code and data, so that the app can ask for a smaller picture.
        if ( IARF_Media_Picture_Limits::is_refusal( $ingested ) ) {
            return $ingested;
        }
        $ingest_error_data = $ingested->get_error_data();
        return new WP_Error( 'private_storage_failed', $ingested->get_error_message(), [
            'status' => is_array( $ingest_error_data ) ? (int) ( $ingest_error_data['status'] ?? 503 ) : 503,
            'source_code' => $ingested->get_error_code(),
        ] );
    }
    $attach_id = (int) $ingested['attachment_id'];

    if ( $mark_activity_pending ) {
        update_post_meta( $attach_id, IARF_ACTIVITY_UPLOAD_PENDING_META, time() );
    }
    iarf_network_update_attachment_media_metadata( $attach_id, [
        'owner_user_id' => get_current_user_id(),
        'usage'         => $mark_activity_pending ? 'activity_pending' : 'media_library',
        'visibility'    => 'user_private',
        'group_id'      => 0,
        'object_id'     => 0,
    ] );

    if ( $is_svg && is_array( $svg_result ) ) {
        $relative_file = (string) get_post_meta( $attach_id, '_wp_attached_file', true );
        wp_update_attachment_metadata( $attach_id, IARF_Network_Media_SVG_Helper::attachment_metadata( $svg_result, $relative_file ) );
        update_post_meta( $attach_id, IARF_Network_Media_SVG_Helper::META_KEY, $svg_result );
    }
    IARF_Media_Attachment_Bridge::sync_attachment_references( $attach_id );

    return $attach_id;
}

/**
 * Copies the picture of a link preview into the author's uploads. The answer is the attachment an upload answers
 * with, so the composer uses it the same way.
 */
function iarf_handle_link_preview_image( $request ) {
    $attach_id = IARF_Link_Preview_Picture::copy( get_current_user_id(), trim( (string) $request->get_param( 'url' ) ) );
    if ( is_wp_error( $attach_id ) ) {
        return $attach_id;
    }

    return rest_ensure_response( iarf_prepare_activity_attachment( $attach_id ) );
}

/**
 * Upload an app media file and return the WordPress REST media response shape.
 */
function iarf_handle_app_media_upload( $request ) {
    $attach_id = iarf_create_app_media_attachment( $request );
    if ( is_wp_error( $attach_id ) ) {
        return $attach_id;
    }

    $attachment = get_post( $attach_id );
    if ( ! $attachment || $attachment->post_type !== 'attachment' ) {
        return new WP_Error( 'attachment_error', 'Could not load the uploaded file.', [ 'status' => 500 ] );
    }

    if ( ! class_exists( 'WP_REST_Attachments_Controller' ) ) {
        require_once ABSPATH . WPINC . '/rest-api/endpoints/class-wp-rest-posts-controller.php';
        require_once ABSPATH . WPINC . '/rest-api/endpoints/class-wp-rest-attachments-controller.php';
    }

    $controller = new WP_REST_Attachments_Controller( 'attachment' );
    $media_request = new WP_REST_Request( 'GET', '/wp/v2/media/' . $attach_id );
    $media_request->set_param( 'context', 'edit' );

    return $controller->prepare_item_for_response( $attachment, $media_request );
}

/**
 * Deleting an activity detaches its media. Files remain available in the user's library.
 */
add_action( 'bp_before_activity_delete', function( $args ) {
    $get_args = [ 'show_hidden' => true ];
    if ( ! empty( $args['id'] ) ) {
        $get_args['in'] = $args['id'];
    } elseif ( ! empty( $args['item_id'] ) || ! empty( $args['user_id'] ) ) {
        $get_args['filter'] = [
            'user_id'      => $args['user_id'] ?? false,
            'object'       => $args['component'] ?? false,
            'action'       => $args['type'] ?? false,
            'primary_id'   => $args['item_id'] ?? false,
            'secondary_id' => $args['secondary_item_id'] ?? false,
        ];
    } else {
        return;
    }

    $activities = bp_activity_get( $get_args );
    foreach ( $activities['activities'] ?? [] as $activity ) {
        iarf_detach_activity_attachments( $activity->id );
    }
} );

/**
 * Prevent REST media deletion while a file is attached to activity.
 */
add_filter( 'rest_pre_dispatch', function( $result, $server, $request ) {
    if ( strtoupper( $request->get_method() ) !== 'DELETE' ) {
        return $result;
    }

    if ( ! preg_match( '#^/wp/v2/media/(\d+)$#', $request->get_route(), $matches ) ) {
        return $result;
    }

    $attachment_id = (int) $matches[1];
    if ( ! is_user_logged_in() || ! current_user_can( 'delete_post', $attachment_id ) ) {
        return $result;
    }

    $refs = iarf_get_attachment_activity_refs( $attachment_id );
    if ( $refs || iarf_attachment_has_embedded_usage( $attachment_id ) ) {
        return new WP_Error(
            'media_in_use',
            'This file is currently used by published content. Remove those references before deleting it.',
            [ 'status' => 409, 'activity_ids' => $refs ]
        );
    }

    return $result;
}, 10, 3 );

add_action( 'delete_attachment', function( $attachment_id ) {
    foreach ( iarf_get_attachment_activity_refs( $attachment_id ) as $activity_id ) {
        $ids = array_values( array_diff( iarf_get_activity_attachment_ids( $activity_id ), [ (int) $attachment_id ] ) );
        iarf_set_activity_attachments( $activity_id, $ids );
    }
} );

/**
 * Clean up custom activity uploads that were never attached to a submitted post.
 */
add_action( 'init', function() {
    if ( ! wp_next_scheduled( 'iarf_cleanup_pending_activity_uploads' ) ) {
        wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'iarf_cleanup_pending_activity_uploads' );
    }
} );

add_action( 'iarf_cleanup_pending_activity_uploads', function() {
    $pending_ids = get_posts( [
        'post_type'      => 'attachment',
        'post_status'    => 'inherit',
        'posts_per_page' => 100,
        'fields'         => 'ids',
        'meta_query'     => [
            [
                'key'     => IARF_ACTIVITY_UPLOAD_PENDING_META,
                'value'   => time() - DAY_IN_SECONDS,
                'compare' => '<',
                'type'    => 'NUMERIC',
            ],
        ],
    ] );

    foreach ( $pending_ids as $attachment_id ) {
        if ( ! iarf_get_attachment_activity_refs( $attachment_id ) ) {
            wp_delete_attachment( $attachment_id, true );
        }
    }
} );

if ( class_exists( 'IARF_Media_Derivative_Service' ) ) {
    IARF_Media_Derivative_Service::register_hooks();
}
