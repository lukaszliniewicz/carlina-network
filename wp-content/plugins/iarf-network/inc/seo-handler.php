<?php
/**
 * SEO integration for public LMS course overviews.
 *
 * The site theme renders document metadata. This plugin contributes canonical
 * course data through the shared document filter and keeps a small standalone
 * fallback for installations that do not use the theme.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetch a public course once and use the same access policy as REST/the UI.
 *
 * @return object|null
 */
function iarf_get_current_public_course_for_seo() {
	static $course_data = null;
	static $has_checked = false;

	if ( $has_checked ) {
		return $course_data;
	}
	$has_checked = true;

	// A prefixed overview without an equivalent is a 404: it must not expose
	// a course, its title, or its metadata.
	if ( function_exists( 'iarf_network_is_prefixed_not_found' ) && iarf_network_is_prefixed_not_found() ) {
		return null;
	}

	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
	if ( ! preg_match( '~/courses/([^/?#]+)~', $request_uri, $matches ) ) {
		return null;
	}

	$course = class_exists( 'IARF_LMS_Permalink_Service' )
		? IARF_LMS_Permalink_Service::resolve_course( rawurldecode( $matches[1] ) )
		: null;
	if ( $course && class_exists( 'IARF_Course_Service' ) ) {
		/*
		 * Read the immutable published snapshot and apply only a genuinely
		 * published public localization. SEO must never expose working LMS
		 * fields while an editor prepares the next revision.
		 */
		$course = ( new IARF_Course_Service() )->get_course( $course->id, 0 );
	}
	if (
		$course
		&& class_exists( 'IARF_LMS_Access_Policy' )
		&& ! iarf_lms_is_production_canary( $course )
		&& IARF_LMS_Access_Policy::can_view_overview( $course, 0 )
	) {
		if ( class_exists( 'IARF_LMS_Localization_Service' ) ) {
			$requested = function_exists( 'iarf_network_content_language' )
				? iarf_network_content_language()
				: null;
			if ( null === $requested ) {
				$requested = isset( $_GET['lang'] ) ? sanitize_text_field( wp_unslash( $_GET['lang'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
			$course = ( new IARF_LMS_Localization_Service() )->enrich_course_response( $course, $requested, false, false );
		}
		$course_data = $course;
	}

	return $course_data;
}

/**
 * Produce a compact plain-text course description.
 *
 * @param object $course Course.
 * @return string
 */
function iarf_lms_seo_description( $course, ?int $limit = 170 ) {
	$description = strip_shortcodes( isset( $course->description ) ? $course->description : '' );
	$description = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $description, true ) ) );
	if ( '' === $description && ! empty( $course->title ) ) {
		$description = sprintf(
			/* translators: 1: course title, 2: name of the organisation running the network. */
			__( 'Explore “%1$s”, a learning opportunity from the %2$s.', 'iarf-network' ),
			$course->title,
			iarf_network_organisation_name()
		);
	}
	if ( null === $limit ) {
		return html_entity_decode( $description, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
	if ( function_exists( 'iarf_theme_seo_plain_text' ) ) {
		return iarf_theme_seo_plain_text( $description, $limit );
	}
	return wp_html_excerpt( $description, $limit - 3, '…' );
}

/**
 * Return public course contributors as Schema.org entities.
 *
 * @param object $course Course.
 * @return array<int,array<string,mixed>>
 */
function iarf_lms_seo_contributors( $course ) {
	$contributors = array();
	if ( ! class_exists( 'IARF_LMS_Contributor_Service' ) ) {
		return $contributors;
	}

	$result = ( new IARF_LMS_Contributor_Service() )->get_for_course( (int) $course->id );
	foreach ( isset( $result['contributors'] ) && is_array( $result['contributors'] ) ? $result['contributors'] : array() as $contributor ) {
		$contributors[] = array_filter(
			array(
				'@type' => isset( $contributor['entity_type'] ) && 'corporate' === $contributor['entity_type'] ? 'Organization' : 'Person',
				'name'  => isset( $contributor['name'] ) ? $contributor['name'] : '',
				'url'   => isset( $contributor['profile_url'] ) ? $contributor['profile_url'] : '',
			)
		);
	}
	return $contributors;
}

/**
 * Whether the request is the public course catalogue rather than a course.
 *
 * @return bool
 */
function iarf_lms_is_public_catalogue_route() {
	$request_path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH );
	if ( function_exists( 'iarf_network_bare_request_path' ) ) {
		// An accepted language-prefixed catalogue is still the catalogue.
		$request_path = iarf_network_bare_request_path( $request_path );
	}
	$catalogue_path = wp_parse_url( home_url( '/network/courses/' ), PHP_URL_PATH );
	return untrailingslashit( $request_path ) === untrailingslashit( (string) $catalogue_path );
}

/**
 * A catalogue link to a course.
 *
 * On a language-prefixed catalogue a course with an equivalent in that
 * language links to it. Every other course keeps its bare URL for search
 * engines, and for readers the page in their language around the course as written.
 *
 * @param object $course      Course.
 * @param bool   $for_readers Whether the link is one a reader follows.
 * @return string
 */
function iarf_lms_catalogue_course_url( $course, bool $for_readers = false ): string {
	$language = function_exists( 'iarf_network_content_language' ) ? iarf_network_content_language() : null;
	if ( null !== $language && function_exists( 'iarf_network_course_equivalent_url' ) ) {
		$equivalent = iarf_network_course_equivalent_url( $course, $language )
			?? ( $for_readers ? iarf_network_untranslated_course_url( $course, $language ) : null );
		if ( null !== $equivalent ) {
			return $equivalent;
		}
	}
	return (string) IARF_LMS_Permalink_Service::course_url( $course );
}

/**
 * Whether this is the canonical overview URL rather than a course sub-route.
 *
 * @param object $course Course.
 * @return bool
 */
function iarf_lms_is_course_overview_route( $course ) {
	if ( ! $course || ! class_exists( 'IARF_LMS_Permalink_Service' ) ) {
		return false;
	}
	$request_path = wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH );
	$request_path = (string) $request_path;
	if ( function_exists( 'iarf_network_bare_request_path' ) ) {
		// A language-prefixed overview is still the overview.
		$request_path = iarf_network_bare_request_path( $request_path );
	}
	$overview_path = wp_parse_url( IARF_LMS_Permalink_Service::course_url( $course ), PHP_URL_PATH );
	return untrailingslashit( (string) $request_path ) === untrailingslashit( (string) $overview_path );
}

/**
 * Load only anonymous-viewable immutable course projections.
 *
 * @return array<int,object>
 */
function iarf_lms_get_public_courses_for_seo() {
	static $courses = null;
	if ( null !== $courses ) {
		return $courses;
	}

	$courses = array();
	if ( ! class_exists( 'IARF_Course_Service' ) || ! class_exists( 'IARF_LMS_Access_Policy' ) ) {
		return $courses;
	}

	// A language-prefixed catalogue reads in its prefix language.
	$requested = function_exists( 'iarf_network_content_language' ) ? iarf_network_content_language() : null;
	if ( null === $requested ) {
		$requested = isset( $_GET['lang'] ) ? sanitize_text_field( wp_unslash( $_GET['lang'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}
	/*
	 * The list projection resolves published snapshots and contributors in a
	 * bounded query set. Calling get_course() once per ID also loads syllabus,
	 * enrollment, and material detail that a catalogue never renders.
	 */
	// The visitor's structured data reads the course cards, as search does.
	$public_courses = ( new IARF_Course_Service() )->get_courses( 'all', 0, array( 'fields' => 'card' ) );
	foreach ( (array) $public_courses as $course ) {
		if ( iarf_lms_is_production_canary( $course ) ) {
			continue;
		}
		if ( ! IARF_LMS_Access_Policy::can_view_overview( $course, 0 ) ) {
			continue;
		}
		if ( function_exists( 'iarf_network_course_equivalents' ) ) {
			// Decided (and memoised for the request) while the list item still
			// carries its published records; enrichment drops them.
			iarf_network_course_equivalents( $course );
		}
		if ( class_exists( 'IARF_LMS_Localization_Service' ) ) {
			$course = ( new IARF_LMS_Localization_Service() )->enrich_course_response( $course, $requested, false, false );
		}
		$courses[] = $course;
	}
	return $courses;
}

/**
 * Launch languages in which at least one public course has an equivalent.
 *
 * Only these languages' prefixed catalogues are equivalents of the bare one:
 * the others are still served while public localized reads are on, but they
 * list no course in their language, so they stay out of the alternates and
 * the sitemap and are not indexed. Memoised for the request.
 *
 * @return list<string> In launch order.
 */
function iarf_lms_catalogue_equivalent_languages(): array {
	if ( array_key_exists( 'iarf_lms_catalogue_equivalent_languages', $GLOBALS ) && is_array( $GLOBALS['iarf_lms_catalogue_equivalent_languages'] ) ) {
		return $GLOBALS['iarf_lms_catalogue_equivalent_languages'];
	}
	$catalogue_urls = function_exists( 'iarf_network_prefixed_catalogue_urls' ) ? iarf_network_prefixed_catalogue_urls() : array();
	$found          = array();
	if ( array() !== $catalogue_urls && function_exists( 'iarf_network_course_equivalents' ) ) {
		foreach ( iarf_lms_get_public_courses_for_seo() as $course ) {
			$found += array_fill_keys( array_keys( iarf_network_course_equivalents( $course ) ), true );
			if ( count( array_intersect_key( $catalogue_urls, $found ) ) === count( $catalogue_urls ) ) {
				break;
			}
		}
	}
	$languages = array_values( array_filter( array_keys( $catalogue_urls ), static fn ( $language ) => isset( $found[ $language ] ) ) );
	$GLOBALS['iarf_lms_catalogue_equivalent_languages'] = $languages;
	return $languages;
}

/**
 * The prefixed catalogues that are equivalents of the bare one.
 *
 * @return array<string,string> Language => prefixed catalogue URL, in launch order.
 */
function iarf_lms_equivalent_catalogue_urls(): array {
	$catalogue_urls = function_exists( 'iarf_network_prefixed_catalogue_urls' ) ? iarf_network_prefixed_catalogue_urls() : array();
	return array_intersect_key( $catalogue_urls, array_flip( iarf_lms_catalogue_equivalent_languages() ) );
}

/**
 * Return the lightweight Partner Learning discovery state without loading courses.
 *
 * @return array<string,mixed>
 */
function iarf_lms_get_partner_learning_for_seo() {
    // A discovery link needs no provider/item traversal. In particular, never
    // put the lazily loaded catalogue back into SSR or JSON-LD on a cold visit.
    $enabled = get_option( 'iarf_lms_partner_learning_enabled', '0' ) === '1'
        && (int) get_option( 'iarf_lms_partner_learning_collection_id', 0 ) > 0;
    $library_url = function_exists( 'free_library_get_catalogue_url' ) ? free_library_get_catalogue_url() : home_url( '/library/' );
    return array( 'enabled' => $enabled, 'library_url' => $library_url );
}

/**
 * Production canaries verify publication plumbing but are never public content.
 *
 * @param object|null $course Course record.
 * @return bool
 */
function iarf_lms_is_production_canary( $course ) {
	return $course
		&& isset( $course->title )
		&& (bool) preg_match( '/^\s*\[PROD CANARY\]/i', (string) $course->title );
}

/**
 * The catalogue's title and introduction as the editors wrote them, as plain text in the
 * page's language: the whole introduction, and a description short enough for a search result.
 * The fallbacks serve only while nothing has been written.
 *
 * @return array{title:string,intro:string,description:string}
 */
function iarf_lms_catalogue_text(): array {
	$language = function_exists( 'iarf_network_content_language' ) ? (string) ( iarf_network_content_language() ?? '' ) : '';
	$projection = class_exists( 'IARF_LMS_Catalogue_Header_Service' )
		? IARF_LMS_Catalogue_Header_Service::settings_projection( $language )
		: array();
	$title = iarf_lms_plain_text( $projection['catalogue_title_display'] ?? '' );
	$intro_html = (string) ( $projection['intro_html_display'] ?? '' );
	$intro = iarf_lms_plain_text( $intro_html );
	// Its first paragraph says what the catalogue is; thanks and notices follow it.
	$lead = 1 === preg_match( '#<p\b[^>]*>(.*?)</p>#is', $intro_html, $paragraph ) ? iarf_lms_plain_text( $paragraph[1] ) : '';
	$fallback = __( 'Explore courses, webinars, discussion series, and event recordings.', 'iarf-network' );
	return array(
		'title'       => '' !== $title ? $title : __( 'E-Learning Platform', 'iarf-network' ),
		'intro'       => '' !== $intro ? $intro : $fallback,
		'description' => iarf_lms_excerpt( $lead ?: ( $intro ?: $fallback ), 170 ),
	);
}

function iarf_lms_excerpt( string $text, int $limit ): string {
	return mb_strlen( $text ) > $limit ? rtrim( mb_substr( $text, 0, $limit - 1 ) ) . '…' : $text;
}

function iarf_lms_plain_text( $html ): string {
	$text = html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
}

/**
 * Crawler- and no-script-readable course catalogue inside the React mount.
 *
 * @return string
 */
function iarf_lms_render_public_catalogue_ssr() {
    $courses = iarf_lms_get_public_courses_for_seo();
    $partner_learning = iarf_lms_get_partner_learning_for_seo();
    $groups = array( 'current' => array(), 'self_paced' => array(), 'past' => array() );
    $overrides = class_exists( 'IARF_LMS_Catalogue_Presentation' ) ? IARF_LMS_Catalogue_Presentation::overrides() : array();
    foreach ( $courses as $course ) {
        $group = class_exists( 'IARF_LMS_Catalogue_Presentation' )
            ? IARF_LMS_Catalogue_Presentation::group( $course, null, $overrides[ (int) $course->id ] ?? 'auto' )
            : ( ! empty( $course->is_completed ) ? 'past' : 'current' );
        // Self-paced courses have their own shelf, as in the app, unless an editor placed them.
        if ( 'past' === $group && 'self-paced' === ( $course->type ?? '' ) && 'past' !== ( $overrides[ (int) $course->id ] ?? 'auto' ) ) $group = 'self_paced';
        $groups[ $group ][] = $course;
    }
    usort( $groups['past'], static function ( $a, $b ) {
        return strcmp( (string) ( $b->last_session_date ?? $b->first_session_date ?? $b->created_at ?? '' ), (string) ( $a->last_session_date ?? $a->first_session_date ?? $a->created_at ?? '' ) );
    } );
    if ( class_exists( 'IARF_LMS_Catalogue_Presentation' ) ) $groups['current'] = IARF_LMS_Catalogue_Presentation::sort_running( $groups['current'] );
    if ( ! empty( $partner_learning['enabled'] ) ) $groups['current'][] = null;
    ob_start();
    ?>
    <?php $catalogue_text = iarf_lms_catalogue_text(); ?>
    <section class="iarf-lms-ssr-catalogue" aria-labelledby="iarf-lms-ssr-title" style="max-width:1100px;margin:0 auto;padding:24px;">
        <h1 id="iarf-lms-ssr-title"><?php echo esc_html( $catalogue_text['title'] ); ?></h1>
        <p><?php echo esc_html( $catalogue_text['intro'] ); ?></p>
        <?php foreach ( $groups as $group => $rows ) : ?>
            <?php if ( ! $rows ) continue; ?>
            <section aria-labelledby="iarf-lms-ssr-<?php echo esc_attr( $group ); ?>" style="margin-top:32px;">
                <h2 style="font-size:2rem;font-weight:300;margin:0 0 36px;" id="iarf-lms-ssr-<?php echo esc_attr( $group ); ?>"><?php echo esc_html( 'current' === $group ? __( 'Running Series', 'iarf-network' ) : ( 'self_paced' === $group ? __( 'At your own pace', 'iarf-network' ) : __( 'Past courses and webinars', 'iarf-network' ) ) ); ?></h2>
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr));gap:20px;">
                    <?php foreach ( $rows as $course ) : ?>
                        <?php if ( null === $course ) : ?>
                            <article class="iarf-lms-ssr-partner-learning" style="border:1px solid #bae6fd;border-radius:12px;padding:22px;background:#f0f9ff;">
                                <p><?php esc_html_e( 'Partner learning', 'iarf-network' ); ?></p>
                                <h3 id="partner-learning-heading"><?php esc_html_e( 'Learn with our partners', 'iarf-network' ); ?></h3>
                                <p><?php esc_html_e( 'Explore selected courses and learning opportunities delivered by our partner institutions.', 'iarf-network' ); ?></p>
                                <a href="<?php echo esc_url( $partner_learning['library_url'] ); ?>"><?php esc_html_e( 'Browse partner resources in the Library', 'iarf-network' ); ?></a>
                            </article>
                        <?php else : ?>
                            <article style="border:1px solid #d9e1e8;border-radius:12px;overflow:hidden;background:#fff;">
                                <?php
                                $card_image_url = (string) ( $course->catalogue_image_url ?? $course->image_url ?? '' );
                                if ( '' === $card_image_url ) $card_image_url = (string) ( $course->image_url ?? '' );
                                $card_position = $course->catalogue_image_position ?? $course->image_position ?? [ 'x' => 50, 'y' => 50 ];
                                ?>
                                <?php if ( '' !== $card_image_url ) : ?>
                                    <img src="<?php echo esc_url( $card_image_url ); ?>" alt="" loading="lazy" style="display:block;width:100%;aspect-ratio:16/9;object-fit:cover;object-position:<?php echo esc_attr( (float) ( $card_position['x'] ?? 50 ) . '% ' . (float) ( $card_position['y'] ?? 50 ) . '%' ); ?>;">
                                <?php endif; ?>
                                <div style="padding:18px;">
                                    <h3 style="font-size:1.25rem;margin:0 0 8px;"><a href="<?php echo esc_url( iarf_lms_catalogue_course_url( $course, true ) ); ?>"><?php echo esc_html( $course->title ); ?></a></h3>
                                    <p><?php echo esc_html( iarf_lms_seo_description( $course ) ); ?></p>
                                </div>
                            </article>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>
        <?php if ( ! $groups['current'] && ! $groups['past'] ) : ?>
            <p><?php esc_html_e( 'No learning opportunities are available at present.', 'iarf-network' ); ?></p>
        <?php endif; ?>
    </section>
    <?php
    return ob_get_clean();
}

/**
 * Whether the request is the registration page, bare or under an accepted language prefix.
 *
 * @return bool
 */
function iarf_network_is_register_route(): bool {
	if ( function_exists( 'iarf_network_is_prefixed_not_found' ) && iarf_network_is_prefixed_not_found() ) {
		return false;
	}
	$request_path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH );
	if ( function_exists( 'iarf_network_bare_request_path' ) ) {
		$request_path = iarf_network_bare_request_path( $request_path );
	}
	return untrailingslashit( $request_path ) === untrailingslashit( (string) wp_parse_url( home_url( '/register/' ), PHP_URL_PATH ) );
}

/**
 * The registration page's canonical and language versions.
 *
 * Each launched language has its own registration page, listed beside the
 * English one, so the theme's language control links them and a visitor's saved
 * language moves them to the page in it. Indexing is left as the page had it.
 *
 * @param array<string,mixed> $document Theme document.
 * @return array<string,mixed>
 */
function iarf_network_build_register_seo_document( array $document ): array {
	// A signed-in member is sent to the bare page and has no use for the other versions; listing them would let the saved-language forwarder send them back.
	if ( is_user_logged_in() ) {
		return $document;
	}
	$urls = function_exists( 'iarf_network_prefixed_register_urls' ) ? iarf_network_prefixed_register_urls() : array();
	if ( array() === $urls ) {
		return $document;
	}
	$bare      = home_url( '/register/' );
	$language  = function_exists( 'iarf_network_content_language' ) ? iarf_network_content_language() : null;
	$document['canonical'] = null !== $language && isset( $urls[ $language ] ) ? $urls[ $language ] : $bare;
	return iarf_lms_apply_catalogue_languages( $document, $urls, $language, $bare );
}

/**
 * Enrich the theme-owned document for a public LMS course.
 *
 * @param array<string,mixed> $document Theme document.
 * @return array<string,mixed>
 */
function iarf_lms_filter_seo_document( $document ) {
	$course = iarf_get_current_public_course_for_seo();
	if ( ! $course ) {
		return iarf_lms_filter_non_course_seo_document( $document );
	}

	return iarf_lms_build_course_seo_document( $document, $course );
}

/**
 * The document of a request that is not a public course: the catalogue, the
 * registration page, or another Network page, which stays out of the index.
 *
 * @param mixed $document Theme document.
 * @return mixed
 */
function iarf_lms_filter_non_course_seo_document( $document ) {
	if ( iarf_lms_is_public_catalogue_route() ) {
		return iarf_lms_build_catalogue_seo_document( $document, ! is_user_logged_in() );
	}
	if ( is_array( $document ) && iarf_network_is_register_route() ) {
		return iarf_network_build_register_seo_document( $document );
	}

	$request_path = wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH );
	if ( function_exists( 'iarf_network_bare_request_path' ) ) {
		// A prefixed Network page that is served (the Google sign-up) stays out of the index like its bare page.
		$request_path = iarf_network_bare_request_path( (string) $request_path );
	}
	$network_path = wp_parse_url( home_url( '/network/' ), PHP_URL_PATH );
	if ( 0 === strpos( trailingslashit( (string) $request_path ), trailingslashit( (string) $network_path ) ) ) {
		$document['robots']['noindex'] = true;
		$document['canonical'] = '';
	}
	return $document;
}

