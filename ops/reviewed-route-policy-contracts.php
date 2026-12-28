<?php
declare( strict_types = 1 );

/**
 * Reviewed policy for REST registrations whose classification was decided in the inventory itself.
 *
 * Each decision below was reviewed and committed to config/route-policy-inventory.json straight
 * away (the git history of that file names it), which left the generic rules in
 * build-route-policy-inventory.php unable to reproduce it. A rebuild from dev therefore moved
 * about a hundred reviewed routes back to the approved-member default.
 *
 * The helper matches the exact namespace, method, path, callback and permission callback and
 * supplies only classification fields; route identity and request arguments still come from the
 * runtime registration. A route whose tuple changes falls through to the generic rules and the
 * coverage and equality tests ask for its review again. `tests/route_policy_builder_parity_test.php`
 * holds the builder's output over the committed inventory.
 */

/**
 * Return the reviewed classification of one course-management route of the LMS.
 *
 * Course managers and editors reach these through the course relationship. The scope names what
 * the controller's check_edit_permission-style callbacks require; the method sets the rate policy.
 *
 * @param string $method      The registered HTTP method.
 * @param string $action      The reviewed policy action.
 * @param string $idempotency The reviewed idempotency contract.
 * @param string $data_class  The reviewed data class.
 * @return array<string,mixed>
 */
function iarf_reviewed_course_management_contract( string $method, string $action, string $idempotency, string $data_class ): array {
	return [
		'permission_model' => 'resource',
		'auth_class' => 'relationship',
		'resource' => [ 'type' => 'course', 'resolver' => 'course:id', 'scope' => 'course_management' ],
		'action' => $action,
		'data_class' => $data_class,
		'projection' => 'course.relationship',
		'cache_policy' => 'no-store',
		'rate_policy' => 'GET' === $method ? 'relationship-read' : 'relationship-write',
		'idempotency' => $idempotency,
		'classification_rule' => 'resource-relationship',
		'public_mutation' => false,
		'required_capability' => null,
		'service_scope' => null,
	];
}

/**
 * Return the reviewed classification of one Library route for sources and lists of books.
 *
 * Whoever looks after sources may scan and review; the Library's own permission callback decides who
 * that is (administrators, and accounts with its own capability for it), so those routes state
 * `route_permission`. Adding a source, connecting a server, importing a list and creating the tables
 * are for administrators and state `manage_options`.
 *
 * @param string $method     The registered HTTP method.
 * @param string $path       The registered path.
 * @param string $action     The reviewed policy action.
 * @param string $capability The capability the policy asks for.
 * @return array<string,mixed>
 */
function iarf_reviewed_library_sources_contract( string $method, string $path, string $action, string $capability ): array {
	$read = 'GET' === $method;
	$type = 1 === preg_match( '/\\(\\?P<([a-z]+)>/', $path, $parameter ) ? 'generic' : 'generic_collection';
	return [
		'permission_model' => 'capability',
		'auth_class' => 'role_capability',
		'resource' => [
			'type' => $type,
			'resolver' => isset( $parameter[1] ) ? 'route_params:' . $parameter[1] : 'collection',
			'scope' => '',
		],
		'action' => $action,
		'data_class' => 'administrator',
		'projection' => $type . '.administrator',
		'cache_policy' => 'no-store',
		'rate_policy' => $read ? 'administrator-read' : 'administrator-write',
		'idempotency' => $read ? 'safe' : 'not-declared',
		'classification_rule' => 'administrator-capability',
		'public_mutation' => false,
		'required_capability' => $capability,
		'service_scope' => null,
	];
}

/**
 * Return reviewed classification fields for one exact REST registration, or null.
 *
 * @param array<string,mixed> $route One runtime route registration.
 * @return array<string,mixed>|null
 */
