<?php
/**
 * Language-prefixed public event pages.
 *
 * Only the public event page has an equivalent. A language-prefixed calendar
 * listing redirects to the English calendar page, and the group events, sessions
 * and the bare `<base>/<slug>/` route keep the source language.
 * `iarf_cal_event_equivalents()` is the single place that decides whether an
 * event has an equivalent in a language: the calendar page must be published,
 * the shared protocol must be present and the language must be in the site's
 * launch set. A manual public event then needs a published translation of its
 * own current text in the store; a public event the LMS publishes needs the
 * LMS switch on and its course's published translation, which Network reads
 * (`iarf_network_lms_event_equivalent_texts()`).
 *
 * Every feature here is off until the Network equivalents helper reports ready;
 * the whole calendar also stays usable as a standalone plugin, where none of
 * the Network helpers exist.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$iarf_cal_network_inc = dirname( __DIR__, 4 );
if ( ! class_exists( 'IARF_Public_Equivalents_V1', false ) && file_exists( $iarf_cal_network_inc . '/equivalents-v1/class-public-equivalents-v1.php' ) ) {
	require_once $iarf_cal_network_inc . '/equivalents-v1/class-public-equivalents-v1.php';
}
// The translation service is left to the plugin autoloader, so requests that
// never resolve an equivalent do not load it and its dependencies. The stored
// row reader is Calendar's own and has no autoloader entry.
unset( $iarf_cal_network_inc );
if ( ! class_exists( 'IARF_Cal_Event_Translation_Source', false ) ) {
	require_once __DIR__ . '/class-iarf-cal-translation-source.php';
}

require_once dirname( __DIR__, 4 ) . '/site-languages.php';

/**
 * The site's address prefix languages as a regex alternation, for the calendar's prefixed routes.
 *
 * It comes from the Network's language module, so the calendar serves the same prefixes as the rest of the
 * Network.
 *
 * @return string
 */
function iarf_cal_prefix_language_pattern(): string {
	return iarf_network_prefix_language_pattern();
}

/**
 * The rewrite rule for prefixed event pages under one calendar page.
 *
 * The rewrite registration and the encoded-path 404 check share this string,
 * because WordPress reports the matched rule verbatim.
 *
 * @param string $uri  Calendar page URI.
 * @param string $base Event URL base.
 * @return string
 */
function iarf_cal_prefixed_event_rule( string $uri, string $base ): string {
	return '^(' . iarf_cal_prefix_language_pattern() . ')/' . preg_quote( $uri, '#' ) . '/' . preg_quote( $base, '#' ) . '/([^/]+)/?$';
}

/**
 * Whether the translation store is installed and switched on.
 *
 * @return bool
 */
function iarf_cal_event_translation_store_ready(): bool {
	if ( ! class_exists( 'IARF_Content_Translation_Schema' ) ) {
		return false;
	}
	$status = IARF_Content_Translation_Schema::status();
	return ! empty( $status['ready'] ) && ! empty( $status['enabled'] );
}

/**
 * Whether events the LMS publishes may have equivalents.
 *
 * Independent of the translation store: these equivalents come from the
 * course's published translations, which Network resolves. Off by default so
 * they can be switched on after a release is checked.
 *
 * @return bool
 */
function iarf_cal_lms_event_equivalents_enabled(): bool {
	return (bool) get_option( 'iarf_cal_lms_event_equivalents_enabled', false )
		&& function_exists( 'iarf_network_lms_event_equivalent_texts' );
}

/**
 * The translation service, or null while it cannot be built.
 *
 * @return object|null
 */
function iarf_cal_event_translation_service(): ?object {
	if ( ! class_exists( 'IARF_Event_Translation_Service' ) ) {
		return null;
	}
	try {
		return new IARF_Event_Translation_Service();
	} catch ( Throwable $error ) {
		return null;
	}
}

/**
 * The published calendar page the prefixed route hangs from, or null.
 *
 * Memoised for the request. A missing, unpublished or pathless page means the
 * prefixed route does not exist at all, exactly as for the rewrite rule.
 *
 * @return array{page_id:int,uri:string,base:string}|null
 */
