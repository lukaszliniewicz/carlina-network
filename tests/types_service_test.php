<?php
/**
 * Member and group types: creating never replaces a type, changing one has its own call,
 * and deleting a type removes it from the members and groups that carry it.
 */

define('ABSPATH', __DIR__ . '/');

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): mixed { return $this->data; }
}

final class WP_Term {
	public function __construct( public int $term_id, public string $slug ) {}
}

function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }
function sanitize_key( $key ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ); }
function sanitize_title( $title ): string { return trim( strtolower( preg_replace( '/[^a-zA-Z0-9]+/', '-', (string) $title ) ), '-' ); }
function sanitize_text_field( $text ): string { return trim( strip_tags( (string) $text ) ); }

function get_option( string $name, $default = false ) { return $GLOBALS['types_test']['options'][ $name ] ?? $default; }
function update_option( string $name, $value ): bool { $GLOBALS['types_test']['options'][ $name ] = $value; return true; }

function types_test_custom( string $option ): array {
	return $GLOBALS['types_test']['options'][ $option ] ?? [];
}

function bp_get_member_type_tax_name(): string { return 'bp_member_type'; }

function bp_get_member_types( array $args = [], string $output = 'names' ): array {
	$types = [ 'member' => (object) [ 'labels' => [ 'name' => 'Member', 'singular_name' => 'Member' ], 'show_label' => false ] ];
	foreach ( types_test_custom( 'iarf_member_types' ) as $slug => $definition ) {
		$types[ $slug ] = (object) [ 'labels' => [ 'name' => $definition['name'], 'singular_name' => $definition['singular_name'] ], 'show_label' => false ];
	}
	return $types;
}

function bp_get_member_type_object( string $slug ): ?object {
	return bp_get_member_types()[ $slug ] ?? null;
}

function get_term_by( string $field, string $value, string $taxonomy ) {
	foreach ( $GLOBALS['types_test']['terms'] as $term_id => $term ) {
		if ( 'slug' === $field && $term['slug'] === $value ) return new WP_Term( $term_id, $term['slug'] );
	}
	return false;
}

function get_objects_in_term( int $term_id, string $taxonomy ): array {
	return $GLOBALS['types_test']['terms'][ $term_id ]['members'] ?? [];
}

function bp_remove_member_type( int $user_id, string $slug ) {
	if ( ! empty( $GLOBALS['types_test']['fail_member_removal'] ) ) return new WP_Error( 'refused', 'refused' );
	$term = get_term_by( 'slug', $slug, 'bp_member_type' );
	if ( ! $term ) return false;
	$GLOBALS['types_test']['terms'][ $term->term_id ]['members'] = array_values( array_diff( $GLOBALS['types_test']['terms'][ $term->term_id ]['members'], [ $user_id ] ) );
	return true;
}

function wp_delete_term( int $term_id, string $taxonomy ) {
	unset( $GLOBALS['types_test']['terms'][ $term_id ] );
	return true;
}

function bp_groups_get_group_types( array $args = [], string $output = 'names' ): array {
	$types = [
		'archived' => (object) [ 'labels' => [ 'name' => 'Archived' ] ],
		'subgroup' => (object) [ 'labels' => [ 'name' => 'Subgroup' ] ],
	];
	foreach ( types_test_custom( 'iarf_group_types' ) as $slug => $definition ) {
		$types[ $slug ] = (object) [ 'labels' => [ 'name' => $definition['name'] ] ];
	}
	return $types;
}

function bp_groups_get_group_type_object( string $slug ): ?object {
	return bp_groups_get_group_types()[ $slug ] ?? null;
}

function groups_get_groups( array $args = [] ): array {
	$found = [];
	foreach ( $GLOBALS['types_test']['groups'] as $id => $group ) {
		if ( isset( $args['group_type'] ) && ! in_array( $args['group_type'], $group['types'], true ) ) continue;
		$found[] = (object) [ 'id' => $id, 'name' => $group['name'] ];
	}
	return [ 'groups' => $found, 'total' => count( $found ) ];
}

