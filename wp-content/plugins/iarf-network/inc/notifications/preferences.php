<?php
if ( ! defined( 'ABSPATH' ) ) exit;

const IARF_NOTIFICATION_PREFERENCES_VERSION = 8;
const IARF_NOTIFICATION_PREFERENCES_META_KEY = 'iarf_notification_prefs';

/**
 * Notification preferences are channel based. Legacy scalar preferences are
 * normalized here so every delivery path has one interpretation of "off".
 */
function iarf_notification_email_frequencies() {
    return [ 'immediate', 'daily', 'threedays', 'weekly', 'none' ];
}

function iarf_notification_sanitize_email_frequency( $value, $fallback = 'none', $allow_inherit = false ) {
    $value = sanitize_key( (string) $value );
    if ( $allow_inherit && ( $value === '' || $value === 'inherit' ) ) {
        return 'inherit';
    }
    return in_array( $value, iarf_notification_email_frequencies(), true ) ? $value : $fallback;
}

function iarf_notification_course_frequencies() {
    return [ 'all_posts', 'announcements', 'daily', 'threedays', 'weekly', 'none' ];
}

/**
 * Course preferences combine immediate relevance modes with digest cadences.
 * Unknown persisted values fail closed instead of accidentally enabling mail.
 */
function iarf_notification_sanitize_course_frequency( $value, $fallback = 'none' ) {
    $value = sanitize_key( (string) $value );
    return in_array( $value, iarf_notification_course_frequencies(), true ) ? $value : $fallback;
}

function iarf_notification_get_course_frequency( $preferences, $course_id ) {
    $course_id = (int) $course_id;
    if ( $course_id <= 0 || ! is_array( $preferences ) || ! array_key_exists( $course_id, (array) ( $preferences['courses'] ?? [] ) ) ) {
        return 'all_posts';
    }

    return iarf_notification_sanitize_course_frequency( $preferences['courses'][ $course_id ], 'none' );
}

function iarf_notification_sanitize_nullable_bool( $value, $fallback = null ) {
    if ( null === $value || '' === $value || 'inherit' === $value ) return null;
    if ( is_bool( $value ) ) return $value;
    if ( is_numeric( $value ) ) return (bool) $value;

    $normalized = strtolower( trim( (string) $value ) );
    if ( in_array( $normalized, [ '1', 'true', 'yes', 'on', 'enabled' ], true ) ) return true;
    if ( in_array( $normalized, [ '0', 'false', 'no', 'off', 'disabled' ], true ) ) return false;
    return $fallback;
}

/** Invalid explicit Library switches fail closed; omitted switches use defaults. */
function iarf_notification_sanitize_library_sharing_bool( $value ): bool {
    if ( ! is_scalar( $value ) || ( is_numeric( $value ) && ! in_array( (string) $value, [ '0', '1' ], true ) ) ) return false;
    return true === iarf_notification_sanitize_nullable_bool( $value, false );
}

/**
 * A privacy switch is on only when it is stored as an explicit true. Any other explicit value, including
 * a number other than 0 or 1, counts as off, so a malformed record hides rather than shows.
 */
function iarf_notification_sanitize_privacy_switch( $value ): bool {
    if ( ! is_scalar( $value ) || ( is_numeric( $value ) && ! in_array( (string) $value, [ '0', '1' ], true ) ) ) return false;
    return true === iarf_notification_sanitize_nullable_bool( $value, false );
}

function iarf_notification_default_preferences() {
    return [
        'schema_version'           => IARF_NOTIFICATION_PREFERENCES_VERSION,
        'email_frequency'          => 'immediate',
        'push_enabled'             => false,
        'in_app_enabled'           => true,
        'network_digest_frequency' => 'never',
        'comment_view_mode'        => 'flat',
        'messages'                 => [
            'email_frequency' => 'immediate',
            'push_enabled'    => false,
        ],
        'scheduling_poll_organizer' => [
            'email_enabled'  => true,
            'push_enabled'   => false,
            'in_app_enabled' => true,
        ],
        'library_sharing'           => [
            'email_enabled'  => true,
            'in_app_enabled' => true,
            'push_enabled'   => true,
        ],
        'coursework'                => [
            'email_enabled'  => true,
            'in_app_enabled' => true,
            'push_enabled'   => false,
        ],
        'privacy'                   => [
            'show_message_text' => true,
            'show_online'       => true,
            'read_receipts'     => true,
        ],
        'groups'                    => [],
        'courses'                   => [],
    ];
}

