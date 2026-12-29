<?php
/**
 * Canonical metadata and sitemap integration for public Calendar events.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolve the current event once using the same route access rules as the UI.
 *
 * One resolution per request, so the page, the head and the share data agree.
 * On a language-prefixed page the stored translation replaces the title and
 * the description before the display projection runs.
 *
 * @return object|null
 */
function iarf_cal_get_current_event_for_seo() {
	if ( array_key_exists( 'iarf_cal_current_event_for_seo', $GLOBALS ) ) {
		$cached = $GLOBALS['iarf_cal_current_event_for_seo'];
		return is_object( $cached ) ? $cached : null;
	}
	$GLOBALS['iarf_cal_current_event_for_seo'] = null;

	$slug = iarf_cal_get_requested_event_slug();
	if ( ! $slug ) {
		return null;
	}

	$resolved = IARF_Cal_Database::get_event_by_slug_with_category( $slug );
	if ( ! $resolved ) {
		return null;
	}

	$decision = function_exists( 'iarf_cal_prefixed_event_decision' ) ? iarf_cal_prefixed_event_decision() : null;
	$prefixed = is_array( $decision )
		&& is_object( $decision['event'] ?? null )
		&& null !== ( $decision['equivalent'] ?? null )
		&& (int) $decision['event']->id === (int) $resolved->id;
	if ( $prefixed && function_exists( 'iarf_cal_event_translation' ) ) {
		$translation = iarf_cal_event_translation( $resolved, (string) $decision['language'] );
		if ( is_array( $translation ) ) {
			$resolved->title       = (string) $translation['title'];
			$resolved->description = (string) $translation['html'];
		}
	}

	$event = IARF_Cal_Helpers::prepare_event_for_display( $resolved );
	if ( ! is_object( $event ) ) {
		return null;
	}
	if ( $prefixed ) {
		$event->event_url = (string) $decision['equivalent'];
	}
	$event->text_language = $prefixed
		? (string) $decision['language']
		: ( function_exists( 'iarf_cal_event_content_language' ) ? iarf_cal_event_content_language( $resolved ) : '' );

	$GLOBALS['iarf_cal_current_event_for_seo'] = $event;
	return $event;
}

/**
 * Clear the current-event memo, for tests.
 *
 * @return void
 */
function iarf_cal_reset_current_event_for_seo(): void {
	unset( $GLOBALS['iarf_cal_current_event_for_seo'] );
}

/**
 * The language the event text is written in.
 *
 * @param object $event Event.
 * @return string
 */
function iarf_cal_event_text_language( $event ) {
	$stored = is_object( $event ) ? ( $event->text_language ?? '' ) : '';
	$text   = iarf_cal_normalize_content_language( $stored );
	if ( '' === $text && function_exists( 'iarf_cal_event_content_language' ) ) {
		$text = iarf_cal_event_content_language( $event );
	}
	return $text;
}

/**
 * The source language of an event.
 *
 * Display preparation and the translated text swap leave `content_language`,
 * `source_type` and `source_id` alone, so the served event object answers
 * without reading the row again.
 *
 * @param object $event Event.
 * @return string
 */
function iarf_cal_event_source_language( $event ) {
	return iarf_cal_event_content_language( $event );
}

/**
 * Whether an event is eligible for anonymous indexing.
 *
 * @param object|null $event Event.
 * @return bool
 */
function iarf_cal_event_is_publicly_indexable( $event ) {
	return $event
		&& 'approved' === (string) ( $event->status ?? '' )
		&& empty( $event->allowed_users )
		&& empty( $event->working_group_id )
		&& 'session' !== (string) ( $event->event_type ?? '' )
		&& ! iarf_cal_event_is_recurring_worship_date( $event );
}

/**
 * The configured worship category, or 0 when none is set.
 *
 * @return int
 */
function iarf_cal_seo_worship_category_id() {
	return class_exists( 'IARF_Cal_Worship_Query' ) ? (int) IARF_Cal_Worship_Query::category_id() : 0;
}

/**
 * Whether an event is one date of a recurring worship schedule.
 *
 * A managed worship series stores every date as its own single event, so a
 * weekly service adds fifty pages a year that differ only in the date. They
 * serve the calendar; in search results and the sitemap they would only bury
 * the site's real pages.
 *
 * @param object $event Event row.
 * @return bool
 */
