<?php

declare(strict_types=1);

// A value a member types must read back as typed after BuddyPress has stored it.
// BuddyPress saves text through wp_kses() and wp_rel_nofollow(), which add
// slashes and entities, drop the rest of a text at a '<' and write the value
// back unchanged. The stand-in below applies those same transforms to the
// values the real adapter hands to the native setter.

define( 'ABSPATH', __DIR__ );

final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function get_userdata( int $user_id ): object|false {
	return $user_id > 0 ? (object) [ 'ID' => $user_id ] : false;
}

function is_serialized( $data ): bool {
	return is_string( $data ) && 1 === preg_match( '/^(a|s|i|b|d|N|O):/', $data );
}

function bp_xprofile_get_field_types(): array {
	return [ 'textbox' => 'Textbox', 'textarea' => 'Textarea', 'checkbox' => 'Checkbox' ];
}

function xprofile_get_field( int $field_id, $user_id = null, bool $get_data = true ): object|false {
	return $GLOBALS['profile_text_fields'][ $field_id ] ?? false;
}

/** The text filter BuddyPress runs on every stored text value. */
function profile_text_stand_in_save_filter( string $text ): string {
	// wp_kses(): a backslash before a double quote is removed.
	$text = preg_replace( '%\\\\"%', '"', $text );
	// wp_kses(): the text from a '<' that does not open an allowed tag is dropped.
	$cut = strpos( $text, '<' );
	if ( false !== $cut ) {
		$text = substr( $text, 0, $cut );
	}
	// wp_kses(): an ampersand that does not start an entity is encoded, and '>' is encoded.
	$text = preg_replace( '/&(?!(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]*);)/i', '&amp;', $text );
	$text = str_replace( '>', '&gt;', $text );
	// wp_rel_nofollow() strips the slashes and then adds them back.
	return addslashes( stripslashes( $text ) );
}

function xprofile_set_field_data( int $field_id, int $user_id, mixed $value, bool $is_required = false ): bool {
	$field = $GLOBALS['profile_text_fields'][ $field_id ];
	$type = $field->type_obj;
	if ( $type->supports_options ) {
		$type->set_allowed_values( array_map( static fn( $child ) => $child->name, $field->get_children() ) );
	}
	if ( ! $type->is_valid( $value ) ) {
		return false;
	}
	if ( is_array( $value ) ) {
		$stored = serialize( array_map( 'profile_text_stand_in_save_filter', $value ) );
	} else {
		if ( '' === trim( (string) $value ) ) {
			unset( $GLOBALS['profile_text_values'][ $field_id ][ $user_id ] );
			return true;
		}
		$stored = profile_text_stand_in_save_filter( (string) $value );
	}
	$GLOBALS['profile_text_values'][ $field_id ][ $user_id ] = $stored;
	return true;
}

final class Profile_Text_Stand_In_Field_Type {
	public bool $accepts_null_value = false;
	/** @var string[] */
	public array $allowed = [];

	public function __construct( private string $regex, public bool $supports_options = false ) {
		$this->accepts_null_value = $supports_options;
	}

	public function set_allowed_values( array $values ): void {
		$this->allowed = $values;
	}

	public function is_valid( mixed $values ): bool {
		foreach ( (array) $values as $value ) {
			if ( ! is_string( $value ) || 1 !== preg_match( $this->regex, $value ) ) {
				return false;
			}
			if ( $this->supports_options && ! in_array( $value, $this->allowed, true ) ) {
				return false;
			}
		}
		return true;
	}
}

final class Profile_Text_Stand_In_Field {
	/** @param object[] $children */
	public function __construct( public int $id, public string $type, public object $type_obj, private array $children = [] ) {}

	public function get_children(): array {
		return $this->children;
	}
}

class BP_XProfile_ProfileData {
	public static function get_value_byid( int $field_id, int $user_id ): string {
		return $GLOBALS['profile_text_values'][ $field_id ][ $user_id ] ?? '';
	}
}