function iarf_notification_normalize_group_override( $value ) {
    if ( ! is_array( $value ) ) {
        $legacy = (string) $value;
        if ( '' === $legacy ) {
            return [
                'email_frequency' => 'inherit',
                'push_enabled'    => null,
                'in_app_enabled'  => null,
            ];
        }

        $frequency = iarf_notification_sanitize_email_frequency( $legacy, 'none' );
        $enabled = ( 'none' !== $frequency );
        return [
            'email_frequency' => $frequency,
            'push_enabled'    => $enabled,
            'in_app_enabled'  => $enabled,
        ];
    }

    return [
        'email_frequency' => iarf_notification_sanitize_email_frequency( $value['email_frequency'] ?? 'inherit', 'inherit', true ),
        'push_enabled'    => iarf_notification_sanitize_nullable_bool( $value['push_enabled'] ?? null ),
        'in_app_enabled'  => iarf_notification_sanitize_nullable_bool( $value['in_app_enabled'] ?? null ),
    ];
}

function iarf_notification_normalize_preferences( $raw ) {
    $raw = is_array( $raw ) ? $raw : [];
    $defaults = iarf_notification_default_preferences();

    $has_legacy_global = array_key_exists( 'global_default', $raw );
    $legacy_global = iarf_notification_sanitize_email_frequency(
        $raw['global_default'] ?? $defaults['email_frequency'],
        $defaults['email_frequency']
    );
    $email_frequency = iarf_notification_sanitize_email_frequency(
        $raw['email_frequency'] ?? $legacy_global,
        $defaults['email_frequency']
    );

    // Preserve the old scalar preference's real-time-channel semantics when
    // migrating legacy records. New users use the explicit channel defaults:
    // in-app on, push off, independent of the email cadence.
    $legacy_enabled = $has_legacy_global && 'none' !== $legacy_global;
    $push_enabled = array_key_exists( 'push_enabled', $raw )
        ? (bool) iarf_notification_sanitize_nullable_bool( $raw['push_enabled'], $defaults['push_enabled'] )
        : ( $has_legacy_global ? $legacy_enabled : $defaults['push_enabled'] );
    $in_app_enabled = array_key_exists( 'in_app_enabled', $raw )
        ? (bool) iarf_notification_sanitize_nullable_bool( $raw['in_app_enabled'], $defaults['in_app_enabled'] )
        : ( $has_legacy_global ? $legacy_enabled : $defaults['in_app_enabled'] );

    $messages_raw = isset( $raw['messages'] ) && is_array( $raw['messages'] ) ? $raw['messages'] : [];
    $messages_email = iarf_notification_sanitize_email_frequency(
        $messages_raw['email_frequency'] ?? ( $raw['messages_email_frequency'] ?? 'immediate' ),
        'immediate'
    );

    $scheduling_poll_raw = isset( $raw['scheduling_poll_organizer'] ) && is_array( $raw['scheduling_poll_organizer'] )
        ? $raw['scheduling_poll_organizer']
        : [];
    $scheduling_poll_organizer = [
        'email_enabled' => array_key_exists( 'email_enabled', $scheduling_poll_raw )
            ? (bool) iarf_notification_sanitize_nullable_bool( $scheduling_poll_raw['email_enabled'], true )
            : true,
        'push_enabled' => array_key_exists( 'push_enabled', $scheduling_poll_raw )
            ? (bool) iarf_notification_sanitize_nullable_bool( $scheduling_poll_raw['push_enabled'], false )
            : false,
        'in_app_enabled' => array_key_exists( 'in_app_enabled', $scheduling_poll_raw )
            ? (bool) iarf_notification_sanitize_nullable_bool( $scheduling_poll_raw['in_app_enabled'], true )
            : true,
    ];

    $library_sharing = $defaults['library_sharing'];
    if ( array_key_exists( 'library_sharing', $raw ) ) {
        $library_raw = $raw['library_sharing'];
        foreach ( array_keys( $library_sharing ) as $field ) {
            if ( ! is_array( $library_raw ) || array_key_exists( $field, $library_raw ) ) {
                $library_sharing[ $field ] = is_array( $library_raw )
                    ? iarf_notification_sanitize_library_sharing_bool( $library_raw[ $field ] )
                    : false;
            }
        }
    }

    $coursework = $defaults['coursework'];
    if ( array_key_exists( 'coursework', $raw ) ) {
        $coursework_raw = $raw['coursework'];
        foreach ( array_keys( $coursework ) as $field ) {
            if ( ! is_array( $coursework_raw ) || array_key_exists( $field, $coursework_raw ) ) {
                $coursework[ $field ] = is_array( $coursework_raw )
                    ? iarf_notification_sanitize_library_sharing_bool( $coursework_raw[ $field ] )
                    : false;
            }
        }
    }

    $privacy = $defaults['privacy'];
    if ( array_key_exists( 'privacy', $raw ) ) {
        $privacy_raw = $raw['privacy'];
        foreach ( array_keys( $privacy ) as $field ) {
            if ( ! is_array( $privacy_raw ) || array_key_exists( $field, $privacy_raw ) ) {
                $privacy[ $field ] = is_array( $privacy_raw )
                    ? iarf_notification_sanitize_privacy_switch( $privacy_raw[ $field ] )
                    : false;
            }
        }
    }

    $groups = [];
    foreach ( (array) ( $raw['groups'] ?? [] ) as $group_id => $group_value ) {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 ) continue;
        $groups[ $group_id ] = iarf_notification_normalize_group_override( $group_value );
    }

    $network_digest = sanitize_key( (string) ( $raw['network_digest_frequency'] ?? 'never' ) );
    if ( ! in_array( $network_digest, [ 'daily', 'threedays', 'weekly', 'never' ], true ) ) {
        $network_digest = 'never';
    }

    $comment_view_mode = sanitize_key( (string) ( $raw['comment_view_mode'] ?? 'flat' ) );
    if ( ! in_array( $comment_view_mode, [ 'flat', 'threaded' ], true ) ) {
        $comment_view_mode = 'flat';
    }

    $courses = [];
    foreach ( (array) ( $raw['courses'] ?? [] ) as $course_id => $course_value ) {
        $course_id = (int) $course_id;
        if ( $course_id <= 0 ) continue;
        $courses[ $course_id ] = iarf_notification_sanitize_course_frequency( $course_value, 'none' );
    }

    return [
        'schema_version'           => IARF_NOTIFICATION_PREFERENCES_VERSION,
        'email_frequency'          => $email_frequency,
        'push_enabled'             => $push_enabled,
        'in_app_enabled'           => $in_app_enabled,
        'network_digest_frequency' => $network_digest,
        'comment_view_mode'        => $comment_view_mode,
        'messages'                 => [
            'email_frequency' => $messages_email,
            'push_enabled'    => array_key_exists( 'push_enabled', $messages_raw )
                ? (bool) iarf_notification_sanitize_nullable_bool( $messages_raw['push_enabled'], $push_enabled )
                : $push_enabled,
        ],
        'scheduling_poll_organizer' => $scheduling_poll_organizer,
        'library_sharing'           => $library_sharing,
        'coursework'                => $coursework,
        'privacy'                   => $privacy,
        'groups'                    => $groups,
        'courses'                   => $courses,
    ];
}

