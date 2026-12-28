<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../../class-database-transaction-control.php';
require_once dirname( __DIR__ ) . '/class-lms-catalogue-text-localiser.php';

/**
 * Owns the global catalogue header settings and its public image reference.
 */
final class IARF_LMS_Catalogue_Header_Service {
	const OPTION_NAME = 'iarf_lms_catalogue_header';
	const REFERENCE_TYPE = 'lms_catalogue';
	const REFERENCE_ID = 1;
	const REFERENCE_SUB_ID = 0;
	const REFERENCE_ROLE = 'header_cover';
	const DEFAULT_TITLE = 'E-Learning Platform';
	const DEFAULT_OVERLAY_COLOR = '#000000';
	const DEFAULT_OVERLAY_INTENSITY = 80;
	const MAX_TITLE_BYTES = 800;
	const MAX_TITLE_CHARACTERS = 200;

	/**
	 * Public, failure-tolerant settings projection.
	 *
	 * @param string $language Language the page asked for (`lang`), or '' to use the request locale.
	 * @return array<string,mixed>
	 */
	public static function settings_projection( string $language = '' ) {
		$stored = self::read_projection_options();
		if ( is_wp_error( $stored ) ) {
			$header = self::defaults();
			$image_url = '';
			$projection = [];
		} else {
			$header = self::normalize_header( $stored['header'] ?? null );
			$title = '' === $header['title'] ? self::default_title() : $header['title'];
			try {
				$image_url = self::public_image_url( $header['image_attachment_id'] );
			} catch ( Throwable $error ) {
				$image_url = '';
			}
			$projection = [ 'intro_html' => (string) ( $stored['intro_html'] ?? '' ) ];
		}

		$served_title = isset( $title ) && is_string( $title ) ? $title : $header['title'];
		return $projection + [
			'catalogue_title'                 => $served_title,
			'catalogue_image_attachment_id'   => $header['image_attachment_id'],
			'catalogue_image_position'        => $header['image_position'],
			'catalogue_image_url'             => $image_url,
			'catalogue_overlay_color'         => $header['overlay_color'],
			'catalogue_overlay_intensity'     => $header['overlay_intensity'],
		] + self::display_projection( $served_title, (string) ( $projection['intro_html'] ?? '' ), $language );
	}

	/**
	 * The stored catalogue title and introduction, as the public read serves them.
	 *
	 * Throws when the stored text cannot be read, so a site text group reads as
	 * unavailable rather than declaring an empty catalogue.
	 *
	 * @return array{catalogue_title:string,intro_html:string}
	 */
	public static function texts(): array {
		$stored = self::read_projection_options();
		if ( is_wp_error( $stored ) ) {
			throw new RuntimeException( 'Catalogue header text is unavailable.' );
		}
		$header = self::normalize_header( $stored['header'] ?? null );
		return [
			'catalogue_title' => '' === $header['title'] ? self::default_title() : $header['title'],
			'intro_html'      => (string) ( $stored['intro_html'] ?? '' ),
		];
	}

	/**
	 * The title a catalogue shows before its own is set: the site's name, unless a filter names another.
	 *
	 * Filter: `iarf_network_default_catalogue_title` (a title). Default: the site's name, or the Network's default title
	 * when the site has none.
	 *
	 * @return string
	 */
	public static function default_title(): string {
		$name    = function_exists( 'get_bloginfo' ) ? trim( (string) get_bloginfo( 'name' ) ) : '';
		$default = '' !== $name ? $name : self::DEFAULT_TITLE;
		// The title a catalogue shows before its own is set. A filter may replace it; an empty answer keeps the default.
		$title   = function_exists( 'apply_filters' ) ? apply_filters( 'iarf_network_default_catalogue_title', $default ) : $default;
		$title   = is_string( $title ) ? trim( $title ) : '';
		return '' !== $title ? $title : $default;
	}

