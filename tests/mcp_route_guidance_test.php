<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

class IARF_Meetings_Service {}
class IARF_Group_Service {}
class IARF_Member_Service {}
class IARF_Activity_Service {}
class IARF_System_Service {}
class IARF_Messaging_Service {}

$GLOBALS['iarf_route_guidance_routes'] = [];

function register_rest_route( $namespace, $route, $definition ) {
    $GLOBALS['iarf_route_guidance_routes'][] = compact( 'namespace', 'route', 'definition' );
}
function register_rest_field( ...$args ) {}
// The sign-up route lists the site's languages: an English site that names no others.
function get_option( $name, $default = false ) { return $default; }
function get_locale() { return 'en_US'; }
function apply_filters( $hook, $value, ...$args ) { return $value; }

function assert_route_guidance( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "MCP route guidance test failed: {$message}\n" );
        exit( 1 );
    }
}

function route_endpoint( $route, $method ) {
    foreach ( $GLOBALS['iarf_route_guidance_routes'] as $registration ) {
        if ( $registration['namespace'] !== 'iarf/v1' || $registration['route'] !== $route ) continue;
        $definition = $registration['definition'];
        $endpoints = isset( $definition['methods'] ) ? [ $definition ] : $definition;
        foreach ( $endpoints as $endpoint ) {
            $methods = is_array( $endpoint['methods'] ?? null ) ? $endpoint['methods'] : [ $endpoint['methods'] ?? '' ];
            if ( in_array( $method, $methods, true ) ) return $endpoint;
        }
    }
    return null;
}

$root = dirname( __DIR__ );
require $root . '/wp-content/plugins/iarf-network/inc/api/class-meetings-controller.php';
require $root . '/wp-content/plugins/iarf-network/inc/api/class-group-controller.php';
require $root . '/wp-content/plugins/iarf-network/inc/api/class-member-controller.php';
require $root . '/wp-content/plugins/iarf-network/inc/class-activity-write-contract.php';
require $root . '/wp-content/plugins/iarf-network/inc/api/class-activity-controller.php';
require $root . '/wp-content/plugins/iarf-network/inc/api/class-system-controller.php';
require $root . '/wp-content/plugins/iarf-network/inc/api/class-messaging-controller.php';
require $root . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-stream-registry.php';
require $root . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-admin-controller.php';
require $root . '/wp-content/plugins/iarf-network/inc/api/class-profile-manager-controller.php';

( new IARF_Meetings_Controller( new IARF_Meetings_Service() ) )->register_routes();
( new IARF_Group_Controller( new IARF_Group_Service() ) )->register_routes();
( new IARF_Member_Controller( new IARF_Member_Service() ) )->register_routes();
( new IARF_Activity_Controller( new IARF_Activity_Service() ) )->register_routes();
( new IARF_System_Controller( new IARF_System_Service() ) )->register_routes();
( new IARF_Messaging_Controller( new IARF_Messaging_Service() ) )->register_routes();

$message_send = route_endpoint( '/messages', 'POST' );
assert_route_guidance( [ 'message', 'id', 'recipients', 'attachment_id', 'idempotency_key' ] === array_keys( $message_send['args'] ), 'message discovery does not expose the complete canonical send contract' );
assert_route_guidance( strpos( $message_send['args']['id']['description'], 'thread_id as body.id' ) !== false, 'message discovery confuses read and send conversation fields' );
assert_route_guidance( $message_send['args']['recipients']['items']['minimum'] === 1, 'message recipient schema permits nonpositive user IDs' );
assert_route_guidance( strpos( $message_send['iarf_mcp']['idempotency'], 'body.idempotency_key' ) !== false, 'message MCP retry guidance omitted the usable body key' );
$message_history = route_endpoint( '/messages/thread/(?P<id>\d+)', 'GET' );
assert_route_guidance( $message_history['args']['before_id']['minimum'] === 0, 'message history rejects the existing latest-page zero cursor' );
IARF_Email_Admin_Controller::register_routes();
( new IARF_Profile_Manager_Controller() )->register_routes();

