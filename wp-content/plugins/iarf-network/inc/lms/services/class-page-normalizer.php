<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Normaliser for course texts (stored HTML), driven by `config/lms-page-vocabulary.json`.
 *
 * Order (contract 4.1): UTF-8 check; byte cap; read-only structural walk of the
 * input that refuses, naming the place, any element the vocabulary does not list
 * (and any markup libxml had to repair, or nesting deeper than `max_depth`);
 * `wp_kses` with the vocabulary's tags, attributes and protocols; attribute-level
 * edits with `WP_HTML_Tag_Processor` (unlisted attributes, classes and style
 * declarations dropped and counted, heading ids written), leaving every other byte
 * alone; then the same walk over the result as the last word, and the caps again.
 * Nothing is parsed into a DOM and written back out.
 *
 * Two parsers read the text: libxml (the walks) and the HTML tag processor, which
 * tokenises as a browser does (the attribute pass). The attribute pass fails
 * closed and must see exactly the elements, in the same order, that the walk saw;
 * a text the two read differently is refused rather than half-checked.
 */
final class IARF_LMS_Page_Normalizer {
	const ROOT_ID = 'iarf-page-root';

	/** HTML void elements: the only tags that may carry a self-closing flag. */
	const VOID_TAGS = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' );

	/** C0 and C1 controls, never allowed in an address. */
	const CONTROL_CHARACTERS = '/[\x{0}-\x{1f}\x{7f}-\x{9f}]/u';

	/**
	 * Never allowed in an embed address: controls, every character JavaScript's `\s`
	 * matches (the front end applies the same set) and the backslash.
	 */
	const EMBED_FORBIDDEN = '/[\x{0}-\x{20}\x{7f}-\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}\x{feff}\\\\]/u';

	/** A host a site may add to the embed list: a bare name in lower case, with at least one dot. */
	const EMBED_HOST = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

	/** @var array<string,array> Compiled vocabularies keyed by file path. */
	private static $compiled = array();

	/**
	 * Absolute path of the vocabulary file.
	 *
	 * @return string
	 */
	public static function vocabulary_path() {
		return dirname( __DIR__, 3 ) . '/config/lms-page-vocabulary.json';
	}

	/**
	 * The vocabulary file as decoded JSON (for the schema read).
	 *
	 * @return array|WP_Error
	 */
	public static function raw_vocabulary() {
		$compiled = self::vocabulary();
		return is_wp_error( $compiled ) ? $compiled : $compiled['raw'];
	}

	/**
	 * Normalise one text.
	 *
	 * @param string $html    Submitted HTML fragment.
	 * @param array  $context Optional: source_language, attachment_ids (int[]), has_recording (bool),
	 *                        heading_ids (string[]; ids to give the headings by position, as a
	 *                        translation takes them from its source), vocabulary (decoded array;
	 *                        tests and tools only).
	 * @return array{body:string,body_hash:string,word_count:int,outline:array,removed:array,checks:array}|WP_Error
	 */
	public static function normalise( string $html, array $context = array() ) {
		$vocabulary = isset( $context['vocabulary'] ) && is_array( $context['vocabulary'] )
			? self::compile( $context['vocabulary'] )
			: self::vocabulary();
		if ( is_wp_error( $vocabulary ) ) {
			return $vocabulary;
		}
		if ( ! class_exists( 'DOMDocument' ) || ! class_exists( 'WP_HTML_Tag_Processor' ) || ! function_exists( 'wp_kses' ) ) {
			return new WP_Error( 'page_normalizer_unavailable', 'The text normaliser is unavailable on this server.', array( 'status' => 503 ) );
		}

		// Invalid UTF-8 never reaches the parsers or the database.
		if ( 1 !== preg_match( '//u', $html ) ) {
			return self::refused( 'body', '#document', 'invalid_encoding', 'The text is not valid UTF-8.' );
		}

		// (a) Byte cap.
		if ( strlen( $html ) > $vocabulary['max_bytes'] ) {
			return self::too_large( 'bytes', $vocabulary['max_bytes'] );
		}

		// A literal ">" inside a quoted attribute value is valid HTML (the editor
		// writes it: browsers do not escape it), but kses ends a tag at the first
		// ">". Spell it "&gt;" first, so both spellings are stored alike.
		$html = self::escape_attribute_gt( $html );

		// (b) Read-only structural walk of the input.
		$input = self::walk( $html, $vocabulary );
		if ( is_wp_error( $input ) ) {
			return $input;
		}

		// Count what (c) and (d) will drop, on the input as submitted. This pass
		// also proves the tag processor reads the same elements the walk read.
		$removed = array();
		$counted = self::edit_attributes( $html, $vocabulary, $removed, null, $input['elements'] );
		if ( is_wp_error( $counted ) ) {
			return $counted;
		}

		// (c) wp_kses with the vocabulary's tags, attributes and protocols.
		$sanitised = wp_kses( $html, $vocabulary['kses'], $vocabulary['protocols'] );

		// The normaliser only ever removes attributes: if kses changed the text
		// (it reads a bare "<" as a broken tag and drops what follows), refuse.
		$kept_root = self::parse( $sanitised, $vocabulary );
		if ( is_wp_error( $kept_root ) ) {
			return $kept_root;
		}
		$changed = self::text_change( $input['texts'], self::text_nodes( $kept_root, 'body' ) );
		if ( null !== $changed ) {
			return $changed;
		}

		// Heading ids come from the text as kses leaves it, in document order. A
		// translation passes the source's ids so a link works in every language.
		$preferred = isset( $context['heading_ids'] ) && is_array( $context['heading_ids'] ) ? $context['heading_ids'] : array();
		$headings  = self::plan_heading_ids( $kept_root, $preferred );

		// (d) Attribute edits only.
		$edited = array();
		$body   = self::edit_attributes( $sanitised, $vocabulary, $edited, $headings, $input['elements'] );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		if ( $edited ) {
			// The tag processor leaves the whitespace around a removed attribute,
			// which kses would tidy on the next save. Settle it now so the result
			// is a fixed point: kses again, then the (now removal-free) edits.
			$again = array();
			$body  = self::edit_attributes( wp_kses( $body, $vocabulary['kses'], $vocabulary['protocols'] ), $vocabulary, $again, $headings, $input['elements'] );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
		}

		// (e) The same walk over the result, as the last word, and the attribute
		// pass's reading of the exact bytes to be stored compared with it.
		$final = self::walk( $body, $vocabulary );
		if ( is_wp_error( $final ) ) {
			return $final;
		}
		$unused = array();
		$stored = self::edit_attributes( $body, $vocabulary, $unused, null, $final['elements'] );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		$changed = self::text_change( $input['texts'], $final['texts'] );
		if ( null !== $changed ) {
			return $changed;
		}
		// kses escapes as it goes (a bare ">" becomes "&gt;"): cap the result too.
		// The final walk has already applied the element and depth caps to it.
		if ( strlen( $body ) > $vocabulary['max_bytes'] ) {
			return self::too_large( 'bytes', $vocabulary['max_bytes'] );
		}

		$language = isset( $context['source_language'] ) ? (string) $context['source_language'] : '';
		$outline  = array();
		foreach ( $headings as $heading ) {
			$outline[] = array(
				'id'    => $heading['id'],
				'level' => $heading['level'],
				'text'  => $heading['text'],
			);
		}

		return array(
			'body'       => $body,
			'body_hash'  => hash( 'sha256', $body ),
			'word_count' => self::count_words( $final['text'], $language ),
			'outline'    => $outline,
			'removed'    => self::sorted_removed( $removed ),
			'checks'     => self::checks( $final, $outline, $vocabulary, $context ),
		);
	}

