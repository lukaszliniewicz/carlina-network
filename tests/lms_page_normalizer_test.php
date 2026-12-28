<?php
/**
 * Course-text normaliser (P2 contract, section 4) against the real vocabulary
 * file and fixture F: idempotence, refusals that name their place, caps, heading
 * ids, removed counts, word counts and checks. Needs pinned WordPress core
 * (wp_kses, WP_HTML_Tag_Processor, remove_accents); fails without it.
 *
 *   php ../tests/lms_page_normalizer_test.php        (from frontend/)
 */

declare(strict_types=1);

require __DIR__ . '/lms_page_wp_core.php';
if ( '' === iarf_lms_page_wp_core() ) {
	fwrite( STDERR, "FAIL LMS page normaliser: no WordPress core found (set WP_CORE_PATH).\n" );
	exit( 1 );
}
if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		private $code; private $message; private $data;
		public function __construct( $code = '', $message = '', $data = null ) { $this->code = (string) $code; $this->message = (string) $message; $this->data = $data; }
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( $value ): bool { return $value instanceof WP_Error; } }

$root = dirname( __DIR__ );
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-page-normalizer.php';

$checks = 0;
function normaliser_check( bool $condition, string $message ): void {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
}
function normalise( string $html, array $context = array() ) {
	return IARF_LMS_Page_Normalizer::normalise( $html, $context );
}
function refused_at( $result, string $path, string $tag, string $reason ): bool {
	return is_wp_error( $result ) && 'page_markup_refused' === $result->get_error_code()
		&& 422 === ( $result->get_error_data()['status'] ?? null )
		&& array( 'path' => $path, 'tag' => $tag, 'reason' => $reason ) === ( $result->get_error_data()['place'] ?? null );
}

// The real vocabulary loads (packet A's file) and fixture F is a fixed point.
$vocabulary = IARF_LMS_Page_Normalizer::raw_vocabulary();
normaliser_check( is_array( $vocabulary ) && 1 === $vocabulary['version'] && count( $vocabulary['elements'] ) > 10, 'the real vocabulary file did not load' );
$fixture_path = $root . '/tests/fixtures/lms-page/fixture.html';
normaliser_check( is_readable( $fixture_path ), 'fixture F is missing' );
$fixture = rtrim( (string) file_get_contents( $fixture_path ), "\n" );
$first   = normalise( $fixture, array( 'source_language' => 'en' ) );
normaliser_check( is_array( $first ) && $first['body'] === $fixture, 'normalise(F) is not F' );
normaliser_check( array() === $first['removed'], 'F reported removals' );
normaliser_check( hash( 'sha256', $fixture ) === $first['body_hash'], 'body_hash is not sha256 of the body' );
$second = normalise( $first['body'], array( 'source_language' => 'en' ) );
normaliser_check( $second === $first, 'normalising twice changed the result' );
$f_ids = array_column( $first['outline'], 'id' );
normaliser_check( count( $f_ids ) === count( array_unique( $f_ids ) ), 'F outline ids are not unique' );

// Idempotence on a messy input: the second pass changes nothing and removes nothing.
$messy = '<h2 id="author" class="big" onclick="x()">Intro</h2><p style="color: red">A <a href="https://example.org" target="_top" data-x="1">link</a>.</p>'
	. '<div class="tableWrapper extra"><table style="width: 350px;color: red;"><colgroup><col style="width: 200px"></colgroup><tbody><tr><td style="text-align: center; font-weight: bold" colspan="1"><p>x</p></td></tr></tbody></table></div>';
