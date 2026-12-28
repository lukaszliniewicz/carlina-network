<?php
/**
 * Profile and directory labels in the reader's language (site text group `network.profile`).
 *
 * Covers the localiser itself, the member-read projection and the public directory reads:
 * English and untranslated reads stay byte-identical, stored values never change, and only
 * declared labels and choices are translated.
 */

define( 'IARF_PROFILE_FOUNDATION_FIXTURE_ONLY', true );
require_once __DIR__ . '/profile_foundation_contract_test.php';
$plugin = __DIR__ . '/../wp-content/plugins/iarf-network/inc';
require_once $plugin . '/profiles/class-profile-label-localiser.php';
require_once $plugin . '/profiles/class-profile-projection-service.php';
require_once $plugin . '/directory/class-directory-configuration.php';
require_once $plugin . '/directory/class-directory-schema.php';
require_once $plugin . '/directory/class-directory-service.php';

$GLOBALS['pll_hooks'] = [];
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $accepted = 1 ) {
		$GLOBALS['pll_hooks'][] = [ 'filter', $hook, $callback, $priority, $accepted ];
		return true;
	}
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $accepted = 1 ) {
		$GLOBALS['pll_hooks'][] = [ 'action', $hook, $callback, $priority, $accepted ];
		return true;
	}
}

function pll_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Profile label localisation test failed: {$message}\n" );
		exit( 1 );
	}
}

/** Published translations as the content-language plugin would answer them. */
function pll_translations(): array {
	return [
		'pl' => [
			'Main' => 'Główne',
			'Profile Name' => 'Imię i nazwisko',
			'Country' => 'Kraj',
			'Description 3' => 'Opis 3',
			'Interests' => 'Zainteresowania',
			'pl' => 'polski',
			"King's" => 'Królewski',
			'reading' => 'czytanie',
			'Chapter' => 'Oddział',
			'Japan Chapter' => 'Oddział japoński',
			"I'm an individual member" => 'Jestem członkiem indywidualnym',
			'Council Member' => 'Członek Rady',
			'Council Members' => 'Członkowie Rady',
			'Trustee' => 'Członek zarządu',
			'Founder' => 'Założyciel',
			'Function' => 'Funkcja',
			'Bund für Freies Christentum' => 'Bund für Freies Christentum',
			'Blank' => '   ',
		],
	];
}

function pll_lookup(): callable {
	return static function( string $value, string $language ) {
		return pll_translations()[ $language ][ $value ] ?? $value;
	};
}

function pll_polish(): IARF_Profile_Label_Localiser {
	return new IARF_Profile_Label_Localiser( 'pl_PL', pll_lookup() );
}

function pll_english(): IARF_Profile_Label_Localiser {
	return new IARF_Profile_Label_Localiser( 'en_US', static function() {
		throw new RuntimeException( 'An English read must not look anything up.' );
	} );
}

function pll_test_language_and_text(): void {
	foreach ( [ 'pl_PL' => 'pl', 'de_DE_formal' => 'de', 'ja' => 'ja', 'hi-IN' => 'hi', 'nl_NL' => 'nl', 'en_US' => '', 'en_GB' => '', 'en' => '', '' => '', '12_34' => '' ] as $locale => $code ) {
		pll_assert( $code === IARF_Profile_Label_Localiser::language_code( (string) $locale ), "Locale {$locale} must map to '{$code}'." );
	}
	pll_assert( ! pll_english()->active() && 'Country' === pll_english()->text( 'Country' ), 'English must return labels untouched without a lookup.' );

	$polish = pll_polish();
	pll_assert( $polish->active() && 'Kraj' === $polish->text( 'Country' ), 'A published translation must be returned.' );
	pll_assert( 'Królewski' === $polish->text( 'King&#039;s' ) && 'Królewski' === $polish->text( "King\\'s" ) && 'Kraj' === $polish->text( " Country\n" ), 'Entities, slashes and surrounding space must not stop a declared label matching.' );
	pll_assert( 'Untranslated label' === $polish->text( 'Untranslated label' ), 'A label without a translation must be returned as given.' );
	pll_assert( 'Blank' === $polish->text( 'Blank' ), 'An empty translation must not replace a label.' );
	pll_assert( '<b>Bund für Freies Christentum</b>' === $polish->text( '<b>Bund für Freies Christentum</b>' ), 'An identical translation must return the label exactly as given.' );
	pll_assert( '' === $polish->text( '' ) && '  ' === $polish->text( '  ' ), 'Empty labels must be returned as given.' );
	$throwing = new IARF_Profile_Label_Localiser( 'pl', static function() {
		throw new RuntimeException( 'lookup failed' );
	} );
	pll_assert( 'Country' === $throwing->text( 'Country' ), 'A failing lookup must leave the label in English.' );

	$GLOBALS['profile_foundation_filters']['iarf_site_text'] = static function( $value, $group, $format, $language ) {
		$GLOBALS['pll_site_text_calls'][] = [ $value, $group, $format, $language ];
		return 'Country' === $value ? 'Land' : $value;
	};
	$GLOBALS['pll_site_text_calls'] = [];
	pll_assert( 'Land' === ( new IARF_Profile_Label_Localiser( 'de_DE_formal' ) )->text( 'Country' ), 'The default lookup must use the site text pull filter.' );
	pll_assert( [ [ 'Country', 'network.profile', 'plain', 'de' ] ] === $GLOBALS['pll_site_text_calls'], 'The pull filter must receive the declared value, group, plain format and primary language.' );
	unset( $GLOBALS['profile_foundation_filters']['iarf_site_text'] );
}

