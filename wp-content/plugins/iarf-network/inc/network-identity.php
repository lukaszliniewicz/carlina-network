<?php
/**
 * What this site calls its network.
 *
 * One stored setting, the `iarf_network_identity` option, names the network in
 * the app, the installed app's manifest, notifications, calendar files and
 * personal-data exports. A site that stores nothing uses its WordPress title.
 * See docs/NETWORK_IDENTITY.md.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reduce a stored or filtered name to one line of plain text.
 *
 * WordPress stores the site title with its entities encoded, and names are
 * printed by React, JSON and calendar files as well as by HTML templates, so
 * the plain text is kept here and each place escapes it for itself.
 *
 * @param mixed $value Raw value.
 * @return string
 */
function iarf_network_identity_text( mixed $value ): string {
	if ( ! is_scalar( $value ) ) {
		return '';
	}
	$text = wp_specialchars_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES );
	return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
}

/**
 * The values stored in `iarf_network_identity`, after its filter and before any fallback.
 *
 * The names are plain text. The colour and icon addresses are checked where they are used.
 *
 * @return array<string, mixed>
 */
function iarf_network_identity_stored(): array {
	$stored = get_option( 'iarf_network_identity', array() );
	/**
	 * Filters the site's identity before the fallbacks apply.
	 *
	 * @param array $stored Stored values: name, short_name, site_label and description for the names; theme_color,
	 *                      icon_192, icon_512, maskable_192, maskable_512 and badge for the app's colour and icons.
	 */
	$stored = apply_filters( 'iarf_network_identity', is_array( $stored ) ? $stored : array() );
	return is_array( $stored ) ? $stored : array();
}

/**
 * The site's names for its network, each one filled in.
 *
 * - `name`: the network, as in "See how the … works".
 * - `short_name`: the organisation or app in a word, as in "Install the … app".
 * - `site_label`: the public website, as in "Article for …".
 * - `description`: the installed app's description; may be empty.
 *
 * @return array{name: string, short_name: string, site_label: string, description: string}
 */
function iarf_network_identity(): array {
	$names  = array_intersect_key( iarf_network_identity_stored(), array_flip( array( 'name', 'short_name', 'site_label', 'description' ) ) );
	$stored = array_map( 'iarf_network_identity_text', $names );
	$text   = static fn( string $key ): string => $stored[ $key ] ?? '';

	$site_name  = iarf_network_identity_text( get_bloginfo( 'name' ) );
	$name       = $text( 'name' ) ?: ( $site_name ?: 'Network' );
	$short_name = $text( 'short_name' ) ?: $name;
	$host       = (string) preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

	return array(
		'name'        => $name,
		'short_name'  => $short_name,
		'site_label'  => $text( 'site_label' ) ?: ( $host ?: $name ),
		'description' => $text( 'description' ) ?: iarf_network_identity_text( get_bloginfo( 'description' ) ),
	);
}

/** The network's name, in plain text. */
function iarf_network_name(): string {
	return iarf_network_identity()['name'];
}

/** The short name of the organisation or app, in plain text. */
function iarf_network_short_name(): string {
	return iarf_network_identity()['short_name'];
}

/** The site's own colour, as six hex digits: the app's window, and the links and buttons of the mails. */
function iarf_network_theme_colour(): string {
	$colour = iarf_network_identity_stored()['theme_color'] ?? '';
	return is_string( $colour ) && 1 === preg_match( '/^#[0-9a-f]{6}$/i', $colour ) ? $colour : '#1F2937';
}

/**
 * The app's colour and icons, as the manifest, the page head and push messages give them.
 *
 * A value stored in `iarf_network_identity` comes first, then the site's own icon, then the neutral mark the build
 * ships. A maskable icon with no value of its own uses the app icon the site set, then its site icon, then the
 * neutral maskable mark, whose mark lies inside the safe circle.
 *
 * @param string|null $dist_base The built files' path, with a trailing slash. Defaults to where the plugin is.
 * @return array{theme_color: string, badge: string, any: array<int, string>, maskable: array<int, string>}
 */
function iarf_network_app_identity( ?string $dist_base = null ): array {
	$stored  = iarf_network_identity_stored();
	$dist    = $dist_base ?? iarf_network_web_app_dist_path();
	$address = static function ( string $key ) use ( $stored ): string {
		$value = $stored[ $key ] ?? '';
		return is_string( $value ) && 1 === preg_match( '#^(https?://\S+|/(?!/)\S*)$#', $value ) ? $value : '';
	};
	$identity = array(
		'theme_color' => iarf_network_theme_colour(),
		'badge'       => $address( 'badge' ) ?: $dist . 'badge.png',
		'any'         => array(),
		'maskable'    => array(),
	);
	foreach ( array( 192, 512 ) as $size ) {
		$site_icon = function_exists( 'get_site_icon_url' ) ? (string) get_site_icon_url( $size ) : '';
		$identity['any'][ $size ]      = $address( 'icon_' . $size ) ?: $site_icon ?: $dist . 'pwa-' . $size . '.png';
		$identity['maskable'][ $size ] = $address( 'maskable_' . $size ) ?: $address( 'icon_' . $size ) ?: $site_icon ?: $dist . 'pwa-maskable-' . $size . '.png';
	}
	return $identity;
}

/**
 * The built web app manifest with this site's names in it.
 *
 * @param string      $built     Manifest JSON from the frontend build.
 * @param string      $site_base The site's root path, with a trailing slash: `/`, or `/blog/` below a subdirectory.
 * @param string|null $dist_base The built files' path, with a trailing slash, when the plugin is not in the default place.
 * @return string Manifest JSON; the built one when it cannot be read.
 */
