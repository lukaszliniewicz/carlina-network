<?php
/** TR-63a1 adds Pandrator settings, status and binding routes under the managed iarf-lms/v1 namespace; each needs a route-policy entry or dispatch answers 403. */
define( 'ABSPATH', __DIR__ . '/' );
$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require $root . '/inc/security/class-policy-action.php';
require $root . '/inc/security/class-route-policy-inventory.php';
$inventory = IARF_Route_Policy_Inventory::from_file( $root . '/config/route-policy-inventory.json' );
$assert = static function ( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$assert( array() === $inventory->validate(), 'The complete route inventory must validate.' );
$controller = 'IARF_LMS_API_Controller::';

$settings_get = $inventory->find( 'GET', '/iarf-lms/v1/admin/pandrator-settings' );
$assert( is_array( $settings_get ), 'Reading Pandrator settings must be classified before dispatch.' );
$assert( $controller . 'get_pandrator_settings' === $settings_get['callback'], 'The settings read handler must match the registered route.' );
$assert( 'capability' === $settings_get['permission_model'] && 'manage_options' === $settings_get['required_capability'], 'Settings reads are administrator-only.' );
$assert( 'no-store' === $settings_get['cache_policy'], 'Settings answers are never cached.' );

$settings_post = $inventory->find( 'POST', '/iarf-lms/v1/admin/pandrator-settings' );
$assert( is_array( $settings_post ), 'Writing Pandrator settings must be classified before dispatch.' );
$assert( $controller . 'update_pandrator_settings' === $settings_post['callback'], 'The settings write handler must match the registered route.' );
$assert( isset( $settings_post['schema']['request']['origin'] ), 'The settings write carries the origin.' );

$status = $inventory->find( 'GET', '/iarf-lms/v1/admin/pandrator-status' );
$assert( is_array( $status ), 'Pandrator status must be classified before dispatch.' );
$assert( $controller . 'get_pandrator_status' === $status['callback'], 'The status handler must match the registered route.' );
$assert( 'manage_options' === $status['required_capability'] && 'no-store' === $status['cache_policy'], 'Status is administrator-only and never cached.' );

$bind = $inventory->find( 'POST', '/iarf-lms/v1/courses/12/pandrator-binding' );
$assert( is_array( $bind ), 'Binding must be classified before dispatch.' );
$assert( $controller . 'bind_pandrator' === $bind['callback'], 'The bind handler must match the registered route.' );
$assert( $controller . 'check_pandrator_binding_permission' === $bind['permission_callback'], 'Staff permission stays with the controller.' );
$assert( 'capability' === $bind['permission_model'] && 'role_capability' === $bind['auth_class'] && 'manage_options' === $bind['required_capability'], 'Binding is administrator capability only, with no course-management relationship.' );
$assert( isset( $bind['schema']['request']['translation_project_id'], $bind['schema']['request']['branches'] ), 'The bind request carries the project and branches.' );

$unbind = $inventory->find( 'POST', '/iarf-lms/v1/courses/12/pandrator-binding/unbind' );
$assert( is_array( $unbind ), 'Unbinding must be classified before dispatch.' );
$assert( $controller . 'unbind_pandrator' === $unbind['callback'] && $controller . 'check_pandrator_binding_permission' === $unbind['permission_callback'], 'The unbind handler and its staff permission must match.' );

foreach ( array( $bind, $unbind ) as $route ) {
	$assert( 'no-store' === $route['cache_policy'] && 'administrator-write' === $route['rate_policy'], 'Binding writes are not cached and use the administrator write rate.' );
	$assert( false === $route['public_mutation'], 'Binding writes are never public.' );
	$assert( 'capability' === $route['permission_model'] && 'manage_options' === $route['required_capability'], 'Binding writes are administrator-only in the route policy.' );
}

$retry = $inventory->find( 'POST', '/iarf-lms/v1/admin/pandrator-retry' );
$assert( is_array( $retry ), 'Pandrator retry must be classified before dispatch.' );
$assert( $controller . 'retry_pandrator' === $retry['callback'], 'The retry handler must match the registered route.' );
$assert( $controller . 'check_pandrator_binding_permission' === $retry['permission_callback'], 'Retry uses the staff binding permission.' );
$assert( 'capability' === $retry['permission_model'] && 'manage_options' === $retry['required_capability'] && 'no-store' === $retry['cache_policy'] && 'administrator-write' === $retry['rate_policy'] && false === $retry['public_mutation'], 'Retry is an administrator-only, uncached write.' );
$assert( isset( $retry['schema']['request']['entry_id'] ), 'The retry request carries the optional entry id.' );
$assert( null === $inventory->find( 'GET', '/iarf-lms/v1/admin/pandrator-retry' ), 'Retry is a POST, not a read.' );

$fetch = $inventory->find( 'POST', '/iarf-lms/v1/courses/12/pandrator-outputs' );
$assert( is_array( $fetch ), 'Fetching Pandrator outputs must be classified before dispatch.' );
$assert( $controller . 'fetch_pandrator_outputs' === $fetch['callback'], 'The fetch handler must match the registered route.' );
$assert( $controller . 'check_pandrator_binding_permission' === $fetch['permission_callback'], 'Fetch uses the staff binding permission.' );
$assert( 'capability' === $fetch['permission_model'] && 'manage_options' === $fetch['required_capability'] && 'no-store' === $fetch['cache_policy'] && 'administrator-write' === $fetch['rate_policy'] && false === $fetch['public_mutation'], 'Fetch is an administrator-only, uncached write.' );
$assert( isset( $fetch['schema']['request']['include'], $fetch['schema']['request']['language'], $fetch['schema']['request']['artifact_id'] ), 'The fetch request carries include, language and the optional artifact.' );
$assert( null === $inventory->find( 'GET', '/iarf-lms/v1/courses/12/pandrator-outputs' ), 'Fetch is a POST, not a read.' );

// Nothing wider matches.
$assert( null === $inventory->find( 'GET', '/iarf-lms/v1/courses/12/pandrator-binding' ), 'Bindings cannot be read through the create route.' );
$assert( null === $inventory->find( 'POST', '/iarf-lms/v1/admin/pandrator-status' ), 'Status is read-only.' );
$assert( null === $inventory->find( 'DELETE', '/iarf-lms/v1/courses/12/pandrator-binding' ), 'Unbinding is the POST unbind route, not a DELETE.' );
echo "Pandrator route policy passed.\n";
