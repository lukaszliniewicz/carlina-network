<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/directory/class-directory-answer-match.php';

/** Whether a post still mentions this group of people: an author may take a mention back. */
function iarf_mention_is_current( string $type, string $value, $activity ): bool {
    $content = stripslashes( (string) ( $activity->content ?? '' ) );
    $text = strip_tags( $content );
    $current_mention = true;
    switch ( $type ) {
        case 'group':
            $current_mention = stripos( $text, '@group' ) !== false
                || (bool) preg_match( '/data-id\s*=\s*["\']group["\']?/i', $content );
            break;
        case 'everyone':
            $current_mention = stripos( $text, '@everyone' ) !== false
                || stripos( $text, '@members' ) !== false
                || (bool) preg_match( '/data-id\s*=\s*["\'](everyone|members)["\']?/i', $content );
            break;
        case 'country':
        case 'chapter':
        case 'org':
            $current_mention = iarf_mention_content_has_marker( $type, (string) $value, $content );
            break;
        case 'badge':
            $current_mention = iarf_mention_content_has_marker( 'badge', (string) $value, $content )
                || ( 'individual' === (string) $value && (bool) preg_match( '/data-id\s*=\s*["\']type:individual["\']?/i', $content ) );
            break;
        case 'course_participants':
            $activity_tags = (string) bp_activity_get_meta( (int) ( $activity->id ?? 0 ), 'iarf_activity_tags', true );
            $current_mention = (bool) preg_match( '/data-id\s*=\s*["\']course:participants["\']?/i', $content )
                && (bool) preg_match( '/(?:^|,)\s*course-' . preg_quote( (string) $value, '/' ) . '\s*(?:,|$)/i', $activity_tags );
            break;
    }
    return $current_mention;
}

/** Those of a queued batch who are still mentioned. */
function iarf_mention_batch_targets_current( $activity, $target_ids, $bp_action, $mention_detail = [] ) {
    $target_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $target_ids ) ) ) );
    $detail = is_array( $mention_detail ) ? $mention_detail : [];
    $kind = (string) ( $detail['mention_kind'] ?? '' );
    if ( 'new_group_mention' === $bp_action ) $kind = 'group';
    elseif ( 'announcement' === $bp_action ) $kind = 'everyone';
    elseif ( 'topic_discussion_invite' === $bp_action || ( 'new_at_mention' === $bp_action && ! in_array( $kind, [ 'everyone', 'country', 'chapter', 'org', 'badge', 'course_participants' ], true ) ) ) {
        if ( ! function_exists( 'bp_activity_find_mentions' ) ) return [];
        $mentioned = bp_activity_find_mentions( stripslashes( (string) ( $activity->content ?? '' ) ) );
        return array_values( array_intersect( $target_ids, array_map( 'intval', array_keys( (array) $mentioned ) ) ) );
    }
    $value = (string) ( $detail[ [ 'badge' => 'mention_badge', 'course_participants' => 'mention_course' ][ $kind ] ?? 'mention_value' ] ?? '' );
    return iarf_mention_is_current( $kind, $value, $activity ) ? $target_ids : [];
}

const IARF_MENTION_REACHED_META_KEY = '_iarf_mention_reached_users';

/**
 * Members that a mention or an invitation of this publication has reached or queued. Only the general
 * notice of the same publication leaves them out. Later occurrences of a meeting (its schedule, a
 * republish) and the mentions themselves do not read it.
 *
 * @return int[]
 */
function iarf_mention_publication_reached_ids( $activity_id ): array {
    $ids = bp_activity_get_meta( (int) $activity_id, IARF_MENTION_REACHED_META_KEY, true );
    return is_array( $ids ) ? array_values( array_unique( array_map( 'intval', $ids ) ) ) : [];
}

function iarf_mention_publication_record_reached( $activity_id, array $user_ids ): void {
    $user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
    if ( empty( $user_ids ) ) return;
    bp_activity_update_meta(
        (int) $activity_id,
        IARF_MENTION_REACHED_META_KEY,
        array_values( array_unique( array_merge( iarf_mention_publication_reached_ids( $activity_id ), $user_ids ) ) )
    );
}

/** Whether a mention can reach this member by a channel they chose for activity: in-app, push or immediate e-mail. */
function iarf_mention_has_open_channel( $user_id, $group_id = 0, $force_notify_all = false ): bool {
    foreach ( [ 'in_app', 'push', 'email' ] as $channel ) {
        if ( iarf_notification_channel_is_enabled( (int) $user_id, $channel, (int) $group_id, 'activity', (bool) $force_notify_all ) ) {
            return true;
        }
    }
    return false;
}