function iarf_cal_event_is_recurring_worship_date( $event ) {
	$category = iarf_cal_seo_worship_category_id();
	return $category > 0
		&& is_object( $event )
		&& (int) ( $event->category_id ?? 0 ) === $category
		&& '' !== trim( (string) ( $event->recurrence_id ?? '' ) );
}

/**
 * The base sitemap's row filter, shared by the list and the page count.
 *
 * @return array{0:string,1:array<int,int>} SQL after WHERE, and its arguments.
 */
function iarf_cal_sitemap_where() {
	$sql  = "status = 'approved'
		AND event_type IN ('single', 'parent')
		AND COALESCE(allowed_users, '') = ''
		AND COALESCE(working_group_id, 0) = 0
		AND COALESCE(slug, '') != ''";
	$args = array();
	$worship = iarf_cal_seo_worship_category_id();
	if ( $worship > 0 ) {
		$sql   .= "
		AND NOT ( category_id = %d AND COALESCE(recurrence_id, '') != '' )";
		$args[] = $worship;
	}
	return array( $sql, $args );
}

/**
 * Return a concise unique event description.
 *
 * @param object $event Event.
 * @return string
 */
function iarf_cal_event_seo_description( $event ) {
	$description = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( (string) ( $event->description ?? '' ) ), true ) ) );
	if ( '' === $description ) {
		$description = sprintf(
			/* translators: 1: event title, 2: name of the organisation running the network. */
			__( 'Learn about “%1$s”, an event from the %2$s.', 'iarf-network' ),
			(string) ( $event->title ?? __( 'this event', 'iarf-network' ) ),
			iarf_network_organisation_name()
		);
	}
	if ( function_exists( 'iarf_theme_seo_plain_text' ) ) {
		return iarf_theme_seo_plain_text( $description, 170 );
	}
	return wp_html_excerpt( $description, 167, '…' );
}

/**
 * Format an event date with its intended timezone.
 *
 * @param string $value Date stored in UTC.
 * @param string $timezone IANA timezone.
 * @param bool   $all_day Whether only a calendar date should be emitted.
 * @return string
 */
function iarf_cal_schema_date( $value, $timezone, $all_day ) {
	if ( ! $value ) {
		return '';
	}
	try {
		$date = new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
		if ( $timezone && in_array( $timezone, DateTimeZone::listIdentifiers(), true ) ) {
			$date = $date->setTimezone( new DateTimeZone( $timezone ) );
		}
		return $all_day ? $date->format( 'Y-m-d' ) : $date->format( DATE_ATOM );
	} catch ( Exception $exception ) {
		unset( $exception );
		return '';
	}
}

/**
 * The picture of an event for search engines and link previews. A picture chosen from the library is
 * stored by its address, an uploaded one by its attachment; the attachment counts only while the
 * event's picture is public.
 *
 * @param object $event Event, already projected for display.
 * @return array{url:string,attachment_id:int}
 */
function iarf_cal_event_seo_image( $event ): array {
	if ( ! empty( $event->image_url ) ) {
		return array( 'url' => (string) $event->image_url, 'attachment_id' => 0 );
	}
	$attachment_id = (int) ( $event->image_id ?? 0 );
	$url           = $attachment_id > 0 && iarf_cal_event_image_is_public( $event ) ? wp_get_attachment_url( $attachment_id ) : false;
	return is_string( $url ) && '' !== $url
		? array( 'url' => $url, 'attachment_id' => $attachment_id )
		: array( 'url' => '', 'attachment_id' => 0 );
}

/**
 * Whether an organiser is the network's own organisation, whose events link to the site's home page.
 *
 * @param string $organizer_name Organiser name as stored.
 * @return bool
 */