$profile_create = route_endpoint( '/admin/profile-fields', 'POST' );
assert_route_guidance( is_array( $profile_create ) && [ 'definition', 'policy', 'semantic_role', 'configuration_revision', 'native_signature' ] === array_keys( $profile_create['args'] ?? [] ), 'profile field create schema is missing its closed request envelope' );
assert_route_guidance( [ 'group_id', 'native_type', 'name', 'description', 'order', 'choices' ] === array_keys( $profile_create['args']['definition']['properties'] ?? [] ), 'profile field create definition schema drifted from Native field creation' );
assert_route_guidance( true === ( $profile_create['args']['definition']['mcp_required'] ?? false ) && is_callable( $profile_create['args']['definition']['validate_callback'] ?? null ), 'profile field discovery requirements unexpectedly enable REST pre-validation' );
$profile_update = route_endpoint( '/admin/profile-fields/(?P<field_key>[a-z][a-z0-9_.-]{1,127})', 'PUT' );
assert_route_guidance( is_array( $profile_update ) && [ 'definition', 'policy', 'semantic_role', 'configuration_revision', 'native_signature', 'impact_token' ] === array_keys( $profile_update['args'] ?? [] ), 'profile field update schema is missing its guarded request envelope' );
assert_route_guidance( isset( $profile_update['args']['definition']['anyOf'] ) && [ 'name', 'description', 'native_required', 'order', 'choices', 'visibility', 'member_types' ] === array_keys( $profile_update['args']['definition']['anyOf'][0]['properties'] ?? [] ), 'profile update schema omitted nullable definition or its exact supported keys' );
$profile_preview = route_endpoint( '/admin/profile-fields/(?P<field_key>[a-z][a-z0-9_.-]{1,127})/preview', 'POST' );
assert_route_guidance( isset( $profile_preview['args']['definition']['anyOf'] ), 'profile field preview discovery omitted its nullable update-definition schema' );
$form_preview = route_endpoint( '/admin/registration-form/preview', 'POST' );
$form_test = route_endpoint( '/admin/registration-form/test', 'POST' );
$form_operations = route_endpoint( '/admin/registration-form/operations', 'PATCH' );
$form_operations_preview = route_endpoint( '/admin/registration-form/operations/preview', 'POST' );
$form_draft = route_endpoint( '/admin/registration-form/draft', 'PUT' );
assert_route_guidance( [ 'composition', 'configuration_revision', 'native_signature' ] === array_keys( $form_preview['args'] ?? [] ), 'registration-form preview schema is missing its composition envelope' );
assert_route_guidance( [ 'composition', 'answers', 'configuration_revision', 'native_signature' ] === array_keys( $form_test['args'] ?? [] ), 'registration-form test schema is missing bounded answers and revision guards' );
assert_route_guidance( 32 === ( $form_operations['args']['operations']['maxItems'] ?? null ), 'registration-form operations schema is not bounded' );
assert_route_guidance( [ 'operations', 'configuration_revision', 'native_signature' ] === array_keys( $form_operations_preview['args'] ?? [] ) && 32 === ( $form_operations_preview['args']['operations']['maxItems'] ?? null ), 'registration-form operation preview does not share the bounded operation envelope' );
assert_route_guidance( [ 1, 2 ] === ( $form_draft['args']['composition']['properties']['schema_version']['enum'] ?? [] ), 'registration-form draft schema omitted its supported versioned composition contract' );
assert_route_guidance( array_key_exists( 'sanitize_callback', $form_draft['args']['composition'] ) && null === $form_draft['args']['composition']['sanitize_callback'], 'registration-form draft schema can coerce or strip request data before controller guards' );
$integrations_preview = route_endpoint( '/admin/registration-integrations/preview', 'POST' );
$integrations_save = route_endpoint( '/admin/registration-integrations', 'PUT' );
assert_route_guidance( [ 'integrations', 'configuration_revision', 'native_signature' ] === array_keys( $integrations_preview['args'] ?? [] ), 'integration preview schema is missing its exact revision-guarded envelope' );
assert_route_guidance( [ 'integrations', 'configuration_revision', 'native_signature', 'impact_token' ] === array_keys( $integrations_save['args'] ?? [] ), 'integration save schema is missing its closed CAS envelope' );