/**
 * Build the public catalogue document, bare or language-prefixed.
 *
 * @param array<string,mixed> $document Base document model.
 * @return array<string,mixed>
 */
/**
 * The catalogue's search document. The course list and the language alternates
 * come from the public courses, which only visitors and crawlers need: a
 * signed-in member's document keeps the words and links and carries no course list.
 *
 * @param array $document      Theme document.
 * @param bool  $with_courses  False for a signed-in viewer.
 * @return array
 */
function iarf_lms_build_catalogue_seo_document( array $document, bool $with_courses = true ): array {
	$courses   = $with_courses ? iarf_lms_get_public_courses_for_seo() : array();
	$partner_learning = iarf_lms_get_partner_learning_for_seo();
	$catalogue_urls   = function_exists( 'iarf_network_prefixed_catalogue_urls' ) ? iarf_network_prefixed_catalogue_urls() : array();
	$prefix_language  = function_exists( 'iarf_network_content_language' ) ? iarf_network_content_language() : null;
	$canonical        = null !== $prefix_language && isset( $catalogue_urls[ $prefix_language ] )
		? $catalogue_urls[ $prefix_language ]
		: home_url( '/network/courses/' );
	$equivalent_urls  = $with_courses ? iarf_lms_equivalent_catalogue_urls() : array();
	// A prefixed catalogue without a course in its language is served but is
	// not an equivalent: it keeps its own entry for the theme's language
	// control and is not indexed.
	$empty_prefixed   = $with_courses && null !== $prefix_language && isset( $catalogue_urls[ $prefix_language ] ) && ! isset( $equivalent_urls[ $prefix_language ] );
	$language_urls    = $empty_prefixed
		? array_intersect_key( $catalogue_urls, $equivalent_urls + array( $prefix_language => true ) )
		: $equivalent_urls;
	$catalogue_text = iarf_lms_catalogue_text();
	$title     = $catalogue_text['title'];
	$description = $catalogue_text['description'];
	$list = array();
	foreach ( $courses as $position => $catalogue_course ) {
		$list[] = array(
			'@type'    => 'ListItem',
			'position' => $position + 1,
			'name'     => $catalogue_course->title,
			'url'      => iarf_lms_catalogue_course_url( $catalogue_course ),
		);
	}
	if ( ! empty( $partner_learning['enabled'] ) ) {
		$description .= ' ' . __( 'The catalogue also includes selected learning delivered by partner organisations.', 'iarf-network' );
	}
	$base_schema = isset( $document['schema'] ) && is_array( $document['schema'] ) ? $document['schema'] : array();
	$base_schema = array_values( array_filter( $base_schema, static function ( $node ) {
		return ! isset( $node['@type'] ) || ! in_array( $node['@type'], array( 'WebPage', 'BreadcrumbList' ), true );
	} ) );
	$document['title']          = $title;
	$document['document_title'] = $title . ' – ' . get_bloginfo( 'name' );
	$document['description']    = $description;
	$document['canonical']      = $canonical;
	$document['type']           = 'website';
	$catalogue_filter_keys = array( 'lang', 's', 'search', 'type', 'order', 'page' );
	$document['robots']['noindex'] = $empty_prefixed || (bool) array_intersect(
		$catalogue_filter_keys,
		array_keys( wp_unslash( $_GET ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	);
	$catalogue_schema = array(
		'@type'       => 'CollectionPage',
		'@id'         => trailingslashit( $canonical ) . '#webpage',
		'url'         => $canonical,
		'name'        => $title,
		'description' => $description,
		'mainEntity'  => array( '@id' => trailingslashit( $canonical ) . '#courses' ),
		'isPartOf'    => array( '@id' => trailingslashit( home_url( '/' ) ) . '#website' ),
	);
	$catalogue_lists = array(
		array(
			'@type'           => 'ItemList',
			'@id'             => trailingslashit( $canonical ) . '#courses',
			'name'            => $title,
			'numberOfItems'   => count( $list ),
			'itemListElement' => $list,
		),
	);
	$document['schema'] = $with_courses
		? array_merge( $base_schema, array( $catalogue_schema ), $catalogue_lists )
		: $base_schema;
	return iarf_lms_apply_catalogue_languages( $document, $language_urls, $prefix_language );
}

/**
 * Add the catalogue's language versions to its document.
 *
 * The bare catalogue and each prefixed one list English (the bare
 * catalogue), each language with a translated course, then x-default. They
 * stay on a noindex variant too, because the theme's language control builds
 * its links from them; the head printer omits them there.
 *
 * @param array<string,mixed>  $document        Catalogue document.
 * @param array<string,string> $catalogue_urls  Language => prefixed catalogue URL to list.
 * @param string|null          $prefix_language Accepted prefix language, if any.
 * @param string               $source_url      The English page the versions are of; the bare catalogue when empty
 *                                              (the registration page passes its own).
 * @return array<string,mixed>
 */
function iarf_lms_apply_catalogue_languages( array $document, array $catalogue_urls, ?string $prefix_language, string $source_url = '' ): array {
	if ( array() === $catalogue_urls ) {
		return $document;
	}
	try {
		$alternates = IARF_Public_Equivalents_V1::alternates( iarf_network_source_language(), '' !== $source_url ? $source_url : home_url( '/network/courses/' ), $catalogue_urls );
	} catch ( InvalidArgumentException $exception ) {
		$alternates = array();
	}
	if ( array() !== $alternates ) {
		$document['alternates'] = $alternates;
	}
	if ( null === $prefix_language || ! isset( $catalogue_urls[ $prefix_language ] ) ) {
		return $document;
	}
	$og_locale = static function ( string $language ): string {
		try {
			$meta = IARF_Public_Equivalents_V1::language_meta( $language );
		} catch ( InvalidArgumentException $exception ) {
			return '';
		}
		return is_string( $meta['og_locale'] ?? null ) ? $meta['og_locale'] : '';
	};
	$page_locale = $og_locale( $prefix_language );
	if ( '' === $page_locale ) {
		return $document;
	}
	$document['og_locale'] = $page_locale;
	$og_alternates         = array();
	foreach ( array_merge( array( iarf_network_source_language() ), array_keys( $catalogue_urls ) ) as $language ) {
		$locale = $og_locale( (string) $language );
		if ( '' !== $locale && $locale !== $page_locale && ! in_array( $locale, $og_alternates, true ) ) {
			$og_alternates[] = $locale;
		}
	}
	if ( array() !== $og_alternates ) {
		$document['og_locale_alternates'] = $og_alternates;
	}
	return $document;
}

/**
 * A course's sessions and their time slots, from the public read. A slot without a picture of its
 * own has its session's.
 *
 * @param object $course Course from the public read.
 * @return object[]
 */
function iarf_lms_seo_sessions( $course ): array {
	$sessions = array();
	foreach ( (array) ( $course->syllabus ?? array() ) as $unit ) {
		$sessions[] = $unit;
		foreach ( (array) ( $unit->occurrences ?? array() ) as $slot ) {
			if ( empty( $slot->image_url ) ) {
				$slot = clone $slot;
				foreach ( array( 'image_url', 'image_width', 'image_height', 'image_alt' ) as $field ) {
					$slot->$field = $unit->$field ?? null;
				}
			}
			$sessions[] = $slot;
		}
	}
	return $sessions;
}

/**
 * The dated sessions of a public course, in order. A session with time slots lists those slots, any other
 * session lists itself, and a session without a date is left out.
 *
 * Only the title and the start leave this function: nothing else of a session is printed without JavaScript.
 *
 * @param object $course Course from the public read.
 * @return array<int,array{title:string,start:string}> Start as the UTC database time.
 */
function iarf_lms_seo_session_list( $course ): array {
	$list = array();
	foreach ( (array) ( $course->syllabus ?? array() ) as $unit ) {
		$slots = array_filter( (array) ( $unit->occurrences ?? array() ), static fn( $slot ) => ! empty( $slot->start_date ) );
		foreach ( $slots ?: array( $unit ) as $row ) {
			if ( empty( $row->start_date ) ) {
				continue;
			}
			$list[] = array(
				'title' => (string) ( ( $row->title ?? '' ) ?: ( $unit->title ?? '' ) ),
				'start' => (string) $row->start_date,
			);
		}
	}
	return $list;
}

/**
 * The course page as a reader without JavaScript sees it: the title, the cover, the full description, who
 * teaches the course and when it meets.
 *
 * @param object $course Course from the public read.
 * @return string
 */
function iarf_lms_course_article_html( $course ): string {
	$title          = esc_html( (string) $course->title );
	$catalog_url    = esc_url( function_exists( 'iarf_network_catalogue_url' ) ? iarf_network_catalogue_url() : home_url( '/network/courses/' ) );
	$back_label     = esc_html__( 'Back to E-Learning Platform', 'iarf-network' );
	$overview_label = esc_html__( 'Overview', 'iarf-network' );
	$image_html     = ! empty( $course->image_url )
		? "<img class='iarf-ssr-preview__cover' src='" . esc_url( $course->image_url ) . "' alt='' decoding='async' fetchpriority='high' />"
		: '';

	$teachers = '';
	foreach ( iarf_lms_seo_contributors( $course ) as $teacher ) {
		$name = (string) ( $teacher['name'] ?? '' );
		if ( '' === $name ) {
			continue;
		}
		$teachers .= '<li>' . ( empty( $teacher['url'] ) ? esc_html( $name ) : "<a href='" . esc_url( $teacher['url'] ) . "'>" . esc_html( $name ) . '</a>' ) . '</li>';
	}

	try {
		$zone = new DateTimeZone( (string) ( $course->timezone ?? '' ) ?: 'UTC' );
	} catch ( Exception $error ) {
		$zone = new DateTimeZone( 'UTC' );
	}
	$sessions = '';
	foreach ( iarf_lms_seo_session_list( $course ) as $session ) {
		$stamp = strtotime( $session['start'] . ' UTC' );
		if ( false === $stamp ) {
			continue;
		}
		$sessions .= '<li><time datetime="' . esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $stamp ) ) . '">' . esc_html( wp_date( 'j F Y, H:i', $stamp, $zone ) ) . '</time> ' . esc_html( $session['title'] ) . '</li>';
	}

	$teachers_html = '' === $teachers ? '' : '<section><h2>' . esc_html__( 'Who teaches it', 'iarf-network' ) . "</h2><ul>{$teachers}</ul></section>";
	$sessions_html = '' === $sessions ? '' : '<section><h2>' . esc_html__( 'When it meets', 'iarf-network' ) . "</h2><ul>{$sessions}</ul></section>";
	return "
		<div class='iarf-app-frame iarf-public-course-ssr-frame'>
			<article class='iarf-course-view-shell iarf-ssr-preview' data-iarf-loading-source='server-preview' aria-labelledby='iarf-ssr-course-title'>
				<header class='iarf-ssr-preview__header'>
					<a class='iarf-ssr-preview__back' href='{$catalog_url}'>&larr; {$back_label}</a>
					<h1 id='iarf-ssr-course-title'>{$title}</h1>
				</header>
				<div class='iarf-ssr-preview__body'>
					{$image_html}
					<h2>{$overview_label}</h2>
					<p>" . esc_html( iarf_lms_seo_description( $course, null ) ) . "</p>
					{$teachers_html}
					{$sessions_html}
				</div>
			</article>
		</div>
	";
}

