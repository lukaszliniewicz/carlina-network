<?php
/** Saving an empty group description clears the text that was there, and the group keeps its name. */

declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
}

final class BP_Groups_Group {
	public int $id = 0;
	public string $name = '';
	public string $description = '';
	public string $status = 'public';
	public string $slug = '';

	/** Writes this copy back to the stand-in database, as BuddyPress does. */
	public function save(): bool {
		$GLOBALS['group_db'][ $this->id ] = clone $this;
		return true;
	}
}

$GLOBALS['group_db'] = [];
$GLOBALS['group_hooks'] = [];

function __( string $text, string $domain = 'default' ): string { return $text; }
function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }
function get_current_user_id(): int { return 7; }
function sanitize_text_field( $value ): string { return trim( (string) $value ); }
function wp_kses_post( $value ): string { return (string) $value; }
function do_action( string $hook, ...$args ): void { $GLOBALS['group_hooks'][] = [ $hook, $args[0] ?? null ]; }
function groups_get_group( array $args ): ?BP_Groups_Group {
	$id = (int) ( $args['group_id'] ?? 0 );
	return isset( $GLOBALS['group_db'][ $id ] ) ? clone $GLOBALS['group_db'][ $id ] : null;
}
/** As BuddyPress 14 does for an existing group: an empty description keeps the stored one. */
function groups_create_group( array $args ): int|false {
	$stored = $GLOBALS['group_db'][ (int) $args['group_id'] ];
	$group = clone $stored;
	$group->name = (string) $args['name'];
	$group->description = '' !== (string) $args['description'] ? (string) $args['description'] : $stored->description;
	$group->save();
	do_action( 'groups_update_group', $group->id, $group );
	do_action( 'groups_created_group', $group->id, $group );
	return $group->id;
}

function groups_get_groupmeta( int $group_id, string $key, bool $single = false ): string { return ''; }
function groups_update_groupmeta( int $group_id, string $key, $value ): bool { return true; }

/** Only the hierarchy summary that the save returns; no parent or child is set in this test. */
final class IARF_Group_Hierarchy_Service {
	public static function instance(): self { return new self(); }
	public function get_hierarchy_data( $group_id ): array { return []; }
}

function group_description_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

$trustees = new BP_Groups_Group();
$trustees->id = 7;
$trustees->name = 'Trustees';
$trustees->description = 'Old text';
$trustees->slug = 'trustees';
$GLOBALS['group_db'][7] = $trustees;

$groups = new IARF_Group_Service();

$saved = $groups->update_group_settings( 7, [ 'description' => '' ] );
group_description_assert( ! is_wp_error( $saved ) && true === ( $saved['success'] ?? null ), 'Saving an empty description succeeds.' );
group_description_assert( '' === $GLOBALS['group_db'][7]->description, 'The stored description is cleared: ' . var_export( $GLOBALS['group_db'][7]->description, true ) );
group_description_assert( 'Trustees' === $GLOBALS['group_db'][7]->name, 'The name is kept when only the description is saved.' );
group_description_assert( in_array( [ 'groups_update_group', 7 ], $GLOBALS['group_hooks'], true ), 'Listeners still hear that the group was updated.' );

$changed = $groups->update_group_settings( 7, [ 'description' => 'New text' ] );
group_description_assert( ! is_wp_error( $changed ), 'A new description is saved.' );
group_description_assert( 'New text' === $GLOBALS['group_db'][7]->description, 'The new description is stored.' );

echo "Group description clearing tests passed.\n";