$activity_create = route_endpoint( '/activity', 'POST' );
assert_route_guidance( is_array( $activity_create ), 'activity create route is missing' );
assert_route_guidance( strpos( $activity_create['args']['content']['description'] ?? '', 'Semantic rich HTML' ) !== false, 'activity content schema omitted rich HTML contract' );
assert_route_guidance( strpos( $activity_create['iarf_mcp']['rich_content'] ?? '', 'iarf://editorial/rich-content-guidance' ) !== false, 'activity discovery omitted rich-content resource' );
assert_route_guidance( isset( $activity_create['args']['group_id'] ), 'activity create discovery omitted canonical group_id' );
assert_route_guidance( isset( $activity_create['args']['title'] ), 'activity create discovery omitted the dedicated title' );
assert_route_guidance( isset( $activity_create['args']['theme'] ), 'activity create discovery omitted theme control' );
assert_route_guidance( isset( $activity_create['args']['notification_mode'] ), 'activity create discovery omitted notification_mode' );
assert_route_guidance( isset( $activity_create['args']['idempotency_key'] ), 'activity create discovery omitted idempotency_key' );
assert_route_guidance( isset( $activity_create['args']['dry_run'] ), 'activity create discovery omitted dry_run' );
assert_route_guidance( ( $activity_create['iarf_mcp']['strict_fields'] ?? false ) === true, 'activity create is not documented as strict' );
assert_route_guidance( strpos( $activity_create['iarf_mcp']['targeting'] ?? '', 'group_id' ) !== false, 'activity targeting guidance omitted group_id' );
assert_route_guidance( strpos( $activity_create['iarf_mcp']['preview'] ?? '', 'dry_run=true' ) !== false, 'activity preview workflow is missing' );
assert_route_guidance( strpos( $activity_create['iarf_mcp']['response_contract'] ?? '', 'group ID/name/slug' ) !== false, 'activity rich response contract is missing' );

$activity_move = route_endpoint( '/activity/(?P<id>\d+)/move', 'POST' );
assert_route_guidance( isset( $activity_move['args']['topic'] ), 'activity move discovery omitted its topic argument' );
assert_route_guidance( strpos( $activity_move['iarf_mcp']['summary'] ?? '', 'never transfers' ) !== false, 'activity move guidance does not rule out cross-group moves' );

$activity_theme_change = route_endpoint( '/activity/(?P<id>\d+)/change-theme', 'POST' );
assert_route_guidance( ( $activity_theme_change['args']['theme']['required'] ?? false ) === true, 'activity theme-change schema is incomplete' );
assert_route_guidance( strpos( $activity_theme_change['args']['theme']['description'] ?? '', 'Exact slug' ) !== false, 'activity theme change does not require configured slugs' );

$group_topic_theme_change = route_endpoint( '/groups/(?P<id>\d+)/topics/move-theme', 'POST' );
assert_route_guidance( isset( $group_topic_theme_change['args']['topic'], $group_topic_theme_change['args']['theme'] ), 'group topic theme assignment schema is incomplete' );
assert_route_guidance( strpos( $group_topic_theme_change['iarf_mcp']['targeting'] ?? '', 'does not move content between groups' ) !== false, 'group topic theme assignment is confused with group movement' );

$current_actor = route_endpoint( '/me', 'GET' );
assert_route_guidance( is_array( $current_actor ), 'current-actor route is missing' );
assert_route_guidance( strpos( $current_actor['iarf_mcp']['summary'] ?? '', 'authenticated actor' ) !== false, 'current-actor discovery guidance is missing' );
assert_route_guidance( strpos( $current_actor['iarf_mcp']['response_contract'] ?? '', 'MCP gateway/action scope' ) !== false, 'current-actor response contract omits MCP scope' );

$global_theme_read = route_endpoint( '/admin/settings/global', 'GET' );
assert_route_guidance( strpos( $global_theme_read['iarf_mcp']['summary'] ?? '', 'activity themes' ) !== false, 'global theme discovery guidance is missing' );
$global_theme_write = route_endpoint( '/admin/settings/global', 'POST' );
assert_route_guidance( isset( $global_theme_write['args']['forum_themes']['items']['properties']['description'] ), 'global theme administration schema is incomplete' );
assert_route_guidance( ( $global_theme_write['args']['forum_themes']['items']['required'] ?? [] ) === [ 'slug', 'label' ], 'global theme schema omitted required identity fields' );
assert_route_guidance( in_array( 'forum_themes', $global_theme_write['iarf_mcp']['replacement_fields'] ?? [], true ), 'global theme replacement semantics are missing' );

