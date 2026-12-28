<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Figures in course texts: the attachments a body names, the save-time rule
 * that every one of them belongs to the course, and the read-time transform
 * that signs each image for the current viewer.
 *
 * The stored body never carries an address: `<img data-iarf-attachment-id="12"
 * alt="…">` inside `<figure class="iarf-figure">`. Addresses, dimensions and
 * kind are added when the text is read and never written back, so the stored
 * bytes and `body_hash` stay exactly as saved.
 */
final class IARF_LMS_Page_Figures {
	const REFERENCE_TYPE = 'lms_course';
	const WORKING_ROLE    = 'text_figure_working';
	const PUBLISHED_ROLE  = 'text_figure_published';

	/** Neither visibility falls through to the generic public/member rules. */
	const WORKING_VISIBILITY   = 'course_working';
	const PUBLISHED_VISIBILITY = 'course_content';

	const WIDTHS = array( 'text', 'wide', 'small' );

	/**
	 * Attributes the read transform writes; cleared first so a re-render is stable.
	 *
	 * @var string[]
	 */
	const READ_ATTRIBUTES = array( 'src', 'data-iarf-full-src', 'width', 'height', 'loading', 'decoding', 'data-iarf-media-kind', 'data-iarf-missing' );

	/**
	 * Whether a body may name a figure at all (cheap check before any query).
	 *
	 * @param string $body Stored body.
	 * @return bool
	 */
	public static function has_figures( $body ) {
		return false !== stripos( (string) $body, '<img' );
	}