$once  = normalise( $messy );
normaliser_check( is_array( $once ), 'messy input was refused' );
$twice = normalise( $once['body'] );
normaliser_check( is_array( $twice ) && $twice['body'] === $once['body'] && array() === $twice['removed'], 'normalisation is not idempotent' );
normaliser_check( false !== strpos( $once['body'], '<table style="width: 350px;">' ), 'a kept table style is not "prop: value;"' );
normaliser_check( false !== strpos( $once['body'], '<col style="width: 200px;">' ), 'a kept col style lacks the trailing semicolon' );
normaliser_check( false !== strpos( $once['body'], '<td style="text-align: center;" colspan="1">' ), 'a cell style kept a dropped declaration' );
normaliser_check( false !== strpos( $once['body'], '<h2 id="h-intro">' ), 'the author id was not replaced' );
normaliser_check( false === strpos( $once['body'], 'onclick' ) && false === strpos( $once['body'], 'data-x' ) && false === strpos( $once['body'], 'target="_top"' ), 'unlisted or invalid attributes survived' );
// removed: sorted by key then name; style counts declarations, classes count tokens.
$expected_removed = array(
	array( 'attribute' => 'class', 'count' => 1 ),
	array( 'attribute' => 'data-x', 'count' => 1 ),
	array( 'attribute' => 'onclick', 'count' => 1 ),
	array( 'attribute' => 'style', 'count' => 3 ),
	array( 'attribute' => 'target', 'count' => 1 ),
	array( 'class' => 'extra', 'count' => 1 ),
);
normaliser_check( $expected_removed === $once['removed'], 'removed counts differ: ' . json_encode( $once['removed'] ) );

// Refusals name the place: 1-based index among same-tag siblings.
normaliser_check( refused_at( normalise( '<p>a</p><p>b</p><img src="https://example.org/x.png">' ), 'body > img[1]', 'img', 'element_not_allowed' ), 'img was not refused at its place' );
normaliser_check( refused_at( normalise( '<div class="tableWrapper"><table><tbody><tr><td><p>a</p></td></tr><tr><td><p>b</p></td><td><img src="x"></td></tr></tbody></table></div>' ), 'body > div[1] > table[1] > tbody[1] > tr[2] > td[2] > img[1]', 'img', 'element_not_allowed' ), 'nested refusal path is wrong' );
normaliser_check( refused_at( normalise( '<p>Hi <span class="mention" data-type="mention" data-id="7">@Jane</span></p>' ), 'body > p[1] > span[1]', 'span', 'not_allowed_here' ), 'a mention was not refused' );
normaliser_check( refused_at( normalise( '<h1>Title</h1>' ), 'body > h1[1]', 'h1', 'element_not_allowed' ), 'h1 was not refused' );
normaliser_check( refused_at( normalise( '<div>plain</div>' ), 'body > div[1]', 'div', 'element_not_allowed' ), 'a plain div was not refused' );
normaliser_check( refused_at( normalise( '<li>loose</li>' ), 'body > li[1]', 'li', 'not_allowed_here' ), 'a misplaced li was not refused' );
normaliser_check( refused_at( normalise( '<div class="iarf-iframe-wrapper"><iframe src="https://evil.example/embed/1"></iframe></div>' ), 'body > div[1] > iframe[1]', 'iframe', 'embed_host_not_allowed' ), 'an embed outside the list was not refused' );
normaliser_check( refused_at( normalise( '<div class="iarf-iframe-wrapper"><iframe src="data:text/html,x"></iframe></div>' ), 'body > div[1] > iframe[1]', 'iframe', 'embed_host_not_allowed' ), 'a data: embed was not refused' );
normaliser_check( refused_at( normalise( 'loose text' ), 'body > #text', '#text', 'text_not_allowed' ), 'root text was not refused' );
normaliser_check( refused_at( normalise( '<p>a<!-- c --></p>' ), 'body > p[1] > #comment', '#comment', 'node_not_allowed' ), 'a comment was not refused' );
normaliser_check( refused_at( normalise( '<p>a</p><script>alert(1)</script>' ), 'body > script[1]', 'script', 'element_not_allowed' ), 'script was not refused' );
normaliser_check( refused_at( normalise( '<p><a class="iarf-lms-seek" href="#recording">09:42</a></p>' ), 'body > p[1] > a[1]', 'a', 'required_attribute_missing' ), 'a seek link without its time was not refused' );
$stray = normalise( '<p>a</p></div><p>b</p>' );
normaliser_check( is_wp_error( $stray ) && 'markup_malformed' === ( $stray->get_error_data()['place']['reason'] ?? '' ), 'a stray closing tag escaped the walk' );
// A required attribute that the edits drop refuses the element in the last walk.
normaliser_check( refused_at( normalise( '<p><a class="iarf-lms-seek" data-iarf-seek="nine" href="#recording">x</a></p>' ), 'body > p[1] > a[1]', 'a', 'required_attribute_missing' ), 'an invalid required attribute was not refused after the edits' );