function iarf_notification_get_preferences( $user_id, $persist_migration = true ) {
    $user_id = (int) $user_id;
    $raw = $user_id > 0 ? get_user_meta( $user_id, IARF_NOTIFICATION_PREFERENCES_META_KEY, true ) : [];
    $normalized = iarf_notification_normalize_preferences( $raw );

    if (
        $persist_migration
        && $user_id > 0
        && ( ! is_array( $raw ) || (int) ( $raw['schema_version'] ?? 0 ) < IARF_NOTIFICATION_PREFERENCES_VERSION )
    ) {
        update_user_meta( $user_id, IARF_NOTIFICATION_PREFERENCES_META_KEY, $normalized );
    }

    return $normalized;
}

function iarf_notification_apply_preferences_update( $current, $params ) {
    $current = iarf_notification_normalize_preferences( $current );
    $params = is_array( $params ) ? $params : [];

    // Legacy API aliases remain accepted while old clients and email links age out.
    if ( array_key_exists( 'global_default', $params ) && ! array_key_exists( 'email_frequency', $params ) ) {
        $params['email_frequency'] = $params['global_default'];
    }
    if ( array_key_exists( 'messages_email_frequency', $params ) ) {
        $params['messages'] = isset( $params['messages'] ) && is_array( $params['messages'] ) ? $params['messages'] : [];
        if ( ! array_key_exists( 'email_frequency', $params['messages'] ) ) {
            $params['messages']['email_frequency'] = $params['messages_email_frequency'];
        }
    }

    if ( array_key_exists( 'email_frequency', $params ) ) {
        $current['email_frequency'] = iarf_notification_sanitize_email_frequency( $params['email_frequency'], $current['email_frequency'] );
    }
    if ( array_key_exists( 'push_enabled', $params ) ) {
        $current['push_enabled'] = (bool) iarf_notification_sanitize_nullable_bool( $params['push_enabled'], $current['push_enabled'] );
    }
    if ( array_key_exists( 'in_app_enabled', $params ) ) {
        $current['in_app_enabled'] = (bool) iarf_notification_sanitize_nullable_bool( $params['in_app_enabled'], $current['in_app_enabled'] );
    }

    if ( array_key_exists( 'network_digest_frequency', $params ) ) {
        $network_digest = sanitize_key( (string) $params['network_digest_frequency'] );
        if ( in_array( $network_digest, [ 'daily', 'threedays', 'weekly', 'never' ], true ) ) {
            $current['network_digest_frequency'] = $network_digest;
        }
    }

    if ( array_key_exists( 'comment_view_mode', $params ) ) {
        $mode = sanitize_key( (string) $params['comment_view_mode'] );
        if ( in_array( $mode, [ 'flat', 'threaded' ], true ) ) {
            $current['comment_view_mode'] = $mode;
        }
    }

    if ( isset( $params['messages'] ) && is_array( $params['messages'] ) ) {
        $messages = $params['messages'];
        if ( array_key_exists( 'email_frequency', $messages ) ) {
            $current['messages']['email_frequency'] = iarf_notification_sanitize_email_frequency(
                $messages['email_frequency'],
                $current['messages']['email_frequency']
            );
        }
        if ( array_key_exists( 'push_enabled', $messages ) ) {
            $current['messages']['push_enabled'] = (bool) iarf_notification_sanitize_nullable_bool(
                $messages['push_enabled'],
                $current['messages']['push_enabled']
            );
        }
        // Direct-message in-app state was never connected to a ledger-backed
        // dispatcher. Ignore this exact legacy field while old clients age
        // out; normalization removes it from persisted/API state.
    }

    if ( isset( $params['scheduling_poll_organizer'] ) && is_array( $params['scheduling_poll_organizer'] ) ) {
        foreach ( [ 'email_enabled', 'push_enabled', 'in_app_enabled' ] as $field ) {
            if ( array_key_exists( $field, $params['scheduling_poll_organizer'] ) ) {
                $current['scheduling_poll_organizer'][ $field ] = (bool) iarf_notification_sanitize_nullable_bool(
                    $params['scheduling_poll_organizer'][ $field ],
                    $current['scheduling_poll_organizer'][ $field ]
                );
            }
        }
    }

    if ( array_key_exists( 'library_sharing', $params ) ) {
        $library_update = $params['library_sharing'];
        foreach ( array_keys( $current['library_sharing'] ) as $field ) {
            if ( ! is_array( $library_update ) || array_key_exists( $field, $library_update ) ) {
                $current['library_sharing'][ $field ] = is_array( $library_update )
                    ? iarf_notification_sanitize_library_sharing_bool( $library_update[ $field ] )
                    : false;
            }
        }
    }

    if ( array_key_exists( 'coursework', $params ) ) {
        $coursework_update = $params['coursework'];
        foreach ( array_keys( $current['coursework'] ) as $field ) {
            if ( ! is_array( $coursework_update ) || array_key_exists( $field, $coursework_update ) ) {
                $current['coursework'][ $field ] = is_array( $coursework_update )
                    ? iarf_notification_sanitize_library_sharing_bool( $coursework_update[ $field ] )
                    : false;
            }
        }
    }

    if ( array_key_exists( 'privacy', $params ) ) {
        $privacy_update = $params['privacy'];
        foreach ( array_keys( $current['privacy'] ) as $field ) {
            if ( ! is_array( $privacy_update ) || array_key_exists( $field, $privacy_update ) ) {
                $current['privacy'][ $field ] = is_array( $privacy_update )
                    ? iarf_notification_sanitize_privacy_switch( $privacy_update[ $field ] )
                    : false;
            }
        }
    }

    if ( isset( $params['groups'] ) && is_array( $params['groups'] ) ) {
        foreach ( $params['groups'] as $group_id => $group_value ) {
            $group_id = (int) $group_id;
            if ( $group_id <= 0 ) continue;
            if ( is_array( $group_value ) ) {
                $group_value = array_merge(
                    $current['groups'][ $group_id ] ?? iarf_notification_normalize_group_override( [] ),
                    $group_value
                );
            }
            $current['groups'][ $group_id ] = iarf_notification_normalize_group_override( $group_value );
        }
    }

    if ( isset( $params['courses'] ) && is_array( $params['courses'] ) ) {
        foreach ( $params['courses'] as $course_id => $value ) {
            $course_id = (int) $course_id;
            if ( $course_id <= 0 ) continue;
            $current['courses'][ $course_id ] = iarf_notification_sanitize_course_frequency(
                $value,
                $current['courses'][ $course_id ] ?? 'none'
            );
        }
    }

    $current['schema_version'] = IARF_NOTIFICATION_PREFERENCES_VERSION;
    return iarf_notification_normalize_preferences( $current );
}

