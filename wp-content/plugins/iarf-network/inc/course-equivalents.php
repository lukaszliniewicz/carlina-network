<?php
/**
 * Language-prefixed equivalents for the public LMS learner surfaces.
 *
 * A course overview has an equivalent in a launched language when it has a
 * translated session there; its learner sub-routes (tabs and sessions) follow
 * the overview, and the catalogue has one in every launched language while
 * public localized reads are on. Management and assessment paths, polls,
 * groups and the calendar keep the bare route and the `?lang` argument.
 * `iarf_network_course_equivalents()` is the single place that decides
 * whether a course has an equivalent in a language.
 *
 * The shared protocol is vendored from the Site Platform contract. Every
 * feature in this file is off until that helper reports at least REVISION 1.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( is_file( __DIR__ . '/site-languages.php' ) ) {
	require_once __DIR__ . '/site-languages.php';
}

if ( ! class_exists( 'IARF_Public_Equivalents_V1', false ) ) {
	$copy = __DIR__ . '/equivalents-v1/class-public-equivalents-v1.php';
	if ( is_file( $copy ) ) {
		require_once $copy;
	}
}

/**
 * Whether the vendored equivalents protocol is present and usable.
 *
 * @return bool
 */
function iarf_network_equivalents_helper_ready(): bool {
	if ( ! class_exists( 'IARF_Public_Equivalents_V1', false ) ) {
		return false;
	}
	if ( ! defined( 'IARF_Public_Equivalents_V1::REVISION' ) ) {
		return false;
	}
	// constant() and version_compare() keep the revision a runtime fact: a
	// newer contract copy can raise or lower it without this gate being
	// compiled away.
	// A site with no address prefix has no equivalents to serve, so no prefixed rule or head is written for it.
	return iarf_network_equivalents_revision_ready()
		&& iarf_network_declare_equivalents_profile()
		&& array() !== iarf_network_prefix_languages();
}

/**
 * Whether the vendored contract is at least REVISION 1. Read at runtime, so a newer copy can raise or lower it.
 *
 * @return bool
 */
function iarf_network_equivalents_revision_ready(): bool {
	return version_compare( (string) constant( 'IARF_Public_Equivalents_V1::REVISION' ), '1', '>=' );
}

/**
 * Declares, for this request, the language profile the vendored contract serves: the configured prefix languages, and
 * the tags of any of those or of the source language that the contract's own table does not know, such as French on a
 * site set up for it. The declaration replaces the contract's default, so the contract's own table is read first.
 *
 * Runs at init, so every use of the contract in a request sees the site's profile. A site with no prefix languages
 * declares its source language instead, since the contract refuses an empty profile; no rule serves that prefix.
 *
 * @return bool False when the contract is not loaded or refuses the profile.
 */
function iarf_network_declare_equivalents_profile(): bool {
	if ( ! class_exists( 'IARF_Public_Equivalents_V1', false ) || ! function_exists( 'iarf_network_prefix_languages' ) ) {
		return false;
	}
	$prefixes = iarf_network_prefix_languages();
	$table    = array() === $prefixes ? array( iarf_network_source_language() ) : $prefixes;
	IARF_Public_Equivalents_V1::language_profile( array() );
	$known = array_keys( IARF_Public_Equivalents_V1::language_profile()['language_meta'] );
	$meta  = array();
	foreach ( array_values( array_unique( array_merge( $table, array( iarf_network_source_language() ) ) ) ) as $code ) {
		if ( ! in_array( $code, $known, true ) ) {
			$meta[ $code ] = iarf_network_language_meta_entry( $code );
		}
	}
	try {
		IARF_Public_Equivalents_V1::language_profile(
			array(
				'prefix_languages' => $table,
				'language_meta'    => $meta,
			)
		);
	} catch ( InvalidArgumentException $exception ) {
		return false;
	}
	return true;
}

add_action( 'init', 'iarf_network_declare_equivalents_profile_at_init', 20 );

/** The init hook: declares the profile for the request. */
function iarf_network_declare_equivalents_profile_at_init(): void {
	iarf_network_declare_equivalents_profile();
}

/**
 * The tagging of a language the contract does not know: its code, its name in that language, and for the site's own
 * language its region from the site locale (`fr-FR` and `fr_FR`).
 *
 * @param string $code A language code.
 * @return array{hreflang: string, html_lang: string, og_locale: ?string, label: string}
 */
function iarf_network_language_meta_entry( string $code ): array {
	$names  = iarf_network_language_names();
	$parts  = explode( '_', iarf_network_site_locale() );
	$region = $code === iarf_network_site_language() && isset( $parts[1] ) && 2 === strlen( $parts[1] ) ? $parts[1] : '';
	return array(
		'hreflang'  => $code,
		'html_lang' => '' !== $region ? $code . '-' . $region : $code,
		'og_locale' => '' !== $region ? $code . '_' . $region : null,
		'label'     => $names[ $code ] ?? strtoupper( $code ),
	);
}

/**
 * The lowercased primary subtag of a language tag.
 *
 * @param string $language Language tag.
 * @return string
 */
function iarf_network_primary_language( string $language ): string {
	$parts = explode( '-', trim( $language ) );
	return strtolower( (string) $parts[0] );
}

/**
 * Normalise a language tag with the LMS registry when it is available.
 *
 * @param mixed $language Language tag.
 * @return string
 */
function iarf_network_normalize_language( $language ): string {
	if ( class_exists( 'IARF_LMS_Localization_Service' ) ) {
		return IARF_LMS_Localization_Service::normalize_language( $language );
	}
	return is_scalar( $language ) ? trim( (string) $language ) : '';
}

/**
 * Primary subtags of the enabled LMS content languages.
 *
 * @return list<string>
 */
function iarf_network_enabled_registry_languages(): array {
	if ( ! class_exists( 'IARF_LMS_Localization_Service' ) ) {
		return array();
	}
	$enabled = array();
	foreach ( (array) ( new IARF_LMS_Localization_Service() )->get_languages( true ) as $row ) {
		$row  = (array) $row;
		$code = iarf_network_normalize_language( $row['language'] ?? $row['language_code'] ?? '' );
		$code = iarf_network_primary_language( $code );
		if ( '' !== $code && ! in_array( $code, $enabled, true ) ) {
			$enabled[] = $code;
		}
	}
	return $enabled;
}

/**
 * The declared launch languages, deduplicated, in declaration order.
 *
 * The Site Platform filter is authoritative on the organisation's own site; standalone installs use
 * the plugin option. This keeps the order the site declared, which the
 * resolver uses to pick its single probe language. Memoised for the request.
 *
 * @return list<string>
 */
function iarf_network_declared_content_languages(): array {
	if ( isset( $GLOBALS['iarf_network_declared_content_languages_cache'] ) && is_array( $GLOBALS['iarf_network_declared_content_languages_cache'] ) ) {
		return $GLOBALS['iarf_network_declared_content_languages_cache'];
	}
	$languages = array();
	$GLOBALS['iarf_network_declared_content_languages_cache'] = $languages;
	if ( ! iarf_network_equivalents_helper_ready() ) {
		return $languages;
	}
	/**
	 * Sets the content languages the site has launched, in its own order, starting from the saved option.
	 * Return a list of language codes; codes without a URL prefix in the Network are ignored.
	 */
	$declared = apply_filters(
		'iarf_public_content_languages',
		get_option( 'iarf_network_public_content_languages', array() )
	);
	foreach ( is_array( $declared ) ? $declared : array() as $code ) {
		if ( ! is_string( $code ) ) {
			continue;
		}
		$primary = iarf_network_primary_language( $code );
		if ( in_array( $primary, iarf_network_prefix_languages(), true ) && ! in_array( $primary, $languages, true ) ) {
			$languages[] = $primary;
		}
	}
	$GLOBALS['iarf_network_declared_content_languages_cache'] = $languages;
	return $languages;
}

/**
 * The site launch set: declared languages intersected with the registry.
 *
 * Memoised for the request, and ordered by the prefix table so equivalent
 * URLs and alternates keep one stable order.
 *
 * @return list<string>
 */