// Caps.
$too_many = normalise( str_repeat( '<p>x</p>', 4097 ) );
normaliser_check( is_wp_error( $too_many ) && 'page_too_large' === $too_many->get_error_code() && 'elements' === $too_many->get_error_data()['limit'], 'the element cap was not enforced' );
$too_big = normalise( '<p>' . str_repeat( 'a', 262145 ) . '</p>' );
normaliser_check( is_wp_error( $too_big ) && 'page_too_large' === $too_big->get_error_code() && 'bytes' === $too_big->get_error_data()['limit'], 'the byte cap was not enforced' );

// Heading ids: h- + slug, short slugs h-s<n>, duplicates -2/-3, 60 characters.
$headings = normalise( '<h2>Café Society!</h2><h3>Q1</h3><h2>Café society</h2><h4>?</h4><h2>Café   Society</h2><h3>' . str_repeat( 'abcdefghij ', 8 ) . '</h3><h2>Grüße aus Łódź</h2><h3>' . str_repeat( 'abcdefghi ', 8 ) . '</h3>' );
normaliser_check( is_array( $headings ), 'headings were refused' );
$ids = array_column( $headings['outline'], 'id' );
normaliser_check( array( 'h-cafe-society', 'h-s2', 'h-cafe-society-2', 'h-s4', 'h-cafe-society-3', 'h-abcdefghij-abcdefghij-abcdefghij-abcdefghij-abcdefghij-abcde', 'h-gruse-aus-lodz', 'h-abcdefghi-abcdefghi-abcdefghi-abcdefghi-abcdefghi-abcdefghi' ) === $ids, 'heading ids differ: ' . json_encode( $ids ) );
normaliser_check( 60 === strlen( substr( $ids[5], 2 ) ) && 59 === strlen( substr( $ids[7], 2 ) ), 'a long slug was not cut at 60 and trimmed of a final hyphen' );
normaliser_check( array( 'id' => 'h-cafe-society-3', 'level' => 2, 'text' => 'Café Society' ) === $headings['outline'][4], 'outline text is not whitespace-collapsed' );
normaliser_check( false !== strpos( $headings['body'], '<h3 id="h-s2">Q1</h3>' ), 'the body does not carry the written id' );

// Word counts: tokens for en, non-whitespace characters for ja/zh/ko; blocks separate words.
$words = normalise( '<p>One two</p><p>three <strong>fo</strong>ur</p><ul><li><p>five</p></li></ul>', array( 'source_language' => 'en' ) );
normaliser_check( 5 === $words['word_count'], 'English word count is wrong: ' . $words['word_count'] );
$ja = normalise( '<p>日本語の テキスト</p><p>です</p>', array( 'source_language' => 'ja' ) );
normaliser_check( 10 === $ja['word_count'], 'Japanese character count is wrong: ' . $ja['word_count'] );
normaliser_check( 8 === normalise( '<p>日本語の テキスト</p>', array( 'source_language' => 'zh-Hant' ) )['word_count'] && 2 === normalise( '<p>日本語の テキスト</p>', array( 'source_language' => 'en' ) )['word_count'], 'zh-Hant does not count characters, or en does not count tokens' );
$empty = normalise( '', array( 'source_language' => 'en' ) );
normaliser_check( '' === $empty['body'] && hash( 'sha256', '' ) === $empty['body_hash'] && 0 === $empty['word_count'] && array() === $empty['outline'], 'an empty body is not allowed as the empty string' );
normaliser_check( 0 === IARF_LMS_Page_Normalizer::reading_minutes( 0, 'en' ) && 1 === IARF_LMS_Page_Normalizer::reading_minutes( 1, 'en' ) && 2 === IARF_LMS_Page_Normalizer::reading_minutes( 221, 'en' ) && 1 === IARF_LMS_Page_Normalizer::reading_minutes( 500, 'ja' ) && 2 === IARF_LMS_Page_Normalizer::reading_minutes( 501, 'ko' ), 'reading minutes rule differs' );

