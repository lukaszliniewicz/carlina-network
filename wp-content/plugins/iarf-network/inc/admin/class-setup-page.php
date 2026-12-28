<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings > (name of the Network): what a new site still needs, and what it can add.
 *
 * The page reads the state of each part from the code that uses it, so it cannot say something else than Site Health
 * or the app. It changes only what a button or the form on it changes: the BuddyPress parts, and the name and colour.
 * A new site goes through the same parts step by step first, on the screen of IARF_First_Setup.
 */
final class IARF_Setup_Page {
	public const SLUG = 'iarf-network-setup';

	/** Set when the plugin is switched on for the first time, and removed at the end of the first set-up, when this page was opened, or when the notice was put away. */
	public const OFFERED = 'iarf_network_setup_offered';

	private const SAVE  = 'iarf_network_setup_identity';
	private const LATER = 'iarf_network_setup_later';

	/** The colour the app has until the site chooses one. */
	private const NEUTRAL_COLOUR = '#1f2937';

	public static function register_hooks(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_action( 'admin_notices', array( self::class, 'offer' ) );
		add_action( 'admin_post_' . self::SAVE, array( self::class, 'save_identity' ) );
		add_action( 'admin_post_' . self::LATER, array( self::class, 'put_away' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( dirname( __DIR__, 2 ) . '/iarf-network.php' ), array( self::class, 'add_link' ) );
	}

	public static function add_page(): void {
		$hook = add_options_page( self::title(), esc_html( iarf_network_name() ), 'manage_options', self::SLUG, array( self::class, 'render' ) );
		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, static function (): void { delete_option( self::OFFERED ); } );
		}
	}

	/** The link in the plugin's row on the Plugins screen. */
	public static function add_link( mixed $links ): array {
		$link = '<a href="' . esc_url( get_option( self::OFFERED ) ? IARF_First_Setup::address() : self::address() ) . '">' . esc_html__( 'Set up', 'iarf-network' ) . '</a>';
		return array_merge( array( $link ), is_array( $links ) ? $links : array() );
	}

	/** One notice on the dashboard and the Plugins screen of a new site. */
	public static function offer(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) || ! current_user_can( 'manage_options' ) || ! get_option( self::OFFERED ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>%1$s</p><p><a class="button button-primary" href="%2$s">%3$s</a> <a class="button-link" href="%4$s">%5$s</a></p></div>',
			esc_html__( 'Your members’ network is installed. A few steps put in place what it needs, and give it a name and a colour.', 'iarf-network' ),
			esc_url( IARF_First_Setup::address() ),
			esc_html__( 'Set up', 'iarf-network' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::LATER ), self::LATER ) ),
			esc_html__( 'Not now', 'iarf-network' )
		);
	}

	public static function put_away(): void {
		self::admit( self::LATER );
		delete_option( self::OFFERED );
		self::leave( wp_get_referer() ?: admin_url() );
	}

	public static function save_identity(): void {
		self::admit( self::SAVE );
		self::keep_identity();
		self::leave( add_query_arg( 'saved', '1', self::address() ) );
	}

	/** Keep the names and the colour from a form. The other values of the option, such as its pictures, stay. */
	public static function keep_identity(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The two callers have checked the nonce and the capability.
		$given = array();
		foreach ( array( 'name', 'short_name', 'theme_color' ) as $key ) {
			$given[ $key ] = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$stored = get_option( 'iarf_network_identity', array() );
		update_option( 'iarf_network_identity', self::identity_with( is_array( $stored ) ? $stored : array(), $given ) );
	}

	/**
	 * The stored identity with the form's values. An empty name goes back to the site's title, and the colour that a
	 * site without one shows is not stored, so a later change of the default reaches the site.
	 *
	 * @param array<string,mixed>  $stored The option as it is.
	 * @param array<string,string> $given  name, short_name and theme_color as they were sent.
	 * @return array<string,mixed>
	 */
	public static function identity_with( array $stored, array $given ): array {
		foreach ( array( 'name', 'short_name' ) as $key ) {
			$stored[ $key ] = mb_substr( trim( $given[ $key ] ?? '' ), 0, 80 );
		}
		$colour                = strtolower( trim( $given['theme_color'] ?? '' ) );
		$stored['theme_color'] = 1 === preg_match( '/^#[0-9a-f]{6}$/D', $colour ) && self::NEUTRAL_COLOUR !== $colour ? $colour : '';
		return array_filter( $stored, static fn( $value ): bool => '' !== $value );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap iarf-network-setup"><h1>' . esc_html( self::title() ) . '</h1>';
		echo '<style>.iarf-network-setup table{max-width:60rem}.iarf-network-setup td,.iarf-network-setup th{vertical-align:top;padding:.8rem .7rem}.iarf-network-setup .state{width:7rem;white-space:nowrap;font-weight:600}.iarf-network-setup .state-missing{color:#b32d2e}.iarf-network-setup .state-ready{color:#00712b}.iarf-network-setup .action{width:14rem}.iarf-network-setup td p{margin:.2rem 0 0;max-width:38rem}.iarf-network-setup h2{margin-top:2rem}@media(max-width:782px){.iarf-network-setup td,.iarf-network-setup th{display:block;width:auto!important}}</style>';
		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Chooses a sentence only.
			wp_admin_notice( __( 'The name and the colour are saved.', 'iarf-network' ), array( 'type' => 'success' ) );
		}
		$needed  = self::needed();
		$missing = count( array_filter( $needed, static fn( array $part ): bool => 'missing' === $part['state'] ) );
		echo '<p>' . ( 0 === $missing
			? wp_kses_post( sprintf(
				/* translators: %s: link to the app, labelled with its address. */
				__( 'Everything the app needs is in place. Members find it at %s.', 'iarf-network' ),
				self::link( home_url( '/network/' ), home_url( '/network/' ) )
			) )
			: esc_html( sprintf(
				/* translators: %d: number of parts. */
				_n( '%d part is still missing.', '%d parts are still missing.', $missing, 'iarf-network' ),
				$missing
			) ) ) . ' ' . self::link( IARF_First_Setup::address(), __( 'Go through it step by step', 'iarf-network' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link() escapes both.
		self::render_parts( __( 'What it needs', 'iarf-network' ), $needed );
		self::render_identity();
		self::render_parts( __( 'Members and e-mail', 'iarf-network' ), self::people() );
		self::render_parts( __( 'What you can add', 'iarf-network' ), self::extras() );
		$guide = IARF_Update_Notice::guide( 'SETTINGS.md' );
		if ( '' !== $guide ) {
			echo '<p>' . wp_kses_post( sprintf(
				/* translators: %s: link to the list of settings, labelled "list of settings". */
				__( 'Keys and addresses of other services are set in wp-config.php, so they are not in the database. The %s names each one.', 'iarf-network' ),
				self::link( $guide, __( 'list of settings', 'iarf-network' ) )
			) ) . '</p>';
		}
		echo '</div>';
	}

	/** @return list<array{state:string,title:string,text:string,action:string,fix:bool}> `fix`: the first set-up puts it in place itself. */
	public static function needed(): array {
		$components = array() === iarf_network_missing_buddypress_components();
		$pretty     = iarf_network_permalinks_are_pretty();
		$tables     = array() === IARF_Schema_Installers::missing_tables();
		$folder     = IARF_Media_Site_Health::private_folder_result();
		$enable     = '';
		if ( ! $components && function_exists( 'bp_is_active' ) ) {
			$enable = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="iarf_network_enable_buddypress_components" />'
				. wp_nonce_field( 'iarf_network_enable_buddypress_components', '_wpnonce', true, false )
				. '<button type="submit" class="button button-primary">' . esc_html__( 'Switch on', 'iarf-network' ) . '</button></form>';
		}
		return array(
			self::part( $components ? 'ready' : 'missing', __( 'Groups and messages', 'iarf-network' ), $components
				? __( 'BuddyPress keeps the groups, the posts and the private messages.', 'iarf-network' )
				: __( 'BuddyPress has these parts switched off, so there are no groups and no messages yet.', 'iarf-network' ), $enable, '' !== $enable ),
			self::part( $pretty ? 'ready' : 'missing', __( 'Addresses', 'iarf-network' ), $pretty
				? __( 'The app, the events and the courses open at readable addresses.', 'iarf-network' )
				: __( 'The app cannot open at the plain addresses that WordPress uses now.', 'iarf-network' ),
				$pretty ? '' : self::link( admin_url( 'options-permalink.php' ), __( 'Choose another structure', 'iarf-network' ) ), ! $pretty ),
			self::part( $tables ? 'ready' : 'missing', __( 'Database', 'iarf-network' ), $tables
				? __( 'All tables are there.', 'iarf-network' )
				: __( 'Some tables are missing. Switch the plugin off and on again to make them. Site Health names them.', 'iarf-network' ),
				$tables ? '' : self::link( admin_url( 'site-health.php' ), __( 'Open Site Health', 'iarf-network' ) ) ),
			self::part( 'good' === $folder['status'] ? 'ready' : 'missing', __( 'Folder for protected files', 'iarf-network' ), wp_strip_all_tags( $folder['description'] ),
				'good' === $folder['status'] ? '' : self::link( IARF_Update_Notice::guide( 'INSTALL.md#protected-files' ), __( 'How to choose a folder', 'iarf-network' ) ) ),
		);
	}

	/** @return list<array{state:string,title:string,text:string,action:string,fix:bool}> Sign-up, then e-mail. */
	public static function people(): array {
		$open   = IARF_Registration_Access_Policy::sign_up_offered();
		$sender = IARF_Email_Identity_Resolver::resolve();
		$from   = $sender instanceof IARF_Email_Identity ? $sender->from_address() : '';
		return array(
			self::part( $open ? 'on' : 'off', __( 'Sign-up', 'iarf-network' ), $open
				? __( 'New people can sign up. The form, its questions and the approval are set in the app.', 'iarf-network' )
				: __( 'Nobody can sign up yet. Make the form in the app and publish it, or add accounts under Users.', 'iarf-network' ),
				self::link( home_url( '/network/admin/profiles/' ), __( 'Profile fields and sign-up', 'iarf-network' ) ) ),
			self::part( '' === $from ? 'off' : 'on', __( 'E-mail', 'iarf-network' ), '' === $from
				? __( 'Set the sender of the e-mails.', 'iarf-network' )
				/* translators: %s: an e-mail address. */
				: sprintf( __( 'Notifications and digests are sent from %s. Send yourself a test there before you invite people.', 'iarf-network' ), $from ),
				self::link( home_url( '/network/admin/email/' ), __( 'Sender and test e-mail', 'iarf-network' ) ) ),
		);
	}

	/** @return list<array{state:string,title:string,text:string,action:string,fix:bool}> */
	public static function extras(): array {
		$live    = iarf_socket_redis_status();
		$push    = '' !== iarf_vapid_public_key() && '' !== iarf_vapid_private_key();
		$google  = ( new IARF_Google_Identity_Configuration() )->read();
		$sign_in = is_array( $google ) && $google['enabled'];
		$zoom    = '' !== (string) get_option( 'iarf_zoom_account_id', '' ) && '' !== (string) get_option( 'iarf_zoom_client_id', '' );
		$library = function_exists( 'free_library_product_name' );
		return array(
			self::part( 'ready' === $live['state'] ? 'on' : ( 'not_configured' === $live['state'] ? 'off' : 'missing' ), __( 'Live messages', 'iarf-network' ), 'ready' === $live['state']
				? __( 'New messages and notifications appear at once.', 'iarf-network' )
				: ( 'not_configured' === $live['state']
					? __( 'New messages and notifications appear after 15 to 60 seconds. With the relay and a Redis server they appear at once.', 'iarf-network' )
					: $live['message'] ) ),
			self::part( $push ? 'on' : 'off', __( 'Notifications on the phone', 'iarf-network' ), $push
				? __( 'Members can allow notifications in their settings, also while the app is closed.', 'iarf-network' )
				: __( 'With a pair of web push keys, members can get notifications while the app is closed.', 'iarf-network' ) ),
			self::part( $zoom ? 'on' : 'off', __( 'Zoom', 'iarf-network' ), $zoom
				? __( 'Meetings and course sessions can have a Zoom call.', 'iarf-network' )
				: __( 'With a Zoom account, meetings and course sessions get a call, and their recordings come back by themselves.', 'iarf-network' ),
				self::link( home_url( '/network/admin/zoom/' ), __( 'Zoom in the app', 'iarf-network' ) ) ),
			self::part( $sign_in ? 'on' : 'off', __( 'Sign-in with Google', 'iarf-network' ), $sign_in
				? __( 'Members can sign in with their Google account.', 'iarf-network' )
				: __( 'With a Google sign-in client, members can sign in with their Google account.', 'iarf-network' ) ),
			self::part( $library ? 'on' : 'off', $library ? free_library_product_name() : 'Carlina Library', $library
				? __( 'Courses can use its books, files, films and authors.', 'iarf-network' )
				: __( 'This plugin adds books and articles to courses, uploaded files, files from Google Drive, and films sent to YouTube.', 'iarf-network' ),
				$library ? '' : self::link( 'https://github.com/lukaszliniewicz/carlina-library', __( 'About the plugin', 'iarf-network' ) ) ),
		);
	}

	private static function render_identity(): void {
		$names  = iarf_network_identity();
		$stored = get_option( 'iarf_network_identity', array() );
		$stored = is_array( $stored ) ? $stored : array();
		echo '<h2>' . esc_html__( 'Name and colour', 'iarf-network' ) . '</h2>';
		if ( has_filter( 'iarf_network_identity' ) ) {
			/* translators: %s: name of the Network. */
			echo '<p>' . esc_html( sprintf( __( 'The name is “%s”. This site’s own code sets it, together with the colour and the pictures, so it cannot be changed here.', 'iarf-network' ), $names['name'] ) ) . '</p>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::SAVE ) . '" />';
		wp_nonce_field( self::SAVE );
		echo '<table class="form-table" role="presentation">';
		self::render_field( 'name', __( 'Name', 'iarf-network' ), (string) ( $stored['name'] ?? '' ), get_bloginfo( 'name' ), __( 'In the app and in e-mails. Without one, the site’s title is used.', 'iarf-network' ) );
		self::render_field( 'short_name', __( 'Short name', 'iarf-network' ), (string) ( $stored['short_name'] ?? '' ), $names['name'], __( 'Under the icon on a phone, where there is room for about 12 letters.', 'iarf-network' ) );
		echo '<tr><th scope="row"><label for="iarf-setup-theme_color">' . esc_html__( 'Colour', 'iarf-network' ) . '</label></th><td><input type="color" id="iarf-setup-theme_color" name="theme_color" value="' . esc_attr( strtolower( iarf_network_theme_colour() ) ) . '" /><p>' . esc_html__( 'For the window of the installed app, and for the links and buttons in e-mails.', 'iarf-network' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Icon', 'iarf-network' ) . '</th><td>' . wp_kses_post( sprintf(
			/* translators: %s: link to the general settings, labelled "site icon". */
			__( 'The app uses the %s of WordPress.', 'iarf-network' ),
			self::link( admin_url( 'options-general.php' ), __( 'site icon', 'iarf-network' ) )
		) ) . '</td></tr></table>';
		submit_button( __( 'Save the name and colour', 'iarf-network' ) );
		echo '</form>';
	}

	private static function render_field( string $key, string $label, string $value, string $placeholder, string $help ): void {
		printf(
			'<tr><th scope="row"><label for="iarf-setup-%1$s">%2$s</label></th><td><input type="text" class="regular-text" id="iarf-setup-%1$s" name="%1$s" maxlength="80" value="%3$s" placeholder="%4$s" aria-describedby="iarf-setup-%1$s-help" /><p id="iarf-setup-%1$s-help">%5$s</p></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( $value ),
			esc_attr( $placeholder ),
			esc_html( $help )
		);
	}

	/** @return array<string,string> */
	public static function state_words(): array {
		return array(
			'ready'   => __( 'Ready', 'iarf-network' ),
			'missing' => __( 'Missing', 'iarf-network' ),
			'on'      => __( 'On', 'iarf-network' ),
			'off'     => __( 'Off', 'iarf-network' ),
		);
	}

	/** @param list<array{state:string,title:string,text:string,action:string,fix:bool}> $parts */
	private static function render_parts( string $heading, array $parts ): void {
		$words = self::state_words();
		echo '<h2>' . esc_html( $heading ) . '</h2><table class="widefat striped"><tbody>';
		foreach ( $parts as $part ) {
			echo '<tr><td class="state state-' . esc_attr( $part['state'] ) . '">' . esc_html( $words[ $part['state'] ] ) . '</td><td><strong>' . esc_html( $part['title'] ) . '</strong><p>' . esc_html( $part['text'] ) . '</p></td><td class="action">';
			echo $part['action']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built in this class from escaped parts: a link or the BuddyPress button.
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** @return array{state:string,title:string,text:string,action:string,fix:bool} */
	private static function part( string $state, string $title, string $text, string $action = '', bool $fix = false ): array {
		return array( 'state' => $state, 'title' => $title, 'text' => trim( $text ), 'action' => $action, 'fix' => $fix );
	}

	private static function link( string $address, string $label ): string {
		return '' === $address ? '' : '<a href="' . esc_url( $address ) . '">' . esc_html( $label ) . '</a>';
	}

	private static function title(): string {
		/* translators: %s: name of the Network. */
		return sprintf( __( 'Set up %s', 'iarf-network' ), iarf_network_name() );
	}

	private static function address(): string {
		return admin_url( 'options-general.php?page=' . self::SLUG );
	}

	private static function admit( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'iarf-network' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	private static function leave( string $address ): never {
		wp_safe_redirect( $address );
		exit;
	}
}
