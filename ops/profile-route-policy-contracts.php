<?php
declare( strict_types = 1 );

/**
 * Return reviewed semantic policy fields for the exact profile/identity REST registrations.
 *
 * The runtime registration remains authoritative for route identity and schema arguments. This
 * helper supplies only reviewed classification fields and deliberately refuses partial matches.
 */
function iarf_profile_route_policy_contract( array $route ): ?array {
	if ( ( $route['namespace'] ?? null ) !== 'iarf/v1' ) {
		return null;
	}

	$methods = $route['methods'] ?? null;
	if (
		! is_array( $methods )
		|| count( $methods ) !== 1
		|| ! is_string( $methods[0] ?? null )
		|| ! is_string( $route['path'] ?? null )
		|| ! is_string( $route['callback'] ?? null )
		|| ! is_string( $route['permission_callback'] ?? null )
	) {
		return null;
	}

	static $semantics = [
		'administrator_read' => [
			'permission_model' => 'capability',
			'auth_class' => 'role_capability',
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'action' => 'view',
			'data_class' => 'administrator',
			'projection' => 'generic_collection.administrator',
			'cache_policy' => 'no-store',
			'rate_policy' => 'administrator-read',
			'idempotency' => 'safe',
			'classification_rule' => 'administrator-capability',
			'public_mutation' => false,
			'required_capability' => 'manage_options',
			'service_scope' => null,
		],
		'administrator_write' => [
			'permission_model' => 'capability',
			'auth_class' => 'role_capability',
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'action' => 'edit',
			'data_class' => 'administrator',
			'projection' => 'generic_collection.administrator',
			'cache_policy' => 'no-store',
			'rate_policy' => 'administrator-write',
			'idempotency' => 'revision-guarded',
			'classification_rule' => 'administrator-capability',
			'public_mutation' => false,
			'required_capability' => 'manage_options',
			'service_scope' => null,
		],
		'google_status' => [
			'permission_model' => 'public',
			'auth_class' => 'public',
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'action' => 'view',
			'data_class' => 'public',
			'projection' => 'generic_collection.public',
			'cache_policy' => 'no-store',
			'rate_policy' => 'public-read',
			'idempotency' => 'safe',
			'classification_rule' => 'explicit-public-permission',
			'public_mutation' => false,
			'required_capability' => null,
			'service_scope' => null,
		],
		'google_browser_flow' => [
			'permission_model' => 'public',
			'auth_class' => 'public',
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'action' => 'create',
			'data_class' => 'private',
			'projection' => 'identity_browser.private',
			'cache_policy' => 'no-store',
			'rate_policy' => 'public-write',
			'idempotency' => 'browser-token-cas',
			'classification_rule' => 'explicit-public-permission',
			'public_mutation' => true,
			'required_capability' => null,
			'service_scope' => null,
		],
		'completion_read' => [
			'permission_model' => 'self',
			'auth_class' => 'self',
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'current_actor', 'scope' => '' ],
			'action' => 'view',
			'data_class' => 'private',
			'projection' => 'identity_browser.private',
			'cache_policy' => 'no-store',
			'rate_policy' => 'self-read',
			'idempotency' => 'safe',
			'classification_rule' => 'current-actor-resource',
			'public_mutation' => false,
			'required_capability' => null,
			'service_scope' => null,
		],
		'completion_write' => [
			'permission_model' => 'self',
			'auth_class' => 'self',
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'current_actor', 'scope' => '' ],
			'action' => 'edit',
			'data_class' => 'private',
			'projection' => 'identity_browser.private',
			'cache_policy' => 'no-store',
			'rate_policy' => 'self-write',
			'idempotency' => 'revision-guarded',
			'classification_rule' => 'current-actor-resource',
			'public_mutation' => false,
			'required_capability' => null,
			'service_scope' => null,
		],
		'profile_cover_picture_upload' => [
			'permission_model' => 'approved_account',
			'auth_class' => 'approved_member',
			'resource' => [ 'type' => 'member', 'resolver' => 'member:id', 'scope' => '' ],
			'action' => 'create',
			'data_class' => 'member',
			'projection' => 'member.member',
			'cache_policy' => 'no-store',
			'rate_policy' => 'bounded-upload',
			'idempotency' => 'not-declared',
			'classification_rule' => 'profile-cover-picture-upload',
			'public_mutation' => false,
			'required_capability' => null,
			'service_scope' => null,
		],
	];

	static $tuples = [
		'iarf/v1|GET|/iarf/v1/admin/registration-integrations|IARF_Profile_Manager_Controller::read_registration_integrations|IARF_Profile_Manager_Controller::authorize_admin' => 'administrator_read',
		'iarf/v1|POST|/iarf/v1/admin/registration-integrations/preview|IARF_Profile_Manager_Controller::preview_registration_integrations|IARF_Profile_Manager_Controller::authorize_admin' => 'administrator_read',
		'iarf/v1|PUT|/iarf/v1/admin/registration-integrations|IARF_Profile_Manager_Controller::save_registration_integrations|IARF_Profile_Manager_Controller::authorize_admin' => 'administrator_write',
		'iarf/v1|GET|/iarf/v1/admin/registration-policy|Closure|IARF_Registration_Settings_Controller::authorize' => 'administrator_read',
		'iarf/v1|PUT|/iarf/v1/admin/registration-policy|Closure|IARF_Registration_Settings_Controller::authorize' => 'administrator_write',
		'iarf/v1|GET|/iarf/v1/admin/google-identity|Closure|IARF_Registration_Settings_Controller::authorize' => 'administrator_read',
		'iarf/v1|PUT|/iarf/v1/admin/google-identity|Closure|IARF_Registration_Settings_Controller::authorize' => 'administrator_write',
		'iarf/v1|GET|/iarf/v1/identity/google/status|IARF_Google_Identity_Controller::status|__return_true' => 'google_status',
		'iarf/v1|GET|/iarf/v1/identity/google/start|IARF_Google_Identity_Controller::start|__return_true' => 'google_browser_flow',
		'iarf/v1|GET|/iarf/v1/identity/google/callback|IARF_Google_Identity_Controller::callback|__return_true' => 'google_browser_flow',
		'iarf/v1|GET|/iarf/v1/identity/google/session|IARF_Google_Identity_Controller::session|__return_true' => 'google_browser_flow',
		'iarf/v1|GET|/iarf/v1/identity/google/verify-email|IARF_Google_Identity_Controller::verify_email|__return_true' => 'google_browser_flow',
		'iarf/v1|POST|/iarf/v1/identity/google/enroll|IARF_Google_Identity_Controller::enroll|__return_true' => 'google_browser_flow',
		'iarf/v1|POST|/iarf/v1/identity/google/complete|IARF_Google_Identity_Controller::complete|__return_true' => 'google_browser_flow',
		'iarf/v1|POST|/iarf/v1/identity/google/send-email|IARF_Google_Identity_Controller::send_email|__return_true' => 'google_browser_flow',
		'iarf/v1|POST|/iarf/v1/identity/google/link|IARF_Google_Identity_Controller::link|__return_true' => 'google_browser_flow',
		'iarf/v1|POST|/iarf/v1/identity/google/unlink|IARF_Google_Identity_Controller::unlink|__return_true' => 'google_browser_flow',
		'iarf/v1|GET|/iarf/v1/profile-completion|IARF_Profile_Completion_Controller::read|IARF_Profile_Completion_Controller::authorize' => 'completion_read',
		'iarf/v1|POST|/iarf/v1/profile-completion|IARF_Profile_Completion_Controller::complete|IARF_Profile_Completion_Controller::authorize' => 'completion_write',
		'iarf/v1|POST|/iarf/v1/members/(?P<id>\d+)/cover/picture|IARF_Profile_Cover_Controller::upload_picture|IARF_Profile_Cover_Controller::is_owner' => 'profile_cover_picture_upload',
	];

	$tuple = $route['namespace']
		. '|' . $methods[0]
		. '|' . $route['path']
		. '|' . $route['callback']
		. '|' . $route['permission_callback'];
	$semantic_key = $tuples[ $tuple ] ?? null;
	return is_string( $semantic_key ) ? $semantics[ $semantic_key ] : null;
}