$meeting_create = route_endpoint( '/groups/(?P<id>\d+)/meetings', 'POST' );
assert_route_guidance( is_array( $meeting_create ), 'meeting create route is missing' );
assert_route_guidance( isset( $meeting_create['args']['poll']['properties']['poll_options']['items']['pattern'] ), 'meeting poll option schema is missing' );
assert_route_guidance( strpos( $meeting_create['iarf_mcp']['summary'] ?? '', 'meeting-owned scheduling poll' ) !== false, 'meeting poll workflow guidance is missing' );
assert_route_guidance( strpos( $meeting_create['iarf_mcp']['side_effects'] ?? '', 'member notifications' ) !== false, 'meeting creation side effects are incomplete' );

$artifact_create = route_endpoint( '/groups/(?P<id>\d+)/meetings/(?P<meeting_id>\d+)/artifacts', 'POST' );
assert_route_guidance( isset( $artifact_create['args']['link_existing'] ), 'in-place Drive link argument is missing' );
assert_route_guidance( strpos( $artifact_create['args']['link_existing']['description'] ?? '', 'without copying' ) !== false, 'in-place Drive link semantics are unclear' );
assert_route_guidance( strpos( $artifact_create['iarf_mcp']['summary'] ?? '', 'needs no meeting Drive folder' ) !== false, 'Drive link folder independence is undocumented' );

$settings_update = route_endpoint( '/groups/(?P<id>\d+)/settings', 'POST' );
assert_route_guidance( isset( $settings_update['args']['features']['properties']['meetings'] ), 'group feature settings schema is incomplete' );
assert_route_guidance( ( $settings_update['args']['forum_themes']['items']['required'] ?? [] ) === [ 'slug', 'label' ], 'group theme schema omitted required identity fields' );
assert_route_guidance( ( $settings_update['args']['forum_themes']['items']['additionalProperties'] ?? true ) === false, 'group theme schema accepts undocumented fields' );
assert_route_guidance( ( $settings_update['iarf_mcp']['semantics'] ?? '' ) === 'merge', 'group settings partial-update semantics are missing' );
assert_route_guidance( in_array( 'forum_themes', $settings_update['iarf_mcp']['replacement_fields'] ?? [], true ), 'group settings replacement field is missing' );

$notifications_update = route_endpoint( '/members/me/notifications', 'POST' );
assert_route_guidance( isset( $notifications_update['args']['groups']['additionalProperties']['properties']['email_frequency'] ), 'per-group notification schema is missing' );
assert_route_guidance( strpos( $notifications_update['iarf_mcp']['summary'] ?? '', 'credential owner' ) !== false, 'current-actor notification scope is unclear' );
assert_route_guidance( ( $notifications_update['iarf_mcp']['semantics'] ?? '' ) === 'merge', 'notification partial-update semantics are missing' );

$group_page_preview = route_endpoint( '/groups/(?P<id>\d+)/pages/preview', 'POST' );
assert_route_guidance( is_array( $group_page_preview ), 'group-page preview route is missing' );
assert_route_guidance( strpos( $group_page_preview['args']['content']['description'] ?? '', 'iarf_mermaid' ) !== false, 'group-page preview schema omitted Mermaid authoring' );
assert_route_guidance( ( $group_page_preview['iarf_mcp']['dry_run'] ?? false ) === true, 'group-page preview is not declared non-mutating' );

$group_page_update = route_endpoint( '/group-pages/(?P<id>\d+)', 'POST' );
assert_route_guidance( is_array( $group_page_update ), 'group-page update route is missing' );
assert_route_guidance( ( $group_page_update['args']['expected_revision']['required'] ?? false ) === true, 'group-page update omitted required revision guard' );
assert_route_guidance( strpos( $group_page_update['iarf_mcp']['summary'] ?? '', 'mermaid-guidance' ) !== false, 'group-page update omitted Mermaid resource guidance' );
assert_route_guidance( in_array( 'content', $group_page_update['iarf_mcp']['replacement_fields'] ?? [], true ), 'group-page content replacement semantics are missing' );