function iarf_cal_prefixed_event_route(): ?array {
	if ( array_key_exists( 'iarf_cal_prefixed_event_route', $GLOBALS ) ) {
		$cached = $GLOBALS['iarf_cal_prefixed_event_route'];
		return is_array( $cached ) ? $cached : null;
	}
	$GLOBALS['iarf_cal_prefixed_event_route'] = null;

	$page_id = absint( get_option( 'iarf_cal_default_page', 0 ) );
	if ( $page_id < 1 || ! function_exists( 'get_post' ) || ! function_exists( 'get_page_uri' ) ) {
		return null;
	}
	$page = get_post( $page_id );
	if ( ! $page || 'page' !== (string) $page->post_type || 'publish' !== (string) $page->post_status ) {
		return null;
	}
	$uri = trim( (string) get_page_uri( $page_id ), '/' );
	if ( '' === $uri ) {
		return null;
	}
	$base = trim( (string) get_option( 'iarf_cal_event_url_base', 'event' ), '/' );
	if ( '' === $base ) {
		$base = 'event';
	}

	$GLOBALS['iarf_cal_prefixed_event_route'] = array(
		'page_id' => $page_id,
		'uri'     => $uri,
		'base'    => $base,
	);
	return $GLOBALS['iarf_cal_prefixed_event_route'];
}

/**
 * Everything one request needs to offer an event equivalent, or null.
 *
 * The cheap gates run in the order that avoids work: the route, the protocol,
 * the store and LMS options (at least one source of equivalents must be on)
 * and then the launch set, which may query the language registry. Memoised for
 * the request.
 *
 * @return array{page_id:int,uri:string,base:string,languages:list<string>,store:bool,lms:bool}|null
 */
function iarf_cal_event_equivalence_context(): ?array {
	if ( array_key_exists( 'iarf_cal_event_equivalence_context', $GLOBALS ) ) {
		$cached = $GLOBALS['iarf_cal_event_equivalence_context'];
		return is_array( $cached ) ? $cached : null;
	}
	$GLOBALS['iarf_cal_event_equivalence_context'] = null;

	$route = iarf_cal_prefixed_event_route();
	if ( null === $route ) {
		return null;
	}
	if ( ! function_exists( 'iarf_network_equivalents_helper_ready' ) || ! iarf_network_equivalents_helper_ready() ) {
		return null;
	}
	if ( ! class_exists( 'IARF_Public_Equivalents_V1' ) ) {
		return null;
	}
	$store = iarf_cal_event_translation_store_ready();
	$lms   = iarf_cal_lms_event_equivalents_enabled();
	if ( ! $store && ! $lms ) {
		return null;
	}
	$languages = function_exists( 'iarf_network_public_content_languages' ) ? iarf_network_public_content_languages() : array();
	if ( array() === $languages ) {
		return null;
	}

	$GLOBALS['iarf_cal_event_equivalence_context'] = array(
		'page_id'   => (int) $route['page_id'],
		'uri'       => (string) $route['uri'],
		'base'      => (string) $route['base'],
		'languages' => $languages,
		'store'     => $store,
		'lms'       => $lms,
	);
	return $GLOBALS['iarf_cal_event_equivalence_context'];
}

/**
 * Clear the request memo, for tests.
 *
 * @return void
 */
function iarf_cal_reset_event_equivalents(): void {
	unset(
		$GLOBALS['iarf_cal_prefixed_event_route'],
		$GLOBALS['iarf_cal_event_equivalence_context'],
		$GLOBALS['iarf_cal_event_resolution_cache'],
		$GLOBALS['iarf_cal_raw_event_row_cache'],
		$GLOBALS['iarf_cal_prefixed_event_decision'],
		$GLOBALS['iarf_cal_event_translation_entries']
	);
}

/**
 * One field of an event object or row.
 *
 * @param mixed  $event Event object or array.
 * @param string $field Field name.
 * @return mixed
 */
function iarf_cal_equivalents_field( $event, string $field ) {
	if ( is_object( $event ) ) {
		return $event->{$field} ?? null;
	}
	if ( is_array( $event ) ) {
		return $event[$field] ?? null;
	}
	return null;
}

/**
 * Normalise an event object or row into the array shape the store reads.
 *
 * @param mixed $event Event object or array.
 * @return array<string,mixed>|null
 */