// Checks never refuse; they run only with the facts they need.
$checked = normalise(
	'<h2>A</h2><h4>Skipped</h4><h3></h3><p><a class="iarf-lms-seek" data-iarf-seek="582" href="#recording">09:42</a> <a class="iarf-lms-material" data-iarf-resource-id="137" href="https://example.org/m/137">m</a> <a class="iarf-lms-material" data-iarf-resource-id="138" href="https://example.org/m/138">n</a></p>',
	array( 'source_language' => 'en', 'attachment_ids' => array( 138 ), 'has_recording' => false )
);
$codes = array_map( static function ( $check ) { return $check['code'] . '@' . ( $check['anchor'] ?? '' ); }, $checked['checks'] );
normaliser_check( array( 'heading_level_skipped@h-skipped', 'empty_heading@h-s3', 'seek_without_recording@body > p[1] > a[1]', 'material_not_attached@body > p[1] > a[2]' ) === $codes, 'checks differ: ' . json_encode( $codes ) );
$no_facts = normalise( '<p><a class="iarf-lms-seek" data-iarf-seek="5" href="#recording">0:05</a> <a class="iarf-lms-material" data-iarf-resource-id="1" href="/m/1">m</a></p>' );
normaliser_check( array() === $no_facts['checks'], 'checks ran without their facts' );
$with_recording = normalise( '<p><a class="iarf-lms-seek" data-iarf-seek="5" href="#recording">0:05</a></p>', array( 'has_recording' => true ) );
normaliser_check( array() === $with_recording['checks'], 'seek_without_recording fired with a recording' );

function refusal_reason( $result ): string {
	if ( ! is_wp_error( $result ) ) {
		return 'accepted';
	}
	$data = $result->get_error_data();
	return $result->get_error_code() . ':' . ( 'page_too_large' === $result->get_error_code() ? ( $data['limit'] ?? '' ) : ( $data['place']['reason'] ?? '' ) );
}
// $levels nested elements in all: blockquotes around one paragraph.
function nested( int $levels ): string {
	return str_repeat( '<blockquote>', $levels - 1 ) . '<p>x</p>' . str_repeat( '</blockquote>', $levels - 1 );
}
// The review's deep-N.html: N blockquotes around a paragraph, then a tail.
function deep( int $blockquotes, string $tail = '' ): string {
	return str_repeat( '<blockquote>', $blockquotes ) . '<p>x</p>' . str_repeat( '</blockquote>', $blockquotes ) . $tail;
}
$raw_vocabulary = IARF_LMS_Page_Normalizer::raw_vocabulary();

// Depth (review R1 item 1). Past ~254 levels libxml stops building the tree yet
// reports success: the tail must never pass unseen. max_depth 32 applies first;
// with the cap lifted, libxml's own depth error still refuses.
$tail = '<div class="fixed inset-0 z-50 bg-white">Session expired. <a href="https://evil.example/login">Sign in again</a></div><iframe src="https://evil.example/phish"></iframe>';
normaliser_check( 32 === ( $raw_vocabulary['limits']['max_depth'] ?? null ), 'the vocabulary does not set max_depth 32' );
normaliser_check( is_array( normalise( nested( 32 ) ) ), 'depth 32 was refused' );
normaliser_check( 'page_too_large:depth' === refusal_reason( normalise( nested( 33 ) ) ), 'depth 33 was not refused as too deep' );
$lifted                        = $raw_vocabulary;
$lifted['limits']['max_depth'] = 100000;
foreach ( array( 100, 250, 254, 255, 256, 300 ) as $levels ) {
	normaliser_check( 'page_too_large:depth' === refusal_reason( normalise( deep( $levels, $tail ) ) ), "deep {$levels} was not refused" );
}
foreach ( array( 254, 255, 256, 300 ) as $levels ) {
	normaliser_check( 'page_too_large:depth' === refusal_reason( normalise( deep( $levels, $tail ), array( 'vocabulary' => $lifted ) ) ), "deep {$levels} passed libxml without max_depth" );
	normaliser_check( 'page_too_large:depth' === refusal_reason( normalise( deep( $levels ), array( 'vocabulary' => $lifted ) ) ), "deep {$levels} without a tail passed libxml without max_depth" );
}