/**
 * What an anonymous visitor gets for a course address that answers nothing. A missing course and a private one
 * get the same page, so it does not say which of the two it is.
 *
 * @param string $catalogue_url Catalogue address.
 * @param string $login_url     Sign-in address.
 * @return string
 */
function iarf_lms_course_not_found_html( string $catalogue_url, string $login_url ): string {
	return "
		<div class='iarf-app-frame iarf-public-course-ssr-frame'>
			<article class='iarf-course-view-shell iarf-ssr-preview iarf-course-not-found'>
				<header class='iarf-ssr-preview__header'>
					<h1>" . esc_html__( 'Course not found', 'iarf-network' ) . "</h1>
				</header>
				<div class='iarf-ssr-preview__body'>
					<p>" . esc_html__( 'No course that is open to everyone has this address. If you have been given access to one, sign in and open the link again.', 'iarf-network' ) . "</p>
					<p><a href='" . esc_url( $catalogue_url ) . "'>" . esc_html__( 'Browse the courses', 'iarf-network' ) . "</a> &middot; <a href='" . esc_url( $login_url ) . "'>" . esc_html__( 'Sign in', 'iarf-network' ) . "</a></p>
				</div>
			</article>
		</div>
	";
}

/**
 * Whether an anonymous visitor's course address answers 404: no public course answers to it, or the session its
 * address names does not exist. Other pages of a course are not judged here.
 *
 * @param object|null $course Public course for this address, or null.
 * @param string      $path   Request path as sent.
 * @return bool
 */