function iarf_cal_equivalents_row( $event ): ?array {
	if ( ! is_object( $event ) && ! is_array( $event ) ) {
		return null;
	}
	$id = (int) iarf_cal_equivalents_field( $event, 'id' );
	if ( $id < 1 ) {
		return null;
	}
	$row = array();
	foreach ( array( 'title', 'description', 'status', 'event_type', 'recurrence_id', 'parent_id', 'source_type', 'source_id', 'source_sub_id', 'content_language', 'slug', 'allowed_users', 'working_group_id', 'updated_at' ) as $field ) {
		$row[ $field ] = iarf_cal_equivalents_field( $event, $field );
	}
	$row['id']   = $id;
	$row['slug'] = is_string( $row['slug'] ) ? trim( $row['slug'] ) : '';
	$row['title'] = is_string( $row['title'] ) ? $row['title'] : (string) ( $row['title'] ?? '' );
	$row['description'] = is_string( $row['description'] ) ? $row['description'] : (string) ( $row['description'] ?? '' );
	return $row;
}

/**
 * The stored row for an event, so the text matches the store's source hash.
 *
 * A display projection rewrites the description (autop, escaping), and a
 * translation is only an equivalent of the text it was made from. The read is
 * memoised per request; the supplied row still provides columns the
 * translation reader does not select. A failed read is null, never the
 * supplied row, so a display object cannot be hashed by mistake.
 *
 * @param mixed $event Event object or row.
 * @return array<string,mixed>|null
 */
function iarf_cal_raw_event_row( $event ): ?array {
	$given = iarf_cal_equivalents_row( $event );
	if ( null === $given ) {
		return null;
	}
	$id = (int) $given['id'];
	if ( ! isset( $GLOBALS['iarf_cal_raw_event_row_cache'] ) || ! is_array( $GLOBALS['iarf_cal_raw_event_row_cache'] ) ) {
		$GLOBALS['iarf_cal_raw_event_row_cache'] = array();
	}
	if ( array_key_exists( $id, $GLOBALS['iarf_cal_raw_event_row_cache'] ) ) {
		$cached = $GLOBALS['iarf_cal_raw_event_row_cache'][ $id ];
		return is_array( $cached ) ? $cached : null;
	}
	$GLOBALS['iarf_cal_raw_event_row_cache'][ $id ] = null;

	try {
		$stored = ( new IARF_Cal_Event_Translation_Source() )->row( $id, false );
	} catch ( Throwable $error ) {
		$stored = null;
	}
	if ( ! is_array( $stored ) ) {
		return null;
	}
	$row = array_merge( $given, array_intersect_key( $stored, $given ) );
	$GLOBALS['iarf_cal_raw_event_row_cache'][ $id ] = $row;
	return $row;
}

/**
 * Whether an event row is public, top-level and addressable.
 *
 * Sessions, group events, restricted events and rows without a slug are out.
 *
 * @param array<string,mixed> $row Event row.
 * @return bool
 */
function iarf_cal_event_is_public_page( array $row ): bool {
	if ( 'approved' !== (string) ( $row['status'] ?? '' ) ) {
		return false;
	}
	if ( ! empty( $row['allowed_users'] ) ) {
		return false;
	}
	if ( ! empty( $row['working_group_id'] ) ) {
		return false;
	}
	if ( ! in_array( (string) ( $row['event_type'] ?? '' ), array( 'single', 'parent' ), true ) ) {
		return false;
	}
	return '' !== (string) ( $row['slug'] ?? '' );
}

/**
 * Whether an event row is a manual public event that may have an equivalent
 * through the translation store. Rows another product owns are out.
 *
 * @param array<string,mixed> $row Event row.
 * @return bool
 */
function iarf_cal_event_is_equivalence_source( array $row ): bool {
	return iarf_cal_event_is_public_page( $row ) && empty( $row['source_type'] );
}

/**
 * Whether an event row is a public event the LMS publishes for one course
 * session, which may have an equivalent through its course's translations.
 * Meeting-sourced rows stay out.
 *
 * @param array<string,mixed> $row Event row.
 * @return bool
 */
function iarf_cal_event_is_lms_equivalence_source( array $row ): bool {
	return iarf_cal_event_is_public_page( $row )
		&& 'iarf_lms' === (string) ( $row['source_type'] ?? '' )
		&& (int) ( $row['source_id'] ?? 0 ) > 0
		&& (int) ( $row['source_sub_id'] ?? 0 ) > 0;
}

/**
 * Whether a row may have an equivalent under this request's context.
 *
 * @param array<string,mixed> $row     Event row.
 * @param array<string,mixed> $context Equivalence context.
 * @return bool
 */
