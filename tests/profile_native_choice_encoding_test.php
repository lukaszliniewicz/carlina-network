<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		public function __construct(
			private string $code = '',
			private string $message = '',
			private mixed $data = null
		) {}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data(): mixed {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $value ): bool {
		return $value instanceof WP_Error;
	}
}

function get_userdata( int $user_id ): object|false {
	return $user_id > 0 ? (object) [ 'ID' => $user_id ] : false;
}

function bp_xprofile_get_field_types(): array {
	return [ 'selectbox' => true, 'radio' => true, 'multiselectbox' => true, 'checkbox' => true, 'textbox' => true, 'wp-textbox' => true ];
}

function bp_xprofile_get_wp_user_keys(): array {
	return [ 'description' ];
}

function bp_xprofile_create_field_type( string $type ): object|false {
	$field = $GLOBALS['profile_native_choice_fields'][ (int) ( $GLOBALS['profile_native_choice_type_lookup'][ $type ] ?? 0 ) ] ?? null;
	return is_object( $field ) ? $field->type_obj : false;
}

function xprofile_get_field( int $field_id, $user_id = null, bool $get_data = true ): object|false {
	$GLOBALS['profile_native_choice_events']['field_reads']++;
	$field = $GLOBALS['profile_native_choice_fields'][ $field_id ] ?? null;
	return is_object( $field ) ? clone $field : false;
}

function xprofile_set_field_data( int $field_id, int $user_id, mixed $value, bool $required = false ): bool {
	$GLOBALS['profile_native_choice_events']['setter_calls'][] = [ $field_id, $user_id, $value, $required ];
	$field = $GLOBALS['profile_native_choice_fields'][ $field_id ] ?? null;
	if ( ! is_object( $field ) ) {
		return false;
	}
	$selected = is_array( $value ) ? $value : [ $value ];
	$allowed = array_map( static fn( $child ) => $child->name ?? null, is_array( $field->children ) ? $field->children : [] );
	foreach ( $selected as $choice ) {
		if ( ! is_string( $choice ) || ! in_array( $choice, $allowed, true ) ) {
			return false;
		}
	}
	$GLOBALS['profile_native_choice_values'][ $field_id ][ $user_id ] = is_array( $value ) ? serialize( $value ) : $value;
	return true;
}

function is_serialized( mixed $value ): bool {
	if ( ! is_string( $value ) || '' === $value ) {
		return false;
	}
	$decoded = @unserialize( $value, [ 'allowed_classes' => false ] );
	return false !== $decoded || 'b:0;' === $value;
}

final class BP_XProfile_ProfileData {
	public static function get_value_byid( int $field_id, int $user_id ): mixed {
		return $GLOBALS['profile_native_choice_values'][ $field_id ][ $user_id ] ?? '';
	}
}

final class ProfileNativeChoiceType {
	public string $wp_user_key = '';
}

final class ProfileNativeChoiceField {
	public int $id;
	public string $type;
	public ProfileNativeChoiceType $type_obj;
	public mixed $children;

	public function __construct( int $id, string $type, mixed $children, string $wp_user_key = '' ) {
		$this->id = $id;
		$this->type = $type;
		$this->children = $children;
		$this->type_obj = new ProfileNativeChoiceType();
		$this->type_obj->wp_user_key = $wp_user_key;
	}

	public function get_children(): mixed {
		return $this->children;
	}
}