function pll_choice_field( array $overrides = [] ): array {
	return array_replace( [
		'field_key' => 'iarf.chapter',
		'kind' => 'single_choice',
		'name' => 'Chapter',
		'description' => '',
		'group' => [ 'id' => 1, 'name' => 'Main', 'order' => 0 ],
		'choices' => [
			[ 'id' => 1, 'value' => 'Japan Chapter', 'label' => 'Japan Chapter', 'order' => 1, 'is_default' => false ],
			[ 'id' => 2, 'value' => "I'm an individual member", 'label' => "I'm an individual member", 'order' => 2, 'is_default' => false ],
			[ 'id' => 3, 'value' => 'Kenya Chapter', 'label' => 'Kenya Chapter', 'order' => 3, 'is_default' => false ],
		],
		'policy' => [ 'enabled' => true, 'archived' => false, 'retired_choices' => [] ],
	], $overrides );
}

function pll_test_choices(): void {
	$polish = pll_polish();
	$chapter = pll_choice_field();
	pll_assert( IARF_Profile_Label_Localiser::declares_choices( $chapter ), 'Native choices must be declared.' );
	pll_assert( IARF_Profile_Label_Localiser::declares_choices( pll_choice_field( [ 'policy' => [ 'choice_source' => [ 'kind' => 'fixed', 'options' => [] ] ] ] ) ), 'A fixed choice source keeps native labels.' );
	$countries = pll_choice_field( [ 'kind' => 'text', 'policy' => [ 'choice_source' => [ 'kind' => 'catalogue', 'key' => 'core.countries' ] ] ] );
	pll_assert( ! IARF_Profile_Label_Localiser::declares_choices( $countries ) && ! IARF_Profile_Label_Localiser::declares_choices( pll_choice_field( [ 'kind' => 'multi_choice', 'policy' => [ 'choice_source' => [ 'kind' => 'catalogue', 'key' => 'core.countries' ] ] ] ) ), 'Catalogue-sourced choices (countries) must not be declared.' );

	pll_assert( 'Oddział japoński' === $polish->choice_label( 'Japan Chapter', $chapter ), 'A stored choice must show its translated label.' );
	pll_assert( 'Jestem członkiem indywidualnym' === $polish->choice_label( "I\\'m an individual member", $chapter ), 'An older slashed value must find its choice.' );
	pll_assert( null === $polish->choice_label( 'Kenya Chapter', $chapter ) && null === $polish->choice_label( 'Retired Chapter', $chapter ), 'Untranslated and unknown values must not get a display label.' );
	pll_assert( null === $polish->choice_label( 'Japan Chapter', pll_choice_field( [ 'kind' => 'text' ] ) ), 'Values of non-choice fields must never be translated.' );
	pll_assert( null === pll_english()->choice_label( 'Japan Chapter', $chapter ), 'English must not produce a display label.' );

	$overlay = pll_choice_field( [ 'choices' => [ [ 'id' => 1, 'value' => 'jp', 'label' => 'Japan Chapter', 'order' => 1, 'is_default' => false ] ] ] );
	pll_assert( 'Oddział japoński' === $polish->choice_label( 'jp', $overlay ), 'A display-label overlay must be translated, not its stored value.' );

	pll_assert( 'Oddział japoński' === $polish->display_value( 'Japan Chapter', $chapter ), 'A single answer must keep its string shape.' );
	pll_assert( [ 'Oddział japoński', 'Kenya Chapter' ] === $polish->display_value( [ 'Japan Chapter', 'Kenya Chapter' ], pll_choice_field( [ 'kind' => 'multi_choice' ] ) ), 'A list answer must keep its order and untranslated items.' );
	pll_assert( [ 'Oddział japoński', 'Faith & science', "I'm here" ] === $polish->display_value( [ 'Japan Chapter', 'Faith &amp; science', "I\\'m here" ], pll_choice_field( [ 'kind' => 'multi_choice' ] ) ), 'Untranslated items beside a translated one must be plain text, not rendered markup.' );
	pll_assert( null === $polish->display_value( [ 'Kenya Chapter' ], $chapter ) && null === $polish->display_value( '', $chapter ) && null === $polish->display_value( null, $chapter ) && null === $polish->display_value( [ 'Japan Chapter', 5 ], $chapter ) && null === $polish->display_value( [ 'a' => 'Japan Chapter' ], $chapter ), 'Unchanged and malformed answers must not get a display value.' );
}