function iarf_cal_event_is_candidate( array $row, array $context ): bool {
	return ( ! empty( $context['store'] ) && iarf_cal_event_is_equivalence_source( $row ) )
		|| ( ! empty( $context['lms'] ) && iarf_cal_event_is_lms_equivalence_source( $row ) );
}

/**
 * The published translations of already-read rows: id => language => text.
 *
 * @param array<int,array<string,mixed>> $rows      Event rows.
 * @param list<string>                   $languages Launch languages.
 * @return array<int,array<string,array{title:string,html:string,published_revision:int,published_at:string}>>
 */
function iarf_cal_published_event_translations( array $rows, array $languages ): array {
	$service = iarf_cal_event_translation_service();
	if ( null === $service ) {
		return array();
	}
	try {
		$translations = $service->published_for_rows( $rows, $languages );
	} catch ( Throwable $error ) {
		return array();
	}
	return is_array( $translations ) ? $translations : array();
}

/**
 * Equivalents for already-read rows: event id => language => URL.
 *
 * Resolves every row in one service call and fills the same request memo the
 * single-event resolver uses, so the page, the head and the sitemap agree.
 * Every supplied event identifier appears in the result, with an empty map when
 * it has no equivalent.
 *
 * @param array<int,mixed> $rows Event objects or rows.
 * @return array<int,array<string,string>>
 */
function iarf_cal_event_equivalents_for_rows( array $rows ): array {
	$resolved = array();
	if ( ! isset( $GLOBALS['iarf_cal_event_resolution_cache'] ) || ! is_array( $GLOBALS['iarf_cal_event_resolution_cache'] ) ) {
		$GLOBALS['iarf_cal_event_resolution_cache'] = array();
	}
	$pending = array();
	foreach ( $rows as $candidate ) {
		$row = iarf_cal_equivalents_row( $candidate );
		if ( null === $row ) {
			continue;
		}
		$id = (int) $row['id'];
		if ( array_key_exists( $id, $GLOBALS['iarf_cal_event_resolution_cache'] ) ) {
			$cached = $GLOBALS['iarf_cal_event_resolution_cache'][ $id ];
			$resolved[ $id ] = is_array( $cached ) && is_array( $cached['equivalents'] ?? null ) ? $cached['equivalents'] : array();
			continue;
		}
		$pending[ $id ] = $row;
	}
	if ( array() === $pending ) {
		return $resolved;
	}

	$context = iarf_cal_event_equivalence_context();
	$translations = array();
	if ( null !== $context ) {
		$candidates     = array();
		$lms_candidates = array();
		foreach ( $pending as $row ) {
			// Rule 3 is the resolver's job; the store only answers 5 and 6,
			// and Network answers for the LMS rows.
			if ( ! empty( $context['store'] ) && iarf_cal_event_is_equivalence_source( $row ) ) {
				$candidates[] = $row;
			} elseif ( ! empty( $context['lms'] ) && iarf_cal_event_is_lms_equivalence_source( $row ) ) {
				$lms_candidates[] = $row;
			}
		}
		if ( array() !== $candidates ) {
			$translations = iarf_cal_published_event_translations( $candidates, $context['languages'] );
		}
		if ( array() !== $lms_candidates ) {
			try {
				$lms_texts = iarf_network_lms_event_equivalent_texts( $lms_candidates, $context['languages'] );
			} catch ( Throwable $error ) {
				$lms_texts = array();
			}
			// The two candidate sets never share an event, so `+` loses nothing.
			$translations = $translations + $lms_texts;
		}
	}

	foreach ( $pending as $id => $row ) {
		$equivalents  = array();
		$texts        = array();
		if ( null !== $context && iarf_cal_event_is_candidate( $row, $context ) ) {
			foreach ( $context['languages'] as $language ) {
				$translation = $translations[ $id ][ $language ] ?? null;
				if ( ! is_array( $translation ) ) {
					continue;
				}
				try {
					$url = IARF_Public_Equivalents_V1::prefixed_url(
						home_url( '/' ),
						(string) $language,
						$context['uri'] . '/' . $context['base'] . '/' . (string) $row['slug'] . '/'
					);
				} catch ( InvalidArgumentException $exception ) {
					continue;
				}
				$equivalents[ (string) $language ] = $url;
				$texts[ (string) $language ] = array(
					'title'        => (string) $translation['title'],
					'html'         => (string) $translation['html'],
					'published_at' => (string) $translation['published_at'],
				);
			}
		}
		$GLOBALS['iarf_cal_event_resolution_cache'][ $id ] = array(
			'equivalents'  => $equivalents,
			'translations' => $texts,
		);
		$resolved[ $id ] = $equivalents;
	}

	return $resolved;
}