function bp_groups_remove_group_type( int $group_id, string $group_type ): bool {
	$GLOBALS['types_test']['groups'][ $group_id ]['types'] = array_values( array_diff( $GLOBALS['types_test']['groups'][ $group_id ]['types'], [ $group_type ] ) );
	return true;
}

require __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-types-service.php';

function types_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) throw new RuntimeException( $message );
}

function types_test_reset(): void {
	$GLOBALS['types_test'] = [
		'options' => [
			'iarf_member_types' => [
				'mentors' => [ 'name' => 'Mentors', 'singular_name' => 'Mentor', 'show_label' => false ],
			],
			'iarf_group_types' => [
				'circle' => [ 'name' => 'Circle', 'singular_name' => 'Circle' ],
			],
		],
		'terms' => [
			11 => [ 'slug' => 'mentors', 'members' => [ 3, 4 ] ],
			12 => [ 'slug' => 'orphan', 'members' => [ 9 ] ],
		],
		'groups' => [
			5 => [ 'name' => 'Circle one', 'types' => [ 'circle' ] ],
			6 => [ 'name' => 'Circle two (hidden)', 'types' => [ 'circle' ] ],
			7 => [ 'name' => 'Other', 'types' => [] ],
			8 => [ 'name' => 'Old circle', 'types' => [ 'old-circle' ] ],
		],
		'fail_member_removal' => false,
	];
}

$service = new IARF_Types_Service();

// Member types: creating.
types_test_reset();
$taken = $service->save_member_type( [ 'slug' => 'mentors', 'name' => 'Other mentors' ] );
types_test_assert( is_wp_error( $taken ) && 409 === $taken->get_error_data()['status'], 'An explicit slug that is in use is refused with 409.' );
types_test_assert( 'Mentors' === types_test_custom( 'iarf_member_types' )['mentors']['name'], 'A refused create leaves the existing type unchanged.' );

$free = $service->save_member_type( [ 'name' => 'Mentors' ] );
types_test_assert( is_array( $free ) && 'mentors-2' === $free['slug'], 'Without a slug, the name gives a free one: ' . json_encode( $free ) );
types_test_assert( 'Mentors' === types_test_custom( 'iarf_member_types' )['mentors']['name'] && 'Mentors' === types_test_custom( 'iarf_member_types' )['mentors-2']['name'], 'The existing type is kept and the new one is added beside it.' );

$first = $service->save_member_type( [ 'name' => 'Женская группа' ] );
$second = $service->save_member_type( [ 'name' => 'Мужская группа' ] );
types_test_assert( 'member-type' === $first['slug'] && 'member-type-2' === $second['slug'], 'Names with no Latin letters get numbered fallbacks, not one shared slug.' );

types_test_reset();
$missing = $service->save_member_type( [ 'slug' => 'brand-new', 'name' => '' ] );
types_test_assert( is_wp_error( $missing ) && 400 === $missing->get_error_data()['status'], 'A type needs a name.' );

types_test_reset();
$orphaned = $service->save_member_type( [ 'slug' => 'orphan', 'name' => 'Orphans' ] );
types_test_assert( is_wp_error( $orphaned ) && 409 === $orphaned->get_error_data()['status'], 'A slug whose term still holds members is refused, so they are not picked up.' );

// Member types: changing has its own call.
types_test_reset();
$changed = $service->save_member_type( [ 'slug' => 'mentors', 'name' => 'Mentors', 'singular_name' => 'Mentor', 'show_label' => true, 'update' => true ] );
types_test_assert( is_array( $changed ) && 'mentors' === $changed['slug'] && true === types_test_custom( 'iarf_member_types' )['mentors']['show_label'], 'Changing a type updates its label settings.' );
types_test_assert( 1 === count( array_filter( array_keys( types_test_custom( 'iarf_member_types' ) ), static fn( $key ) => 'mentors' === $key ) ) && 1 === count( types_test_custom( 'iarf_member_types' ) ), 'Changing a type adds no second entry.' );

$unknown = $service->save_member_type( [ 'slug' => 'nobody', 'name' => 'Nobody', 'update' => true ] );
types_test_assert( is_wp_error( $unknown ) && 404 === $unknown->get_error_data()['status'] && ! isset( types_test_custom( 'iarf_member_types' )['nobody'] ), 'Changing an unknown type is refused and adds nothing.' );