function pll_directory_composition(): array {
	return [
		'schema_version' => 1,
		'filters' => [ [ 'field_key' => 'iarf.chapter', 'label' => '' ], [ 'field_key' => 'iarf.country', 'label' => 'Country' ] ],
		'details' => [
			[ 'field_key' => 'iarf.chapter', 'label' => 'Chapter', 'icon' => 'users' ],
			[ 'field_key' => 'iarf.country', 'label' => 'Country', 'icon' => 'globe' ],
			[ 'field_key' => 'iarf.function', 'label' => 'Function', 'icon' => 'id-badge' ],
		],
		'summary_field' => null,
		'member_types' => [ [ 'slug' => 'council', 'label' => 'Council Members' ], [ 'slug' => 'trustee', 'label' => '' ] ],
		'defaults' => [ 'sort' => 'active', 'view' => 'grid' ],
		'value_rules' => [ [
			'field_key' => 'iarf.chapter',
			'excluded_values' => [],
			'labels' => [],
			'badges' => [ [ 'value' => 'Japan Chapter', 'id' => 'founder', 'label' => 'Founder', 'icon' => 'heart' ] ],
		] ],
	];
}

function pll_directory_field( string $key, int $id, string $kind, string $name, array $choices = [], array $policy = [] ): array {
	return [
		'field_key' => $key,
		'source' => [ 'provider' => 'buddypress', 'field_id' => $id ],
		'name' => $name,
		'description' => '',
		'group' => [ 'id' => 2, 'name' => 'Main', 'order' => 0 ],
		'kind' => $kind,
		'choices' => $choices,
		'visibility' => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
		'member_types' => [],
		'semantic_role' => null,
		'policy' => array_replace( [ 'enabled' => true, 'archived' => false, 'retired_choices' => [] ], $policy ),
	];
}

function pll_directory_context(): array {
	$chapter = pll_directory_field( 'iarf.chapter', 17, 'single_choice', 'Chapter', pll_choice_field()['choices'] );
	$country = pll_directory_field( 'iarf.country', 15, 'text', 'Country', [
		[ 'id' => 0, 'value' => 'Japan', 'label' => 'Japan', 'order' => 1, 'is_default' => false ],
		[ 'id' => 0, 'value' => 'Kenya', 'label' => 'Kenya', 'order' => 2, 'is_default' => false ],
	], [ 'choice_source' => [ 'kind' => 'catalogue', 'key' => 'core.countries' ] ] );
	$function = pll_directory_field( 'iarf.function', 14, 'text', 'Function in IARF' );
	return [
		'catalogue' => [ 'fields' => [ 'iarf.chapter' => $chapter, 'iarf.country' => $country, 'iarf.function' => $function ], 'catalogue_revision' => 'catalogue-1' ],
		'composition' => pll_directory_composition(),
		'member_types' => [ [ 'id' => 'council', 'label' => 'Council Member' ], [ 'id' => 'trustee', 'label' => 'Trustee' ] ],
	];
}

final class PllDirectorySettings {
	public function current(): array {
		return pll_directory_context();
	}
}

final class PllDirectoryReader {
	public function observed( array $field ): array {
		return 'iarf.chapter' === $field['field_key'] ? [ 'Japan Chapter', "I\\'m an individual member", 'Legacy answer' ] : [ 'Japan', 'Kenya' ];
	}

	public function observed_fields( array $fields ): array {
		$out = [];
		foreach ( $fields as $key => $field ) $out[ $key ] = $this->observed( $field );
		return $out;
	}

	public function offers( array $fields, array $values ): array {
		return array_fill_keys( array_keys( $values ), true );
	}

	public function members( array $params, array $query ): array {
		return [ 'items' => [ [ 'id' => 7, 'name' => 'Aiko', 'slug' => 'aiko', 'member_types_display' => [ 'Council Member', 'Unlisted type' ] ] ], 'total' => 1, 'total_pages' => 1 ];
	}

	public function values_for( array $member_ids, array $fields ): array {
		$out = [];
		foreach ( $member_ids as $member_id ) foreach ( $fields as $key => $field ) $out[ (int) $member_id ][ $key ] = $this->visible_values( $field, (int) $member_id );
		return $out;
	}

	public function visible_values( array $field, int $owner ): array {
		return [
			'iarf.chapter' => [ 'Japan Chapter' ],
			'iarf.country' => [ 'Japan' ],
			// Member-written text that happens to equal a declared label stays as written.
			'iarf.function' => [ 'Council Member' ],
		][ $field['field_key'] ];
	}
}

function pll_directory( ?IARF_Profile_Label_Localiser $localiser ): array {
	$reader = new PllDirectoryReader();
	$service = new IARF_Directory_Service( new PllDirectorySettings(), null, $reader, $localiser, $reader );
	return [ 'schema' => $service->schema(), 'members' => $service->members( [ 'filters' => [ 'iarf.chapter' => 'Japan Chapter' ] ] ) ];
}