	/**
	 * Every figure image in a body, in document order, with the place the
	 * normaliser reports (`body > figure[1] > img[1]`).
	 *
	 * @param string $body Stored body.
	 * @return array<int,array{attachment_id:int,path:string}>
	 */
	public static function figure_images( $body ) {
		$body = (string) $body;
		if ( ! self::has_figures( $body ) ) {
			return array();
		}
		$images = self::dom_images( $body );
		if ( null !== $images ) {
			return $images;
		}
		// No DOM (unusual on this server): read the ids and number them by tag order.
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return array();
		}
		$processor = new WP_HTML_Tag_Processor( $body );
		$images    = array();
		$index     = 0;
		while ( $processor->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			++$index;
			$id = (int) $processor->get_attribute( 'data-iarf-attachment-id' );
			if ( $id > 0 ) {
				$images[] = array( 'attachment_id' => $id, 'path' => 'body > img[' . $index . ']' );
			}
		}
		return $images;
	}

	/**
	 * Attachment IDs a body names, in document order, without duplicates.
	 *
	 * @param string $body Stored body.
	 * @return int[]
	 */
	public static function attachment_ids( $body ) {
		$ids = array();
		foreach ( self::figure_images( $body ) as $image ) {
			$ids[] = (int) $image['attachment_id'];
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * The course's working figures: attachments carrying a `text_figure_working`
	 * reference for this course. Figures enter a course only through its upload.
	 *
	 * @param int $course_id Course ID.
	 * @return int[]|WP_Error
	 */
	public static function working_attachment_ids( $course_id ) {
		global $wpdb;
		$course_id = (int) $course_id;
		if ( $course_id < 1 ) {
			return array();
		}
		$objects    = $wpdb->prefix . 'iarf_media_objects';
		$references = $wpdb->prefix . 'iarf_media_references';
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current registration; read per save.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT o.legacy_attachment_id FROM %i o INNER JOIN %i r ON r.object_id = o.id WHERE r.reference_type = %s AND r.reference_id = %d AND r.role = %s AND o.legacy_attachment_id > 0',
				$objects,
				$references,
				self::REFERENCE_TYPE,
				$course_id,
				self::WORKING_ROLE
			)
		);
		if ( ! empty( $wpdb->last_error ) || ! is_array( $ids ) ) {
			return new WP_Error( 'figure_lookup_failed', 'The course figures could not be read.', array( 'status' => 503 ) );
		}
		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/**
	 * Refuse a body naming an attachment this course does not hold as a figure.
	 *
	 * @param int    $course_id Course ID.
	 * @param string $body      Normalised body.
	 * @return true|WP_Error 422 page_figure_unknown with the img's place.
	 */
	public static function assert_known( $course_id, $body ) {
		if ( ! self::has_figures( $body ) ) {
			return true;
		}
		$images = self::figure_images( $body );
		if ( ! $images ) {
			return true;
		}
		$allowed = self::working_attachment_ids( $course_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		foreach ( $images as $image ) {
			if ( in_array( (int) $image['attachment_id'], $allowed, true ) ) {
				continue;
			}
			return new WP_Error(
				'page_figure_unknown',
				sprintf( 'The figure image %d is not a figure of this course. Upload it through this course\'s text figures.', (int) $image['attachment_id'] ),
				array(
					'status'        => 422,
					'path'          => $image['path'],
					'attachment_id' => (int) $image['attachment_id'],
				)
			);
		}
		return true;
	}

	/**
	 * The read transform: sign each figure image for one viewer.
	 *
	 * Never written back; the caller reports the stored `body_hash` unchanged.
	 *
	 * @param string $body      Stored body.
	 * @param int    $course_id Course ID.
	 * @param int    $viewer_id Viewer.
	 * @param bool   $shared    Whether the viewer reads this text through a share link.
	 * @return string
	 */
	public static function render( $body, $course_id, $viewer_id, $shared = false ) {
		$body = (string) $body;
		if ( ! self::has_figures( $body ) || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $body;
		}
		$viewer_id = max( 0, (int) $viewer_id );
		$processor = new WP_HTML_Tag_Processor( $body );
		while ( $processor->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			foreach ( self::READ_ATTRIBUTES as $name ) {
				$processor->remove_attribute( $name );
			}
			$attachment_id = (int) $processor->get_attribute( 'data-iarf-attachment-id' );
			$delivery      = self::delivery( $attachment_id, $viewer_id, $shared );
			if ( null === $delivery ) {
				$processor->set_attribute( 'data-iarf-missing', '1' );
				continue;
			}
			$processor->set_attribute( 'src', $delivery['src'] );
			if ( '' !== $delivery['full_src'] ) {
				$processor->set_attribute( 'data-iarf-full-src', $delivery['full_src'] );
			}
			if ( $delivery['width'] > 0 ) {
				$processor->set_attribute( 'width', (string) $delivery['width'] );
			}
			if ( $delivery['height'] > 0 ) {
				$processor->set_attribute( 'height', (string) $delivery['height'] );
			}
			$processor->set_attribute( 'loading', 'lazy' );
			$processor->set_attribute( 'decoding', 'async' );
			$processor->set_attribute( 'data-iarf-media-kind', $delivery['media_kind'] );
		}
		unset( $course_id );
		return $processor->get_updated_html();
	}

	/**
	 * Signed addresses and intrinsic size for one figure image, or null when the
	 * object is gone or this viewer may not see it.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $viewer_id     Viewer.
	 * @param bool $shared       Whether the viewer reads the text through a share link.
	 * @return array{src:string,full_src:string,width:int,height:int,media_kind:string}|null
	 */
	public static function delivery( $attachment_id, $viewer_id, $shared = false ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id < 1 || ! class_exists( 'IARF_Media_Registry' ) || ! class_exists( 'IARF_Media_Delivery_Service' ) ) {
			return null;
		}
		$object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
		if ( ! is_array( $object ) || empty( $object['id'] ) || ( $object['state'] ?? '' ) !== 'ready' ) {
			return null;
		}
		$mime   = (string) ( $object['mime_type'] ?? '' );
		$is_svg = class_exists( 'IARF_Network_Media_SVG_Helper' ) && IARF_Network_Media_SVG_Helper::is_svg_mime( $mime );
		$url    = static function ( $profile ) use ( $object, $viewer_id, $shared ) {
			return IARF_Media_Delivery_Service::url_for( $object, $profile, $viewer_id, $shared );
		};
		$src    = $url( $is_svg ? 'original' : 'large' );
		if ( '' === $src && ! $is_svg ) {
			// The background resize may not have produced `large` yet (and GIF
			// and AVIF may never have one): serve the original rather than
			// reporting the figure missing.
			$src = $url( 'original' );
		}
		if ( '' === $src ) {
			return null;
		}
		$full = $url( 'original' );
		$size = self::dimensions( $attachment_id, $mime );
		return array(
			'src'        => $src,
			'full_src'   => $full,
			'width'      => $size['width'],
			'height'     => $size['height'],
			'media_kind' => $is_svg ? 'diagram' : 'image',
		);
	}

	/**
	 * Intrinsic pixel size from the attachment's metadata.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $mime          MIME type.
	 * @return array{width:int,height:int}
	 */
	public static function dimensions( $attachment_id, $mime = '' ) {
		unset( $mime );
		$width  = 0;
		$height = 0;
		if ( function_exists( 'wp_get_attachment_metadata' ) ) {
			$metadata = wp_get_attachment_metadata( (int) $attachment_id );
			if ( is_array( $metadata ) ) {
				$width  = max( 0, (int) ( $metadata['width'] ?? 0 ) );
				$height = max( 0, (int) ( $metadata['height'] ?? 0 ) );
			}
		}
		return array( 'width' => $width, 'height' => $height );
	}

	/**
	 * The stored form of one figure, in the canonical order the editor writes.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $alt           Alt text (plain, may be empty).
	 * @param string $caption       Caption (plain, may be empty).
	 * @param string $width         text|wide|small.
	 * @return string
	 */
	public static function markup( $attachment_id, $alt, $caption, $width = 'text' ) {
		$width     = in_array( (string) $width, self::WIDTHS, true ) ? (string) $width : 'text';
		$width_attr = 'text' === $width ? '' : ' data-iarf-width="' . $width . '"';
		$caption   = trim( (string) $caption );
		$caption_html = '' === $caption ? '' : '<figcaption>' . esc_html( $caption ) . '</figcaption>';
		return '<figure class="iarf-figure"' . $width_attr . '><img data-iarf-attachment-id="' . (int) $attachment_id . '" alt="' . esc_attr( (string) $alt ) . '">' . $caption_html . '</figure>';
	}

	/**
	 * Insert one figure after a heading element, or at the end of the body.
	 *
	 * @param string $body          Stored body.
	 * @param string $markup        Figure markup.
	 * @param string $after_heading Heading id (`h-intro`), or '' for the end.
	 * @param bool   $at_end        Append at the end.
	 * @return string|WP_Error 422 figure_place_heading_unknown for an unknown id.
	 */
	public static function insert( $body, $markup, $after_heading, $at_end = false ) {
		$body   = (string) $body;
		$markup = (string) $markup;
		$after_heading = (string) $after_heading;
		if ( $at_end || '' === $after_heading ) {
			return $body . $markup;
		}
		$pattern = '~<h[2-4]\b[^>]*\bid="' . preg_quote( $after_heading, '~' ) . '"[^>]*>.*?</h[2-4]>~su';
		if ( ! preg_match( $pattern, $body, $match ) ) {
			return new WP_Error(
				'figure_place_heading_unknown',
				sprintf( 'The heading %s does not exist in this text.', $after_heading ),
				array( 'status' => 422, 'heading_id' => $after_heading )
			);
		}
		$position = strpos( $body, $match[0] );
		if ( false === $position ) {
			return new WP_Error( 'figure_place_heading_unknown', 'The heading could not be located.', array( 'status' => 422, 'heading_id' => $after_heading ) );
		}
		$position += strlen( $match[0] );
		return substr( $body, 0, $position ) . $markup . substr( $body, $position );
	}

	/**
	 * Read every img in a body with its normaliser place.
	 *
	 * @param string $body Stored body.
	 * @return array<int,array{attachment_id:int,path:string}>|null Null without DOM.
	 */
	private static function dom_images( $body ) {
		if ( ! class_exists( 'DOMDocument' ) ) {
			return null;
		}
		$previous = libxml_use_internal_errors( true );
		libxml_clear_errors();
		try {
			$document = new DOMDocument( '1.0', 'UTF-8' );
			$loaded   = $document->loadHTML( '<?xml encoding="UTF-8"><html><body><div id="figure-root">' . $body . '</div></body></html>', LIBXML_NONET | LIBXML_HTML_NODEFDTD );
			if ( ! $loaded ) {
				return null;
			}
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
		$root = null;
		foreach ( $document->getElementsByTagName( 'div' ) as $candidate ) {
			if ( 'figure-root' === $candidate->getAttribute( 'id' ) ) {
				$root = $candidate;
				break;
			}
		}
		if ( ! $root instanceof DOMElement ) {
			return null;
		}
		$images = array();
		self::collect_images( $root, 'body', $images );
		return $images;
	}

	/**
	 * @param DOMNode $parent Parent node.
	 * @param string  $path   Parent path.
	 * @param array   $images Collected images.
	 */
	private static function collect_images( DOMNode $parent, $path, array &$images ) {
		$indexes = array();
		foreach ( $parent->childNodes as $node ) {
			if ( XML_ELEMENT_NODE !== $node->nodeType ) {
				continue;
			}
			$tag             = strtolower( $node->nodeName );
			$indexes[ $tag ] = ( $indexes[ $tag ] ?? 0 ) + 1;
			$here            = $path . ' > ' . $tag . '[' . $indexes[ $tag ] . ']';
			if ( 'img' === $tag ) {
				$id = $node instanceof DOMElement ? (int) $node->getAttribute( 'data-iarf-attachment-id' ) : 0;
				if ( $id > 0 ) {
					$images[] = array( 'attachment_id' => $id, 'path' => $here );
				}
				continue;
			}
			self::collect_images( $node, $here, $images );
		}
	}
}