function iarf_lms_course_address_is_missing( $course, string $path ): bool {
	if ( ! preg_match( '#/courses/([^/?\#]+)(/.*)?$#', $path, $match ) ) {
		return false;
	}
	if ( ! $course ) {
		return 'create' !== $match[1];
	}
	$rest = ltrim( (string) ( $match[2] ?? '' ), '/' );
	if ( ! str_starts_with( $rest, 'content/' ) ) {
		return false;
	}
	$slug = rawurldecode( explode( '/', substr( $rest, strlen( 'content/' ) ) )[0] );
	// The course's own materials have a page beside the sessions, and older links name a session by its number.
	if ( in_array( $slug, array( '', 'materials', 'globals' ), true ) ) {
		return false;
	}
	foreach ( iarf_lms_seo_sessions( $course ) as $session ) {
		if ( (string) ( $session->id ?? '' ) === $slug || 0 === strcasecmp( rawurldecode( (string) ( $session->slug ?? '' ) ), $slug ) ) {
			return false;
		}
	}
	return true;
}

/**
 * The session this address opens (`…/content/<session>/`, under a language prefix or not).
 *
 * @param object $course Course from the public read.
 * @return object|null Null on every other page of the course.
 */
function iarf_lms_seo_page_session( $course ) {
	$path = (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ), PHP_URL_PATH );
	if ( ! preg_match( '#/content/([^/]+)/?$#', $path, $match ) ) {
		return null;
	}
	foreach ( iarf_lms_seo_sessions( $course ) as $session ) {
		$slug = rawurldecode( (string) ( $session->slug ?? '' ) );
		if ( '' !== $slug && 0 === strcasecmp( $slug, rawurldecode( $match[1] ) ) ) {
			return $session;
		}
	}
	return null;
}

