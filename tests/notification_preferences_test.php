<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['iarf_test_user_meta'] = [];

function add_action( ...$args ) {}
function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}
function get_user_meta( $user_id, $key, $single = false ) {
    return $GLOBALS['iarf_test_user_meta'][ (int) $user_id ][ $key ] ?? '';
}
function update_user_meta( $user_id, $key, $value ) {
    $GLOBALS['iarf_test_user_meta'][ (int) $user_id ][ $key ] = $value;
    return true;
}

function assert_notification_preferences( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Notification preference test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/preferences.php';

$defaults = iarf_notification_default_preferences();
assert_notification_preferences(
    $defaults['schema_version'] === IARF_NOTIFICATION_PREFERENCES_VERSION
        && $defaults['schema_version'] >= 5,
    'preference schema must include the direct-message in-app removal migration'
);
assert_notification_preferences( $defaults['email_frequency'] === 'immediate', 'new users must default to immediate activity email' );
assert_notification_preferences( $defaults['push_enabled'] === false, 'new users must default to push off' );
assert_notification_preferences( $defaults['in_app_enabled'] === true, 'new users must default to in-app on' );

$new_user = iarf_notification_normalize_preferences( [] );
assert_notification_preferences( $new_user['email_frequency'] === 'immediate', 'an account with no stored preferences must receive activity email immediately' );
assert_notification_preferences( $new_user['push_enabled'] === false && $new_user['in_app_enabled'] === true, 'new users must default to non-intrusive in-app alerts while leaving push off' );
assert_notification_preferences( $new_user['messages']['email_frequency'] === 'immediate', 'direct-message email must remain immediate by default' );
$GLOBALS['iarf_test_user_meta'][6][IARF_NOTIFICATION_PREFERENCES_META_KEY] = [];
assert_notification_preferences( iarf_notification_channel_is_enabled( 6, 'email' ) === true, 'default activity email must be enabled immediately' );
assert_notification_preferences( iarf_notification_channel_is_enabled( 6, 'email', 0, 'transactional' ) === true, 'default transactional/LMS reminder email must be enabled' );
assert_notification_preferences( iarf_notification_channel_is_enabled( 6, 'email', 0, 'message' ) === true, 'default direct-message email must be enabled independently' );

$legacy = iarf_notification_normalize_preferences( [
    'global_default' => 'daily',
    'messages_email_frequency' => 'none',
    'messages' => [ 'in_app_enabled' => true, 'push_enabled' => true ],
    'groups' => [ 12 => 'immediate' ],
] );
assert_notification_preferences( $legacy['email_frequency'] === 'daily', 'legacy email frequency must migrate' );
assert_notification_preferences( $legacy['push_enabled'] === true && $legacy['in_app_enabled'] === true, 'legacy enabled state must migrate to both real-time channels' );
assert_notification_preferences( $legacy['groups'][12]['email_frequency'] === 'immediate', 'legacy group scalar must migrate' );
assert_notification_preferences( $legacy['messages']['email_frequency'] === 'none', 'legacy message preference must migrate' );
assert_notification_preferences( $legacy['messages']['push_enabled'] === true, 'message push preference must survive migration' );
assert_notification_preferences( ! array_key_exists( 'in_app_enabled', $legacy['messages'] ), 'dead direct-message in-app state must disappear during normalization' );

$message_update = iarf_notification_apply_preferences_update( $legacy, [
    'messages' => [ 'in_app_enabled' => false, 'push_enabled' => false ],
] );
assert_notification_preferences( $message_update['messages']['push_enabled'] === false, 'message push preference must remain writable' );
assert_notification_preferences( ! array_key_exists( 'in_app_enabled', $message_update['messages'] ), 'old direct-message in-app writes must be ignored' );

$GLOBALS['iarf_test_user_meta'][9][IARF_NOTIFICATION_PREFERENCES_META_KEY] = [
    'schema_version' => 4,
    'messages' => [ 'email_frequency' => 'weekly', 'push_enabled' => true, 'in_app_enabled' => true ],
];
$migrated = iarf_notification_get_preferences( 9 );
assert_notification_preferences( ! array_key_exists( 'in_app_enabled', $migrated['messages'] ), 'batch-compatible read migration removes the retired message field' );
assert_notification_preferences( ! array_key_exists( 'in_app_enabled', $GLOBALS['iarf_test_user_meta'][9][IARF_NOTIFICATION_PREFERENCES_META_KEY]['messages'] ), 'read migration persists the canonical message schema' );

$course_preferences = iarf_notification_normalize_preferences( [
    'courses' => [
        12 => 'weekly',
        13 => 'all_posts',
        14 => 'unexpected-value',
        0 => 'daily',
    ],
] );
assert_notification_preferences( $course_preferences['courses'][12] === 'weekly', 'valid course digest cadence must survive normalization' );
assert_notification_preferences( $course_preferences['courses'][13] === 'all_posts', 'valid immediate course mode must survive normalization' );
assert_notification_preferences( $course_preferences['courses'][14] === 'none', 'unknown persisted course cadence must fail closed' );
assert_notification_preferences( ! isset( $course_preferences['courses'][0] ), 'invalid course identifiers must be removed' );
assert_notification_preferences( iarf_notification_get_course_frequency( $course_preferences, 99 ) === 'all_posts', 'missing course preference must retain the documented default' );
assert_notification_preferences( iarf_notification_get_course_frequency( [ 'courses' => [ 99 => 'broken' ] ], 99 ) === 'none', 'malformed explicit course preference must fail closed' );

$GLOBALS['iarf_test_user_meta'][7][IARF_NOTIFICATION_PREFERENCES_META_KEY] = [
    'email_frequency' => 'none',
    'push_enabled' => false,
    'in_app_enabled' => false,
    'groups' => [
        12 => [
            'email_frequency' => 'immediate',
            'push_enabled' => true,
            'in_app_enabled' => true,
        ],
    ],
];
$hard_off = iarf_notification_resolve_channel_preferences( 7, 12 );
assert_notification_preferences( $hard_off['email_frequency'] === 'none', 'global email off must not be re-enabled by a group' );
assert_notification_preferences( $hard_off['push_enabled'] === false, 'global push off must not be re-enabled by a group' );
assert_notification_preferences( $hard_off['in_app_enabled'] === false, 'global in-app off must not be re-enabled by a group' );

$GLOBALS['iarf_test_user_meta'][8][IARF_NOTIFICATION_PREFERENCES_META_KEY] = [
    'email_frequency' => 'immediate',
    'push_enabled' => true,
    'in_app_enabled' => true,
    'groups' => [
        12 => [
            'email_frequency' => 'weekly',
            'push_enabled' => false,
            'in_app_enabled' => null,
        ],
    ],
];
$group_override = iarf_notification_resolve_channel_preferences( 8, 12 );
assert_notification_preferences( $group_override['email_frequency'] === 'weekly', 'enabled email may be narrowed by a group cadence' );
assert_notification_preferences( $group_override['push_enabled'] === false, 'a group may turn an enabled push channel off' );
assert_notification_preferences( $group_override['in_app_enabled'] === true, 'null group override must inherit' );
assert_notification_preferences( iarf_notification_channel_is_enabled( 8, 'email', 12 ) === false, 'weekly email must not send immediately' );
assert_notification_preferences( iarf_notification_channel_is_enabled( 8, 'email', 12, 'transactional' ) === true, 'time-sensitive transactional email must send unless the channel is off' );
assert_notification_preferences( iarf_notification_channel_is_enabled( 8, 'email_digest', 12, 'activity', false, 'weekly' ) === true, 'weekly email must send in the weekly digest' );
assert_notification_preferences( iarf_notification_channel_is_enabled( 7, 'email', 12, 'transactional' ) === false, 'hard email off must also block transactional notifications' );
assert_notification_preferences( iarf_notification_channel_is_enabled( 7, 'email', 12, 'activity', true ) === true, 'Notify All must override user preferences' );

$updated = iarf_notification_apply_preferences_update( $GLOBALS['iarf_test_user_meta'][8][IARF_NOTIFICATION_PREFERENCES_META_KEY], [
    'groups' => [ 12 => [ 'in_app_enabled' => false ] ],
] );
assert_notification_preferences( $updated['groups'][12]['email_frequency'] === 'weekly', 'partial group update must preserve email cadence' );
assert_notification_preferences( $updated['groups'][12]['push_enabled'] === false, 'partial group update must preserve push setting' );
assert_notification_preferences( $updated['groups'][12]['in_app_enabled'] === false, 'partial group update must update the requested channel' );

$course_updated = iarf_notification_apply_preferences_update( $course_preferences, [
    'courses' => [ 12 => 'daily', 13 => 'invalid-client-value' ],
] );
assert_notification_preferences( $course_updated['courses'][12] === 'daily', 'course preference update must accept a valid digest cadence' );
assert_notification_preferences( $course_updated['courses'][13] === 'all_posts', 'invalid API course cadence must preserve the current safe value' );

$preferences_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/preferences.php' );
assert_notification_preferences( str_contains( $preferences_source, 'user_id > %d' ) && ! str_contains( $preferences_source, 'LIMIT %d OFFSET %d' ), 'preference migration must use deletion-safe keyset pagination' );
assert_notification_preferences( str_contains( $preferences_source, 'iarf_notification_retry_preferences_migration' ), 'preference migration query/write/scheduling failures must retry' );

echo "Notification preference test passed.\n";

$sharing_defaults = [ 'email_enabled' => true, 'in_app_enabled' => true, 'push_enabled' => true ];
assert_notification_preferences( $defaults['schema_version'] === 8 && $defaults['library_sharing'] === $sharing_defaults, 'schema v8 defaults include all Library sharing category switches' );
$sharing_old = iarf_notification_normalize_preferences( [ 'schema_version' => 6, 'email_frequency' => 'none', 'push_enabled' => false, 'in_app_enabled' => false ] );
assert_notification_preferences( $sharing_old['library_sharing'] === $sharing_defaults && $sharing_old['email_frequency'] === 'none' && ! $sharing_old['push_enabled'] && ! $sharing_old['in_app_enabled'], 'category migration preserves all disabled global ceilings' );
$sharing_partial = iarf_notification_apply_preferences_update( $sharing_old, [ 'library_sharing' => [ 'email_enabled' => false ] ] );
$sharing_partial = iarf_notification_apply_preferences_update( $sharing_partial, [ 'library_sharing' => [ 'push_enabled' => false ] ] );
assert_notification_preferences( $sharing_partial['library_sharing'] === [ 'email_enabled' => false, 'in_app_enabled' => true, 'push_enabled' => false ], 'partial updates preserve old/default omitted category fields' );
assert_notification_preferences( iarf_notification_preferences_for_api( $sharing_partial )['library_sharing'] === $sharing_partial['library_sharing'], 'API payload exposes normalized Library category' );
foreach ( [ null, [], new stdClass(), 'invalid', 2, 'inherit', '' ] as $invalid ) {
    $invalid_category = iarf_notification_normalize_preferences( [ 'library_sharing' => [ 'email_enabled' => $invalid, 'in_app_enabled' => $invalid, 'push_enabled' => $invalid ] ] );
    assert_notification_preferences( $invalid_category['library_sharing'] === [ 'email_enabled' => false, 'in_app_enabled' => false, 'push_enabled' => false ], 'malformed explicit category booleans fail closed' );
}
assert_notification_preferences( iarf_notification_normalize_preferences( [ 'library_sharing' => 'invalid' ] )['library_sharing'] === [ 'email_enabled' => false, 'in_app_enabled' => false, 'push_enabled' => false ], 'malformed entire persisted category fails closed' );
foreach ( [ 'immediate', 'daily', 'threedays', 'weekly' ] as $frequency ) {
    $GLOBALS['iarf_test_user_meta'][77][IARF_NOTIFICATION_PREFERENCES_META_KEY] = [ 'email_frequency' => $frequency, 'push_enabled' => true ];
    assert_notification_preferences( iarf_notification_library_sharing_channel_is_enabled( 77, 'email' ), 'direct private share email is immediate for every enabled global cadence' );
}
$GLOBALS['iarf_test_user_meta'][77][IARF_NOTIFICATION_PREFERENCES_META_KEY] = $sharing_old;
foreach ( [ 'email', 'in_app', 'push', 'unknown' ] as $channel ) {
    assert_notification_preferences( ! iarf_notification_library_sharing_channel_is_enabled( 77, $channel ), 'global off caps Library channel even when category defaults on' );
}
assert_notification_preferences( ! iarf_notification_library_sharing_channel_is_enabled( 0, 'email' ), 'anonymous recipient cannot enable Library email' );
echo "Library sharing preference assertions passed.\n";

$coursework_defaults = [ 'email_enabled' => true, 'in_app_enabled' => true, 'push_enabled' => false ];
assert_notification_preferences( $defaults['schema_version'] === 8 && $defaults['coursework'] === $coursework_defaults, 'schema v8 defaults include the Coursework switches with push off' );
$coursework_partial = iarf_notification_apply_preferences_update( $sharing_old, [ 'coursework' => [ 'email_enabled' => false ] ] );
$coursework_partial = iarf_notification_apply_preferences_update( $coursework_partial, [ 'coursework' => [ 'push_enabled' => true ] ] );
assert_notification_preferences( $coursework_partial['coursework'] === [ 'email_enabled' => false, 'in_app_enabled' => true, 'push_enabled' => true ], 'partial updates preserve omitted Coursework fields' );
assert_notification_preferences( iarf_notification_preferences_for_api( $coursework_partial )['coursework'] === $coursework_partial['coursework'], 'API payload exposes normalized Coursework category' );
foreach ( [ null, [], new stdClass(), 'invalid', 2, 'inherit', '' ] as $invalid ) {
    $invalid_coursework = iarf_notification_normalize_preferences( [ 'coursework' => [ 'email_enabled' => $invalid, 'in_app_enabled' => $invalid, 'push_enabled' => $invalid ] ] );
    assert_notification_preferences( $invalid_coursework['coursework'] === [ 'email_enabled' => false, 'in_app_enabled' => false, 'push_enabled' => false ], 'malformed explicit Coursework switches fail closed' );
}
assert_notification_preferences( iarf_notification_normalize_preferences( [ 'coursework' => 'invalid' ] )['coursework'] === [ 'email_enabled' => false, 'in_app_enabled' => false, 'push_enabled' => false ], 'malformed entire persisted Coursework category fails closed' );
$GLOBALS['iarf_test_user_meta'][78][IARF_NOTIFICATION_PREFERENCES_META_KEY] = [ 'email_frequency' => 'weekly', 'push_enabled' => true, 'in_app_enabled' => true ];
assert_notification_preferences( iarf_notification_coursework_channel_is_enabled( 78, 'email' ) && iarf_notification_coursework_channel_is_enabled( 78, 'in_app' ), 'Coursework email is immediate for an enabled global cadence and in-app defaults on' );
assert_notification_preferences( ! iarf_notification_coursework_channel_is_enabled( 78, 'push' ) && ! iarf_notification_coursework_channel_is_enabled( 78, 'unknown' ), 'Coursework push defaults off and unknown channels are refused' );
$coursework_ceiling = iarf_notification_apply_preferences_update( iarf_notification_default_preferences(), [
    'email_frequency' => 'none',
    'push_enabled' => false,
    'in_app_enabled' => false,
    'coursework' => [ 'email_enabled' => true, 'in_app_enabled' => true, 'push_enabled' => true ],
] );
$GLOBALS['iarf_test_user_meta'][79][IARF_NOTIFICATION_PREFERENCES_META_KEY] = $coursework_ceiling;
foreach ( [ 'email', 'in_app', 'push', 'unknown' ] as $channel ) {
    assert_notification_preferences( ! iarf_notification_coursework_channel_is_enabled( 79, $channel ), 'global off caps every Coursework channel even when the category is on' );
}
assert_notification_preferences( ! iarf_notification_coursework_channel_is_enabled( 0, 'email' ), 'anonymous recipient cannot enable Coursework email' );
$GLOBALS['iarf_test_user_meta'][80][IARF_NOTIFICATION_PREFERENCES_META_KEY] = [ 'email_frequency' => 'immediate', 'push_enabled' => true, 'in_app_enabled' => true, 'coursework' => [ 'email_enabled' => false, 'in_app_enabled' => false, 'push_enabled' => false ] ];
foreach ( [ 'email', 'in_app', 'push', 'unknown' ] as $channel ) {
    assert_notification_preferences( ! iarf_notification_coursework_channel_is_enabled( 80, $channel ), 'explicit Coursework switches off stop every channel' );
}
echo "Coursework preference assertions passed.\n";

$v7_stored = [
    'schema_version' => 7,
    'email_frequency' => 'weekly',
    'push_enabled' => true,
    'in_app_enabled' => false,
    'network_digest_frequency' => 'threedays',
    'comment_view_mode' => 'threaded',
    'messages' => [ 'email_frequency' => 'daily', 'push_enabled' => true ],
    'scheduling_poll_organizer' => [ 'email_enabled' => false, 'push_enabled' => true, 'in_app_enabled' => false ],
    'library_sharing' => [ 'email_enabled' => false, 'in_app_enabled' => true, 'push_enabled' => false ],
    'privacy' => [ 'show_message_text' => false, 'show_online' => true, 'read_receipts' => false ],
    'groups' => [ 20 => [ 'email_frequency' => 'daily', 'push_enabled' => true, 'in_app_enabled' => false ] ],
    'courses' => [ 42 => 'weekly' ],
];
$GLOBALS['iarf_test_user_meta'][81][IARF_NOTIFICATION_PREFERENCES_META_KEY] = $v7_stored;
$v7_migrated = iarf_notification_get_preferences( 81 );
assert_notification_preferences( $v7_migrated['schema_version'] === 8 && $v7_migrated['coursework'] === $coursework_defaults, 'a stored version 7 record receives the Coursework defaults and schema v8' );
foreach ( [ 'email_frequency', 'push_enabled', 'in_app_enabled', 'network_digest_frequency', 'comment_view_mode', 'messages', 'scheduling_poll_organizer', 'library_sharing', 'privacy' ] as $field ) {
    assert_notification_preferences( $v7_migrated[ $field ] === $v7_stored[ $field ], "version 7 migration keeps {$field}" );
}
assert_notification_preferences( $v7_migrated['groups'] === $v7_stored['groups'] && $v7_migrated['courses'] === $v7_stored['courses'], 'version 7 migration keeps group and course overrides' );
assert_notification_preferences( $GLOBALS['iarf_test_user_meta'][81][IARF_NOTIFICATION_PREFERENCES_META_KEY]['schema_version'] === 8 && $GLOBALS['iarf_test_user_meta'][81][IARF_NOTIFICATION_PREFERENCES_META_KEY]['coursework'] === $coursework_defaults, 'the version 7 migration is persisted' );
echo "Coursework version 7 migration assertions passed.\n";

$privacy_defaults = [ 'show_message_text' => true, 'show_online' => true, 'read_receipts' => true ];
assert_notification_preferences( $defaults['privacy'] === $privacy_defaults, 'privacy switches default to on, so existing behaviour stays the same' );
assert_notification_preferences( $defaults['schema_version'] === 8, 'privacy switches are stored inside the current schema record without a version bump' );
assert_notification_preferences( iarf_member_shows_message_text( 601 ) && iarf_member_shows_online( 601 ) && iarf_member_sends_read_receipts( 601 ), 'a member with no record gets every privacy switch on' );
assert_notification_preferences( ! iarf_member_shows_message_text( 0 ) && ! iarf_member_shows_online( 0 ) && ! iarf_member_sends_read_receipts( 0 ), 'an anonymous or unknown member gets the protective answer for every switch' );

$GLOBALS['iarf_test_user_meta'][602][IARF_NOTIFICATION_PREFERENCES_META_KEY] = [ 'schema_version' => 8, 'privacy' => [ 'show_online' => false ] ];
assert_notification_preferences( iarf_notification_get_preferences( 602 )['privacy'] === [ 'show_message_text' => true, 'show_online' => false, 'read_receipts' => true ], 'a stored switch that is off stays off and omitted switches keep their default' );
assert_notification_preferences( ! iarf_member_shows_online( 602 ) && iarf_member_shows_message_text( 602 ), 'the helpers read the stored switch' );

foreach ( [ null, [], new stdClass(), 'invalid', 2, 'inherit', '' ] as $invalid ) {
    $malformed = iarf_notification_normalize_preferences( [ 'privacy' => [ 'show_message_text' => $invalid, 'show_online' => $invalid, 'read_receipts' => $invalid ] ] );
    assert_notification_preferences( $malformed['privacy'] === [ 'show_message_text' => false, 'show_online' => false, 'read_receipts' => false ], 'malformed explicit privacy values count as off' );
}
assert_notification_preferences( iarf_notification_normalize_preferences( [ 'privacy' => 'invalid' ] )['privacy'] === [ 'show_message_text' => false, 'show_online' => false, 'read_receipts' => false ], 'a malformed privacy record counts as off' );
assert_notification_preferences( iarf_notification_normalize_preferences( [ 'privacy' => [ 'read_receipts' => '0' ] ] )['privacy']['read_receipts'] === false, 'an explicit string 0 turns a privacy switch off' );

$privacy_prefs = iarf_notification_apply_preferences_update( iarf_notification_normalize_preferences( [] ), [ 'privacy' => [ 'show_online' => false ] ] );
assert_notification_preferences( $privacy_prefs['privacy'] === [ 'show_message_text' => true, 'show_online' => false, 'read_receipts' => true ], 'a partial privacy update changes only the switch it names' );
$privacy_prefs = iarf_notification_apply_preferences_update( $privacy_prefs, [ 'privacy' => [ 'read_receipts' => false ] ] );
assert_notification_preferences( $privacy_prefs['privacy'] === [ 'show_message_text' => true, 'show_online' => false, 'read_receipts' => false ], 'a later partial update keeps the earlier switch' );
$privacy_prefs = iarf_notification_apply_preferences_update( $privacy_prefs, [ 'privacy' => [ 'show_message_text' => 'maybe' ] ] );
assert_notification_preferences( $privacy_prefs['privacy']['show_message_text'] === false, 'an invalid privacy update counts as off' );
assert_notification_preferences( iarf_notification_preferences_for_api( $privacy_prefs )['privacy'] === $privacy_prefs['privacy'], 'the API payload exposes the privacy switches' );

$stored_before = [ 'schema_version' => 8, 'email_frequency' => 'immediate', 'push_enabled' => false ];
$GLOBALS['iarf_test_user_meta'][603][IARF_NOTIFICATION_PREFERENCES_META_KEY] = $stored_before;
iarf_notification_get_preferences( 603 );
assert_notification_preferences( $GLOBALS['iarf_test_user_meta'][603][IARF_NOTIFICATION_PREFERENCES_META_KEY] === $stored_before, 'reading a current record on a page load does not rewrite it' );

// Something a member asked for by name passes a digest and a silenced group, and stops at what is off for the whole site.
$GLOBALS['iarf_test_user_meta'][604][IARF_NOTIFICATION_PREFERENCES_META_KEY] = [ 'schema_version' => 8, 'email_frequency' => 'weekly', 'push_enabled' => false, 'in_app_enabled' => true, 'groups' => [ 20 => [ 'email_frequency' => 'none', 'in_app_enabled' => false ] ] ];
assert_notification_preferences( iarf_notification_channel_is_allowed( 604, 'email' ) && iarf_notification_channel_is_allowed( 604, 'in_app' ), 'a digest and a silenced group do not close a channel' );
assert_notification_preferences( ! iarf_notification_channel_is_allowed( 604, 'push' ) && ! iarf_notification_channel_is_allowed( 604, 'pigeon' ), 'a switch for the whole site does, and so does a channel nobody knows' );
$GLOBALS['iarf_test_user_meta'][605][IARF_NOTIFICATION_PREFERENCES_META_KEY] = [ 'schema_version' => 8, 'email_frequency' => 'none' ];
assert_notification_preferences( ! iarf_notification_channel_is_allowed( 605, 'email' ), 'no mail at all means no mail' );

echo "Notification privacy switch assertions passed.\n";