// Anything libxml repairs, or a browser would read differently, is refused
// (review R1 item 1a/1c); the unknown-tag notice for figure/figcaption/time is not.
foreach (
	array(
		'<p>a</ p>b</p>'                                  => 'page_markup_refused:node_not_allowed',
		// libxml 2.12 reports these two, 2.9 reads them as text: refused either way.
		'<p>a</p><!x><p>b</p>'                            => 'page_markup_refused:markup_malformed|page_markup_refused:text_not_allowed',
		'<p><strong><em>a</strong></em></p>'              => 'page_markup_refused:markup_malformed',
		'<p><a href="/a">x<a href="/b">y</a></a></p>'     => 'page_markup_refused:markup_malformed',
		'<p>x</br>y</p>'                                  => 'page_markup_refused:markup_malformed',
		'<p>a</p><![CDATA[x]]>'                           => 'page_markup_refused:markup_malformed|page_markup_refused:text_not_allowed',
		'<p title="a" title="b">x</p>'                    => 'page_markup_refused:markup_malformed',
		'<p>a &amp b</p>'                                 => 'page_markup_refused:unescaped_ampersand',
		'<p "x"=1>a</p>'                                  => 'page_markup_refused:markup_malformed',
		'<p>a&#0;b</p>'                                   => 'page_markup_refused:markup_malformed',
		'<p><svg><style><img src=x></style></svg></p>'    => 'page_markup_refused:markup_malformed',
		'<p/><p>x</p>'                                    => 'page_markup_refused:self_closing_tag',
		'<p>a</p><?php x ?>'                              => 'page_markup_refused:node_not_allowed',
	) as $html => $expected
) {
	normaliser_check( in_array( refusal_reason( normalise( $html ) ), explode( '|', $expected ), true ), "{$html} gave " . refusal_reason( normalise( $html ) ) . ", expected {$expected}" );
}
// A bare "&" before a non-name character is a literal to libxml and browsers alike.
$bare_amp = normalise( '<p>Tom & Jerry</p>' );
normaliser_check( is_array( $bare_amp ) && '<p>Tom &amp; Jerry</p>' === $bare_amp['body'], 'a bare ampersand before a space was not stored as &amp;' );
normaliser_check( is_array( $bare_amp ) && is_array( normalise( $bare_amp['body'] ) ) && $bare_amp['body'] === normalise( $bare_amp['body'] )['body'], 'a stored bare ampersand does not normalise to itself' );
$amp_hint = normalise( '<p><a href="/x?a=1&b=2">x</a></p>' );
normaliser_check( is_wp_error( $amp_hint ) && false !== strpos( $amp_hint->get_error_message(), '&amp;' ), 'a malformed-markup refusal for "&name" does not say how to write a literal ampersand' );
normaliser_check( is_array( normalise( '<p>x<br/>y</p>' ) ), 'a self-closing void tag was refused' );

// A refusal from libxml says where and why (review round 2, item 2): line and
// column in the text as sent, libxml's message, and a reason with a hint.
$at_and_t = normalise( '<p><a href="https://example.org/watch?v=abc&t=42">x</a> AT&T</p>' );
$at_place = is_wp_error( $at_and_t ) ? $at_and_t->get_error_data()['place'] : array();
normaliser_check( 'unescaped_ampersand' === ( $at_place['reason'] ?? '' ) && 1 === ( $at_place['line'] ?? null ) && is_int( $at_place['column'] ?? null ) && $at_place['column'] >= 44 && $at_place['column'] <= 46 && "htmlParseEntityRef: expecting ';'" === ( $at_place['detail'] ?? '' ), 'an unescaped ampersand refusal lacks its place: ' . json_encode( $at_place ) );
normaliser_check( str_ends_with( $at_and_t->get_error_message(), 'Write & as &amp;.' ), 'the ampersand hint is not "Write & as &amp;.": ' . $at_and_t->get_error_message() );
$malformed = normalise( '<p><strong><em>a</strong></em></p>' )->get_error_data()['place'];
normaliser_check( 'markup_malformed' === $malformed['reason'] && 1 === $malformed['line'] && is_int( $malformed['column'] ) && '' !== $malformed['detail'], 'a malformed-markup refusal lacks line, column and detail' );
$stray_place = $stray->get_error_data()['place'];
normaliser_check( array_key_exists( 'line', $stray_place ) && null === $stray_place['line'] && null === $stray_place['column'], 'a refusal found in the wrapper claims a place in the text' );