/**
 * The memoised resolution for one event.
 *
 * @param mixed $event Event object or row.
 * @return array{equivalents:array<string,string>,translations:array<string,array{title:string,html:string,published_at:string}>}
 */
function iarf_cal_event_resolution( $event ): array {
	$empty = array( 'equivalents' => array(), 'translations' => array() );
	$row   = iarf_cal_equivalents_row( $event );
	if ( null === $row ) {
		return $empty;
	}
	$id = (int) $row['id'];
	if ( ! isset( $GLOBALS['iarf_cal_event_resolution_cache'] ) || ! is_array( $GLOBALS['iarf_cal_event_resolution_cache'] ) ) {
		$GLOBALS['iarf_cal_event_resolution_cache'] = array();
	}
	if ( ! array_key_exists( $id, $GLOBALS['iarf_cal_event_resolution_cache'] ) ) {
		// The cheap gates run before the event row is read: a switched-off
		// feature must not cost a query. An unreadable row has no equivalent.
		$raw = null === iarf_cal_event_equivalence_context() ? null : iarf_cal_raw_event_row( $event );
		if ( null === $raw ) {
			$GLOBALS['iarf_cal_event_resolution_cache'][ $id ] = $empty;
		} else {
			iarf_cal_event_equivalents_for_rows( array( $raw ) );
		}
		unset( $raw );
	}
	$cached = $GLOBALS['iarf_cal_event_resolution_cache'][ $id ] ?? null;
	if ( ! is_array( $cached ) ) {
		return $empty;
	}
	return array(
		'equivalents'  => is_array( $cached['equivalents'] ?? null ) ? $cached['equivalents'] : array(),
		'translations' => is_array( $cached['translations'] ?? null ) ? $cached['translations'] : array(),
	);
}

/**
 * The bare event URL, in the source language.
 *
 * @param mixed $event Event object or row.
 * @return string
 */
function iarf_cal_event_bare_url( $event ): string {
	$row = iarf_cal_equivalents_row( $event );
	if ( null === $row || '' === $row['slug'] || ! class_exists( 'IARF_Cal_Helpers' ) ) {
		return '';
	}
	$url = IARF_Cal_Helpers::get_event_url( (object) array( 'slug' => $row['slug'] ) );
	return is_string( $url ) ? $url : '';
}

/**
 * The canonical URL of the event page being served, prefixed or bare.
 *
 * @param mixed $event Event object or row.
 * @return string
 */
function iarf_cal_event_canonical_url( $event ): string {
	$row      = iarf_cal_equivalents_row( $event );
	$decision = iarf_cal_prefixed_event_decision();
	if ( null !== $row && is_array( $decision ) && is_object( $decision['event'] ?? null ) && null !== ( $decision['equivalent'] ?? null ) && (int) $decision['event']->id === (int) $row['id'] ) {
		return (string) $decision['equivalent'];
	}
	return iarf_cal_event_bare_url( $event );
}

/**
 * The published text of one event in one language, or null.
 *
 * @param mixed  $event    Event object or row.
 * @param string $language Language tag.
 * @return array{title:string,html:string}|null
 */
function iarf_cal_event_translation( $event, string $language ): ?array {
	$language   = function_exists( 'iarf_network_primary_language' ) ? iarf_network_primary_language( $language ) : strtolower( (string) strtok( $language, '-' ) );
	$resolution = iarf_cal_event_resolution( $event );
	$text       = $resolution['translations'][ $language ] ?? null;
	if ( ! is_array( $text ) ) {
		return null;
	}
	return array(
		'title' => (string) $text['title'],
		'html'  => (string) $text['html'],
	);
}

/**
 * When the translation behind one equivalent was published.
 *
 * @param mixed  $event    Event object, row or identifier.
 * @param string $language Language tag.
 * @return string MySQL datetime, or ''.
 */
function iarf_cal_event_translation_published_at( $event, string $language ): string {
	$language   = function_exists( 'iarf_network_primary_language' ) ? iarf_network_primary_language( $language ) : strtolower( (string) strtok( $language, '-' ) );
	$resolution = iarf_cal_event_resolution( $event );
	$text       = $resolution['translations'][ $language ] ?? null;
	return is_array( $text ) ? (string) $text['published_at'] : '';
}

