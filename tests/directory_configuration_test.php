<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): array { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

if ( ! function_exists( 'iarf_network_short_name' ) ) { eval( "function iarf_network_short_name(): string { return 'IARF'; }" ); }
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-sources.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-policy.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-configuration-store.php';
require_once __DIR__ . '/fixtures/example-profile-preset.php';

$directory_configuration_assertions = 0;
function directory_configuration_assert( bool $condition, string $message ): void {
	global $directory_configuration_assertions;
	++$directory_configuration_assertions;
	if ( ! $condition ) {
		fwrite( STDERR, "Directory configuration test failed: {$message}\n" );
		exit( 1 );
	}
}

final class DirectoryConfigurationDatabase {
	public string $options = 'wp_options';
	public string $last_error = '';
	private ?string $raw = null;
	private bool $errors_suppressed = false;

	public function raw(): ?string { return $this->raw; }
	public function set_raw( ?string $raw ): void { $this->raw = $raw; }

	public function suppress_errors( ?bool $suppress = null ): bool {
		$previous = $this->errors_suppressed;
		if ( null !== $suppress ) {
			$this->errors_suppressed = $suppress;
		}
		return $previous;
	}

	public function prepare( string $query, ...$args ): string {
		return (string) json_encode( [ 'query' => $query, 'args' => $args ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	public function get_row( string $query ) {
		$data = json_decode( $query, true );
		if ( ! is_array( $data ) || ! str_starts_with( $data['query'] ?? '', 'SELECT option_value' ) ) {
			$this->last_error = 'unexpected get_row';
			return false;
		}
		$this->last_error = '';
		return null === $this->raw ? null : (object) [ 'option_value' => $this->raw ];
	}

	public function query( string $query ) {
		$data = json_decode( $query, true );
		if ( ! is_array( $data ) || ! is_string( $data['query'] ?? null ) || ! is_array( $data['args'] ?? null ) ) {
			$this->last_error = 'unexpected query';
			return false;
		}
		$sql = $data['query'];
		$args = $data['args'];
		if ( str_starts_with( $sql, 'INSERT INTO' ) && 3 === count( $args ) && null === $this->raw ) {
			$this->raw = $args[2];
			$this->last_error = '';
			return 1;
		}
		if ( str_starts_with( $sql, 'UPDATE' ) && 4 === count( $args ) && $this->raw === $args[3] ) {
			$this->raw = $args[1];
			$this->last_error = '';
			return 1;
		}
		$this->last_error = 'configuration compare-and-swap failed';
		return 0;
	}
}

function directory_configuration_root( int $version = 3 ): array {
	$configuration = [
		'schema_version' => $version,
		'bindings' => [],
		'policies' => [],
		'registration' => [ 'draft' => null, 'active_revision' => null ],
	];
	if ( 3 === $version ) {
		$configuration['directory'] = IARF_Directory_Configuration::empty();
	}
	return $configuration;
}

function directory_configuration_field( string $key, int $id, ?string $role, string $kind, array $choices = [], string $visibility = 'public', array $member_types = [] ): array {
	return [
		'field_key' => $key,
		'semantic_role' => $role,
		'source' => [ 'provider' => 'buddypress', 'field_id' => $id ],
		'kind' => $kind,
		'choices' => $choices,
		'visibility' => [ 'default_visibility' => $visibility, 'allow_custom_visibility' => 'allowed' ],
		'member_types' => $member_types,
		'policy' => [ 'enabled' => true, 'archived' => false, 'retired_choices' => [] ],
	];
}

$empty = IARF_Directory_Configuration::empty();
directory_configuration_assert( [ 'schema_version', 'filters', 'details', 'summary_field', 'member_types', 'defaults', 'value_rules' ] === array_keys( $empty ), 'Empty composition exposes exactly the contract keys.' );
directory_configuration_assert( [ 'sort' => 'active', 'view' => 'grid' ] === $empty['defaults'], 'Generic defaults use active sorting and grid view.' );
directory_configuration_assert( [] === IARF_Directory_Configuration::validate( $empty ), 'Empty composition is structurally valid.' );

$invalid_shape = $empty;
$invalid_shape['defaults']['unexpected'] = true;
directory_configuration_assert( [] !== IARF_Directory_Configuration::validate( $invalid_shape ), 'Unknown nested keys are rejected.' );
$invalid_field_key = $empty;
$invalid_field_key['filters'][] = [ 'field_key' => 'buddypress.10', 'label' => '' ];
directory_configuration_assert( [] !== IARF_Directory_Configuration::validate( $invalid_field_key ), 'Native IDs are not accepted as stable field keys.' );
$invalid_icon = $empty;
$invalid_icon['details'][] = [ 'field_key' => 'iarf.bio', 'label' => '', 'icon' => 'arbitrary-icon' ];
directory_configuration_assert( [] !== IARF_Directory_Configuration::validate( $invalid_icon ), 'Icons are constrained to the fixed whitelist.' );
$long_label = $empty;
$long_label['filters'][] = [ 'field_key' => 'iarf.country', 'label' => str_repeat( 'é', 200 ) ];
directory_configuration_assert( [] === IARF_Directory_Configuration::validate( $long_label ), 'Two hundred UTF-8 characters are accepted for labels.' );
$too_long_label = $long_label;
$too_long_label['filters'][0]['label'] = str_repeat( 'é', 201 );
directory_configuration_assert( [] !== IARF_Directory_Configuration::validate( $too_long_label ), 'Labels longer than two hundred UTF-8 characters are rejected.' );
$at_limit = $empty;
for ( $index = 0; $index < 12; ++$index ) {
	$at_limit['filters'][] = [ 'field_key' => 'test.f' . $index, 'label' => '' ];
	$at_limit['details'][] = [ 'field_key' => 'test.d' . $index, 'label' => '', 'icon' => 'tag' ];
}
for ( $index = 0; $index < 30; ++$index ) {
	$at_limit['member_types'][] = [ 'slug' => 'type-' . $index, 'label' => '' ];
}
for ( $index = 0; $index < 100; ++$index ) {
	$rule = [
		'field_key' => 'test.r' . $index,
		'excluded_values' => [],
		'labels' => [],
		'badges' => [],
	];
	for ( $value_index = 0; $value_index < 100; ++$value_index ) {
		$rule['excluded_values'][] = 'excluded-' . $value_index;
		$rule['labels'][] = [ 'value' => 'label-' . $value_index, 'label' => 'Label' ];
		$rule['badges'][] = [ 'value' => 'badge-' . $value_index, 'id' => 'badge-' . $value_index, 'label' => 'Badge', 'icon' => 'tag' ];
	}
	$at_limit['value_rules'][] = $rule;
}
directory_configuration_assert( [] === IARF_Directory_Configuration::validate( $at_limit ), 'All list limits accept exactly their configured maximum counts.' );
$over_limit = $at_limit;
$over_limit['filters'][] = [ 'field_key' => 'test.extra', 'label' => '' ];
directory_configuration_assert( [] !== IARF_Directory_Configuration::validate( $over_limit ), 'Filter lists reject entries beyond their configured maximum.' );
$over_limit = $at_limit;
$over_limit['details'][] = [ 'field_key' => 'test.extra', 'label' => '', 'icon' => 'tag' ];
directory_configuration_assert( [] !== IARF_Directory_Configuration::validate( $over_limit ), 'Detail lists reject entries beyond their configured maximum.' );
$over_limit = $at_limit;
$over_limit['member_types'][] = [ 'slug' => 'extra', 'label' => '' ];
directory_configuration_assert( [] !== IARF_Directory_Configuration::validate( $over_limit ), 'Shortcut lists reject entries beyond their configured maximum.' );
$over_limit = $at_limit;
$over_limit['value_rules'][] = [ 'field_key' => 'test.extra', 'excluded_values' => [], 'labels' => [], 'badges' => [] ];
directory_configuration_assert( [] !== IARF_Directory_Configuration::validate( $over_limit ), 'Value-rule lists reject entries beyond their configured maximum.' );
$over_limit = $empty;
$over_limit['value_rules'][] = [ 'field_key' => 'iarf.organisation', 'excluded_values' => array_fill( 0, 101, 'value' ), 'labels' => [], 'badges' => [] ];
directory_configuration_assert( [] !== IARF_Directory_Configuration::validate( $over_limit ), 'Excluded-value lists reject entries beyond their configured maximum.' );
$over_limit['value_rules'][0]['excluded_values'] = [];
$over_limit['value_rules'][0]['labels'] = array_map( static fn( int $index ): array => [ 'value' => 'v' . $index, 'label' => 'Label' ], range( 0, 100 ) );
directory_configuration_assert( [] !== IARF_Directory_Configuration::validate( $over_limit ), 'Value-label maps reject entries beyond their configured maximum.' );
$over_limit['value_rules'][0]['labels'] = [];
$over_limit['value_rules'][0]['badges'] = array_map( static fn( int $index ): array => [ 'value' => 'v' . $index, 'id' => 'badge-' . $index, 'label' => 'Badge', 'icon' => 'tag' ], range( 0, 100 ) );
directory_configuration_assert( [] !== IARF_Directory_Configuration::validate( $over_limit ), 'Badge maps reject entries beyond their configured maximum.' );
$invalid_badge = $empty;
$invalid_badge['value_rules'] = [
	[ 'field_key' => 'iarf.organisation', 'excluded_values' => [], 'labels' => [], 'badges' => [ [ 'value' => 'x', 'id' => 'status', 'label' => 'One', 'icon' => 'tag' ] ] ],
	[ 'field_key' => 'iarf.chapter', 'excluded_values' => [], 'labels' => [], 'badges' => [ [ 'value' => 'y', 'id' => 'status', 'label' => 'Two', 'icon' => 'tag' ] ] ],
];
directory_configuration_assert( [] !== IARF_Directory_Configuration::validate( $invalid_badge ), 'Repeated badge IDs require identical display labels and icons.' );

$choices = [
	[ 'value' => 'PL', 'label' => 'Poland' ],
	[ 'value' => 'NL', 'label' => 'Netherlands' ],
];
$fields = [
	'iarf.country' => directory_configuration_field( 'iarf.country', 11, 'country', 'text', $choices ),
	'iarf.chapter' => directory_configuration_field( 'iarf.chapter', 12, 'chapter', 'single_choice', $choices ),
	'iarf.organisation' => directory_configuration_field( 'iarf.organisation', 13, 'organisation', 'single_choice', $choices ),
	'iarf.function' => directory_configuration_field( 'iarf.function', 14, 'function', 'text' ),
	'iarf.bio' => directory_configuration_field( 'iarf.bio', 15, 'bio', 'textarea' ),
];
$catalogue = [ 'fields' => $fields ];
$member_types = [
	[ 'id' => 'trustees', 'label' => 'Trustees' ],
	[ 'id' => 'council-member', 'label' => 'Council Member' ],
	[ 'id' => 'staff', 'label' => 'Staff' ],
	[ 'id' => 'contributor', 'label' => 'Contributor' ],
];
directory_configuration_assert( IARF_Directory_Configuration::filter_eligible( $fields['iarf.country'] ), 'Finite-choice text fields may be filters.' );
directory_configuration_assert( IARF_Directory_Configuration::detail_eligible( $fields['iarf.function'] ), 'Active public unrestricted text fields may be detail projections.' );
$multi_detail = $fields['iarf.chapter'];
$multi_detail['kind'] = 'multi_choice';
directory_configuration_assert( IARF_Directory_Configuration::detail_eligible( $multi_detail ), 'Multi-choice fields may be detail projections.' );
$missing_archive_state = $fields['iarf.function'];
unset( $missing_archive_state['policy']['archived'] );
directory_configuration_assert( ! IARF_Directory_Configuration::detail_eligible( $missing_archive_state ), 'Detail eligibility requires an explicit nonarchived field state.' );
$restricted = $fields['iarf.country'];
$restricted['member_types'] = [ 'trustees' ];
directory_configuration_assert( ! IARF_Directory_Configuration::filter_eligible( $restricted ), 'Member-type-restricted fields are not filter eligible.' );
directory_configuration_assert( ! IARF_Directory_Configuration::detail_eligible( $restricted ), 'Member-type-restricted fields are not detail eligible.' );
$private = $fields['iarf.country'];
$private['visibility']['default_visibility'] = 'adminsonly';
directory_configuration_assert( ! IARF_Directory_Configuration::filter_eligible( $private ), 'Administrator-only fields are not filter eligible.' );
directory_configuration_assert( ! IARF_Directory_Configuration::detail_eligible( $private ), 'Administrator-only fields are not detail eligible.' );
$multi = $fields['iarf.chapter'];
$multi['kind'] = 'multi_choice';
directory_configuration_assert( IARF_Directory_Configuration::filter_eligible( $multi ), 'Multi-choice fields are filter eligible.' );
$private_details = $empty;
$private_details['details'][] = [ 'field_key' => 'iarf.function', 'label' => '', 'icon' => 'tag' ];
$private_function = $fields['iarf.function'];
$private_function['visibility']['default_visibility'] = 'adminsonly';
directory_configuration_assert( [] !== IARF_Directory_Configuration::validate_catalogue( $private_details, [ 'fields' => array_replace( $fields, [ 'iarf.function' => $private_function ] ) ], $member_types ), 'Catalogue validation rejects ineligible detail selections.' );
$restricted_summary = $empty;
$restricted_summary['summary_field'] = 'iarf.function';
$restricted_function = $fields['iarf.function'];
$restricted_function['member_types'] = [ 'trustees' ];
directory_configuration_assert( [] !== IARF_Directory_Configuration::validate_catalogue( $restricted_summary, [ 'fields' => array_replace( $fields, [ 'iarf.function' => $restricted_function ] ) ], $member_types ), 'Catalogue validation rejects ineligible summary selections.' );

$preset = Example_Profile_Preset::directory_composition( $catalogue, $member_types );
directory_configuration_assert( [ 'iarf.country', 'iarf.chapter', 'iarf.organisation' ] === array_column( $preset['filters'], 'field_key' ), 'The example preset uses only the three unique eligible role filters.' );
directory_configuration_assert( [ 'iarf.country', 'iarf.chapter', 'iarf.organisation', 'iarf.function' ] === array_column( $preset['details'], 'field_key' ), 'The example preset projects the four configured detail roles.' );
directory_configuration_assert( 'iarf.bio' === $preset['summary_field'], 'The example preset uses the unique biography role as its summary.' );
directory_configuration_assert( [ 'trustees', 'council-member', 'staff' ] === array_column( $preset['member_types'], 'slug' ), 'Only registered legacy shortcuts are included.' );
$chapter_rule = array_values( array_filter( $preset['value_rules'], static fn( array $rule ): bool => 'iarf.chapter' === $rule['field_key'] ) )[0];
$organisation_rule = array_values( array_filter( $preset['value_rules'], static fn( array $rule ): bool => 'iarf.organisation' === $rule['field_key'] ) )[0];
$literals = Example_Profile_Preset::membership_literals();
directory_configuration_assert( in_array( $literals['legacy_chapter_only'], $chapter_rule['excluded_values'], true ), 'Observed legacy chapter sentinel is excluded exactly.' );
directory_configuration_assert( in_array( $literals['chapter_only'], $organisation_rule['excluded_values'], true ), 'Current chapter-only sentinel in the organization field is excluded exactly.' );
directory_configuration_assert( in_array( $literals['organisation_only'], $chapter_rule['excluded_values'], true ), 'Current organization-only sentinel in the chapter field is excluded exactly.' );
directory_configuration_assert( [ $literals['individual'], $literals['values'], $literals['invited_organisation'], $literals['chapter_only'] ] === $organisation_rule['excluded_values'], 'Organisation field excludes every non-organisation answer.' );
directory_configuration_assert( [ $literals['individual'], $literals['values'], $literals['invited_chapter'], $literals['organisation_only'], $literals['legacy_chapter_only'] ] === $chapter_rule['excluded_values'], 'Chapter field excludes every non-chapter answer, including the legacy sentinel.' );
directory_configuration_assert( [ 'individual', 'guest', 'values' ] === array_column( $chapter_rule['badges'], 'id' ), 'Individual, Invited and values badge IDs are stable.' );
directory_configuration_assert( [ 'individual', 'guest', 'values' ] === array_column( $organisation_rule['badges'], 'id' ), 'Organisation badges mirror the chapter badge IDs.' );
directory_configuration_assert(
	[
		[ 'value' => $literals['individual'], 'id' => 'individual', 'label' => 'Individual', 'icon' => 'user' ],
		[ 'value' => $literals['invited_organisation'], 'id' => 'guest', 'label' => 'Invited', 'icon' => 'handshake' ],
		[ 'value' => $literals['values'], 'id' => 'values', 'label' => "Shares the network's values", 'icon' => 'heart' ],
	] === $organisation_rule['badges'],
	'Organisation badges carry the reviewed labels and icons.'
);
directory_configuration_assert(
	[
		[ 'value' => $literals['individual'], 'id' => 'individual', 'label' => 'Individual', 'icon' => 'user' ],
		[ 'value' => $literals['invited_chapter'], 'id' => 'guest', 'label' => 'Invited', 'icon' => 'handshake' ],
		[ 'value' => $literals['values'], 'id' => 'values', 'label' => "Shares the network's values", 'icon' => 'heart' ],
	] === $chapter_rule['badges'],
	'Chapter badges carry the reviewed labels and icons.'
);
$heart = $empty;
$heart['details'][] = [ 'field_key' => 'iarf.function', 'label' => '', 'icon' => 'heart' ];
directory_configuration_assert( [] === IARF_Directory_Configuration::validate( $heart ), 'Directory configuration accepts the heart detail icon.' );
directory_configuration_assert( [] === IARF_Directory_Configuration::validate_catalogue( $heart, $catalogue, $member_types ), 'The heart detail icon validates against the catalogue.' );
directory_configuration_assert( [] === IARF_Directory_Configuration::validate_catalogue( $preset, $catalogue, $member_types ), 'Generated example preset validates against the supplied catalogue and registry.' );

$database = new DirectoryConfigurationDatabase();
$store = new IARF_Profile_Configuration_Store( $database );
$legacy = directory_configuration_root( 2 );
directory_configuration_assert( [] === $store->validate( $legacy ), 'Root schema v2 remains valid without a directory.' );
$legacy_v1 = directory_configuration_root( 1 );
directory_configuration_assert( [] === $store->validate( $legacy_v1 ), 'Root schema v1 remains valid without a directory.' );
$wrong_version = $legacy;
$wrong_version['directory'] = $empty;
directory_configuration_assert( [] !== $store->validate( $wrong_version ), 'Directory is not accepted before root schema v3.' );
$version_three = directory_configuration_root();
directory_configuration_assert( [] === $store->validate( $version_three ), 'Root schema v3 accepts an optional empty directory composition.' );
$version_three_without_directory = $version_three;
unset( $version_three_without_directory['directory'] );
directory_configuration_assert( [] === $store->validate( $version_three_without_directory ), 'Root schema v3 remains valid when its optional directory is absent.' );

$snapshot = $store->read();
$written = $store->write( $snapshot, $version_three );
directory_configuration_assert( true === ( $written['ok'] ?? null ), 'Root v3 directory writes through the existing CAS store.' );
$raw_document = json_decode( (string) $database->raw() );
directory_configuration_assert( $raw_document instanceof stdClass && $raw_document->directory instanceof stdClass, 'Directory encodes as a JSON object.' );
directory_configuration_assert( is_array( $raw_document->directory->filters ) && [] === $raw_document->directory->filters, 'Empty directory filters encode as a JSON list.' );
directory_configuration_assert( $raw_document->directory->defaults instanceof stdClass, 'Directory defaults encode as a JSON object.' );
$readback = $store->read();
directory_configuration_assert( true === ( $readback['ok'] ?? null ) && $version_three === $readback['configuration'], 'Root v3 reads back without changing nested array/object semantics.' );
$stale = $store->write( $snapshot, $version_three );
directory_configuration_assert( 409 === ( $stale['status'] ?? null ), 'Root v3 updates retain exact-byte compare-and-swap behavior.' );

$malformed_document = $raw_document;
$malformed_document->directory->filters = new stdClass();
$database->set_raw( json_encode( $malformed_document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
$malformed_read = $store->read();
directory_configuration_assert( empty( $malformed_read['ok'] ) && 400 === ( $malformed_read['status'] ?? null ), 'Directory JSON object/list shape mismatches fail closed.' );

echo 'Directory configuration tests passed (' . $directory_configuration_assertions . " assertions).\n";
