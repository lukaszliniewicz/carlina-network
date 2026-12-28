<?php
/**
 * The values that belong to the site running the Network, and not to the Network itself.
 *
 * Each value is one filter with a neutral default, so a new site works without any of them.
 * The site's own plugin or must-use file sets a value by adding to its filter. This file is the
 * list to read: one function per value, the filter it reads, its default, and who needs it.
 *
 * The names (`iarf_network_identity`) and the function names keep their `iarf_` prefix.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The organisation's full name, as a sentence reads it ("a learning opportunity from the …").
 *
 * Needed by: course and event descriptions for search engines and link previews, and the issuer of certificates.
 * Filter: `iarf_network_organisation_name` (string). Default: the network's name.
 *
 * @return string
 */
function iarf_network_organisation_name(): string {
	// Sets the organisation's full name, as a sentence reads it. The network's name is the default.
	$name = apply_filters( 'iarf_network_organisation_name', iarf_network_name() );
	return is_string( $name ) ? $name : iarf_network_name();
}

/**
 * Addresses that have moved: a request for one gets a permanent redirect to its new path.
 *
 * Needed by: the template redirect for legacy public pages.
 * Filter: `iarf_network_legacy_redirects`. Its value is an array with `reason` (the text sent in the
 * X-Redirect-By header) and `paths` (address without slashes => path on this site). Default: no redirects.
 *
 * @return array{reason: string, paths: array<string, string>}
 */
function iarf_network_legacy_redirects(): array {
	// Lists the addresses that have moved, with the path each one now has.
	$value = apply_filters( 'iarf_network_legacy_redirects', array() );
	$value = is_array( $value ) ? $value : array();
	return array(
		'reason' => is_string( $value['reason'] ?? null ) ? $value['reason'] : '',
		'paths'  => is_array( $value['paths'] ?? null ) ? $value['paths'] : array(),
	);
}

/**
 * Pages that stay out of the search index and out of the page sitemap.
 *
 * Needed by: the sitemap query and the robots meta flags of the theme's document.
 * Filter: `iarf_network_nonindexable_paths` (array of addresses without slashes). Default: none.
 *
 * @return array<int, string>
 */
function iarf_network_nonindexable_paths(): array {
	// Lists the pages that stay out of the search index and out of the page sitemap.
	$paths = apply_filters( 'iarf_network_nonindexable_paths', array() );
	return is_array( $paths ) ? array_values( array_filter( $paths, 'is_string' ) ) : array();
}

/**
 * Titles and descriptions the site gives its own pages in the theme's search document.
 *
 * Needed by: the theme's SEO document for pages the site names itself.
 * Filter: `iarf_network_seo_title_overrides` (address => array with `title` and `description`). Default: none.
 *
 * @return array<string, array{title: string, description: string}>
 */
function iarf_network_seo_title_overrides(): array {
	// Sets the search titles and descriptions that the site gives its own pages, by address.
	$overrides = apply_filters( 'iarf_network_seo_title_overrides', array() );
	return is_array( $overrides ) ? $overrides : array();
}

/**
 * The robots.txt text the site wants in place of WordPress's own.
 *
 * Needed by: the robots.txt response. Filter: `iarf_network_robots_text` (string, the whole file),
 * which receives `''` and whether the site is public. Default: an empty string, which keeps WordPress's text,
 * including the sitemap line that the core sitemaps add.
 *
 * @param bool $public Whether search engines may index the site.
 * @return string
 */
function iarf_network_robots_text( bool $public ): string {
	// Replaces the whole robots.txt file. The default is empty, which keeps WordPress's text.
	$text = apply_filters( 'iarf_network_robots_text', '', $public );
	return is_string( $text ) ? $text : '';
}

/**
 * Whether the admin bar is hidden on every page of the site, and not only on the Network's own pages.
 *
 * Needed by: the admin bar rule in app-chrome.php. Filter: `iarf_network_admin_bar_hidden_everywhere` (bool).
 * Default: false, so WordPress decides on the site's ordinary pages.
 *
 * @return bool
 */
function iarf_network_admin_bar_hidden_everywhere(): bool {
	// Hides the admin bar on every page of the site, not only on the network's own pages.
	return (bool) apply_filters( 'iarf_network_admin_bar_hidden_everywhere', false );
}

/**
 * The address the sign-in dialog's "Log In" button opens.
 *
 * Needed by: the sign-in dialog of the calendar, which opens it in a new tab and returns to the page it came from.
 * Filter: `iarf_network_signin_login_url` (string; receives the default and the return address). Default: WordPress's
 * login address, with the return address.
 *
 * @param string $return_url The page to return to after signing in.
 * @return string
 */
function iarf_network_signin_login_url( string $return_url ): string {
	$default = wp_login_url( $return_url );
	// Sets the address that the sign-in dialog's Log In button opens.
	$url     = apply_filters( 'iarf_network_signin_login_url', $default, $return_url );
	return is_string( $url ) ? $url : $default;
}

/**
 * The address the sign-in dialog's "Sign Up" button opens.
 *
 * Needed by: the sign-in dialog of the calendar. Filter: `iarf_network_signin_register_url` (string).
 * Default: the Network's registration address.
 *
 * @return string
 */