/**
 * Equivalents for one event: language => absolute prefixed URL.
 *
 * @param mixed $event Event object or row.
 * @return array<string,string>
 */
function iarf_cal_event_equivalents( $event ): array {
	$resolution = iarf_cal_event_resolution( $event );
	return $resolution['equivalents'];
}

/**
 * The prefixed event route: language and the raw slug from the request path.
 *
 * The slug is returned exactly as the browser sent it (and lowercased for
 * lookup), because Calendar stores a non-Latin slug percent-encoded. Query
 * variables are never read here.
 *
 * @return array{language:string,slug:string,raw_slug:string}|null
 */
function iarf_cal_prefixed_event_request(): ?array {
	if ( ! function_exists( 'iarf_network_raw_request_path' ) ) {
		return null;
	}
	$path = iarf_network_raw_request_path();
	if ( '' === $path ) {
		return null;
	}
	$home_path = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	if ( '' !== $home_path && 0 === strpos( $path, $home_path . '/' ) ) {
		$path = substr( $path, strlen( $home_path ) );
	}
	$path = trim( $path, '/' );
	// Every request passes here: look for a prefix before reading the route.
	if ( 1 !== preg_match( '#^(?:' . iarf_cal_prefix_language_pattern() . ')/#', $path ) ) {
		return null;
	}
	$route = iarf_cal_prefixed_event_route();
	if ( null === $route ) {
		return null;
	}
	if ( 1 !== preg_match( '#' . iarf_cal_prefixed_event_rule( $route['uri'], $route['base'] ) . '#', $path, $matches ) ) {
		return null;
	}
	return array(
		'language' => $matches[1],
		'slug'     => strtolower( $matches[2] ),
		'raw_slug' => $matches[2],
	);
}

/**
 * The single routing decision for a language-prefixed event request.
 *
 * `null` means the request path is not the prefixed route, whatever the query
 * vars say. Memoised for the request.
 *
 * @return array{language:string,slug:string,event:object|null,equivalent:string|null,redirect:bool}|null
 */
function iarf_cal_prefixed_event_decision(): ?array {
	if ( array_key_exists( 'iarf_cal_prefixed_event_decision', $GLOBALS ) ) {
		$cached = $GLOBALS['iarf_cal_prefixed_event_decision'];
		return is_array( $cached ) ? $cached : null;
	}
	$GLOBALS['iarf_cal_prefixed_event_decision'] = iarf_cal_resolve_prefixed_event_request();
	return $GLOBALS['iarf_cal_prefixed_event_decision'];
}

/**
 * Resolve one prefixed event request without reading the query vars.
 *
 * @return array{language:string,slug:string,event:object|null,equivalent:string|null,redirect:bool}|null
 */
function iarf_cal_resolve_prefixed_event_request(): ?array {
	$request = iarf_cal_prefixed_event_request();
	if ( null === $request ) {
		return null;
	}
	$decision = array(
		'language'   => $request['language'],
		'slug'       => $request['slug'],
		'event'      => null,
		'equivalent' => null,
		'redirect'   => false,
	);
	$context = iarf_cal_event_equivalence_context();
	if ( null === $context || ! in_array( $request['language'], $context['languages'], true ) ) {
		return $decision;
	}
	if ( ! class_exists( 'IARF_Cal_Database' ) ) {
		return $decision;
	}

	$event = IARF_Cal_Database::get_event_by_slug_with_category( $request['slug'] );
	if ( ! is_object( $event ) || empty( $event->slug ) ) {
		return $decision;
	}
	$equivalents = iarf_cal_event_equivalents( $event );
	$equivalent  = $equivalents[ $request['language'] ] ?? null;
	if ( null === $equivalent ) {
		return $decision;
	}

	$decision['event']      = $event;
	$decision['equivalent'] = (string) $equivalent;
	$decision['redirect']   = $request['raw_slug'] !== (string) $event->slug
		&& ! iarf_network_redirect_targets_request_path( (string) $equivalent );
	return $decision;
}

/**
 * Whether an event request is the prefixed event route with no equivalent.
 *
 * WordPress also matches rewrite rules against the decoded path, so
 * `/p%6C/events/event/x/` reaches the prefixed rule although its raw path is
 * not the prefixed route. That request has no decision and is a 404 too. The
 * check reads what WordPress matched rather than rebuilding today's rule: a
 * renamed or private calendar page leaves the stored rule behind until the
 * next flush, and that stale rule must not serve a page either.
 *
 * @return bool
 */