/**
 * The picture social sites show for a course page: the session's on its own page, elsewhere that
 * of the session on now or next.
 *
 * @param object      $course  Course from the public read.
 * @param object|null $session The session this address opens.
 * @return array<string,mixed> Empty when that session has none: the course cover then stands.
 */
function iarf_lms_seo_session_image( $course, $session ): array {
	if ( ! $session ) {
		$next    = IARF_LMS_Course_Cover_Service::select_session( iarf_lms_seo_sessions( $course ), time() );
		$session = (object) $next['session'];
	}
	$url = (string) ( $session->image_url ?? '' );
	// A signed address expires, and a social site keeps the first picture it finds.
	if ( '' === $url || preg_match( '/[?&](?:signature|expires|viewer)=/', $url ) ) {
		return array();
	}
	return array_filter(
		array(
			'url'    => esc_url_raw( $url ),
			'alt'    => sanitize_text_field( (string) ( $session->image_alt ?? '' ) ?: (string) ( $session->title ?? '' ) ),
			'width'  => absint( $session->image_width ?? 0 ),
			'height' => absint( $session->image_height ?? 0 ),
		)
	);
}

/**
 * The title of a course page: the session before the course on the session's own page.
 *
 * @param object      $course  Course from the public read.
 * @param object|null $session The session this address opens.
 * @return string
 */
function iarf_lms_seo_page_title( $course, $session ): string {
	$parts = array( $session->title ?? '', $course->title ?? '' );
	return implode( ' – ', array_unique( array_filter( array_map( 'sanitize_text_field', $parts ) ) ) );
}

/**
 * Build the complete public course document from any base document.
 *
 * The theme path and the neutral fallback share this builder, so canonical,
 * robots, alternates, Open Graph locale and schema stay identical.
 *
 * @param array<string,mixed> $document Base document model.
 * @param object              $course   Published, possibly localized course.
 * @return array<string,mixed>
 */