function maybe_unserialize( $data ): mixed {
	return is_serialized( $data ) ? unserialize( $data, [ 'allowed_classes' => false ] ) : $data;
}

function bp_get_profile_field_data( array $args ): string {
	return '';
}

final class Profile_Text_Reader_Field {
	public string $description = '';
	public bool $is_required = false;

	/** @param object[] $children */
	public function __construct( public int $id, public string $name, public string $type, public object $data, private array $children = [] ) {}

	public function get_children(): array {
		return $this->children;
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-buddypress-field-adapter.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-value-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-policy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-value-validator.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-profile-reader.php';

$GLOBALS['profile_text_failures'] = [];
$GLOBALS['profile_text_checks'] = 0;

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = '' ): string { return $text; }
}
function profile_text_assert( bool $condition, string $message ): void {
	$GLOBALS['profile_text_checks']++;
	if ( ! $condition ) {
		$GLOBALS['profile_text_failures'][] = $message;
	}
}

const PROFILE_TEXT_OWNER = 7;
const PROFILE_TEXT_BIOGRAPHY = 31;
const PROFILE_TEXT_NAME = 32;
const PROFILE_TEXT_GROUPS = 33;

$GLOBALS['profile_text_fields'] = [
	PROFILE_TEXT_NAME => new Profile_Text_Stand_In_Field( PROFILE_TEXT_NAME, 'textbox', new Profile_Text_Stand_In_Field_Type( '/^.*$/' ) ),
	PROFILE_TEXT_BIOGRAPHY => new Profile_Text_Stand_In_Field( PROFILE_TEXT_BIOGRAPHY, 'textarea', new Profile_Text_Stand_In_Field_Type( '/^.*$/m' ) ),
	PROFILE_TEXT_GROUPS => new Profile_Text_Stand_In_Field(
		PROFILE_TEXT_GROUPS,
		'checkbox',
		new Profile_Text_Stand_In_Field_Type( '/^.*$/', true ),
		[
			(object) [ 'name' => 'Peace & Justice' ],
			(object) [ 'name' => "O'Brien" ],
			(object) [ 'name' => 'Zoë' ],
		]
	),
];

$adapter = new IARF_BuddyPress_Field_Adapter();
$text_samples = [
	"O'Brien & Sons <\"quoted\">",
	'Zoë Ñúñez – Ærø',
	'Peace & Justice',
	'C:\\new\\path',
	'She said \\"yes\\"',
	'x &amp; y',
	'Religion < politics',
	'a > b',
	'<script>alert(1)</script>',
	'trailing backslash\\',
];

foreach ( $text_samples as $text ) {
	$GLOBALS['profile_text_values'] = [];
	$label = json_encode( $text, JSON_UNESCAPED_UNICODE );
	$written = $adapter->write_value( PROFILE_TEXT_NAME, PROFILE_TEXT_OWNER, $text, false );
	profile_text_assert( true === $written, "Saving {$label} must succeed." );
	$read = $adapter->read_value( PROFILE_TEXT_NAME, PROFILE_TEXT_OWNER );
	profile_text_assert( $read === $text, "Reading back {$label} must return it as typed, got " . json_encode( $read, JSON_UNESCAPED_UNICODE ) . '.' );
	profile_text_assert( IARF_Profile_Value_Service::stored_value_matches( 'text', $read, $text ), "The saved {$label} must not be reported as unsaved." );
	$stored = $GLOBALS['profile_text_values'][ PROFILE_TEXT_NAME ][ PROFILE_TEXT_OWNER ] ?? '';
	profile_text_assert( ! str_contains( $stored, '<' ), "The stored form of {$label} must not contain a raw '<'." );

	// Editing the value and saving it unchanged must not escape it again.
	$adapter->write_value( PROFILE_TEXT_NAME, PROFILE_TEXT_OWNER, $adapter->read_value( PROFILE_TEXT_NAME, PROFILE_TEXT_OWNER ), false );
	profile_text_assert( $adapter->read_value( PROFILE_TEXT_NAME, PROFILE_TEXT_OWNER ) === $text, "Saving {$label} again from the editor must not change it." );
}