function iarf_network_public_content_languages(): array {
	if ( isset( $GLOBALS['iarf_network_public_content_languages_cache'] ) && is_array( $GLOBALS['iarf_network_public_content_languages_cache'] ) ) {
		return $GLOBALS['iarf_network_public_content_languages_cache'];
	}
	$languages = array();
	$GLOBALS['iarf_network_public_content_languages_cache'] = $languages;
	if ( ! iarf_network_equivalents_helper_ready() ) {
		return $languages;
	}
	$declared = iarf_network_declared_content_languages();
	if ( array() === $declared ) {
		return $languages;
	}
	$enabled = iarf_network_enabled_registry_languages();
	foreach ( iarf_network_prefix_languages() as $language ) {
		if ( in_array( $language, $declared, true ) && in_array( $language, $enabled, true ) ) {
			$languages[] = $language;
		}
	}
	$GLOBALS['iarf_network_public_content_languages_cache'] = $languages;
	return $languages;
}

/**
 * The source language of an LMS course, or '' when it cannot be read.
 *
 * Calendar rows that the LMS owns take their content language from the
 * course. The read stays here, on the Network side of the module boundary.
 *
 * @param int $course_id Course identifier.
 * @return string
 */
function iarf_network_course_source_language( int $course_id ): string {
	if ( $course_id < 1 || ! class_exists( 'IARF_Course_Service' ) ) {
		return '';
	}
	// Memoised for the request: calendar lists ask once per LMS session row.
	if ( isset( $GLOBALS['iarf_network_course_source_language_cache'][ $course_id ] ) ) {
		return (string) $GLOBALS['iarf_network_course_source_language_cache'][ $course_id ];
	}
	try {
		$course = ( new IARF_Course_Service() )->get_course_record( $course_id );
	} catch ( Throwable $error ) {
		return '';
	}
	$language = is_object( $course ) ? iarf_network_normalize_language( $course->source_language ?? '' ) : '';
	$language = 'und' === $language ? '' : $language;
	$GLOBALS['iarf_network_course_source_language_cache'][ $course_id ] = $language;
	return $language;
}

/**
 * Whether public localized reads are enabled for one course.
 *
 * Mirrors the option and canary gate in enrich_course_response().
 *
 * @param int $course_id Course identifier.
 * @return bool
 */
function iarf_network_localized_public_reads_enabled( int $course_id ): bool {
	$canaries = get_option( 'iarf_lms_localized_public_canary_course_ids', array() );
	if ( ! is_array( $canaries ) ) {
		$canaries = explode( ',', (string) $canaries );
	}
	$canaries = array_map( 'intval', $canaries );
	return get_option( 'iarf_lms_localized_public_reads_enabled', '0' ) === '1'
		|| in_array( $course_id, $canaries, true );
}

/**
 * Whether the catalogue has a language-prefixed equivalent at all.
 *
 * The catalogue lists every course, so a per-course canary is not enough:
 * public localized reads must be on for the site.
 *
 * @return bool
 */
function iarf_network_prefixed_catalogue_enabled(): bool {
	return iarf_network_equivalents_helper_ready()
		&& get_option( 'iarf_lms_localized_public_reads_enabled', '0' ) === '1'
		&& array() !== iarf_network_public_content_languages();
}

/**
 * The prefixed catalogue URL for each launched language, in launch order.
 *
 * @return array<string,string>
 */
function iarf_network_prefixed_catalogue_urls(): array {
	if ( ! iarf_network_prefixed_catalogue_enabled() ) {
		return array();
	}
	$urls = array();
	foreach ( iarf_network_public_content_languages() as $language ) {
		try {
			$urls[ $language ] = IARF_Public_Equivalents_V1::prefixed_url( home_url( '/' ), $language, 'network/courses/' );
		} catch ( InvalidArgumentException $exception ) {
			continue;
		}
	}
	return $urls;
}

/**
 * The catalogue URL in the language this request was accepted in.
 *
 * Falls back to the bare catalogue when the request has no accepted prefix or
 * the catalogue has no equivalent in it.
 *
 * @return string
 */
function iarf_network_catalogue_url(): string {
	$language = iarf_network_content_language();
	$urls     = null === $language ? array() : iarf_network_prefixed_catalogue_urls();
	return null !== $language && isset( $urls[ $language ] ) ? $urls[ $language ] : home_url( '/network/courses/' );
}

/**
 * Whether this request's language prefix has a catalogue to link to.
 *
 * False on a bare request, and on a prefixed course page while only per-course
 * canaries have public localized reads: the catalogue is then bare only.
 *
 * @return bool
 */
function iarf_network_prefixed_catalogue_for_request(): bool {
	$language = iarf_network_content_language();
	return null !== $language && array_key_exists( $language, iarf_network_prefixed_catalogue_urls() );
}

/**
 * Whether a course list read asked for each course's equivalents.
 *
 * Only a language-prefixed catalogue does (`equivalents=1` with its prefix
 * language), to link the courses that have a page in that language. Every
 * other list read skips the annotation.
 *
 * @param mixed $requested_flag The read's `equivalents` argument.
 * @param mixed $language       The read's `lang` argument.
 * @return bool
 */
function iarf_network_list_read_wants_equivalents( $requested_flag, $language ): bool {
	if ( ! is_scalar( $requested_flag ) || ! filter_var( $requested_flag, FILTER_VALIDATE_BOOLEAN ) ) {
		return false;
	}
	if ( ! is_string( $language ) || '' === $language ) {
		return false;
	}
	$primary = iarf_network_primary_language( iarf_network_normalize_language( $language ) );
	return in_array( $primary, iarf_network_public_content_languages(), true );
}

/**
 * Whether a course-language row marks L as having a translated session.
 *
 * @param mixed  $rows     available_languages projection.
 * @param string $language Prefix language.
 * @return bool
 */