function pll_test_directory(): void {
	$baseline = pll_directory( null );
	pll_assert( ! is_wp_error( $baseline['schema'] ) && ! is_wp_error( $baseline['members'] ), 'The directory fixture must compile.' );
	pll_assert( json_encode( $baseline ) === json_encode( pll_directory( pll_english() ) ), 'English directory reads must be byte-identical.' );
	pll_assert( json_encode( $baseline ) === json_encode( pll_directory( new IARF_Profile_Label_Localiser( 'ja', static fn( $value ) => $value ) ) ), 'Reads without published translations must be byte-identical.' );

	$polish = pll_directory( pll_polish() );
	$schema = $polish['schema'];
	pll_assert( $baseline['schema']['revision'] === $schema['revision'], 'The schema revision must not depend on the reader language.' );
	pll_assert( [ 'Oddział', 'Kraj' ] === array_column( $schema['filters'], 'label' ), 'Filter labels, configured or inherited from the field, must be translated.' );
	pll_assert( [ "I\\'m an individual member", 'Legacy answer', 'Japan Chapter' ] === array_column( $schema['filters'][0]['options'], 'value' ), 'Filter values must stay as stored.' );
	pll_assert( [ 'Jestem członkiem indywidualnym', 'Legacy answer', 'Oddział japoński' ] === array_column( $schema['filters'][0]['options'], 'label' ), 'Choice option labels must be translated and sorted by the shown label; unknown stored answers stay as stored.' );
	pll_assert( [ 'Japan', 'Kenya' ] === array_column( $schema['filters'][1]['options'], 'label' ), 'Countries must stay as stored for the ICU names in the browser.' );
	pll_assert( [ 'Oddział', 'Kraj', 'Funkcja' ] === array_column( $schema['details'], 'label' ) && [ 'users', 'globe', 'id-badge' ] === array_column( $schema['details'], 'icon' ), 'Detail labels must be translated and icons kept.' );
	pll_assert( [ 'Członkowie Rady', 'Członek zarządu' ] === array_column( $schema['member_types'], 'label' ) && [ 'council', 'trustee' ] === array_column( $schema['member_types'], 'slug' ), 'Member-type labels, configured or registered, must be translated with their slugs kept.' );


	$member = $polish['members']['items'][0];
	pll_assert( [ 'Członek Rady', 'Unlisted type' ] === $member['member_types_display'], 'Member-type badges must be translated where declared.' );
	pll_assert( [ 'Oddział japoński', 'Japan', 'Council Member' ] === array_column( $member['directory_details'], 'value' ), 'Choice values must be translated; countries and member-written text must not.' );
	pll_assert( [ 'Oddział', 'Kraj', 'Funkcja' ] === array_column( $member['directory_details'], 'label' ), 'Card detail labels must be translated.' );
	pll_assert( [ [ 'id' => 'founder', 'label' => 'Założyciel', 'icon' => 'heart' ] ] === $member['directory_badges'], 'Badge labels must be translated.' );
}