	/**
	 * Whether a language counts characters rather than words (ja, zh*, ko).
	 *
	 * @param string $language BCP 47 code.
	 * @return bool
	 */
	public static function counts_characters( $language ) {
		$primary = strtolower( (string) strtok( str_replace( '_', '-', (string) $language ), '-' ) );
		return in_array( $primary, array( 'ja', 'zh', 'ko' ), true );
	}

	/**
	 * Reading minutes, computed where returned (never stored).
	 *
	 * @param int    $word_count Stored count (words, or characters for ja/zh/ko).
	 * @param string $language   Source language.
	 * @return int
	 */
	public static function reading_minutes( $word_count, $language ) {
		$word_count = max( 0, (int) $word_count );
		if ( 0 === $word_count ) {
			return 0;
		}
		return (int) max( 1, (int) ceil( $word_count / ( self::counts_characters( $language ) ? 500 : 220 ) ) );
	}

	/**
	 * Count words in plain text: non-whitespace characters for ja/zh/ko, else tokens.
	 *
	 * @param string $text     Plain text.
	 * @param string $language Source language.
	 * @return int
	 */
	public static function count_words( $text, $language ) {
		$text = (string) $text;
		if ( self::counts_characters( $language ) ) {
			$stripped = preg_replace( '/\s+/u', '', $text );
			return is_string( $stripped ) ? (int) mb_strlen( $stripped, 'UTF-8' ) : 0;
		}
		$tokens = preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $tokens ) ? count( $tokens ) : 0;
	}

	/** Forget compiled vocabularies (tests). */
	public static function reset_cache() {
		self::$compiled = array();
	}

	/**
	 * Load and compile the vocabulary file once per request.
	 *
	 * @return array|WP_Error
	 */
	private static function vocabulary() {
		$path = self::vocabulary_path();
		if ( isset( self::$compiled[ $path ] ) ) {
			return self::$compiled[ $path ];
		}
		$json = is_readable( $path ) ? file_get_contents( $path ) : false;
		$raw  = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! is_array( $raw ) ) {
			return self::vocabulary_error( 'The text vocabulary file is missing or is not JSON.' );
		}
		$compiled = self::compile( $raw );
		if ( ! is_wp_error( $compiled ) ) {
			// The schema read and the checks both see the list the site allows, so they agree.
			$compiled['hosts']              = self::site_embed_hosts( $compiled['hosts'] );
			$compiled['raw']['embed_hosts'] = $compiled['hosts'];
			self::$compiled[ $path ]        = $compiled;
		}
		return $compiled;
	}

	/**
	 * The hosts course texts may embed: the vocabulary file's own, and the ones a site adds.
	 *
	 * @return string[]
	 */
	public static function embed_hosts() {
		$vocabulary = self::vocabulary();
		return is_wp_error( $vocabulary ) ? array() : $vocabulary['hosts'];
	}

	/**
	 * Adds the hosts a site lists through a filter to the vocabulary file's own. Only a bare host name
	 * (lower case, with at least one dot) is added: an entry with a scheme, path, port or user is dropped,
	 * so the filter can widen the list by names and nothing else.
	 *
	 * @param string[] $hosts The vocabulary file's hosts.
	 * @return string[]
	 */
	private static function site_embed_hosts( array $hosts ) {
		/**
		 * Hosts that course texts may embed, in addition to the vocabulary file's own. Each is a bare host name
		 * (for example video.example.org); an entry with a scheme, a path, a port or no dot is dropped.
		 */
		$added = apply_filters( 'iarf_lms_embed_hosts', array() );
		foreach ( is_array( $added ) ? $added : array() as $candidate ) {
			$host = is_string( $candidate ) ? strtolower( trim( $candidate ) ) : '';
			if ( 1 === preg_match( self::EMBED_HOST, $host ) && ! in_array( $host, $hosts, true ) ) {
				$hosts[] = $host;
			}
		}
		return array_values( $hosts );
	}

	/**
	 * Validate and index a decoded vocabulary (format v1).
	 *
	 * @param array $raw Decoded file.
	 * @return array|WP_Error
	 */
	private static function compile( array $raw ) {
		if ( 1 !== ( $raw['version'] ?? null ) || ! is_array( $raw['elements'] ?? null ) || ! is_array( $raw['root']['children'] ?? null ) ) {
			return self::vocabulary_error( 'The text vocabulary is not format version 1.' );
		}
		$limits    = is_array( $raw['limits'] ?? null ) ? $raw['limits'] : array();
		$max_bytes = (int) ( $limits['max_bytes'] ?? 262144 );
		$max_elems = (int) ( $limits['max_elements'] ?? 4096 );
		$max_depth = (int) ( $limits['max_depth'] ?? 32 );
		$protocols = array_values( array_filter( array_map( 'strval', (array) ( $raw['url_protocols'] ?? array() ) ) ) );
		$hosts     = array_values( array_map( 'strtolower', array_map( 'strval', (array) ( $raw['embed_hosts'] ?? array() ) ) ) );
		$groups    = is_array( $raw['groups'] ?? null ) ? $raw['groups'] : array();

		$entries = array();
		$by_tag  = array();
		foreach ( $raw['elements'] as $key => $spec ) {
			$key = (string) $key;
			if ( ! is_array( $spec ) || ! is_string( $spec['tag'] ?? null ) || ! preg_match( '/^[a-z][a-z0-9-]*$/', $spec['tag'] ) ) {
				return self::vocabulary_error( 'Text vocabulary entry ' . $key . ' has no valid tag.' );
			}
			$attributes = array();
			foreach ( (array) ( $spec['attributes'] ?? array() ) as $name => $attribute ) {
				$name = strtolower( (string) $name );
				if ( ! is_array( $attribute ) || ! in_array( $attribute['kind'] ?? null, array( 'url', 'embed_url', 'pattern', 'enum', 'text', 'classes', 'style', 'heading_id' ), true ) ) {
					return self::vocabulary_error( 'Text vocabulary attribute ' . $key . '.' . $name . ' has no valid kind.' );
				}
				foreach ( array_merge( array( (string) ( $attribute['pattern'] ?? '' ) ), array_map( 'strval', (array) ( $attribute['patterns'] ?? array() ) ) ) as $pattern ) {
					if ( '' !== $pattern && false === @preg_match( self::regex( $pattern ), '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Validating a configured pattern.
						return self::vocabulary_error( 'Text vocabulary attribute ' . $key . '.' . $name . ' has an invalid pattern.' );
					}
				}
				$attributes[ $name ] = $attribute;
			}
			$match_class     = isset( $spec['match_class'] ) && is_string( $spec['match_class'] ) && '' !== $spec['match_class'] ? $spec['match_class'] : null;
			$entries[ $key ] = array(
				'key'         => $key,
				'tag'         => $spec['tag'],
				'match_class' => $match_class,
				'children'    => array_map( 'strval', (array) ( $spec['children'] ?? array() ) ),
				'attributes'  => $attributes,
				'required'    => array_map( 'strtolower', array_map( 'strval', (array) ( $spec['required_attributes'] ?? array() ) ) ),
			);
			$by_tag[ $spec['tag'] ][ null === $match_class ? 'plain' : 'classed' ][] = $key;
		}
		foreach ( $by_tag as $tag => $lists ) {
			$by_tag[ $tag ] = array_merge( $lists['classed'] ?? array(), $lists['plain'] ?? array() );
		}

		$expanded = array();
		foreach ( $entries as $key => $entry ) {
			$children = self::expand( $entry['children'], $groups, $entries );
			if ( is_wp_error( $children ) ) {
				return $children;
			}
			$expanded[ $key ] = $children;
		}
		$root = self::expand( array_map( 'strval', $raw['root']['children'] ), $groups, $entries );
		if ( is_wp_error( $root ) ) {
			return $root;
		}

		$kses = array();
		foreach ( $entries as $entry ) {
			$kses[ $entry['tag'] ] = $kses[ $entry['tag'] ] ?? array();
			foreach ( array_keys( $entry['attributes'] ) as $name ) {
				$kses[ $entry['tag'] ][ $name ] = true;
			}
		}

		$inline_tags = array();
		if ( isset( $groups['inline'] ) ) {
			$inline = self::expand( array( '@inline' ), $groups, $entries );
			if ( ! is_wp_error( $inline ) ) {
				foreach ( array_keys( $inline['keys'] ) as $key ) {
					$inline_tags[ $entries[ $key ]['tag'] ] = true;
				}
			}
		}

		return array(
			'raw'         => $raw,
			'max_bytes'   => $max_bytes,
			'max_elements' => $max_elems,
			'max_depth'   => $max_depth,
			'tags'        => array_fill_keys( array_keys( $by_tag ), true ),
			'protocols'   => $protocols,
			'hosts'       => $hosts,
			'entries'     => $entries,
			'by_tag'      => $by_tag,
			'children'    => $expanded,
			'root'        => $root,
			'kses'        => $kses,
			'inline_tags' => $inline_tags,
			'checks'      => array_values( array_map( 'strval', (array) ( $raw['checks'] ?? array() ) ) ),
		);
	}

	/**
	 * Expand a children list (entry keys, @group, #text) into a set.
	 *
	 * @param string[] $list    Children list.
	 * @param array    $groups  Vocabulary groups.
	 * @param array    $entries Entries by key.
	 * @param string[] $seen    Groups being expanded (cycle guard).
	 * @return array{keys:array<string,bool>,text:bool}|WP_Error
	 */
	private static function expand( array $list, array $groups, array $entries, array $seen = array() ) {
		$result = array( 'keys' => array(), 'text' => false );
		foreach ( $list as $item ) {
			if ( '#text' === $item ) {
				$result['text'] = true;
			} elseif ( str_starts_with( $item, '@' ) ) {
				$name = substr( $item, 1 );
				if ( ! is_array( $groups[ $name ] ?? null ) ) {
					return self::vocabulary_error( 'Text vocabulary group ' . $name . ' is not defined.' );
				}
				if ( in_array( $name, $seen, true ) ) {
					continue;
				}
				$inner = self::expand( array_map( 'strval', $groups[ $name ] ), $groups, $entries, array_merge( $seen, array( $name ) ) );
				if ( is_wp_error( $inner ) ) {
					return $inner;
				}
				$result['keys'] += $inner['keys'];
				$result['text']  = $result['text'] || $inner['text'];
			} elseif ( isset( $entries[ $item ] ) ) {
				$result['keys'][ $item ] = true;
			} else {
				return self::vocabulary_error( 'Text vocabulary names an unknown entry ' . $item . '.' );
			}
		}
		return $result;
	}

	/**
	 * The vocabulary entry for an element, by tag and class list.
	 *
	 * @param array    $vocabulary Compiled vocabulary.
	 * @param string   $tag        Lower-case tag.
	 * @param string[] $classes    Class tokens.
	 * @return array|null
	 */
	private static function entry_for( array $vocabulary, $tag, array $classes ) {
		foreach ( $vocabulary['by_tag'][ $tag ] ?? array() as $key ) {
			$entry = $vocabulary['entries'][ $key ];
			if ( null === $entry['match_class'] || in_array( $entry['match_class'], $classes, true ) ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Parse a fragment read-only and check it against the vocabulary.
	 *
	 * @param string $html       Fragment.
	 * @param array  $vocabulary Compiled vocabulary.
	 * @return array{text:string,elements:array,texts:array}|WP_Error Facts for counts and checks.
	 */
	private static function walk( $html, array $vocabulary ) {
		$root = self::parse( $html, $vocabulary );
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$count = $root->getElementsByTagName( '*' )->length;
		if ( $count > $vocabulary['max_elements'] ) {
			return self::too_large( 'elements', $vocabulary['max_elements'] );
		}
		$facts = array( 'text' => '', 'elements' => array() );
		$error = self::walk_children( $root, $vocabulary['root'], 'body', $vocabulary, $facts, 1 );
		if ( is_wp_error( $error ) ) {
			return $error;
		}
		$facts['texts'] = self::text_nodes( $root, 'body' );
		return $facts;
	}

	/**
	 * Rewrite each literal ">" inside a tag as "&gt;", touching no other byte.
	 *
	 * The tag processor tokenises as a browser does, so a tag token runs from its
	 * "<" to the first ">" outside quotes: every other ">" in the token lies in a
	 * quoted attribute value (names and unquoted values end at ">"), and the
	 * rewrite changes no attribute's value, only its spelling. Elements whose
	 * content is raw text (iframe, script, textarea…) are one token, content and
	 * end tag included, so they are left alone: a ">" in such an opener still
	 * reaches kses, and the text and sequence checks refuse what it breaks.
	 *
	 * @param string $html Fragment.
	 * @return string
	 */
	private static function escape_attribute_gt( $html ) {
		if ( ! str_contains( $html, '<' ) ) {
			return $html;
		}
		$processor = new class( $html ) extends WP_HTML_Tag_Processor {
			/**
			 * Byte span of the current token.
			 *
			 * @return array{0:int,1:int}|null
			 */
			public function token_span() {
				if ( ! $this->set_bookmark( 'iarf-token' ) ) {
					return null;
				}
				$span = $this->bookmarks['iarf-token'];
				return array( (int) $span->start, (int) $span->length );
			}
		};
		$escaped = '';
		$at      = 0;
		while ( $processor->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			if ( ! $processor->is_tag_closer() && in_array( $processor->get_tag(), array( 'IFRAME', 'NOEMBED', 'NOFRAMES', 'NOSCRIPT', 'PLAINTEXT', 'SCRIPT', 'STYLE', 'TEXTAREA', 'TITLE', 'XMP' ), true ) ) {
				continue;
			}
			$span = $processor->token_span();
			if ( null === $span ) {
				continue;
			}
			list( $start, $length ) = $span;
			$inner                  = substr( $html, $start, $length - 1 );
			if ( '>' !== substr( $html, $start + $length - 1, 1 ) || ! str_contains( $inner, '>' ) ) {
				continue;
			}
			$escaped .= substr( $html, $at, $start - $at ) . str_replace( '>', '&gt;', $inner ) . '>';
			$at       = $start + $length;
		}
		return 0 === $at ? $html : $escaped . substr( $html, $at );
	}

	/**
	 * Every text node under a node, in document order, with its place.
	 *
	 * @param DOMNode $parent Parent node.
	 * @param string  $path   Parent path (as the walk writes it).
	 * @return array<int,array{0:string,1:string}> [ path, text ] pairs.
	 */
	private static function text_nodes( DOMNode $parent, $path ) {
		$texts   = array();
		$indexes = array();
		foreach ( $parent->childNodes as $node ) {
			if ( XML_TEXT_NODE === $node->nodeType ) {
				$texts[] = array( $path . ' > #text', (string) $node->nodeValue );
			} elseif ( XML_ELEMENT_NODE === $node->nodeType ) {
				$tag             = strtolower( $node->nodeName );
				$indexes[ $tag ] = ( $indexes[ $tag ] ?? 0 ) + 1;
				foreach ( self::text_nodes( $node, $path . ' > ' . $tag . '[' . $indexes[ $tag ] . ']' ) as $text ) {
					$texts[] = $text;
				}
			}
		}
		return $texts;
	}

	/**
	 * Refuse when the text content differs between two readings of the text.
	 *
	 * @param array $before Text nodes of the input.
	 * @param array $after  Text nodes of a later stage.
	 * @return WP_Error|null
	 */
	private static function text_change( array $before, array $after ) {
		$count = max( count( $before ), count( $after ) );
		for ( $i = 0; $i < $count; ++$i ) {
			if ( ( $before[ $i ] ?? null ) === ( $after[ $i ] ?? null ) ) {
				continue;
			}
			$place = (string) ( $before[ $i ][0] ?? ( $after[ $i ][0] ?? 'body' ) );
			if ( str_contains( (string) ( $before[ $i ][1] ?? '' ), '<' ) ) {
				return self::refused( $place, '#text', 'unescaped_less_than', sprintf( 'The text has a bare "<" at %s, which would cut the text short. Write < as &lt;.', $place ) );
			}
			return self::refused( $place, '#text', 'text_would_change', sprintf( 'Normalising would change the text at %s. Write & as &amp; and < as &lt;.', $place ) );
		}
		return null;
	}

	/**
	 * Check the children of one node.
	 *
	 * @param DOMNode $parent     Parent node.
	 * @param array   $allowed    Allowed children set.
	 * @param string  $path       Parent path.
	 * @param array   $vocabulary Compiled vocabulary.
	 * @param array   $facts      Collected facts.
	 * @param int     $depth      Nesting depth of the children (top-level blocks are 1).
	 * @param string  $parent_key Vocabulary key of the parent element ('' at the root).
	 * @return true|WP_Error
	 */
	private static function walk_children( DOMNode $parent, array $allowed, $path, array $vocabulary, array &$facts, $depth, $parent_key = '' ) {
		$indexes = array();
		foreach ( $parent->childNodes as $node ) {
			if ( XML_TEXT_NODE === $node->nodeType ) {
				$text = (string) $node->nodeValue;
				if ( ! $allowed['text'] && '' !== trim( $text, " \t\n\r\f" ) ) {
					return self::refused( $path . ' > #text', '#text', 'text_not_allowed' );
				}
				$facts['text'] .= $text;
				continue;
			}
			if ( XML_ELEMENT_NODE !== $node->nodeType ) {
				$name = XML_COMMENT_NODE === $node->nodeType ? '#comment' : '#node';
				return self::refused( $path . ' > ' . $name, $name, 'node_not_allowed' );
			}
			if ( $depth > $vocabulary['max_depth'] ) {
				return self::too_large( 'depth', $vocabulary['max_depth'] );
			}
			/** @var DOMElement $node */
			$tag             = strtolower( $node->nodeName );
			$indexes[ $tag ] = ( $indexes[ $tag ] ?? 0 ) + 1;
			$here            = $path . ' > ' . $tag . '[' . $indexes[ $tag ] . ']';
			// An image belongs only to a text figure, wherever else it appears:
			// it keeps the refusal an unlisted image always had.
			if ( 'img' === $tag && 'figure.iarf-figure' !== $parent_key ) {
				return self::refused( $here, $tag, 'element_not_allowed' );
			}
			// A figure caption is plain text, like a Mermaid caption: no element
			// belongs inside it, whatever the vocabulary lists elsewhere.
			if ( 'figcaption' === $parent_key ) {
				return self::refused( $here, $tag, 'element_not_allowed' );
			}
			$classes         = self::class_tokens( $node->getAttribute( 'class' ) );
			$entry           = self::entry_for( $vocabulary, $tag, $classes );
			if ( null === $entry ) {
				return self::refused( $here, $tag, 'element_not_allowed' );
			}
			if ( ! isset( $allowed['keys'][ $entry['key'] ] ) ) {
				return self::refused( $here, $tag, 'not_allowed_here' );
			}
			if ( 'figure.iarf-figure' === $entry['key'] ) {
				$shape = self::figure_shape( $node, $here );
				if ( is_wp_error( $shape ) ) {
					return $shape;
				}
			}
			foreach ( $entry['attributes'] as $name => $attribute ) {
				if ( ! $node->hasAttribute( $name ) ) {
					continue;
				}
				$address = self::address_refusal( $attribute['kind'], $node->getAttribute( $name ), $vocabulary );
				if ( null !== $address ) {
					return self::refused( $here, $tag, $address );
				}
			}
			foreach ( $entry['required'] as $name ) {
				if ( ! $node->hasAttribute( $name ) ) {
					return self::refused( $here, $tag, 'required_attribute_missing' );
				}
			}
			$facts['elements'][] = array(
				'path'    => $here,
				'tag'     => $tag,
				'classes' => $classes,
				'node'    => $node,
			);
			$inline = isset( $vocabulary['inline_tags'][ $tag ] );
			if ( ! $inline ) {
				$facts['text'] .= ' ';
			}
			$error = self::walk_children( $node, $vocabulary['children'][ $entry['key'] ], $here, $vocabulary, $facts, $depth + 1, $entry['key'] );
			if ( is_wp_error( $error ) ) {
				return $error;
			}
			if ( ! $inline ) {
				$facts['text'] .= ' ';
			}
		}
		return true;
	}

	/**
	 * A text figure holds exactly one image, then an optional plain-text caption.
	 *
	 * The vocabulary lists a children set, which cannot state order or count, so
	 * the figure's own fixed shape is stated here: img, then an optional
	 * figcaption. Nothing else may sit between or around them.
	 *
	 * @param DOMElement $figure The figure element.
	 * @param string     $path   Place of the figure.
	 * @return true|WP_Error
	 */
	private static function figure_shape( DOMElement $figure, $path ) {
		$elements = array();
		foreach ( $figure->childNodes as $child ) {
			if ( XML_ELEMENT_NODE === $child->nodeType ) {
				$elements[] = strtolower( $child->nodeName );
			}
		}
		if ( array( 'img' ) === $elements || array( 'img', 'figcaption' ) === $elements ) {
			return true;
		}
		return self::refused( $path, 'figure', 'figure_structure', 'A figure holds one image and then an optional caption.' );
	}

	/**
	 * Load a fragment into a private DOM and return its root element.
	 *
	 * libxml repairs what it cannot read, differently from a browser, and past
	 * 256 levels stops building the tree while still reporting success. So every
	 * libxml error refuses the text, except the notice it raises for an HTML5 tag
	 * it does not know that the vocabulary lists (figure, figcaption, time) and a
	 * bare "&" that no name follows.
	 *
	 * @param string $html       Fragment.
	 * @param array  $vocabulary Compiled vocabulary.
	 * @return DOMElement|WP_Error
	 */
	private static function parse( $html, array $vocabulary ) {
		$prefix   = '<?xml encoding="UTF-8"><html><body><div id="' . self::ROOT_ID . '">';
		$previous = libxml_use_internal_errors( true );
		libxml_clear_errors();
		try {
			$dom    = new DOMDocument( '1.0', 'UTF-8' );
			$ok     = $dom->loadHTML( $prefix . $html . '</div></body></html>', LIBXML_NONET | LIBXML_COMPACT | LIBXML_HTML_NODEFDTD );
			$errors = libxml_get_errors();
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
		foreach ( $errors as $error ) {
			$message = trim( (string) $error->message );
			if ( 801 === (int) $error->code && preg_match( '/^Tag ([a-z][a-z0-9-]*) invalid$/', $message, $match ) && isset( $vocabulary['tags'][ $match[1] ] ) ) {
				continue;
			}
			// A bare "&" followed by a space or another non-name character
			// ("Tom & Jerry") reads as a literal ampersand to libxml and to a
			// browser alike, and kses stores it as "&amp;". "&name" without a
			// semicolon (code 23) stays refused: browsers decode some of those.
			// Code 68 also covers "error parsing attribute name" (`<p "x"=1>`),
			// which a browser reads differently: only the ampersand case passes.
			if ( 68 === (int) $error->code && 'htmlParseEntityRef: no name' === $message ) {
				continue;
			}
			if ( false !== stripos( $message, 'excessive depth' ) ) {
				return self::too_large( 'depth', $vocabulary['max_depth'] );
			}
			// Columns on line 1 count the wrapper; an error found at the wrapper's
			// closing tags (a stray end tag) has no place in the text itself.
			$line   = (int) $error->line;
			$column = 1 === $line ? (int) $error->column - strlen( $prefix ) : (int) $error->column;
			$known  = $column >= 1 && ( 1 !== $line || $column <= strlen( $html ) );
			if ( 23 === (int) $error->code || str_starts_with( $message, 'htmlParseEntityRef' ) ) {
				$reason = 'unescaped_ampersand';
				$hint   = ' Write & as &amp;.';
			} elseif ( false !== stripos( $message, 'invalid element name' ) ) {
				$reason = 'unescaped_less_than';
				$hint   = ' Write < as &lt;.';
			} else {
				$reason = 'markup_malformed';
				$hint   = '';
			}
			return self::refused(
				'body',
				'#document',
				$reason,
				sprintf( 'The text is not well-formed HTML: %s%s.%s', rtrim( $message, '.' ), $known ? sprintf( ' (line %d, column %d)', $line, $column ) : '', $hint ),
				array(
					'line'   => $known ? $line : null,
					'column' => $known ? $column : null,
					'detail' => $message,
				)
			);
		}
		if ( ! $ok || null !== $dom->doctype ) {
			return self::refused( 'body', '#document', 'markup_unreadable' );
		}
		$root = null;
		$body = $dom->getElementsByTagName( 'body' )->item( 0 );
		if ( ! $body instanceof DOMElement ) {
			return self::refused( 'body', '#document', 'markup_unreadable' );
		}
		// Anything libxml moved out of the root (a stray closing tag, head
		// elements) would escape the walk: the root must be the only content.
		foreach ( $dom->getElementsByTagName( '*' ) as $element ) {
			if ( in_array( $element->nodeName, array( 'html', 'body' ), true ) ) {
				continue;
			}
			if ( 'div' === $element->nodeName && $element->parentNode === $body && self::ROOT_ID === $element->getAttribute( 'id' ) && null === $root ) {
				$root = $element;
				continue;
			}
			if ( null === $root || ! self::is_inside( $element, $root ) ) {
				return self::refused( 'body > ' . strtolower( $element->nodeName ), strtolower( $element->nodeName ), 'unbalanced_markup' );
			}
		}
		if ( ! $root instanceof DOMElement ) {
			return self::refused( 'body', '#document', 'markup_unreadable' );
		}
		foreach ( $body->childNodes as $node ) {
			if ( $node !== $root && ( XML_ELEMENT_NODE === $node->nodeType || '' !== trim( (string) $node->nodeValue ) ) ) {
				return self::refused( 'body', '#text', 'unbalanced_markup' );
			}
		}
		return $root;
	}

	/**
	 * @param DOMNode $node     Candidate descendant.
	 * @param DOMNode $ancestor Ancestor.
	 * @return bool
	 */
	private static function is_inside( DOMNode $node, DOMNode $ancestor ) {
		for ( $current = $node->parentNode; null !== $current; $current = $current->parentNode ) {
			if ( $current === $ancestor ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Plan heading ids (contract 4.2) from the sanitised text, in document order.
	 *
	 * @param DOMElement $root Root of the sanitised fragment.
	 * @return array<int,array{id:string,level:int,text:string}>
	 */
	/**
	 * Heading ids in document order; preferred ids ({heading_ids}) win by position.
	 *
	 * @param DOMElement $root      Parsed body root.
	 * @param string[]   $preferred Ids to use, in heading order.
	 * @return array<int,array{id:string,level:int,text:string}>
	 */
	private static function plan_heading_ids( DOMElement $root, array $preferred = array() ) {
		$headings = array();
		$used     = array();
		$position = 0;
		$preferred = array_values( $preferred );
		foreach ( $root->getElementsByTagName( '*' ) as $element ) {
			if ( ! preg_match( '/^h([2-4])$/', strtolower( $element->nodeName ), $match ) ) {
				continue;
			}
			++$position;
			$text = trim( (string) preg_replace( '/\s+/u', ' ', (string) $element->textContent ) );
			$given = $preferred[ $position - 1 ] ?? null;
			if ( is_string( $given ) && preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,79}$/D', $given ) ) {
				$id = $given;
			} else {
				$slug = self::slug( $text );
				$id   = strlen( $slug ) < 3 ? 'h-s' . $position : 'h-' . $slug;
			}
			$base = $id;
			for ( $n = 2; isset( $used[ $id ] ); ++$n ) {
				$id = $base . '-' . $n;
			}
			$used[ $id ] = true;
			$headings[]  = array(
				'id'    => $id,
				'level' => (int) $match[1],
				'text'  => $text,
			);
		}
		return $headings;
	}

	/**
	 * ASCII slug: accents removed, lower case, runs outside [a-z0-9] to "-", 60 characters.
	 *
	 * @param string $text Heading text.
	 * @return string
	 */
	public static function slug( $text ) {
		$ascii = function_exists( 'remove_accents' ) ? remove_accents( (string) $text, 'en_US' ) : (string) $text;
		$slug  = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $ascii ) ), '-' );
		return trim( substr( $slug, 0, 60 ), '-' );
	}

	/**
	 * Apply (or, with $headings null, only count) the attribute-level edits.
	 *
	 * The pass reads every token as a browser's tokeniser would and fails closed:
	 * a comment or other non-element token, a self-closing flag on a non-void tag,
	 * an element without a vocabulary entry or an address the vocabulary refuses
	 * is a refusal, and the elements it opens must be, in order, the elements the
	 * walk of the same text saw ($seen), so nothing the walk checked is skipped
	 * here and nothing here escaped the walk.
	 *
	 * @param string     $html       Fragment.
	 * @param array      $vocabulary Compiled vocabulary.
	 * @param array      $removed    Counts, keyed "attribute|name" / "class|name".
	 * @param array|null $headings   Planned heading ids; null counts without editing.
	 * @param array      $seen       Elements of the walk (path, tag), in document order.
	 * @return string|WP_Error Edited fragment (unchanged when counting).
	 */
	private static function edit_attributes( $html, array $vocabulary, array &$removed, $headings, array $seen ) {
		$processor = new WP_HTML_Tag_Processor( $html );
		$heading   = 0;
		$index     = 0;
		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();
			if ( '#text' === $type || ( '#tag' === $type && $processor->is_tag_closer() ) ) {
				continue;
			}
			$place = $seen[ $index ]['path'] ?? 'body';
			if ( '#tag' !== $type ) {
				return self::refused( $place, '#comment', 'node_not_allowed' );
			}
			$tag = strtolower( (string) $processor->get_tag() );
			if ( ( $seen[ $index ]['tag'] ?? null ) !== $tag ) {
				return self::refused( $place, $tag, 'markup_ambiguous' );
			}
			++$index;
			if ( $processor->has_self_closing_flag() && ! in_array( $tag, self::VOID_TAGS, true ) ) {
				return self::refused( $place, $tag, 'self_closing_tag' );
			}
			$classes = array();
			foreach ( $processor->class_list() as $class ) {
				$classes[] = (string) $class;
			}
			$entry = self::entry_for( $vocabulary, $tag, $classes );
			if ( null === $entry ) {
				return self::refused( $place, $tag, 'element_not_allowed' );
			}
			$is_heading = (bool) preg_match( '/^h[2-4]$/', $tag );
			foreach ( (array) $processor->get_attribute_names_with_prefix( '' ) as $name ) {
				$name      = strtolower( (string) $name );
				$attribute = $entry['attributes'][ $name ] ?? null;
				$value     = $processor->get_attribute( $name );
				if ( null === $attribute ) {
					self::count( $removed, 'attribute', $name );
					$processor->remove_attribute( $name );
					continue;
				}
				$string = is_string( $value ) ? $value : '';
				switch ( $attribute['kind'] ) {
					case 'pattern':
						if ( ! preg_match( self::regex( (string) ( $attribute['pattern'] ?? '' ) ), $string ) ) {
							self::count( $removed, 'attribute', $name );
							$processor->remove_attribute( $name );
						}
						break;
					case 'enum':
						if ( ! in_array( $string, array_map( 'strval', (array) ( $attribute['values'] ?? array() ) ), true ) ) {
							self::count( $removed, 'attribute', $name );
							$processor->remove_attribute( $name );
						}
						break;
					case 'classes':
						$kept = array();
						foreach ( self::class_tokens( $string ) as $token ) {
							if ( self::class_allowed( $token, $attribute ) ) {
								$kept[] = $token;
							} else {
								self::count( $removed, 'class', $token );
							}
						}
						if ( count( $kept ) !== count( self::class_tokens( $string ) ) ) {
							if ( $kept ) {
								$processor->set_attribute( 'class', implode( ' ', $kept ) );
							} else {
								$processor->remove_attribute( 'class' );
							}
						}
						break;
					case 'style':
						$kept    = array();
						$dropped = 0;
						foreach ( explode( ';', $string ) as $declaration ) {
							$declaration = trim( $declaration );
							if ( '' === $declaration ) {
								continue;
							}
							if ( self::matches_any( $declaration, (array) ( $attribute['patterns'] ?? array() ) ) ) {
								$kept[] = $declaration;
							} else {
								++$dropped;
							}
						}
						if ( $dropped ) {
							self::count( $removed, 'attribute', 'style', $dropped );
						}
						// The editor writes "prop: value; prop: value;" (trailing ";").
						$canonical = $kept ? implode( '; ', $kept ) . ';' : '';
						if ( '' === $canonical ) {
							$processor->remove_attribute( 'style' );
						} elseif ( $canonical !== $string ) {
							$processor->set_attribute( 'style', $canonical );
						}
						break;
					case 'heading_id':
						if ( ! $is_heading ) {
							$processor->remove_attribute( $name );
						}
						break;
					case 'url':
					case 'embed_url':
						$address = self::address_refusal( $attribute['kind'], $string, $vocabulary );
						if ( null !== $address ) {
							return self::refused( $place, $tag, $address );
						}
						break;
					default:
						// Text, with an optional maximum length: a longer value is
						// dropped and counted like any other invalid attribute value.
						$max = (int) ( $attribute['max_length'] ?? 0 );
						if ( $max > 0 ) {
							$length = function_exists( 'mb_strlen' ) ? mb_strlen( $string, 'UTF-8' ) : strlen( $string );
							if ( $length > $max ) {
								self::count( $removed, 'attribute', $name );
								$processor->remove_attribute( $name );
							}
						}
						break;
				}
			}
			if ( $is_heading && is_array( $headings ) ) {
				$planned = $headings[ $heading ]['id'] ?? null;
				++$heading;
				if ( null !== $planned && isset( $entry['attributes']['id'] ) && $processor->get_attribute( 'id' ) !== $planned ) {
					$processor->set_attribute( 'id', $planned );
				}
			}
		}
		if ( $processor->paused_at_incomplete_token() ) {
			return self::refused( $seen[ $index ]['path'] ?? 'body', '#document', 'unbalanced_markup' );
		}
		if ( $index !== count( $seen ) ) {
			return self::refused( $seen[ $index ]['path'] ?? 'body', (string) ( $seen[ $index ]['tag'] ?? '#document' ), 'markup_ambiguous' );
		}
		return null === $headings ? $html : $processor->get_updated_html();
	}

	/**
	 * Checks that never refuse (contract 4.4).
	 *
	 * @param array $facts      Final walk facts.
	 * @param array $outline    Outline.
	 * @param array $vocabulary Compiled vocabulary.
	 * @param array $context    Caller facts.
	 * @return array<int,array{code:string,message:string,anchor?:string}>
	 */
	private static function checks( array $facts, array $outline, array $vocabulary, array $context ) {
		$enabled = array_fill_keys( $vocabulary['checks'], true );
		$checks  = array();
		if ( isset( $enabled['heading_level_skipped'] ) ) {
			$previous = 1;
			foreach ( $outline as $heading ) {
				if ( $heading['level'] > $previous + 1 ) {
					$checks[] = array(
						'code'    => 'heading_level_skipped',
						'message' => sprintf( 'The heading "%s" skips a level (h%d after h%d).', $heading['text'], $heading['level'], $previous ),
						'anchor'  => $heading['id'],
					);
				}
				$previous = $heading['level'];
			}
		}
		if ( isset( $enabled['empty_heading'] ) ) {
			foreach ( $outline as $heading ) {
				if ( '' === $heading['text'] ) {
					$checks[] = array(
						'code'    => 'empty_heading',
						'message' => 'A heading has no text.',
						'anchor'  => $heading['id'],
					);
				}
			}
		}
		$attachments = isset( $context['attachment_ids'] ) && is_array( $context['attachment_ids'] ) ? array_map( 'intval', $context['attachment_ids'] ) : null;
		if ( isset( $enabled['image_without_alt'] ) ) {
			foreach ( $facts['elements'] as $element ) {
				if ( 'img' !== $element['tag'] ) {
					continue;
				}
				$alt = $element['node']->getAttribute( 'alt' );
				if ( '' === trim( (string) $alt ) ) {
					$checks[] = array(
						'code'    => 'image_without_alt',
						'message' => 'A figure image has no alt text.',
						'anchor'  => $element['path'],
					);
				}
			}
		}
		$seek_seen   = false;
		foreach ( $facts['elements'] as $element ) {
			if ( 'a' !== $element['tag'] ) {
				continue;
			}
			if ( isset( $enabled['material_not_attached'] ) && null !== $attachments && in_array( 'iarf-lms-material', $element['classes'], true ) ) {
				$resource = (int) $element['node']->getAttribute( 'data-iarf-resource-id' );
				if ( ! in_array( $resource, $attachments, true ) ) {
					$checks[] = array(
						'code'    => 'material_not_attached',
						'message' => sprintf( 'The material reference %d is not a material of this unit or course.', $resource ),
						'anchor'  => $element['path'],
					);
				}
			}
			if ( isset( $enabled['seek_without_recording'] ) && ! $seek_seen && array_key_exists( 'has_recording', $context ) && ! $context['has_recording'] && in_array( 'iarf-lms-seek', $element['classes'], true ) ) {
				$seek_seen = true;
				$checks[]  = array(
					'code'    => 'seek_without_recording',
					'message' => 'The text links to recording times, but the unit has no recording.',
					'anchor'  => $element['path'],
				);
			}
		}
		return $checks;
	}

	/**
	 * Whether an address is an allowed embed source under the real vocabulary
	 * (the rule the front end's `isPageEmbedUrl` applies; tests compare the two).
	 *
	 * @param string $value Embed address.
	 * @return bool
	 */
	public static function is_embed_url( $value ) {
		$vocabulary = self::vocabulary();
		return ! is_wp_error( $vocabulary ) && self::embed_allowed( (string) $value, $vocabulary['hosts'] );
	}

	/**
	 * The refusal reason for an address attribute, or null when it is allowed.
	 *
	 * @param string $kind       Attribute kind.
	 * @param string $value      Attribute value (entities decoded).
	 * @param array  $vocabulary Compiled vocabulary.
	 * @return string|null
	 */
	private static function address_refusal( $kind, $value, array $vocabulary ) {
		if ( 'embed_url' === $kind ) {
			return self::embed_allowed( (string) $value, $vocabulary['hosts'] ) ? null : 'embed_host_not_allowed';
		}
		if ( 'url' === $kind ) {
			return self::url_allowed( (string) $value, $vocabulary['protocols'] ) ? null : 'url_not_allowed';
		}
		return null;
	}

	/**
	 * An embed source: lower-cased, it starts with "https://<listed host>/", and it
	 * holds no backslash, whitespace or control character; parse_url must agree.
	 *
	 * @param string $value URL.
	 * @param array  $hosts Allowed hosts (lower case).
	 * @return bool
	 */
	private static function embed_allowed( $value, array $hosts ) {
		if ( 0 !== preg_match( self::EMBED_FORBIDDEN, $value ) ) {
			return false;
		}
		$lower  = strtolower( $value );
		$listed = false;
		foreach ( $hosts as $host ) {
			if ( str_starts_with( $lower, 'https://' . $host . '/' ) ) {
				$listed = true;
				break;
			}
		}
		$parts = $listed ? parse_url( $value ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure parsing, no request.
		return is_array( $parts ) && 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
			&& in_array( strtolower( (string) ( $parts['host'] ?? '' ) ), $hosts, true );
	}

	/**
	 * A link address: a "#fragment", a path starting with exactly one "/", or one
	 * of the vocabulary's protocols followed by ":"; never a control character or
	 * a backslash (browsers read "/\host" as "//host").
	 *
	 * @param string   $value     URL (entities decoded).
	 * @param string[] $protocols Allowed protocols.
	 * @return bool
	 */
	private static function url_allowed( $value, array $protocols ) {
		if ( '' === $value || 0 !== preg_match( self::CONTROL_CHARACTERS, $value ) || str_contains( $value, '\\' ) ) {
			return false;
		}
		if ( '#' === $value[0] ) {
			return true;
		}
		if ( '/' === $value[0] ) {
			return '/' !== ( $value[1] ?? '' );
		}
		foreach ( $protocols as $protocol ) {
			if ( 0 === strncasecmp( $value, $protocol . ':', strlen( $protocol ) + 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param string $token     Class token.
	 * @param array  $attribute Attribute spec.
	 * @return bool
	 */
	private static function class_allowed( $token, array $attribute ) {
		return in_array( $token, array_map( 'strval', (array) ( $attribute['values'] ?? array() ) ), true )
			|| self::matches_any( $token, (array) ( $attribute['patterns'] ?? array() ) );
	}

	/**
	 * @param string $value    Value.
	 * @param array  $patterns Patterns.
	 * @return bool
	 */
	private static function matches_any( $value, array $patterns ) {
		foreach ( $patterns as $pattern ) {
			if ( preg_match( self::regex( (string) $pattern ), $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param string $pattern Vocabulary pattern (no delimiters).
	 * @return string PCRE pattern.
	 */
	private static function regex( $pattern ) {
		// D: "$" matches only at the very end, not before a final newline.
		return '~' . str_replace( '~', '\~', $pattern ) . '~uD';
	}

	/**
	 * @param string $value Class attribute.
	 * @return string[]
	 */
	private static function class_tokens( $value ) {
		return array_values( array_filter( preg_split( '/[ \t\n\r\f]+/', (string) $value ) ?: array(), static fn( $token ) => '' !== $token ) );
	}

	/**
	 * @param array  $removed Counts.
	 * @param string $kind    attribute|class.
	 * @param string $name    Name.
	 * @param int    $count   Increment.
	 */
	private static function count( array &$removed, $kind, $name, $count = 1 ) {
		$key             = $kind . '|' . $name;
		$removed[ $key ] = ( $removed[ $key ] ?? 0 ) + $count;
	}

	/**
	 * @param array $removed Counts keyed "kind|name".
	 * @return array<int,array<string,int|string>>
	 */
	private static function sorted_removed( array $removed ) {
		ksort( $removed, SORT_STRING );
		$list = array();
		foreach ( $removed as $key => $count ) {
			list( $kind, $name ) = explode( '|', $key, 2 );
			$list[]              = array(
				$kind   => $name,
				'count' => $count,
			);
		}
		return $list;
	}

	/**
	 * @param string      $path    Place.
	 * @param string      $tag     Tag or node name.
	 * @param string      $reason  Reason code.
	 * @param string|null $message Message, when the default does not fit.
	 * @param array       $facts   More facts for the place (libxml's line, column, detail).
	 * @return WP_Error
	 */
	private static function refused( $path, $tag, $reason, $message = null, array $facts = array() ) {
		return new WP_Error(
			'page_markup_refused',
			$message ?? sprintf( 'The text contains markup that is not allowed (%s at %s: %s).', $tag, $path, $reason ),
			array(
				'status' => 422,
				'place'  => array_merge(
					array(
						'path'   => $path,
						'tag'    => $tag,
						'reason' => $reason,
					),
					$facts
				),
			)
		);
	}

	/**
	 * @param string $limit bytes|elements|depth.
	 * @param int    $max   Limit.
	 * @return WP_Error
	 */
	private static function too_large( $limit, $max ) {
		$unit = 'depth' === $limit ? 'levels of nesting' : $limit;
		return new WP_Error( 'page_too_large', sprintf( 'The text is too large (more than %d %s).', $max, $unit ), array( 'status' => 422, 'limit' => $limit, 'max' => $max ) );
	}

	/**
	 * @param string $message Detail.
	 * @return WP_Error
	 */
	private static function vocabulary_error( $message ) {
		return new WP_Error( 'page_vocabulary_unavailable', $message, array( 'status' => 503 ) );
	}
}
