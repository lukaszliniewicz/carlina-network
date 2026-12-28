<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Switches off BuddyPress member cover uploads, which Network does not show. Group covers have their own BuddyPress filter. */
final class IARF_Profile_Cover_Uploads {
	public static function register_hooks(): void {
		add_filter( 'bp_disable_cover_image_uploads', '__return_true' );
	}
}