if ( ! class_exists( 'BP_XProfile_Field_Type_WordPress' ) ) {
	class BP_XProfile_Field_Type_WordPress {}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-buddypress-field-adapter.php';

$GLOBALS['profile_native_choice_fields'] = [];
$GLOBALS['profile_native_choice_type_lookup'] = [];
$GLOBALS['profile_native_choice_values'] = [];
$GLOBALS['profile_native_choice_events'] = [ 'field_reads' => 0, 'setter_calls' => [] ];
$profile_native_choice_assertions = 0;

function profile_native_choice_assert( bool $condition, string $message ): void {
	global $profile_native_choice_assertions;
	++$profile_native_choice_assertions;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function profile_native_choice_error( mixed $value, string $code, int $status, string $message ): void {
	profile_native_choice_assert( is_wp_error( $value ), $message . ' (expected WP_Error)' );
	profile_native_choice_assert( $code === $value->get_error_code(), $message . ' (wrong error code)' );
	profile_native_choice_assert( $status === ( $value->get_error_data()['status'] ?? null ), $message . ' (wrong status)' );
}

function profile_native_choice_field( int $id, string $type, mixed $children, string $wp_user_key = '' ): void {
	$GLOBALS['profile_native_choice_fields'][ $id ] = new ProfileNativeChoiceField( $id, $type, $children, $wp_user_key );
	$GLOBALS['profile_native_choice_type_lookup'][ $type ] = $id;
}

function profile_native_choice_child( mixed $name ): object {
	return (object) [ 'name' => $name ];
}

$adapter = new IARF_BuddyPress_Field_Adapter();
$raw_quote = "O\\'Brien";
$raw_path = "C:\\\\Archive";
$canonical_path = "C:\\Archive";
profile_native_choice_field( 1, 'selectbox', [ profile_native_choice_child( $raw_quote ), profile_native_choice_child( 'Legacy option' ) ] );
profile_native_choice_field( 2, 'selectbox', [ profile_native_choice_child( 'Legacy option' ) ] );
profile_native_choice_field( 3, 'multiselectbox', [ profile_native_choice_child( 'first' ), profile_native_choice_child( $raw_quote ), profile_native_choice_child( $raw_path ) ] );
profile_native_choice_field( 4, 'textbox', [] );
profile_native_choice_field( 5, 'wp-textbox', [], 'description' );

profile_native_choice_assert( $raw_quote === $adapter->prepare_native_value( 1, "O'Brien" ), 'A slashed apostrophe choice must map to its exact Native option name.' );
profile_native_choice_assert( 'Legacy option' === $adapter->prepare_native_value( 2, 'Legacy option' ), 'An existing unescaped choice must remain unchanged.' );
profile_native_choice_assert(
	[ $raw_quote, 'first', $raw_quote, $raw_path ] === $adapter->prepare_native_value( 3, [ "O'Brien", 'first', "O'Brien", $canonical_path ] ),
	'Multiple selections must map in order while preserving duplicates and literal backslashes.'
);
profile_native_choice_assert( '' === $adapter->prepare_native_value( 1, '' ), 'An empty single selection must pass through.' );
profile_native_choice_assert( [] === $adapter->prepare_native_value( 3, [] ), 'An empty multiple selection must pass through.' );
profile_native_choice_assert( '' === $adapter->prepare_native_value( 3, '' ), 'An empty-string multiple selection must pass through.' );
profile_native_choice_assert( "C:\\\\Users\\\\Member" === $adapter->prepare_native_value( 4, "C:\\Users\\Member" ), 'Nonchoice text must be prepared in the form BuddyPress stores, with its backslashes doubled.' );
profile_native_choice_assert( "C:\\Users\\Member" === $adapter->prepare_native_value( 5, "C:\\Users\\Member" ), 'WordPress-backed values must pass through unchanged.' );
profile_native_choice_error( $adapter->prepare_native_value( 1, 'Unknown option' ), 'profile_native_validation_failed', 400, 'Unknown new selections must fail validation.' );
profile_native_choice_error( $adapter->prepare_native_value( 3, [ 'first', 4 ] ), 'profile_native_validation_failed', 400, 'Malformed multiple-choice shapes must fail validation.' );

$GLOBALS['profile_native_choice_values'][1][17] = $raw_quote;
profile_native_choice_assert( "O'Brien" === $adapter->read_value( 1, 17 ), 'A stored Native apostrophe choice must read back canonically.' );
$GLOBALS['profile_native_choice_values'][3][17] = serialize( [ $raw_quote, 'first', $raw_path ] );
profile_native_choice_assert( [ "O'Brien", 'first', $canonical_path ] === $adapter->read_value( 3, 17 ), 'Stored multiple Native choices must read back canonically in order.' );
$GLOBALS['profile_native_choice_values'][1][17] = "O'Brien";
profile_native_choice_assert( "O'Brien" === $adapter->read_value( 1, 17 ), 'Already-canonical saved choices must not be unslashed again.' );
$GLOBALS['profile_native_choice_values'][1][17] = 'Retired saved option';
profile_native_choice_assert( 'Retired saved option' === $adapter->read_value( 1, 17 ), 'Unknown retired saved choices must be preserved.' );
$GLOBALS['profile_native_choice_values'][4][17] = "C:\\\\Users\\\\Member";
profile_native_choice_assert( "C:\\Users\\Member" === $adapter->read_value( 4, 17 ), 'Nonchoice text readback must return its backslashes as typed.' );

$GLOBALS['profile_native_choice_events']['setter_calls'] = [];
profile_native_choice_assert( true === $adapter->write_value( 1, 17, "O'Brien", false ), 'The Native setter must accept an encoded slashed option.' );
profile_native_choice_assert( [ [ 1, 17, $raw_quote, false ] ] === $GLOBALS['profile_native_choice_events']['setter_calls'], 'The setter must receive the exact current Native option string.' );
profile_native_choice_assert( "O'Brien" === $adapter->read_value( 1, 17 ), 'A successful Native choice write must read back canonically.' );
$GLOBALS['profile_native_choice_events']['setter_calls'] = [];
$multi_canonical = [ "O'Brien", 'first', $canonical_path ];
$multi_native = [ $raw_quote, 'first', $raw_path ];
profile_native_choice_assert( true === $adapter->write_value( 3, 17, $multi_canonical, false ), 'The Native setter must accept encoded multiple options.' );
profile_native_choice_assert( [ [ 3, 17, $multi_native, false ] ] === $GLOBALS['profile_native_choice_events']['setter_calls'], 'The multiple-choice setter must receive mapped raw values in order.' );
profile_native_choice_assert( $multi_canonical === $adapter->read_value( 3, 17 ), 'A successful multiple-choice write must read back canonically.' );
$GLOBALS['profile_native_choice_events']['setter_calls'] = [];
profile_native_choice_error( $adapter->write_value( 1, 17, 'Unknown option', false ), 'profile_native_validation_failed', 400, 'Unknown options must be rejected before the Native setter.' );
profile_native_choice_assert( [] === $GLOBALS['profile_native_choice_events']['setter_calls'], 'Unknown choices must make zero Native setter calls.' );

profile_native_choice_field( 6, 'selectbox', [ profile_native_choice_child( $raw_quote ), profile_native_choice_child( "O'Brien" ) ] );
$GLOBALS['profile_native_choice_events']['setter_calls'] = [];
profile_native_choice_error( $adapter->write_value( 6, 17, "O'Brien", false ), 'profile_native_invalid_definition', 503, 'A canonical collision must fail closed.' );
profile_native_choice_assert( [] === $GLOBALS['profile_native_choice_events']['setter_calls'], 'Ambiguous choices must make zero Native setter calls.' );

profile_native_choice_field( 9, 'selectbox', [ profile_native_choice_child( $raw_quote ), profile_native_choice_child( $raw_quote ) ] );
$GLOBALS['profile_native_choice_values'][9][17] = $raw_quote;
profile_native_choice_error( $adapter->read_value( 9, 17 ), 'profile_native_invalid_definition', 503, 'An ambiguous raw-value read map must fail closed.' );

profile_native_choice_field( 7, 'selectbox', 'malformed children' );
$GLOBALS['profile_native_choice_events']['setter_calls'] = [];
profile_native_choice_error( $adapter->write_value( 7, 17, 'option', false ), 'profile_native_invalid_definition', 503, 'Malformed Native child collections must fail closed.' );
profile_native_choice_assert( [] === $GLOBALS['profile_native_choice_events']['setter_calls'], 'Malformed children must make zero Native setter calls.' );
profile_native_choice_field( 8, 'selectbox', [ profile_native_choice_child( null ) ] );
profile_native_choice_error( $adapter->prepare_native_value( 8, 'option' ), 'profile_native_invalid_definition', 503, 'Malformed Native child names must fail closed.' );

echo "Profile native choice encoding tests passed ({$profile_native_choice_assertions} assertions).\n";