function iarf_cal_is_prefixed_event_not_found(): bool {
	$decision = iarf_cal_prefixed_event_decision();
	if ( null !== $decision ) {
		return ! is_object( $decision['event'] ) || null === $decision['equivalent'];
	}
	$wp      = $GLOBALS['wp'] ?? null;
	$matched = is_object( $wp ) && isset( $wp->matched_rule ) && is_string( $wp->matched_rule ) ? $wp->matched_rule : '';
	$query   = is_object( $wp ) && isset( $wp->matched_query ) && is_string( $wp->matched_query ) ? $wp->matched_query : '';
	return 0 === strpos( $matched, '^(' . iarf_cal_prefix_language_pattern() . ')/' ) && 1 === preg_match( '/(?:^|&)iarf_cal_event=/', $query );
}

/**
 * Fail a prefixed event request without an equivalent before any template runs.
 *
 * An accepted request keeps exactly two query vars, so a query string can
 * neither swap the rendered event nor smuggle in another route.
 *
 * @param mixed $query_vars Parsed query vars.
 * @return mixed
 */
function iarf_cal_filter_prefixed_event_request( $query_vars ) {
	$decision = iarf_cal_prefixed_event_decision();
	if ( iarf_cal_is_prefixed_event_not_found() ) {
		return array( 'error' => '404' );
	}
	if ( null === $decision ) {
		return $query_vars;
	}
	$route = iarf_cal_prefixed_event_route();
	return array(
		'page_id'        => null === $route ? 0 : (int) $route['page_id'],
		'iarf_cal_event' => (string) $decision['event']->slug,
	);
}

/**
 * Redirect the canonical slug, or accept the prefixed event page.
 *
 * @return void
 */
function iarf_cal_handle_prefixed_event_request(): void {
	$decision = iarf_cal_prefixed_event_decision();
	if ( null === $decision || iarf_cal_is_prefixed_event_not_found() ) {
		// The request filter already replaced the query vars with a 404.
		return;
	}

	if ( ! $decision['redirect'] ) {
		if ( function_exists( 'iarf_network_set_content_language' ) ) {
			iarf_network_set_content_language( $decision['language'] );
		}
		return;
	}

	$target = (string) $decision['equivalent'];
	$args   = function_exists( 'iarf_network_redirect_query_args' ) ? iarf_network_redirect_query_args() : array();
	if ( array() !== $args ) {
		$target = add_query_arg( $args, $target );
	}
	wp_safe_redirect( $target, 301, 'iarf-network calendar' );
	exit;
}

/**
 * Redirect a language-prefixed calendar listing to the English calendar page.
 *
 * Site Platform leaves app-owned routes to their product. The calendar page has
 * no served translations yet, so a prefixed listing goes to the English page
 * like every other unserved page (302, not cached), instead of a 404. Prefixed
 * event pages keep their own handler above.
 *
 * @return void
 */
function iarf_cal_redirect_prefixed_calendar_page(): void {
	if ( ! function_exists( 'iarf_network_raw_request_path' ) ) {
		return;
	}
	$path = iarf_network_raw_request_path();
	if ( '' === $path ) {
		return;
	}
	$home_path = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	if ( '' !== $home_path && 0 === strpos( $path, $home_path . '/' ) ) {
		$path = substr( $path, strlen( $home_path ) );
	}
	$path = trim( $path, '/' );
	if ( 1 !== preg_match( '#^(?:' . iarf_cal_prefix_language_pattern() . ')/#', $path ) ) {
		return;
	}
	$route = iarf_cal_prefixed_event_route();
	if ( null === $route ) {
		return;
	}
	if ( 1 !== preg_match( '#^(?:' . iarf_cal_prefix_language_pattern() . ')/' . preg_quote( $route['uri'], '#' ) . '$#', $path ) ) {
		return;
	}
	$target = get_permalink( $route['page_id'] );
	if ( ! is_string( $target ) || '' === $target ) {
		return;
	}
	$args = function_exists( 'iarf_network_redirect_query_args' ) ? iarf_network_redirect_query_args() : array();
	if ( array() !== $args ) {
		$target = add_query_arg( $args, $target );
	}
	nocache_headers();
	wp_safe_redirect( $target, 302, 'iarf-network calendar' );
	exit;
}

