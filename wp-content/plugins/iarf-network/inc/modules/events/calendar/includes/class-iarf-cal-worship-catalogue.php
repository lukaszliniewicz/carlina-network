<?php
/**
 * Read-only adapter for the worship catalogue that a site supplies.
 *
 * Network never owns the offerings and never reads drafts. This class asks the
 * worship source for its public catalogue, enforces the source's audience
 * first, and normalizes the bounded published offerings into link tuples the
 * Calendar relation and query layers can use without per-event remote requests.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-iarf-cal-worship-source.php';

final class IARF_Cal_Worship_Catalogue {

	/**
	 * The supplier of the worship catalogue: the site's answer to the iarf_cal_worship_source filter.
	 *
	 * @return IARF_Cal_Worship_Source|null Null when nothing supplies a catalogue.
	 */
	public static function source() {
		/**
		 * Supplies the online worship catalogue that the calendar shows and links its events to.
		 *
		 * Return an object that implements IARF_Cal_Worship_Source. Without one the calendar shows no worship. Its
		 * methods, and what null means where a method may return it:
		 * - cache_version(): a text that changes when the catalogue changes, or '' when the source has none.
		 * - current_user_can_view(): whether the viewer may read the catalogue.
		 * - catalogue(): the published services by community, in the shape the interface describes, or a WP_Error.
		 * - normalize_region(): the slug for a region. Null: the calendar uses sanitize_key().
		 * - search_text(): a text prepared for searching. Null: the calendar lowers its case and drops accents.
		 * - country_name(): the name for a two-letter country code. Null: PHP's own name, or else the code.
		 * - directory_url(): the address of the public directory. Null: /online-worship/ on this site.
		 * - catalogue_url(): the REST address of the catalogue. Null: no form for regular services.
		 * - has_directory_view(): whether the source has a directory view. False: no form for regular services.
		 * - is_room_or_secret_url() and text_contains_room_or_secret(): whether an address or a text gives away a
		 *   meeting room or a passcode. Null: the calendar checks it itself.
		 *
		 * @param IARF_Cal_Worship_Source|null $source The source, null until a site supplies one.
		 */
		$source = apply_filters( 'iarf_cal_worship_source', null );
		return $source instanceof IARF_Cal_Worship_Source ? $source : null;
	}

	/**
	 * Whether anything supplies the worship catalogue. The calendar shows and stores worship only then.
	 *
	 * @return bool
	 */
	public static function available() {
		return null !== self::source();
	}

	/**
	 * The worship flag the front end reads (worship_available in its settings). wp_localize_script turns a boolean into
	 * a string, so the flag is '1' or '' and the script compares it with '1'. It is the same for every visitor.
	 *
	 * @return string '1' when a catalogue supplies worship, otherwise ''.
	 */
	public static function frontend_flag() {
		return self::available() ? '1' : '';
	}

	/**
	 * Whether a calendar preset must render nothing. The worship calendar shows itself only when a catalogue supplies it.
	 *
	 * @param mixed $preset Resolved preset attribute.
	 * @return bool
	 */
	public static function hides_preset( $preset ) {
		return 'worship' === $preset && ! self::available();
	}

	const TYPES = array( 'live_meeting', 'live_broadcast', 'recording' );

	/** @var array<int,array<string,mixed>>|WP_Error|null */
	private static $request_items = null;

	/** @var string */
	private static $request_items_key = '';

	/**
	 * The source's cache version. Network includes it in its own cache key so a
	 * publication, language or geography change cannot serve a stale worship
	 * collection from the native Calendar object cache.
	 *
	 * @return string Empty when the source has no version.
	 */
	public static function cache_version() {
		$source = self::source();
		return null === $source ? '' : $source->cache_version();
	}

	/**
	 * Enforce the source's audience before any of its catalogue is read.
	 *
	 * @return true|WP_Error
	 */
	public static function audience_check() {
		$source = self::source();
		if ( null === $source ) {
			return new WP_Error(
				'iarf_cal_worship_rm_unavailable',
				__( 'The worship directory is temporarily unavailable.', 'iarf-network' ),
				array( 'status' => 503 )
			);
		}
		if ( ! $source->current_user_can_view() ) {
			return new WP_Error(
				'iarf_cal_worship_forbidden',
				__( 'You cannot view the worship directory.', 'iarf-network' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}
		return true;
	}

	/**
	 * Request-local memo key for the source's version, the current user and the audience.
	 *
	 * @return string
	 */
	public static function request_key() {
		$audience = self::audience_check();
		return self::request_key_for( ! is_wp_error( $audience ) );
	}

	/**
	 * Build the request-local memo key from the source's version, current user and audience.
	 *
	 * @param bool $allowed Whether the current viewer may read the directory.
	 * @return string
	 */
	private static function request_key_for( $allowed ) {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return self::cache_version() . '|' . $user_id . '|' . ( $allowed ? 'allowed' : 'denied' );
	}

	/**
	 * Read the published catalogue, rechecking the audience on every access.
	 *
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	public static function fetch() {
		$audience = self::audience_check();
		if ( is_wp_error( $audience ) ) {
			// A batch or long worker can change settings between calls. Never
			// serve a previously allowed catalogue after the audience closes.
			self::$request_items = null;
			self::$request_items_key = '';
			return $audience;
		}

		$request_key = self::request_key_for( true );
		if ( null !== self::$request_items && $request_key === self::$request_items_key ) {
			return self::$request_items;
		}
		self::$request_items = null;
		self::$request_items_key = '';

		$source = self::source();
		if ( null !== $source ) {
			$catalogue = $source->catalogue();
			if ( is_wp_error( $catalogue ) ) {
				$error = new WP_Error(
					'iarf_cal_worship_rm_unavailable',
					__( 'The worship directory is temporarily unavailable.', 'iarf-network' ),
					array( 'status' => 503 )
				);
				self::$request_items = $error;
				return $error;
			}
			$items = self::normalize_catalogue( $catalogue );
		} else {
			return new WP_Error(
				'iarf_cal_worship_rm_unavailable',
				__( 'The worship directory is temporarily unavailable.', 'iarf-network' ),
				array( 'status' => 503 )
			);
		}

		self::$request_items = $items;
		self::$request_items_key = $request_key;
		return $items;
	}

	/**
	 * Reset request-local state. Tests and long-running workers use this.
	 *
	 * @return void
	 */
	public static function reset_request_cache() {
		self::$request_items = null;
		self::$request_items_key = '';
	}

	/**
	 * Normalize either the in-process projection or the documented collection
	 * response into one published offering per tuple.
	 *
	 * @param mixed $catalogue The source's catalogue.
	 * @return array<int,array<string,mixed>>
	 */
	public static function normalize_catalogue( $catalogue ) {
		if ( ! is_array( $catalogue ) ) {
			return array();
		}

		$raw_items = array();
		if ( isset( $catalogue['groups'] ) && is_array( $catalogue['groups'] ) ) {
			foreach ( $catalogue['groups'] as $group ) {
				if ( ! is_array( $group ) || ! isset( $group['communities'] ) || ! is_array( $group['communities'] ) ) {
					continue;
				}
				$member = $group;
				unset( $member['communities'] );
				foreach ( $group['communities'] as $community ) {
					$raw_items[] = array(
						'member'    => $member,
						'community' => $community,
					);
				}
			}
		} elseif ( isset( $catalogue['items'] ) && is_array( $catalogue['items'] ) ) {
			$raw_items = $catalogue['items'];
		} elseif ( array_is_list( $catalogue ) ) {
			$raw_items = $catalogue;
		}

		$items = array();
		foreach ( $raw_items as $raw ) {
			foreach ( self::normalize_item( $raw ) as $normalized ) {
				$items[] = $normalized;
			}
		}
		return $items;
	}

	/**
	 * Normalize one member/community pair into one row per published offering.
	 *
	 * @param mixed $raw Raw projection item.
	 * @return array<int,array<string,mixed>>
	 */
	private static function normalize_item( $raw ) {
		if ( ! is_array( $raw ) || ! isset( $raw['community'] ) || ! is_array( $raw['community'] ) ) {
			return array();
		}

		$member    = isset( $raw['member'] ) && is_array( $raw['member'] ) ? $raw['member'] : array();
		$community = $raw['community'];
		$entity_id = (int) ( $community['id'] ?? 0 );
		$member_id = (int) ( $member['id'] ?? 0 );
		if ( $entity_id < 1 || $member_id < 1 ) {
			return array();
		}

		$entries = isset( $community['entries'] ) && is_array( $community['entries'] ) ? $community['entries'] : array();
		$country = strtoupper( trim( (string) ( $community['country'] ?? '' ) ) );
		$region  = self::normalize_region( (string) ( $community['region'] ?? '' ) );
		$member_name    = (string) ( $member['name'] ?? '' );
		$member_name_en = (string) ( $member['name_en'] ?? '' );
		$community_name    = (string) ( $community['name'] ?? '' );
		$community_name_en = (string) ( $community['name_en'] ?? '' );
		$country_name      = (string) ( $community['country_name'] ?? '' );
		$region_name       = (string) ( $community['region_name'] ?? '' );
		$member_url        = (string) ( $member['profile_url'] ?? '' );
		$community_url     = (string) ( $community['profile_url'] ?? '' );

		$host_text = self::search_text(
			implode(
				' ',
				array(
					$member_name,
					$member_name_en,
					$community_name,
					$community_name_en,
					$country_name,
					$region_name,
				)
			)
		);

		$items = array();
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$offering_id = (string) ( $entry['id'] ?? '' );
			$type        = (string) ( $entry['type'] ?? '' );
			if ( '' === $offering_id || ! in_array( $type, self::TYPES, true ) ) {
				continue;
			}
			$entry_text = self::search_text(
				implode(
					' ',
					array(
						(string) ( $entry['title'] ?? '' ),
						(string) ( $entry['instructions'] ?? '' ),
						(string) ( $entry['schedule'] ?? '' ),
						(string) ( $entry['language'] ?? '' ),
						(string) ( $entry['host'] ?? '' ),
					)
				)
			);

			$items[] = array(
				'entity_id'          => $entity_id,
				'member_id'          => $member_id,
				'offering_id'        => $offering_id,
				'type'               => $type,
				'languages'          => self::normalize_languages( $entry['languages'] ?? array() ),
				'title'              => (string) ( $entry['title'] ?? '' ),
				'member_name'        => $member_name,
				'community_name'     => $community_name,
				'country'            => $country,
				'region'             => $region,
				'country_name'       => $country_name,
				'region_name'        => $region_name,
				'url'                => (string) ( $entry['url'] ?? '' ),
				'member_url'         => $member_url,
				'community_url'      => $community_url,
				'host_search_text'   => $host_text,
				'entry_search_text'  => $entry_text,
			);
		}
		return $items;
	}

	/**
	 * Apply only the filters on catalogue fields to published offerings.
	 *
	 * Language is deliberately not applied here because a per-occurrence
	 * relation override can change the effective language of the same link.
	 *
	 * @param array<int,array<string,mixed>> $items   Normalized catalogue.
	 * @param array<string,mixed>            $filters Normalized Network filters.
	 * @return array<int,array<string,mixed>>
	 */
	public static function filter( $items, $filters ) {
		$needle  = self::search_text( (string) ( $filters['search'] ?? '' ) );
		$type    = (string) ( $filters['type'] ?? '' );
		$region  = self::normalize_region( (string) ( $filters['region'] ?? '' ) );
		$country = strtoupper( trim( (string) ( $filters['country'] ?? '' ) ) );
		$org     = (int) ( $filters['organisation'] ?? 0 );
		$comm    = (int) ( $filters['community'] ?? 0 );
		$offering = (string) ( $filters['offering'] ?? '' );

		$matched = array();
		foreach ( $items as $item ) {
			if ( $org > 0 && (int) $item['member_id'] !== $org ) {
				continue;
			}
			if ( $comm > 0 && (int) $item['entity_id'] !== $comm ) {
				continue;
			}
			if ( '' !== $offering && (string) $item['offering_id'] !== $offering ) {
				continue;
			}
			if ( '' !== $type && (string) $item['type'] !== $type ) {
				continue;
			}
			if ( '' !== $region && (string) $item['region'] !== $region ) {
				continue;
			}
			if ( '' !== $country && (string) $item['country'] !== $country ) {
				continue;
			}
			if ( '' !== $needle ) {
				$host_match  = false !== strpos( (string) $item['host_search_text'], $needle );
				$entry_match = false !== strpos( (string) $item['entry_search_text'], $needle );
				if ( ! $host_match && ! $entry_match ) {
					continue;
				}
			}
			$matched[] = $item;
		}
		return $matched;
	}

	/**
	 * Normalize a bounded language list from the published catalogue.
	 *
	 * The source decides which codes it supports. Calendar accepts two-letter
	 * ISO 639-1 codes and reviewed three-letter ISO 639-3 codes, but never the
	 * query-only "und" sentinel.
	 *
	 * @param mixed $languages Raw code list.
	 * @return array<int,string>
	 */
	public static function normalize_languages( $languages ) {
		if ( ! is_array( $languages ) ) {
			return array();
		}
		$codes = array();
		foreach ( $languages as $code ) {
			if ( ! is_string( $code ) ) {
				continue;
			}
			$code = strtolower( trim( $code ) );
			if ( 'und' !== $code && preg_match( '/^[a-z]{2,3}$/', $code ) && ! in_array( $code, $codes, true ) ) {
				$codes[] = $code;
			}
			if ( count( $codes ) >= IARF_Cal_Worship_Relation::MAX_LANGUAGES ) {
				break;
			}
		}
		return $codes;
	}

	/**
	 * Normalize a region slug as the source does, or by the calendar's own rule.
	 *
	 * @param string $region Raw region.
	 * @return string
	 */
	public static function normalize_region( $region ) {
		$region = trim( (string) $region );
		if ( '' === $region ) {
			return '';
		}
		$source     = self::source();
		$normalised = null === $source ? null : $source->normalize_region( $region );
		if ( null !== $normalised ) {
			return $normalised;
		}
		return sanitize_key( $region );
	}

	/**
	 * Accent-insensitive public search folding, the source's own where it has one.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function search_text( $text ) {
		$source = self::source();
		$folded = null === $source ? null : $source->search_text( (string) $text );
		if ( null !== $folded ) {
			return $folded;
		}
		$text = function_exists( 'remove_accents' ) ? remove_accents( (string) $text ) : (string) $text;
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}
}