function iarf_network_web_app_manifest( string $built, string $site_base = '/', ?string $dist_base = null ): string {
	$manifest = json_decode( $built, true );
	if ( ! is_array( $manifest ) ) {
		return $built;
	}
	$identity               = iarf_network_identity();
	$manifest['name']       = $identity['name'];
	$manifest['short_name'] = $identity['short_name'];
	unset( $manifest['description'] );
	if ( '' !== $identity['description'] ) {
		$manifest['description'] = $identity['description'];
	}
	// A site in a subdirectory names its own scope and app address. A site at the root keeps the built values.
	if ( '/' !== $site_base ) {
		$manifest['scope']     = $site_base;
		$manifest['id']        = $site_base . 'network/';
		$manifest['start_url'] = $site_base . 'network/';
	}
	$app                     = iarf_network_app_identity( $dist_base ?? iarf_network_build_dist_path() );
	$manifest['theme_color'] = $app['theme_color'];
	if ( isset( $manifest['icons'] ) && is_array( $manifest['icons'] ) ) {
		foreach ( $manifest['icons'] as $index => $icon ) {
			if ( ! is_array( $icon ) ) {
				continue;
			}
			$size = (int) strtok( (string) ( $icon['sizes'] ?? '' ), 'x' );
			$set  = 'maskable' === ( $icon['purpose'] ?? '' ) ? $app['maskable'] : $app['any'];
			if ( isset( $set[ $size ] ) ) {
				$manifest['icons'][ $index ]['src'] = $set[ $size ];
			}
		}
	}
	$json = wp_json_encode( $manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	return is_string( $json ) ? $json : $built;
}

/**
 * Where the frontend build puts the plugin's files, as a URL path, for the default layout.
 *
 * @return string
 */
function iarf_network_build_dist_path(): string {
	return '/wp-content/plugins/iarf-network/frontend/dist/';
}

/**
 * Where the plugin's built files are on this site, as a URL path with a trailing slash. A moved wp-content or a
 * site in a subdirectory changes it; the default layout returns the build's own path.
 *
 * @return string
 */
function iarf_network_web_app_dist_path(): string {
	$path = wp_parse_url( plugins_url( 'frontend/dist/', dirname( __DIR__ ) . '/iarf-network.php' ), PHP_URL_PATH );
	if ( ! is_string( $path ) || '' === $path ) {
		return iarf_network_build_dist_path();
	}
	return rtrim( $path, '/' ) . '/';
}

/**
 * The statement that tells the worker where the site's root and the built files are, and which icon and badge the
 * site's push messages show when they are not the built ones. It is empty when all of these are in the default
 * places, so a root site gets the built worker unchanged.
 *
 * @param string $site_base The site's root path, with a trailing slash.
 * @param string $dist_base The built files' path, with a trailing slash.
 * @return string
 */
function iarf_network_worker_config_script( string $site_base, string $dist_base ): string {
	$app    = iarf_network_app_identity( $dist_base );
	$config = array(
		'siteBase' => $site_base,
		'distBase' => $dist_base,
	);
	// The worker shows the built icon and badge unless the site names others, so only the names that differ are sent.
	if ( $app['any'][192] !== $dist_base . 'pwa-192.png' ) {
		$config['appIcon'] = $app['any'][192];
	}
	if ( $app['badge'] !== $dist_base . 'badge.png' ) {
		$config['appBadge'] = $app['badge'];
	}
	if ( '/' === $site_base && iarf_network_build_dist_path() === $dist_base && 2 === count( $config ) ) {
		return '';
	}
	$json = wp_json_encode( $config, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG );
	return is_string( $json ) ? 'self.IARF_WORKER_CONFIG = ' . $json . ";\n" : '';
}

/**
 * What the manifest address answers: the body, its validator and how long a browser may keep it.
 *
 * The manifest holds only the site's names, which are the same for every visitor, so one copy may be
 * kept by the browser and by shared caches for an hour. The validator changes with the names, and a
 * browser that already holds the current copy gets 304 without a body.
 *
 * @param string $built         The packaged manifest.
 * @param string      $if_none_match The request's If-None-Match header, or ''.
 * @param string      $site_base     The site's root path, with a trailing slash.
 * @param string|null $dist_base     The built files' path, with a trailing slash, when it is not the default.
 * @return array{status:int,headers:array<string,string>,body:string}
 */
function iarf_network_web_app_manifest_response( string $built, string $if_none_match, string $site_base = '/', ?string $dist_base = null ): array {
	$body = iarf_network_web_app_manifest( $built, $site_base, $dist_base );
	$etag = '"' . md5( $body ) . '"';

	$headers = array(
		'Content-Type'                => 'application/manifest+json; charset=utf-8',
		'Access-Control-Allow-Origin' => '*',
		'Cache-Control'               => 'public, max-age=3600',
		'ETag'                        => $etag,
	);

	$offered = array_map(
		static fn( string $value ): string => (string) preg_replace( '/^W\//', '', trim( $value ) ),
		explode( ',', $if_none_match )
	);
	if ( in_array( $etag, $offered, true ) ) {
		return array(
			'status'  => 304,
			'headers' => $headers,
			'body'    => '',
		);
	}

	return array(
		'status'  => 200,
		'headers' => $headers,
		'body'    => $body,
	);
}