// Long text keeps its line breaks, and markup typed into it stays text.
$GLOBALS['profile_text_values'] = [];
$biography = "Line one\nO'Brien & Sons\n<em>not markup</em>\r\nLast line";
profile_text_assert( true === $adapter->write_value( PROFILE_TEXT_BIOGRAPHY, PROFILE_TEXT_OWNER, $biography, false ), 'Saving long text must succeed.' );
profile_text_assert( $adapter->read_value( PROFILE_TEXT_BIOGRAPHY, PROFILE_TEXT_OWNER ) === $biography, 'Long text must read back as typed, with its line breaks.' );

// A list keeps each choice as typed, including an ampersand and an apostrophe.
$GLOBALS['profile_text_values'] = [];
$choices = [ 'Peace & Justice', "O'Brien" ];
profile_text_assert( true === $adapter->write_value( PROFILE_TEXT_GROUPS, PROFILE_TEXT_OWNER, $choices, false ), 'Saving a list must succeed.' );
profile_text_assert( $adapter->read_value( PROFILE_TEXT_GROUPS, PROFILE_TEXT_OWNER ) === $choices, 'A list must read back as typed.' );

// Sign-up keeps the prepared value in the signup record, and BuddyPress writes that value when the account is activated.
$GLOBALS['profile_text_values'] = [];
$signup_text = "O'Brien & Sons <\"quoted\">";
$prepared = $adapter->prepare_native_value( PROFILE_TEXT_NAME, $signup_text );
profile_text_assert( true === xprofile_set_field_data( PROFILE_TEXT_NAME, PROFILE_TEXT_OWNER, $prepared, false ), 'Activation must write the prepared sign-up value.' );
profile_text_assert( $adapter->read_value( PROFILE_TEXT_NAME, PROFILE_TEXT_OWNER ) === $signup_text, 'A sign-up value must read back as typed after activation.' );

// Values stored by the earlier save path, which escaped quotes and ampersands, must read back as typed.
$GLOBALS['profile_text_values'] = [ PROFILE_TEXT_NAME => [ PROFILE_TEXT_OWNER => "O\\'Brien &amp; Sons" ] ];
profile_text_assert( $adapter->read_value( PROFILE_TEXT_NAME, PROFILE_TEXT_OWNER ) === "O'Brien & Sons", 'A value stored in the escaped form must read back as typed.' );

// A value that is only spaces is empty: the validator trims it before anything is saved, so the empty value matches what is stored.
$GLOBALS['profile_text_values'] = [];
$validator = new IARF_Profile_Value_Validator( $adapter );
$note_fields = [ 'profile.note' => [ 'source' => [ 'provider' => 'buddypress', 'field_id' => PROFILE_TEXT_NAME ], 'kind' => 'text', 'native_type' => 'textbox', 'native_required' => false, 'policy' => [ 'enabled' => true, 'archived' => false, 'edit_contexts' => [ 'profile' ], 'validation' => [ 'format' => 'native' ] ] ] ];
$trimmed = $validator->validate_values( $note_fields, [ 'profile.note' => '   ' ], 'profile', [], [ 'profile.note' => '' ] );
profile_text_assert( is_array( $trimmed ) && '' === ( $trimmed['profile.note'] ?? null ), 'A value that is only spaces must validate as empty.' );