function pll_projection_fixture( bool $roles = true ): array {
	profile_foundation_setup_native();
	$database = new ProfileFoundationDatabase();
	$bindings = [
		'profile.name' => [ 'provider' => 'buddypress', 'field_id' => 1, 'semantic_role' => $roles ? 'display_name' : null ],
		'profile.country' => [ 'provider' => 'buddypress', 'field_id' => 3, 'semantic_role' => $roles ? 'chapter' : null ],
		'profile.interests' => [ 'provider' => 'buddypress', 'field_id' => 4, 'semantic_role' => $roles ? 'interests' : null ],
	];
	$policies = [ 'profile.name' => profile_foundation_policy(), 'profile.country' => profile_foundation_policy(), 'profile.interests' => profile_foundation_policy() ];
	$database->set_raw( json_encode( profile_foundation_config( $bindings, $policies ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	$GLOBALS['profile_foundation_native_database'] = $database;
	return [ 'catalogue' => new IARF_Profile_Field_Catalogue( new IARF_Profile_Configuration_Store( $database ), new IARF_BuddyPress_Field_Adapter( $database ) ), 'database' => $database ];
}

function pll_projection_groups(): array {
	return [ [
		'id' => 50,
		'name' => 'Main',
		'fields' => [
			[ 'id' => 1, 'name' => 'Profile Name', 'description' => 'Description 1', 'type' => 'textbox', 'value' => 'Aiko', 'raw_value' => 'Aiko', 'is_required' => true ],
			[ 'id' => 3, 'name' => 'Country', 'description' => 'Description 3', 'type' => 'selectbox', 'value' => 'King&#039;s', 'raw_value' => "King's", 'is_required' => false ],
			[ 'id' => 4, 'name' => 'Interests', 'description' => 'Description 4', 'type' => 'multiselectbox', 'value' => [ 'reading', 'music' ], 'raw_value' => [ 'reading', 'music' ], 'is_required' => false ],
			[ 'id' => 999, 'name' => 'Country', 'type' => 'textbox', 'value' => 'pl' ],
		],
	] ];
}

function pll_project( ?IARF_Profile_Label_Localiser $localiser, string $context, bool $roles = true ): array {
	$fixture = pll_projection_fixture( $roles );
	$result = ( new IARF_Profile_Projection_Service( $fixture['catalogue'], $localiser ) )->project_visible_groups( pll_projection_groups(), 2, $context );
	pll_assert( is_array( $result ), 'The projection fixture must project.' );
	pll_assert( [] === $GLOBALS['profile_foundation_actions'] && 0 === $fixture['database']->update_count && 0 === $fixture['database']->insert_count, 'Projection must write nothing.' );
	return $result;
}

function pll_test_projection(): void {
	foreach ( [ 'profile', 'public' ] as $context ) {
		$baseline = pll_project( null, $context );
		pll_assert( json_encode( $baseline ) === json_encode( pll_project( pll_english(), $context ) ), "English {$context} reads must be byte-identical." );
		pll_assert( ! str_contains( json_encode( $baseline ), 'display_value' ), "English {$context} reads must not add a display value." );
	}

	$result = pll_project( pll_polish(), 'profile' );
	$group = $result['groups'][0];
	$fields = array_column( $group['fields'], null, 'id' );
	pll_assert( 'Główne' === $group['name'], 'Group names must be translated.' );
	pll_assert( 'Imię i nazwisko' === $fields[1]['name'] && 'Kraj' === $fields[3]['name'] && 'Opis 3' === $fields[3]['description'] && 'Description 1' === $fields[1]['description'], 'Field names and descriptions must be translated where published.' );
	pll_assert( 'profile.country' === $fields[3]['field_key'] && 'chapter' === $fields[3]['semantic_role'], 'Identity must not depend on the translated name.' );
	pll_assert( 'King&#039;s' === $fields[3]['value'] && "King's" === $fields[3]['raw_value'] && [ 'reading', 'music' ] === $fields[4]['value'] && [ 'reading', 'music' ] === $fields[4]['raw_value'], 'Stored and rendered values must not change.' );
	pll_assert( 'Królewski' === $fields[3]['display_value'] && [ 'czytanie', 'music' ] === $fields[4]['display_value'] && ! array_key_exists( 'display_value', $fields[1] ), 'Choice answers must carry a translated display value; other fields none.' );
	pll_assert( [ [ 'id' => 31, 'name' => 'polski', 'value' => 'pl' ], [ 'id' => 32, 'name' => 'nl' ], [ 'id' => 33, 'name' => 'Królewski', 'value' => "King's" ] ] === $fields[3]['options'], 'Translated option labels must keep their stored value beside them.' );
	pll_assert( [ [ 'id' => 41, 'name' => 'czytanie', 'value' => 'reading' ], [ 'id' => 42, 'name' => 'music' ] ] === $fields[4]['options'], 'Multi-choice option labels must keep their stored values.' );
	pll_assert( 'Country' === $fields[999]['name'] && ! array_key_exists( 'display_value', $fields[999] ), 'Fields outside the catalogue must stay as they are.' );

	$public = array_column( pll_project( pll_polish(), 'public' )['groups'][0]['fields'], null, 'id' );
	pll_assert( 'Kraj' === $public[3]['name'] && 'Królewski' === $public[3]['display_value'] && ! array_key_exists( 'options', $public[3] ), 'Public reads must get translated labels and answers without private options.' );

	$unbound = pll_project( pll_polish(), 'profile', false );
	$fields = array_column( $unbound['groups'][0]['fields'], null, 'id' );
	pll_assert( null === $fields[3]['semantic_role'] && 'Country' === $fields[3]['name'] && 'Profile Name' === $fields[1]['name'], 'Without bound roles the app finds fields by name, so names must stay as stored.' );
	pll_assert( 'Główne' === $unbound['groups'][0]['name'] && 'Opis 3' === $fields[3]['description'] && 'Królewski' === $fields[3]['display_value'], 'Without bound roles groups, descriptions and answers must still be translated.' );
}

function pll_test_declaration_and_hooks(): void {
	$context = pll_directory_context();
	$context['catalogue']['fields']['iarf.chapter']['description'] = ' If you joined through a Chapter &amp; region. ';
	$context['catalogue']['fields']['iarf.name'] = pll_directory_field( 'iarf.name', 1, 'text', 'Name' );
	$context['catalogue']['fields']['iarf.pronouns'] = pll_directory_field( 'iarf.pronouns', 224, 'multi_choice', 'Pronouns', [
		[ 'id' => 293, 'value' => 'He', 'label' => 'He', 'order' => 1, 'is_default' => false ],
		[ 'id' => 294, 'value' => 'She', 'label' => 'She', 'order' => 2, 'is_default' => false ],
	] );
	$strings = IARF_Profile_Label_Localiser::strings_for( $context['catalogue'], $context['composition'], $context['member_types'] );
	$values = array_column( $strings, 'value' );
	pll_assert( [ 'plain' ] === array_values( array_unique( array_column( $strings, 'format' ) ) ), 'Every declared string must be plain text.' );
	pll_assert( count( $values ) === count( array_unique( $values ) ), 'Declared strings must be unique.' );
	foreach ( [ 'Main', 'Chapter', 'If you joined through a Chapter & region.', 'Japan Chapter', "I'm an individual member", 'Kenya Chapter', 'Country', 'Function in IARF', 'Name', 'Pronouns', 'He', 'She', 'Function', 'Council Members', 'Founder', 'Council Member', 'Trustee' ] as $expected ) {
		pll_assert( in_array( $expected, $values, true ), "The declaration must include '{$expected}'." );
	}
	foreach ( [ 'Japan', 'Kenya', '', 'Legacy answer' ] as $absent ) {
		pll_assert( ! in_array( $absent, $values, true ), "The declaration must not include '{$absent}'." );
	}

	$groups = IARF_Profile_Label_Localiser::declare_group( [ 'postlib.terms' => [ 'label' => 'Other' ] ] );
	pll_assert( isset( $groups['postlib.terms'] ) && [ 'label', 'strings', 'display' ] === array_keys( $groups['network.profile'] ) && [] === $groups['network.profile']['display'] && is_callable( $groups['network.profile']['strings'] ), 'The group must be pull-only with a callable string list, beside other producers.' );
	pll_assert( 1 === preg_match( '/^[a-z][a-z0-9_]{0,31}\.[a-z][a-z0-9_]{0,31}$/D', IARF_Profile_Label_Localiser::GROUP ) && strlen( $groups['network.profile']['label'] ) <= 80, 'The group key and label must fit the site text contract.' );

	IARF_Profile_Label_Localiser::register_hooks();
	$hooks = array_column( $GLOBALS['pll_hooks'], 1 );
	foreach ( [ 'iarf_site_text_groups', 'xprofile_field_after_save', 'xprofile_group_after_save', 'xprofile_fields_deleted_field', 'update_option_iarf_profile_configuration_v1', 'update_option_iarf_member_types', 'edited_bp_member_type' ] as $hook ) {
		pll_assert( in_array( $hook, $hooks, true ), "Hook {$hook} must be registered." );
	}
	$GLOBALS['profile_foundation_actions'] = [];
	IARF_Profile_Label_Localiser::announce_change();
	IARF_Profile_Label_Localiser::announce_change();
	pll_assert( [ [ 'iarf_site_text_changed', [ 'network.profile' ] ] ] === $GLOBALS['profile_foundation_actions'], 'A change must be announced once per request.' );
}

/** A compiled registration form as the public read returns it. */
function pll_registration_schema(): array {
	$item = static fn( string $id, string $kind, string $key, string $label, string $help = '', array $extra = [] ): array => array_replace( [
		'id' => $id, 'kind' => $kind, 'key' => $key, 'value_kind' => 'text', 'label' => $label, 'help' => $help, 'required' => false, 'native_required' => false, 'when' => null, 'required_when' => null, 'widget' => 'text', 'selection' => [ 'min' => null, 'max' => null ], 'presentation' => [ 'width' => 'full' ],
	], $extra );
	return [
		'schema_version' => 2,
		'form_key' => 'main',
		'title' => 'Join the IARF network',
		'description' => 'Read the [privacy notice](https://example.org/privacy/) first.',
		'revision' => str_repeat( 'a', 64 ),
		'catalogue_revision' => 'catalogue-1',
		'integration_revision' => str_repeat( 'b', 64 ),
		'sections' => [
			[ 'id' => 'account', 'title' => 'Your account', 'description' => '', 'items' => [
				$item( 'account-username', 'account', 'username', 'Username' ),
			] ],
			[ 'id' => 'profile', 'title' => 'Your profile', 'description' => 'What other members see.', 'items' => [
				$item( 'country', 'profile', 'iarf.country', 'Country', 'Search for your country.', [ 'widget' => 'searchable_select', 'choices' => [ [ 'value' => 'Japan', 'label' => 'Japan' ], [ 'value' => 'Kenya', 'label' => 'Kenya' ] ] ] ),
				$item( 'chapter', 'profile', 'iarf.chapter', 'Your chapter', '', [ 'value_kind' => 'single_choice', 'choices' => [ [ 'value' => 'Japan Chapter', 'label' => 'Japan Chapter' ], [ 'value' => 'Kenya Chapter', 'label' => 'Kenya Chapter' ] ] ] ),
			] ],
			[ 'id' => 'membership', 'title' => 'Your connection', 'description' => '', 'items' => [
				$item( 'membership', 'control', 'iarf.membership', 'Membership', 'Choose one.', [ 'value_kind' => 'multi_choice', 'choices' => [ [ 'value' => 'org', 'label' => 'Member organisation' ], [ 'value' => 'invited', 'label' => 'Guest / Invited' ] ], 'selection' => [ 'min' => null, 'max' => null, 'exclusive_groups' => [ [ 'org', 'invited' ] ] ], 'presentation' => [ 'width' => 'full', 'choice_groups' => [ [ 'title' => "I'm an IARF member", 'description' => 'Through a member organisation or chapter.', 'values' => [ 'org' ] ], [ 'title' => "I'm not an IARF member", 'description' => '', 'values' => [ 'invited' ] ] ], 'choice_descriptions' => [ [ 'value' => 'invited', 'description' => 'See [our vision](https://example.org/our-vision-and-identity/).' ] ] ] ] ),
				$item( 'consent', 'consent', 'newsletter', 'Send me the newsletter', 'Once a month.' ),
			] ],
		],
	];
}

function pll_registration_polish( array $extra = [] ): IARF_Profile_Label_Localiser {
	$map = array_replace( [
		'Join the IARF network' => 'Dołącz do sieci IARF',
		'Read the [privacy notice](https://example.org/privacy/) first.' => 'Najpierw przeczytaj [informację o prywatności](https://example.org/privacy/).',
		'Your account' => 'Twoje konto',
		'Username' => 'Nazwa użytkownika',
		'Country' => 'Kraj',
		'Search for your country.' => 'Wyszukaj swój kraj.',
		'Japan' => 'Japonia',
		'Japan Chapter' => 'Oddział japoński',
		'Your chapter' => 'Twój oddział',
		'Membership' => 'Członkostwo',
		'Member organisation' => 'Organizacja członkowska',
		'Send me the newsletter' => 'Wysyłaj mi biuletyn',
		"I'm an IARF member" => 'Jestem członkiem IARF',
		'Through a member organisation or chapter.' => 'Przez organizację członkowską lub oddział.',
		'See [our vision](https://example.org/our-vision-and-identity/).' => 'Zobacz [naszą wizję](https://example.org/our-vision-and-identity/).',
		'org' => 'never a value',
	], $extra );
	return new IARF_Profile_Label_Localiser( 'pl_PL', static fn( string $value ) => $map[ $value ] ?? $value );
}

function pll_test_registration(): void {
	$context = pll_directory_context();
	$schema = pll_registration_schema();
	pll_assert( $schema === pll_english()->registration_schema( $schema, $context['catalogue'] ), 'An English registration read must be untouched and look nothing up.' );
	pll_assert( json_encode( $schema ) === json_encode( ( new IARF_Profile_Label_Localiser( 'ja', static fn( $value ) => $value ) )->registration_schema( $schema, $context['catalogue'] ) ), 'A registration read without translations must be byte-identical.' );

	$polish = pll_registration_polish()->registration_schema( $schema, $context['catalogue'] );
	pll_assert( 'Dołącz do sieci IARF' === $polish['title'] && 'Najpierw przeczytaj [informację o prywatności](https://example.org/privacy/).' === $polish['description'], 'Form copy, links included, must be translated.' );
	pll_assert( [ 'Twoje konto', 'Your profile', 'Your connection' ] === array_column( $polish['sections'], 'title' ) && 'What other members see.' === $polish['sections'][1]['description'], 'Section titles must be translated where published.' );
	[ $country, $chapter ] = $polish['sections'][1]['items'];
	[ $membership, $consent ] = $polish['sections'][2]['items'];
	pll_assert( 'Nazwa użytkownika' === $polish['sections'][0]['items'][0]['label'] && 'Kraj' === $country['label'] && 'Wyszukaj swój kraj.' === $country['help'] && 'Twój oddział' === $chapter['label'] && 'Członkostwo' === $membership['label'] && 'Choose one.' === $membership['help'] && 'Wysyłaj mi biuletyn' === $consent['label'], 'Item labels and help must be translated where published.' );
	pll_assert( [ [ 'value' => 'Japan', 'label' => 'Japan' ], [ 'value' => 'Kenya', 'label' => 'Kenya' ] ] === $country['choices'], 'Country choices must stay as stored for the ICU names in the browser.' );
	pll_assert( [ [ 'value' => 'Japan Chapter', 'label' => 'Oddział japoński' ], [ 'value' => 'Kenya Chapter', 'label' => 'Kenya Chapter' ] ] === $chapter['choices'], 'Declared profile choices must be translated with their values kept.' );
	pll_assert( [ [ 'value' => 'org', 'label' => 'Organizacja członkowska' ], [ 'value' => 'invited', 'label' => 'Guest / Invited' ] ] === $membership['choices'] && [ [ 'org', 'invited' ] ] === $membership['selection']['exclusive_groups'], 'Control choices must be translated; values and selection rules kept.' );
	pll_assert( [ [ 'title' => 'Jestem członkiem IARF', 'description' => 'Przez organizację członkowską lub oddział.', 'values' => [ 'org' ] ], [ 'title' => "I'm not an IARF member", 'description' => '', 'values' => [ 'invited' ] ] ] === $membership['presentation']['choice_groups'], 'Choice group titles and descriptions must be translated where published, values kept.' );
	pll_assert( [ [ 'value' => 'invited', 'description' => 'Zobacz [naszą wizję](https://example.org/our-vision-and-identity/).' ] ] === $membership['presentation']['choice_descriptions'] && 'full' === $membership['presentation']['width'], 'Choice descriptions must be translated with their links and values kept.' );
	$moved = pll_registration_polish( [ 'See [our vision](https://example.org/our-vision-and-identity/).' => 'Zobacz [naszą wizję](https://elsewhere.example/).' ] )->registration_schema( $schema, $context['catalogue'] );
	pll_assert( $schema['sections'][2]['items'][0]['presentation']['choice_descriptions'] === $moved['sections'][2]['items'][0]['presentation']['choice_descriptions'], 'A choice description whose translation changes its link must keep the source.' );
	$strip = static function( array $form ): array {
		array_walk_recursive( $form, static function( &$value, $key ) { if ( in_array( $key, [ 'title', 'description', 'label', 'help' ], true ) ) $value = ''; } );
		return $form;
	};
	pll_assert( $strip( $schema ) === $strip( $polish ), 'Only titles, descriptions, labels and help may differ; ids, keys, values, rules and revisions stay as published.' );

	foreach ( [ 'Zobacz [informację](https://elsewhere.example/privacy/).', 'Najpierw przeczytaj informację o prywatności.', 'Zobacz [a](https://example.org/privacy/) i [b](https://example.org/privacy/).' ] as $broken ) {
		$kept = pll_registration_polish( [ 'Read the [privacy notice](https://example.org/privacy/) first.' => $broken ] )->registration_schema( $schema, $context['catalogue'] );
		pll_assert( $schema['description'] === $kept['description'], "A translation that changes the copy's link targets must not be used: {$broken}" );
	}

	$strings = IARF_Profile_Label_Localiser::strings_for( $context['catalogue'], $context['composition'], $context['member_types'], $schema );
	$values = array_column( $strings, 'value' );
	pll_assert( count( $values ) === count( array_unique( $values ) ), 'Registration strings must join the declaration without duplicates.' );
	foreach ( [ 'Join the IARF network', 'Read the [privacy notice](https://example.org/privacy/) first.', 'Your account', 'Username', 'Your profile', 'What other members see.', 'Search for your country.', 'Your chapter', 'Japan Chapter', 'Your connection', 'Membership', 'Choose one.', 'Member organisation', 'Guest / Invited', "I'm an IARF member", 'Through a member organisation or chapter.', "I'm not an IARF member", 'See [our vision](https://example.org/our-vision-and-identity/).', 'Send me the newsletter', 'Once a month.' ] as $expected ) {
		pll_assert( in_array( $expected, $values, true ), "The registration declaration must include '{$expected}'." );
	}
	foreach ( [ 'Japan', 'Kenya', 'org', 'invited', 'main', 'account-username', 'iarf.membership', str_repeat( 'a', 64 ), '' ] as $absent ) {
		pll_assert( ! in_array( $absent, $values, true ), "The registration declaration must not include '{$absent}'." );
	}
	pll_assert( IARF_Profile_Label_Localiser::strings_for( $context['catalogue'], $context['composition'], $context['member_types'] ) === IARF_Profile_Label_Localiser::strings_for( $context['catalogue'], $context['composition'], $context['member_types'], [] ), 'Without a published form the declaration must be unchanged.' );
}

/** The labels in the language a page names, for readers whose request carries no prefix. */
function pll_test_page_language(): void {
	pll_assert( ! IARF_Profile_Label_Localiser::for_language( 'pl' )->active(), 'Without a launch set no page language is served.' );
	if ( ! function_exists( 'iarf_network_public_content_languages' ) ) {
		function iarf_network_public_content_languages(): array { return [ 'de', 'pl' ]; }
	}
	foreach ( [ 'pl', 'PL', 'pl-PL', 'pl_PL', ' pl ' ] as $launched ) {
		$localiser = IARF_Profile_Label_Localiser::for_language( $launched );
		pll_assert( $localiser->active() && 'pl' === $localiser->language(), "A launched page language must be served: {$launched}" );
	}
	foreach ( [ 'hu', 'en', 'en-GB', '', 'xx', 'plx', '../pl', 'pl<b>', str_repeat( 'a', 80 ) ] as $other ) {
		$localiser = IARF_Profile_Label_Localiser::for_language( $other );
		pll_assert( ! $localiser->active() && '' === $localiser->language(), 'An English, unlaunched or malformed page language must read English: ' . json_encode( $other ) );
	}
	pll_assert( 'Country' === IARF_Profile_Label_Localiser::for_language( 'hu' )->text( 'Country' ), 'An unlaunched page language must return labels untouched.' );

	$GLOBALS['profile_foundation_filters']['iarf_site_text'] = static fn( $value, $group, $format, $language ) => 'pl' === $language && 'Country' === $value ? 'Kraj' : $value;
	pll_assert( 'Kraj' === IARF_Profile_Label_Localiser::for_language( 'pl' )->text( 'Country' ), 'A launched page language must look labels up in that language.' );
	pll_assert( 'Country' === IARF_Profile_Label_Localiser::for_language( 'de' )->text( 'Country' ), 'Another launched language must not borrow a translation.' );
	$context = pll_directory_context();
	$schema = pll_registration_schema();
	$out = IARF_Profile_Label_Localiser::for_language( 'pl' )->registration_schema( $schema, $context['catalogue'] );
	pll_assert( $schema['revision'] === $out['revision'] && $schema['schema_version'] === $out['schema_version'], 'The page language must never change the revision.' );
	unset( $GLOBALS['profile_foundation_filters']['iarf_site_text'] );
}

pll_test_language_and_text();
pll_test_page_language();
pll_test_choices();
pll_test_directory();
pll_test_projection();
pll_test_declaration_and_hooks();
pll_test_registration();
echo "Profile label localisation test passed.\n";
