<?php
/**
 * Worship preset, shared-filter and relation orchestration for native Calendar.
 *
 * This class keeps the generic Calendar API unchanged. Only an explicit
 * preset=worship request reads the worship source, only an explicit preset=general excludes the
 * configured worship category, and personal/group/search flows keep their
 * existing defaults. Event audience permissions remain in the Calendar query
 * itself.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class IARF_Cal_Worship_Query {

	const CATEGORY_OPTION = 'iarf_cal_worship_category_id';
	const PRESET_WORSHIP = 'worship';
	const PRESET_GENERAL = 'general';

	/** @var array<int,array<int,array<string,mixed>>> */
	private static $link_projection = array();

	/** @var array<int,array<int,array<string,mixed>>> Raw relation state for staff recovery. */
	private static $raw_links = array();

	/** @var array<int,array<int,array<string,mixed>>> Staff edit projection. */
	private static $staff_link_projection = array();

	/** @var array<int,bool> */
	private static $staff_projection_loaded = array();

	/** @var string */
	private static $projection_key = '';

	/**
	 * Configured worship category ID, or 0 when the option is absent/invalid.
	 *
	 * @return int
	 */
	public static function category_id() {
		$value = get_option( self::CATEGORY_OPTION, 0 );
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}
		if ( is_string( $value ) && preg_match( '/^\d+$/', trim( $value ) ) ) {
			return (int) trim( $value );
		}
		return 0;
	}

	/**
	 * Whether the configured category still exists.
	 *
	 * @param int $category_id Category ID.
	 * @return bool
	 */
	public static function category_exists( $category_id ) {
		global $wpdb;

		$category_id = (int) $category_id;
		if ( $category_id < 1 || ! is_object( $wpdb ) ) {
			return false;
		}
		$table = $wpdb->prefix . 'iarf_cal_categories';
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE id = %d", $table, $category_id ) ) === $category_id;
	}

	/**
	 * Normalize the explicit collection preset.
	 *
	 * @param mixed $request Request or parameter array.
	 * @return string
	 */
	public static function preset( $request ) {
		$value = self::request_param( $request, 'preset', '' );
		$value = sanitize_key( (string) $value );
		return in_array( $value, array( self::PRESET_WORSHIP, self::PRESET_GENERAL ), true ) ? $value : '';
	}

	/**
	 * Normalize the shared worship filters from a request.
	 *
	 * @param mixed $request Request or parameter array.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function filters_from_request( $request ) {
		return self::normalize_filters(
			array(
				'search'       => self::request_param( $request, 'worship_search', '' ),
				'type'         => self::request_param( $request, 'worship_type', '' ),
				'region'       => self::request_param( $request, 'worship_region', '' ),
				'country'      => self::request_param( $request, 'worship_country', '' ),
				'language'     => self::request_param( $request, 'worship_language', '' ),
				'organisation' => self::request_param( $request, 'worship_organisation', 0 ),
				'community'    => self::request_param( $request, 'worship_community', 0 ),
				'offering'     => self::request_param( $request, 'worship_offering', '' ),
			)
		);
	}

	/**
	 * Validate and normalize one shared-filter set.
	 *
	 * @param array<string,mixed> $raw Raw filters.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function normalize_filters( $raw ) {
		$search = sanitize_text_field( (string) ( $raw['search'] ?? '' ) );
		$search = trim( function_exists( 'mb_substr' ) ? mb_substr( $search, 0, 160, 'UTF-8' ) : substr( $search, 0, 160 ) );

		$type = sanitize_key( (string) ( $raw['type'] ?? '' ) );
		if ( '' !== $type && ! in_array( $type, IARF_Cal_Worship_Catalogue::TYPES, true ) ) {
			return new WP_Error(
				'iarf_cal_worship_invalid_type',
				__( 'Choose a supported worship offering type.', 'iarf-network' ),
				array( 'status' => 400 )
			);
		}

		$region = IARF_Cal_Worship_Catalogue::normalize_region( (string) ( $raw['region'] ?? '' ) );
		$region = function_exists( 'mb_substr' ) ? mb_substr( $region, 0, 50, 'UTF-8' ) : substr( $region, 0, 50 );

		$country = strtoupper( trim( (string) ( $raw['country'] ?? '' ) ) );
		if ( '' !== $country && ! preg_match( '/^[A-Z]{2}$/', $country ) ) {
			return new WP_Error(
				'iarf_cal_worship_invalid_country',
				__( 'Use a two-letter ISO country code.', 'iarf-network' ),
				array( 'status' => 400 )
			);
		}

		$language = strtolower( trim( (string) ( $raw['language'] ?? '' ) ) );
		if ( '' !== $language && ! preg_match( '/^([a-z]{2,3}|und)$/', $language ) ) {
			return new WP_Error(
				'iarf_cal_worship_invalid_language',
				__( 'Use a two- or three-letter language code or "und" for an unknown language.', 'iarf-network' ),
				array( 'status' => 400 )
			);
		}

		$organisation = self::positive_int( $raw['organisation'] ?? 0 );
		$community    = self::positive_int( $raw['community'] ?? 0 );

		$offering = trim( sanitize_text_field( (string) ( $raw['offering'] ?? '' ) ) );
		if ( '' !== $offering && ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $offering ) ) {
			return new WP_Error(
				'iarf_cal_worship_invalid_offering',
				__( 'Use the stable offering ID from the worship directory.', 'iarf-network' ),
				array( 'status' => 400 )
			);
		}
		if ( '' !== $offering && $community < 1 ) {
			return new WP_Error(
				'iarf_cal_worship_community_required',
				__( 'Choose a community before filtering by one offering.', 'iarf-network' ),
				array( 'status' => 400 )
			);
		}

		return array(
			'search'       => $search,
			'type'         => $type,
			'region'       => $region,
			'country'      => $country,
			'language'     => $language,
			'organisation' => $organisation,
			'community'    => $community,
			'offering'     => $offering,
		);
	}

	/**
	 * Read and filter public eligible catalogue offerings.
	 *
	 * @param array<string,mixed> $filters Normalized filters.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	public static function eligible_items( $filters ) {
		$items = IARF_Cal_Worship_Catalogue::fetch();
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		return IARF_Cal_Worship_Catalogue::filter( $items, $filters );
	}

	/**
	 * Actual country and effective-language choices in the public calendar.
	 *
	 * Choices are global to the Calendar view, independent of the selected
	 * month, page or filters. Directory-only offerings never contribute.
	 *
	 * @return array{countries:array<int,string>,languages:array<int,string>}
	 */
	public static function public_filter_facets() {
		$projection = self::public_filter_projection();
		return array(
			'countries' => $projection['countries'],
			'languages' => $projection['languages'],
		);
	}

	/**
	 * Compatibility projection of explicit occurrence-language overrides.
	 *
	 * The worship source's earlier shared dropdown unions these with offering languages. Keep
	 * that contract while the Calendar-specific menu uses public_filter_facets.
	 *
	 * @return array<int,string> Sorted override codes, including explicit "und".
	 */
	public static function public_language_codes() {
		return self::public_filter_projection()['override_languages'];
	}

	/**
	 * One cached public relation projection serving both facet consumers.
	 *
	 * Each tuple's override replaces its inherited language list. A null
	 * override inherits the published offering; an empty effective list means
	 * "und". Eligibility, geography and language always belong to the same link.
	 *
	 * @return array{countries:array<int,string>,languages:array<int,string>,override_languages:array<int,string>}
	 */
	private static function public_filter_projection() {
		global $wpdb;

		$empty = array( 'countries' => array(), 'languages' => array(), 'override_languages' => array() );
		// Audience changes must take effect even when a previous public result
		// is still cached. This helper never exposes a staff-only projection.
		if ( is_wp_error( IARF_Cal_Worship_Catalogue::audience_check() ) || ! IARF_Cal_Worship_Relation::is_available() ) {
			return $empty;
		}
		$category_id = self::category_id();
		if ( $category_id < 1 || ! self::category_exists( $category_id ) ) {
			return $empty;
		}

		// The lists hold the same codes for every viewer who passed the audience check above, so one copy serves them all.
		// The key names what changes them: an event published or edited (the calendar version) and a changed Relations
		// Manager directory. The public cache is off for signed-in viewers, so this copy is kept in a transient instead.
		$cache_key = '';
		$rm_version = IARF_Cal_Worship_Catalogue::cache_version();
		if ( '' !== $rm_version && function_exists( 'iarf_cal_get_public_cache_version' ) && function_exists( 'iarf_cal_public_cache_ttl' ) ) {
			$cache_key = 'iarf_cal_worship_facets_' . md5( implode( '|', array( iarf_cal_get_public_cache_version(), $rm_version, $category_id ) ) );
			$cached    = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['countries'], $cached['languages'], $cached['override_languages'] ) ) {
				return $cached;
			}
		}

		$items = IARF_Cal_Worship_Catalogue::fetch();
		if ( is_wp_error( $items ) ) {
			return $empty;
		}

		$tuples = array();
		$index = array();
		$params = array( $wpdb->prefix . 'iarf_cal_events', IARF_Cal_Worship_Relation::table(), $category_id );
		foreach ( $items as $item ) {
			$entity_id = (int) ( $item['entity_id'] ?? 0 );
			$offering_id = (string) ( $item['offering_id'] ?? '' );
			$key = $entity_id . ':' . $offering_id;
			if ( $entity_id < 1 || '' === $offering_id || isset( $index[ $key ] ) ) {
				continue;
			}
			$index[ $key ] = $item;
			$tuples[] = '(%d, %s)';
			$params[] = $entity_id;
			$params[] = $offering_id;
		}
		if ( ! $tuples ) {
			return $empty;
		}

		$sql = "SELECT DISTINCT r.entity_id, r.offering_id, r.language_codes
			FROM %i e
			INNER JOIN %i r ON r.event_id = e.id
			WHERE e.category_id = %d AND e.status = 'approved'
			AND (e.allowed_users IS NULL OR e.allowed_users = '')
			AND (e.working_group_id IS NULL OR e.working_group_id = 0)
			AND e.start_date IS NOT NULL
			AND (e.event_type IS NULL OR e.event_type = '' OR e.event_type = 'single')
			AND (r.entity_id, r.offering_id) IN (" . implode( ', ', $tuples ) . ')';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL contains only fixed clauses and bounded %i/%d/%s placeholders.
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return $empty;
		}

		$facets = $empty;
		foreach ( $rows as $row ) {
			$key = (int) $row->entity_id . ':' . (string) $row->offering_id;
			if ( ! isset( $index[ $key ] ) ) {
				continue;
			}
			$item = $index[ $key ];
			$country = (string) ( $item['country'] ?? '' );
			if ( preg_match( '/^[A-Z]{2}$/', $country ) ) {
				$facets['countries'][ $country ] = true;
			}

			$override = null !== $row->language_codes;
			$languages = $override
				? (array) IARF_Cal_Worship_Relation::decode_languages( $row->language_codes )
				: IARF_Cal_Worship_Catalogue::normalize_languages( $item['languages'] ?? array() );
			if ( ! $languages ) {
				$languages = array( 'und' );
			}
			foreach ( $languages as $code ) {
				$facets['languages'][ $code ] = true;
				if ( $override ) {
					$facets['override_languages'][ $code ] = true;
				}
			}
		}
		foreach ( $facets as $name => $codes ) {
			$facets[ $name ] = array_keys( $codes );
			sort( $facets[ $name ], SORT_STRING );
		}
		if ( '' !== $cache_key ) {
			set_transient( $cache_key, $facets, iarf_cal_public_cache_ttl() );
		}
		return $facets;
	}

	/**
	 * Split eligible tuples by inherited-language match for same-link SQL.
	 *
	 * @param array<int,array<string,mixed>> $items    Eligible catalogue rows.
	 * @param string                         $language Normalized language or "und".
	 * @return array<string,mixed>
	 */
	public static function link_filter( $items, $language ) {
		$language       = strtolower( (string) $language );
		$inherit        = array();
		$override_only  = array();

		foreach ( (array) $items as $item ) {
			$tuple = array( (int) ( $item['entity_id'] ?? 0 ), (string) ( $item['offering_id'] ?? '' ) );
			if ( $tuple[0] < 1 || '' === $tuple[1] ) {
				continue;
			}
			if ( '' === $language ) {
				$inherit[] = $tuple;
				continue;
			}

			$inherited = isset( $item['languages'] ) && is_array( $item['languages'] ) ? $item['languages'] : array();
			$matches   = 'und' === $language ? empty( $inherited ) : in_array( $language, $inherited, true );
			if ( $matches ) {
				$inherit[] = $tuple;
			} else {
				$override_only[] = $tuple;
			}
		}

		return array(
			'inherit'        => $inherit,
			'override_only'  => $override_only,
			'language'       => $language,
		);
	}

	/**
	 * Build the explicit worship collection additions.
	 *
	 * @param mixed $request Request.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function collection_args( $request ) {
		global $wpdb;

		if ( ! IARF_Cal_Worship_Relation::is_available() ) {
			return new WP_Error(
				'iarf_cal_worship_not_installed',
				__( 'The worship calendar is not available yet.', 'iarf-network' ),
				array( 'status' => 503 )
			);
		}

		$category_id = self::category_id();
		if ( $category_id < 1 || ! self::category_exists( $category_id ) ) {
			return new WP_Error(
				'iarf_cal_worship_not_configured',
				__( 'The worship calendar is not configured.', 'iarf-network' ),
				array( 'status' => 503 )
			);
		}

		$filters = self::filters_from_request( $request );
		if ( is_wp_error( $filters ) ) {
			return $filters;
		}

		// Event text can match even when its published host/offering text does
		// not. Keep every other filter mandatory before adding that alternative.
		$catalogue_filters           = $filters;
		$catalogue_filters['search'] = '';
		$items = self::eligible_items( $catalogue_filters );
		if ( is_wp_error( $items ) ) {
			return $items;
		}

		$link_sql = IARF_Cal_Worship_Relation::event_exists_sql( self::link_filter( $items, $filters['language'] ) );
		if ( '' !== $filters['search'] ) {
			$matching_items = IARF_Cal_Worship_Catalogue::filter( $items, array( 'search' => $filters['search'] ) );
			// Reapply effective language to the text-matching tuple, so a match
			// on one host cannot borrow the language of another linked offering.
			$catalogue_sql = IARF_Cal_Worship_Relation::event_exists_sql( self::link_filter( $matching_items, $filters['language'] ) );
			// Match the same public fields as ordinary Calendar search. An
			// explicit escape makes percent, underscore and the escape literal.
			$search = '%' . str_replace( array( '!', '%', '_' ), array( '!!', '!%', '!_' ), $filters['search'] ) . '%';
			$event_sql = $wpdb->prepare(
				"(e.title LIKE %s ESCAPE '!' OR e.description LIKE %s ESCAPE '!')",
				$search,
				$search
			);
			$link_sql = '(' . $link_sql . ') AND (' . $event_sql . ' OR (' . $catalogue_sql . '))';
		}

		return array(
			'categories'         => array( $category_id ),
			'categories_exclude' => array(),
			'worship_link_sql'   => $link_sql,
			// A public calendar is not a staff preview. Editors must not see
			// member-only, group-only or allowed-user events in this scope.
			'public_only'        => true,
			// A worship view lists concrete dated occurrences only. Series
			// containers, multi-session parents and undated rows never
			// masquerade as dates; materialised recurring single occurrences do.
			'requires_start_date' => true,
			'single_events_only'  => true,
			'filters'            => $filters,
		);
	}

	/**
	 * Category IDs excluded only by an explicit preset=general request.
	 *
	 * @return array<int,int>
	 */
	public static function general_exclusion() {
		$category_id = self::category_id();
		return $category_id > 0 ? array( $category_id ) : array();
	}

	/**
	 * Preload safe public link projections and raw staff state for a bounded
	 * event collection. Raw relation IDs are never returned by the public map.
	 *
	 * @param array<int,int> $event_ids Event IDs.
	 * @return void
	 */
	public static function preload_links( $event_ids ) {
		$event_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $event_ids ), static function ( $id ) {
			return $id > 0;
		} ) ) );
		if ( ! $event_ids ) {
			return;
		}

		self::sync_projection_key();
		$audience = IARF_Cal_Worship_Catalogue::audience_check();
		if ( is_wp_error( $audience ) ) {
			foreach ( $event_ids as $event_id ) {
				self::$link_projection[ $event_id ] = array();
				self::$staff_link_projection[ $event_id ] = array();
				self::$staff_projection_loaded[ $event_id ] = false;
				self::$raw_links[ $event_id ] = array();
			}
			return;
		}

		foreach ( $event_ids as $event_id ) {
			self::$link_projection[ $event_id ] = array();
			self::$staff_link_projection[ $event_id ] = array();
			self::$staff_projection_loaded[ $event_id ] = false;
			self::$raw_links[ $event_id ] = array();
		}

		if ( ! IARF_Cal_Worship_Relation::is_available() ) {
			return;
		}

		$relations = IARF_Cal_Worship_Relation::links_for_events( $event_ids );
		foreach ( $event_ids as $event_id ) {
			self::$raw_links[ $event_id ] = $relations[ $event_id ] ?? array();
		}
		if ( ! $relations ) {
			return;
		}

		$items = IARF_Cal_Worship_Catalogue::fetch();
		$index = array();
		if ( ! is_wp_error( $items ) ) {
			foreach ( $items as $item ) {
				$index[ (int) $item['entity_id'] . ':' . (string) $item['offering_id'] ] = $item;
			}
		}

		foreach ( $event_ids as $event_id ) {
			$links = array();
			foreach ( self::$raw_links[ $event_id ] as $relation ) {
				$key = (int) $relation['entity_id'] . ':' . (string) $relation['offering_id'];
				if ( ! isset( $index[ $key ] ) ) {
					continue;
				}
				$links[] = self::project_link( $relation, $index[ $key ], true );
			}
			self::$link_projection[ $event_id ] = $links;
		}
	}

	/**
	 * Safe public link projection for one event.
	 *
	 * @param int  $event_id Event ID.
	 * @param bool $staff    Include recoverable orphan/stale relation IDs.
	 * @return array<int,array<string,mixed>>
	 */
	public static function links_for_event( $event_id, $staff = false ) {
		$event_id = (int) $event_id;
		if ( $event_id < 1 ) {
			return array();
		}

		self::sync_projection_key();
		$audience = IARF_Cal_Worship_Catalogue::audience_check();
		if ( is_wp_error( $audience ) ) {
			self::$link_projection[ $event_id ] = array();
			self::$staff_link_projection[ $event_id ] = array();
			self::$staff_projection_loaded[ $event_id ] = false;
			self::$raw_links[ $event_id ] = array();
			return array();
		}
		if ( ! array_key_exists( $event_id, self::$raw_links ) ) {
			self::preload_links( array( $event_id ) );
		}
		if ( ! $staff ) {
			return self::$link_projection[ $event_id ] ?? array();
		}
		if ( empty( self::$staff_projection_loaded[ $event_id ] ) ) {
			self::$staff_link_projection[ $event_id ] = self::build_staff_projection( self::$raw_links[ $event_id ] ?? array() );
			self::$staff_projection_loaded[ $event_id ] = true;
		}
		return self::$staff_link_projection[ $event_id ];
	}

	/**
	 * Canonical SHA-256 of the complete relation state for lost-update control.
	 *
	 * @param int $event_id Event ID.
	 * @return string
	 */
	public static function revision_for_event( $event_id ) {
		$event_id = (int) $event_id;
		if ( $event_id < 1 ) {
			return hash( 'sha256', '[]' );
		}
		if ( ! array_key_exists( $event_id, self::$raw_links ) ) {
			self::preload_links( array( $event_id ) );
		}

		$canonical = array();
		foreach ( self::$raw_links[ $event_id ] ?? array() as $relation ) {
			$languages = $relation['languages'] ?? null;
			if ( is_array( $languages ) ) {
				$languages = array_values( array_unique( $languages ) );
				sort( $languages, SORT_STRING );
			}
			$canonical[] = array(
				'entity_id'   => (int) $relation['entity_id'],
				'offering_id' => (string) $relation['offering_id'],
				'languages'   => $languages,
			);
		}
		usort( $canonical, static function ( $left, $right ) {
			$entity = $left['entity_id'] <=> $right['entity_id'];
			return $entity ?: strcmp( $left['offering_id'], $right['offering_id'] );
		} );

		return hash( 'sha256', (string) wp_json_encode( $canonical, JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Serialize guarded link writes for one event across PHP workers.
	 *
	 * @param int $event_id Event ID.
	 * @return true|WP_Error
	 */
	public static function acquire_event_lock( $event_id ) {
		$event_id = (int) $event_id;
		if ( $event_id < 1 ) {
			return self::lock_unavailable();
		}
		return self::acquire_named_lock(
			self::event_lock_name( $event_id ),
			__( 'The event is being edited. Reload it before trying again.', 'iarf-network' )
		);
	}

	/**
	 * Release the guarded link-write lock.
	 *
	 * @param int $event_id Event ID.
	 * @return void
	 */
	public static function release_event_lock( $event_id ) {
		$event_id = (int) $event_id;
		if ( $event_id < 1 ) {
			return;
		}
		self::release_named_lock( self::event_lock_name( $event_id ) );
	}

	/**
	 * Serialize every write that can replace or rebuild one recurring series.
	 *
	 * The lock is derived from the normalized series identity, so every dated
	 * occurrence of the series shares it regardless of the selected event ID.
	 *
	 * @param string $recurrence_id Series identity.
	 * @return true|WP_Error
	 */
	public static function acquire_series_lock( $recurrence_id ) {
		if ( '' === trim( (string) $recurrence_id ) ) {
			return self::lock_unavailable();
		}
		return self::acquire_named_lock(
			self::series_lock_name( $recurrence_id ),
			__( 'The recurring series is being edited. Reload it before trying again.', 'iarf-network' )
		);
	}

	/**
	 * Release the guarded series-write lock.
	 *
	 * @param string $recurrence_id Series identity.
	 * @return void
	 */
	public static function release_series_lock( $recurrence_id ) {
		if ( '' === trim( (string) $recurrence_id ) ) {
			return;
		}
		self::release_named_lock( self::series_lock_name( $recurrence_id ) );
	}

	/**
	 * Build a stable, bounded MySQL lock name for one event.
	 *
	 * @param int $event_id Event ID.
	 * @return string
	 */
	private static function event_lock_name( $event_id ) {
		$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		return substr( 'iarf_worship_' . $blog_id . '_' . (int) $event_id, 0, 64 );
	}

	/**
	 * Build a stable, bounded MySQL lock name for one series.
	 *
	 * @param string $recurrence_id Series identity.
	 * @return string
	 */
	private static function series_lock_name( $recurrence_id ) {
		$normalized = strtolower( trim( (string) $recurrence_id ) );
		$normalized = (string) preg_replace( '/[^a-z0-9_-]/', '', $normalized );
		$blog_id    = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		return substr( 'iarf_worship_series_' . $blog_id . '_' . sha1( $normalized ), 0, 64 );
	}

	/**
	 * Acquire one bounded MySQL advisory lock.
	 *
	 * @param string $name            Lock name.
	 * @param string $timeout_message Contention message.
	 * @return true|WP_Error
	 */
	private static function acquire_named_lock( $name, $timeout_message ) {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return self::lock_unavailable();
		}

		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 ) );
		if ( 1 === (int) $result ) {
			return true;
		}
		if ( 0 === (int) $result ) {
			return new WP_Error( 'iarf_cal_worship_lock_timeout', $timeout_message, array( 'status' => 409, 'retryable' => true ) );
		}
		return self::lock_unavailable();
	}

	/**
	 * Release one advisory lock.
	 *
	 * @param string $name Lock name.
	 * @return void
	 */
	private static function release_named_lock( $name ) {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return;
		}
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}

	/**
	 * The guarded write lock could not be used safely.
	 *
	 * @return WP_Error
	 */
	private static function lock_unavailable() {
		return new WP_Error(
			'iarf_cal_worship_lock_unavailable',
			__( 'The worship links could not be changed safely.', 'iarf-network' ),
			array( 'status' => 503 )
		);
	}

	/**
	 * Staff-only edit projection of every retained relation row.
	 *
	 * Ineligible rows expose only the relation identity and typed language
	 * override so staff can unlink or reconcile them. They never expose draft
	 * Source text, contacts or unpublished offering metadata.
	 *
	 * @param array<int,array<string,mixed>> $relations Raw relation rows.
	 * @return array<int,array<string,mixed>>
	 */
	private static function build_staff_projection( $relations ) {
		$items = IARF_Cal_Worship_Catalogue::fetch();
		$index = array();
		if ( ! is_wp_error( $items ) ) {
			foreach ( $items as $item ) {
				$index[ (int) $item['entity_id'] . ':' . (string) $item['offering_id'] ] = $item;
			}
		}

		$links = array();
		foreach ( (array) $relations as $relation ) {
			$key = (int) $relation['entity_id'] . ':' . (string) $relation['offering_id'];
			if ( isset( $index[ $key ] ) ) {
				$link = self::project_link( $relation, $index[ $key ], true );
				$link['eligible'] = true;
				$links[] = $link;
				continue;
			}
			$links[] = array(
				'entity_id'   => (int) $relation['entity_id'],
				'offering_id' => (string) $relation['offering_id'],
				'languages'   => $relation['languages'] ?? null,
				'eligible'    => false,
			);
		}
		return $links;
	}

	/**
	 * Build one allowlisted public link projection.
	 *
	 * @param array<string,mixed> $relation Stored relation.
	 * @param array<string,mixed> $item     Public catalogue row.
	 * @param bool                $eligible Whether the catalogue row is eligible.
	 * @return array<string,mixed>
	 */
	private static function project_link( $relation, $item, $eligible = true ) {
		$url = static function ( $value ) {
			return function_exists( 'esc_url_raw' ) ? esc_url_raw( (string) $value ) : (string) $value;
		};

		$link = array(
			'entity_id'          => (int) $item['entity_id'],
			'offering_id'        => (string) $item['offering_id'],
			'languages'          => $relation['languages'] ?? null,
			'offering_languages' => isset( $item['languages'] ) && is_array( $item['languages'] ) ? $item['languages'] : array(),
			'organisation_id'    => (int) $item['member_id'],
			'organisation_name'  => (string) $item['member_name'],
			'community_name'     => (string) $item['community_name'],
			'title'              => (string) $item['title'],
			'type'               => (string) $item['type'],
			'country'            => (string) $item['country'],
			'region'             => (string) $item['region'],
			'url'                => $url( $item['url'] ),
			'catalogue_url'      => $url( self::catalogue_url( $item ) ),
			'community_url'      => $url( $item['community_url'] ),
			'organisation_url'   => $url( $item['member_url'] ),
		);
		if ( $eligible ) {
			$link['eligible'] = true;
		}
		return $link;
	}

	/**
	 * Stable public directory backlink for one catalogue offering.
	 *
	 * @param array<string,mixed> $item Public catalogue row.
	 * @return string
	 */
	private static function catalogue_url( $item ) {
		$source = IARF_Cal_Worship_Catalogue::source();
		$base   = null === $source ? null : $source->directory_url();
		if ( null === $base ) {
			$base = function_exists( 'home_url' ) ? (string) home_url( '/online-worship/' ) : '';
		}
		if ( '' === $base ) {
			return '';
		}

		$url = $base;
		if ( function_exists( 'add_query_arg' ) ) {
			$url = add_query_arg(
				array(
					'worship_view'   => 'directory',
					'community'      => (int) $item['entity_id'],
					'offering'       => (string) $item['offering_id'],
					'worship_member' => (int) $item['member_id'],
				),
				$base
			);
		}
		return $url . '#worship-community-' . (int) $item['entity_id'];
	}

	/**
	 * Bounded first-increment schedule contract for a new linked worship series.
	 *
	 * Only weekly, biweekly and triweekly series with an explicit finite end are
	 * accepted. The returned count is authoritative: the create path must
	 * materialise exactly that many dated single occurrences and refuse silent
	 * truncation. Generic (non-linked) recurrence keeps its existing rules.
	 *
	 * @param array<string,mixed> $params            Raw create parameters.
	 * @param string              $first_start_local First occurrence start, local text.
	 * @param DateTimeZone        $event_tz          Event timezone.
	 * @return array{frequency:string,end_type:string,end_date:string|null,occurrences:int,count:int}|WP_Error
	 */
	public static function series_schedule_contract( $params, $first_start_local, $event_tz ) {
		$frequency = sanitize_key( (string) ( $params['recurrence_type'] ?? 'weekly' ) );
		if ( '' === $frequency ) {
			$frequency = 'weekly';
		}
		if ( ! in_array( $frequency, array( 'weekly', 'biweekly', 'triweekly' ), true ) ) {
			return new WP_Error(
				'iarf_cal_worship_series_frequency_unsupported',
				__( 'Linked worship series support only weekly, biweekly and triweekly repetition.', 'iarf-network' ),
				array( 'status' => 400 )
			);
		}

		$end_type = sanitize_key( (string) ( $params['recurrence_end_type'] ?? 'on_date' ) );
		if ( ! in_array( $end_type, array( 'on_date', 'after_occurrences' ), true ) ) {
			return new WP_Error(
				'iarf_cal_worship_series_end_type_invalid',
				__( 'Choose a finite end date or a number of occurrences for the series.', 'iarf-network' ),
				array( 'status' => 400 )
			);
		}

		try {
			$start = new DateTimeImmutable( (string) $first_start_local, $event_tz );
		} catch ( Exception $error ) {
			return new WP_Error(
				'iarf_cal_worship_series_start_invalid',
				__( 'The first series date is invalid.', 'iarf-network' ),
				array( 'status' => 400 )
			);
		}

		$steps       = array( 'weekly' => '+1 week', 'biweekly' => '+2 weeks', 'triweekly' => '+3 weeks' );
		$max         = 100;
		$end_date    = null;
		$occurrences = 0;

		if ( 'after_occurrences' === $end_type ) {
			$raw         = $params['recurrence_occurrences'] ?? null;
			$occurrences = ( is_int( $raw ) && $raw > 0 )
				? $raw
				: ( is_string( $raw ) && preg_match( '/^\d+$/D', trim( $raw ) ) ? (int) trim( $raw ) : 0 );
			if ( $occurrences < 1 || $occurrences > $max ) {
				return new WP_Error(
					'iarf_cal_worship_series_occurrences_invalid',
					__( 'A linked worship series needs between 1 and 100 occurrences.', 'iarf-network' ),
					array( 'status' => 400, 'max' => $max )
				);
			}
		} else {
			$end_date = trim( (string) ( $params['recurrence_end_date'] ?? '' ) );
			$parsed   = DateTimeImmutable::createFromFormat( '!Y-m-d', $end_date, $event_tz );
			$errors   = DateTimeImmutable::getLastErrors();
			if (
				false === $parsed
				|| ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) )
				|| $parsed->format( 'Y-m-d' ) !== $end_date
			) {
				return new WP_Error(
					'iarf_cal_worship_series_end_date_invalid',
					__( 'Enter the series end date as a real calendar date (YYYY-MM-DD).', 'iarf-network' ),
					array( 'status' => 400 )
				);
			}
			if ( $start->format( 'Y-m-d' ) > $end_date ) {
				return new WP_Error(
					'iarf_cal_worship_series_end_before_start',
					__( 'The series end date cannot be before its first date.', 'iarf-network' ),
					array( 'status' => 400 )
				);
			}

			$end    = $parsed->setTime( 23, 59, 59 );
			$cursor = $start;
			while ( $cursor <= $end ) {
				++$occurrences;
				if ( $occurrences > $max ) {
					return new WP_Error(
						'iarf_cal_worship_series_too_long',
						__( 'A linked worship series may not exceed 100 occurrences. Shorten the end date.', 'iarf-network' ),
						array( 'status' => 400, 'max' => $max )
					);
				}
				// Step in local time so every occurrence keeps the same wall clock
				// time across a daylight-saving transition.
				$cursor = $cursor->modify( $steps[ $frequency ] );
			}
			if ( $occurrences < 1 ) {
				return new WP_Error(
					'iarf_cal_worship_series_empty',
					__( 'The series generates no dated occurrences.', 'iarf-network' ),
					array( 'status' => 400 )
				);
			}
		}

		return array(
			'frequency'   => $frequency,
			'end_type'    => $end_type,
			'end_date'    => $end_date,
			'occurrences' => $occurrences,
			'count'       => $occurrences,
		);
	}

	/**
	 * Derive the stable native series identity for one caller retry key.
	 *
	 * The identity is deliberately actor-independent: two actors using the
	 * same key resolve to the same native series, which the create path then
	 * refuses to duplicate. It is site-scoped through the database table prefix
	 * and never exposes the raw key. It matches the existing `rec-` event
	 * identity shape, so no schema change is needed.
	 *
	 * @param string $key Validated caller idempotency key.
	 * @return string|WP_Error
	 */
	public static function series_recurrence_id_for_key( $key ) {
		global $wpdb;

		$key = trim( (string) $key );
		if ( '' === $key ) {
			return new WP_Error(
				'iarf_cal_worship_series_key_invalid',
				__( 'A valid idempotency key is required for a new linked worship series.', 'iarf-network' ),
				array( 'status' => 400 )
			);
		}
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || '' === (string) $wpdb->prefix ) {
			return new WP_Error(
				'iarf_cal_worship_series_state_unavailable',
				__( 'The recurring series could not be identified safely.', 'iarf-network' ),
				array( 'status' => 503 )
			);
		}

		$digest = hash( 'sha256', 'iarf-cal-worship-series|v1|' . (string) $wpdb->prefix . '|' . $key );
		return 'rec-' . substr( $digest, 0, 32 );
	}

	/**
	 * Bounded, checked read of every row that retains one native series identity.
	 *
	 * All statuses and event types count. This is both the fresh-claim fence and
	 * the post-error verification: a failure is reported instead of being
	 * treated as an absent series.
	 *
	 * @param string $recurrence_id Native series identity.
	 * @return array<int,int>|WP_Error Event IDs ordered by start_date and id.
	 */
	public static function series_rows_for_recurrence_id( $recurrence_id ) {
		global $wpdb;

		$recurrence_id = trim( (string) $recurrence_id );
		if ( '' === $recurrence_id ) {
			return array();
		}
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_col' ) ) {
			return new WP_Error(
				'iarf_cal_worship_series_state_unavailable',
				__( 'The recurring series could not be checked safely.', 'iarf-network' ),
				array( 'status' => 503 )
			);
		}

		$wpdb->last_error = '';
		try {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE recurrence_id = %s ORDER BY start_date ASC, id ASC LIMIT 100',
					$wpdb->prefix . 'iarf_cal_events',
					$recurrence_id
				)
			);
		} catch ( Throwable $error ) {
			return new WP_Error(
				'iarf_cal_worship_series_state_unavailable',
				__( 'The recurring series could not be checked safely.', 'iarf-network' ),
				array( 'status' => 503 )
			);
		}
		if ( ! empty( $wpdb->last_error ) || ! is_array( $ids ) ) {
			return new WP_Error(
				'iarf_cal_worship_series_state_unavailable',
				__( 'The recurring series could not be checked safely.', 'iarf-network' ),
				array( 'status' => 503 )
			);
		}

		return array_map( 'intval', $ids );
	}

	/**
	 * Validate the shape of an event write contract without touching the event.
	 *
	 * @param mixed $raw Raw worship_links input.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	public static function normalize_write_links( $raw ) {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
			return new WP_Error(
				'iarf_cal_worship_links_invalid',
				__( 'worship_links must be a list of eligible worship offerings.', 'iarf-network' ),
				array( 'status' => 400 )
			);
		}
		if ( count( $raw ) > IARF_Cal_Worship_Relation::MAX_LINKS ) {
			return new WP_Error(
				'iarf_cal_worship_links_too_many',
				__( 'Too many worship links were supplied.', 'iarf-network' ),
				array( 'status' => 400 )
			);
		}

		$links = array();
		$seen  = array();
		foreach ( $raw as $index => $link ) {
			if ( ! is_array( $link ) || array_is_list( $link ) && array() !== $link ) {
				return new WP_Error(
					'iarf_cal_worship_link_invalid',
					__( 'Each worship link must be an object.', 'iarf-network' ),
					array( 'status' => 400, 'link_index' => $index )
				);
			}
			if ( array_diff( array_keys( $link ), array( 'entity_id', 'offering_id', 'languages' ) ) ) {
				return new WP_Error(
					'iarf_cal_worship_link_unknown_field',
					__( 'A worship link contains an unsupported field.', 'iarf-network' ),
					array( 'status' => 400, 'link_index' => $index )
				);
			}

			$entity_raw = $link['entity_id'] ?? null;
			$entity_id  = is_int( $entity_raw ) ? $entity_raw : ( is_string( $entity_raw ) ? filter_var( $entity_raw, FILTER_VALIDATE_INT ) : false );
			if ( false === $entity_id || $entity_id < 1 ) {
				return new WP_Error(
					'iarf_cal_worship_link_invalid_entity',
					__( 'Each worship link needs a positive entity ID.', 'iarf-network' ),
					array( 'status' => 400, 'link_index' => $index )
				);
			}

			$offering_id = isset( $link['offering_id'] ) && is_string( $link['offering_id'] ) ? trim( $link['offering_id'] ) : '';
			if ( ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $offering_id ) ) {
				return new WP_Error(
					'iarf_cal_worship_link_invalid_offering',
					__( 'Each worship link needs a valid stable offering ID.', 'iarf-network' ),
					array( 'status' => 400, 'link_index' => $index )
				);
			}

			$languages = null;
			if ( array_key_exists( 'languages', $link ) ) {
				if ( ! is_array( $link['languages'] ) || ! array_is_list( $link['languages'] ) ) {
					return new WP_Error(
						'iarf_cal_worship_link_invalid_languages',
						__( 'Occurrence languages must be a list.', 'iarf-network' ),
						array( 'status' => 400, 'link_index' => $index )
					);
				}
				if ( count( $link['languages'] ) > IARF_Cal_Worship_Relation::MAX_LANGUAGES ) {
					return new WP_Error(
						'iarf_cal_worship_link_too_many_languages',
						__( 'Use at most ten language codes for one occurrence.', 'iarf-network' ),
						array( 'status' => 400, 'link_index' => $index )
					);
				}
				$languages = array();
				foreach ( $link['languages'] as $code ) {
					if ( ! is_string( $code ) ) {
						return new WP_Error(
							'iarf_cal_worship_link_invalid_language',
							__( 'Occurrence languages must be supported language codes.', 'iarf-network' ),
							array( 'status' => 400, 'link_index' => $index )
						);
					}
					$code = strtolower( trim( $code ) );
					if ( 'und' === $code || ! preg_match( '/^[a-z]{2,3}$/', $code ) ) {
						return new WP_Error(
							'iarf_cal_worship_link_invalid_language',
							__( 'Occurrence languages must be two- or three-letter codes; "und" cannot be stored.', 'iarf-network' ),
							array( 'status' => 400, 'link_index' => $index )
						);
					}
					if ( ! in_array( $code, $languages, true ) ) {
						$languages[] = $code;
					}
				}
			}

			$key = $entity_id . ':' . $offering_id;
			if ( isset( $seen[ $key ] ) ) {
				return new WP_Error(
					'iarf_cal_worship_link_duplicate',
					__( 'The same worship offering was linked twice.', 'iarf-network' ),
					array( 'status' => 400, 'link_index' => $index )
				);
			}
			$seen[ $key ] = true;

			$links[] = array(
				'entity_id'   => (int) $entity_id,
				'offering_id' => $offering_id,
				'languages'   => $languages,
			);
		}

		return $links;
	}

	/**
	 * Supported relationship target contract for the bounded first increment.
	 *
	 * Link-capable targets are: a new staff-created finite weekly/biweekly/
	 * triweekly series (the create path materialises the same validated set on
	 * every dated occurrence), an individually dated single event, and one
	 * persisted dated single occurrence of a recurring series for explicit
	 * per-date link-only updates. Multi-session parents, sessions and series
	 * conversions remain unsupported. No date or occurrence is invented here.
	 *
	 * @param array<string,mixed> $target Event write context.
	 * @return true|WP_Error
	 */
	public static function target_supports_links( $target ) {
		$event_type   = (string) ( $target['event_type'] ?? '' );
		$parent_id    = (int) ( $target['parent_id'] ?? 0 );
		$has_sessions = ! empty( $target['has_sessions'] )
			|| $parent_id > 0
			|| in_array( $event_type, array( 'parent', 'session' ), true );

		if ( $has_sessions ) {
			return new WP_Error(
				'iarf_cal_worship_links_target_unsupported',
				__( 'Worship links are not supported for multi-session events or sessions. Link each individually dated single occurrence instead.', 'iarf-network' ),
				array( 'status' => 400 )
			);
		}

		$mode          = (string) ( $target['mode'] ?? '' );
		$recurrence_id = trim( (string) ( $target['recurrence_id'] ?? '' ) );

		if ( ! empty( $target['is_recurring'] ) ) {
			// Links belong to a series only at its creation. Rebuilding or
			// converting an existing event would destroy its kept date IDs.
			if ( 'create' !== $mode ) {
				return new WP_Error(
					'iarf_cal_worship_links_target_unsupported',
					__( 'Worship links are set when a series is created, not when an existing event is converted or rebuilt. Create a new linked series instead.', 'iarf-network' ),
					array( 'status' => 400 )
				);
			}
		} elseif ( '' !== $recurrence_id && '' !== $event_type && 'single' !== $event_type ) {
			return new WP_Error(
				'iarf_cal_worship_links_target_unsupported',
				__( 'Worship links can be edited only on an individually dated single occurrence.', 'iarf-network' ),
				array( 'status' => 400 )
			);
		}

		if ( empty( $target['start_date'] ) ) {
			return new WP_Error(
				'iarf_cal_worship_links_target_undated',
				__( 'Worship links require an event with a concrete start date.', 'iarf-network' ),
				array( 'status' => 400 )
			);
		}

		return true;
	}

	/**
	 * Whether any occurrence of a series retains a raw worship relation.
	 *
	 * Unpublished, pending, trashed and catalogue-ineligible rows all count.
	 * A database failure is reported so the caller can fail closed instead of
	 * treating an unknown series as safe to replace.
	 *
	 * @param string $recurrence_id Series identity.
	 * @return bool|WP_Error
	 */
	public static function series_has_raw_links( $recurrence_id ) {
		global $wpdb;

		$recurrence_id = trim( (string) $recurrence_id );
		if ( '' === $recurrence_id ) {
			return false;
		}
		// Without the verified relation store there are no managed links, so a
		// generic series is not blocked by this guard.
		if ( ! IARF_Cal_Worship_Relation::is_available() ) {
			return false;
		}
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return new WP_Error(
				'iarf_cal_worship_series_state_unavailable',
				__( 'The recurring series could not be checked safely.', 'iarf-network' ),
				array( 'status' => 503 )
			);
		}

		$wpdb->last_error = '';
		$found            = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i l INNER JOIN %i e ON e.id = l.event_id WHERE e.recurrence_id = %s LIMIT 1',
				IARF_Cal_Worship_Relation::table(),
				$wpdb->prefix . 'iarf_cal_events',
				$recurrence_id
			)
		);
		if ( '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			return new WP_Error(
				'iarf_cal_worship_series_state_unavailable',
				__( 'The recurring series could not be checked safely.', 'iarf-network' ),
				array( 'status' => 503 )
			);
		}

		return '1' === (string) $found;
	}

	/**
	 * Validate every link against the public eligible catalogue before mutation.
	 *
	 * @param mixed               $raw               Raw input.
	 * @param int                 $event_category_id Effective event category for this write.
	 * @param array<string,mixed> $target            Event write context.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	public static function validate_write_links( $raw, $event_category_id, $target = array() ) {
		$links = self::normalize_write_links( $raw );
		if ( is_wp_error( $links ) ) {
			return $links;
		}

		// Explicit unlink is always a safe metadata removal, including from a
		// legacy linked parent/series row created before this contract.
		if ( ! $links ) {
			return array();
		}

		$target_check = self::target_supports_links( $target );
		if ( is_wp_error( $target_check ) ) {
			return $target_check;
		}

		if ( ! IARF_Cal_Worship_Relation::is_available() ) {
			return new WP_Error(
				'iarf_cal_worship_not_installed',
				__( 'The worship calendar is not available yet.', 'iarf-network' ),
				array( 'status' => 503 )
			);
		}

		$category_id = self::category_id();
		if ( $category_id < 1 || ! self::category_exists( $category_id ) ) {
			return new WP_Error(
				'iarf_cal_worship_not_configured',
				__( 'The worship calendar is not configured.', 'iarf-network' ),
				array( 'status' => 503 )
			);
		}
		if ( (int) $event_category_id !== $category_id ) {
			return new WP_Error(
				'iarf_cal_worship_category_mismatch',
				__( 'Worship links require the configured worship category.', 'iarf-network' ),
				array( 'status' => 409, 'category_id' => $category_id )
			);
		}

		$items = IARF_Cal_Worship_Catalogue::fetch();
		if ( is_wp_error( $items ) ) {
			return $items;
		}

		$index = array();
		foreach ( $items as $item ) {
			if ( ! isset( $item['entity_id'], $item['offering_id'] ) ) {
				continue;
			}
			$index[ (int) $item['entity_id'] . ':' . (string) $item['offering_id'] ] = true;
		}

		foreach ( $links as $index_number => $link ) {
			if ( ! isset( $link['entity_id'], $link['offering_id'] ) ) {
				return new WP_Error(
					'iarf_cal_worship_link_invalid',
					__( 'A worship link is malformed.', 'iarf-network' ),
					array( 'status' => 400, 'link_index' => $index_number )
				);
			}
			$key = $link['entity_id'] . ':' . $link['offering_id'];
			if ( ! isset( $index[ $key ] ) ) {
				return new WP_Error(
					'iarf_cal_worship_unknown_offering',
					__( 'A worship link no longer points at a published eligible offering.', 'iarf-network' ),
					array(
						'status'      => 400,
						'link_index'  => $index_number,
						'entity_id'   => (int) $link['entity_id'],
						'offering_id' => (string) $link['offering_id'],
					)
				);
			}
		}

		return $links;
	}

	/**
	 * Persist one event's validated link set and refresh its projection.
	 *
	 * @param int                          $event_id Event ID.
	 * @param array<int,array<string,mixed>> $links  Validated links.
	 * @return true|WP_Error
	 */
	public static function apply_write_links( $event_id, $links ) {
		if ( ! IARF_Cal_Worship_Relation::is_available() ) {
			return new WP_Error(
				'iarf_cal_worship_not_installed',
				__( 'The worship calendar is not available yet.', 'iarf-network' ),
				array( 'status' => 503 )
			);
		}

		$result = IARF_Cal_Worship_Relation::replace_event_links( $event_id, $links );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		unset( self::$link_projection[ (int) $event_id ] );
		unset( self::$raw_links[ (int) $event_id ] );
		unset( self::$staff_link_projection[ (int) $event_id ] );
		unset( self::$staff_projection_loaded[ (int) $event_id ] );
		return true;
	}

	/**
	 * Remove relations when an event or series is deleted.
	 *
	 * @param array<int,int> $event_ids Event IDs.
	 * @return void
	 */
	public static function delete_event_links( $event_ids ) {
		IARF_Cal_Worship_Relation::delete_for_events( $event_ids );
		foreach ( (array) $event_ids as $event_id ) {
			unset( self::$link_projection[ (int) $event_id ] );
			unset( self::$raw_links[ (int) $event_id ] );
			unset( self::$staff_link_projection[ (int) $event_id ] );
			unset( self::$staff_projection_loaded[ (int) $event_id ] );
		}
	}

	/**
	 * Clear request-local projection state.
	 *
	 * @return void
	 */
	public static function reset_request_cache() {
		self::$link_projection = array();
		self::$raw_links = array();
		self::$staff_link_projection = array();
		self::$staff_projection_loaded = array();
		self::$projection_key = '';
		IARF_Cal_Worship_Catalogue::reset_request_cache();
	}

	/**
	 * Drop projections when the source version, viewer or audience changes.
	 *
	 * @return void
	 */
	private static function sync_projection_key() {
		$key = IARF_Cal_Worship_Catalogue::request_key();
		if ( $key === self::$projection_key ) {
			return;
		}
		self::$link_projection = array();
		self::$raw_links = array();
		self::$staff_link_projection = array();
		self::$staff_projection_loaded = array();
		self::$projection_key = $key;
	}

	/**
	 * Invalidate native public collection cache when the option changes.
	 *
	 * @return void
	 */
	public static function invalidate_event_cache() {
		if ( function_exists( 'iarf_cal_bump_public_cache_version' ) ) {
			iarf_cal_bump_public_cache_version();
		}
	}

	/**
	 * Read a request parameter without assuming a concrete request class.
	 *
	 * @param mixed  $request Request or array.
	 * @param string $key     Parameter.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	private static function request_param( $request, $key, $default ) {
		if ( is_object( $request ) && method_exists( $request, 'get_param' ) ) {
			$value = $request->get_param( $key );
			return null === $value ? $default : $value;
		}
		if ( is_array( $request ) && array_key_exists( $key, $request ) ) {
			return $request[ $key ];
		}
		return $default;
	}

	/**
	 * Validate a positive optional integer query argument.
	 *
	 * @param mixed $value Raw value.
	 * @return true|WP_Error
	 */
	public static function validate_positive_int_arg( $value ) {
		if ( null === $value || '' === $value ) {
			return true;
		}
		if ( is_int( $value ) && $value > 0 ) {
			return true;
		}
		if ( is_string( $value ) && preg_match( '/^[1-9]\d*$/', trim( $value ) ) ) {
			return true;
		}
		return new WP_Error(
			'iarf_cal_worship_invalid_positive_int',
			__( 'Use a positive integer.', 'iarf-network' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Read a bounded positive integer without accepting negatives or fractions.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	private static function positive_int( $value ) {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}
		if ( is_string( $value ) && preg_match( '/^\d+$/', trim( $value ) ) ) {
			return (int) trim( $value );
		}
		return 0;
	}
}

foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $iarf_cal_worship_option_hook ) {
	add_action( $iarf_cal_worship_option_hook . IARF_Cal_Worship_Query::CATEGORY_OPTION, array( 'IARF_Cal_Worship_Query', 'invalidate_event_cache' ), 10, 0 );
}
unset( $iarf_cal_worship_option_hook );
