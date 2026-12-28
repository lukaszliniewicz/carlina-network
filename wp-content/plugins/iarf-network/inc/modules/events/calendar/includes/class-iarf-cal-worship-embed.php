<?php
/**
 * Native Calendar worship embed payload.
 *
 * The containing worship page owns the tabs and shared filters. This class
 * renders the existing single native Calendar instance and returns only the
 * local assets/config needed for a first-tab lazy mount. It never enqueues
 * scripts itself, never creates an iframe and never widens the public scope.
 *
 * @package IARF_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IARF_Cal_Worship_Embed' ) ) {
	/**
	 * Build the native worship Calendar payload.
	 */
	final class IARF_Cal_Worship_Embed {

		/**
		 * Transient holding the default communities-with-dates list.
		 *
		 * @var string
		 */
		private const COMMUNITIES_WITH_DATES_TRANSIENT = 'iarf_cal_worship_community_dates';

		/**
		 * Shared, unprefixed filters accepted from the worship page.
		 *
		 * @var array<int,string>
		 */
		private const FILTER_KEYS = array(
			'search',
			'type',
			'region',
			'country',
			'language',
			'organisation',
			'community',
			'offering',
		);

		/**
		 * Runtime config fields safe for an embedded public request.
		 *
		 * Staff capabilities, group administration, prefilled query emails and
		 * source editing data are deliberately excluded.
		 *
		 * @var array<int,string>
		 */
		private const CONFIG_KEYS = array(
			'rest_url',
			'rest_nonce',
			'is_logged_in',
			'login_url',
			'default_page_url',
			'timezones',
			'design_options',
			'event_page_size',
			'personal_calendar_url',
			'saved_event_url',
			'personal_calendar_page_url',
			'saved_event_ids',
			'organiser_types',
			'locale',
			'i18n',
		);

		/**
		 * Build the payload.
		 *
		 * @param mixed $filters Shared worship filters and optional
		 *                       mode/date/timezone overrides.
		 * @return array<string,mixed>|WP_Error
		 */
		public static function payload( $filters = array() ) {
			if ( ! class_exists( 'IARF_Cal_Display' ) ) {
				return new WP_Error(
					'iarf_cal_worship_embed_unavailable',
					__( 'The Calendar display is not available.', 'iarf-network' ),
					array( 'status' => 503 )
				);
			}

			$input   = is_array( $filters ) ? $filters : array();
			$filters = self::sanitize_filters( $input );
			$mode    = self::sanitize_mode(
				self::first_scalar( $input, array( 'mode', 'worship_mode', 'view' ) )
			);
			$date    = self::sanitize_date(
				self::first_scalar( $input, array( 'date', 'worship_date' ) )
			);
			$zone    = self::sanitize_timezone(
				self::first_scalar( $input, array( 'timezone', 'worship_zone' ) )
			);

			$state = array(
				'date'     => $date,
				'mode'     => $mode,
				'timezone' => $zone,
			);

			$atts = array(
				'view'              => 'list' === $mode ? 'list' : 'calendar',
				'mode'              => 'normal',
				'number'            => -1,
				'category'          => '',
				'organiser'         => '',
				'working_group'     => '',
				'hide_menu'         => false,
				'organiser_type'    => '',
				'before_text'       => '',
				'show_past_events'  => false,
				'past_events_per_page' => 6,
				'preset'            => 'worship',
				'embedded'          => true,
			);

			$display = new IARF_Cal_Display();
			$html    = $display->render( $atts );

			if ( ! is_string( $html ) || '' === trim( $html ) ) {
				return new WP_Error(
					'iarf_cal_worship_embed_render_failed',
					__( 'The Calendar could not be rendered.', 'iarf-network' ),
					array( 'status' => 503 )
				);
			}

			$assets = self::assets();
			if ( is_wp_error( $assets ) ) {
				return $assets;
			}

			$default_page_id = (int) get_option( 'iarf_cal_default_page', 0 );
			$config          = self::runtime_config( $default_page_id );

			$config['preset']      = 'worship';
			$config['embedded']    = true;
			$config['filters']     = $filters;
			$config['state']       = $state;
			$config['i18n']        = self::script_locale_data();

			return array(
				'view'    => 'calendar',
				'html'    => $html,
				'assets'  => $assets,
				'config'  => $config,
			);
		}

		/**
		 * Worship source entity IDs with at least one upcoming eligible worship date.
		 *
		 * Eligibility is the public preset=worship view: an approved, public
		 * (no allowed-user or working-group restriction), dated single event
		 * in the configured worship category, linked through the worship
		 * relations to a published eligible catalogue offering. The Relations
		 * Manager calls this with no arguments and expects int[].
		 *
		 * The result is cached in a transient for five minutes. The default
		 * (no-argument) entry is deleted by invalidate_communities_with_dates_cache()
		 * whenever a calendar event or a worship link changes; an explicit
		 * $now gets its own dated key and simply expires with the same TTL.
		 *
		 * @param mixed $now Upcoming means start_date after this instant (UTC
		 *                   mysql string, timestamp or DateTimeInterface);
		 *                   null means the current time.
		 * @return array<int,int> Sorted unique positive entity IDs.
		 */
		public static function communities_with_dates( $now = null ) {
			$cutoff        = self::communities_cutoff_mysql( $now );
			$transient_key = self::communities_transient_key( $now, $cutoff );

			if ( function_exists( 'get_transient' ) ) {
				$cached = get_transient( $transient_key );
				if ( is_array( $cached ) ) {
					return self::normalize_community_ids( $cached );
				}
			}

			$result = self::communities_with_dates_query( $cutoff );
			if ( null === $result ) {
				// An unavailable store or a refused audience is not an answer to
				// cache: it would hide every community's dates for everyone.
				return array();
			}

			if ( function_exists( 'set_transient' ) ) {
				$ttl = defined( 'MINUTE_IN_SECONDS' ) ? 5 * MINUTE_IN_SECONDS : 300;
				set_transient( $transient_key, $result, $ttl );
			}

			return $result;
		}

		/**
		 * Drop the cached default communities-with-dates list.
		 *
		 * Registered below on the existing iarf_calendar_event_changed and
		 * iarf_calendar_worship_links_changed actions, which fire only after
		 * the underlying rows commit.
		 *
		 * @return void
		 */
		public static function invalidate_communities_with_dates_cache() {
			if ( function_exists( 'delete_transient' ) ) {
				delete_transient( self::COMMUNITIES_WITH_DATES_TRANSIENT );
			}
		}

		/**
		 * One bounded query for the communities with an upcoming eligible date.
		 *
		 * @param string $cutoff UTC mysql datetime; starts must be after it.
		 * @return array<int,int>|null Sorted unique entity IDs, or null when the
		 *                             Calendar could not answer (no database, the
		 *                             worship store or catalogue unavailable, or
		 *                             the audience refused), which is not cached.
		 */
		private static function communities_with_dates_query( $cutoff ) {
			global $wpdb;

			if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_col' ) ) {
				return null;
			}
			if ( ! class_exists( 'IARF_Cal_Worship_Catalogue' ) || ! class_exists( 'IARF_Cal_Worship_Query' ) || ! class_exists( 'IARF_Cal_Worship_Relation' ) ) {
				return null;
			}
			if ( is_wp_error( IARF_Cal_Worship_Catalogue::audience_check() ) || ! IARF_Cal_Worship_Relation::is_available() ) {
				return null;
			}

			$category_id = IARF_Cal_Worship_Query::category_id();
			if ( $category_id < 1 || ! IARF_Cal_Worship_Query::category_exists( $category_id ) ) {
				return array();
			}

			$items = IARF_Cal_Worship_Catalogue::fetch();
			if ( is_wp_error( $items ) ) {
				return null;
			}

			$tuples = array();
			$index  = array();
			$params = array( $wpdb->prefix . 'iarf_cal_events', IARF_Cal_Worship_Relation::table(), $category_id, $cutoff );
			foreach ( $items as $item ) {
				$entity_id   = (int) ( $item['entity_id'] ?? 0 );
				$offering_id = (string) ( $item['offering_id'] ?? '' );
				$key         = $entity_id . ':' . $offering_id;
				if ( $entity_id < 1 || '' === $offering_id || isset( $index[ $key ] ) ) {
					continue;
				}
				$index[ $key ] = true;
				$tuples[]      = '(%d, %s)';
				$params[]      = $entity_id;
				$params[]      = $offering_id;
			}
			if ( ! $tuples ) {
				return array();
			}

			$sql = "SELECT DISTINCT r.entity_id
				FROM %i e
				INNER JOIN %i r ON r.event_id = e.id
				WHERE e.category_id = %d AND e.status = 'approved'
				AND (e.allowed_users IS NULL OR e.allowed_users = '')
				AND (e.working_group_id IS NULL OR e.working_group_id = 0)
				AND e.start_date IS NOT NULL
				AND (e.event_type IS NULL OR e.event_type = '' OR e.event_type = 'single')
				AND e.start_date > %s
				AND (r.entity_id, r.offering_id) IN (" . implode( ', ', $tuples ) . ')
				ORDER BY r.entity_id ASC';
			$rows = $wpdb->get_col( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL contains only fixed clauses and bounded %i/%d/%s placeholders, as in the worship facet projection.
			if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				return null;
			}

			return self::normalize_community_ids( $rows );
		}

		/**
		 * Normalize raw entity IDs to sorted unique positive ints.
		 *
		 * @param array<int,mixed> $ids Raw IDs from the database or the cache.
		 * @return array<int,int>
		 */
		private static function normalize_community_ids( $ids ) {
			$unique = array();
			foreach ( (array) $ids as $id ) {
				$id = is_scalar( $id ) ? (int) $id : 0;
				if ( $id > 0 ) {
					$unique[ $id ] = $id;
				}
			}
			$ids = array_values( $unique );
			sort( $ids, SORT_NUMERIC );
			return $ids;
		}

		/**
		 * Transient key for one cutoff; the no-argument default shares one key
		 * so the invalidation hook can delete exactly that entry.
		 *
		 * @param mixed  $now    Caller-supplied cutoff, or null for now.
		 * @param string $cutoff Normalized UTC mysql cutoff.
		 * @return string
		 */
		private static function communities_transient_key( $now, $cutoff ) {
			if ( null === $now ) {
				return self::COMMUNITIES_WITH_DATES_TRANSIENT;
			}
			return self::COMMUNITIES_WITH_DATES_TRANSIENT . '_' . substr( hash( 'sha256', $cutoff ), 0, 12 );
		}

		/**
		 * Normalize the upcoming cutoff to a UTC mysql datetime string.
		 *
		 * @param mixed $now Null, timestamp, mysql string or DateTimeInterface.
		 * @return string
		 */
		private static function communities_cutoff_mysql( $now ) {
			if ( $now instanceof DateTimeInterface ) {
				return DateTimeImmutable::createFromInterface( $now )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			}
			if ( is_int( $now ) || is_float( $now ) ) {
				return gmdate( 'Y-m-d H:i:s', (int) $now );
			}
			if ( is_string( $now ) ) {
				$value = trim( $now );
				if ( preg_match( '/^-?\d+$/', $value ) ) {
					return gmdate( 'Y-m-d H:i:s', (int) $value );
				}
				if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $value, $matches )
					&& checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] )
					&& (int) $matches[4] <= 23 && (int) $matches[5] <= 59 && (int) $matches[6] <= 59 ) {
					return $value;
				}
				$timestamp = strtotime( $value );
				if ( false !== $timestamp ) {
					return gmdate( 'Y-m-d H:i:s', $timestamp );
				}
			}
			if ( function_exists( 'current_time' ) ) {
				return (string) current_time( 'mysql', true );
			}
			return gmdate( 'Y-m-d H:i:s' );
		}

		/**
		 * Sanitize the shared filter set and the optional tab state overrides.
		 *
		 * Both unprefixed and worship_* keys are accepted so the worship endpoint can
		 * pass either its public contract or an already-adapted query.
		 *
		 * @param mixed $input Raw payload filters.
		 * @return array<string,string>
		 */
		private static function sanitize_filters( $input ) {
			$input   = is_array( $input ) ? $input : array();
			$filters = array_fill_keys( self::FILTER_KEYS, '' );

			$filters['search'] = self::text( self::first_scalar( $input, array( 'search', 'worship_search' ) ), 160 );

			$type = strtolower( self::text( self::first_scalar( $input, array( 'type', 'worship_type' ) ), 40 ) );
			$filters['type'] = in_array( $type, array( 'live_meeting', 'live_broadcast', 'recording' ), true ) ? $type : '';

			$region = strtolower( self::text( self::first_scalar( $input, array( 'region', 'worship_region' ) ), 60 ) );
			$filters['region'] = preg_match( '/^[a-z0-9-]+$/', $region ) ? $region : '';

			$country = strtoupper( self::text( self::first_scalar( $input, array( 'country', 'worship_country' ) ), 2 ) );
			$filters['country'] = preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '';

			$language = strtolower( self::text( self::first_scalar( $input, array( 'language', 'worship_language' ) ), 3 ) );
			$filters['language'] = preg_match( '/^(und|[a-z]{2,3})$/', $language ) ? $language : '';

			$filters['organisation'] = self::positive_id( self::first_scalar( $input, array( 'organisation', 'worship_organisation' ) ) );
			$filters['community']    = self::positive_id( self::first_scalar( $input, array( 'community', 'worship_community' ) ) );

			$offering = self::text( self::first_scalar( $input, array( 'offering', 'worship_offering' ) ), 64 );
			$filters['offering'] = $filters['community'] ? preg_replace( '/[<>"\']/', '', $offering ) : '';

			return $filters;
		}

		/**
		 * Read the first available scalar value.
		 *
		 * @param array<string,mixed> $input    Input map.
		 * @param array<int,string>   $keys     Candidate keys.
		 * @return string
		 */
		private static function first_scalar( $input, $keys ) {
			foreach ( $keys as $key ) {
				if ( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ) {
					return (string) $input[ $key ];
				}
			}
			return '';
		}

		/**
		 * Bound text and remove control characters.
		 *
		 * @param mixed $value     Raw value.
		 * @param int   $max_length Maximum length.
		 * @return string
		 */
		private static function text( $value, $max_length ) {
			$value = is_scalar( $value ) ? (string) $value : '';
			$value = trim( preg_replace( '/[\x00-\x1F\x7F]/', '', $value ) );
			return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max_length, 'UTF-8' ) : substr( $value, 0, $max_length );
		}

		/**
		 * Positive canonical integer as a string, or an empty value.
		 *
		 * @param mixed $value Raw value.
		 * @return string
		 */
		private static function positive_id( $value ) {
			if ( is_int( $value ) ) {
				return $value > 0 ? (string) $value : '';
			}
			$value = is_string( $value ) ? trim( $value ) : '';
			return preg_match( '/^\d+$/', $value ) && (int) $value > 0 ? (string) (int) $value : '';
		}

		/**
		 * Normalize the Calendar display mode.
		 *
		 * @param mixed $mode Raw mode.
		 * @return string
		 */
		private static function sanitize_mode( $mode ) {
			$mode = strtolower( self::text( $mode, 20 ) );
			return 'calendar' === $mode ? 'calendar' : 'list';
		}

		/**
		 * Validate an inclusive YYYY-MM-DD date.
		 *
		 * @param mixed $date Raw date.
		 * @return string
		 */
		private static function sanitize_date( $date ) {
			$date = self::text( $date, 10 );
			if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $matches ) ) {
				return '';
			}
			return checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] ) ? $date : '';
		}

		/**
		 * Accept only the native timezone modes or a known IANA identifier.
		 *
		 * @param mixed $zone Raw zone.
		 * @return string
		 */
		private static function sanitize_timezone( $zone ) {
			$zone = self::text( $zone, 64 );
			if ( in_array( $zone, array( 'browser_detected', 'event_local', 'UTC' ), true ) ) {
				return $zone;
			}
			$canonical_zone = iarf_canonical_iana_timezone( $zone );
			if ( '' !== $canonical_zone ) {
				return $canonical_zone;
			}
			return 'browser_detected';
		}

		/**
		 * Runtime data shared with the native Calendar app.
		 *
		 * @param int $default_page_id Calendar default page ID.
		 * @return array<string,mixed>
		 */
		private static function runtime_config( $default_page_id ) {
			$source = function_exists( 'iarf_cal_get_frontend_script_data' )
				? iarf_cal_get_frontend_script_data( $default_page_id )
				: array();

			$config = array();
			foreach ( self::CONFIG_KEYS as $key ) {
				if ( array_key_exists( $key, (array) $source ) ) {
					$config[ $key ] = $source[ $key ];
				}
			}
			return $config;
		}

		/**
		 * Read the selected locale's Jed catalogue for the Calendar script.
		 *
		 * Mirrors the catalogue path that iarf_locale_script_file_v1() resolves
		 * for the 'iarf-cal-script' handle, whose directory is the Network
		 * plugin's languages directory (inc/localisation.php:
		 * dirname( __DIR__ ) . '/languages').
		 *
		 * @return array<string,mixed>
		 */
		private static function script_locale_data() {
			if ( ! function_exists( 'iarf_locale_selected_v1' ) ) {
				return array();
			}

			$locale = iarf_locale_selected_v1();
			if ( 'en_US' === $locale ) {
				return array();
			}

			$file = dirname( __DIR__, 5 ) . '/languages/iarf-network-' . $locale . '-iarf-cal-script.json';
			if ( ! is_readable( $file ) ) {
				return array();
			}

			$contents = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A plugin-owned local catalogue.
			if ( ! is_string( $contents ) ) {
				return array();
			}

			$data = json_decode( $contents, true );
			if ( ! is_array( $data ) ) {
				return array();
			}

			$messages = $data['locale_data']['iarf-network'] ?? $data['locale_data']['messages'] ?? array();
			if ( ! is_array( $messages ) ) {
				return array();
			}

			if ( isset( $messages[''] ) && is_array( $messages[''] ) ) {
				$messages['']['domain'] = 'iarf-network';
			}

			return $messages;
		}

		/**
		 * Local, known asset URLs. No caller-supplied URLs are accepted.
		 *
		 * @return array<string,array<int,string>>|WP_Error
		 */
		private static function assets() {
			$index_asset = IARF_CAL_PLUGIN_DIR . 'build/index.asset.php';
			$script_file = IARF_CAL_PLUGIN_DIR . 'build/index.js';
			$style_file  = is_rtl() && file_exists( IARF_CAL_PLUGIN_DIR . 'build/index-rtl.css' )
				? IARF_CAL_PLUGIN_DIR . 'build/index-rtl.css'
				: IARF_CAL_PLUGIN_DIR . 'build/index.css';

			if ( ! file_exists( $index_asset ) || ! file_exists( $script_file ) || ! file_exists( $style_file ) ) {
				return new WP_Error(
					'iarf_cal_worship_embed_assets_missing',
					__( 'The Calendar assets are not available.', 'iarf-network' ),
					array( 'status' => 503 )
				);
			}

			$asset = include $index_asset;
			$asset = is_array( $asset ) ? $asset : array();
			$version = isset( $asset['version'] ) && is_scalar( $asset['version'] )
				? (string) $asset['version']
				: IARF_CAL_VERSION;
			$dependencies = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] )
				? $asset['dependencies']
				: array();

			// The embed builds the config in PHP, so it must ship the Jed bridge
			// for the Calendar app even when only the runtime data is used.
			$dependencies = array_values( array_unique( array_merge( $dependencies, array( 'wp-i18n' ) ) ) );

			$styles = array(
				self::versioned_url( IARF_CAL_PLUGIN_URL . ( is_rtl() ? 'build/index-rtl.css' : 'build/index.css' ), $version ),
				self::versioned_url( IARF_CAL_PLUGIN_URL . 'assets/css/iarf-cal-appearance.css', IARF_CAL_VERSION ),
			);

			$scripts = self::dependency_script_urls( $dependencies );
			$scripts[] = self::versioned_url( IARF_CAL_PLUGIN_URL . 'build/index.js', $version );

			return array(
				'styles'  => array_values( array_unique( $styles ) ),
				'scripts' => array_values( array_unique( $scripts ) ),
			);
		}

		/**
		 * Resolve registered WordPress script dependencies in load order.
		 *
		 * @param array<int,string> $dependencies Dependency handles.
		 * @return array<int,string>
		 */
		private static function dependency_script_urls( $dependencies ) {
			if ( ! function_exists( 'wp_scripts' ) || ! $dependencies ) {
				return array();
			}

			$wp_scripts = wp_scripts();
			$seen       = array();
			$urls       = array();

			foreach ( $dependencies as $handle ) {
				self::collect_script_url( $handle, $wp_scripts, $seen, $urls );
			}

			return $urls;
		}

		/**
		 * Depth-first dependency traversal.
		 *
		 * @param mixed               $handle     Script handle.
		 * @param WP_Scripts          $wp_scripts Script registry.
		 * @param array<string,bool>  $seen       Handles already visited.
		 * @param array<int,string>   $urls       Collected absolute URLs.
		 * @return void
		 */
		private static function collect_script_url( $handle, $wp_scripts, &$seen, &$urls ) {
			if ( ! is_string( $handle ) || '' === $handle || isset( $seen[ $handle ] ) ) {
				return;
			}
			$seen[ $handle ] = true;
			$registered = $wp_scripts->registered[ $handle ] ?? null;
			if ( ! $registered ) {
				return;
			}
			if ( ! empty( $registered->deps ) ) {
				foreach ( (array) $registered->deps as $dependency ) {
					self::collect_script_url( $dependency, $wp_scripts, $seen, $urls );
				}
			}
			if ( empty( $registered->src ) ) {
				return;
			}
			$url = (string) $registered->src;
			if ( 0 === strpos( $url, '//' ) ) {
				$url = set_url_scheme( $url );
			} elseif ( 0 !== strpos( $url, 'http' ) ) {
				$url = site_url( $url );
			}
			$version = isset( $registered->ver ) ? (string) $registered->ver : '';
			$urls[]   = self::versioned_url( $url, $version );
		}

		/**
		 * Add a version query argument to a local absolute URL.
		 *
		 * @param string $url     Absolute URL.
		 * @param string $version Asset version.
		 * @return string
		 */
		private static function versioned_url( $url, $version ) {
			$url = esc_url_raw( $url );
			return '' === $version ? $url : esc_url_raw( add_query_arg( 'ver', $version, $url ) );
		}
	}
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'iarf_calendar_event_changed', array( 'IARF_Cal_Worship_Embed', 'invalidate_communities_with_dates_cache' ), 10, 0 );
	add_action( 'iarf_calendar_worship_links_changed', array( 'IARF_Cal_Worship_Embed', 'invalidate_communities_with_dates_cache' ), 10, 0 );
}