function iarf_lms_build_course_seo_document( array $document, $course ): array {
	if ( ! isset( $document['robots'] ) || ! is_array( $document['robots'] ) ) {
		$document['robots'] = array();
	}
	$site_name   = get_bloginfo( 'name' );
	$title       = sanitize_text_field( $course->title );
	$description = iarf_lms_seo_description( $course );
	$normalize   = static function ( $language ): string {
		if ( class_exists( 'IARF_LMS_Localization_Service' ) ) {
			return IARF_LMS_Localization_Service::normalize_language( $language );
		}
		return is_scalar( $language ) ? sanitize_text_field( (string) $language ) : '';
	};
	$source_language   = $normalize( $course->source_language ?? '' );
	$resolved_language = $normalize( $course->resolved_language ?? $source_language );
	$prefix_language   = function_exists( 'iarf_network_content_language' ) ? iarf_network_content_language() : null;
	$prefixed_overview = function_exists( 'iarf_network_prefixed_overview_request' )
		? null !== iarf_network_prefixed_overview_request()
		: true;
	// A prefixed learner tab or session page: noindex, its own canonical, and
	// alternates for the same page in each language so the language control
	// keeps the reader where they are.
	$learner_request   = function_exists( 'iarf_network_prefixed_learner_request' ) ? iarf_network_prefixed_learner_request() : null;
	$prefixed_learner  = null !== $prefix_language && null !== $learner_request && $prefix_language === $learner_request['language'];
	$learner_rest      = $prefixed_learner ? $learner_request['rest'] . '/' : '';
	$prefixed          = null !== $prefix_language && ( $prefixed_overview || $prefixed_learner );
	$equivalents       = function_exists( 'iarf_network_course_equivalents' ) ? iarf_network_course_equivalents( $course ) : array();
	$bare_url          = function_exists( 'iarf_network_course_bare_url' ) ? iarf_network_course_bare_url( $course ) : '';
	if ( '' === $bare_url ) {
		$bare_url = home_url( strtok( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), '?' ) );
	}
	$has_equivalent = $prefixed && isset( $equivalents[ $prefix_language ] );

	if ( is_404() ) {
		// A missing equivalent is a real 404; it must not inherit a course
		// canonical just because the URL names one.
		$document['robots']['noindex'] = true;
		$document['canonical']         = '';
		unset( $document['alternates'], $document['og_locale'], $document['og_locale_alternates'] );
		return $document;
	}

	$course_url    = $has_equivalent ? (string) $equivalents[ $prefix_language ] : $bare_url;
	$canonical     = $has_equivalent ? trailingslashit( $course_url ) . $learner_rest : $bare_url;
	$session       = iarf_lms_seo_page_session( $course );
	if ( $session && ! $has_equivalent ) {
		$canonical = trailingslashit( $bare_url ) . 'content/' . rawurlencode( rawurldecode( $session->slug ) ) . '/';
	}
	$page_language = $has_equivalent ? (string) $prefix_language : ( $resolved_language ?: $source_language );
	$language_meta = static function ( string $language ): ?array {
		if ( '' === $language || ! function_exists( 'iarf_network_equivalents_helper_ready' ) || ! iarf_network_equivalents_helper_ready() ) {
			return null;
		}
		try {
			return IARF_Public_Equivalents_V1::language_meta( $language );
		} catch ( InvalidArgumentException $exception ) {
			return null;
		}
	};

	$image_url   = ! empty( $course->image_url ) ? esc_url_raw( $course->image_url ) : get_site_icon_url( 512 );
	$image       = array_filter(
		array(
			'url'    => $image_url,
			'alt'    => $title,
			// Without its size X shows a small card.
			'width'  => absint( $course->image_width ?? 0 ),
			'height' => absint( $course->image_height ?? 0 ),
		)
	);
	$attachment_id = $image_url ? attachment_url_to_postid( $image_url ) : 0;
	if ( $attachment_id && function_exists( 'iarf_theme_seo_attachment_image' ) ) {
		$image = iarf_theme_seo_attachment_image( $attachment_id, $title, 'iarf_theme_social_card' );
	}
	$image = iarf_lms_seo_session_image( $course, $session ) ?: $image;

	$published = ! empty( $course->created_at ) ? mysql2date( DATE_W3C, get_date_from_gmt( $course->created_at ), false ) : '';
	$modified  = ! empty( $course->updated_at ) ? mysql2date( DATE_W3C, get_date_from_gmt( $course->updated_at ), false ) : $published;
	// A learner sub-route is a page of its own about the course; the Course
	// entity and its main page stay the overview.
	$canonical_id = trailingslashit( $canonical );
	$course_id    = trailingslashit( $course_url );
	$provider_id  = trailingslashit( home_url( '/' ) ) . '#organization';
	$webpage_id   = $canonical_id . '#webpage';
	$course_schema = array_filter(
		array(
			'@type'            => 'Course',
			'@id'              => $course_id . '#course',
			'name'             => $title,
			'description'      => $description,
			'url'              => $course_url,
			'mainEntityOfPage' => array( '@id' => $course_id . '#webpage' ),
			'provider'         => array(
				'@type' => 'Organization',
				'@id'   => $provider_id,
				'name'  => $site_name,
				'url'   => home_url( '/' ),
			),
			'image'            => $image_url ?: null,
			'dateCreated'      => $published,
			'dateModified'     => $modified,
			'instructor'       => iarf_lms_seo_contributors( $course ),
			'inLanguage'       => $page_language ?: null,
		)
	);
	$breadcrumb = array(
		'@type'           => 'BreadcrumbList',
		'@id'             => $canonical_id . '#breadcrumb',
		'itemListElement' => array(
			array(
				'@type'    => 'ListItem',
				'position' => 1,
				'name'     => $site_name,
				'item'     => home_url( '/' ),
			),
			array(
				'@type'    => 'ListItem',
				'position' => 2,
				'name'     => iarf_lms_catalogue_text()['title'],
				'item'     => function_exists( 'iarf_network_catalogue_url' ) ? iarf_network_catalogue_url() : home_url( '/network/courses/' ),
			),
			array(
				'@type'    => 'ListItem',
				'position' => 3,
				'name'     => $title,
				'item'     => $course_url,
			),
		),
	);

	$page_title                 = iarf_lms_seo_page_title( $course, $session );
	$document['title']          = $page_title;
	$document['document_title'] = $page_title . ' – ' . $site_name;
	$document['description']    = $description;
	$document['canonical']      = $canonical;
	$document['type']           = 'article';
	$document['image']          = $image;
	$document['published']      = $published;
	$document['modified']       = $modified;

	$base_noindex       = ! empty( $document['robots']['noindex'] );
	$variant_alternates = false;
	$noindex            = $base_noindex;
	if ( $prefixed ) {
		// A course that is not translated into the prefix language is served for its readers, not for
		// search: the bare page is its canonical, and there is no equivalent to name.
		$noindex            = $noindex || $prefixed_learner || ! $has_equivalent;
		$variant_alternates = $prefixed_learner && $has_equivalent && ! $base_noindex;
	} else {
		$noindex = $noindex || ! iarf_lms_is_course_overview_route( $course );
		if ( isset( $_GET['lang'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$requested = $normalize( sanitize_text_field( wp_unslash( $_GET['lang'] ) ) );
			if ( '' !== $requested && ! iarf_lms_same_language( $requested, $source_language ) ) {
				$noindex            = true;
				$variant_alternates = ! $base_noindex && iarf_lms_is_course_overview_route( $course );
			}
			if ( ! empty( $course->fallback_used ) ) {
				$noindex = true;
			}
		}
	}
	$document['robots']['noindex'] = $noindex;

	$alternates = array();
	if ( ( ! $noindex || $variant_alternates ) && array() !== $equivalents && function_exists( 'iarf_network_equivalents_helper_ready' ) && iarf_network_equivalents_helper_ready() ) {
		try {
			$alternates = $prefixed_learner
				? IARF_Public_Equivalents_V1::alternates(
					$source_language ?: iarf_network_source_language(),
					trailingslashit( $bare_url ) . $learner_rest,
					array_map(
						static function ( $url ) use ( $learner_rest ) {
							return trailingslashit( (string) $url ) . $learner_rest;
						},
						$equivalents
					)
				)
				: IARF_Public_Equivalents_V1::alternates( $source_language ?: iarf_network_source_language(), $bare_url, $equivalents );
		} catch ( InvalidArgumentException $exception ) {
			$alternates = array();
		}
	}
	if ( array() === $alternates ) {
		unset( $document['alternates'] );
	} else {
		$document['alternates'] = $alternates;
	}

	if ( $has_equivalent ) {
		$page_meta = $language_meta( (string) $prefix_language );
		if ( is_array( $page_meta ) && is_string( $page_meta['og_locale'] ?? null ) && '' !== $page_meta['og_locale'] ) {
			$document['og_locale'] = $page_meta['og_locale'];
			$og_alternates = array();
			$source_meta   = $language_meta( $source_language );
			if ( is_array( $source_meta ) && is_string( $source_meta['og_locale'] ?? null ) && '' !== $source_meta['og_locale'] ) {
				$og_alternates[] = $source_meta['og_locale'];
			}
			foreach ( $equivalents as $equivalent_language => $equivalent_url ) {
				if ( $equivalent_language === $prefix_language ) {
					continue;
				}
				$equivalent_meta = $language_meta( (string) $equivalent_language );
				if ( is_array( $equivalent_meta ) && is_string( $equivalent_meta['og_locale'] ?? null ) && '' !== $equivalent_meta['og_locale'] && ! in_array( $equivalent_meta['og_locale'], $og_alternates, true ) ) {
					$og_alternates[] = $equivalent_meta['og_locale'];
				}
			}
			if ( $og_alternates ) {
				$document['og_locale_alternates'] = $og_alternates;
			}
		}
	} else {
		$source_meta = $language_meta( $source_language );
		if ( is_array( $source_meta ) && is_string( $source_meta['og_locale'] ?? null ) && '' !== $source_meta['og_locale'] ) {
			$document['og_locale'] = $source_meta['og_locale'];
		}
	}

	$base_schema = isset( $document['schema'] ) && is_array( $document['schema'] ) ? $document['schema'] : array();
	$webpage = array(
		'@type'       => 'WebPage',
		'@id'         => $webpage_id,
		'url'         => $canonical,
		'name'        => $title,
		'description' => $description,
		'mainEntity'  => array( '@id' => $course_id . '#course' ),
		'isPartOf'    => array( '@id' => trailingslashit( home_url( '/' ) ) . '#website' ),
	);
	if ( '' !== $page_language ) {
		$webpage['inLanguage'] = $page_language;
	}
	// The theme's primary image is the site card. The page's picture is the course's own cover, so it replaces that node.
	$primary_image_id = $canonical . '#primaryimage';
	$image_node       = array();
	if ( ! empty( $document['image']['url'] ) ) {
		$image_node                    = array_filter(
			array(
				'@type'   => 'ImageObject',
				'@id'     => $primary_image_id,
				'url'     => $document['image']['url'],
				'width'   => $document['image']['width'] ?? null,
				'height'  => $document['image']['height'] ?? null,
				'caption' => $document['image']['alt'] ?? null,
			)
		);
		$webpage['primaryImageOfPage'] = array( '@id' => $primary_image_id );
	}
	$document['schema']         = array_merge(
		array_values(
			array_filter(
				$base_schema,
				static function ( $node ) {
					if ( str_ends_with( (string) ( $node['@id'] ?? '' ), '#primaryimage' ) ) {
						return false;
					}
					return ! isset( $node['@type'] ) || ! in_array( $node['@type'], array( 'WebPage', 'BreadcrumbList' ), true );
				}
			)
		),
		$image_node ? array( $image_node ) : array(),
		array(
			$webpage,
			$course_schema,
			$breadcrumb,
		)
	);

	return $document;
}

if ( ! function_exists( 'iarf_lms_same_language' ) ) {
	/**
	 * Whether two language tags share one primary subtag.
	 *
	 * @param mixed $left  Language tag.
	 * @param mixed $right Language tag.
	 * @return bool
	 */
	function iarf_lms_same_language( $left, $right ): bool {
		$primary = static function ( $language ): string {
			$parts = explode( '-', strtolower( trim( (string) $language ) ) );
			return $parts[0] ?? '';
		};
		$left  = $primary( $left );
		$right = $primary( $right );
		return '' !== $left && $left === $right;
	}
}
add_filter( 'iarf_theme_seo_document', 'iarf_lms_filter_seo_document', 30 );

/**
 * Link the course catalogue in every launched language for the theme's
 * language control.
 *
 * Its interface is translated under each prefix, but a prefixed catalogue
 * with no course in its language is not an equivalent and so not an
 * hreflang alternate of the bare one; this link lets a visitor reach it.
 *
 * @param mixed $links Primary language tag => URL.
 * @return mixed
 */
function iarf_lms_catalogue_language_links( $links ) {
	if ( ! is_array( $links ) || ! iarf_lms_is_public_catalogue_route() || ! function_exists( 'iarf_network_prefixed_catalogue_urls' ) ) {
		return $links;
	}
	$urls = iarf_network_prefixed_catalogue_urls();
	if ( array() === $urls ) {
		return $links;
	}
	return $links + array( iarf_network_source_language() => home_url( '/network/courses/' ) ) + $urls;
}
add_filter( 'iarf_theme_language_links', 'iarf_lms_catalogue_language_links' );

if ( class_exists( 'WP_Sitemaps_Provider' ) ) {
	class IARF_LMS_Sitemap_Provider extends WP_Sitemaps_Provider {
		public function __construct() {
			$this->name = 'courses';
		}

		public function get_object_subtypes() {
			$subtypes = array(
				'' => (object) array( 'name' => $this->name ),
			);
			$languages = function_exists( 'iarf_network_public_content_languages' )
				? iarf_network_public_content_languages()
				: array();
			if ( array() !== $languages ) {
				$subtypes['course-translations'] = (object) array( 'name' => 'course-translations' );
			}
			return $subtypes;
		}

		public function get_url_list( $page_num, $object_subtype = '' ) {
			if ( 'course-translations' === $object_subtype ) {
				$languages = function_exists( 'iarf_network_public_content_languages' )
					? iarf_network_public_content_languages()
					: array();
				if ( array() === $languages || ! function_exists( 'iarf_network_course_equivalents' ) ) {
					return array();
				}
				$translated = array();
				foreach ( iarf_lms_get_public_courses_for_seo() as $course ) {
					$lastmod = isset( $course->updated_at ) ? mysql2date( DATE_W3C, get_date_from_gmt( $course->updated_at ), false ) : '';
					foreach ( iarf_network_course_equivalents( $course ) as $url ) {
						$entry = array( 'loc' => $url );
						if ( '' !== $lastmod ) {
							$entry['lastmod'] = $lastmod;
						}
						$translated[] = $entry;
					}
				}
				return array_slice( $translated, ( max( 1, absint( $page_num ) ) - 1 ) * 1000, 1000 );
			}

			$courses = iarf_lms_get_public_courses_for_seo();
			$modified_values = array_filter(
				array_map(
					static function ( $course ) {
						return isset( $course->updated_at ) ? (string) $course->updated_at : '';
					},
					$courses
				)
			);
			// The bare catalogue, then its language-prefixed equivalents.
			$catalogues = array();
			foreach ( array_merge( array( home_url( '/network/courses/' ) ), self::prefixed_catalogue_urls() ) as $catalogue_url ) {
				$catalogues[] = (object) array(
					'is_catalogue' => true,
					'loc'          => $catalogue_url,
					'updated_at'   => $modified_values ? max( $modified_values ) : '',
				);
			}
			$entries = array_merge( $catalogues, $courses );
			$entries = array_slice( $entries, ( max( 1, absint( $page_num ) ) - 1 ) * 1000, 1000 );
			$urls = array();
			foreach ( $entries as $course ) {
				$entry = array(
					'loc' => ! empty( $course->is_catalogue )
						? $course->loc
						: IARF_LMS_Permalink_Service::course_url( $course ),
				);
				if ( ! empty( $course->updated_at ) ) {
					$entry['lastmod'] = mysql2date( DATE_W3C, get_date_from_gmt( $course->updated_at ), false );
				}
				$urls[] = $entry;
			}
			return $urls;
		}

		public function get_max_num_pages( $object_subtype = '' ) {
			if ( 'course-translations' === $object_subtype ) {
				$count = 0;
				if ( function_exists( 'iarf_network_course_equivalents' )
					&& function_exists( 'iarf_network_public_content_languages' )
					&& array() !== iarf_network_public_content_languages() ) {
					foreach ( iarf_lms_get_public_courses_for_seo() as $course ) {
						$count += count( iarf_network_course_equivalents( $course ) );
					}
				}
				return (int) ceil( $count / 1000 );
			}
			return (int) ceil( ( count( iarf_lms_get_public_courses_for_seo() ) + 1 + count( self::prefixed_catalogue_urls() ) ) / 1000 );
		}

		/**
		 * The prefixed catalogues that are equivalents of the bare one, in
		 * launch order.
		 *
		 * @return list<string>
		 */
		private static function prefixed_catalogue_urls(): array {
			return array_values( iarf_lms_equivalent_catalogue_urls() );
		}
	}

	add_action(
		'wp_sitemaps_init',
		static function () {
			wp_register_sitemap_provider( 'courses', new IARF_LMS_Sitemap_Provider() );
		}
	);
}

/**
 * Standalone title and metadata fallback when the site theme is not active.
 *
 * @param string $title Existing title.
 * @return string
 */
function iarf_lms_fallback_document_title( $title ) {
	if ( function_exists( 'iarf_theme_get_seo_document' ) ) {
		return $title;
	}
	$course = iarf_get_current_public_course_for_seo();
	return $course
		? iarf_lms_seo_page_title( $course, iarf_lms_seo_page_session( $course ) ) . ' – ' . get_bloginfo( 'name' )
		: $title;
}
add_filter( 'pre_get_document_title', 'iarf_lms_fallback_document_title', 90 );

/**
 * Base document for installs without the site theme.
 *
 * Mirrors the theme's site-level nodes so the shared course builder produces
 * the same document shape in both paths.
 *
 * @return array<string,mixed>
 */
function iarf_lms_neutral_seo_document(): array {
	$site_name       = get_bloginfo( 'name' );
	$site_url        = home_url( '/' );
	$organization_id = trailingslashit( $site_url ) . '#organization';
	$website_id      = trailingslashit( $site_url ) . '#website';
	return array(
		'title'          => $site_name,
		'document_title' => $site_name,
		'description'    => get_bloginfo( 'description' ),
		'canonical'      => '',
		'type'           => 'website',
		'image'          => array(),
		'published'      => '',
		'modified'       => '',
		'robots'         => array(
			'noindex'  => is_404(),
			'nofollow' => false,
		),
		'schema'         => array(
			array(
				'@type' => 'Organization',
				'@id'   => $organization_id,
				'name'  => $site_name,
				'url'   => $site_url,
			),
			array(
				'@type'     => 'WebSite',
				'@id'       => $website_id,
				'url'       => $site_url,
				'name'      => $site_name,
				'publisher' => array( '@id' => $organization_id ),
			),
		),
	);
}

add_action(
	'wp_head',
	static function () {
			if ( function_exists( 'iarf_theme_get_seo_document' ) ) {
				return;
			}
			$course = iarf_get_current_public_course_for_seo();
			if ( ! $course ) {
				// A Network page without a course gets the document the theme filter gives it: the catalogue,
				// or a page kept out of the index. Other pages of a neutral site are left alone.
				$network_page = get_query_var( 'iarf_network_app' ) || ( function_exists( 'iarf_network_request_is_register_shell' ) && iarf_network_request_is_register_shell() );
				if ( $network_page && function_exists( 'iarf_network_equivalents_helper_ready' ) && iarf_network_equivalents_helper_ready() ) {
					$document = iarf_lms_filter_non_course_seo_document( iarf_lms_neutral_seo_document() );
					echo IARF_Public_Equivalents_V1::render_head( $document ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_head escapes every value.
				}
				return;
			}
			if ( function_exists( 'iarf_network_equivalents_helper_ready' ) && iarf_network_equivalents_helper_ready() ) {
				// The same builder as the theme filter, so canonical, robots,
				// alternates, Open Graph locale and schema cannot drift.
				$document = iarf_lms_build_course_seo_document( iarf_lms_neutral_seo_document(), $course );
				echo IARF_Public_Equivalents_V1::render_head( $document ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_head escapes every value.
				return;
			}
			$title       = sanitize_text_field( $course->title );
			$description = iarf_lms_seo_description( $course );
			$canonical   = IARF_LMS_Permalink_Service::course_url( $course );
			$image       = ! empty( $course->image_url ) ? $course->image_url : get_site_icon_url( 512 );
			printf( '<meta name="description" content="%s">' . "\n", esc_attr( $description ) );
			printf( '<link rel="canonical" href="%s">' . "\n", esc_url( $canonical ) );
			printf( '<meta property="og:type" content="article">' . "\n" );
			printf( '<meta property="og:title" content="%s">' . "\n", esc_attr( $title ) );
			printf( '<meta property="og:description" content="%s">' . "\n", esc_attr( $description ) );
			printf( '<meta property="og:url" content="%s">' . "\n", esc_url( $canonical ) );
			if ( $image ) {
				printf( '<meta property="og:image" content="%s">' . "\n", esc_url( $image ) );
			}
	},
	2
);

/**
 * Paths that are useful application utilities but should not compete in search.
 *
 * @return array<int,string>
 */
function iarf_site_nonindexable_page_paths() {
	return iarf_network_nonindexable_paths();
}

/**
 * Return the normalized request path without a leading/trailing slash.
 *
 * @return string
 */
function iarf_site_seo_request_path() {
	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
	return trim( (string) wp_parse_url( $request_uri, PHP_URL_PATH ), '/' );
}

/**
 * Actor-scoped workspace pages must never acquire public canonicals or enter
 * search results, even though the React shell itself is a WordPress page.
 */
function iarf_site_is_private_workspace_path( $path ) {
	$path = trim( (string) $path, '/' );
	return 'network/calendar' === $path
		|| 1 === preg_match( '#^network/members/[^/]+/(?:calendar|tours)$#', $path );
}

/**
 * Redirect retired duplicates to their single authoritative public URL.
 */
function iarf_site_redirect_legacy_public_pages() {
	if ( is_admin() || wp_doing_ajax() ) {
		return;
	}
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
		return;
	}

	$policy    = iarf_network_legacy_redirects();
	$redirects = $policy['paths'];
	$path = iarf_site_seo_request_path();
	if ( isset( $redirects[ $path ] ) ) {
		wp_safe_redirect( home_url( (string) $redirects[ $path ] ), 301, $policy['reason'] );
		exit;
	}
}
add_action( 'template_redirect', 'iarf_site_redirect_legacy_public_pages', 1 );

/**
 * Keep utility and redirected pages out of the core pages sitemap.
 *
 * @param array<string,mixed> $args Query arguments.
 * @param string              $post_type Sitemap post type.
 * @return array<string,mixed>
 */
function iarf_site_filter_page_sitemap_query_args( $args, $post_type ) {
	if ( 'page' !== $post_type || array() === iarf_site_nonindexable_page_paths() ) {
		return $args;
	}

	$excluded_ids = array();
	foreach ( iarf_site_nonindexable_page_paths() as $path ) {
		$page = get_page_by_path( $path, OBJECT, 'page' );
		if ( $page instanceof WP_Post ) {
			$excluded_ids[] = (int) $page->ID;
		}
	}
	$args['post__not_in'] = array_values(
		array_unique(
			array_merge(
				isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array(),
				$excluded_ids
			)
		)
	);
	return $args;
}
add_filter( 'wp_sitemaps_posts_query_args', 'iarf_site_filter_page_sitemap_query_args', 20, 2 );

/**
 * Apply site-level indexability and unique metadata decisions.
 *
 * @param array<string,mixed> $document Theme SEO document.
 * @return array<string,mixed>
 */
function iarf_site_filter_seo_document( $document ) {
	$path = iarf_site_seo_request_path();
	if (
		in_array( $path, iarf_site_nonindexable_page_paths(), true )
		|| iarf_site_is_private_workspace_path( $path )
	) {
		$document['robots']['noindex'] = true;
		if ( iarf_site_is_private_workspace_path( $path ) ) {
			$document['robots']['nofollow'] = true;
			$document['canonical'] = '';
		}
	}

	$overrides = iarf_network_seo_title_overrides();
	if ( isset( $overrides[ $path ] ) ) {
		$document['title']          = $overrides[ $path ]['title'];
		$document['document_title'] = $overrides[ $path ]['title'] . ' – ' . get_bloginfo( 'name' );
		$document['description']    = $overrides[ $path ]['description'];
	}

	return $document;
}
add_filter( 'iarf_theme_seo_document', 'iarf_site_filter_seo_document', 50 );

/**
 * Enforce the private workspace policy even when a theme or proxy omits the
 * document-level robots metadata.
 */
function iarf_site_send_private_workspace_robots_header() {
	if ( iarf_site_is_private_workspace_path( iarf_site_seo_request_path() ) && ! headers_sent() ) {
		header( 'X-Robots-Tag: noindex, nofollow', true );
	}
}
add_action( 'template_redirect', 'iarf_site_send_private_workspace_robots_header', 2 );

/**
 * Replace WordPress's robots.txt text when the site sets its own.
 *
 * Without a site value the text WordPress builds, including the sitemap line its core sitemaps add, is served unchanged.
 *
 * @param string $output Existing robots text.
 * @param bool   $public Whether search visibility is enabled.
 * @return string
 */
function iarf_site_filter_robots_txt( $output, $public ) {
	$text = iarf_network_robots_text( (bool) $public );
	return '' === $text ? $output : $text;
}
add_filter( 'robots_txt', 'iarf_site_filter_robots_txt', 100, 2 );
