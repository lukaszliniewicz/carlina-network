<?php
/** The group documents screen lists every group, hidden ones included, with its Drive folders. */

declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = [] ) {}
}

// Stand-in for BuddyPress's group query: a hidden group is left out unless show_hidden is asked for.
$GLOBALS['drive_groups'] = [
	3 => (object) [ 'id' => 3, 'name' => 'Open Chapter', 'slug' => 'open-chapter', 'status' => 'public' ],
	4 => (object) [ 'id' => 4, 'name' => 'Working Circle', 'slug' => 'working-circle', 'status' => 'hidden' ],
];

function __( string $text, string $domain = 'default' ): string { return $text; }
// The site's documents setting is stored; members-only is a value the access rules accept.
function get_option( string $option, $default = false ) { return 'members'; }
function groups_get_groups( array $args = [] ): array {
	$groups = [];
	foreach ( $GLOBALS['drive_groups'] as $group ) {
		if ( 'hidden' === $group->status && empty( $args['show_hidden'] ) ) {
			continue;
		}
		$groups[] = $group;
	}
	return [ 'groups' => $groups, 'total' => count( $groups ) ];
}
function groups_get_groupmeta( int $group_id, string $key, bool $single = false ): string { return ''; }
function rest_ensure_response( $data ) { return $data; }

function drive_groups_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

$listed = ( new IARF_Group_Service() )->admin_get_groups_drive_settings();
$slugs = array_column( $listed, 'slug' );

drive_groups_assert( in_array( 'open-chapter', $slugs, true ), 'A public group is listed.' );
drive_groups_assert( in_array( 'working-circle', $slugs, true ), 'A hidden group is listed, so its Drive folders can be connected: ' . implode( ', ', $slugs ) );

echo "Group documents hidden group tests passed.\n";