function iarf_network_signin_register_url(): string {
	$default = iarf_network_register_url();
	// Sets the address that the sign-in dialog's Sign Up button opens.
	$url     = apply_filters( 'iarf_network_signin_register_url', $default );
	return is_string( $url ) ? $url : $default;
}

/**
 * The paragraphs that tell a visitor how to join the organisation, shown under "Membership Information"
 * in the sign-in dialog.
 *
 * Needed by: the sign-in dialog of the calendar. Filter: `iarf_network_membership_paragraphs` (array of HTML strings;
 * the site writes them, so they are printed as they are). Default: none, which leaves the block out.
 *
 * @return array<int, string>
 */
function iarf_network_membership_paragraphs(): array {
	// Sets the paragraphs that tell a visitor how to join, shown in the sign-in dialog.
	$paragraphs = apply_filters( 'iarf_network_membership_paragraphs', array() );
	return is_array( $paragraphs ) ? array_values( array_filter( $paragraphs, 'is_string' ) ) : array();
}

/**
 * The names that mark an event organiser as the network's own organisation. An organiser whose name contains one of
 * them links to the site's home page in the event's structured data.
 *
 * Needed by: the structured data of public calendar events. Filter: `iarf_network_own_organiser_names` (array of strings).
 * Default: the organisation's name and the network's short name.
 *
 * @return array<int, string>
 */
function iarf_network_own_organiser_names(): array {
	$default = array_values( array_unique( array( iarf_network_organisation_name(), iarf_network_short_name() ) ) );
	// Sets the names that mark an event organiser as the site's own organisation.
	$names   = apply_filters( 'iarf_network_own_organiser_names', $default );
	return is_array( $names ) ? array_values( array_filter( $names, static fn( $name ) => is_string( $name ) && '' !== $name ) ) : $default;
}

/**
 * The address that is told when a member sends in an article for the news.
 *
 * Needed by: the notice of a submitted article. Filter: `iarf_network_article_review_address` (string). Default: the
 * site's administration address (Settings, General).
 *
 * @return string
 */
function iarf_network_article_review_address(): string {
	// Sets the address that is told when a member sends in an article for the news.
	return (string) apply_filters( 'iarf_network_article_review_address', (string) get_option( 'admin_email' ) );
}

/**
 * The media item shown for a calendar event that has no picture of its own.
 *
 * Needed by: the calendar's event display and its settings screen. Filter: `iarf_network_default_event_image_id` (int, an
 * attachment ID). Default: 0, which shows no picture.
 *
 * @return int
 */
function iarf_network_default_event_image_id(): int {
	// Sets the media item shown for a calendar event that has no picture of its own.
	return (int) apply_filters( 'iarf_network_default_event_image_id', 0 );
}

/**
 * The paragraph under the greeting in the e-mail that welcomes an approved member, which says what the network is.
 *
 * Needed by: the approval e-mail. Filter: `iarf_network_approval_intro` (a sentence; empty leaves the paragraph out).
 * Default: none.
 *
 * @return string
 */
function iarf_network_approval_intro(): string {
	// Sets the paragraph under the greeting in the e-mail that welcomes an approved member.
	$text = apply_filters( 'iarf_network_approval_intro', '' );
	return is_string( $text ) ? $text : '';
}

/**
 * The sentence that points an approved member to the guide. The %s is the guide's name, as a link.
 *
 * Needed by: the approval e-mail. Filter: `iarf_network_approval_guide_sentence`. Default: a neutral sentence about the
 * Network.
 *
 * @return string
 */
function iarf_network_approval_guide_sentence(): string {
	/* translators: %s: a link to the guide to the Network, labelled with the organisation's name and "Network guide". */
	$default = __( 'The %s shows how the Network works, one short video at a time.', 'iarf-network' );
	// Sets the sentence that points an approved member to the guide, with the guide's name as a link.
	$text    = apply_filters( 'iarf_network_approval_guide_sentence', $default );
	return is_string( $text ) && '' !== $text ? $text : $default;
}

/**
 * The title of the certificate a course issues when its template sets none.
 *
 * Needed by: the certificate renderer. Filter: `iarf_network_certificate_title` (string). Default: the network's short
 * name followed by "Learning Certificate".
 *
 * @return string
 */
function iarf_network_certificate_title(): string {
	/* translators: %s: short name of the network, for example its initials. */
	$default = sprintf( __( '%s Learning Certificate', 'iarf-network' ), iarf_network_short_name() );
	// Sets the title of the certificate that a course issues when its template sets none.
	$title   = apply_filters( 'iarf_network_certificate_title', $default );
	return is_string( $title ) && '' !== $title ? $title : $default;
}

/**
 * The user agent that identifies the network's outbound web requests to the sites it reads from.
 *
 * Needed by: the safe HTTP client. Filter: `iarf_network_http_user_agent` (string). Default: the product name and the
 * site's address.
 *
 * @return string
 */
function iarf_network_http_user_agent(): string {
	$default = 'SafeHTTP/3.0 (+' . untrailingslashit( home_url() ) . ')';
	// Sets the user agent that identifies the network's outbound web requests.
	$agent   = apply_filters( 'iarf_network_http_user_agent', $default );
	return is_string( $agent ) && '' !== $agent ? $agent : $default;
}