$builtin = $service->save_member_type( [ 'slug' => 'member', 'name' => 'Member', 'show_label' => true, 'update' => true ] );
types_test_assert( is_array( $builtin ) && true === types_test_custom( 'iarf_member_types' )['member']['show_label'], 'A built-in type can have its label switched on.' );

// Member types: deleting and counting.
types_test_reset();
$counts = array_column( $service->get_member_types(), 'member_count', 'slug' );
types_test_assert( 2 === ( $counts['mentors'] ?? null ), 'The list says how many members carry each type.' );

types_test_reset();
$GLOBALS['types_test']['fail_member_removal'] = true;
$failed = $service->delete_member_type( 'mentors' );
types_test_assert( is_wp_error( $failed ) && 500 === $failed->get_error_data()['status'] && isset( types_test_custom( 'iarf_member_types' )['mentors'] ) && 2 === count( $GLOBALS['types_test']['terms'][11]['members'] ), 'A delete that cannot clear the members keeps the type and its members.' );

types_test_reset();
$deleted = $service->delete_member_type( 'mentors' );
types_test_assert( is_array( $deleted ) && 2 === $deleted['members'], 'A delete reports how many members it removed the type from.' );
types_test_assert( ! isset( types_test_custom( 'iarf_member_types' )['mentors'] ) && ! isset( $GLOBALS['types_test']['terms'][11] ), 'The type and its term are removed.' );
types_test_assert( [ 9 ] === $GLOBALS['types_test']['terms'][12]['members'], 'Other members keep their own types.' );

types_test_reset();
$built_in = $service->delete_member_type( 'member' );
types_test_assert( is_wp_error( $built_in ) && 404 === $built_in->get_error_data()['status'], 'A built-in member type cannot be deleted.' );

// Group types.
types_test_reset();
$group_taken = $service->save_group_type( [ 'slug' => 'circle', 'name' => 'Circles again' ] );
types_test_assert( is_wp_error( $group_taken ) && 409 === $group_taken->get_error_data()['status'] && 'Circle' === types_test_custom( 'iarf_group_types' )['circle']['name'], 'An explicit group type slug in use is refused and the type is unchanged.' );

$group_free = $service->save_group_type( [ 'name' => 'Circle' ] );
types_test_assert( is_array( $group_free ) && 'circle-2' === $group_free['slug'], 'A group type without a slug gets a free one from its name.' );

$group_leftover = $service->save_group_type( [ 'slug' => 'old-circle', 'name' => 'Old circles' ] );
types_test_assert( is_wp_error( $group_leftover ) && 409 === $group_leftover->get_error_data()['status'], 'A group type slug that groups still carry is refused.' );

$reserved = $service->save_group_type( [ 'slug' => 'archived', 'name' => 'Archived' ] );
types_test_assert( is_wp_error( $reserved ) && 400 === $reserved->get_error_data()['status'], 'System group types stay reserved.' );

types_test_reset();
$group_counts = array_column( $service->get_group_types(), 'group_count', 'slug' );
types_test_assert( 2 === ( $group_counts['circle'] ?? null ), 'The group type list says how many groups carry each type.' );

types_test_reset();
$group_deleted = $service->delete_group_type( 'circle' );
types_test_assert( is_array( $group_deleted ) && 2 === $group_deleted['groups'], 'A group type delete reports how many groups it was removed from.' );
types_test_assert( ! isset( types_test_custom( 'iarf_group_types' )['circle'] ), 'The group type is removed from the site.' );
types_test_assert( [] === $GLOBALS['types_test']['groups'][5]['types'] && [] === $GLOBALS['types_test']['groups'][6]['types'], 'Every group that carried the type loses it, hidden groups included.' );
types_test_assert( [ 'old-circle' ] === $GLOBALS['types_test']['groups'][8]['types'], 'Other groups keep their types.' );

types_test_reset();
$system_delete = $service->delete_group_type( 'archived' );
types_test_assert( is_wp_error( $system_delete ) && 400 === $system_delete->get_error_data()['status'], 'A system group type cannot be deleted.' );

echo "Types service tests passed.\n";
