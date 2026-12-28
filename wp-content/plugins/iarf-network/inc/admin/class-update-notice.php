<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells WordPress about new versions, which are published as releases on GitHub.
 *
 * The header `Update URI` in iarf-network.php keeps WordPress.org out of it and makes WordPress ask this filter
 * instead, twice a day as for every plugin. What it does with the answer is WordPress's: the notice in the list of
 * plugins, the button, and the automatic updates that an administrator may switch on.
 */
final class IARF_Update_Notice {
	/** The plugin among the files of a release. */
	private const PACKAGE = 'iarf-network.zip';

	/** What WordPress calls the plugin in its lists and in the window "View details". */
	private const SLUG = 'iarf-network';

	public static function register_hooks(): void {
		add_filter( 'update_plugins_github.com', array( self::class, 'answer' ), 10, 3 );
		add_filter( 'plugins_api', array( self::class, 'details' ), 10, 3 );
	}

	/**
	 * The newest release, for this plugin and no other from GitHub.
	 *
	 * @param mixed $update      What is known so far: false, or the answer of another callback.
	 * @param mixed $plugin_data The plugin's header.
	 * @param mixed $plugin_file The plugin's file, below the folder of plugins.
	 * @return mixed `slug`, `version`, `url` and `package`, or what was known so far.
	 */
	public static function answer( $update, $plugin_data, $plugin_file ) {
		if ( plugin_basename( self::plugin_file() ) !== $plugin_file ) {
			return $update;
		}
		/**
		 * Filters whether the Network asks GitHub for its newest release.
		 * Return false on a site whose host installs new versions.
		 *
		 * @param bool $wanted True.
		 */
		if ( ! apply_filters( 'iarf_network_update_check', true ) ) {
			return $update;
		}
		$repository = self::repository();
		$version    = '' === $repository ? null : self::newest( $repository );
		if ( null === $version ) {
			return $update;
		}
		return array(
			'slug'    => self::SLUG,
			'version' => $version,
			'url'     => "https://github.com/{$repository}/releases/tag/v{$version}",
			'package' => "https://github.com/{$repository}/releases/download/v{$version}/" . self::PACKAGE,
		);
	}

	/**
	 * The window "View details" of the Plugins screen. WordPress would ask WordPress.org, which does not know the
	 * plugin, and GitHub does not let its pages be shown inside another, so the window names the page instead.
	 *
	 * @param mixed $result    What is known so far: false, or the answer of another callback.
	 * @param mixed $action    What WordPress asks for.
	 * @param mixed $arguments The question, with the plugin's `slug`.
	 * @return mixed An object in the form WordPress.org would answer in, or what was known so far.
	 */
	public static function details( $result, $action, $arguments ) {
		$repository = self::repository();
		if ( 'plugin_information' !== $action || self::SLUG !== ( $arguments->slug ?? '' ) || '' === $repository ) {
			return $result;
		}
		$plugin = get_file_data( self::plugin_file(), array( 'name' => 'Plugin Name', 'author' => 'Author' ) );
		$page   = "https://github.com/{$repository}/releases";
		return (object) array(
			'name'     => $plugin['name'],
			'slug'     => self::SLUG,
			'author'   => esc_html( $plugin['author'] ),
			'homepage' => "https://github.com/{$repository}",
			'sections' => array(
				/* translators: %s: the address of a page on GitHub. */
				'changelog' => '<p>' . sprintf( esc_html__( 'What changed in each version is described at %s.', 'iarf-network' ), '<a href="' . esc_url( $page ) . '" target="_blank">' . esc_html( $page ) . '</a>' ) . '</p>',
			),
		);
	}

	/** Where the source is, as `owner/name` on GitHub, from the plugin's own header; '' when the header names no such place. */
	public static function repository(): string {
		$header = get_file_data( self::plugin_file(), array( 'address' => 'Update URI' ) );
		return 1 === preg_match( '#^https://github\.com/([A-Za-z0-9-]+/[A-Za-z0-9._-]+)/?$#D', (string) $header['address'], $match ) ? $match[1] : '';
	}

	/** A page of the handbook in the source, or ''. */
	public static function guide( string $page ): string {
		$repository = self::repository();
		return '' === $repository ? '' : "https://github.com/{$repository}/blob/main/docs/{$page}";
	}

	private static function plugin_file(): string {
		return dirname( __DIR__, 2 ) . '/iarf-network.php';
	}

	/** The version of the newest release that holds the plugin, or null when there is no clear answer. */
	private static function newest( string $repository ): ?string {
		$response = wp_safe_remote_get(
			"https://api.github.com/repos/{$repository}/releases/latest",
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 512 * KB_IN_BYTES,
				// WordPress would send the site's address.
				'user-agent'          => 'IARF-Network/' . IARF_NETWORK_VERSION,
				'headers'             => array( 'Accept' => 'application/vnd.github+json' ),
			)
		);
		if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$release = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $release ) || ! is_string( $release['tag_name'] ?? null ) || 1 !== preg_match( '/^v([0-9]+\.[0-9]+\.[0-9]+)$/D', $release['tag_name'], $tag ) ) {
			return null;
		}
		$files = is_array( $release['assets'] ?? null ) ? array_column( $release['assets'], 'name' ) : array();
		return in_array( self::PACKAGE, $files, true ) ? $tag[1] : null;
	}
}