function iarf_cal_is_own_organiser( string $organizer_name ): bool {
	foreach ( iarf_network_own_organiser_names() as $own_name ) {
		if ( false !== stripos( $organizer_name, $own_name ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Build one authoritative Schema.org Event node.
 *
 * @param object $event Event.
 * @return array<string,mixed>
 */
function iarf_cal_build_event_schema( $event ) {
	$canonical = function_exists( 'iarf_cal_event_canonical_url' )
		? iarf_cal_event_canonical_url( $event )
		: IARF_Cal_Helpers::get_event_url( $event );
	$timezone  = ! empty( $event->event_timezone ) ? (string) $event->event_timezone : 'UTC';
	$all_day   = ! empty( $event->all_day );
	$start     = iarf_cal_schema_date( (string) ( $event->start_date ?? '' ), $timezone, $all_day );
	$end_value = ! empty( $event->end_date ) ? (string) $event->end_date : (string) ( $event->start_date ?? '' );
	$end       = iarf_cal_schema_date( $end_value, $timezone, $all_day );

	$organizers = array();
	foreach ( IARF_Cal_Database::get_event_organisers( $event ) ?: array( iarf_network_short_name() ) as $organizer_name ) {
		$organizer = array(
			'@type' => 'Organization',
			'name'  => $organizer_name,
		);
		if ( iarf_cal_is_own_organiser( (string) $organizer_name ) ) {
			$organizer['url'] = home_url( '/' );
		}
		$organizers[] = $organizer;
	}

	$locations = array();
	$attendance_modes = array();
	if ( in_array( (string) ( $event->location_type ?? '' ), array( 'online', 'hybrid' ), true ) ) {
		$attendance_modes[] = 'https://schema.org/OnlineEventAttendanceMode';
		$locations[] = array(
			'@type' => 'VirtualLocation',
			'url'   => ! empty( $event->online_link ) ? $event->online_link : $canonical,
		);
	}
	if ( in_array( (string) ( $event->location_type ?? '' ), array( 'physical', 'hybrid' ), true ) ) {
		$attendance_modes[] = 'https://schema.org/OfflineEventAttendanceMode';
		$address = array_filter(
			array(
				'@type'          => 'PostalAddress',
				'streetAddress'  => (string) ( $event->location_detail ?? '' ),
				'addressCountry' => (string) ( $event->country ?? '' ),
			)
		);
		// A place is given only when something about it is known.
		if ( count( $address ) > 1 ) {
			$locations[] = array(
				'@type'   => 'Place',
				'address' => $address,
			);
		}
	}

	return array_filter(
		array(
			'@type'               => 'Event',
			'@id'                 => trailingslashit( $canonical ) . '#event',
			'name'                => (string) ( $event->title ?? '' ),
			'description'         => iarf_cal_event_seo_description( $event ),
			'url'                 => $canonical,
			'mainEntityOfPage'    => array( '@id' => trailingslashit( $canonical ) . '#webpage' ),
			'startDate'           => $start,
			'endDate'             => $end,
			'eventStatus'         => 'https://schema.org/EventScheduled',
			'eventAttendanceMode' => 1 === count( $attendance_modes ) ? $attendance_modes[0] : $attendance_modes,
			'location'            => 1 === count( $locations ) ? $locations[0] : $locations,
			'image'               => iarf_cal_event_seo_image( $event )['url'] ?: null,
			'organizer'           => $organizers,
		)
	);
}

/**
 * Contribute event metadata to the theme-owned document.
 *
 * @param array<string,mixed> $document Theme SEO document.
 * @return array<string,mixed>
 */
function iarf_cal_filter_seo_document( $document ) {
	if ( ! iarf_cal_get_requested_event_slug() ) {
		return $document;
	}

	$event = iarf_cal_get_current_event_for_seo();
	if ( ! $event ) {
		if ( ! isset( $document['robots'] ) || ! is_array( $document['robots'] ) ) {
			$document['robots'] = array();
		}
		$document['robots']['noindex'] = true;
		$document['canonical'] = '';
		return $document;
	}

	return iarf_cal_build_event_seo_document( $document, $event );
}
add_filter( 'iarf_theme_seo_document', 'iarf_cal_filter_seo_document', 30 );

/**
 * Build the complete public event document from any base document.
 *
 * The theme path and the neutral fallback share this builder, so canonical,
 * robots, alternates, Open Graph locale, schema and breadcrumbs cannot drift.
 *
 * @param array<string,mixed> $document Base document model.
 * @param object              $event    Event, already projected for display.
 * @return array<string,mixed>
 */
function iarf_cal_build_event_seo_document( array $document, $event ): array {
	if ( ! isset( $document['robots'] ) || ! is_array( $document['robots'] ) ) {
		$document['robots'] = array();
	}
	$title       = sanitize_text_field( $event->title );
	$canonical   = iarf_cal_event_canonical_url( $event );
	$bare_url    = iarf_cal_event_bare_url( $event );
	$description = iarf_cal_event_seo_description( $event );
	$image       = array();
	$picture     = iarf_cal_event_seo_image( $event );
	if ( '' !== $picture['url'] ) {
		$attachment_id = $picture['attachment_id'] ?: attachment_url_to_postid( $picture['url'] );
		$image = $attachment_id && function_exists( 'iarf_theme_seo_attachment_image' )
			? iarf_theme_seo_attachment_image( $attachment_id, $title, 'iarf_theme_social_card' )
			: array( 'url' => esc_url_raw( $picture['url'] ), 'alt' => $title );
	}
	if ( ! $image && function_exists( 'iarf_theme_seo_default_image' ) ) {
		$image = iarf_theme_seo_default_image( 0, $title );
	}

	$indexable = iarf_cal_event_is_publicly_indexable( $event );
	$text_language = iarf_cal_event_text_language( $event );
	$source_language = iarf_cal_event_source_language( $event );
	$prefix_language = function_exists( 'iarf_network_content_language' ) ? iarf_network_content_language() : null;
	$equivalents     = function_exists( 'iarf_cal_event_equivalents' ) ? iarf_cal_event_equivalents( $event ) : array();
	$prefixed        = null !== $prefix_language && isset( $equivalents[ (string) $prefix_language ] );

	$event_schema = iarf_cal_build_event_schema( $event );
	$webpage_id   = trailingslashit( $canonical ) . '#webpage';
	$base_schema  = isset( $document['schema'] ) && is_array( $document['schema'] ) ? $document['schema'] : array();
	$base_schema  = array_values(
		array_filter(
			$base_schema,
			static function ( $node ) {
				if ( str_ends_with( (string) ( $node['@id'] ?? '' ), '#primaryimage' ) ) {
					return false;
				}
				return ! isset( $node['@type'] ) || ! in_array( $node['@type'], array( 'WebPage', 'BreadcrumbList', 'Event' ), true );
			}
		)
	);

	$document['title']          = $title;
	$document['document_title'] = $title . ' – ' . get_bloginfo( 'name' );
	$document['description']    = $description;
	$document['canonical']      = $canonical;
	$document['type']           = 'website';
	$document['image']          = $image;
	$document['published']      = ! empty( $event->created_at ) ? mysql2date( DATE_W3C, get_date_from_gmt( $event->created_at ), false ) : '';
	$document['modified']       = ! empty( $event->updated_at ) ? mysql2date( DATE_W3C, get_date_from_gmt( $event->updated_at ), false ) : $document['published'];
	$document['robots']['noindex'] = ! $indexable;

	$alternates = array();
	if ( $indexable && array() !== $equivalents && '' !== $bare_url && class_exists( 'IARF_Public_Equivalents_V1' ) ) {
		try {
			$alternates = IARF_Public_Equivalents_V1::alternates( $source_language ?: iarf_network_source_language(), $bare_url, $equivalents );
		} catch ( InvalidArgumentException $exception ) {
			$alternates = array();
		}
	}
	if ( array() === $alternates ) {
		unset( $document['alternates'] );
	} else {
		$document['alternates'] = $alternates;
	}

	unset( $document['og_locale'], $document['og_locale_alternates'] );
	$language_meta = static function ( string $language ): ?array {
		if ( '' === $language || ! class_exists( 'IARF_Public_Equivalents_V1' ) ) {
			return null;
		}
		try {
			return IARF_Public_Equivalents_V1::language_meta( $language );
		} catch ( InvalidArgumentException $exception ) {
			return null;
		}
	};
	$og_locale = static function ( $meta ): string {
		return is_array( $meta ) && is_string( $meta['og_locale'] ?? null ) ? (string) $meta['og_locale'] : '';
	};
	if ( $prefixed ) {
		$page_locale = $og_locale( $language_meta( (string) $prefix_language ) );
		if ( '' !== $page_locale ) {
			$document['og_locale'] = $page_locale;
			$og_alternates         = array();
			$source_locale         = $og_locale( $language_meta( $source_language ) );
			if ( '' !== $source_locale ) {
				$og_alternates[] = $source_locale;
			}
			foreach ( array_keys( $equivalents ) as $equivalent_language ) {
				if ( (string) $equivalent_language === (string) $prefix_language ) {
					continue;
				}
				$equivalent_locale = $og_locale( $language_meta( (string) $equivalent_language ) );
				if ( '' !== $equivalent_locale && ! in_array( $equivalent_locale, $og_alternates, true ) ) {
					$og_alternates[] = $equivalent_locale;
				}
			}
			if ( array() !== $og_alternates ) {
				$document['og_locale_alternates'] = $og_alternates;
			}
		}
	} else {
		$source_locale = $og_locale( $language_meta( $source_language ) );
		if ( '' !== $source_locale ) {
			$document['og_locale'] = $source_locale;
		}
	}

	$webpage = array(
		'@type'       => 'WebPage',
		'@id'         => $webpage_id,
		'url'         => $canonical,
		'name'        => $title,
		'description' => $description,
		'mainEntity'  => array( '@id' => $event_schema['@id'] ),
		'isPartOf'    => array( '@id' => trailingslashit( home_url( '/' ) ) . '#website' ),
	);
	if ( '' !== $text_language ) {
		$webpage['inLanguage'] = $text_language;
	}
	// The theme's primary image is the site card. An event with a picture of its own names that picture;
	// an event without one has no primary image rather than the card.
	$primary_image_id = $canonical . '#primaryimage';
	$image_node       = array();
	if ( '' !== $picture['url'] && ! empty( $image['url'] ) ) {
		$image_node                    = array_filter(
			array(
				'@type'   => 'ImageObject',
				'@id'     => $primary_image_id,
				'url'     => $image['url'],
				'width'   => $image['width'] ?? null,
				'height'  => $image['height'] ?? null,
				'caption' => $image['alt'] ?? null,
			)
		);
		$webpage['primaryImageOfPage'] = array( '@id' => $primary_image_id );
	}

	$document['schema'] = array_merge(
		$base_schema,
		$image_node ? array( $image_node ) : array(),
		array(
			$webpage,
			$event_schema,
			array(
				'@type'           => 'BreadcrumbList',
				'@id'             => trailingslashit( $canonical ) . '#breadcrumb',
				'itemListElement' => array(
					array( '@type' => 'ListItem', 'position' => 1, 'name' => get_bloginfo( 'name' ), 'item' => home_url( '/' ) ),
					array( '@type' => 'ListItem', 'position' => 2, 'name' => __( 'Events', 'iarf-network' ), 'item' => get_permalink( (int) get_option( 'iarf_cal_default_page', 0 ) ) ),
					array( '@type' => 'ListItem', 'position' => 3, 'name' => $title, 'item' => $canonical ),
				),
			),
		)
	);
	return $document;
}

/**
 * Standalone title/canonical support when the site theme is not active.
 *
 * @param string $title Existing title.
 * @return string
 */
function iarf_cal_fallback_document_title( $title ) {
	if ( function_exists( 'iarf_theme_get_seo_document' ) ) {
		return $title;
	}
	$event = iarf_cal_get_current_event_for_seo();
	return $event ? sanitize_text_field( $event->title ) . ' – ' . get_bloginfo( 'name' ) : $title;
}
add_filter( 'pre_get_document_title', 'iarf_cal_fallback_document_title', 90 );

/**
 * Keep core's fallback canonical correct on the virtual event route.
 *
 * @param string $canonical Core canonical.
 * @return string
 */
function iarf_cal_filter_core_canonical( $canonical ) {
	$event = iarf_cal_get_current_event_for_seo();
	if ( ! $event ) {
		return $canonical;
	}
	$resolved = iarf_cal_event_canonical_url( $event );
	return '' === $resolved ? $canonical : $resolved;
}
add_filter( 'get_canonical_url', 'iarf_cal_filter_core_canonical', 20 );

/**
 * Drop core's duplicate canonical on the standalone event head.
 *
 * The shared protocol prints exactly one canonical from the event document, so
 * core's `rel_canonical` is removed for event requests on that path.
 *
 * @return void
 */
function iarf_cal_remove_core_event_canonical(): void {
	if ( function_exists( 'iarf_theme_get_seo_document' ) ) {
		return;
	}
	if ( ! function_exists( 'iarf_network_equivalents_helper_ready' ) || ! iarf_network_equivalents_helper_ready() ) {
		return;
	}
	if ( ! iarf_cal_get_requested_event_slug() || ! iarf_cal_get_current_event_for_seo() ) {
		return;
	}
	remove_action( 'wp_head', 'rel_canonical' );
}
add_action( 'wp', 'iarf_cal_remove_core_event_canonical' );

/**
 * Apply Calendar visibility to the single WordPress robots tag.
 *
 * @param array<string,mixed> $robots Core directives.
 * @return array<string,mixed>
 */
function iarf_cal_filter_robots( $robots ) {
	if ( ! iarf_cal_get_requested_event_slug() ) {
		return $robots;
	}
	$event = iarf_cal_get_current_event_for_seo();
	if ( ! iarf_cal_event_is_publicly_indexable( $event ) ) {
		$robots['noindex'] = true;
		unset( $robots['index'] );
	}
	return $robots;
}
add_filter( 'wp_robots', 'iarf_cal_filter_robots', 80 );

/**
 * Base document for installs without the site theme.
 *
 * Mirrors the theme's site-level nodes, so the event builder produces the same
 * shape in both paths. Kept inside the Calendar module rather than borrowed
 * from the LMS, which the module boundary forbids.
 *
 * @return array<string,mixed>
 */
function iarf_cal_neutral_seo_document(): array {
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
		$event = iarf_cal_get_current_event_for_seo();
		if ( ! $event ) {
			return;
		}
		if ( function_exists( 'iarf_network_equivalents_helper_ready' )
			&& iarf_network_equivalents_helper_ready()
			&& class_exists( 'IARF_Public_Equivalents_V1' ) ) {
			// The same builder as the theme filter, so canonical, robots,
			// alternates, Open Graph locale and JSON-LD cannot drift.
			echo IARF_Public_Equivalents_V1::render_head( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_head escapes every value.
				iarf_cal_build_event_seo_document( iarf_cal_neutral_seo_document(), $event )
			);
			return;
		}
		$title       = sanitize_text_field( $event->title );
		$description = iarf_cal_event_seo_description( $event );
		$canonical   = iarf_cal_event_canonical_url( $event );
		printf( '<meta name="description" content="%s">' . "\n", esc_attr( $description ) );
		printf( '<meta property="og:title" content="%s">' . "\n", esc_attr( $title ) );
		printf( '<meta property="og:description" content="%s">' . "\n", esc_attr( $description ) );
		printf( '<meta property="og:url" content="%s">' . "\n", esc_url( $canonical ) );
		if ( ! empty( $event->image_url ) ) {
			printf( '<meta property="og:image" content="%s">' . "\n", esc_url( $event->image_url ) );
		}
	},
	2
);

/**
 * Remove shadow posts from core XML sitemaps; the custom provider below is
 * authoritative and applies the Calendar's anonymous visibility rules.
 *
 * @param array<string,WP_Post_Type> $post_types Sitemap post types.
 * @return array<string,WP_Post_Type>
 */
function iarf_cal_exclude_shadow_post_sitemap( $post_types ) {
	unset( $post_types['iarf_event'] );
	return $post_types;
}
add_filter( 'wp_sitemaps_post_types', 'iarf_cal_exclude_shadow_post_sitemap' );

/**
 * Whether the event translation sitemap can offer anything at all.
 *
 * @return bool
 */
function iarf_cal_event_translation_sitemap_enabled(): bool {
	if ( ! function_exists( 'iarf_network_public_content_languages' ) || ! function_exists( 'iarf_cal_event_translation_store_ready' ) ) {
		return false;
	}
	// The store and LMS options are cheap; the launch set may query the registry.
	$lms = function_exists( 'iarf_cal_lms_event_equivalents_enabled' ) && iarf_cal_lms_event_equivalents_enabled();
	if ( ! iarf_cal_event_translation_store_ready() && ! $lms ) {
		return false;
	}
	$languages = iarf_network_public_content_languages();
	return is_array( $languages ) && array() !== $languages;
}

/**
 * The later of two MySQL datetimes, as a W3C date.
 *
 * MySQL datetimes compare lexicographically, so no parsing is needed.
 *
 * @param string $event_lastmod Event update time.
 * @param string $published_at  Translation publication time.
 * @return string
 */
function iarf_cal_event_translation_lastmod( string $event_lastmod, string $published_at ): string {
	if ( '' === $event_lastmod ) {
		$latest = $published_at;
	} elseif ( '' === $published_at ) {
		$latest = $event_lastmod;
	} else {
		$latest = strcmp( $published_at, $event_lastmod ) > 0 ? $published_at : $event_lastmod;
	}
	return '' === $latest ? '' : (string) mysql2date( DATE_W3C, get_date_from_gmt( $latest ), false );
}

if ( class_exists( 'WP_Sitemaps_Provider' ) ) {
	class IARF_Cal_Sitemap_Provider extends WP_Sitemaps_Provider {
		public function __construct() {
			$this->name = 'calendar';
		}

		public function get_object_subtypes() {
			$subtypes = array(
				'' => (object) array( 'name' => $this->name ),
			);
			if ( iarf_cal_event_translation_sitemap_enabled() ) {
				$subtypes['event-translations'] = (object) array( 'name' => 'event-translations' );
			}
			return $subtypes;
		}

		public function get_url_list( $page_num, $object_subtype = '' ) {
			if ( 'event-translations' === $object_subtype ) {
				return array_slice(
					$this->event_translation_entries(),
					( max( 1, absint( $page_num ) ) - 1 ) * 1000,
					1000
				);
			}
			global $wpdb;
			$limit  = 1000;
			$offset = ( max( 1, absint( $page_num ) ) - 1 ) * $limit;
			$table  = $wpdb->prefix . 'iarf_cal_events';
			list( $where, $args ) = iarf_cal_sitemap_where();
			$rows   = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT slug, updated_at
					FROM {$table}
					WHERE {$where}
					ORDER BY updated_at DESC, id DESC
					LIMIT %d OFFSET %d",
					array_merge( $args, array( $limit, $offset ) )
				)
			);
			$urls = array();
			foreach ( $rows as $row ) {
				$entry = array( 'loc' => IARF_Cal_Helpers::get_event_url( $row ) );
				if ( ! empty( $row->updated_at ) ) {
					$entry['lastmod'] = mysql2date( DATE_W3C, get_date_from_gmt( $row->updated_at ), false );
				}
				$urls[] = $entry;
			}
			return $urls;
		}

		public function get_max_num_pages( $object_subtype = '' ) {
			if ( 'event-translations' === $object_subtype ) {
				return (int) ceil( count( $this->event_translation_entries() ) / 1000 );
			}
			global $wpdb;
			$table = $wpdb->prefix . 'iarf_cal_events';
			list( $where, $args ) = iarf_cal_sitemap_where();
			$sql   = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
			$count = (int) $wpdb->get_var( array() === $args ? $sql : $wpdb->prepare( $sql, $args ) );
			return (int) ceil( $count / 1000 );
		}

		/**
		 * One sitemap entry per published event equivalent.
		 *
		 * Candidates come from the store's published keys, then one bounded
		 * read of their rows, plus the public LMS events while the LMS switch
		 * is on, then the same resolver the pages use, so a stale, excluded or
		 * diverged occurrence can never appear here.
		 *
		 * @return list<array{loc:string,lastmod?:string}>
		 */
		private function event_translation_entries(): array {
			if ( isset( $GLOBALS['iarf_cal_event_translation_entries'] ) && is_array( $GLOBALS['iarf_cal_event_translation_entries'] ) ) {
				return $GLOBALS['iarf_cal_event_translation_entries'];
			}
			$entries = array();
			$GLOBALS['iarf_cal_event_translation_entries'] = $entries;
			if ( ! iarf_cal_event_translation_sitemap_enabled() ) {
				return $entries;
			}
			$languages = function_exists( 'iarf_network_public_content_languages' ) ? iarf_network_public_content_languages() : array();
			if ( ! is_array( $languages ) || array() === $languages ) {
				return $entries;
			}
			$rows = array();
			if ( iarf_cal_event_translation_store_ready() ) {
				$service = iarf_cal_event_translation_service();
				try {
					$keys = null === $service ? array() : $service->published_keys( $languages );
				} catch ( Throwable $error ) {
					$keys = array();
				}
				$rows = $this->event_translation_rows( is_array( $keys ) ? $keys : array() );
			}
			if ( function_exists( 'iarf_cal_lms_event_equivalents_enabled' ) && iarf_cal_lms_event_equivalents_enabled() ) {
				$rows = array_merge( $rows, $this->lms_event_rows() );
			}
			if ( array() === $rows ) {
				return $entries;
			}
			$equivalents = iarf_cal_event_equivalents_for_rows( $rows );
			foreach ( $rows as $row ) {
				$event_lastmod = ! empty( $row['updated_at'] ) ? (string) $row['updated_at'] : '';
				foreach ( $equivalents[ (int) $row['id'] ] ?? array() as $language => $url ) {
					$published_at = function_exists( 'iarf_cal_event_translation_published_at' )
						? iarf_cal_event_translation_published_at( $row, (string) $language )
						: '';
					$lastmod = iarf_cal_event_translation_lastmod( $event_lastmod, $published_at );
					$entry   = array( 'loc' => (string) $url );
					if ( '' !== $lastmod ) {
						$entry['lastmod'] = $lastmod;
					}
					$entries[] = $entry;
				}
			}
			$GLOBALS['iarf_cal_event_translation_entries'] = $entries;
			return $entries;
		}

		/**
		 * Candidate rows for the stored keys, in bounded chunks.
		 *
		 * Only rows the public event sitemap would publish are read, with the
		 * columns the resolver needs plus slug, visibility and timestamps.
		 *
		 * @param array<int,mixed> $keys Stored content keys.
		 * @return list<array<string,mixed>>
		 */
		private function event_translation_rows( array $keys ): array {
			global $wpdb;
			$ids    = array();
			$series = array();
			foreach ( $keys as $key ) {
				if ( ! is_string( $key ) ) {
					continue;
				}
				if ( str_starts_with( $key, 'event:' ) && ctype_digit( substr( $key, 6 ) ) ) {
					$ids[] = (int) substr( $key, 6 );
				} elseif ( str_starts_with( $key, 'series:' ) && '' !== substr( $key, 7 ) ) {
					$series[] = substr( $key, 7 );
				}
			}
			$ids    = array_values( array_unique( array_filter( $ids ) ) );
			$series = array_values( array_unique( $series ) );
			if ( array() === $ids && array() === $series ) {
				return array();
			}

			$table   = $wpdb->prefix . 'iarf_cal_events';
			$columns = 'id,title,description,status,event_type,recurrence_id,parent_id,source_type,source_id,content_language,slug,allowed_users,working_group_id,updated_at';
			$where   = "status = 'approved'
				AND event_type IN ('single', 'parent')
				AND COALESCE(allowed_users, '') = ''
				AND COALESCE(working_group_id, 0) = 0
				AND COALESCE(source_type, '') = ''
				AND COALESCE(slug, '') != ''";
			$rows = array();
			foreach ( array_chunk( $ids, 200 ) as $chunk ) {
				$slots = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$found = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT {$columns} FROM {$table} WHERE {$where} AND id IN ({$slots}) ORDER BY updated_at DESC, id DESC",
						$chunk
					),
					ARRAY_A
				);
				foreach ( (array) $found as $row ) {
					if ( is_array( $row ) ) {
						$rows[ (int) $row['id'] ] = $row;
					}
				}
			}
			foreach ( array_chunk( $series, 200 ) as $chunk ) {
				$slots = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				$found = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT {$columns} FROM {$table} WHERE {$where} AND recurrence_id IN ({$slots}) ORDER BY updated_at DESC, id DESC",
						$chunk
					),
					ARRAY_A
				);
				foreach ( (array) $found as $row ) {
					if ( is_array( $row ) ) {
						$rows[ (int) $row['id'] ] = $row;
					}
				}
			}
			return array_values( $rows );
		}

		/**
		 * The public events the LMS publishes, which may have equivalents
		 * through their courses' translations. Network decides each one.
		 *
		 * @return list<array<string,mixed>>
		 */
		private function lms_event_rows(): array {
			global $wpdb;
			$table = $wpdb->prefix . 'iarf_cal_events';
			$found = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id,title,description,status,event_type,recurrence_id,parent_id,source_type,source_id,source_sub_id,content_language,slug,allowed_users,working_group_id,updated_at
					FROM {$table}
					WHERE status = 'approved'
					AND event_type IN ('single', 'parent')
					AND COALESCE(allowed_users, '') = ''
					AND COALESCE(working_group_id, 0) = 0
					AND source_type = %s
					AND source_id > 0
					AND source_sub_id > 0
					AND COALESCE(slug, '') != ''
					ORDER BY updated_at DESC, id DESC",
					'iarf_lms'
				),
				ARRAY_A
			);
			$rows = array();
			foreach ( (array) $found as $row ) {
				if ( is_array( $row ) ) {
					$rows[] = $row;
				}
			}
			return $rows;
		}
	}

	add_action(
		'wp_sitemaps_init',
		static function () {
			wp_register_sitemap_provider( 'calendar', new IARF_Cal_Sitemap_Provider() );
		}
	);
}