function iarf_notification_resolve_channel_preferences_from_preferences( $prefs, $group_id = 0, $context = 'activity' ) {
    $prefs = iarf_notification_normalize_preferences( $prefs );
    if ( 'message' === $context ) {
        return $prefs['messages'];
    }

    $resolved = [
        'email_frequency' => $prefs['email_frequency'],
        'push_enabled'    => (bool) $prefs['push_enabled'],
        'in_app_enabled'  => (bool) $prefs['in_app_enabled'],
    ];

    $group_id = (int) $group_id;
    if ( $group_id > 0 && isset( $prefs['groups'][ $group_id ] ) ) {
        $override = $prefs['groups'][ $group_id ];
        // A global channel-level off is a hard ceiling. Group overrides may
        // narrow or adjust an enabled channel, but can never re-enable one.
        if (
            'none' !== $prefs['email_frequency']
            && ! empty( $override['email_frequency'] )
            && 'inherit' !== $override['email_frequency']
        ) {
            $resolved['email_frequency'] = $override['email_frequency'];
        }
        if ( $prefs['push_enabled'] && null !== $override['push_enabled'] ) {
            $resolved['push_enabled'] = (bool) $override['push_enabled'];
        }
        if ( $prefs['in_app_enabled'] && null !== $override['in_app_enabled'] ) {
            $resolved['in_app_enabled'] = (bool) $override['in_app_enabled'];
        }
    }

    return $resolved;
}