function iarf_reviewed_route_policy_contract( array $route ): ?array {
	$methods = $route['methods'] ?? null;
	if (
		! is_array( $methods )
		|| array() === $methods
		|| ! is_string( $methods[0] ?? null )
		|| ! is_string( $route['namespace'] ?? null )
		|| ! is_string( $route['path'] ?? null )
		|| ! is_string( $route['callback'] ?? null )
		|| ! is_string( $route['permission_callback'] ?? null )
	) {
		return null;
	}

	$tuple = $route['namespace']
		. '|' . implode( ',', $methods )
		. '|' . $route['path']
		. '|' . $route['callback']
		. '|' . $route['permission_callback'];

	static $semantics = [
	'link_preview_copy' => [
		'permission_model' => 'account_only',
		'auth_class' => 'approved_member',
		'resource' => [ 'type' => 'activity_collection', 'resolver' => 'collection', 'scope' => '' ],
		'action' => 'create',
		'data_class' => 'member',
		'projection' => 'activity_collection.member',
		'cache_policy' => 'no-store',
		'rate_policy' => 'member-write',
		'idempotency' => 'not-declared',
		'classification_rule' => 'approved-member-operation',
		'public_mutation' => false,
		'required_capability' => null,
		'service_scope' => null,
	],
		'review_write' => [
			'permission_model' => 'resource',
			'auth_class' => 'relationship',
			'resource' => [ 'type' => 'translation_review_item', 'resolver' => 'route_params:ref', 'scope' => '' ],
			'action' => 'edit',
			'data_class' => 'relationship',
			'projection' => 'translation_review_item.relationship',
			'cache_policy' => 'no-store',
			'rate_policy' => 'relationship-write',
			'idempotency' => 'not-declared',
			'classification_rule' => 'translation-review-resource',
			'public_mutation' => false,
			'required_capability' => null,
			'service_scope' => null,
		],
		'review_grants' => [
			'permission_model' => 'capability',
			'auth_class' => 'role_capability',
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'action' => 'list',
			'data_class' => 'administrator',
			'projection' => 'generic_collection.administrator',
			'cache_policy' => 'no-store',
			'rate_policy' => 'administrator-read',
			'idempotency' => 'safe',
			'classification_rule' => 'administrator-capability',
			'public_mutation' => false,
			'required_capability' => 'route_permission',
			'service_scope' => null,
		],
		'review_list' => [
			'permission_model' => 'resource',
			'auth_class' => 'relationship',
			'resource' => [ 'type' => 'translation_review_item', 'resolver' => 'route_params:ref', 'scope' => '' ],
			'action' => 'list',
			'data_class' => 'relationship',
			'projection' => 'translation_review_item.relationship',
			'cache_policy' => 'no-store',
			'rate_policy' => 'relationship-read',
			'idempotency' => 'safe',
			'classification_rule' => 'translation-review-resource',
			'public_mutation' => false,
			'required_capability' => null,
			'service_scope' => null,
		],
		'review_view' => [
			'permission_model' => 'resource',
			'auth_class' => 'relationship',
			'resource' => [ 'type' => 'translation_review_item', 'resolver' => 'route_params:ref', 'scope' => '' ],
			'action' => 'view',
			'data_class' => 'relationship',
			'projection' => 'translation_review_item.relationship',
			'cache_policy' => 'no-store',
			'rate_policy' => 'relationship-read',
			'idempotency' => 'safe',
			'classification_rule' => 'translation-review-resource',
			'public_mutation' => false,
			'required_capability' => null,
			'service_scope' => null,
		],
		'pandrator_write' => [
			'permission_model' => 'capability',
			'auth_class' => 'role_capability',
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'action' => 'create',
			'data_class' => 'secret',
			'projection' => 'generic_collection.administrator',
			'cache_policy' => 'no-store',
			'rate_policy' => 'administrator-write',
			'idempotency' => 'not-declared',
			'classification_rule' => 'administrator-capability',
			'public_mutation' => false,
			'required_capability' => 'manage_options',
			'service_scope' => null,
		],
		'pandrator_read' => [
			'permission_model' => 'capability',
			'auth_class' => 'role_capability',
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'action' => 'list',
			'data_class' => 'secret',
			'projection' => 'generic_collection.administrator',
			'cache_policy' => 'no-store',
			'rate_policy' => 'administrator-read',
			'idempotency' => 'safe',
			'classification_rule' => 'administrator-capability',
			'public_mutation' => false,
			'required_capability' => 'manage_options',
			'service_scope' => null,
		],
		'course_public_page' => [
			'permission_model' => 'public',
			'auth_class' => 'public',
			'resource' => [ 'type' => 'course', 'resolver' => 'course:id', 'scope' => 'course_overview' ],
			'action' => 'view',
			'data_class' => 'public',
			'projection' => 'course.public',
			'cache_policy' => 'no-store',
			'rate_policy' => 'public-read',
			'idempotency' => 'safe',
			'classification_rule' => 'explicit-public-permission',
			'public_mutation' => false,
			'required_capability' => null,
			'service_scope' => null,
		],
		'pandrator_unbind' => [
			'permission_model' => 'capability',
			'auth_class' => 'role_capability',
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'action' => 'delete',
			'data_class' => 'secret',
			'projection' => 'generic_collection.administrator',
			'cache_policy' => 'no-store',
			'rate_policy' => 'administrator-write',
			'idempotency' => 'not-declared',
			'classification_rule' => 'administrator-capability',
			'public_mutation' => false,
			'required_capability' => 'manage_options',
			'service_scope' => null,
		],
	];

	// Translation review: the Network provider and the Free Library copy of it share one contract.
	static $review = [
		'iarf/v1|POST|/iarf/v1/link-preview/image|iarf_handle_link_preview_image|Closure' => 'link_preview_copy',
		'free-library/v1|POST|/free-library/v1/translation-review/confirm|Free_Library_REST_Translation_Review_Controller::route_confirm|Free_Library_Translation_Review_Provider::permission' => 'review_write',
		'free-library/v1|GET|/free-library/v1/translation-review/grants|Free_Library_REST_Translation_Review_Controller::route_grants|Free_Library_Translation_Review_Provider::staff_permission' => 'review_grants',
		'free-library/v1|GET|/free-library/v1/translation-review/items|Free_Library_REST_Translation_Review_Controller::route_items|Free_Library_Translation_Review_Provider::permission' => 'review_list',
		'free-library/v1|GET|/free-library/v1/translation-review/items/(?P<ref>[a-z][a-z0-9_]{0,31}\\.[A-Za-z0-9_-]{1,64})|Free_Library_REST_Translation_Review_Controller::route_item|Free_Library_Translation_Review_Provider::permission' => 'review_view',
		'free-library/v1|POST|/free-library/v1/translation-review/items/(?P<ref>[a-z][a-z0-9_]{0,31}\\.[A-Za-z0-9_-]{1,64})|Free_Library_REST_Translation_Review_Controller::route_intent|Free_Library_Translation_Review_Provider::permission' => 'review_write',
		'free-library/v1|GET|/free-library/v1/translation-review/items/(?P<ref>[a-z][a-z0-9_]{0,31}\\.[A-Za-z0-9_-]{1,64})/history|Free_Library_REST_Translation_Review_Controller::route_history|Free_Library_Translation_Review_Provider::permission' => 'review_list',
		'free-library/v1|GET|/free-library/v1/translation-review/items/(?P<ref>[a-z][a-z0-9_]{0,31}\\.[A-Za-z0-9_-]{1,64})/history/(?P<version>[1-9][0-9]{0,15})|Free_Library_REST_Translation_Review_Controller::route_version|Free_Library_Translation_Review_Provider::permission' => 'review_view',
		'free-library/v1|POST|/free-library/v1/translation-review/items/(?P<ref>[a-z][a-z0-9_]{0,31}\\.[A-Za-z0-9_-]{1,64})/history/(?P<version>[1-9][0-9]{0,15})/restore|Free_Library_REST_Translation_Review_Controller::route_restore|Free_Library_Translation_Review_Provider::permission' => 'review_write',
		'free-library/v1|GET|/free-library/v1/translation-review/suggestions|Free_Library_REST_Translation_Review_Controller::route_suggestions|Free_Library_Translation_Review_Provider::signed_in_permission' => 'review_list',
		'free-library/v1|POST|/free-library/v1/translation-review/suggestions|Free_Library_REST_Translation_Review_Controller::route_create_suggestion|Free_Library_Translation_Review_Provider::signed_in_permission' => 'review_write',
		'free-library/v1|POST|/free-library/v1/translation-review/suggestions/(?P<id>[1-9][0-9]{0,15})|Free_Library_REST_Translation_Review_Controller::route_decide_suggestion|Free_Library_Translation_Review_Provider::signed_in_permission' => 'review_write',
		'free-library/v1|GET|/free-library/v1/translation-review/suggestions/passages|Free_Library_REST_Translation_Review_Controller::route_suggestion_passages|Free_Library_Translation_Review_Provider::signed_in_permission' => 'review_view',
		'free-library/v1|GET|/free-library/v1/translation-review/summary|Free_Library_REST_Translation_Review_Controller::route_summary|Free_Library_Translation_Review_Provider::permission' => 'review_list',
		'iarf/v1|POST|/iarf/v1/translation-review/confirm|IARF_Translation_Review_Provider::route_confirm|IARF_Translation_Review_Provider::permission' => 'review_write',
		'iarf/v1|GET|/iarf/v1/translation-review/items|IARF_Translation_Review_Provider::route_items|IARF_Translation_Review_Provider::permission' => 'review_list',
		'iarf/v1|GET|/iarf/v1/translation-review/items/(?P<ref>[a-z][a-z0-9_]{0,31}\\.[A-Za-z0-9_-]{1,64})|IARF_Translation_Review_Provider::route_item|IARF_Translation_Review_Provider::permission' => 'review_view',
		'iarf/v1|POST|/iarf/v1/translation-review/items/(?P<ref>[a-z][a-z0-9_]{0,31}\\.[A-Za-z0-9_-]{1,64})|IARF_Translation_Review_Provider::route_intent|IARF_Translation_Review_Provider::permission' => 'review_write',
		'iarf/v1|GET|/iarf/v1/translation-review/items/(?P<ref>[a-z][a-z0-9_]{0,31}\\.[A-Za-z0-9_-]{1,64})/history|IARF_Translation_Review_Provider::route_history|IARF_Translation_Review_Provider::permission' => 'review_list',
		'iarf/v1|GET|/iarf/v1/translation-review/items/(?P<ref>[a-z][a-z0-9_]{0,31}\\.[A-Za-z0-9_-]{1,64})/history/(?P<version>[1-9][0-9]{0,15})|IARF_Translation_Review_Provider::route_version|IARF_Translation_Review_Provider::permission' => 'review_view',
		'iarf/v1|POST|/iarf/v1/translation-review/items/(?P<ref>[a-z][a-z0-9_]{0,31}\\.[A-Za-z0-9_-]{1,64})/history/(?P<version>[1-9][0-9]{0,15})/restore|IARF_Translation_Review_Provider::route_restore|IARF_Translation_Review_Provider::permission' => 'review_write',
		'iarf/v1|GET|/iarf/v1/translation-review/suggestions|IARF_Translation_Review_Provider::route_suggestions|IARF_Translation_Review_Provider::suggestion_permission' => 'review_list',
		'iarf/v1|POST|/iarf/v1/translation-review/suggestions|IARF_Translation_Review_Provider::route_create_suggestion|IARF_Translation_Review_Provider::suggestion_permission' => 'review_write',
		'iarf/v1|POST|/iarf/v1/translation-review/suggestions/(?P<id>[1-9][0-9]{0,15})|IARF_Translation_Review_Provider::route_decide_suggestion|IARF_Translation_Review_Provider::suggestion_permission' => 'review_write',
		'iarf/v1|GET|/iarf/v1/translation-review/suggestions/passages|IARF_Translation_Review_Provider::route_suggestion_passages|IARF_Translation_Review_Provider::suggestion_permission' => 'review_view',
		'iarf/v1|GET|/iarf/v1/translation-review/summary|IARF_Translation_Review_Provider::route_summary|IARF_Translation_Review_Provider::permission' => 'review_list',
	];

	// Pandrator: administrator-only since 8d29fe87, including the per-course routes.
	static $pandrator = [
		'iarf-lms/v1|POST|/iarf-lms/v1/admin/pandrator-retry|IARF_LMS_API_Controller::retry_pandrator|IARF_LMS_API_Controller::check_pandrator_binding_permission' => 'pandrator_write',
		'iarf-lms/v1|GET|/iarf-lms/v1/admin/pandrator-settings|IARF_LMS_API_Controller::get_pandrator_settings|Closure' => 'pandrator_read',
		'iarf-lms/v1|POST|/iarf-lms/v1/admin/pandrator-settings|IARF_LMS_API_Controller::update_pandrator_settings|Closure' => 'pandrator_write',
		'iarf-lms/v1|GET|/iarf-lms/v1/admin/pandrator-status|IARF_LMS_API_Controller::get_pandrator_status|Closure' => 'pandrator_read',
		'iarf-lms/v1|POST|/iarf-lms/v1/courses/(?P<id>\\d+)/pandrator-binding|IARF_LMS_API_Controller::bind_pandrator|IARF_LMS_API_Controller::check_pandrator_binding_permission' => 'pandrator_write',
		'iarf-lms/v1|POST|/iarf-lms/v1/courses/(?P<id>\\d+)/pandrator-binding/unbind|IARF_LMS_API_Controller::unbind_pandrator|IARF_LMS_API_Controller::check_pandrator_binding_permission' => 'pandrator_unbind',
		'iarf-lms/v1|POST|/iarf-lms/v1/courses/(?P<id>\\d+)/pandrator-outputs|IARF_LMS_API_Controller::fetch_pandrator_outputs|IARF_LMS_API_Controller::check_pandrator_binding_permission' => 'pandrator_write',
	];

	// LMS course routes: action, idempotency, data class (relationship unless stated).
	static $course_management = [
		'iarf-lms/v1|GET|/iarf-lms/v1/courses/(?P<id>\\d+)/pages|IARF_LMS_Page_Controller::list_pages|IARF_LMS_API_Controller::check_edit_permission' => [ 'list', 'safe' ],
		'iarf-lms/v1|DELETE|/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)|IARF_LMS_Page_Controller::delete_page|IARF_LMS_API_Controller::check_edit_permission' => [ 'delete', 'required-concurrency-token' ],
		'iarf-lms/v1|PUT|/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)|IARF_LMS_Page_Controller::update_page|IARF_LMS_API_Controller::check_edit_permission' => [ 'edit', 'required-concurrency-token' ],
		'iarf-lms/v1|POST|/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/figures/uploads/complete|IARF_LMS_Figure_Upload_Controller::complete|IARF_LMS_Figure_Upload_Controller::check_complete_permission' => [ 'manage', 'required-upload-id-with-frozen-concurrency-token' ],
		'iarf-lms/v1|GET|/iarf-lms/v1/courses/(?P<id>\\d+)/pages/schema|IARF_LMS_Page_Controller::get_schema|IARF_LMS_API_Controller::check_edit_permission' => [ 'list', 'safe' ],
		'iarf-lms/v1|GET|/iarf-lms/v1/courses/(?P<id>\\d+)/preview-access|IARF_LMS_Course_Preview_Controller::list_grants|IARF_LMS_Course_Preview_Controller::can_manage_preview_access' => [ 'list', 'safe' ],
		'iarf-lms/v1|POST|/iarf-lms/v1/courses/(?P<id>\\d+)/preview-access|IARF_LMS_Course_Preview_Controller::create_grant|IARF_LMS_Course_Preview_Controller::can_manage_preview_access' => [ 'create', 'not-declared' ],
		'iarf-lms/v1|DELETE|/iarf-lms/v1/courses/(?P<id>\\d+)/preview-access/(?P<user_id>\\d+)|IARF_LMS_Course_Preview_Controller::delete_grant|IARF_LMS_Course_Preview_Controller::can_manage_preview_access' => [ 'delete', 'not-declared' ],
		'iarf-lms/v1|GET|/iarf-lms/v1/courses/(?P<id>\\d+)/resources|IARF_LMS_API_Controller::list_course_resources|IARF_LMS_API_Controller::check_edit_permission' => [ 'list', 'safe' ],
		'iarf-lms/v1|POST|/iarf-lms/v1/courses/(?P<id>\\d+)/resources|IARF_LMS_API_Controller::create_course_resource|IARF_LMS_API_Controller::check_edit_permission' => [ 'create', 'required-caller-key-and-concurrency-token' ],
		'iarf-lms/v1|DELETE|/iarf-lms/v1/courses/(?P<id>\\d+)/resources/(?P<resource_id>\\d+)|IARF_LMS_API_Controller::detach_course_resource|IARF_LMS_API_Controller::check_edit_permission' => [ 'delete', 'required-caller-key-and-concurrency-token' ],
		'iarf-lms/v1|GET|/iarf-lms/v1/courses/(?P<id>\\d+)/resources/(?P<resource_id>\\d+)|IARF_LMS_API_Controller::get_course_resource|IARF_LMS_API_Controller::check_edit_permission' => [ 'view', 'safe' ],
		'iarf-lms/v1|PATCH|/iarf-lms/v1/courses/(?P<id>\\d+)/resources/(?P<resource_id>\\d+)|IARF_LMS_API_Controller::update_course_resource|IARF_LMS_API_Controller::check_edit_permission' => [ 'edit', 'required-caller-key-and-concurrency-token' ],
		'iarf-lms/v1|GET|/iarf-lms/v1/courses/(?P<id>\\d+)/resources/library|IARF_LMS_API_Controller::search_course_resource_library|IARF_LMS_API_Controller::check_edit_permission' => [ 'list', 'safe' ],
		'iarf-lms/v1|GET|/iarf-lms/v1/courses/(?P<id>\\d+)/resources/navigation/(?P<version_id>\\d+)|IARF_LMS_API_Controller::read_course_resource_navigation|IARF_LMS_API_Controller::check_edit_permission' => [ 'view', 'safe' ],
		'iarf-lms/v1|POST|/iarf-lms/v1/courses/(?P<id>\\d+)/resources/navigation/(?P<version_id>\\d+)|IARF_LMS_API_Controller::prepare_course_resource_navigation|IARF_LMS_API_Controller::check_edit_permission' => [ 'manage', 'not-declared' ],
		'iarf-lms/v1|POST|/iarf-lms/v1/courses/(?P<id>\\d+)/resources/navigation/(?P<version_id>\\d+)/resolve|IARF_LMS_API_Controller::resolve_course_resource_start|IARF_LMS_API_Controller::check_edit_permission' => [ 'view', 'safe-read-post' ],
		'iarf-lms/v1|POST|/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads|IARF_LMS_API_Controller::prepare_course_resource_upload|IARF_LMS_API_Controller::check_edit_permission' => [ 'create', 'required-caller-key-and-concurrency-token', 'secret' ],
		'iarf-lms/v1|GET|/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads/(?P<operation_id>[a-fA-F0-9]{64})|IARF_LMS_API_Controller::inspect_course_resource_upload|IARF_LMS_API_Controller::check_edit_permission' => [ 'view', 'not-declared', 'secret' ],
		'iarf-lms/v1|POST|/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads/(?P<operation_id>[a-fA-F0-9]{64})/cancel|IARF_LMS_API_Controller::cancel_course_resource_upload|IARF_LMS_API_Controller::check_edit_permission' => [ 'delete', 'required-caller-key-and-concurrency-token' ],
		'iarf-lms/v1|POST|/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads/(?P<operation_id>[a-fA-F0-9]{64})/complete|IARF_LMS_API_Controller::complete_course_resource_upload|IARF_LMS_API_Controller::check_edit_permission' => [ 'manage', 'required-caller-key-and-concurrency-token' ],
		'iarf-lms/v1|GET|/iarf-lms/v1/courses/(?P<id>\\d+)/structure|IARF_LMS_Structure_Controller::get_structure|IARF_LMS_API_Controller::check_edit_permission' => [ 'view', 'safe' ],
		'iarf-lms/v1|PUT|/iarf-lms/v1/courses/(?P<id>\\d+)/structure|IARF_LMS_Structure_Controller::save_structure|IARF_LMS_API_Controller::check_edit_permission' => [ 'edit', 'required-concurrency-token' ],
		'iarf-lms/v1|POST|/iarf-lms/v1/courses/(?P<id>\\d+)/syllabus/(?P<syllabus_id>\\d+)/pages|IARF_LMS_Page_Controller::create_page|IARF_LMS_API_Controller::check_edit_permission' => [ 'create', 'required-concurrency-token' ],
		'iarf-lms/v1|POST|/iarf-lms/v1/courses/(?P<id>\\d+)/syllabus/(?P<syllabus_id>\\d+)/pages/order|IARF_LMS_Page_Controller::reorder_pages|IARF_LMS_API_Controller::check_edit_permission' => [ 'create', 'required-concurrency-token' ],
		'iarf-lms/v1|POST|/iarf-lms/v1/courses/(?P<id>\\d+)/syllabus/order|IARF_LMS_API_Controller::reorder_syllabus|IARF_LMS_API_Controller::check_edit_permission' => [ 'create', 'required-concurrency-token' ],
	];

	// The one public course text read is the exception: it is open to readers of published texts.
	static $course_public = [
		'iarf-lms/v1|GET|/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)|IARF_LMS_Page_Controller::get_page|__return_true' => 'course_public_page',
	];

	// Other reviewed fields; each row lists only what the generic rules do not give.
	static $fields = [
		'free-library/v1|GET|/free-library/v1/downloads/(?P<type>item|translation|version)/(?P<id>[\\d]+)/link|Free_Library_REST_Uploads_Controller::get_download_link|Free_Library_REST_Uploads_Controller::check_download_link_permissions' => [
			'auth_class' => 'relationship',
			'projection' => 'generic.relationship',
			'data_class' => 'relationship',
			'action' => 'view',
			'classification_rule' => 'resource-relationship',
			'permission_model' => 'resource',
		],
		'free-library/v1|GET|/free-library/v1/items/(?P<id>[\\d]+)/bibliography|Free_Library_REST_Document_Resource_Controller::get_bibliography|__return_true' => [
			'action' => 'view',
		],
		'free-library/v1|GET|/free-library/v1/items/(?P<id>[\\d]+)/document-resource|Free_Library_REST_Document_Resource_Controller::get_document_resource|__return_true' => [
			'action' => 'view',
		],
		'free-library/v1|GET|/free-library/v1/navigation/versions/(?P<id>[\\d]+)|Free_Library_REST_Navigation_Controller::read|Free_Library_REST_Navigation_Controller::read_permissions_check' => [
			'resource' => [ 'type' => 'generic', 'resolver' => 'route_params:id', 'scope' => 'exact_version_content_authority' ],
			'projection' => 'generic.private',
			'data_class' => 'private',
			'classification_rule' => 'library-exact-version-content-authority',
		],
		'free-library/v1|POST|/free-library/v1/navigation/versions/(?P<id>[\\d]+)/prepare|Free_Library_REST_Navigation_Controller::prepare|Free_Library_REST_Navigation_Controller::write_permissions_check' => [
			'resource' => [ 'type' => 'generic', 'resolver' => 'route_params:id', 'scope' => 'exact_version_content_authority' ],
			'data_class' => 'private',
			'action' => 'manage',
			'classification_rule' => 'library-exact-version-content-authority',
		],
		'free-library/v1|POST|/free-library/v1/navigation/versions/(?P<id>[\\d]+)/resolve|Free_Library_REST_Navigation_Controller::resolve|Free_Library_REST_Navigation_Controller::write_permissions_check' => [
			'resource' => [ 'type' => 'generic', 'resolver' => 'route_params:id', 'scope' => 'exact_version_content_authority' ],
			'idempotency' => 'safe-read-post',
			'data_class' => 'private',
			'action' => 'view',
			'classification_rule' => 'library-exact-version-content-authority',
		],
		'free-library/v1|GET|/free-library/v1/translation-runs/overview|Free_Library_REST_Translation_Runs_Controller::get_overview|Free_Library_REST_Translation_Runs_Controller::translation_runs_permissions_check' => [
			'action' => 'view',
		],
		// The picture chosen in an event form. It goes into protected storage and the answer is its number, so what comes
		// back is the uploader's own, and the upload has the limits of the other uploads.
		'iarf-cal/v1|POST|/iarf-cal/v1/event-picture|IARF_Cal_Protected_Media::upload_event_picture|IARF_Cal_Protected_Media::can_upload_event_picture' => [
			'resource' => [ 'type' => 'generic', 'resolver' => 'none', 'scope' => '' ],
			'data_class' => 'private',
			'projection' => 'generic.private',
			'rate_policy' => 'bounded-upload',
			'classification_rule' => 'calendar-event-picture-upload',
		],
		// Members may ask for a document's link: where the group is open to members only, the link shares nothing,
		// and where links are open the route's own check admits only those who may manage documents.
		'iarf/v1|POST|/iarf/v1/groups/(?P<id>\\d+)/docs/(?P<file_id>[\\w-]+)/share|IARF_Group_Controller::docs_share_file|IARF_Group_Controller::check_docs_write_access' => [
			'action' => 'create',
		],
		// Members reach these; the service decides from the folder's choice who may change the item. The kernel admits a
		// member only to create, so a member's reach is recorded as create.
		'iarf/v1|DELETE|/iarf/v1/groups/(?P<id>\\d+)/docs/(?P<file_id>[\\w-]+)|IARF_Group_Controller::docs_delete_file|IARF_Group_Controller::check_docs_write_access' => [
			'action' => 'create',
		],
		'iarf/v1|POST|/iarf/v1/groups/(?P<id>\\d+)/docs/(?P<file_id>[\\w-]+)/rename|IARF_Group_Controller::docs_rename_file|IARF_Group_Controller::check_docs_write_access' => [
			'action' => 'create',
		],
		'iarf/v1|POST|/iarf/v1/groups/(?P<id>\\d+)/docs/(?P<file_id>[\\w-]+)/move|IARF_Group_Controller::docs_move_file|IARF_Group_Controller::check_docs_write_access' => [
			'action' => 'create',
		],
		// Members reach the revoke route; the service admits managers only, as it does for creating a link.
		'iarf/v1|DELETE|/iarf/v1/groups/(?P<id>\\d+)/docs/(?P<file_id>[\\w-]+)/share|IARF_Group_Controller::docs_unshare_file|IARF_Group_Controller::check_docs_write_access' => [
			'action' => 'create',
		],
		'iarf/v1|POST|/iarf/v1/groups/(?P<id>\\d+)/docs/(?P<file_id>[\\w-]+)/change-policy|IARF_Group_Controller::docs_set_change_policy|IARF_Group_Controller::check_docs_settings_access' => [
			'action' => 'manage',
		],
		'iarf/v1|POST|/iarf/v1/groups/(?P<id>\\d+)/docs/sharing/retry|IARF_Group_Controller::docs_retry_sharing|IARF_Group_Controller::check_docs_settings_access' => [
			'action' => 'manage',
		],
		'iarf/v1|POST|/iarf/v1/groups/(?P<id>\\d+)/docs/access|IARF_Group_Controller::docs_set_access|IARF_Group_Controller::check_docs_settings_access' => [
			'action' => 'manage',
		],
		'iarf/v1|PUT|/iarf/v1/admin/directory|IARF_Directory_Controller::save_settings|IARF_Directory_Controller::authorize_admin' => [
			'idempotency' => 'caller-stable-key',
		],
		'iarf/v1|POST|/iarf/v1/admin/directory/preview|IARF_Directory_Controller::preview_settings|IARF_Directory_Controller::authorize_admin' => [
			'idempotency' => 'safe',
			'action' => 'view',
			'rate_policy' => 'administrator-read',
		],
		'iarf/v1|POST|/iarf/v1/admin/profile-fields|IARF_Profile_Manager_Controller::create_profile_field|IARF_Profile_Manager_Controller::authorize_admin' => [
			'idempotency' => 'caller-stable-key',
		],
		'iarf/v1|GET|/iarf/v1/admin/profile-fields/(?P<field_key>[a-z][a-z0-9_.-]{1,127})|IARF_Profile_Manager_Controller::read_profile_field|IARF_Profile_Manager_Controller::authorize_admin' => [
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'projection' => 'generic_collection.administrator',
		],
		'iarf/v1|PUT|/iarf/v1/admin/profile-fields/(?P<field_key>[a-z][a-z0-9_.-]{1,127})|IARF_Profile_Manager_Controller::update_profile_field|IARF_Profile_Manager_Controller::authorize_admin' => [
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'projection' => 'generic_collection.administrator',
			'idempotency' => 'caller-stable-key',
		],
		'iarf/v1|POST|/iarf/v1/admin/profile-fields/(?P<field_key>[a-z][a-z0-9_.-]{1,127})/preview|IARF_Profile_Manager_Controller::preview_profile_field|IARF_Profile_Manager_Controller::authorize_admin' => [
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'projection' => 'generic_collection.administrator',
			'idempotency' => 'safe',
			'action' => 'view',
		],
		'iarf/v1|GET|/iarf/v1/admin/registration-form|IARF_Profile_Manager_Controller::read_registration_form|IARF_Profile_Manager_Controller::authorize_admin' => [
			'action' => 'view',
		],
		'iarf/v1|PUT|/iarf/v1/admin/registration-form/draft|IARF_Profile_Manager_Controller::save_registration_form_draft|IARF_Profile_Manager_Controller::authorize_admin' => [
			'idempotency' => 'revision-guarded',
		],
		'iarf/v1|POST|/iarf/v1/admin/registration-form/enabled|IARF_Profile_Manager_Controller::set_registration_enabled|IARF_Profile_Manager_Controller::authorize_admin' => [
			'idempotency' => 'revision-guarded',
			'action' => 'manage',
		],
		'iarf/v1|PATCH|/iarf/v1/admin/registration-form/operations|IARF_Profile_Manager_Controller::apply_registration_form_operations|IARF_Profile_Manager_Controller::authorize_admin' => [
			'idempotency' => 'revision-guarded',
		],
		'iarf/v1|POST|/iarf/v1/admin/registration-form/operations/preview|IARF_Profile_Manager_Controller::preview_registration_form_operations|IARF_Profile_Manager_Controller::authorize_admin' => [
			'idempotency' => 'safe',
			'action' => 'view',
		],
		'iarf/v1|POST|/iarf/v1/admin/registration-form/preview|IARF_Profile_Manager_Controller::preview_registration_form|IARF_Profile_Manager_Controller::authorize_admin' => [
			'idempotency' => 'safe',
			'action' => 'view',
		],
		'iarf/v1|POST|/iarf/v1/admin/registration-form/publish|IARF_Profile_Manager_Controller::publish_registration_form|IARF_Profile_Manager_Controller::authorize_admin' => [
			'idempotency' => 'revision-guarded',
			'action' => 'manage',
		],
		'iarf/v1|POST|/iarf/v1/admin/registration-form/restore|IARF_Profile_Manager_Controller::restore_registration_form|IARF_Profile_Manager_Controller::authorize_admin' => [
			'idempotency' => 'revision-guarded',
			'action' => 'manage',
		],
		'iarf/v1|POST|/iarf/v1/admin/registration-form/test|IARF_Profile_Manager_Controller::test_registration_form|IARF_Profile_Manager_Controller::authorize_admin' => [
			'idempotency' => 'safe',
			'action' => 'view',
		],
		'iarf/v1|GET,POST|/iarf/v1/admin/stats/settings|IARF_Analytics_Controller::manage_stats_settings|Closure' => [
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'projection' => 'generic_collection.administrator',
			'action' => 'list',
		],
		'iarf/v1|GET|/iarf/v1/admin/stats/courses|IARF_Audience_Controller::admin_courses|IARF_Audience_Controller::can_view_admin' => [
			'permission_model' => 'capability',
			'auth_class' => 'role_capability',
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'action' => 'list',
			'data_class' => 'administrator',
			'projection' => 'generic_collection.administrator',
			'cache_policy' => 'no-store',
			'rate_policy' => 'administrator-read',
			'idempotency' => 'safe',
			'classification_rule' => 'administrator-capability',
			'public_mutation' => false,
			'required_capability' => 'manage_options',
		],
		'iarf-lms/v1|GET|/iarf-lms/v1/courses/(?P<id>\\d+)/management/audience|IARF_Audience_Controller::course_report|IARF_Audience_Controller::can_view_analytics' => [
			'permission_model' => 'resource',
			'auth_class' => 'relationship',
			'resource' => [ 'type' => 'course', 'resolver' => 'course:id', 'scope' => 'course_management' ],
			'action' => 'list',
			'data_class' => 'relationship',
			'projection' => 'course.relationship',
			'cache_policy' => 'no-store',
			'rate_policy' => 'relationship-read',
			'idempotency' => 'safe',
			'classification_rule' => 'resource-relationship',
			'public_mutation' => false,
		],
		'iarf-lms/v1|POST|/iarf-lms/v1/courses/(?P<id>\\d+)/audience|IARF_Audience_Controller::record|__return_true' => [
			'permission_model' => 'public',
			'auth_class' => 'public',
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'action' => 'create',
			'data_class' => 'public',
			'projection' => 'generic_collection.public',
			'cache_policy' => 'no-store',
			'rate_policy' => 'public-count',
			'idempotency' => 'idempotent-token',
			'classification_rule' => 'explicit-public-permission',
			'public_mutation' => true,
		],
		'iarf/v1|GET|/iarf/v1/directory/members|IARF_Directory_Controller::members|iarf_rest_require_approved_user' => [
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'projection' => 'generic_collection.member',
		],
		'iarf/v1|GET|/iarf/v1/directory/schema|IARF_Directory_Controller::schema|iarf_rest_require_approved_user' => [
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'projection' => 'generic_collection.member',
		],
		'iarf/v1|POST|/iarf/v1/notifications/clear|IARF_Notification_Controller::clear|IARF_Notification_Controller::permissions_check' => [
			'action' => 'delete',
		],
		'iarf/v1|POST|/iarf/v1/notifications/read-all|IARF_Notification_Controller::mark_all_read|IARF_Notification_Controller::permissions_check' => [
			'action' => 'edit',
		],
		'iarf/v1|POST|/iarf/v1/messages/thread/(?P<id>\\d+)/read|IARF_Messaging_Controller::mark_thread_read|Closure' => [
			'action' => 'edit',
		],
		'iarf/v1|GET|/iarf/v1/registration-schema|IARF_Profile_Manager_Controller::registration_schema|__return_true' => [
			'cache_policy' => 'no-store',
			'action' => 'view',
		],
		'pandatask/v1|PUT|/pandatask/v1/boards/(?P<board_name>[\\w-]+)/statuses|Pandatask\\Http\\Rest\\V1\\TaskStatusRouteRegistrar::reorder_statuses|Pandatask\\Http\\Rest\\V1\\TaskStatusRouteRegistrar::check_manage_permission' => [
			'auth_class' => 'relationship',
			'projection' => 'generic.relationship',
			'idempotency' => 'idempotent-state-write',
			'data_class' => 'relationship',
			'classification_rule' => 'task-status-resource-relationship',
			'permission_model' => 'resource',
			'rate_policy' => 'relationship-write',
		],
		'pandatask/v1|DELETE|/pandatask/v1/boards/(?P<board_name>[\\w-]+)/statuses/(?P<key>[a-z0-9][a-z0-9-]{0,19})|Pandatask\\Http\\Rest\\V1\\TaskStatusRouteRegistrar::delete_status|Pandatask\\Http\\Rest\\V1\\TaskStatusRouteRegistrar::check_manage_permission' => [
			'auth_class' => 'relationship',
			'projection' => 'generic.relationship',
			'idempotency' => 'not-declared',
			'data_class' => 'relationship',
			'classification_rule' => 'task-status-resource-relationship',
			'permission_model' => 'resource',
			'rate_policy' => 'relationship-write',
		],
		'pandatask/v1|GET|/pandatask/v1/groups/(?P<group_id>\\d+)/work-logs/(?P<user_id>\\d+)/report|Pandatask\\Http\\Rest\\V1\\WorkRouteHandler::group_work_report|Pandatask\\Http\\Rest\\V1\\WorkRouteRegistrar::check_group_work_log_permission' => [
			'action' => 'view',
		],
		// The completion dialog refetches on every open, so this read is never stored.
		'pandatask/v1|GET|/pandatask/v1/tasks/(?P<id>\\d+)/completion-open-work|Pandatask\\Http\\Rest\\V1\\TaskRouteHandler::get_task_completion_open_work|Pandatask\\Http\\Rest\\V1\\PermissionChecker::check_task_read_permission' => [
			'cache_policy' => 'no-store',
		],
		// Moderation reports: any approved member files one; the queue, its count and the decisions are
		// for the accounts IARF_Report_Handlers names. The reporter and the reported member make every
		// answer private, and the controller sets no-store on all four routes.
		'iarf/v1|GET|/iarf/v1/reports|IARF_Report_Controller::list_cases|IARF_Report_Controller::can_handle' => [
			'permission_model' => 'capability',
			'auth_class' => 'role_capability',
			'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
			'action' => 'list',
			'data_class' => 'private',
			'projection' => 'generic_collection.administrator',
			'cache_policy' => 'no-store',
			'rate_policy' => 'administrator-read',
			'idempotency' => 'safe',
			'classification_rule' => 'report-handler-capability',
			'public_mutation' => false,
			'required_capability' => 'iarf_handle_reports',
			'service_scope' => null,
		],
		'iarf/v1|POST|/iarf/v1/reports|IARF_Report_Controller::file|IARF_Report_Controller::can_report' => [
			'permission_model' => 'approved_account',
			'auth_class' => 'approved_member',
			'resource' => [ 'type' => 'report', 'resolver' => 'collection', 'scope' => '' ],
			'action' => 'create',
			'data_class' => 'private',
			'projection' => 'generic.member',
			'cache_policy' => 'no-store',
			'rate_policy' => 'member-write',
			'idempotency' => 'not-declared',
			'classification_rule' => 'approved-member-operation',
			'public_mutation' => false,
			'required_capability' => null,
			'service_scope' => null,
		],
		'iarf/v1|POST|/iarf/v1/reports/(?P<id>\\d+)/decision|IARF_Report_Controller::decide|IARF_Report_Controller::can_handle' => [
			'permission_model' => 'capability',
			'auth_class' => 'role_capability',
			'resource' => [ 'type' => 'generic', 'resolver' => 'route_params:id', 'scope' => '' ],
			'action' => 'manage',
			'data_class' => 'private',
			'projection' => 'generic.administrator',
			'cache_policy' => 'no-store',
			'rate_policy' => 'administrator-write',
			'idempotency' => 'not-declared',
			'classification_rule' => 'report-handler-capability',
			'public_mutation' => false,
			'required_capability' => 'iarf_handle_reports',
			'service_scope' => null,
		],
		'iarf/v1|GET|/iarf/v1/reports/count|IARF_Report_Controller::count_open|IARF_Report_Controller::can_handle' => [
			'permission_model' => 'capability',
			'auth_class' => 'role_capability',
			'resource' => [ 'type' => 'generic', 'resolver' => 'collection', 'scope' => '' ],
			'action' => 'view',
			'data_class' => 'private',
			'projection' => 'generic.administrator',
			'cache_policy' => 'no-store',
			'rate_policy' => 'administrator-read',
			'idempotency' => 'safe',
			'classification_rule' => 'report-handler-capability',
			'public_mutation' => false,
			'required_capability' => 'iarf_handle_reports',
			'service_scope' => null,
		],
	];

	// The Library's sources and lists of books: the policy action, and the capability asked for.
	static $library_sources = [
		'free-library/v1|GET|/free-library/v1/source-links|Free_Library_REST_Source_Links_Controller::get_links|Free_Library_REST_Source_Links_Controller::manage_permissions_check' => [ 'list', 'route_permission' ],
		'free-library/v1|POST|/free-library/v1/source-links/accept|Free_Library_REST_Source_Links_Controller::accept|Free_Library_REST_Source_Links_Controller::manage_permissions_check' => [ 'manage', 'route_permission' ],
		'free-library/v1|GET|/free-library/v1/source-proposals|Free_Library_REST_Source_Proposals_Controller::get_proposals|Free_Library_REST_Source_Proposals_Controller::manage_permissions_check' => [ 'list', 'route_permission' ],
		'free-library/v1|POST|/free-library/v1/source-proposals/(?P<uuid>[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})|Free_Library_REST_Source_Proposals_Controller::edit|Free_Library_REST_Source_Proposals_Controller::manage_permissions_check' => [ 'edit', 'route_permission' ],
		'free-library/v1|GET|/free-library/v1/source-proposals/(?P<uuid>[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/cover|Free_Library_REST_Source_Proposals_Controller::get_cover|Free_Library_REST_Source_Proposals_Controller::manage_permissions_check' => [ 'view', 'route_permission' ],
		'free-library/v1|POST|/free-library/v1/source-proposals/(?P<uuid>[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/split|Free_Library_REST_Source_Proposals_Controller::split|Free_Library_REST_Source_Proposals_Controller::manage_permissions_check' => [ 'edit', 'route_permission' ],
		'free-library/v1|POST|/free-library/v1/source-proposals/decide|Free_Library_REST_Source_Proposals_Controller::decide|Free_Library_REST_Source_Proposals_Controller::manage_permissions_check' => [ 'manage', 'route_permission' ],
		'free-library/v1|POST|/free-library/v1/source-proposals/merge|Free_Library_REST_Source_Proposals_Controller::merge|Free_Library_REST_Source_Proposals_Controller::manage_permissions_check' => [ 'edit', 'route_permission' ],
		'free-library/v1|GET|/free-library/v1/sources|Free_Library_REST_Sources_Controller::get_sources|Free_Library_REST_Sources_Controller::manage_permissions_check' => [ 'list', 'route_permission' ],
		'free-library/v1|POST|/free-library/v1/sources|Free_Library_REST_Sources_Controller::create_source|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'create', 'manage_options' ],
		'free-library/v1|DELETE|/free-library/v1/sources/(?P<uuid>[0-9a-f-]+)|Free_Library_REST_Sources_Controller::delete_source|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'delete', 'manage_options' ],
		'free-library/v1|POST|/free-library/v1/sources/(?P<uuid>[0-9a-f-]+)/cancel|Free_Library_REST_Sources_Controller::cancel_scan|Free_Library_REST_Sources_Controller::manage_permissions_check' => [ 'manage', 'route_permission' ],
		'free-library/v1|POST|/free-library/v1/sources/(?P<uuid>[0-9a-f-]+)/confirm-absent|Free_Library_REST_Sources_Controller::confirm_absent|Free_Library_REST_Sources_Controller::manage_permissions_check' => [ 'manage', 'route_permission' ],
		'free-library/v1|POST|/free-library/v1/sources/(?P<uuid>[0-9a-f-]+)/lookups|Free_Library_REST_Sources_Controller::set_lookups|Free_Library_REST_Sources_Controller::manage_permissions_check' => [ 'manage', 'route_permission' ],
		'free-library/v1|POST|/free-library/v1/sources/(?P<uuid>[0-9a-f-]+)/pause|Free_Library_REST_Sources_Controller::pause_source|Free_Library_REST_Sources_Controller::manage_permissions_check' => [ 'manage', 'route_permission' ],
		'free-library/v1|POST|/free-library/v1/sources/(?P<uuid>[0-9a-f-]+)/reconnect|Free_Library_REST_Sources_Controller::reconnect_source|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'manage', 'manage_options' ],
		'free-library/v1|GET|/free-library/v1/sources/(?P<uuid>[0-9a-f-]+)/removal|Free_Library_REST_Sources_Controller::get_removal|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'view', 'manage_options' ],
		'free-library/v1|POST|/free-library/v1/sources/(?P<uuid>[0-9a-f-]+)/resume|Free_Library_REST_Sources_Controller::resume_source|Free_Library_REST_Sources_Controller::manage_permissions_check' => [ 'manage', 'route_permission' ],
		'free-library/v1|POST|/free-library/v1/sources/(?P<uuid>[0-9a-f-]+)/scan|Free_Library_REST_Sources_Controller::scan_source|Free_Library_REST_Sources_Controller::manage_permissions_check' => [ 'manage', 'route_permission' ],
		'free-library/v1|POST|/free-library/v1/sources/(?P<uuid>[0-9a-f-]+)/schedule|Free_Library_REST_Sources_Controller::set_schedule|Free_Library_REST_Sources_Controller::manage_permissions_check' => [ 'manage', 'route_permission' ],
		'free-library/v1|POST|/free-library/v1/sources/connections|Free_Library_REST_Sources_Controller::create_connection|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'create', 'manage_options' ],
		'free-library/v1|DELETE|/free-library/v1/sources/connections/(?P<id>[0-9a-f]{32})|Free_Library_REST_Sources_Controller::delete_connection|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'delete', 'manage_options' ],
		'free-library/v1|GET|/free-library/v1/sources/connections/(?P<id>[0-9a-f]{32})|Free_Library_REST_Sources_Controller::get_connection|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'view', 'manage_options' ],
		'free-library/v1|GET|/free-library/v1/sources/connections/(?P<id>[0-9a-f]{32})/folders|Free_Library_REST_Sources_Controller::get_connection_folders|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'list', 'manage_options' ],
		'free-library/v1|GET|/free-library/v1/sources/folders|Free_Library_REST_Sources_Controller::get_folders|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'list', 'manage_options' ],
		'free-library/v1|POST|/free-library/v1/sources/imports|Free_Library_REST_Sources_Controller::create_import|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'create', 'manage_options' ],
		'free-library/v1|POST|/free-library/v1/sources/imports/files|Free_Library_REST_Sources_Controller::upload_file|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'create', 'manage_options' ],
		'free-library/v1|DELETE|/free-library/v1/sources/imports/files/(?P<upload>[0-9a-f]{32})|Free_Library_REST_Sources_Controller::delete_upload|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'delete', 'manage_options' ],
		'free-library/v1|POST|/free-library/v1/sources/imports/files/(?P<upload>[0-9a-f]{32})|Free_Library_REST_Sources_Controller::read_upload|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'edit', 'manage_options' ],
		'free-library/v1|POST|/free-library/v1/sources/setup|Free_Library_REST_Sources_Controller::set_up|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'manage', 'manage_options' ],
		'free-library/v1|DELETE|/free-library/v1/sources/(?P<uuid>[0-9a-f-]+)/copying|Free_Library_REST_Sources_Controller::stop_copying|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'manage', 'manage_options' ],
		'free-library/v1|GET|/free-library/v1/sources/(?P<uuid>[0-9a-f-]+)/copying|Free_Library_REST_Sources_Controller::get_copying|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'view', 'manage_options' ],
		'free-library/v1|POST|/free-library/v1/sources/(?P<uuid>[0-9a-f-]+)/copying|Free_Library_REST_Sources_Controller::start_copying|Free_Library_REST_Sources_Controller::add_permissions_check' => [ 'manage', 'manage_options' ],
		'free-library/v1|POST|/free-library/v1/source-links/copy|Free_Library_REST_Source_Links_Controller::copy|Free_Library_REST_Source_Links_Controller::copy_permissions_check' => [ 'edit', 'route_permission' ],
		'free-library/v1|GET|/free-library/v1/storage|Free_Library_REST_Storage_Controller::get_storage|Free_Library_REST_Storage_Controller::manage_permissions_check' => [ 'view', 'manage_options' ],
		'free-library/v1|POST|/free-library/v1/storage|Free_Library_REST_Storage_Controller::choose|Free_Library_REST_Storage_Controller::manage_permissions_check' => [ 'manage', 'manage_options' ],
		'free-library/v1|POST|/free-library/v1/storage/bucket|Free_Library_REST_Storage_Controller::connect_bucket|Free_Library_REST_Storage_Controller::manage_permissions_check' => [ 'manage', 'manage_options' ],
		'free-library/v1|DELETE|/free-library/v1/storage/bucket|Free_Library_REST_Storage_Controller::disconnect_bucket|Free_Library_REST_Storage_Controller::manage_permissions_check' => [ 'manage', 'manage_options' ],
		'free-library/v1|GET|/free-library/v1/stored-files|Free_Library_REST_Stored_Files_Controller::get_files|Free_Library_REST_Stored_Files_Controller::manage_permissions_check' => [ 'list', 'manage_options' ],
		'free-library/v1|POST|/free-library/v1/stored-files/aside|Free_Library_REST_Stored_Files_Controller::set_aside|Free_Library_REST_Stored_Files_Controller::manage_permissions_check' => [ 'edit', 'manage_options' ],
		'free-library/v1|POST|/free-library/v1/stored-files/delete|Free_Library_REST_Stored_Files_Controller::delete_files|Free_Library_REST_Stored_Files_Controller::manage_permissions_check' => [ 'delete', 'manage_options' ],
		'free-library/v1|POST|/free-library/v1/stored-files/look|Free_Library_REST_Stored_Files_Controller::look|Free_Library_REST_Stored_Files_Controller::manage_permissions_check' => [ 'manage', 'manage_options' ],
		'free-library/v1|POST|/free-library/v1/stored-files/move|Free_Library_REST_Stored_Files_Controller::move_files|Free_Library_REST_Stored_Files_Controller::manage_permissions_check' => [ 'manage', 'manage_options' ],
		'free-library/v1|DELETE|/free-library/v1/stored-files/move|Free_Library_REST_Stored_Files_Controller::stop_moving|Free_Library_REST_Stored_Files_Controller::manage_permissions_check' => [ 'manage', 'manage_options' ],
		'free-library/v1|GET|/free-library/v1/stored-files/summary|Free_Library_REST_Stored_Files_Controller::get_summary|Free_Library_REST_Stored_Files_Controller::manage_permissions_check' => [ 'view', 'manage_options' ],
	];

	if ( isset( $review[ $tuple ] ) ) {
		return $semantics[ $review[ $tuple ] ];
	}
	if ( isset( $pandrator[ $tuple ] ) ) {
		return $semantics[ $pandrator[ $tuple ] ];
	}
	if ( isset( $course_management[ $tuple ] ) ) {
		$row = $course_management[ $tuple ];
		return iarf_reviewed_course_management_contract( $methods[0], $row[0], $row[1], $row[2] ?? 'relationship' );
	}
	if ( isset( $course_public[ $tuple ] ) ) {
		return $semantics[ $course_public[ $tuple ] ];
	}
	if ( isset( $library_sources[ $tuple ] ) ) {
		return iarf_reviewed_library_sources_contract( $methods[0], $route['path'], ...$library_sources[ $tuple ] );
	}
	return $fields[ $tuple ] ?? null;
}