/** The directory's configuration; null when it cannot be read just now. */
function iarf_mention_directory_context(): ?array {
    if ( ! class_exists( 'IARF_Profile_Manager_Module' ) ) return [];
    try {
        $context = ( new IARF_Profile_Manager_Module() )->directory_settings()->current();
    } catch ( Throwable $error ) {
        return null;
    }
    return is_array( $context ) && is_array( $context['composition'] ?? null ) && is_array( $context['catalogue']['fields'] ?? null ) ? $context : null;
}

function iarf_mention_field_kind( string $role, array $context ): ?string {
    foreach ( $context['catalogue']['fields'] ?? [] as $field ) {
        if ( is_array( $field ) && ( $field['semantic_role'] ?? null ) === $role && is_string( $field['kind'] ?? null ) ) return $field['kind'];
    }
    if ( function_exists( 'iarf_get_profile_semantic_fields' ) ) {
        $semantic = iarf_get_profile_semantic_fields();
        $field = is_array( $semantic ) && ! empty( $semantic['managed'] ) ? ( $semantic['fields'][ $role ] ?? null ) : null;
        if ( is_array( $field ) && is_string( $field['kind'] ?? null ) ) return $field['kind'];
    }
    return null;
}

/** @return list<int>|null Members with an active account who gave this answer; null when they cannot be read. */
function iarf_mention_users_for_answer( int $field_id, ?string $kind, string $value ): ?array {
    global $wpdb;
    $table = buddypress()->profile->table_name_data ?? null;
    if ( $field_id < 1 || ! is_string( $table ) || 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $table ) ) return [];
    $single   = 'multi_choice' === $kind ? [] : IARF_Directory_Answer_Match::forms( $value );
    $multiple = in_array( $kind, [ 'multi_choice', null ], true ) ? IARF_Directory_Answer_Match::patterns( $value, $wpdb ) : [];
    $matches  = implode( ' OR ', array_merge( array_fill( 0, count( $single ), 'd.value = %s' ), array_fill( 0, count( $multiple ), 'd.value LIKE %s' ) ) );
    if ( '' === $matches ) return [];
    $ids = $wpdb->get_col( $wpdb->prepare(
        "SELECT DISTINCT d.user_id FROM {$table} d WHERE d.field_id = %d AND ({$matches})
        AND d.user_id IN (SELECT u.ID FROM {$wpdb->users} u WHERE " . bp_core_get_status_sql( 'u.' ) . ')',
        $field_id,
        ...$single,
        ...$multiple
    ) );
    return is_array( $ids ) && '' === (string) $wpdb->last_error ? array_map( 'intval', $ids ) : null;
}

function iarf_mention_badges( string $badge_id, array $context ): array {
    $badges = [];
    $fields = $context['catalogue']['fields'] ?? [];
    foreach ( $context['composition']['value_rules'] ?? [] as $rule ) {
        $field = $fields[ $rule['field_key'] ?? '' ] ?? null;
        $field_id = is_array( $field ) ? (int) ( $field['source']['field_id'] ?? 0 ) : 0;
        $kind = is_array( $field ) && is_string( $field['kind'] ?? null ) ? $field['kind'] : null;
        foreach ( $rule['badges'] ?? [] as $badge ) {
            if ( ! is_array( $badge ) || ( $badge['id'] ?? null ) !== $badge_id || ! is_string( $badge['value'] ?? null ) ) continue;
            $badges[] = [ 'field_id' => $field_id, 'kind' => $kind, 'value' => $badge['value'], 'label' => (string) ( $badge['label'] ?? $badge_id ) ];
        }
    }
    return $badges;
}

function iarf_mention_content_has_marker( string $kind, string $value, string $content ): bool {
    $markers = IARF_Directory_Answer_Match::forms( $value );
    foreach ( IARF_Directory_Answer_Match::forms( $value ) as $marker ) $markers[] = rawurlencode( $marker );
    $markers = array_values( array_unique( $markers ) );
    $pattern = '/data-id\s*=\s*["\']' . preg_quote( $kind, '/' ) . ':(?:' . implode( '|', array_map( static fn( string $marker ): string => preg_quote( $marker, '/' ), $markers ) ) . ')["\']?/i';
    return (bool) preg_match( $pattern, $content );
}