function iarf_notification_resolve_channel_preferences( $user_id, $group_id = 0, $context = 'activity' ) {
    return iarf_notification_resolve_channel_preferences_from_preferences(
        iarf_notification_get_preferences( $user_id ),
        $group_id,
        $context
    );
}

/**
 * Force-notify is the sole user-preference override. Access control and an
 * explicit system-level channel suppression are evaluated by the caller.
 */
function iarf_notification_channel_is_enabled( $user_id, $channel, $group_id = 0, $context = 'activity', $force_notify_all = false, $digest_frequency = '' ) {
    if ( $force_notify_all ) return true;

    $resolved = iarf_notification_resolve_channel_preferences( $user_id, $group_id, $context );
    if ( 'push' === $channel ) return ! empty( $resolved['push_enabled'] );
    if ( 'in_app' === $channel ) return ! empty( $resolved['in_app_enabled'] );

    if ( 'email_digest' === $channel ) {
        return '' !== $digest_frequency && $resolved['email_frequency'] === $digest_frequency;
    }

    if ( 'email' === $channel ) {
        if ( 'transactional' === $context ) return 'none' !== $resolved['email_frequency'];
        return 'immediate' === $resolved['email_frequency'];
    }

    return false;
}

/**
 * Whether a member lets a channel reach them at all. It answers for something they asked for by name, such as a theme they
 * follow, which neither waits for a digest nor stops at a group they have silenced.
 */