function iarf_network_language_has_translated_session( $rows, string $language ): bool {
	foreach ( (array) $rows as $row ) {
		$row  = (array) $row;
		$code = iarf_network_normalize_language( $row['language'] ?? $row['language_code'] ?? '' );
		if ( iarf_network_primary_language( $code ) !== $language ) {
			continue;
		}
		if ( ! empty( $row['has_translated_session'] ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Bare overview URL for a course.
 *
 * @param mixed $course Course.
 * @return string
 */
function iarf_network_course_bare_url( $course ): string {
	if ( ! is_object( $course ) || ! class_exists( 'IARF_LMS_Permalink_Service' ) ) {
		return '';
	}
	$url = IARF_LMS_Permalink_Service::course_url( $course );
	return is_string( $url ) ? $url : '';
}

/**
 * Object cache group for each course's published-equivalent answers.
 *
 * @return string
 */
function iarf_network_course_equivalent_cache_group(): string {
	return 'iarf_network_course_equivalents';
}

/**
 * Object cache key for one course's answer in one language.
 *
 * The published revision is part of the key: publishing moves the course's
 * revision pointer, so a new publication is a new key and nothing needs
 * invalidating.
 *
 * @param int    $course_id             Course identifier.
 * @param int    $published_revision_id Published revision identifier.
 * @param string $language              Prefix language.
 * @return string
 */
function iarf_network_course_equivalent_cache_key( int $course_id, int $published_revision_id, string $language ): string {
	return $course_id . ':' . $published_revision_id . ':' . $language;
}

/**
 * The published records an equivalence decision reads, on a course object
 * that enrich_course_response() resolves without another query.
 *
 * A catalogue list item already carries them from its batched snapshot read;
 * any other course reads its published revision payload once.
 *
 * @param object $course Course with an identifier.
 * @return object|null Null when the published records cannot be read.
 */
function iarf_network_course_published_snapshot( $course ): ?object {
	$snapshot     = new stdClass();
	$snapshot->id = (int) $course->id;
	if ( isset( $course->_iarf_published_languages ) && is_array( $course->_iarf_published_languages ) ) {
		$snapshot->title                         = (string) ( $course->title ?? '' );
		$snapshot->source_language               = $course->source_language ?? '';
		$snapshot->_iarf_published_languages     = $course->_iarf_published_languages;
		$snapshot->_iarf_published_localizations = is_array( $course->_iarf_published_localizations ?? null ) ? $course->_iarf_published_localizations : array();
		$snapshot->_iarf_published_syllabus      = is_array( $course->_iarf_published_syllabus ?? null ) ? $course->_iarf_published_syllabus : array();
		$snapshot->_iarf_published_media_tracks  = is_array( $course->_iarf_published_media_tracks ?? null ) ? $course->_iarf_published_media_tracks : array();
		return $snapshot;
	}
	if ( ! class_exists( 'IARF_LMS_Published_Snapshot_Reader' ) ) {
		return null;
	}
	// The overview access check has already run on the course record, so an
	// archived course's snapshot is read too.
	$payload = ( new IARF_LMS_Published_Snapshot_Reader() )->get( $snapshot->id, false );
	if ( ! is_array( $payload ) ) {
		return null;
	}
	$fields                                  = is_array( $payload['course'] ?? null ) ? $payload['course'] : array();
	$snapshot->title                         = (string) ( $fields['title'] ?? $course->title ?? '' );
	$snapshot->source_language               = $fields['source_language'] ?? $course->source_language ?? '';
	$snapshot->_iarf_published_languages     = (array) ( $payload['languages'] ?? array() );
	$snapshot->_iarf_published_localizations = (array) ( $payload['localizations'] ?? array() );
	$snapshot->_iarf_published_syllabus      = (array) ( $payload['syllabus'] ?? array() );
	$snapshot->_iarf_published_media_tracks  = (array) ( $payload['media_tracks'] ?? array() );
	return $snapshot;
}

/**
 * Which of the given languages the course's published records translate.
 *
 * One enrich call decides every language: its `available_languages`
 * projection lists the languages that actually carry a translated session, so
 * only the remaining qualifying languages need a confirming call of their own.
 * enrich_course_response() reads the published records on the snapshot object
 * and makes no query of its own.
 *
 * @param object       $course    Course.
 * @param list<string> $languages Prefix languages to decide.
 * @return list<string>|null The translated languages; null when the published
 *                           records cannot be read.
 */
function iarf_network_resolve_published_equivalents( $course, array $languages ): ?array {
	$snapshot = iarf_network_course_published_snapshot( $course );
	if ( null === $snapshot ) {
		return null;
	}
	if ( function_exists( 'iarf_lms_is_production_canary' ) && iarf_lms_is_production_canary( $snapshot ) ) {
		return array();
	}

	$source  = iarf_network_primary_language( iarf_network_normalize_language( $snapshot->source_language ?? '' ) );
	$service = new IARF_LMS_Localization_Service();

	// One probe in the order the site declared its languages: a course
	// translated into a single language costs one enrich call.
	$probe = '';
	foreach ( array_values( array_intersect( iarf_network_declared_content_languages(), $languages ) ) as $candidate ) {
		if ( $candidate !== $source ) {
			$probe = $candidate;
			break;
		}
	}
	if ( '' === $probe ) {
		return array();
	}

	// enrich_course_response() mutates the course it is given, so every
	// language resolves from a clean copy of the published snapshot.
	$probe_response = $service->enrich_course_response( clone $snapshot, $probe, false, false );
	$available      = is_object( $probe_response ) ? ( $probe_response->available_languages ?? array() ) : array();

	$translated = array();
	foreach ( $languages as $language ) {
		if ( $language === $source || ! iarf_network_language_has_translated_session( $available, $language ) ) {
			continue;
		}
		$localized = $language === $probe
			? $probe_response
			: $service->enrich_course_response( clone $snapshot, $language, false, false );
		if ( ! is_object( $localized ) ) {
			continue;
		}
		$resolved = iarf_network_primary_language(
			iarf_network_normalize_language( $localized->resolved_language ?? '' )
		);
		if ( $resolved !== $language || ! empty( $localized->fallback_used ) ) {
			continue;
		}
		if ( iarf_network_language_has_translated_session( $localized->available_languages ?? array(), $language ) ) {
			$translated[] = $language;
		}
	}
	return $translated;
}

/**
 * Whether a course's published revision has an equivalent in each language.
 *
 * Each answer is cached per course, published revision and language
 * (iarf_network_course_equivalent_cache_key()); only a miss reads the
 * published records. A failed read is not cached.
 *
 * @param object       $course    Course.
 * @param int          $revision  Published revision identifier.
 * @param list<string> $languages Prefix languages.
 * @return array<string,bool>
 */
function iarf_network_course_published_equivalent_languages( $course, int $revision, array $languages ): array {
	$course_id = (int) $course->id;
	$group     = iarf_network_course_equivalent_cache_group();
	$answers   = array();
	$missing   = array();
	foreach ( $languages as $language ) {
		$found  = false;
		$cached = wp_cache_get( iarf_network_course_equivalent_cache_key( $course_id, $revision, $language ), $group, false, $found );
		if ( $found ) {
			$answers[ $language ] = (bool) $cached;
		} else {
			$missing[] = $language;
		}
	}
	if ( array() === $missing ) {
		return $answers;
	}
	$translated = iarf_network_resolve_published_equivalents( $course, $missing );
	foreach ( $missing as $language ) {
		$answers[ $language ] = null !== $translated && in_array( $language, $translated, true );
		if ( null !== $translated ) {
			wp_cache_set( iarf_network_course_equivalent_cache_key( $course_id, $revision, $language ), $answers[ $language ] ? 1 : 0, $group, DAY_IN_SECONDS );
		}
	}
	return $answers;
}

/**
 * Resolver for one course: language => absolute prefixed URL in launch order.
 *
 * This is the `for_course()` decision point. Read failures return no
 * equivalents. Memoised per request and course identifier.
 *
 * The cheap gates and the overview access check run on the course record on
 * every read, because a course's lifecycle can change without a publication.
 * Whether its published revision translates a language comes from the object
 * cache (see iarf_network_course_published_equivalent_languages()).
 *
 * @param mixed $course Course.
 * @return array<string,string>
 */
function iarf_network_course_equivalents( $course ): array {
	$cache = isset( $GLOBALS['iarf_network_equivalents_cache'] ) && is_array( $GLOBALS['iarf_network_equivalents_cache'] )
		? $GLOBALS['iarf_network_equivalents_cache']
		: array();

	if ( ! is_object( $course ) || empty( $course->id ) ) {
		return array();
	}
	$course_id = (int) $course->id;
	if ( array_key_exists( $course_id, $cache ) ) {
		return $cache[ $course_id ];
	}
	$cache[ $course_id ]                       = array();
	$GLOBALS['iarf_network_equivalents_cache']  = $cache;

	if ( ! iarf_network_equivalents_helper_ready()
		|| ! class_exists( 'IARF_LMS_Access_Policy' )
		|| ! class_exists( 'IARF_LMS_Localization_Service' )
		|| ! class_exists( 'IARF_LMS_Permalink_Service' ) ) {
		return $cache[ $course_id ];
	}

	$launch = iarf_network_public_content_languages();
	if ( array() === $launch ) {
		return $cache[ $course_id ];
	}

	// The option and canary gate needs only the identifier, so it runs before
	// anything is read.
	if ( ! iarf_network_localized_public_reads_enabled( $course_id ) ) {
		return $cache[ $course_id ];
	}
	if ( ! IARF_LMS_Access_Policy::can_view_overview( $course, 0 ) ) {
		return $cache[ $course_id ];
	}
	$revision = (int) ( $course->published_revision_id ?? 0 );
	if ( $revision < 1 ) {
		return $cache[ $course_id ];
	}
	$path = IARF_LMS_Permalink_Service::course_path( $course );
	if ( ! is_string( $path ) || '' === $path ) {
		return $cache[ $course_id ];
	}

	$answers = iarf_network_course_published_equivalent_languages( $course, $revision, $launch );
	foreach ( $launch as $language ) {
		if ( empty( $answers[ $language ] ) ) {
			continue;
		}
		try {
			$url = IARF_Public_Equivalents_V1::prefixed_url( home_url( '/' ), $language, $path );
		} catch ( InvalidArgumentException $exception ) {
			continue;
		}
		$cache[ $course_id ][ $language ] = $url;
	}

	$GLOBALS['iarf_network_equivalents_cache'] = $cache;
	return $cache[ $course_id ];
}

/**
 * One equivalent URL, or null.
 *
 * @param object $course   Course.
 * @param string $language Language tag.
 * @return string|null
 */
function iarf_network_course_equivalent_url( $course, string $language ): ?string {
	$language = iarf_network_primary_language( $language );
	$equivalents = iarf_network_course_equivalents( $course );
	return $equivalents[ $language ] ?? null;
}

/**
 * The content language of an accepted prefixed request.
 *
 * @return string|null
 */
function iarf_network_content_language(): ?string {
	// Not named after the query var: WP::register_globals() copies every query
	// var into $GLOBALS, so a same-named global could be set from the URL.
	$language = $GLOBALS['iarf_network_accepted_content_language'] ?? null;
	return is_string( $language ) && '' !== $language ? $language : null;
}

/**
 * Who owns the content-language choice on this page.
 *
 * The theme prints its released control after the `wp` action; its filter
 * reports the control while it renders. Anything else (no filter, another
 * product, a malformed value) leaves the choice to this plugin.
 *
 * @return string 'theme' or ''.
 */
function iarf_network_content_language_control(): string {
	/**
	 * Lets the theme say that it owns the content language choice on this page.
	 * Return an array whose `owner` is `iarf-theme`; anything else leaves the choice with the Network.
	 */
	$control = apply_filters( 'iarf_content_language_control', null );
	if ( is_array( $control ) && isset( $control['owner'] ) && 'iarf-theme' === $control['owner'] ) {
		return 'theme';
	}
	return '';
}

/**
 * How the browser asks whether it may keep a visitor's explicit choice, such as a content language, between visits.
 *
 * The answer is the same for every visitor, so the page can be cached: the server says only where the consent cookie
 * is and what it must say, and the browser reads that cookie itself at the moment of the choice. A site without a
 * consent tool gets null, which keeps the explicit choice. A malformed answer from the filter gets an empty array,
 * which keeps nothing.
 *
 * @return array{name:string,version:string,key:string}|array{}|null
 */
function iarf_network_functional_storage_consent_cookie() {
	// Names the consent cookie that holds a visitor's choice for functional storage.
	$answer = apply_filters( 'iarf_functional_storage_consent_cookie', null );
	if ( null === $answer ) {
		return null;
	}
	if ( ! is_array( $answer ) || ! isset( $answer['name'], $answer['version'], $answer['key'] ) ) {
		return array();
	}
	$name    = $answer['name'];
	$version = $answer['version'];
	$key     = $answer['key'];
	if ( ! is_string( $name ) || ! is_string( $version ) || ! is_string( $key ) ) {
		return array();
	}
	if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $name ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $key ) ) {
		return array();
	}
	if ( 1 !== preg_match( '/^[A-Za-z0-9._-]{1,32}$/', $version ) ) {
		return array();
	}
	return array(
		'name'    => $name,
		'version' => $version,
		'key'     => $key,
	);
}

/**
 * Remember the accepted content language for this request.

 *
 * @param string|null $language Prefix language.
 */
function iarf_network_set_content_language( ?string $language ): void {
	$GLOBALS['iarf_network_accepted_content_language'] = null === $language ? null : $language;
}

/**
 * The request path with the accepted content-language prefix removed.
 *
 * @param string $path Request path.
 * @return string
 */
function iarf_network_bare_request_path( string $path ): string {
	$language = iarf_network_content_language();
	if ( null === $language ) {
		return $path;
	}
	$prefix = '/' . $language . '/';
	if ( 0 === strpos( $path, $prefix ) ) {
		return substr( $path, strlen( $prefix ) - 1 );
	}
	return $path;
}

/**
 * The raw request path.
 *
 * The path is taken exactly as the browser sent it: a non-Latin slug is
 * percent-encoded, and sanitising or decoding it here would compare it with a
 * different value than WordPress stored.
 *
 * @return string
 */
function iarf_network_raw_request_path(): string {
	return isset( $_SERVER['REQUEST_URI'] )
		? (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw path; percent-encoded octets must survive.
		: '';
}

/**
 * The request path for routing and login redirects. Percent-encoded characters stay, so a non-Latin address is kept.
 *
 * @return string
 */
function iarf_network_request_path(): string {
	return iarf_network_site_request_path();
}

/**
 * The raw request path without the path of the home URL, with its leading slash. A site in a subdirectory
 * (example.org/blog) then routes its Network addresses as a root site does; a root site is unchanged.
 *
 * @return string
 */
function iarf_network_site_request_path(): string {
	$path = iarf_network_raw_request_path();
	$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	if ( '' === $home ) {
		return $path;
	}
	// A path outside the home path belongs to another site on this domain, so it names no address of this one.
	if ( $path === $home || 0 === strpos( $path, $home . '/' ) ) {
		return (string) substr( $path, strlen( $home ) );
	}
	return '';
}

/**
 * The path of the site's root with a trailing slash: `/` for a root site, `/blog/` below one.
 *
 * @return string
 */
function iarf_network_site_path_prefix(): string {
	$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	return $home . '/';
}

/**
 * The path the app's router is based on: `/` for a root site, the home path (`/blog`) below one.
 *
 * @return string
 */
function iarf_network_router_base_path(): string {
	$base = rtrim( iarf_network_site_path_prefix(), '/' );
	return '' === $base ? '/' : $base;
}

/**
 * The address to come back to after signing in: the path with its query, so that a link keeps what it names.
 *
 * @return string
 */
function iarf_network_return_url(): string {
	$query = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_QUERY ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only passed on as an address; percent-encoded octets must survive.
	return home_url( iarf_network_request_path() . ( '' !== $query ? '?' . $query : '' ) );
}

/**
 * Learner tabs a language-prefixed course URL may carry.
 *
 * `work` is not one: its tab and its assessment pages are for members.
 *
 * @return list<string>
 */
function iarf_network_prefixed_learner_tabs(): array {
	return array( 'about', 'content', 'resources', 'contributors', 'discussion', 'notifications', 'progress' );
}

/**
 * First path segments below a course that only members use.
 *
 * Under a language prefix they redirect to the same bare path, where the app
 * handles sign-in and access as it always has.
 *
 * @return list<string>
 */
function iarf_network_member_course_segments(): array {
	return array( 'edit', 'manage', 'work', 'students' );
}

/**
 * Members-only course paths that keep the content language as `?lang`.
 *
 * A course's work and students pages show that course to its members, so a
 * prefixed page hands off to them in the language it was read in. Creating,
 * editing and managing a course are not reading it.
 *
 * @return list<string>
 */
function iarf_network_member_language_segments(): array {
	return array( 'work', 'students' );
}

/**
 * The raw request path relative to the home URL, without slashes at its ends.
 *
 * @return string
 */
function iarf_network_relative_request_path(): string {
	$path = iarf_network_raw_request_path();
	if ( '' === $path ) {
		return '';
	}
	$home_path = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	if ( '' !== $home_path && 0 === strpos( $path, $home_path . '/' ) ) {
		$path = substr( $path, strlen( $home_path ) );
	}
	return trim( $path, '/' );
}

/**
 * What a path below a prefixed course names.
 *
 * @param list<string> $segments Raw path segments below the course.
 * @return string `learner`, `member` or `unknown`.
 */
function iarf_network_prefixed_course_path_kind( array $segments ): string {
	$first = $segments[0] ?? '';
	if ( in_array( $first, iarf_network_member_course_segments(), true ) ) {
		return 'member';
	}
	$count = count( $segments );
	if ( 1 === $count && in_array( $first, iarf_network_prefixed_learner_tabs(), true ) ) {
		return 'learner';
	}
	if ( 2 === $count && 'content' === $first && '' !== $segments[1] ) {
		return 'learner';
	}
	// A course text's own page, content/{unit}/text/{id}, as the app's classifyPrefixedRoute()
	// accepts it: the id is a positive decimal of at most 19 digits.
	if (
		4 === $count
		&& 'content' === $first
		&& '' !== $segments[1]
		&& 'text' === $segments[2]
		&& 1 === preg_match( '/^[1-9][0-9]{0,18}$/D', $segments[3] )
	) {
		return 'learner';
	}
	return 'unknown';
}

/**
 * The language-prefixed LMS route the request path names.
 *
 * The slug is returned exactly as it appears in the request path (and
 * lowercased for lookup). WordPress stores a non-Latin slug percent-encoded
 * (`%e6%97%a5%e6%9c%ac`), and decoding it here would compare it with a
 * different value than the stored one and redirect the same URL to itself
 * forever. `rest` is the raw path below the course and `bare_path` the whole
 * path without the prefix, both exactly as requested.
 *
 * Kinds: `catalogue`; `overview`; `learner` (a learner tab, a session page or a course
 * text's own page);
 * `member` (a members-only path, including `courses/create`, which the app
 * routes before any course); `unknown` (anything else below a course);
 * `register` and `onboarding` (the guest registration and Google sign-up pages,
 * which are not LMS routes but share the prefix decision).
 *
 * @return array{kind:string,language:string,slug:string,raw_slug:string,rest:string,bare_path:string}|null
 */
function iarf_network_prefixed_lms_request(): ?array {
	$path = iarf_network_relative_request_path();
	if ( '' === $path ) {
		return null;
	}
	$kind = '';
	$rest = '';
	$slug = '';
	if ( 1 === preg_match( '#' . iarf_network_prefixed_catalogue_rule() . '#', $path, $matches ) ) {
		$kind = 'catalogue';
	} elseif ( 1 === preg_match( '#' . iarf_network_prefixed_course_rule() . '#', $path, $matches ) ) {
		$kind = 'overview';
		$slug = $matches[2];
	} elseif ( 1 === preg_match( '#' . iarf_network_prefixed_course_subroute_rule() . '#', $path, $matches ) ) {
		$slug = $matches[2];
		$rest = $matches[3];
		$kind = iarf_network_prefixed_course_path_kind( explode( '/', $rest ) );
	} elseif ( 1 === preg_match( '#' . iarf_network_prefixed_register_rule() . '#', $path, $matches ) ) {
		$kind = 'register';
	} elseif ( 1 === preg_match( '#' . iarf_network_prefixed_onboarding_rule() . '#', $path, $matches ) ) {
		$kind = 'onboarding';
	} else {
		return null;
	}
	if ( 'create' === $slug ) {
		$kind = 'member';
	}
	$language  = $matches[1];
	$bare_path = '/' . substr( $path, strlen( $language ) + 1 );
	if ( str_ends_with( iarf_network_raw_request_path(), '/' ) ) {
		$bare_path .= '/';
	}
	return array(
		'kind'      => $kind,
		'language'  => $language,
		'slug'      => strtolower( $slug ),
		'raw_slug'  => $slug,
		'rest'      => $rest,
		'bare_path' => $bare_path,
	);
}

/**
 * The prefixed overview route: language prefix and the raw slug.
 *
 * @return array{language:string,slug:string,raw_slug:string}|null
 */
function iarf_network_prefixed_overview_request(): ?array {
	$request = iarf_network_prefixed_lms_request();
	if ( null === $request || 'overview' !== $request['kind'] ) {
		return null;
	}
	return array(
		'language' => $request['language'],
		'slug'     => $request['slug'],
		'raw_slug' => $request['raw_slug'],
	);
}

/**
 * The prefixed learner sub-route: language prefix, slug and the path below it.
 *
 * @return array{language:string,slug:string,raw_slug:string,rest:string}|null
 */
function iarf_network_prefixed_learner_request(): ?array {
	$request = iarf_network_prefixed_lms_request();
	if ( null === $request || 'learner' !== $request['kind'] ) {
		return null;
	}
	return array(
		'language' => $request['language'],
		'slug'     => $request['slug'],
		'raw_slug' => $request['raw_slug'],
		'rest'     => $request['rest'],
	);
}

/**
 * The single routing decision for a language-prefixed LMS request.
 *
 * `null` means the request path is not a prefixed LMS route, whatever the
 * query vars say. Memoised per request.
 *
 * @return array{kind:string,language:string,slug:string,rest:string,course:object|null,equivalent:string|null,accept:bool,redirect:string,not_found:bool,status?:int}|null
 */
function iarf_network_prefixed_lms_decision(): ?array {
	if ( array_key_exists( 'iarf_network_prefixed_lms_decision', $GLOBALS ) ) {
		$cached = $GLOBALS['iarf_network_prefixed_lms_decision'];
		return is_array( $cached ) ? $cached : null;
	}
	$decision = iarf_network_resolve_prefixed_lms_request();
	$GLOBALS['iarf_network_prefixed_lms_decision'] = $decision;
	return $decision;
}

/**
 * Resolve one prefixed LMS request without reading the query vars.
 *
 * Every route needs a launched language. The catalogue then needs public
 * localized reads for the site; a course overview or learner sub-route is
 * served from the course's equivalent, or in the language with the course's own
 * text as written (see iarf_network_untranslated_course_url()), and redirects to
 * the bare address otherwise; an old slug or numeric identifier redirects to the
 * current one with the rest of the path; a members-only path redirects to the same bare
 * path, with `?lang` for the course's work and students pages. Anything else
 * is a 404.
 *
 * @return array{kind:string,language:string,slug:string,rest:string,course:object|null,equivalent:string|null,accept:bool,redirect:string,not_found:bool,status?:int}|null
 */
function iarf_network_resolve_prefixed_lms_request(): ?array {
	$request = iarf_network_prefixed_lms_request();
	if ( null === $request ) {
		return null;
	}
	$decision = array(
		'kind'       => $request['kind'],
		'language'   => $request['language'],
		'slug'       => $request['slug'],
		'rest'       => $request['rest'],
		'course'     => null,
		'equivalent' => null,
		'accept'     => false,
		'redirect'   => '',
		'not_found'  => true,
	);
	if ( ! iarf_network_equivalents_helper_ready()
		|| ! in_array( $request['language'], iarf_network_public_content_languages(), true ) ) {
		return $decision;
	}

	if ( in_array( $request['kind'], array( 'register', 'onboarding' ), true ) ) {
		$decision['not_found'] = false;
		if ( 'register' === $request['kind'] && is_user_logged_in() ) {
			// A member has no use for the form: the bare page sends them on, as it always has.
			$decision['redirect'] = home_url( '/register/' );
			$decision['status']   = 302;
			return $decision;
		}
		// Guests register in the language of the page. Nothing here depends on an LMS gate or a course.
		$decision['accept'] = true;
		return $decision;
	}
	if ( 'catalogue' === $request['kind'] ) {
		if ( iarf_network_prefixed_catalogue_enabled() ) {
			$decision['accept']    = true;
			$decision['not_found'] = false;
		}
		return $decision;
	}
	if ( 'member' === $request['kind'] ) {
		$decision['redirect'] = home_url( $request['bare_path'] );
		$segments             = explode( '/', $request['rest'] );
		if ( in_array( $segments[0], iarf_network_member_language_segments(), true ) ) {
			$decision['redirect'] = add_query_arg( array( 'lang' => $request['language'] ), $decision['redirect'] );
		}
		$decision['not_found'] = false;
		return $decision;
	}
	if ( ! in_array( $request['kind'], array( 'overview', 'learner' ), true ) || ! class_exists( 'IARF_LMS_Permalink_Service' ) ) {
		return $decision;
	}

	$decision['not_found'] = false;
	$course                = IARF_LMS_Permalink_Service::resolve_course( $request['slug'] );
	$equivalent            = $course && ! empty( $course->slug ) ? iarf_network_course_equivalent_url( $course, $request['language'] ) : null;
	$address               = $equivalent ?? iarf_network_untranslated_course_url( $course, $request['language'] );
	if ( null === $address ) {
		// Not a course everyone may open, or none at all: the bare address answers for both alike.
		// Temporary, as this one may be served in the language later.
		$decision['redirect'] = home_url( $request['bare_path'] );
		$decision['status']   = 302;
		return $decision;
	}
	$target = '' === $request['rest'] ? $address : trailingslashit( $address ) . $request['rest'] . '/';

	$decision['course']     = $course;
	$decision['equivalent'] = $equivalent;
	if ( $request['raw_slug'] !== (string) $course->slug && ! iarf_network_redirect_targets_request_path( $target ) ) {
		$decision['redirect'] = $target;
	} else {
		$decision['accept'] = true;
	}
	return $decision;
}

/**
 * The prefixed address of a course that has no version in the language, or null.
 *
 * The page around the course is then in the reader's language and the course's own text stays as
 * written. The page is not an equivalent: it is not indexed, it names the bare page as canonical and
 * no language control offers it. Only for a course everyone may open, where the site has prefixed
 * catalogues at all.
 *
 * @param object|null $course   Course.
 * @param string      $language Prefix language.
 * @return string|null
 */
function iarf_network_untranslated_course_url( $course, string $language ): ?string {
	if ( ! is_object( $course ) || empty( $course->slug ) || ! iarf_network_prefixed_catalogue_enabled()
		|| ! in_array( $language, iarf_network_public_content_languages(), true )
		|| ( function_exists( 'iarf_lms_is_production_canary' ) && iarf_lms_is_production_canary( $course ) )
		|| ! IARF_LMS_Access_Policy::can_view_overview( $course, 0 ) ) {
		return null;
	}
	$path = IARF_LMS_Permalink_Service::course_path( $course );
	try {
		return is_string( $path ) && '' !== $path ? IARF_Public_Equivalents_V1::prefixed_url( home_url( '/' ), $language, $path ) : null;
	} catch ( InvalidArgumentException $exception ) {
		return null;
	}
}

/**
 * Whether this request is a prefixed LMS route that must be a 404.
 *
 * The `request` filter turns it into a real 404 and keeps the app shell away.
 *
 * @return bool
 */
function iarf_network_is_prefixed_course_not_found(): bool {
	$decision = iarf_network_prefixed_lms_decision();
	if ( null === $decision ) {
		// WordPress also matches rules against the decoded path, so
		// `/p%6C/network/courses/x/` reaches a prefixed rule without being
		// the prefixed route.
		foreach ( iarf_network_prefixed_lms_rules() as $rule ) {
			if ( iarf_network_request_matched_rule( $rule ) ) {
				return true;
			}
		}
		$fallback = iarf_network_prefixed_network_fallback();
		return null !== $fallback && $fallback['not_found'];
	}
	return $decision['not_found'];
}

/**
 * Whether the request is any language-prefixed route without an equivalent.
 *
 * Courses and public event pages each decide their own 404; the shells that
 * key off substrings of the request URI (register, network, course SEO) must
 * not reclaim either as a 200 page.
 *
 * @return bool
 */
function iarf_network_is_prefixed_not_found(): bool {
	if ( iarf_network_is_prefixed_course_not_found() ) {
		return true;
	}
	return function_exists( 'iarf_cal_is_prefixed_event_not_found' ) && iarf_cal_is_prefixed_event_not_found();
}

/**
 * The rewrite rule for prefixed course overviews.
 *
 * The registration and the encoded-path 404 check share this string, because
 * WordPress reports the matched rule verbatim.
 *
 * @return string
 */
function iarf_network_prefixed_course_rule(): string {
	return '^(' . iarf_network_prefix_language_pattern() . ')/network/courses/([^/]+)/?$';
}

/**
 * The rewrite rule for the prefixed catalogue.
 *
 * @return string
 */
function iarf_network_prefixed_catalogue_rule(): string {
	return '^(' . iarf_network_prefix_language_pattern() . ')/network/courses/?$';
}

/**
 * The rewrite rule for every path below a prefixed course.
 *
 * Learner tabs and sessions are served, members-only paths redirect to the
 * bare path and anything else is a 404; the request decides which.
 *
 * @return string
 */
function iarf_network_prefixed_course_subroute_rule(): string {
	return '^(' . iarf_network_prefix_language_pattern() . ')/network/courses/([^/]+)/(.+?)/?$';
}

/**
 * The rewrite rule for the prefixed registration page.
 *
 * @return string
 */
function iarf_network_prefixed_register_rule(): string {
	return '^(' . iarf_network_prefix_language_pattern() . ')/register/?$';
}

/**
 * The rewrite rule for the prefixed Google sign-up (onboarding) page.
 *
 * @return string
 */
function iarf_network_prefixed_onboarding_rule(): string {
	return '^(' . iarf_network_prefix_language_pattern() . ')/network/google-onboarding/?$';
}

/**
 * The prefixed registration URL for each launched language, in launch order.
 *
 * Registration has no translated source to depend on: its text comes from the
 * published site text, and anything untranslated reads in English. So every
 * launched language has a page.
 *
 * @return array<string,string>
 */
function iarf_network_prefixed_register_urls(): array {
	if ( ! iarf_network_equivalents_helper_ready() ) {
		return array();
	}
	$urls = array();
	foreach ( iarf_network_public_content_languages() as $language ) {
		try {
			$urls[ $language ] = IARF_Public_Equivalents_V1::prefixed_url( home_url( '/' ), $language, 'register/' );
		} catch ( InvalidArgumentException $exception ) {
			continue;
		}
	}
	return $urls;
}

/**
 * The registration URL for the language of this page.
 *
 * A page under a launched prefix links to registration in that language: a
 * Network page by the language it was accepted in, any other translated page
 * (the theme's sign-up button on a site page) by the Site Platform chrome
 * language. Every other page links to the bare registration page.
 *
 * @return string
 */
function iarf_network_register_url(): string {
	$language = iarf_network_route_language();
	$urls     = null === $language ? array() : iarf_network_prefixed_register_urls();
	return null !== $language && isset( $urls[ $language ] ) ? $urls[ $language ] : home_url( '/register' );
}

/**
 * The language this page's address names, or null on a bare page.
 *
 * A Network page names the language it was accepted in; any other translated
 * page (a site page around the theme's links) names the Site Platform chrome
 * language.
 *
 * @return string|null
 */
function iarf_network_route_language(): ?string {
	$language = iarf_network_content_language();
	if ( null === $language && class_exists( 'IARF_Site_Localisation' ) && is_callable( array( 'IARF_Site_Localisation', 'chrome_language' ) ) ) {
		$chrome   = strtolower( (string) call_user_func( array( 'IARF_Site_Localisation', 'chrome_language' ) ) );
		$language = '' === $chrome ? null : $chrome;
	}
	return $language;
}

/**
 * The site's guide to the Network, in English, or '' when there is none.
 *
 * Shared shape with the theme, which owns the guide page:
 * `apply_filters( 'iarf_network_guide_url', '' )` returns the page's absolute
 * address on this site, or '' when the site has no guide. Anything else is
 * ignored, so a link can never point away from the site.
 *
 * @return string
 */
function iarf_network_guide_page_url(): string {
	/**
	 * Lets the theme supply the address of the site's guide to the Network, for the sign-in and sign-up screens.
	 * Return an absolute URL on this site, or the value unchanged when there is no guide.
	 */
	$url = apply_filters( 'iarf_network_guide_url', '' );
	if ( ! is_string( $url ) || '' === $url ) {
		return '';
	}
	$url = esc_url_raw( $url, array( 'http', 'https' ) );
	return str_starts_with( $url, home_url( '/' ) ) && 1 !== preg_match( '/\s/', $url ) ? $url : '';
}

/**
 * The guide in the reader's language, or '' when the site has none.
 *
 * A page under a launched prefix links to the guide in that language, as
 * registration does. A bare page uses the interface language: the language a
 * member chose for their account, or the request's. The site serves the
 * English guide where a language has no translation.
 *
 * @return string
 */
function iarf_network_guide_url(): string {
	$guide = iarf_network_guide_page_url();
	if ( '' === $guide ) {
		return '';
	}
	$language = iarf_network_route_language();
	if ( null === $language ) {
		$language = strtolower( (string) strtok( iarf_network_frontend_interface_locale(), '-' ) );
	}
	if ( ! in_array( $language, iarf_network_public_content_languages(), true ) ) {
		return $guide;
	}
	try {
		return IARF_Public_Equivalents_V1::prefixed_url( home_url( '/' ), $language, substr( $guide, strlen( home_url( '/' ) ) ) );
	} catch ( InvalidArgumentException $exception ) {
		return $guide;
	}
}

/**
 * The rewrite rule for every other language-prefixed Network address.
 *
 * It is registered after the LMS and calendar rules (see
 * iarf_network_register_prefixed_network_rule()), so it only sees prefixed
 * Network paths that have no prefixed page.
 *
 * @return string
 */
function iarf_network_prefixed_network_rule(): string {
	return '^(' . iarf_network_prefix_language_pattern() . ')/network(?:/(.*))?$';
}

/**
 * The bare address for a prefixed Network path that has no prefixed page.
 *
 * Only a request WordPress matched with the catch-all rule qualifies, so the
 * LMS and calendar routes keep their own decisions. The target comes from the
 * raw request path, never from query vars. A launched language redirects to
 * the bare path; an unlaunched one stays a 404, like its LMS routes.
 *
 * @return array{language:string,redirect:string,not_found:bool,status?:int}|null
 */
function iarf_network_prefixed_network_fallback(): ?array {
	if ( ! iarf_network_request_matched_rule( iarf_network_prefixed_network_rule() ) ) {
		return null;
	}
	$decision = array(
		'language'  => '',
		'redirect'  => '',
		'not_found' => true,
	);
	// WordPress also matches the decoded path, so `p%6C/network/...` reaches
	// this rule without being a prefixed address.
	if ( 1 !== preg_match( '#' . iarf_network_prefixed_network_rule() . '#', iarf_network_relative_request_path(), $matches ) ) {
		return $decision;
	}
	$decision['language'] = $matches[1];
	if ( ! iarf_network_equivalents_helper_ready()
		|| ! in_array( $matches[1], iarf_network_public_content_languages(), true ) ) {
		return $decision;
	}
	$bare_path = '/network/' . ( $matches[2] ?? '' );
	if ( str_ends_with( iarf_network_raw_request_path(), '/' ) && ! str_ends_with( $bare_path, '/' ) ) {
		$bare_path .= '/';
	}
	$decision['redirect']  = home_url( $bare_path );
	$decision['not_found'] = false;
	// Temporary, like Site Platform's unserved pages: these addresses may be
	// served in their language later, and a cached 301 would hide that.
	$decision['status'] = 302;
	return $decision;
}

/**
 * Every prefixed rewrite rule that has its own decision, in registration order.
 *
 * The LMS rules, then the guest registration and sign-up pages.
 *
 * @return list<string>
 */
function iarf_network_prefixed_lms_rules(): array {
	return array(
		iarf_network_prefixed_catalogue_rule(),
		iarf_network_prefixed_course_rule(),
		iarf_network_prefixed_course_subroute_rule(),
		iarf_network_prefixed_register_rule(),
		iarf_network_prefixed_onboarding_rule(),
	);
}

/**
 * Whether WordPress matched this request with exactly this rewrite rule.
 *
 * @param string $rule Rewrite rule regex as registered.
 * @return bool
 */
function iarf_network_request_matched_rule( string $rule ): bool {
	$wp = $GLOBALS['wp'] ?? null;
	return is_object( $wp ) && isset( $wp->matched_rule ) && $rule === $wp->matched_rule;
}

/**
 * Whether a redirect target is the request path itself, decoded once.
 *
 * @param string $url Absolute redirect target.
 * @return bool
 */
function iarf_network_redirect_targets_request_path( string $url ): bool {
	return untrailingslashit( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) )
		=== untrailingslashit( rawurldecode( iarf_network_raw_request_path() ) );
}

/**
 * Whether a request path is a Network route: the segment itself or a path
 * below it, bare or under a prefix language.
 *
 * Whole segments only, as the rewrite rules match, so a page such as
 * `/network-guide/` or a post called "Register now" stays an ordinary page.
 *
 * @param string $path    Request path, without the query string.
 * @param string $segment The route's first segment, such as `network`.
 * @return bool
 */
function iarf_network_path_is_route( string $path, string $segment ): bool {
	$prefix = iarf_network_equivalents_helper_ready() ? '(?:(?:' . iarf_network_prefix_language_pattern() . ')/)?' : '';
	return 1 === preg_match( '#^/' . $prefix . preg_quote( $segment, '#' ) . '(?:/|$)#', $path );
}

/**
 * Whether the request names the register shell: `/register` or a path below
 * it, bare or prefixed.
 *
 * Vetoed on a prefixed 404 so the shell cannot reclaim that request as a 200
 * page.
 *
 * @return bool
 */
function iarf_network_request_is_register_shell(): bool {
	if ( iarf_network_is_prefixed_not_found() ) {
		return false;
	}
	return iarf_network_path_is_route( iarf_network_site_request_path(), 'register' );
}

/**
 * Request query arguments for a redirect, encoded exactly once.
 *
 * add_query_arg() writes values verbatim, so decoded values would split the
 * query (`ref=a&b`), turn `%23` into a fragment and drop arrays. Passing them
 * through rawurlencode_deep() keeps them, arrays included.
 *
 * @return array<mixed>
 */
function iarf_network_redirect_query_args(): array {
	$args = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	unset( $args['lang'] );
	return array() === $args ? array() : (array) rawurlencode_deep( $args );
}

/**
 * Fail a prefixed LMS route without an equivalent before any template runs.
 *
 * WordPress sends the 404 from the `error` query var, and the app's
 * placeholder post, template, body class and assets all key off query vars
 * this replaces.
 *
 * @param mixed $query_vars Parsed query vars.
 * @return mixed
 */
function iarf_network_filter_prefixed_course_request( $query_vars ) {
	if ( ! iarf_network_is_prefixed_course_not_found() ) {
		return $query_vars;
	}
	return array( 'error' => '404' );
}

/**
 * Redirect a legacy slug, a members-only path or an unserved prefixed Network
 * path, or accept the prefixed LMS route for this request.
 *
 * The redirect stays here because it needs `exit` after the headers.
 */
function iarf_network_handle_prefixed_course_request(): void {
	if ( ! empty( $GLOBALS['iarf_network_prefixed_course_handled'] ) ) {
		return;
	}
	$decision = iarf_network_prefixed_lms_decision() ?? iarf_network_prefixed_network_fallback();
	if ( null === $decision ) {
		return;
	}
	$GLOBALS['iarf_network_prefixed_course_handled'] = true;

	if ( $decision['not_found'] ) {
		// The request filter already replaced the query vars with a 404;
		// this request must not be reclaimed as an app page.
		return;
	}

	if ( ! empty( $decision['accept'] ) ) {
		iarf_network_set_content_language( $decision['language'] );
		if ( 'register' === $decision['kind'] ) {
			// The prefixed sign-up page is never cached, like the bare one.
			nocache_headers();
		}
		return;
	}
	if ( '' === $decision['redirect'] ) {
		return;
	}

	$target = $decision['redirect'];
	$args   = iarf_network_redirect_query_args();
	if ( array() !== $args ) {
		$target = add_query_arg( $args, $target );
	}
	$status = (int) ( $decision['status'] ?? 301 );
	if ( 302 === $status ) {
		nocache_headers();
	}
	wp_safe_redirect( $target, $status, 'iarf-network' );
	exit;
}

/**
 * Redirect legacy `?lang` overview URLs to their canonical equivalent.
 */
function iarf_network_redirect_legacy_course_language(): void {
	if ( ! iarf_network_equivalents_helper_ready() || null !== iarf_network_content_language() ) {
		return;
	}
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}
	if ( is_user_logged_in() || ! class_exists( 'IARF_LMS_Permalink_Service' ) ) {
		return;
	}
	$method = isset( $_SERVER['REQUEST_METHOD'] )
		? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
		: 'GET';
	if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
		return;
	}
	if ( ! isset( $_GET['lang'] ) || ! is_scalar( $_GET['lang'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return;
	}

	// Read the raw path: sanitize_text_field() would strip the `%xx` octets
	// of a non-Latin slug and make the path comparison below meaningless.
	$path         = iarf_network_raw_request_path();
	$request_path = iarf_network_bare_request_path( $path );
	$courses_path = trailingslashit( (string) wp_parse_url( home_url( '/network/courses/' ), PHP_URL_PATH ) );
	if ( 0 !== strpos( trailingslashit( $request_path ), $courses_path ) ) {
		return;
	}

	$identifier = trim( substr( $request_path, strlen( rtrim( $courses_path, '/' ) ) ), '/' );
	if ( '' === $identifier || str_contains( $identifier, '/' ) ) {
		// Sub-routes are never redirected.
		return;
	}

	$course = IARF_LMS_Permalink_Service::resolve_course( rawurldecode( $identifier ) );
	if ( ! $course || empty( $course->slug ) ) {
		return;
	}
	// Only the current slug is redirected; a numeric identifier or an encoded
	// variant stays where it is, exactly like the prefixed handler.
	if ( strtolower( $identifier ) !== (string) $course->slug ) {
		return;
	}

	$requested = iarf_network_normalize_language( sanitize_text_field( wp_unslash( $_GET['lang'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( '' === $requested || 'und' === $requested ) {
		return;
	}
	$requested_primary = iarf_network_primary_language( $requested );
	$source            = iarf_network_normalize_language( $course->source_language ?? '' );

	$target = '';
	if ( $requested_primary === iarf_network_primary_language( $source ) ) {
		$target = iarf_network_course_bare_url( $course );
	} else {
		$target = iarf_network_course_equivalent_url( $course, $requested_primary ) ?? '';
	}
	if ( '' === $target ) {
		return;
	}

	$args = iarf_network_redirect_query_args();
	if ( array() !== $args ) {
		$target = add_query_arg( $args, $target );
	}

	wp_safe_redirect( $target, 301, 'iarf-network' );
	exit;
}

/**
 * Declare the plugin route roots to the site adapter.
 *
 * @param mixed $roots Incoming roots.
 * @return array<int,array<string,mixed>>
 */
function iarf_network_filter_app_route_roots( $roots ) {
	$roots = is_array( $roots ) ? $roots : array();
	if ( ! iarf_network_equivalents_helper_ready() ) {
		return $roots;
	}
	$roots[] = array(
		'owner'   => 'iarf-network',
		'path'    => 'network',
		'page_id' => 0,
	);
	$roots[] = array(
		'owner'   => 'iarf-network',
		'path'    => 'register',
		'page_id' => 0,
	);

	$page_id = absint( get_option( 'iarf_cal_default_page', 0 ) );
	if ( $page_id > 0 && function_exists( 'get_post' ) && function_exists( 'get_page_uri' ) ) {
		$page = get_post( $page_id );
		if ( $page && 'page' === $page->post_type && 'publish' === $page->post_status ) {
			$uri = trim( (string) get_page_uri( $page_id ), '/' );
			if ( '' !== $uri ) {
				$roots[] = array(
					'owner'   => 'iarf-network',
					'path'    => $uri,
					'page_id' => $page_id,
				);
			}
		}
	}
	return $roots;
}

/**
 * The theme language list for either overview URL.
 *
 * @param mixed $versions Incoming list.
 * @param mixed $post_id  Queried post identifier.
 * @return array<int,array<string,mixed>>
 */
function iarf_network_filter_language_versions( $versions, $post_id = 0 ) {
	unset( $post_id );
	if ( ! iarf_network_equivalents_helper_ready() || ! function_exists( 'iarf_get_current_public_course_for_seo' ) ) {
		return $versions;
	}
	$course = iarf_get_current_public_course_for_seo();
	if ( ! $course || ! iarf_lms_is_course_overview_route( $course ) ) {
		return $versions;
	}
	$equivalents = iarf_network_course_equivalents( $course );
	$bare_url    = iarf_network_course_bare_url( $course );
	if ( array() === $equivalents || '' === $bare_url ) {
		return array();
	}
	$source = iarf_network_normalize_language( $course->source_language ?? '' );
	if ( '' === $source ) {
		return $versions;
	}
	$current = iarf_network_content_language()
		?? iarf_network_normalize_language( $course->resolved_language ?? $source );
	try {
		return IARF_Public_Equivalents_V1::language_versions( $source, $bare_url, $equivalents, $current );
	} catch ( InvalidArgumentException $exception ) {
		return $versions;
	}
}

/**
 * The language a bare course overview shows.
 *
 * Its read resolves one: the source, a published `?lang` variant for a
 * signed-in reader, or the language it fell back to.
 *
 * @param object|null $course Current public course read.
 * @return string Language tag, or '' when this is not a bare course overview.
 */
function iarf_network_bare_overview_language( $course ): string {
	if ( ! is_object( $course ) || ! iarf_lms_is_course_overview_route( $course ) ) {
		return '';
	}
	return iarf_network_normalize_language( $course->resolved_language ?? $course->source_language ?? '' );
}

/**
 * Report the resolved content language to the site adapter.
 *
 * An accepted prefixed route reports its prefix. A bare overview reports what its
 * read resolved, so the document language and the language control describe
 * what the page shows. The course read is cached for the request, so it is
 * consulted only once `template_redirect` has accepted or refused a prefix;
 * earlier callers (query-time filters) get the incoming value.
 *
 * @param mixed $language Incoming language.
 * @return mixed
 */
function iarf_network_filter_content_language( $language ) {
	$resolved = iarf_network_content_language();
	if ( null !== $resolved ) {
		return $resolved;
	}
	if ( ! did_action( 'template_redirect' ) || doing_action( 'template_redirect' ) || ! function_exists( 'iarf_get_current_public_course_for_seo' ) ) {
		return $language;
	}
	$read = iarf_network_bare_overview_language( iarf_get_current_public_course_for_seo() );
	return '' !== $read ? $read : $language;
}

/**
 * Set `<html lang>` from the prefix language's tagging table.
 *
 * @param string $output language_attributes() output.
 * @return string
 */
function iarf_network_filter_language_attributes( $output ) {
	$language = iarf_network_content_language();
	if ( null === $language || ! iarf_network_equivalents_helper_ready() ) {
		return $output;
	}
	try {
		$meta = IARF_Public_Equivalents_V1::language_meta( $language );
	} catch ( InvalidArgumentException $exception ) {
		return $output;
	}
	$html_lang = (string) $meta['html_lang'];
	if ( '' === $html_lang ) {
		return $output;
	}
	$updated = preg_replace( '/\blang=(["\'])(?:[^"\']*)\1/', 'lang="' . esc_attr( $html_lang ) . '"', (string) $output, 1 );
	return is_string( $updated ) ? $updated : (string) $output;
}

/**
 * Map a local bare course overview URL to a product equivalent.
 *
 * @param mixed  $value    Incoming value.
 * @param mixed  $url      Local URL the adapter could not map.
 * @param mixed  $language Requested language.
 * @return mixed
 */
function iarf_network_filter_app_equivalent_url( $value, $url = '', $language = '' ) {
	if ( ! iarf_network_equivalents_helper_ready()
		|| ! class_exists( 'IARF_LMS_Permalink_Service' )
		|| ! is_string( $url )
		|| '' === $url ) {
		return $value;
	}
	$language = iarf_network_primary_language( iarf_network_normalize_language( $language ) );
	if ( '' === $language || ! in_array( $language, iarf_network_public_content_languages(), true ) ) {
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
	if ( 1 === preg_match( '#^/register/?$#', $path ) ) {
		// A link to registration from a translated page opens it in that page's language.
		$registration = iarf_network_prefixed_register_urls();
		if ( ! isset( $registration[ $language ] ) ) {
			return $value;
		}
		$target = $registration[ $language ];
		$query  = wp_parse_url( $url, PHP_URL_QUERY );
		if ( is_string( $query ) && '' !== $query ) {
			$target .= '?' . $query;
		}
		$fragment = wp_parse_url( $url, PHP_URL_FRAGMENT );
		if ( is_string( $fragment ) && '' !== $fragment ) {
			$target .= '#' . $fragment;
		}
		return $target;
	}
	if ( 1 !== preg_match( '#^/network/courses/([^/]+)/?$#', $path, $matches ) ) {
		return $value;
	}

	$course = IARF_LMS_Permalink_Service::resolve_course( rawurldecode( $matches[1] ) );
	if ( ! $course ) {
		return $value;
	}
	$equivalent = iarf_network_course_equivalent_url( $course, $language );
	if ( null === $equivalent ) {
		return $value;
	}
	$fragment = wp_parse_url( $url, PHP_URL_FRAGMENT );
	if ( is_string( $fragment ) && '' !== $fragment ) {
		$equivalent .= '#' . $fragment;
	}
	return $equivalent;
}

/**
 * Expose equivalents on a REST course read.
 *
 * @param mixed $course Course response object.
 * @return mixed
 */
function iarf_network_annotate_course_equivalents( $course ) {
	if ( ! is_object( $course ) ) {
		return $course;
	}
	$equivalents         = iarf_network_course_equivalents( $course );
	$course->equivalents = array() === $equivalents ? new stdClass() : $equivalents;
	$course->bare_url    = iarf_network_course_bare_url( $course );
	return $course;
}

add_filter( 'iarf_app_route_roots', 'iarf_network_filter_app_route_roots', 10, 1 );
add_filter( 'iarf_theme_language_versions', 'iarf_network_filter_language_versions', 10, 2 );
add_filter( 'iarf_content_language', 'iarf_network_filter_content_language', 10, 1 );
add_filter( 'language_attributes', 'iarf_network_filter_language_attributes', 20, 1 );
add_filter( 'iarf_app_equivalent_url', 'iarf_network_filter_app_equivalent_url', 10, 3 );
add_filter( 'request', 'iarf_network_filter_prefixed_course_request', 1 );
add_action( 'template_redirect', 'iarf_network_handle_prefixed_course_request', 0 );
add_action( 'template_redirect', 'iarf_network_redirect_legacy_course_language', 2 );