	/** The language the stored catalogue text is written in: the site's source language. */
	private static function source_language(): string {
		return function_exists( 'iarf_network_source_language' ) ? iarf_network_source_language() : 'en';
	}

/**
	 * The localised catalogue title and introduction beside the stored fields.
	 *
	 * Each value names its own language, because the two are translated and can
	 * go stale separately: an intro edited after its translation was published
	 * falls back to the stored English while the title stays translated.
	 *
	 * @param string $title      Stored title as served.
	 * @param string $intro_html Stored introduction as served.
	 * @param string $language   Language the page asked for, or '' for the request locale.
	 * @return array{catalogue_title_display:string,catalogue_title_language:string,intro_html_display:string,intro_language:string}
	 */
	private static function display_projection( string $title, string $intro_html, string $language = '' ): array {
		$source = array(
			'catalogue_title_display'  => $title,
			'catalogue_title_language' => self::source_language(),
			'intro_html_display'       => $intro_html,
			'intro_language'           => self::source_language(),
		);
		if ( ! class_exists( 'IARF_LMS_Catalogue_Text_Localiser' ) ) {
			return $source;
		}
		$localiser = '' !== $language
			? IARF_LMS_Catalogue_Text_Localiser::for_language( $language )
			: IARF_LMS_Catalogue_Text_Localiser::for_request();
		if ( ! $localiser->active() ) {
			return $source;
		}
		$title_display = $localiser->text( $title, 'plain' );
		$intro_display = $localiser->text( $intro_html, 'html' );
		return array(
			'catalogue_title_display'  => $title_display,
			'catalogue_title_language' => $title_display !== $title ? $localiser->language() : self::source_language(),
			'intro_html_display'       => $intro_display,
			'intro_language'           => $intro_display !== $intro_html ? $localiser->language() : self::source_language(),
		);
	}

	/** Verify the existing WordPress intro write without consulting its option cache. */
	public static function verify_intro_write( $expected ) {
		$stored = self::read_projection_options();
		if ( is_wp_error( $stored ) || $stored['intro_html'] !== $expected ) {
			return self::error( 'lms_catalogue_header_storage_failed', 'The catalogue header description could not be saved.', 503 );
		}
		return true;
	}

	/**
	 * Apply only the supplied header fields inside the existing command transaction.
	 * The administrative command bus owns commit and rollback.
	 *
	 * @param array<string,mixed> $patch Validated header field patch.
	 * @return true|WP_Error
	 */
	public static function apply_settings_payload( array $patch ) {
		$allowed = [
			'catalogue_title',
			'catalogue_image_attachment_id',
			'catalogue_image_position',
			'catalogue_overlay_color',
			'catalogue_overlay_intensity',
		];
		if ( [] === $patch || array_diff( array_keys( $patch ), $allowed ) ) {
			return self::error( 'lms_catalogue_header_payload_invalid', 'The catalogue header settings are invalid.', 400 );
		}

		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return self::error( 'lms_catalogue_header_storage_unavailable', 'Catalogue header storage is unavailable.', 503 );
		}

		try {
			$transaction_state = ( new IARF_Database_Transaction_Control( $wpdb ) )->transaction_state();
		} catch ( Throwable $error ) {
			$transaction_state = null;
		}
		if ( true !== $transaction_state ) {
			return self::error( 'lms_catalogue_header_transaction_unavailable', 'Catalogue header settings require an active, verified settings transaction.', 503 );
		}