// The normaliser only removes attributes: text kses would cut after a bare "<"
// is refused, not stored short (review round 2, item 1).
foreach ( array( '<p>a < b</p>', '<p>a <3 b</p>', '<p>a <= b</p>' ) as $html ) {
	$cut = normalise( $html );
	normaliser_check( refused_at( $cut, 'body > p[1] > #text', '#text', 'unescaped_less_than' ), "{$html} was not refused as unescaped_less_than: " . refusal_reason( $cut ) );
	normaliser_check( str_ends_with( $cut->get_error_message(), 'Write < as &lt;.' ), 'the less-than hint is not "Write < as &lt;.": ' . $cut->get_error_message() );
	$escaped_lt = str_replace( '<', '&lt;', substr( $html, 3, -4 ) );
	$kept       = normalise( '<p>' . $escaped_lt . '</p>' );
	normaliser_check( is_array( $kept ) && '<p>' . $escaped_lt . '</p>' === $kept['body'], "{$escaped_lt} was not kept byte for byte" );
}
normaliser_check( refused_at( normalise( '<p>x &lt; y</p><p>a < b</p><p>c</p>' ), 'body > p[2] > #text', '#text', 'unescaped_less_than' ), 'a bare "<" after an escaped one was not found at its own place' );


// The attribute pass reads as a browser does and must see what the walk saw: with
// a vocabulary that lets an iframe hold inline markup, libxml builds a <strong>
// inside it while the tag processor (like a browser) reads raw text.
$raw_iframe                                   = $raw_vocabulary;
$raw_iframe['elements']['iframe']['children'] = array( '#text', 'strong' );
normaliser_check(
	refused_at( normalise( '<div class="iarf-iframe-wrapper"><iframe src="https://www.youtube.com/embed/x"><strong onclick="x()">a</strong></iframe></div>', array( 'vocabulary' => $raw_iframe ) ), 'body > div[1] > iframe[1] > strong[1]', 'strong', 'markup_ambiguous' ),
	'an element the tag processor cannot see passed the attribute pass'
);

// Caps on the result (review R1 item 3): kses escapes a bare ">" as "&gt;".
$escaped = normalise( '<p>' . str_repeat( '>', 200000 ) . '</p>' );
normaliser_check( 'page_too_large:bytes' === refusal_reason( $escaped ), 'a result past the byte cap was stored: ' . refusal_reason( $escaped ) );
normaliser_check( is_wp_error( normalise( '<p>' . str_repeat( '&', 262136 ) . '</p>' ) ), 'amp.html was accepted' );

// Anchored patterns (review R1 item 4): "$" does not match before a final newline.
normaliser_check( refused_at( normalise( "<p><a class=\"iarf-lms-seek\" data-iarf-seek=\"582\n\" href=\"#recording\">09:42</a></p>" ), 'body > p[1] > a[1]', 'a', 'required_attribute_missing' ), 'a seek time with a trailing newline was kept' );
$slot = normalise( "<p><a class=\"iarf-lms-seek\" data-iarf-seek=\"582\" data-iarf-slot=\"44\n\" href=\"#recording\">09:42</a></p>" );
normaliser_check( is_array( $slot ) && false === strpos( $slot['body'], 'data-iarf-slot' ) && array( array( 'attribute' => 'data-iarf-slot', 'count' => 1 ) ) === $slot['removed'], 'a slot id with a trailing newline was kept' );
normaliser_check( refused_at( normalise( "<p><time class=\"iarf-local-time\" datetime=\"2026-12-10T14:00:00.000Z\n\">t</time></p>" ), 'body > p[1] > time[1]', 'time', 'required_attribute_missing' ), 'a datetime with a trailing newline was kept' );
$time = normalise( '<p><time class="iarf-local-time" datetime="2026-12-10T14:00:00.000Z" data-iarf-source-local="10-12-2026 15:00' . "\n" . '">t</time></p>' );
normaliser_check( is_array( $time ) && array( array( 'attribute' => 'data-iarf-source-local', 'count' => 1 ) ) === $time['removed'], 'a source time with a trailing newline was kept' );

