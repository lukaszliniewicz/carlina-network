<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Attachment validation, the save rule for attachment-only posts, plus article and
 * safe link-preview endpoints.
 *
 * Composed into IARF_Activity_Service to preserve the established REST-facing API.
 */
trait IARF_Activity_Content_Tools_Trait {
private function clean_and_validate_activity_attachments( $attachments, $owner_user_id ) {
    if ( ! is_array( $attachments ) ) return [];
    if ( count( $attachments ) > 20 ) {
        return new WP_Error( 'too_many_attachments', 'A post may contain at most 20 attachments.', [ 'status' => 400 ] );
    }

    $clean_ids = [];
    $owner_user_id = (int) $owner_user_id;
    $allowed_mimes = array_values( iarf_activity_allowed_mimes() );

    foreach ( $attachments as $att ) {
        $attachment_id = is_numeric( $att ) ? (int) $att : (int) ( $att['attachment_id'] ?? $att['id'] ?? 0 );
        if ( $attachment_id <= 0 && is_array( $att ) && ! empty( $att['url'] ) ) {
            $attachment_id = iarf_resolve_activity_attachment_id( $att['url'] );
        }

        $attachment_post = $attachment_id > 0 ? get_post( $attachment_id ) : null;
        if ( ! $attachment_post || $attachment_post->post_type !== 'attachment' ) {
            return new WP_Error( 'invalid_attachment', 'One of the selected files does not exist in the media library.', [ 'status' => 400 ] );
        }

        $is_super = current_user_can( 'manage_options' ) || is_super_admin();
        $is_owner = ( (int) $attachment_post->post_author === $owner_user_id );
        if ( ! $is_super && ! $is_owner ) {
            return new WP_Error( 'forbidden_attachment', 'You can only attach your own uploaded media.', [ 'status' => 403 ] );
        }

        $mime = (string) get_post_mime_type( $attachment_id );
        if ( ! in_array( $mime, $allowed_mimes, true ) ) {
            return new WP_Error( 'invalid_attachment_type', 'One of the selected files has an unsupported type.', [ 'status' => 400 ] );
        }

        $clean_ids[] = $attachment_id;
    }

    return array_values( array_unique( $clean_ids ) );
}

/**
 * BuddyPress refuses an activity_update with no text inside save(). A post whose
 * only content is its validated attachments passes that rule for the first post
 * save inside $save. The rule is put back however $save ends.
 */
private function save_allowing_attachment_only_post( bool $allowed, callable $save ) {
    if ( ! $allowed ) return $save();
    $pending = true;
    $allow_empty = static function ( $requires, $type ) use ( &$pending ) {
        if ( $pending && 'activity_update' === $type ) {
            $pending = false;
            return false;
        }
        return $requires;
    };
    add_filter( 'bp_activity_type_requires_content', $allow_empty, 10, 2 );
    try {
        return $save();
    } finally {
        remove_filter( 'bp_activity_type_requires_content', $allow_empty, 10 );
    }
}

    public function submit_article( $request ) {
        return IARF_Submitted_Article_Service::submit( (array) $request->get_json_params(), get_current_user_id() );
    }

}
