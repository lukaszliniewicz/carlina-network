<?php
/**
 * Figures in course texts (P6): the vocabulary admits one image inside a
 * `figure.iarf-figure`, drops every address or presentation attribute it does
 * not list, and reports a figure with no alt text as a check, never a refusal.
 * Needs pinned WordPress core (wp_kses, WP_HTML_Tag_Processor, remove_accents);
 * fails without it.
 *
 *   php ../tests/lms_page_figures_normalizer_test.php     (from frontend/)
 */

declare(strict_types=1);

require __DIR__ . '/lms_page_wp_core.php';
if ( '' === iarf_lms_page_wp_core() ) {
	fwrite( STDERR, "FAIL LMS figure normaliser: no WordPress core found (set WP_CORE_PATH).\n" );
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
function figure_check( bool $condition, string $message ): void {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
}
function figure_normalise( string $html, array $context = array() ) {
	return IARF_LMS_Page_Normalizer::normalise( $html, $context );
}
function figure_refused_at( $result, string $path, string $tag, string $reason ): bool {
	return is_wp_error( $result ) && 'page_markup_refused' === $result->get_error_code()
		&& 422 === ( $result->get_error_data()['status'] ?? null )
		&& ( $result->get_error_data()['place']['path'] ?? '' ) === $path
		&& ( $result->get_error_data()['place']['tag'] ?? '' ) === $tag
		&& ( $result->get_error_data()['place']['reason'] ?? '' ) === $reason;
}

// The canonical stored form: kept byte for byte, no removals, a fixed point.
$wide = '<figure class="iarf-figure" data-iarf-width="wide"><img data-iarf-attachment-id="12" alt="A river at dusk"><figcaption>Caption text</figcaption></figure>';
$kept = figure_normalise( $wide, array( 'source_language' => 'en' ) );
figure_check( is_array( $kept ) && $kept['body'] === $wide, 'the canonical figure was not kept byte for byte: ' . ( is_wp_error( $kept ) ? $kept->get_error_message() : $kept['body'] ) );
figure_check( array() === $kept['removed'], 'the canonical figure reported removals' );
figure_check( hash( 'sha256', $wide ) === $kept['body_hash'], 'the figure body_hash is not sha256 of the stored bytes' );
$again = figure_normalise( $kept['body'] );
figure_check( is_array( $again ) && $again['body'] === $wide, 'normalising the stored figure is not a fixed point' );

$text_width = '<figure class="iarf-figure"><img data-iarf-attachment-id="12" alt="A"></figure>';
figure_check( figure_normalise( $text_width )['body'] === $text_width, 'a figure without data-iarf-width was not kept (default text)' );
$no_caption = '<figure class="iarf-figure" data-iarf-width="small"><img data-iarf-attachment-id="7" alt=""></figure>';
$empty_alt = figure_normalise( $no_caption );
figure_check( is_array( $empty_alt ) && $empty_alt['body'] === $no_caption, 'a figure with an empty alt and no caption was not kept' );
figure_check( array( 'image_without_alt' ) === array_column( $empty_alt['checks'], 'code' ) && 'body > figure[1] > img[1]' === $empty_alt['checks'][0]['anchor'], 'an empty alt did not raise image_without_alt at the image path' );
$missing_alt = figure_normalise( '<figure class="iarf-figure"><img data-iarf-attachment-id="7"></figure>' );
figure_check( array( 'image_without_alt' ) === array_column( $missing_alt['checks'], 'code' ), 'a missing alt did not raise image_without_alt' );
$alt_ok = figure_normalise( '<p>Text.</p>' . $wide );
figure_check( array() === $alt_ok['checks'], 'a named alt raised image_without_alt' );

// A saved read (signed address, size, kind, loading) is the same bytes and hash.
$read = '<figure class="iarf-figure" data-iarf-width="wide"><img data-iarf-attachment-id="12" alt="A river at dusk" src="https://network.invalid/wp-json/iarf/v1/assets/abc/large?policy=1" data-iarf-full-src="https://network.invalid/wp-json/iarf/v1/assets/abc/original" width="1024" height="683" loading="lazy" decoding="async" data-iarf-media-kind="image"><figcaption>Caption text</figcaption></figure>';
$saved = figure_normalise( $read );
figure_check( is_array( $saved ) && $saved['body'] === $wide && $saved['body_hash'] === $kept['body_hash'], 'saving a read figure did not give the stored bytes and hash' );
figure_check(
	array(
		array( 'attribute' => 'data-iarf-full-src', 'count' => 1 ),
		array( 'attribute' => 'data-iarf-media-kind', 'count' => 1 ),
		array( 'attribute' => 'decoding', 'count' => 1 ),
		array( 'attribute' => 'height', 'count' => 1 ),
		array( 'attribute' => 'loading', 'count' => 1 ),
		array( 'attribute' => 'src', 'count' => 1 ),
		array( 'attribute' => 'width', 'count' => 1 ),
	) === $saved['removed'],
	'the read attributes were not dropped and counted: ' . json_encode( $saved['removed'] )
);
$presentation = figure_normalise( '<figure class="iarf-figure" style="float: left"><img data-iarf-attachment-id="12" alt="A" srcset="a.png 2x" style="width: 100%" title="t"></figure>' );
figure_check( is_array( $presentation ) && false === strpos( $presentation['body'], 'srcset' ) && false === strpos( $presentation['body'], 'style' ) && false === strpos( $presentation['body'], 'title' ), 'presentation attributes survived the figure' );
$invalid_width = figure_normalise( '<figure class="iarf-figure" data-iarf-width="huge"><img data-iarf-attachment-id="12" alt="A"></figure>' );
figure_check( is_array( $invalid_width ) && false === strpos( $invalid_width['body'], 'data-iarf-width' ) && array( array( 'attribute' => 'data-iarf-width', 'count' => 1 ) ) === $invalid_width['removed'], 'an invalid width was not dropped and counted' );
$long_alt = figure_normalise( '<figure class="iarf-figure"><img data-iarf-attachment-id="12" alt="' . str_repeat( 'a', 501 ) . '"></figure>' );
figure_check( is_array( $long_alt ) && false === strpos( $long_alt['body'], 'alt=' ) && array( 'image_without_alt' ) === array_column( $long_alt['checks'], 'code' ), 'an alt over 500 characters was kept' );

// An image belongs only to a figure; anywhere else it keeps the old refusal.
figure_check( figure_refused_at( figure_normalise( '<p>a</p><img data-iarf-attachment-id="12" alt="A">' ), 'body > img[1]', 'img', 'element_not_allowed' ), 'a top-level img was not refused as element_not_allowed' );
figure_check( figure_refused_at( figure_normalise( '<p><img data-iarf-attachment-id="12" alt="A"></p>' ), 'body > p[1] > img[1]', 'img', 'element_not_allowed' ), 'an img inside a paragraph was not refused as element_not_allowed' );
figure_check( figure_refused_at( figure_normalise( '<figure class="iarf-figure"><img data-iarf-attachment-id="12" alt="A"><figcaption><strong>Bold</strong></figcaption></figure>' ), 'body > figure[1] > figcaption[1] > strong[1]', 'strong', 'element_not_allowed' ), 'an element inside figcaption was not refused as element_not_allowed' );
figure_check( figure_refused_at( figure_normalise( '<figure class="iarf-figure"><img data-iarf-attachment-id="12" alt="A"><figcaption>a <em>b</em></figcaption></figure>' ), 'body > figure[1] > figcaption[1] > em[1]', 'em', 'element_not_allowed' ), 'inline markup inside figcaption was not refused at its path' );
figure_check( figure_refused_at( figure_normalise( '<figure class="iarf-figure"><figcaption>Caption</figcaption><img data-iarf-attachment-id="12" alt="A"></figure>' ), 'body > figure[1]', 'figure', 'figure_structure' ), 'a caption before the image was not refused' );
figure_check( figure_refused_at( figure_normalise( '<figure class="iarf-figure"><img data-iarf-attachment-id="12" alt="A"><img data-iarf-attachment-id="13" alt="B"></figure>' ), 'body > figure[1]', 'figure', 'figure_structure' ), 'two images in one figure were not refused' );
figure_check( figure_refused_at( figure_normalise( '<figure class="iarf-figure"><figcaption>Empty</figcaption></figure>' ), 'body > figure[1]', 'figure', 'figure_structure' ), 'a figure without an image was not refused' );
figure_check( figure_refused_at( figure_normalise( '<figure class="iarf-figure"><img alt="A"></figure>' ), 'body > figure[1] > img[1]', 'img', 'required_attribute_missing' ), 'an image without an attachment id was not refused' );
figure_check( figure_refused_at( figure_normalise( '<figure class="iarf-figure"><img data-iarf-attachment-id="0" alt="A"></figure>' ), 'body > figure[1] > img[1]', 'img', 'required_attribute_missing' ), 'a zero attachment id was not refused' );

// A figure sits in the block flow, beside paragraphs and headings.
$mixed = '<h2 id="h-intro">Intro</h2>' . $wide . '<p>After.</p>';
$mixed_result = figure_normalise( $mixed );
figure_check( is_array( $mixed_result ) && $mixed_result['body'] === $mixed, 'a figure between blocks was not kept' );
figure_check( 4 === $mixed_result['word_count'], 'a figure changed the word count unexpectedly: ' . $mixed_result['word_count'] );

echo "LMS page figures normaliser: {$checks} checks passed.\n";