// Link addresses (review R1 item 8): a fragment, a path with exactly one leading
// "/", or a listed protocol and ":"; anything else is refused, not rewritten.
foreach ( array( '#top', '#', '/learning/materials/138', '/', 'https://example.org/a?b=1&amp;c=2', 'HTTPS://example.org/', 'http://example.org', 'mailto:office@example.org' ) as $href ) {
	normaliser_check( is_array( normalise( '<p><a href="' . $href . '">x</a></p>' ) ), "the link {$href} was refused" );
}
foreach ( array( 'javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'java&#9;script:alert(1)', '&#106;avascript:alert(1)', ' javascript:alert(1)', 'data:text/html,x', 'vbscript:x', 'tel:123', '//evil.example/x', '/\\evil.example', 'https://example.org\\@evil.example', 'relative/path', '?q=1', 'example.org', '', 'https://exa&#9;mple.org/', "https://example.org/\u{85}" ) as $href ) {
	normaliser_check( refused_at( normalise( '<p><a href="' . $href . '">x</a></p>' ), 'body > p[1] > a[1]', 'a', 'url_not_allowed' ), "the link {$href} was not refused as url_not_allowed: " . refusal_reason( normalise( '<p><a href="' . $href . '">x</a></p>' ) ) );
}
normaliser_check( refused_at( normalise( '<p>See <a class="iarf-lms-material" data-iarf-resource-id="137" href="javascript:alert(1)">m</a></p>' ), 'body > p[1] > a[1]', 'a', 'url_not_allowed' ), 'a material reference with a script address was not refused' );

// Invalid UTF-8 is refused before anything else (review R1 item 9).
foreach ( array( "<p>\xC3\x28</p>", "<p>\xED\xA0\x80</p>", "<p>\xC0\xAF</p>", "\xFF" ) as $bytes ) {
	normaliser_check( refused_at( normalise( $bytes ), 'body', '#document', 'invalid_encoding' ), 'invalid UTF-8 was not refused as invalid_encoding: ' . bin2hex( $bytes ) );
}

// Embed addresses (review R1 item 2): one case list, shared with the node test.
$embed_cases = json_decode( (string) file_get_contents( $root . '/tests/fixtures/lms-page/embed-cases.json' ), true );
normaliser_check( is_array( $embed_cases ) && count( $embed_cases ) >= 16, 'the shared embed cases did not load' );
foreach ( $embed_cases as $case ) {
	$src   = (string) $case['src'];
	$label = json_encode( $src ) . ( $case['accepted'] ? ' (accepted)' : ' (refused)' );
	normaliser_check( $case['accepted'] === IARF_LMS_Page_Normalizer::is_embed_url( $src ), "embed rule differs for {$label}" );
	$escaped_src = str_replace( array( '&', '"', '<' ), array( '&amp;', '&quot;', '&lt;' ), $src );
	$embedded    = normalise( '<div class="aspect-video w-full my-3 iarf-iframe-wrapper"><iframe src="' . $escaped_src . '" frameborder="0" allowfullscreen="true" class="w-full h-full rounded-lg"></iframe></div>' );
	if ( $case['accepted'] ) {
		normaliser_check( is_array( $embedded ) && 1 === substr_count( $embedded['body'], '<iframe ' ), "the embed {$label} was refused: " . refusal_reason( $embedded ) );
	} else {
		normaliser_check( is_wp_error( $embedded ) && 'page_markup_refused' === $embedded->get_error_code(), "the embed {$label} was accepted" );
	}
}

// A literal ">" in a quoted attribute value (what the editor writes, as browsers
// serialise it) and "&gt;" are stored alike (review round 3); kses alone would
// end the tag at the first ">".
foreach (
	array(
		'<p><a href="https://example.org/" title="x%sy">z</a></p>',
		"<p><a href=\"https://example.org/\" title='x%sy'>z</a></p>",
		'<p><time class="iarf-local-time" datetime="2026-01-01T00:00:00.000Z" title="a %s b">t</time></p>',
		'<blockquote class="iarf-rich-quote" data-activity-id="1" data-author="A%sB"><div class="iarf-quote-header"><strong>a</strong><span>b</span></div><div class="iarf-quote-content"><p>c</p></div></blockquote>',
		'<p><a href="https://example.org/" title="x%s<strong>y</strong>">z</a></p>',
	) as $template
) {
	$literal = normalise( sprintf( $template, '>' ) );
	$escaped = normalise( sprintf( $template, '&gt;' ) );
	normaliser_check( is_array( $literal ) && is_array( $escaped ) && $literal === $escaped, 'the two spellings of ">" differ for ' . sprintf( $template, '>' ) . ': ' . refusal_reason( $literal ) . ' / ' . refusal_reason( $escaped ) );
	normaliser_check( false !== strpos( $literal['body'], '&gt;' ) && is_array( normalise( $literal['body'] ) ) && $literal['body'] === normalise( $literal['body'] )['body'], 'the stored "&gt;" spelling is not a fixed point for ' . $template );
}
normaliser_check( '<p><a href="https://example.org/" title="x&gt;y">z</a></p>' === normalise( '<p><a href="https://example.org/" title="x>y">z</a></p>' )['body'], 'a ">" in an attribute is not stored as &gt;' );
normaliser_check( false !== strpos( $fixture, 'title="Reading list &gt; week 1"' ), 'F lacks an attribute value holding ">"' );

// The attribute pass refuses an element without a vocabulary entry itself (the
// walk normally refuses it first, so call the pass directly).
$attribute_pass = new ReflectionMethod( 'IARF_LMS_Page_Normalizer', 'edit_attributes' );
$compiled       = ( new ReflectionMethod( 'IARF_LMS_Page_Normalizer', 'vocabulary' ) )->invoke( null );
$no_entry       = array();
$unlisted       = $attribute_pass->invokeArgs( null, array( '<p>a</p><video src="x"></video>', $compiled, &$no_entry, null, array( array( 'path' => 'body > p[1]', 'tag' => 'p' ), array( 'path' => 'body > video[1]', 'tag' => 'video' ) ) ) );
normaliser_check( refused_at( $unlisted, 'body > video[1]', 'video', 'element_not_allowed' ), 'the attribute pass let an element without a vocabulary entry through' );
$mismatch = $attribute_pass->invokeArgs( null, array( '<p>a</p><p>b</p>', $compiled, &$no_entry, null, array( array( 'path' => 'body > p[1]', 'tag' => 'p' ) ) ) );
normaliser_check( refused_at( $mismatch, 'body', 'p', 'markup_ambiguous' ), 'the attribute pass accepted an element the walk did not see' );

// The CLI harness keeps its stdin/stdout/exit contract.
$cli = static function ( string $input ): array {
	$process = proc_open( array( PHP_BINARY, __DIR__ . '/lms_page_normalizer_cli.php' ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	fwrite( $pipes[0], $input );
	fclose( $pipes[0] );
	$out = stream_get_contents( $pipes[1] );
	$err = stream_get_contents( $pipes[2] );
	return array( proc_close( $process ), $out, $err );
};
list( $status, $out ) = $cli( $fixture );
normaliser_check( 0 === $status && $out === $fixture, 'the CLI did not print F unchanged with exit 0' );
list( $status, $out, $err ) = $cli( '<p>x</p><img src="x">' );
$payload = json_decode( trim( $err ), true );
normaliser_check( 2 === $status && '' === $out && 'page_markup_refused' === ( $payload['code'] ?? '' ) && 'body > img[1]' === ( $payload['place']['path'] ?? '' ), 'the CLI refusal contract differs' );

echo "LMS page normaliser: {$checks} checks passed.\n";
