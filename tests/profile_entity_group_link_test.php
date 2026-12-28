<?php
/** A chapter or organisation name links to the group of that name, one slug at a time, and only where the viewer may see it. */

declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['entity_link_groups'] = [
	3 => (object) [ 'id' => 3, 'slug' => 'british-chapter', 'status' => 'public' ],
	4 => (object) [ 'id' => 4, 'slug' => 'chapter', 'status' => 'public' ],
	5 => (object) [ 'id' => 5, 'slug' => 'secret-circle', 'status' => 'hidden' ],
];
$GLOBALS['entity_link_members'] = [ 7 => [ 5 ] ];

function __( string $text, string $domain = 'default' ): string { return $text; }
function add_filter( ...$args ): bool { return true; }
function home_url( string $path = '' ): string { return 'https://example.test' . $path; }
function sanitize_title( string $title ): string {
	return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $title ) ), '-' );
}
function groups_get_group( array $args ): ?object {
	return $GLOBALS['entity_link_groups'][ (int) ( $args['group_id'] ?? 0 ) ] ?? null;
}
function groups_is_user_member( int $user_id, int $group_id ): bool {
	return in_array( $group_id, $GLOBALS['entity_link_members'][ $user_id ] ?? [], true );
}

final class BP_Groups_Group {
	/** Mirrors BuddyPress: a string slug is split on spaces and commas, and any part may match, ignoring case as the database does. */
	public static function group_exists( $slug ): ?int {
		foreach ( preg_split( '/[ ,]+/', (string) $slug ) ?: [] as $part ) {
			foreach ( $GLOBALS['entity_link_groups'] as $group ) {
				if ( strtolower( $group->slug ) === strtolower( $part ) ) {
					return $group->id;
				}
			}
		}
		return null;
	}
	public static function get_id_from_slug( $slug ): ?int {
		return self::group_exists( $slug );
	}
}

function entity_link_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/helpers.php';

entity_link_assert(
	'https://example.test/network/groups/british-chapter/' === iarf_get_entity_url_by_name( 'British Chapter' ),
	'A two-word chapter name links to its own group, not to a group named by one of its words.'
);
entity_link_assert(
	null === iarf_get_entity_url_by_name( 'Chapter Without Group' ),
	'A name with no group of its own gets no link, even when one of its words is a group slug.'
);
entity_link_assert(
	null === iarf_get_entity_url_by_name( 'Secret Circle' ),
	'A hidden group gets no link for a viewer who is not a member.'
);
entity_link_assert(
	'https://example.test/network/groups/secret-circle/' === iarf_get_entity_url_by_name( 'Secret Circle', 7 ),
	'A hidden group gets its link for a member who may see it.'
);
entity_link_assert( null === iarf_get_entity_url_by_name( '   ' ), 'A blank name gets no link.' );

echo "Profile entity group link tests passed.\n";