		$affected_object_ids = [];
		$reference_write_attempted = false;
		try {
			$stored = self::read_option( true );
			if ( is_wp_error( $stored ) ) return $stored;

			$current = self::normalize_header( $stored['value'] ?? null );
			$next = $current;
			if ( array_key_exists( 'catalogue_title', $patch ) ) {
				$title = self::validated_title( $patch['catalogue_title'] );
				if ( is_wp_error( $title ) ) return $title;
				$next['title'] = $title;
			}
			if ( array_key_exists( 'catalogue_image_position', $patch ) ) {
				$position = self::validated_position( $patch['catalogue_image_position'] );
				if ( is_wp_error( $position ) ) return $position;
				$next['image_position'] = $position;
			}
			if ( array_key_exists( 'catalogue_overlay_color', $patch ) ) {
				$overlay_color = self::validated_overlay_color( $patch['catalogue_overlay_color'] );
				if ( is_wp_error( $overlay_color ) ) return $overlay_color;
				$next['overlay_color'] = $overlay_color;
			}
			if ( array_key_exists( 'catalogue_overlay_intensity', $patch ) ) {
				$overlay_intensity = self::validated_overlay_intensity( $patch['catalogue_overlay_intensity'] );
				if ( is_wp_error( $overlay_intensity ) ) return $overlay_intensity;
				$next['overlay_intensity'] = $overlay_intensity;
			}

			if ( array_key_exists( 'catalogue_image_attachment_id', $patch ) ) {
				$attachment_id = $patch['catalogue_image_attachment_id'];
				if ( ! is_int( $attachment_id ) || $attachment_id < 0 ) {
					return self::error( 'lms_catalogue_header_payload_invalid', 'The catalogue image selection is invalid.', 400 );
				}
				$selection = null;
				if ( $attachment_id > 0 ) {
					$selection = self::validate_attachment( $attachment_id, $affected_object_ids );
					if ( is_wp_error( $selection ) ) return $selection;
				}
				$next['image_attachment_id'] = $attachment_id;

				$reference_write_attempted = true;
				$reconciled = self::reconcile_references( $selection, $affected_object_ids );
				if ( is_wp_error( $reconciled ) ) return $reconciled;
			}

			$canonical = [
				'title'                => $next['title'],
				'image_attachment_id'  => $next['image_attachment_id'],
				'image_position'       => $next['image_position'],
				'overlay_color'        => $next['overlay_color'],
				'overlay_intensity'    => $next['overlay_intensity'],
			];
			$needs_write = ! $stored['exists']
				|| $stored['autoload'] !== 'no'
				|| $stored['value'] !== $canonical;
			if ( $needs_write ) {
				$written = self::write_option( $canonical );
				if ( is_wp_error( $written ) ) return $written;
				self::announce_text_change();
			}

			return true;
		} catch ( Throwable $error ) {
			return self::error( 'lms_catalogue_header_storage_failed', 'Catalogue header settings could not be saved.', 503 );
		} finally {
			if ( $reference_write_attempted || $affected_object_ids ) {
				self::release_object_caches( $affected_object_ids );
			}
			self::clear_option_cache();
		}
	}

	private static function defaults() {
		return [
			'title'               => self::default_title(),
			'image_attachment_id' => 0,
			'image_position'      => [ 'x' => 50, 'y' => 50 ],
			'overlay_color'       => self::DEFAULT_OVERLAY_COLOR,
			'overlay_intensity'   => self::DEFAULT_OVERLAY_INTENSITY,
		];
	}

	private static function normalize_header( $value ) {
		$defaults = self::defaults();
		if ( ! is_array( $value ) ) return $defaults;

		$title = isset( $value['title'] ) && is_string( $value['title'] )
			? self::validated_title( $value['title'] )
			: new WP_Error( 'lms_catalogue_header_title_invalid', 'The stored catalogue title is invalid.' );
		$position = isset( $value['image_position'] )
			? self::validated_position( $value['image_position'] )
			: new WP_Error( 'lms_catalogue_header_position_invalid', 'The stored catalogue image position is invalid.' );
		$overlay_color = array_key_exists( 'overlay_color', $value )
			? self::validated_overlay_color( $value['overlay_color'] )
			: new WP_Error( 'lms_catalogue_header_overlay_color_invalid', 'The stored catalogue overlay color is invalid.' );
		$overlay_intensity = array_key_exists( 'overlay_intensity', $value )
			? self::validated_overlay_intensity( $value['overlay_intensity'] )
			: new WP_Error( 'lms_catalogue_header_overlay_intensity_invalid', 'The stored catalogue overlay intensity is invalid.' );
		$image_id = $value['image_attachment_id'] ?? null;

		return [
			'title' => is_wp_error( $title ) ? $defaults['title'] : $title,
			'image_attachment_id' => is_int( $image_id ) && $image_id >= 0 ? $image_id : 0,
			'image_position' => is_wp_error( $position ) ? $defaults['image_position'] : $position,
			'overlay_color' => is_wp_error( $overlay_color ) ? $defaults['overlay_color'] : $overlay_color,
			'overlay_intensity' => is_wp_error( $overlay_intensity ) ? $defaults['overlay_intensity'] : $overlay_intensity,
		];
	}

	private static function validated_title( $value ) {
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_TITLE_BYTES ) {
			return self::error( 'lms_catalogue_header_payload_invalid', 'The catalogue title is invalid.', 400 );
		}
		$title = sanitize_text_field( $value );
		$characters = preg_match_all( '/./us', $title, $matches );
		if ( false === $characters || $characters > self::MAX_TITLE_CHARACTERS || strlen( $title ) > self::MAX_TITLE_BYTES ) {
			return self::error( 'lms_catalogue_header_payload_invalid', 'The catalogue title is invalid.', 400 );
		}
		return $title;
	}

	private static function validated_position( $value ) {
		if ( ! is_array( $value ) || 2 !== count( $value ) || ! array_key_exists( 'x', $value ) || ! array_key_exists( 'y', $value ) ) {
			return self::error( 'lms_catalogue_header_payload_invalid', 'The catalogue image position is invalid.', 400 );
		}
		foreach ( [ 'x', 'y' ] as $axis ) {
			$coordinate = $value[ $axis ];
			if ( ( ! is_int( $coordinate ) && ! is_float( $coordinate ) )
				|| ! is_finite( (float) $coordinate )
				|| $coordinate < 0
				|| $coordinate > 100
			) {
				return self::error( 'lms_catalogue_header_payload_invalid', 'The catalogue image position is invalid.', 400 );
			}
		}
		return [ 'x' => $value['x'], 'y' => $value['y'] ];
	}

	private static function validated_overlay_color( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/\A#[0-9A-Fa-f]{6}\z/', $value ) ) {
			return self::error( 'lms_catalogue_header_payload_invalid', 'The catalogue overlay color is invalid.', 400 );
		}
		return strtolower( $value );
	}

	private static function validated_overlay_intensity( $value ) {
		if ( ! is_int( $value ) || $value < 0 || $value > 100 ) {
			return self::error( 'lms_catalogue_header_payload_invalid', 'The catalogue overlay intensity is invalid.', 400 );
		}
		return $value;
	}

	private static function validate_attachment( $attachment_id, array &$affected_object_ids ) {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return self::error( 'lms_catalogue_header_image_invalid', 'Select an available image attachment.', 400 );
		}
		$attachment = get_post( $attachment_id );
		if ( ! is_object( $attachment )
			|| (int) $attachment->ID !== $attachment_id
			|| 'attachment' !== (string) $attachment->post_type
			|| 'trash' === (string) $attachment->post_status
			|| 0 !== strpos( (string) get_post_mime_type( $attachment_id ), 'image/' )
		) {
			return self::error( 'lms_catalogue_header_image_invalid', 'Select an available image attachment.', 400 );
		}

		if ( ! class_exists( 'IARF_LMS_Course_Image_Media_Service' ) ) {
			return self::error( 'lms_catalogue_header_media_unavailable', 'Network media access is unavailable.', 503 );
		}
		$is_managed = IARF_LMS_Course_Image_Media_Service::is_network_attachment( $attachment_id );
		if ( ! $is_managed ) {
			if ( ! in_array( (string) $attachment->post_status, [ 'publish', 'inherit' ], true ) ) {
				return self::error( 'lms_catalogue_header_image_invalid', 'Select an available, public image attachment.', 400 );
			}
			if ( ! self::attachment_parent_is_public( $attachment ) ) {
				return self::error( 'lms_catalogue_header_image_invalid', 'Select an image without a private or draft parent.', 400 );
			}
			if ( ! function_exists( 'user_can' ) || ! user_can( get_current_user_id(), 'read_post', $attachment_id ) ) {
				return self::error( 'lms_catalogue_header_image_forbidden', 'You cannot use the selected image attachment.', 403 );
			}
			$image = wp_get_attachment_image_src( $attachment_id, 'large' );
			$url = is_array( $image ) ? (string) $image[0] : '';
			if ( '' === $url ) $url = (string) wp_get_attachment_url( $attachment_id );
			if ( '' === $url ) {
				return self::error( 'lms_catalogue_header_image_invalid', 'Select an image that can be publicly displayed.', 400 );
			}
			return [ 'kind' => 'ordinary', 'object' => null ];
		}

		if ( ! class_exists( 'IARF_Media_Registry' ) || ! class_exists( 'IARF_Media_Access_Policy' ) ) {
			return self::error( 'lms_catalogue_header_media_unavailable', 'Network media access is unavailable.', 503 );
		}
		$object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
		if ( is_array( $object ) && (int) ( $object['id'] ?? 0 ) > 0 ) {
			$object_id = (int) $object['id'];
			$affected_object_ids[] = $object_id;
			IARF_Media_Registry::release_request_cache_for_object( $object_id );
			$object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
		}
		if ( ! is_array( $object )
			|| (int) ( $object['id'] ?? 0 ) < 1
			|| (int) ( $object['legacy_attachment_id'] ?? 0 ) !== $attachment_id
			|| ( $object['state'] ?? '' ) !== 'ready'
		) {
			return self::error( 'lms_catalogue_header_media_unavailable', 'The selected Network image is not ready for display.', 503 );
		}

		$references = IARF_Media_Registry::get_references( (int) $object['id'] );
		if ( ! is_array( $references ) || ! IARF_Media_Access_Policy::can_view_object( $object, $references, get_current_user_id() ) ) {
			return self::error( 'lms_catalogue_header_media_forbidden', 'You cannot use the selected Network image.', 403 );
		}
		return [ 'kind' => 'managed', 'object' => $object ];
	}

	private static function attachment_parent_is_public( $attachment ) {
		$parent_id = (int) ( $attachment->post_parent ?? 0 );
		$seen = [];
		for ( $depth = 0; $parent_id > 0 && $depth < 20; $depth++ ) {
			if ( isset( $seen[ $parent_id ] ) ) return false;
			$seen[ $parent_id ] = true;
			$parent = get_post( $parent_id );
			if ( ! is_object( $parent ) || ! in_array( (string) $parent->post_status, [ 'publish', 'inherit' ], true ) ) return false;
			if ( 'publish' === (string) $parent->post_status ) return true;
			$parent_id = (int) $parent->post_parent;
		}
		return 0 === $parent_id;
	}

	private static function reconcile_references( $selection, array &$affected_object_ids ) {
		$existing = self::owned_references();
		if ( is_wp_error( $existing ) ) return $existing;
		foreach ( $existing as $reference ) $affected_object_ids[] = (int) $reference['object_id'];

		$keep_reference_id = 0;
		if ( is_array( $selection ) && 'managed' === ( $selection['kind'] ?? '' ) ) {
			$object = $selection['object'];
			$object_id = (int) $object['id'];
			$affected_object_ids[] = $object_id;
			$reference_id = IARF_Media_Registry::upsert_reference( $object_id, [
				'reference_type'   => self::REFERENCE_TYPE,
				'reference_id'     => self::REFERENCE_ID,
				'reference_sub_id' => self::REFERENCE_SUB_ID,
				'role'             => self::REFERENCE_ROLE,
				'visibility'       => 'public',
				'owner_user_id'    => (int) ( $object['owner_user_id'] ?? 0 ),
			] );
			if ( is_wp_error( $reference_id ) || ! is_int( $reference_id ) || $reference_id < 1 ) {
				return self::error( 'lms_catalogue_header_reference_failed', 'The selected Network image could not be made public.', 503 );
			}
			$keep_reference_id = $reference_id;
		}

		foreach ( $existing as $reference ) {
			if ( $keep_reference_id > 0 && (int) $reference['id'] === $keep_reference_id ) continue;
			if ( ! IARF_Media_Registry::delete_reference( (int) $reference['id'] ) ) {
				return self::error( 'lms_catalogue_header_reference_failed', 'An obsolete catalogue image reference could not be removed.', 503 );
			}
		}
		return true;
	}

	private static function owned_references() {
		global $wpdb;
		$table = isset( $wpdb->prefix ) ? (string) $wpdb->prefix . 'iarf_media_references' : '';
		if ( '' === $table || ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
			return self::error( 'lms_catalogue_header_media_unavailable', 'Network media references are unavailable.', 503 );
		}
		$sql = $wpdb->prepare(
			"SELECT id, object_id FROM {$table} WHERE reference_type = %s AND reference_id = %d AND reference_sub_id = %d AND role = %s ORDER BY id ASC",
			self::REFERENCE_TYPE,
			self::REFERENCE_ID,
			self::REFERENCE_SUB_ID,
			self::REFERENCE_ROLE
		);
		if ( ! is_string( $sql ) ) return self::error( 'lms_catalogue_header_media_unavailable', 'Network media references are unavailable.', 503 );
		$wpdb->last_error = '';
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return self::error( 'lms_catalogue_header_media_unavailable', 'Network media references are unavailable.', 503 );
		}
		$references = [];
		foreach ( $rows as $row ) {
			$id = (int) ( $row['id'] ?? 0 );
			$object_id = (int) ( $row['object_id'] ?? 0 );
			if ( $id < 1 || $object_id < 1 ) return self::error( 'lms_catalogue_header_media_unavailable', 'Network media references are invalid.', 503 );
			$references[] = [ 'id' => $id, 'object_id' => $object_id ];
		}
		return $references;
	}

	private static function read_option( $for_update ) {
		global $wpdb;
		$table = self::options_table( $wpdb );
		if ( '' === $table ) return self::error( 'lms_catalogue_header_storage_unavailable', 'Catalogue header storage is unavailable.', 503 );
		$sql = $wpdb->prepare(
			"SELECT option_value, autoload FROM {$table} WHERE option_name = %s" . ( $for_update ? ' FOR UPDATE' : '' ),
			self::OPTION_NAME
		);
		if ( ! is_string( $sql ) ) return self::error( 'lms_catalogue_header_storage_unavailable', 'Catalogue header storage is unavailable.', 503 );
		$wpdb->last_error = '';
		$row = $wpdb->get_row( $sql, ARRAY_A );
		if ( ! empty( $wpdb->last_error ) ) return self::error( 'lms_catalogue_header_storage_unavailable', 'Catalogue header storage is unavailable.', 503 );
		if ( null === $row ) {
			return [ 'exists' => false, 'value' => self::defaults(), 'autoload' => 'no' ];
		}
		if ( ! is_array( $row ) || ! array_key_exists( 'option_value', $row ) ) {
			return self::error( 'lms_catalogue_header_storage_unavailable', 'Catalogue header storage is unavailable.', 503 );
		}
		$value = maybe_unserialize( (string) $row['option_value'] );
		return [
			'exists'   => true,
			'value'    => $value,
			'autoload' => (string) ( $row['autoload'] ?? '' ),
		];
	}

	private static function read_projection_options() {
		global $wpdb;
		$table = self::options_table( $wpdb );
		if ( '' === $table ) return self::error( 'lms_catalogue_header_storage_unavailable', 'Catalogue header storage is unavailable.', 503 );
		$sql = $wpdb->prepare(
			"SELECT option_name, option_value FROM {$table} WHERE option_name IN (%s, %s)",
			self::OPTION_NAME,
			'iarf_lms_intro_html'
		);
		if ( ! is_string( $sql ) ) return self::error( 'lms_catalogue_header_storage_unavailable', 'Catalogue header storage is unavailable.', 503 );
		$wpdb->last_error = '';
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return self::error( 'lms_catalogue_header_storage_unavailable', 'Catalogue header storage is unavailable.', 503 );
		}
		$values = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['option_name'] ) || ! array_key_exists( 'option_value', $row ) ) {
				return self::error( 'lms_catalogue_header_storage_unavailable', 'Catalogue header storage is unavailable.', 503 );
			}
			$values[ (string) $row['option_name'] ] = maybe_unserialize( (string) $row['option_value'] );
		}
		$intro_html = $values['iarf_lms_intro_html'] ?? '';
		return [
			'header' => $values[ self::OPTION_NAME ] ?? null,
			'intro_html' => is_string( $intro_html ) ? $intro_html : '',
		];
	}

	private static function write_option( array $value ) {
		global $wpdb;
		$table = self::options_table( $wpdb );
		if ( '' === $table ) return self::error( 'lms_catalogue_header_storage_unavailable', 'Catalogue header storage is unavailable.', 503 );
		$serialized = maybe_serialize( $value );
		$sql = $wpdb->prepare(
			"INSERT INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)",
			self::OPTION_NAME,
			$serialized,
			'no'
		);
		if ( ! is_string( $sql ) ) return self::error( 'lms_catalogue_header_storage_failed', 'Catalogue header settings could not be saved.', 503 );
		$wpdb->last_error = '';
		$result = $wpdb->query( $sql );
		if ( false === $result || ! empty( $wpdb->last_error ) ) {
			return self::error( 'lms_catalogue_header_storage_failed', 'Catalogue header settings could not be saved.', 503 );
		}

		$verify = self::read_option( false );
		if ( is_wp_error( $verify ) || ! $verify['exists'] || 'no' !== $verify['autoload'] || maybe_serialize( $verify['value'] ) !== $serialized ) {
			return self::error( 'lms_catalogue_header_storage_failed', 'Catalogue header settings could not be verified.', 503 );
		}
		return true;
	}

	private static function options_table( $wpdb ) {
		$table = is_object( $wpdb ) && isset( $wpdb->options )
			? (string) $wpdb->options
			: ( is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix . 'options' : '' );
		return preg_match( '/^[A-Za-z0-9_]+$/', $table ) ? $table : '';
	}

	private static function public_image_url( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id < 1 || 'attachment' !== get_post_type( $attachment_id ) ) return '';
		$attachment = get_post( $attachment_id );
		if ( ! is_object( $attachment )
			|| (int) $attachment->ID !== $attachment_id
			|| 'trash' === (string) $attachment->post_status
			|| 0 !== strpos( (string) get_post_mime_type( $attachment_id ), 'image/' )
		) {
			return '';
		}

		if ( ! class_exists( 'IARF_LMS_Course_Image_Media_Service' ) ) return '';
		if ( IARF_LMS_Course_Image_Media_Service::is_network_attachment( $attachment_id ) ) {
			if ( ! class_exists( 'IARF_Media_Registry' ) || ! class_exists( 'IARF_Media_Delivery_Service' ) ) return '';
			$object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
			if ( ! is_array( $object ) || ( $object['state'] ?? '' ) !== 'ready' || (int) ( $object['legacy_attachment_id'] ?? 0 ) !== $attachment_id ) return '';
			$object_id = (int) ( $object['id'] ?? 0 );
			if ( $object_id > 0 ) {
				IARF_Media_Registry::release_request_cache_for_object( $object_id );
				$object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
			}
			if ( ! is_array( $object ) || ( $object['state'] ?? '' ) !== 'ready' || (int) ( $object['legacy_attachment_id'] ?? 0 ) !== $attachment_id ) return '';
			$url = IARF_Media_Delivery_Service::url_for( $object, 'large', 0 );
			if ( '' === (string) $url ) $url = IARF_Media_Delivery_Service::url_for( $object, 'original', 0 );
			return is_string( $url ) ? esc_url_raw( $url ) : '';
		}
		if ( ! in_array( (string) $attachment->post_status, [ 'publish', 'inherit' ], true )
			|| ! self::attachment_parent_is_public( $attachment )
		) return '';

		$image = wp_get_attachment_image_src( $attachment_id, 'large' );
		$url = is_array( $image ) ? (string) $image[0] : '';
		if ( '' === $url ) $url = (string) wp_get_attachment_url( $attachment_id );
		return '' === $url ? '' : esc_url_raw( $url );
	}

	private static function release_object_caches( array $object_ids ) {
		if ( ! class_exists( 'IARF_Media_Registry' ) ) return;
		foreach ( array_unique( array_filter( array_map( 'intval', $object_ids ) ) ) as $object_id ) {
			IARF_Media_Registry::release_request_cache_for_object( $object_id );
		}
	}

	private static function clear_option_cache() {
		if ( ! function_exists( 'wp_cache_delete' ) ) return;
		wp_cache_delete( self::OPTION_NAME, 'options' );
		wp_cache_delete( 'iarf_lms_intro_html', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/** A saved header is a new site text for the catalogue group to review. */
	private static function announce_text_change(): void {
		IARF_LMS_Catalogue_Text_Localiser::announce_change();
	}

	private static function error( $code, $message, $status = 503 ) {
		return new WP_Error( $code, $message, [ 'status' => (int) $status ] );
	}
}