$email_settings_post = route_endpoint( '/admin/email/settings', 'POST' );
$email_settings_patch = route_endpoint( '/admin/email/settings', 'PATCH' );
$email_settings_get = route_endpoint( '/admin/email/settings', 'GET' );
$email_status_get = route_endpoint( '/admin/email/status', 'GET' );
$email_suppressions_get = route_endpoint( '/admin/email/suppressions', 'GET' );
$email_test_post = route_endpoint( '/admin/email/test', 'POST' );
foreach ( [ $email_settings_post, $email_settings_patch, $email_settings_get, $email_status_get, $email_suppressions_get, $email_test_post ] as $endpoint ) assert_route_guidance( is_array( $endpoint ), 'email admin route is missing from native REST discovery' );
assert_route_guidance( array_keys( $email_settings_post['args'] ?? [] ) === [ 'expected_revision', 'schema_version', 'brand', 'identities', 'streams' ], 'email settings POST schema omitted or exposed an unexpected top-level field' );
assert_route_guidance( ( $email_settings_post['args']['expected_revision']['required'] ?? true ) === false && ( $email_settings_post['args']['expected_revision']['type'] ?? '' ) === 'string', 'email settings revision guard is optional request control' );
assert_route_guidance( ! isset( $email_settings_post['args']['revision'] ), 'email settings schema exposes readonly revision as writable content' );
assert_route_guidance( ! isset( $email_settings_post['args']['locks'] ), 'email settings schema exposes diagnostic locks as writable' );
assert_route_guidance( ( $email_settings_post['args']['schema_version']['enum'] ?? [] ) === [ 1 ], 'email settings schema version enum is missing' );
assert_route_guidance( isset( $email_settings_post['args']['brand']['properties']['preference_center_url'] ), 'email brand schema omitted preference center URL' );
assert_route_guidance( isset( $email_settings_post['args']['identities']['properties']['newsletter']['properties']['list_id'] ), 'email identity schema omitted newsletter List-ID' );
assert_route_guidance( count( $email_settings_post['args']['streams']['properties'] ?? [] ) === count( IARF_Email_Stream_Registry::keys() ), 'email stream schema does not follow the registry' );
assert_route_guidance( ( $email_settings_patch['args']['brand']['required'] ?? false ) === false && ( $email_settings_patch['args']['streams']['required'] ?? false ) === false, 'email PATCH schema does not permit partial nested updates' );
assert_route_guidance( ( $email_settings_post['iarf_mcp']['semantics'] ?? '' ) === 'replace', 'email settings POST is not documented as complete replacement' );
assert_route_guidance( ( $email_settings_post['iarf_mcp']['replacement_fields'] ?? [] ) === [ 'schema_version', 'brand', 'identities', 'streams' ], 'email settings POST replacement fields are incomplete' );
assert_route_guidance( strpos( $email_settings_post['iarf_mcp']['strict_fields'] ?? '', 'never submit locks' ) !== false, 'email settings POST does not document the read-only locks boundary' );
assert_route_guidance( ( $email_settings_patch['iarf_mcp']['semantics'] ?? '' ) === 'merge' && ( $email_settings_patch['iarf_mcp']['patch_supported'] ?? false ) === true, 'email settings PATCH merge semantics are missing' );
assert_route_guidance( stripos( $email_test_post['iarf_mcp']['idempotency'] ?? '', 'non-idempotent' ) !== false, 'email test send non-idempotency is missing' );
assert_route_guidance( strpos( $email_test_post['iarf_mcp']['targeting'] ?? '', 'authenticated administrator' ) !== false, 'email test send recipient targeting is missing' );
assert_route_guidance( strpos( $email_suppressions_get['iarf_mcp']['response_contract'] ?? '', 'recipient hashes' ) !== false, 'email suppression response contract is not aggregate-only' );
assert_route_guidance( strpos( $email_status_get['iarf_mcp']['response_contract'] ?? '', 'provider event IDs' ) !== false, 'email status response contract omits provider-event redaction' );

echo "MCP route guidance test passed.\n";