/**
 * The theme language list for an event page with equivalents.
 *
 * @param mixed $versions Incoming list.
 * @param mixed $post_id  Queried post identifier.
 * @return array<int,array<string,mixed>>|mixed
 */
function iarf_cal_filter_language_versions( $versions, $post_id = 0 ) {
	unset( $post_id );
	if ( ! function_exists( 'iarf_cal_get_current_event_for_seo' ) ) {
		return $versions;
	}
	$event = iarf_cal_get_current_event_for_seo();
	if ( ! $event ) {
		return $versions;
	}
	// An event page offers a language list only for real equivalents; a
	// restricted, session or untranslated event page offers none at all.
	if ( ! iarf_cal_event_is_publicly_indexable( $event ) ) {
		return array();
	}
	if ( ! class_exists( 'IARF_Public_Equivalents_V1' ) ) {
		return $versions;
	}
	$equivalents = iarf_cal_event_equivalents( $event );
	if ( array() === $equivalents ) {
		return array();
	}
	$bare_url = iarf_cal_event_bare_url( $event );
	if ( '' === $bare_url ) {
		return $versions;
	}
	$source = function_exists( 'iarf_cal_event_source_language' ) ? iarf_cal_event_source_language( $event ) : '';
	if ( '' === $source ) {
		return $versions;
	}
	$current = function_exists( 'iarf_network_content_language' ) ? iarf_network_content_language() : null;
	try {
		return IARF_Public_Equivalents_V1::language_versions(
			$source,
			$bare_url,
			$equivalents,
			null !== $current ? $current : $source
		);
	} catch ( InvalidArgumentException $exception ) {
		return $versions;
	}
}

/**
 * Map a local bare event URL to a product equivalent.
 *
 * @param mixed $value    Incoming value.
 * @param mixed $url      Local URL the adapter could not map.
 * @param mixed $language Requested language.
 * @return mixed
 */
function iarf_cal_filter_app_equivalent_url( $value, $url = '', $language = '' ) {
	$context = iarf_cal_event_equivalence_context();
	if ( null === $context
		|| ! class_exists( 'IARF_Cal_Database' )
		|| ! function_exists( 'iarf_network_primary_language' )
		|| ! is_string( $url )
		|| '' === $url ) {
		return $value;
	}
	$normalize = function_exists( 'iarf_network_normalize_language' ) ? 'iarf_network_normalize_language' : null;
	$language  = iarf_network_primary_language( null === $normalize ? (string) $language : $normalize( $language ) );
	if ( '' === $language || ! in_array( $language, $context['languages'], true ) ) {
		return $value;
	}

	$home_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
	$url_host  = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	if ( '' !== $url_host && '' !== $home_host && $url_host !== $home_host ) {
		return $value;
	}

	$path      = (string) wp_parse_url( $url, PHP_URL_PATH );
	$home_path = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	$path      = '/' . ltrim( $path, '/' );
	if ( '' !== $home_path && 0 === strpos( $path, $home_path . '/' ) ) {
		$path = substr( $path, strlen( $home_path ) );
	}
	$pattern = '#^/' . preg_quote( $context['uri'], '#' ) . '/' . preg_quote( $context['base'], '#' ) . '/([^/]+)/?$#';
	if ( 1 !== preg_match( $pattern, $path, $matches ) ) {
		return $value;
	}

	$event = IARF_Cal_Database::get_event_by_slug_with_category( rawurldecode( $matches[1] ) );
	if ( ! is_object( $event ) ) {
		return $value;
	}
	$equivalents = iarf_cal_event_equivalents( $event );
	$equivalent  = $equivalents[ $language ] ?? null;
	if ( null === $equivalent ) {
		return $value;
	}
	$fragment = wp_parse_url( $url, PHP_URL_FRAGMENT );
	if ( is_string( $fragment ) && '' !== $fragment ) {
		$equivalent .= '#' . $fragment;
	}
	return $equivalent;
}

add_filter( 'request', 'iarf_cal_filter_prefixed_event_request', 1 );
add_action( 'template_redirect', 'iarf_cal_handle_prefixed_event_request', -1 );
add_action( 'template_redirect', 'iarf_cal_redirect_prefixed_calendar_page', -1 );
add_filter( 'iarf_theme_language_versions', 'iarf_cal_filter_language_versions', 10, 2 );
add_filter( 'iarf_app_equivalent_url', 'iarf_cal_filter_app_equivalent_url', 10, 3 );
