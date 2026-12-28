<?php
/**
 * Visitor-readable profile biographies on public course and event surfaces.
 *
 * @package IARF_Network_Tests
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

final class WP_Error {
	private string $code;
	private string $message;
	private $data;
	public function __construct( string $code = '', string $message = '', $data = null ) {
		$this->code = $code;
		$this->message = $message;
		$this->data = $data;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}
/** The Library is present: contributors are its authors. */
final class Free_Library {}
final class WP_User {
	public function __construct( public int $ID ) {}
}
final class WP_REST_Response {
	public function __construct( private $data ) {}
	public function get_data() { return $this->data; }
	public function set_data( $data ): void { $this->data = $data; }
}
function current_user_can( $capability, $object_id = 0 ): bool { return 'edit_user' === $capability && $object_id === ( $GLOBALS['bio_editor_of'] ?? 0 ); }
function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }

$GLOBALS['bio_filters'] = [];
$GLOBALS['bio_actions'] = [];
$GLOBALS['bio_options'] = [];
$GLOBALS['bio_cache'] = [];
$GLOBALS['bio_profile_data'] = [];
$GLOBALS['bio_field_names'] = [];
$GLOBALS['bio_fields_meta'] = [];
$GLOBALS['bio_field_types'] = [];
$GLOBALS['bio_levels'] = [];
$GLOBALS['bio_fail_levels'] = [];
$GLOBALS['bio_fail_fields'] = false;
$GLOBALS['bio_fail_visibility_fields'] = false;
$GLOBALS['bio_authors_table'] = [];
$GLOBALS['bio_authors_network'] = [];
$GLOBALS['bio_profile_data'] = [];
$GLOBALS['bio_wp_descriptions'] = [];
$GLOBALS['bio_relationships'] = [];
$GLOBALS['bio_metrics'] = [ 'xprofile_data_reads' => 0, 'xprofile_field_reads' => 0, 'meta_prime_calls' => 0, 'author_reads' => 0, 'relationship_reads' => 0 ];

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['bio_filters'][ $hook ][ (int) $priority ][] = [ $callback, (int) $accepted_args ];
	return true;
}
function remove_filter( $hook, $callback, $priority = 10 ) { return true; }
function apply_filters( $hook, $value, ...$args ) {
	$priorities = array_keys( $GLOBALS['bio_filters'][ $hook ] ?? [] );
	sort( $priorities );
	foreach ( $priorities as $priority ) {
		foreach ( $GLOBALS['bio_filters'][ $hook ][ $priority ] ?? [] as [ $callback, $accepted_args ] ) {
			$value = call_user_func_array( $callback, array_slice( array_merge( [ $value ], $args ), 0, max( 1, $accepted_args ) ) );
		}
	}
	return $value;
}
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['bio_actions'][ $hook ][ (int) $priority ][] = [ $callback, (int) $accepted_args ];
	return true;
}
function biography_fire_action( string $hook, ...$args ): void {
	$priorities = array_keys( $GLOBALS['bio_actions'][ $hook ] ?? [] );
	sort( $priorities );
	foreach ( $priorities as $priority ) {
		foreach ( $GLOBALS['bio_actions'][ $hook ][ $priority ] ?? [] as [ $callback, $accepted_args ] ) {
			call_user_func_array( $callback, array_slice( $args, 0, max( 1, $accepted_args ) ) );
		}
	}
}
function get_current_user_id() { return 0; }
function is_admin() { return false; }
function is_user_logged_in() { return false; }
function get_current_blog_id() { return 1; }
function determine_locale() { return 'en_GB'; }
function get_locale() { return 'en_GB'; }
function iarf_user_is_site_administrator( $user_id ) { unset( $user_id ); return false; }
function bp_is_active( $component ) { return 'friends' === $component; }
function friends_get_friend_user_ids( $user_id ) { unset( $user_id ); return []; }
function bp_xprofile_fullname_field_id() { return 1; }
function xprofile_get_field_data( $field, $user_id = 0, $multi_format = 'array' ) {
	$GLOBALS['bio_metrics']['xprofile_data_reads']++;
	$value = $GLOBALS['bio_profile_data'][ (int) $field ][ (int) $user_id ] ?? '';
	return is_array( $value ) && 'comma' === $multi_format ? implode( ', ', $value ) : $value;
}
function buddypress() {
	return (object) [
		'profile' => (object) [
			'table_name_fields' => 'wp_bp_xprofile_fields',
			'table_name_meta'   => 'wp_bp_xprofile_meta',
			'table_name_data'   => 'wp_bp_xprofile_data',
		],
	];
}
function update_meta_cache( $meta_type, $object_ids ) {
	unset( $meta_type, $object_ids );
	$GLOBALS['bio_metrics']['meta_prime_calls']++;
	return [];
}
function get_user_meta( $user_id, $meta_key = '', $single = false ) {
	unset( $single );
	$user_id = (int) $user_id;
	$failed = ! empty( $GLOBALS['bio_fail_levels'][ $user_id ] );
	if ( '' === $meta_key ) {
		return $failed ? [] : [ 'nickname' => [ [ 'Somebody' ] ] ];
	}
	if ( $failed || 'bp_xprofile_visibility_levels' !== $meta_key ) {
		return '';
	}
	return $GLOBALS['bio_levels'][ $user_id ] ?? '';
}
function get_the_author_meta( $field, $user_id = false ) {
	if ( 'description' !== $field ) return '';
	return (string) apply_filters( 'get_the_author_description', $GLOBALS['bio_wp_descriptions'][ (int) $user_id ] ?? '', (int) $user_id, $user_id );
}
function maybe_unserialize( $value ) { return $value; }
function get_userdata( $user_id ) {
	return (object) [ 'display_name' => 'User ' . (int) $user_id, 'user_nicename' => 'user-' . (int) $user_id ];
}
function get_avatar_url( $user_id, $args = [] ) { unset( $args ); return 'https://example.test/avatar/' . (int) $user_id; }
function free_library_get_local_file_url( $path ) { return 'https://example.test/uploads/' . (string) $path; }
function free_library_get_author_permalink( $slug ) { return 'https://example.test/authors/' . rawurlencode( (string) $slug ) . '/'; }
function home_url( $path = '' ) { return 'https://example.test' . (string) $path; }
function get_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['bio_options'] ) ? $GLOBALS['bio_options'][ $key ] : $default; }
function update_option( $key, $value, $autoload = null ) { unset( $autoload ); $GLOBALS['bio_options'][ $key ] = $value; return true; }
function wp_generate_uuid4() { static $n = 0; return 'version-' . ++$n; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ?: ''; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_kses_post( $value ) { return preg_replace( '#<script\b.*?</script>#is', '', (string) $value ); }
function esc_url_raw( $value ) { return trim( (string) $value ); }
function wp_trim_words( $text, $count = 55, $more = null ) { return (string) $text; }
function wp_strip_all_tags( $text ) { return strip_tags( (string) $text ); }
function wpautop( $text ) { return '<p>' . (string) $text . '</p>'; }
function get_user_by( $field, $value ) { unset( $field ); return (object) [ 'display_name' => 'Contact ' . (int) $value, 'user_nicename' => 'contact-' . (int) $value ]; }
function bp_members_get_user_url( $user_id ) { return 'https://example.test/network/members/' . (int) $user_id . '/'; }
function bp_core_fetch_avatar( $args ) { unset( $args ); return '<img />'; }
function wp_cache_get( $key, $group = '' ) { return $GLOBALS['bio_cache'][ $group ][ $key ] ?? false; }
function wp_cache_set( $key, $value, $group = '', $expire = 0 ) { unset( $expire ); $GLOBALS['bio_cache'][ $group ][ $key ] = $value; return true; }
function wp_cache_delete( $key, $group = '' ) {
	unset( $GLOBALS['bio_cache'][ $group ][ $key ] );
	return true;
}

final class Biography_Test_WPDB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $query_count = 0;
	public array $queries = [];
	public bool $fail_fields = false;
	public bool $fail_authors = false;

	public function prepare( string $query, ...$arguments ): string {
		if ( 1 === count( $arguments ) && is_array( $arguments[0] ) ) {
			$arguments = array_values( $arguments[0] );
		}
		$index = 0;
		return preg_replace_callback( '/%([dsi])/', static function ( array $match ) use ( $arguments, &$index ): string {
			$value = $arguments[ $index++ ] ?? '';
			if ( 'd' === $match[1] ) return (string) (int) $value;
			if ( 'i' === $match[1] ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
			return "'" . str_replace( "'", "''", (string) $value ) . "'";
		}, $query );
	}

	/** The site has not said which field it is: by type first, then by name. */
	public function get_var( string $query ) {
		$this->query_count++;
		$this->last_error = '';
		if ( ! str_contains( $query, "type = 'wp-biography' OR name IN" ) ) throw new RuntimeException( 'Unexpected query.' );
		$GLOBALS['bio_metrics']['xprofile_field_reads']++;
		if ( $this->fail_fields ) {
			$this->last_error = 'Synthetic field list failure';
			return null;
		}
		foreach ( $GLOBALS['bio_field_types'] as $id => $type ) if ( 'wp-biography' === $type ) return (string) $id;
		foreach ( $GLOBALS['bio_field_names'] as $id => $name ) if ( str_contains( $query, "'" . $name . "'" ) ) return (string) $id;
		return null;
	}

	public function get_results( string $query, $output = null ) {
		unset( $output );
		$this->query_count++;
		$this->queries[] = $query;
		$this->last_error = '';
		if ( str_contains( $query, 'FROM wp_bp_xprofile_fields f' ) ) {
			if ( ! empty( $GLOBALS['bio_fail_visibility_fields'] ) ) {
				$GLOBALS['bio_metrics']['visibility_field_read_failures'] = ( $GLOBALS['bio_metrics']['visibility_field_read_failures'] ?? 0 ) + 1;
				$this->last_error = 'Synthetic visibility field list failure';
				return [];
			}
			$rows = [];
			foreach ( $GLOBALS['bio_fields_meta'] as $field_id => $meta ) {
				$type = $GLOBALS['bio_field_types'][ $field_id ] ?? 'textbox';
				if ( [] === $meta ) {
					$rows[] = (object) [ 'id' => (string) $field_id, 'type' => $type, 'meta_key' => null, 'meta_value' => null ];
					continue;
				}
				foreach ( $meta as $key => $value ) {
					$rows[] = (object) [ 'id' => (string) $field_id, 'type' => $type, 'meta_key' => $key, 'meta_value' => $value ];
				}
			}
			return $rows;
		}
		if ( str_contains( $query, 'FROM wp_free_library_authors WHERE id IN' ) ) {
			$GLOBALS['bio_metrics']['author_reads']++;
			if ( $this->fail_authors ) {
				$this->last_error = 'Synthetic author read failure';
				return [];
			}
			$ids = [];
			if ( preg_match( '/id IN \(([^)]+)\)/', $query, $match ) ) $ids = array_map( 'intval', explode( ',', $match[1] ) );
			$rows = [];
			foreach ( $ids as $id ) {
				if ( isset( $GLOBALS['bio_authors_table'][ $id ] ) ) {
					$rows[] = (object) $GLOBALS['bio_authors_table'][ $id ];
				}
			}
			return $rows;
		}
		if ( str_contains( $query, 'FROM wp_iarf_lms_course_contributors r' ) || str_contains( $query, 'FROM wp_iarf_lms_syllabus_contributors r' ) ) {
			$GLOBALS['bio_metrics']['relationship_reads']++;
			$rows = [];
			foreach ( $GLOBALS['bio_relationships'] as $row ) {
				if ( str_contains( $query, 'syllabus_contributors' ) ) {
					$row['grant_access'] = 0;
					$row['receive_notifications'] = 0;
				}
				$rows[] = (object) $row;
			}
			return $rows;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone fixture diagnostic.
		throw new RuntimeException( 'Unexpected biography fixture query: ' . $query );
	}
}
$GLOBALS['wpdb'] = new Biography_Test_WPDB();

// What inc/helpers.php answers: a failed read is "managed, no revision", never "no such field".
function iarf_get_profile_semantic_fields(): array {
	$failed = [ 'managed' => true, 'fields' => [], 'catalogue_revision' => null ];
	try {
		$snapshot = ( new IARF_Profile_Manager_Module() )->catalogue()->snapshot();
	} catch ( Throwable $error ) {
		return $failed;
	}
	if ( is_wp_error( $snapshot ) ) return $failed;
	$fields = [];
	foreach ( $snapshot['fields'] as $field ) if ( null !== $field['semantic_role'] ) $fields[ $field['semantic_role'] ] = $field;
	return $fields
		? [ 'managed' => true, 'fields' => $fields, 'catalogue_revision' => 'revision' ]
		: [ 'managed' => false, 'fields' => [], 'catalogue_revision' => null ];
}
final class Test_Public_Biography_Catalogue {
	public static $snapshot = null;
	public static $fail = false;
	public static $throw = false;
	public function snapshot() {
		if ( self::$throw ) throw new RuntimeException( 'Catalogue failure' );
		if ( self::$fail ) return new WP_Error( 'profile_native_unavailable', 'Unavailable.' );
		return self::$snapshot;
	}
}
final class IARF_Profile_Manager_Module {
	public function catalogue() { return new Test_Public_Biography_Catalogue(); }
}
final class IARF_LMS_Access_Policy {
	public static function is_course_manager( $course, $user_id ) { unset( $course, $user_id ); return false; }
	public static function can_manage( $course, $user_id ) { unset( $course, $user_id ); return false; }
}
final class IARF_Cal_Database {
	public static function current_user_has_member_access() { return false; }
	public static function get_event_organisers( $event ) { unset( $event ); return []; }
	public static function get_event_tags( $event_id ) { unset( $event_id ); return []; }
}
final class IARF_Cal_Protected_Media {
	public static function apply_to_event( $event ) { return $event; }
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/site-values.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/avatar-privacy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-visibility.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-public-biography.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-contributor-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/traits/trait-iarf-cal-display-projection.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-helpers.php';

IARF_Profile_Visibility::register_hooks();
IARF_Profile_Public_Biography::register_hooks();

final class Biography_Event_Fixture {
	use IARF_Cal_Display_Projection_Trait;
	private static function normalize_image_position( $position ) { return $position; }
	private static function resolve_attachment_id_from_image_url( $url ) { unset( $url ); return 0; }
	private static function get_event_image_variants( $id ) { unset( $id ); return []; }
	private static function get_event_image_variants_from_local_url( $url ) { unset( $url ); return []; }
	private static function apply_public_event_image_delivery( $event, $id ) { unset( $id ); return $event; }
	private static function get_event_url( $event ) { return 'https://example.test/event/' . (int) $event->id; }
	private static function get_google_calendar_url( $event ) { return 'https://example.test/google/' . (int) $event->id; }
	private static function get_ics_url( $event ) { return 'https://example.test/ics/' . (int) $event->id; }
}

$failures = [];
$checks = 0;
function bio_assert( bool $condition, string $message ): void {
	global $failures, $checks;
	$checks++;
	if ( ! $condition ) {
		$failures[] = $message;
	}
}

function bio_forget_authors(): void {
	( new ReflectionProperty( IARF_Profile_Public_Biography::class, 'authors' ) )->setValue( null, [] );
}
function bio_reset(): void {
	bio_forget_authors();
	bio_reset_visibility_fields();
	Test_Public_Biography_Catalogue::$fail = false;
	Test_Public_Biography_Catalogue::$throw = false;
	$GLOBALS['bio_fail_fields'] = false;
	$GLOBALS['bio_metrics'] = [ 'xprofile_data_reads' => 0, 'xprofile_field_reads' => 0, 'meta_prime_calls' => 0, 'author_reads' => 0, 'relationship_reads' => 0 ];
	$wpdb = $GLOBALS['wpdb'];
	$wpdb->query_count = 0;
	$wpdb->queries = [];
	$wpdb->last_error = '';
}
function bio_reset_visibility_fields(): void {
	biography_fire_action( 'xprofile_fields_saved_field' );
}
function bio_snapshot_for( int $field_id, string $name, ?string $role = 'bio' ): array {
	return [
		'fields' => [
			'buddypress.' . $field_id => [
				'source'        => [ 'provider' => 'buddypress', 'field_id' => $field_id ],
				'semantic_role' => $role,
				'kind'          => 'textarea',
				'name'          => $name,
			],
		],
	];
}

// Visibility metadata: name field plus our biography field.
$GLOBALS['bio_fields_meta'] = [
	1  => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ],
	20 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
];
$GLOBALS['bio_field_names'] = [ 1 => 'Full Name', 20 => 'Biography' ];
$GLOBALS['bio_profile_data'] = [ 20 => [] ];
$GLOBALS['bio_authors_table'] = [
	42 => [ 'id' => 42, 'author_type' => 'network', 'network_user_id' => 101, 'override_bio' => 0, 'bio' => 'Unused text on the record' ],
	43 => [ 'id' => 43, 'author_type' => 'custom', 'network_user_id' => 0, 'override_bio' => 0, 'bio' => 'Text on the custom record' ],
	44 => [ 'id' => 44, 'author_type' => 'network', 'network_user_id' => 101, 'override_bio' => 1, 'bio' => 'Typed instead of the profile' ],
];
$GLOBALS['bio_wp_descriptions'] = [];
$GLOBALS['bio_levels'] = [];
$GLOBALS['bio_fail_levels'] = [];

// Public, loggedin, friends and adminsonly stored levels, plus a field default.
Test_Public_Biography_Catalogue::$snapshot = bio_snapshot_for( 20, 'Renamed narrative field', 'bio' );
$GLOBALS['bio_profile_data'][20] = [ 101 => 'Public biography', 102 => 'Logged in biography', 103 => 'Friends biography', 104 => 'Admin biography', 105 => '', 106 => 'Unreadable levels biography' ];
$GLOBALS['bio_levels'] = [
	101 => [ 20 => 'public' ],
	102 => [ 20 => 'loggedin' ],
	103 => [ 20 => 'friends' ],
	104 => [ 20 => 'adminsonly' ],
	105 => [ 20 => 'public' ],
	106 => [ 20 => 'public' ],
];
$GLOBALS['bio_wp_descriptions'] = [ 104 => 'WordPress private description', 105 => 'WordPress fallback description', 106 => 'WordPress unreadable fallback' ];
bio_reset();
bio_assert( 'Public biography' === IARF_Profile_Public_Biography::for_user( 101 ), 'a public stored level must be visible' );
bio_assert( '' === IARF_Profile_Public_Biography::for_user( 102 ), 'a loggedin stored level must be hidden from a visitor' );
bio_assert( '' === IARF_Profile_Public_Biography::for_user( 103 ), 'a friends stored level must be hidden from a visitor' );
bio_assert( '' === IARF_Profile_Public_Biography::for_user( 104 ), 'an adminsonly stored level must hide the biography and not fall back to WordPress description' );
bio_assert( 'WordPress fallback description' === IARF_Profile_Public_Biography::for_user( 105 ), 'a visible empty field must fall back to the WordPress description' );
$GLOBALS['bio_fail_levels'] = [ 106 => true ];
bio_assert( '' === IARF_Profile_Public_Biography::for_user( 106 ), 'unreadable levels must return nothing and no WordPress description fallback' );
$GLOBALS['bio_fail_levels'] = [];

// A visibility field list that cannot be read maps the member to null.
$GLOBALS['bio_fail_visibility_fields'] = true;
bio_reset();
bio_reset_visibility_fields();
$GLOBALS['bio_wp_descriptions'][110] = 'WordPress unreadable field list fallback';
bio_assert( '' === IARF_Profile_Public_Biography::for_user( 110 ), 'a null visibility result must return nothing and no WordPress description fallback' );
$GLOBALS['bio_fail_visibility_fields'] = false;
bio_reset_visibility_fields();

// Field default controls when the member has no stored choice.
$GLOBALS['bio_fields_meta'][20] = [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'allowed' ];
bio_reset_visibility_fields();
$GLOBALS['bio_levels'][107] = [];
$GLOBALS['bio_profile_data'][20][107] = 'Default hidden biography';
$GLOBALS['bio_wp_descriptions'][107] = 'WordPress default fallback';
bio_reset();
bio_assert( '' === IARF_Profile_Public_Biography::for_user( 107 ), 'a hidden field default must hide the biography without a description fallback' );
$GLOBALS['bio_levels'][107] = [ 20 => 'public' ];
bio_reset();
bio_assert( 'Default hidden biography' === IARF_Profile_Public_Biography::for_user( 107 ), 'a stored public level must override a hidden field default' );
$GLOBALS['bio_fields_meta'][20] = [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ];
bio_reset_visibility_fields();

// Catalogue unreadable: both a returned error and a thrown exception fail closed
// even when an older English-named field exists.
$GLOBALS['bio_field_names'][20] = 'Bio';
bio_reset();
Test_Public_Biography_Catalogue::$fail = true;
bio_assert( '' === IARF_Profile_Public_Biography::for_user( 101 ), 'a catalogue that returns an error must return an empty string' );
Test_Public_Biography_Catalogue::$fail = false;
Test_Public_Biography_Catalogue::$throw = true;
bio_assert( '' === IARF_Profile_Public_Biography::for_user( 101 ), 'a catalogue that throws must return an empty string' );
Test_Public_Biography_Catalogue::$throw = false;
$GLOBALS['bio_field_names'][20] = 'Biography';
Test_Public_Biography_Catalogue::$snapshot = bio_snapshot_for( 20, 'Renamed narrative field', 'bio' );
bio_reset();

// Renamed field is found by semantic role, not its English name.
bio_assert( 'Public biography' === IARF_Profile_Public_Biography::for_user( 101 ), 'a renamed biography field must be found by its semantic role' );

// Roles are bound but there is no biography field: use the WordPress description.
Test_Public_Biography_Catalogue::$snapshot = [
	'fields' => [
		'buddypress.20' => [
			'source'        => [ 'provider' => 'buddypress', 'field_id' => 20 ],
			'semantic_role' => 'region',
			'kind'          => 'text',
			'name'          => 'Renamed narrative field',
		],
	],
];
$GLOBALS['bio_wp_descriptions'][108] = 'Site without biography field description';
bio_reset();
bio_assert( 'Site without biography field description' === IARF_Profile_Public_Biography::for_user( 108 ), 'a site with no biography field must use the WordPress description' );
Test_Public_Biography_Catalogue::$snapshot = bio_snapshot_for( 20, 'Renamed narrative field', 'bio' );

// No roles bound: fall back to the established English field names.
Test_Public_Biography_Catalogue::$snapshot = bio_snapshot_for( 20, 'Renamed narrative field', null );
$GLOBALS['bio_field_names'][20] = 'Biography';
bio_reset();
bio_assert( 'Public biography' === IARF_Profile_Public_Biography::for_user( 101 ), 'with no roles bound the existing English field name must be used' );
$GLOBALS['bio_field_names'][20] = 'Narrative';
bio_reset();
bio_reset_visibility_fields();
$GLOBALS['bio_wp_descriptions'][109] = 'No biography field by name description';
bio_assert( 'No biography field by name description' === IARF_Profile_Public_Biography::for_user( 109 ), 'with no roles bound and no matching English field name the WordPress description must be used' );
$GLOBALS['wpdb']->fail_fields = true;
$GLOBALS['bio_wp_descriptions'][101] = 'WordPress text behind a failed lookup';
bio_reset();
bio_reset_visibility_fields();
bio_assert( '' === IARF_Profile_Public_Biography::for_user( 101 ), 'an unreadable fallback field list must fail closed' );
$GLOBALS['wpdb']->fail_fields = false;
$GLOBALS['bio_field_names'][20] = 'Biography';
Test_Public_Biography_Catalogue::$snapshot = bio_snapshot_for( 20, 'Renamed narrative field', 'bio' );
bio_reset();
bio_reset_visibility_fields();

// A site that has bound nothing, in another language: BuddyPress's own biography field is the one.
Test_Public_Biography_Catalogue::$snapshot = bio_snapshot_for( 20, 'Biographie', null );
$GLOBALS['bio_field_names'][20] = 'Biographie';
$GLOBALS['bio_field_types'] = [ 20 => 'wp-biography' ];
$GLOBALS['bio_levels'][111] = [ 20 => 'adminsonly' ];
$GLOBALS['bio_wp_descriptions'][111] = 'Description behind a hidden field';
bio_reset();
bio_assert( '' === IARF_Profile_Public_Biography::for_user( 111 ), 'BuddyPress biography field must be found by type when no role is bound' );
bio_assert( true === apply_filters( 'profile_field_on_public_pages', false, 20 ) && false === apply_filters( 'profile_field_on_public_pages', false, 21 ), 'the field that public pages print is known as such without a role, and no other' );
$GLOBALS['bio_field_types'] = [];
$GLOBALS['bio_field_names'][20] = 'Biography';
Test_Public_Biography_Catalogue::$snapshot = bio_snapshot_for( 20, 'Renamed narrative field', 'bio' );
bio_reset();
bio_assert( '' === IARF_Profile_Public_Biography::for_user( 0 ), 'nobody has no biography' );

// Course contributor formatting: live profile bio, override kept, hidden blocks fallback.
$GLOBALS['bio_levels'][101] = [ 20 => 'public' ];
$GLOBALS['bio_profile_data'][20][101] = 'Public biography';
$GLOBALS['bio_relationships'] = [
	[
		'id' => 1, 'course_id' => 7, 'syllabus_id' => 9, 'library_author_id' => 42, 'role' => 'instructor',
		'name' => 'Network Person', 'display_name' => '', 'slug' => 'network-person', 'author_type' => 'network',
		'entity_type' => 'person', 'network_user_id' => 101, 'bio' => 'Stored old biography', 'override_bio' => 0,
		'photo_path' => '', 'override_photo' => 1, 'sort_order' => 0, 'grant_access' => 1, 'receive_notifications' => 0,
	],
	[
		'id' => 2, 'course_id' => 7, 'syllabus_id' => 9, 'library_author_id' => 43, 'role' => 'speaker',
		'name' => 'Override Person', 'display_name' => '', 'slug' => 'override-person', 'author_type' => 'network',
		'entity_type' => 'person', 'network_user_id' => 101, 'bio' => 'Typed course override', 'override_bio' => 1,
		'photo_path' => '', 'override_photo' => 1, 'sort_order' => 1, 'grant_access' => 0, 'receive_notifications' => 0,
	],
];
bio_reset();
$service = new IARF_LMS_Contributor_Service();
$course_rows = $service->get_for_courses( [ 7 ] )[7]['contributors'];
bio_assert( 'Public biography' === $course_rows[0]['bio'], 'course contributor must show the visitor-readable profile biography' );
bio_assert( 'Typed course override' === $course_rows[1]['bio'], 'a typed override_bio must stay unchanged' );
$GLOBALS['bio_levels'][101] = [ 20 => 'adminsonly' ];
$GLOBALS['bio_wp_descriptions'][101] = 'WordPress course fallback';
$hidden_rows = $service->get_for_courses( [ 7 ] )[7]['contributors'];
bio_assert( '' === $hidden_rows[0]['bio'], 'a hidden course contributor biography must not fall back to the old stored copy or WordPress description' );
bio_assert( 'Typed course override' === $hidden_rows[1]['bio'], 'a typed override_bio must stay visible when the profile field is hidden' );

// Published courses keep a copy. It is refreshed when the page is shown.
$stored = static fn( int $author_id, ?string $type, string $bio = 'Old stored copy' ): array => [ 'library_author_id' => $author_id, 'name' => 'Somebody', 'photo_url' => '', 'profile_url' => '', 'role' => 'instructor', 'bio' => $bio, 'network_user_id' => 'network' === $type ? 101 : 0 ] + ( null === $type ? [] : [ 'author_type' => $type ] );
$published = static function ( array $row ) use ( $service ): object {
	$course = (object) [ 'id' => 7, 'status' => 'published', '_iarf_published_relationships' => [ 'contributors' => [ $row ], 'organisers' => [ $row ] ] ];
	return $service->attach_to_courses( [ $course ], 0 )[0];
};
$GLOBALS['bio_levels'][101] = [ 20 => 'public' ];
bio_reset();
$course = $published( $stored( 42, 'network' ) );
bio_assert( [ 'Public biography', 'Public biography', 'Public biography' ] === [ $course->contributors[0]['bio'], $course->organisers[0]['bio'], $course->instructor['full_bio'] ], 'a published course must show the current biography' );
$GLOBALS['bio_levels'][101] = [ 20 => 'adminsonly' ];
$course = $published( $stored( 42, 'network' ) );
bio_assert( [ '', '', '', '' ] === [ $course->contributors[0]['bio'], $course->organisers[0]['bio'], $course->instructor['full_bio'], $course->instructor['bio'] ], 'hiding the field must empty a published course without republishing' );
$instructs = static function ( array $row, int $viewer ) use ( $service ): bool {
	$course = (object) [ 'id' => 7, 'status' => 'published', '_iarf_published_relationships' => [ 'contributors' => [ $row ], 'organisers' => [] ] ];
	return $service->attach_to_courses( [ $course ], $viewer )[0]->is_instructor;
};
bio_assert( $instructs( $stored( 42, 'network' ), 101 ) && ! $instructs( $stored( 42, 'network' ), 102 ), 'the first contributor is the instructor, and only they' );
bio_assert( ! $instructs( $stored( 43, 'custom' ), 0 ), 'a visitor is not the instructor of a course whose first contributor has no account' );
$empty = $service->attach_to_courses( [ (object) [ 'id' => 7, 'status' => 'published', '_iarf_published_relationships' => [] ] ], 0 )[0];
bio_assert( 2 === count( $empty->contributors ), 'a course published before contributors were stored must still show them' );

// Which stored copies are trusted. The member hides the profile field throughout.
$copy = static fn( array $row ): string => IARF_Profile_Public_Biography::refresh( [ $row ] )[0]['bio'];
bio_reset();
bio_assert( 'Old stored copy' === $copy( $stored( 0, null ) ), 'a person entered by hand must keep their text' );
bio_assert( 'Old stored copy' === $copy( $stored( 43, 'custom' ) ), 'an author who never was a member must keep the published text' );
bio_assert( 'Text on the custom record' === $copy( $stored( 43, null ) ), 'an event copy that does not say who it is about must use the author record' );
bio_assert( 'Text on the custom record' === $copy( $stored( 43, 'network' ) ), 'an author who used to be a member must not keep the profile text' );
bio_assert( 'Typed instead of the profile' === $copy( $stored( 44, 'network' ) ), 'text typed instead of the profile must be shown' );
bio_assert( '' === $copy( $stored( 42, 'custom' ) ), 'an author who became a member must follow the profile' );
bio_assert( '' === $copy( $stored( 99, null ) ) && '' === $copy( $stored( 99, 'network' ) ), 'without an author record a copy that may come from a profile must not be shown' );
bio_assert( '' === $copy( $stored( 0, 'network' ) ), 'a member copy without an author must not be shown' );
$GLOBALS['bio_levels'][101] = [ 20 => 'public' ];
bio_assert( 'Public biography' === $copy( $stored( 99, 'network' ) ), 'a copy whose author record was merged away must still follow its member' );
$GLOBALS['bio_levels'][101] = [ 20 => 'adminsonly' ];

// WordPress's own author biography follows the same choice.
$embedded = static fn( int $id ): string => apply_filters( 'rest_prepare_user', new WP_REST_Response( [ 'id' => $id, 'description' => 'WordPress text' ] ), new WP_User( $id ), null )->get_data()['description'];
$GLOBALS['bio_wp_descriptions'][101] = $GLOBALS['bio_wp_descriptions'][102] = 'WordPress text';
$GLOBALS['bio_levels'][102] = [ 20 => 'public' ];
bio_assert( '' === get_the_author_meta( 'description', 101 ) && 'WordPress text' === get_the_author_meta( 'description', 102 ), 'themes must not print the WordPress biography of a member who hid theirs' );
bio_assert( '' === $embedded( 101 ) && 'WordPress text' === $embedded( 102 ), 'an embedded author must not carry a hidden biography' );
$GLOBALS['bio_editor_of'] = 101;
bio_assert( 'WordPress text' === $embedded( 101 ), 'a member must still read their own account' );
$GLOBALS['bio_editor_of'] = 0;
bio_reset();
$GLOBALS['wpdb']->fail_authors = true;
bio_assert( '' === $copy( $stored( 42, null ) ) && '' === $copy( $stored( 42, 'network' ) ), 'an unreadable author record must not bring the stored copy back' );
bio_assert( 'Old stored copy' === $copy( $stored( 43, 'custom' ) ), 'an unreadable author record must not empty text that never came from a profile' );
$GLOBALS['wpdb']->fail_authors = false;
$GLOBALS['bio_levels'][101] = [ 20 => 'public' ];
$GLOBALS['bio_profile_data'][20][101] = 'Safe<script>alert(1)</script> text';
bio_reset();
bio_assert( 'Safe text' === $copy( $stored( 42, null ) ), 'a refreshed biography must be cleaned like a stored one' );
$GLOBALS['bio_profile_data'][20][101] = 'Public biography';
$odd = [ 'contributors' => null, 'organisers' => [ 'text', $stored( 42, 'network' ) ], 'note' => 'x' ];
$odd_result = IARF_Profile_Public_Biography::refresh_lists( $odd );
bio_assert( null === $odd_result['contributors'] && 'text' === $odd_result['organisers'][0] && 'Public biography' === $odd_result['organisers'][1]['bio'], 'odd stored shapes must pass through' );
bio_reset();
IARF_Profile_Public_Biography::refresh_lists( [ [ $stored( 42, null ) ], [ $stored( 43, null ), $stored( 44, null ) ], [ $stored( 42, null ) ] ] );
bio_assert( 1 === $GLOBALS['bio_metrics']['author_reads'], 'the authors of all lists must be read in one query' );

// Event display: contact and stored contributor bios follow the current visitor view.
$GLOBALS['bio_levels'][101] = [ 20 => 'public' ];
$event = (object) [
	'id' => 30, 'event_type' => 'single', 'status' => 'approved', 'title' => 'Event', 'description' => '',
	'start_date' => '2026-10-20 10:00:00', 'end_date' => '2026-10-20 11:00:00', 'event_timezone' => '',
	'image_id' => 0, 'image_url' => 'https://example.test/img.jpg', 'image_width' => 100, 'image_height' => 100,
	'contact_user_id' => 101, 'source_type' => '', 'source_id' => 0, 'source_sub_id' => 0,
	'contributors' => json_encode( [ [ 'library_author_id' => 42, 'role' => 'instructor', 'name' => 'Network Person', 'photo_url' => '', 'bio' => 'Old stored event biography', 'profile_url' => '' ] ] ),
];
$event_template = clone $event;
bio_reset();
$prepared = Biography_Event_Fixture::prepare_event_for_display( $event );
bio_assert( 'Public biography' === $prepared->contact_bio, 'event contact must use the visitor-readable biography' );
bio_assert( 'Public biography' === $prepared->contributors[0]['bio'], 'a stored event contributor copy must be rebuilt at display time' );
$event_photos = clone $event_template;
$event_photos->contributors = json_encode( [ [ 'name' => 'Old Copy', 'photo_url' => '//www.gravatar.com/avatar/0123456789abcdef0123456789abcdef?s=300' ], [ 'name' => 'Own Photo', 'photo_url' => 'https://example.test/ada.jpg' ] ] );
$prepared_photos = Biography_Event_Fixture::prepare_event_for_display( $event_photos );
bio_assert( [ '', 'https://example.test/ada.jpg' ] === array_column( $prepared_photos->contributors, 'photo_url' ), 'a Gravatar address stored with an event must not reach its reader' );
$GLOBALS['bio_levels'][101] = [ 20 => 'adminsonly' ];
$event_hidden = clone $event_template;
bio_reset();
$prepared_hidden = Biography_Event_Fixture::prepare_event_for_display( $event_hidden );
bio_assert( '' === $prepared_hidden->contact_bio, 'hidden event contact biography must be empty without WordPress description fallback' );
bio_assert( '' === $prepared_hidden->contributors[0]['bio'], 'a stored event contributor bio must hide after the level changes without republishing' );

// Cached public answers hold biographies, so a changed level must retire them, and nothing else may.
$answer = static fn(): string => iarf_cal_public_cache_key( 'rest_events', [ 'page' => 1 ] );
$before = $answer();
iarf_cal_public_cache_set( $before, [ 'data' => [ [ 'contact_bio' => 'Public biography' ] ] ] );
biography_fire_action( 'updated_user_meta', 1, 101, 'last_activity', 'now' );
bio_assert( $before === $answer() && is_array( iarf_cal_public_cache_get( $answer() ) ), 'other account data must not retire cached events' );
foreach ( [ 'added_user_meta', 'updated_user_meta', 'deleted_user_meta' ] as $hook ) {
	$before = $answer();
	iarf_cal_public_cache_set( $before, [ 'data' => [] ] );
	biography_fire_action( $hook, 1, 101, 'bp_xprofile_visibility_levels', [ 20 => 'adminsonly' ] );
	bio_assert( $before !== $answer() && false === iarf_cal_public_cache_get( $answer() ), $hook . ' of the levels must retire cached events' );
}
foreach ( [ 'xprofile_fields_saved_field', 'updated_xprofile_field_meta' ] as $hook ) {
	$before = $answer();
	biography_fire_action( $hook );
	bio_assert( $before !== $answer(), $hook . ' may change the default level and must retire cached events' );
}

if ( $failures ) {
	fwrite( STDERR, "Profile public biography test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output contains integer counters only.
echo 'Profile public biography test passed (' . $checks . " checks).\n";