function iarf_notification_channel_is_allowed( $user_id, $channel ): bool {
    $prefs = iarf_notification_get_preferences( (int) $user_id );
    if ( 'email' === $channel ) return 'none' !== $prefs['email_frequency'];
    if ( 'push' === $channel ) return (bool) $prefs['push_enabled'];
    return 'in_app' === $channel && (bool) $prefs['in_app_enabled'];
}

/**
 * Organiser-response alerts are an object-specific preference category rather
 * than group activity. Email is a fixed one-hour roll-up; push and in-app
 * channels, when enabled, are immediate.
 */
function iarf_notification_scheduling_poll_organizer_channel_is_enabled( $user_id, $channel ) {
    $prefs = iarf_notification_get_preferences( (int) $user_id );
    $category = $prefs['scheduling_poll_organizer'] ?? [];
    if ( 'email' === $channel ) return ! empty( $category['email_enabled'] );
    if ( 'push' === $channel ) return ! empty( $category['push_enabled'] );
    if ( 'in_app' === $channel ) return ! empty( $category['in_app_enabled'] );
    return false;
}

/**
 * Direct Library shares are immediate, subject to the global channel ceilings.
 *
 * Each read observes current mutable user metadata, including within a delivery.
 * @phpstan-impure
 */
function iarf_notification_library_sharing_channel_is_enabled( $user_id, $channel ): bool {
    if ( (int) $user_id <= 0 ) return false;
    $prefs = iarf_notification_get_preferences( (int) $user_id );
    $category = $prefs['library_sharing'];
    if ( 'email' === $channel ) return 'none' !== $prefs['email_frequency'] && $category['email_enabled'];
    if ( 'push' === $channel ) return $prefs['push_enabled'] && $category['push_enabled'];
    if ( 'in_app' === $channel ) return $prefs['in_app_enabled'] && $category['in_app_enabled'];
    return false;
}

/**
 * Coursework notices are immediate and subject to the global channel ceilings.
 *
 * Each read observes current mutable user metadata, including within a delivery.
 * @phpstan-impure
 */
function iarf_notification_coursework_channel_is_enabled( $user_id, $channel ): bool {
    if ( (int) $user_id <= 0 ) return false;
    $prefs = iarf_notification_get_preferences( (int) $user_id );
    $category = $prefs['coursework'];
    if ( 'email' === $channel ) return 'none' !== $prefs['email_frequency'] && $category['email_enabled'];
    if ( 'push' === $channel ) return $prefs['push_enabled'] && $category['push_enabled'];
    if ( 'in_app' === $channel ) return $prefs['in_app_enabled'] && $category['in_app_enabled'];
    return false;
}

/** Whether alerts and mail may carry the text of a message to this member. */
function iarf_member_shows_message_text( $user_id ): bool {
    return iarf_member_privacy_switch( $user_id, 'show_message_text' );
}

/** Whether other members may see this member as online. */
function iarf_member_shows_online( $user_id ): bool {
    return iarf_member_privacy_switch( $user_id, 'show_online' );
}

/** Whether others see this member's read times, and whether this member sees theirs. */
function iarf_member_sends_read_receipts( $user_id ): bool {
    return iarf_member_privacy_switch( $user_id, 'read_receipts' );
}

/**
 * Whether a viewer may see when a member was last active. The member always sees their own. Others see it only
 * while the member shows when they are online: the last activity is the same signal, read from another side.
 */
function iarf_member_shows_last_activity( $member_id, $viewer_id ): bool {
    $member_id = (int) $member_id;
    if ( $member_id <= 0 ) return false;
    if ( $member_id === (int) $viewer_id ) return true;
    return iarf_member_shows_online( $member_id );
}

/** Unknown or anonymous members get the protective answer: no text, no presence, no receipts. */
function iarf_member_privacy_switch( $user_id, $field ): bool {
    if ( (int) $user_id <= 0 ) return false;
    $prefs = iarf_notification_get_preferences( (int) $user_id, false );
    return true === ( $prefs['privacy'][ $field ] ?? false );
}

/**
 * Compatibility response aliases are intentionally read-only. New clients use
 * the explicit channel fields, while old clients continue to render safely.
 */
function iarf_notification_preferences_for_api( $prefs ) {
    $prefs = iarf_notification_normalize_preferences( $prefs );
    $prefs['global_default'] = $prefs['email_frequency'];
    $prefs['messages_email_frequency'] = $prefs['messages']['email_frequency'];
    return $prefs;
}

