<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The preset a site supplies for its registration form and member directory.
 *
 * The Network ships no preset. A site that uses one switches it on with the iarf_profile_preset_v1 option and supplies
 * it through the iarf_profile_preset filter, and its own hooks add the registration controls. Without a supplier the
 * option adds no field, new accounts keep waiting for approval, and an administrator is told.
 */
final class IARF_Profile_Presets {
	/** Stored value '1' switches on the preset the site supplies. The name is kept from the release that first stored it. */
	public const OPTION = 'iarf_profile_preset_v1';

	/**
	 * Receives null and a request array, and returns the preset's answer or null. The request's 'for' key is
	 * 'registration' (the legacy registration template for the catalogue) or 'directory' (the directory composition).
	 */
	public const FILTER = 'iarf_profile_preset';

	public static function register_hooks(): void {
		add_action( 'admin_notices', array( self::class, 'notice_unsupplied' ) );
	}

	public static function switched_on(): bool {
		return '1' === get_option( self::OPTION, '' );
	}

	/** True when the option is on and something supplies the preset. */
	public static function active(): bool {
		return self::switched_on() && false !== has_filter( self::FILTER );
	}

	/** The legacy registration template for a catalogue, an error when the catalogue cannot take it, or null. */
	public static function registration_template( array $catalogue ): array|WP_Error|null {
		if ( ! self::active() ) {
			return null;
		}
		// Supplies the profile preset that a site has switched on, for the registration form.
		$answer = apply_filters( self::FILTER, null, array( 'for' => 'registration', 'catalogue' => $catalogue ) );
		return is_array( $answer ) || is_wp_error( $answer ) ? $answer : null;
	}

	/** The directory composition the preset builds for a catalogue and its member types, or null. */
	public static function directory_composition( array $catalogue, array $member_types ): ?array {
		if ( ! self::active() ) {
			return null;
		}
		$answer = apply_filters(
			self::FILTER,
			null,
			array( 'for' => 'directory', 'catalogue' => $catalogue, 'member_types' => $member_types )
		);
		return is_array( $answer ) ? $answer : null;
	}

	/** Tells an administrator that the option names a preset that nothing supplies. Nothing else changes. */
	public static function notice_unsupplied(): void {
		if ( ! current_user_can( 'manage_options' ) || ! self::switched_on() || false !== has_filter( self::FILTER ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>'
			. esc_html__( 'The profile preset is switched on, but this installation supplies none. Nothing was changed.', 'iarf-network' )
			. '</p></div>';
	}
}