// A sign-up has a default limit where its form sets none; a member's edit keeps only the limits the form sets.
$length_fields = static fn( string $kind, int $field_id ): array => [ 'profile.note' => [ 'source' => [ 'provider' => 'buddypress', 'field_id' => $field_id ], 'kind' => $kind, 'native_type' => 'textarea' === $kind ? 'textarea' : 'textbox', 'native_required' => false, 'policy' => [ 'enabled' => true, 'archived' => false, 'edit_contexts' => [ 'registration', 'profile' ], 'validation' => [ 'format' => 'native' ] ] ] ];
$line_fields = $length_fields( 'text', PROFILE_TEXT_NAME );
$paragraph_fields = $length_fields( 'textarea', PROFILE_TEXT_BIOGRAPHY );
profile_text_assert( is_array( $validator->validate_values( $line_fields, [ 'profile.note' => str_repeat( 'a', 500 ) ], 'registration' ) ), 'A sign-up line of 500 characters is accepted.' );
profile_text_assert( is_wp_error( $validator->validate_values( $line_fields, [ 'profile.note' => str_repeat( 'a', 501 ) ], 'registration' ) ), 'A sign-up line over 500 characters is refused.' );
profile_text_assert( is_array( $validator->validate_values( $paragraph_fields, [ 'profile.note' => str_repeat( 'a', 5000 ) ], 'registration' ) ), 'A sign-up paragraph of 5,000 characters is accepted.' );
profile_text_assert( is_wp_error( $validator->validate_values( $paragraph_fields, [ 'profile.note' => str_repeat( 'a', 5001 ) ], 'registration' ) ), 'A sign-up paragraph over 5,000 characters is refused.' );
profile_text_assert( is_array( $validator->validate_values( $line_fields, [ 'profile.note' => str_repeat( 'a', 501 ) ], 'profile', [], [ 'profile.note' => str_repeat( 'a', 501 ) ] ) ), 'A member keeps a stored answer longer than the sign-up limit.' );

// The member profile shows the editor the text as typed, for a text and for a choice list.
$reader = new IARF_Member_Profile_Reader();
$collect = new ReflectionMethod( IARF_Member_Profile_Reader::class, 'collect_profile_fields' );
$read_fields = static function ( array $fields ) use ( $reader, $collect ): array {
	$group = (object) [ 'id' => 5, 'name' => 'Basics', 'fields' => $fields ];
	$collected = $collect->invoke( $reader, [ $group ], PROFILE_TEXT_OWNER, true, [] );
	return $collected['groups'][0]['fields'] ?? [];
};

$GLOBALS['profile_text_values'] = [];
$typed_name = "O'Brien & Sons <\"quoted\">";
$adapter->write_value( PROFILE_TEXT_NAME, PROFILE_TEXT_OWNER, $typed_name, false );
$name_raw = $GLOBALS['profile_text_values'][ PROFILE_TEXT_NAME ][ PROFILE_TEXT_OWNER ] ?? '';
$projected = $read_fields( [ new Profile_Text_Reader_Field( PROFILE_TEXT_NAME, 'Name', 'textbox', (object) [ 'value' => $name_raw ] ) ] );
profile_text_assert( ( $projected[0]['raw_value'] ?? null ) === $typed_name, 'The editor must receive the saved name as typed.' );

$GLOBALS['profile_text_values'] = [];
$adapter->write_value( PROFILE_TEXT_GROUPS, PROFILE_TEXT_OWNER, [ 'Peace & Justice', "O'Brien" ], false );
$groups_raw = $GLOBALS['profile_text_values'][ PROFILE_TEXT_GROUPS ][ PROFILE_TEXT_OWNER ] ?? '';
$projected = $read_fields( [ new Profile_Text_Reader_Field( PROFILE_TEXT_GROUPS, 'Groups', 'checkbox', (object) [ 'value' => $groups_raw ], [ (object) [ 'name' => 'Peace & Justice' ], (object) [ 'name' => "O'Brien" ] ] ) ] );
profile_text_assert( ( $projected[0]['raw_value'] ?? null ) === [ 'Peace & Justice', "O'Brien" ], 'The editor must receive the saved choices as typed, so that they match the choices offered.' );

if ( [] !== $GLOBALS['profile_text_failures'] ) {
	foreach ( $GLOBALS['profile_text_failures'] as $failure ) {
		fwrite( STDERR, "Profile text storage failed: {$failure}\n" );
	}
	exit( 1 );
}
echo "Profile text storage round trip passed ({$GLOBALS['profile_text_checks']} checks).\n";