function iarf_notification_schedule_preferences_migration() {
    if ( (int) get_option( 'iarf_notification_preferences_version', 0 ) >= IARF_NOTIFICATION_PREFERENCES_VERSION ) return;

    $lock = get_option( 'iarf_notification_preferences_migration_lock', [] );
    if (
        is_array( $lock )
        && (int) ( $lock['version'] ?? 0 ) === IARF_NOTIFICATION_PREFERENCES_VERSION
        && (int) ( $lock['scheduled_at'] ?? 0 ) > time() - 6 * HOUR_IN_SECONDS
    ) {
        return;
    }

    if ( iarf_notification_schedule_action( 'iarf_notification_migrate_preferences_batch', [ 0, 0 ], 5 ) ) {
        update_option( 'iarf_notification_preferences_migration_lock', [
            'version'      => IARF_NOTIFICATION_PREFERENCES_VERSION,
            'scheduled_at' => time(),
        ], false );
    }
}
add_action( 'init', 'iarf_notification_schedule_preferences_migration', 20 );

function iarf_notification_retry_preferences_migration( $cursor, $attempt, $reason ) {
    $scheduled = iarf_notification_schedule_retry(
        'iarf_notification_migrate_preferences_batch',
        [ max( 0, (int) $cursor ), max( 0, (int) $attempt ) + 1 ],
        max( 0, (int) $attempt )
    );
    if ( ! $scheduled ) {
        delete_option( 'iarf_notification_preferences_migration_lock' );
        error_log( '[IARF notifications] Preference migration retries exhausted: ' . sanitize_key( (string) $reason ) );
    }
    return $scheduled;
}

function iarf_notification_migrate_preferences_batch( $cursor = 0, $attempt = 0 ) {
    global $wpdb;
    $cursor = max( 0, (int) $cursor );
    $attempt = max( 0, (int) $attempt );
    $batch_size = 250;
    $user_ids = $wpdb->get_col( $wpdb->prepare(
        "SELECT DISTINCT user_id
         FROM {$wpdb->usermeta}
         WHERE meta_key = %s AND user_id > %d
         ORDER BY user_id ASC
         LIMIT %d",
        IARF_NOTIFICATION_PREFERENCES_META_KEY,
        $cursor,
        $batch_size
    ) );
    if ( $wpdb->last_error ) {
        iarf_notification_retry_preferences_migration( $cursor, $attempt, 'query_failed' );
        return;
    }

    foreach ( $user_ids as $user_id ) {
        $user_id = (int) $user_id;
        $raw = get_user_meta( (int) $user_id, IARF_NOTIFICATION_PREFERENCES_META_KEY, true );
        $normalized = iarf_notification_normalize_preferences( $raw );
        $updated = update_user_meta( $user_id, IARF_NOTIFICATION_PREFERENCES_META_KEY, $normalized );
        if ( false === $updated ) {
            $stored = get_user_meta( $user_id, IARF_NOTIFICATION_PREFERENCES_META_KEY, true );
            if ( ! is_array( $stored ) || (int) ( $stored['schema_version'] ?? 0 ) !== IARF_NOTIFICATION_PREFERENCES_VERSION ) {
                iarf_notification_retry_preferences_migration( $cursor, $attempt, 'write_failed' );
                return;
            }
        }
    }

    if ( count( $user_ids ) === $batch_size ) {
        $next_cursor = max( array_map( 'intval', $user_ids ) );
        if ( ! iarf_notification_schedule_action( 'iarf_notification_migrate_preferences_batch', [ $next_cursor, 0 ], 5 ) ) {
            iarf_notification_retry_preferences_migration( $next_cursor, 0, 'next_batch_schedule_failed' );
        }
        return;
    }

    $version_updated = update_option( 'iarf_notification_preferences_version', IARF_NOTIFICATION_PREFERENCES_VERSION, true );
    if ( ! $version_updated && (int) get_option( 'iarf_notification_preferences_version', 0 ) < IARF_NOTIFICATION_PREFERENCES_VERSION ) {
        iarf_notification_retry_preferences_migration( $cursor, $attempt, 'version_write_failed' );
        return;
    }
    delete_option( 'iarf_notification_preferences_migration_lock' );
}
add_action( 'iarf_notification_migrate_preferences_batch', 'iarf_notification_migrate_preferences_batch', 10, 2 );
