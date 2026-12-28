<?php
/**
 * The event form offers regular worship services to an editor when the worship source has a directory view and gives
 * the address of its catalogue. The form carries that address, and without either the entry and the form are not printed.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

set_error_handler( static function ( int $severity, string $message, string $file, int $line ): never {
	throw new ErrorException( $message, 0, $severity, $file, $line );
} );

$GLOBALS['form_source']   = null;
$GLOBALS['form_can_edit'] = true;

function __( string $text, string $domain = '' ): string {
	return $text;
}

function esc_attr( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_html( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_url( $url ): string {
	return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
}

function esc_html_e( string $text, string $domain = '' ): void {
	echo esc_html( $text );
}

function esc_attr_e( string $text, string $domain = '' ): void {
	echo esc_attr( $text );
}

function selected( $selected, $current ): void {
	echo $selected === $current ? ' selected' : '';
}

function apply_filters( string $tag, $value, ...$args ) {
	return 'iarf_cal_worship_source' === $tag ? $GLOBALS['form_source'] : $value;
}

function current_user_can( string $capability ): bool {
	return 'edit_posts' === $capability && $GLOBALS['form_can_edit'];
}

function is_user_logged_in(): bool {
	return true;
}

function rest_url( string $path = '' ): string {
	return 'https://example.org/wp-json/' . $path;
}

function wp_create_nonce( string $action ): string {
	return 'nonce';
}

function wp_date( string $format ): string {
	return gmdate( $format );
}

function wp_editor( ...$args ): void {}

function iarf_network_name(): string {
	return 'Example Network';
}

function iarf_network_short_name(): string {
	return 'Example';
}

final class IARF_Cal_Database {
	public static function get_categories(): array {
		return array( (object) array( 'id' => 5, 'category_name' => 'Worship', 'kind' => 'worship' ) );
	}

	public static function get_organisers(): array {
		return array();
	}

	public static function get_organiser_types(): array {
		return array();
	}
}

final class IARF_Cal_Worship_Query {
	public static function category_id(): int {
		return 5;
	}

	public static function category_exists( int $id ): bool {
		return 5 === $id;
	}
}

final class IARF_Cal_Worship_Series_Storage {
	public static function is_available(): bool {
		return true;
	}
}

final class IARF_Cal_REST_Worship_Series_Preview_Controller {}

$includes = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';
require_once $includes . '/class-iarf-cal-worship-catalogue.php';
require_once __DIR__ . '/fixtures/worship_source_stand_in.php';

$assertions = 0;
function series_form_assert( bool $condition, string $message ): void {
	global $assertions;
	++$assertions;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** The event form as the page prints it for a source with these answers, or for a site without a source. */
$render = static function ( ?array $answers ) use ( $includes ): DOMXPath {
	$GLOBALS['form_source'] = null === $answers ? null : new Worship_Source_Stand_In( $answers );
	ob_start();
	include $includes . '/templates/event-form.php';
	$page = new DOMDocument();
	$page->loadHTML( '<?xml encoding="utf-8"?>' . ob_get_clean(), LIBXML_NOERROR | LIBXML_NOWARNING );
	return new DOMXPath( $page );
};
$panels  = static fn( DOMXPath $page ): DOMNodeList => $page->query( '//section[@id="iarf-cal-worship-series-panel"]' );
$entries = static fn( DOMXPath $page ): DOMNodeList => $page->query( '//*[@data-worship-series-open]' );
$address = 'https://example.org/wp-json/stand-in/v1/worship?view=public&page=1';

// 1. The source has both: the form is there and carries the source's address, unchanged by the escaping.
$page = $render( array( 'catalogue_url' => $address, 'has_directory_view' => true ) );
series_form_assert( 1 === $panels( $page )->length && 1 === $entries( $page )->length, 'an editor gets the form for regular services and the button that opens it' );
series_form_assert( $address === $panels( $page )->item( 0 )->getAttribute( 'data-catalogue-url' ), 'the form carries the address the source gives' );
series_form_assert( '5' === $panels( $page )->item( 0 )->getAttribute( 'data-category' ), 'the form names the worship category' );

// 2. Without a source, or where the source lacks one of the two, neither is printed. The rest of the event form is.
foreach ( array(
	'no source'            => null,
	'no answers'           => array(),
	'no directory view'    => array( 'catalogue_url' => $address ),
	'no catalogue address' => array( 'has_directory_view' => true ),
) as $case => $answers ) {
	$page = $render( $answers );
	series_form_assert( 0 === $panels( $page )->length && 0 === $entries( $page )->length, "the form for regular services is not printed: {$case}" );
	series_form_assert( 1 === $page->query( '//form[@id="iarf-cal-event-form"]' )->length, "the event form is printed: {$case}" );
}

// 3. A member who may not edit posts does not get it.
$GLOBALS['form_can_edit'] = false;
$page = $render( array( 'catalogue_url' => $address, 'has_directory_view' => true ) );
series_form_assert( 0 === $panels( $page )->length && 0 === $entries( $page )->length, 'only an editor gets the form for regular services' );

echo "Calendar worship series form test passed ({$assertions} assertions).\n";
