<?php

declare(strict_types=1);

// An article sent in by a member waits as "pending" with its picture, and those who look after the site hear of it once.

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

final class WP_Error { public function __construct( public string $code, public string $message = '', public array $data = [] ) {} }
final class WP_Post { public int $ID = 0; public string $post_title = ''; public string $post_status = ''; public string $post_author = '0'; }
final class WP_User { public int $ID = 3; public string $display_name = 'Olga Office'; }
final class IARF_Mail_Locale { public static function in_locale( $user_id, callable $write ) { $GLOBALS['written_for'][] = $user_id; return $write(); } }

foreach ( [ 'inserted' => [], 'queued' => [], 'mails' => [], 'ledger' => [], 'post' => null, 'address' => 'office@example.test' ] as $name => $value ) $GLOBALS[ $name ] = $value;

function add_action( ...$hook ) {}
function __( $text, $domain ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_url_raw( $url ) { return $url; }
function sanitize_text_field( $text ) { return trim( strip_tags( $text ) ); }
function wp_kses_post( $html ) { return str_replace( [ '<script>', '</script>' ], '', $html ); }
function wp_slash( $value ) { return is_array( $value ) ? array_map( 'wp_slash', $value ) : ( is_string( $value ) ? addslashes( $value ) : $value ); }
function wp_unslash( $value ) { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function is_email( $address ) { return str_contains( $address, '@' ); }
function admin_url( $path ) { return 'https://example.test/wp-admin/' . $path; }
function iarf_resolve_activity_attachment_id( $url ) { return [ 'https://example.test/wp-json/iarf/v1/assets/one/full' => 101, 'https://example.test/wp-json/iarf/v1/media/33/file' => 33 ][ $url ] ?? 0; }
function wp_attachment_is_image( $id ) { return 101 === $id; }
function iarf_notification_schedule_retry( $hook, $args, $attempt ) { $GLOBALS['retries'][] = [ $hook, $args, $attempt ]; }
function wp_insert_post( $post, $with_error ) { $GLOBALS['inserted'][] = wp_unslash( $post ); return $GLOBALS['broken'] ?? 70; }
function iarf_notification_schedule_action( $hook, $args ) { $GLOBALS['queued'][] = [ $hook, $args ]; return true; }
function iarf_network_article_review_address() { return $GLOBALS['address']; }
function get_post( $id ) { return $GLOBALS['post']; }
function get_userdata( $id ) { return 9 === $id ? (object) [ 'display_name' => 'Anna <b>Trial</b>' ] : false; }
function get_user_by( $field, $value ) { return 'office@example.test' === $value ? new WP_User() : false; }
function iarf_email_effective_brand() { return [ 'organisation_name' => 'Example' ]; }
function iarf_send_notification_email( $mail ) { $GLOBALS['mails'][] = $mail; return $GLOBALS['post_office'] ?? true; }
function iarf_notification_deliver_once( $kind, $source, $recipient, $channel, $send ) {
    $key = "$kind-$source-$recipient-$channel";
    return isset( $GLOBALS['ledger'][ $key ] ) || ( $GLOBALS['ledger'][ $key ] = $send() );
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-submitted-article-service.php';

$checks = 0;
$expect = static function ( bool $condition, string $what ) use ( &$checks ): void {
    ++$checks;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: $what\n" );
        exit( 1 );
    }
};

$refused = IARF_Submitted_Article_Service::submit( [ 'title' => '<b></b>' ], 9 );
$expect( is_wp_error( $refused ) && 400 === $refused->data['status'] && [] === $GLOBALS['inserted'], 'an article without a title or a text is refused' );

$answer = IARF_Submitted_Article_Service::submit( [
    'title'          => 'Harvest \\o/ supper',
    'content'        => '<p>C:\\new</p><script>x</script>',
    'featured_image' => 'https://example.test/wp-json/iarf/v1/assets/one/full',
], 9 );
[ $post ] = $GLOBALS['inserted'];
$expect( [ 'success' => true, 'id' => 70 ] === $answer, 'the answer names the article' );
$expect( 'pending' === $post['post_status'] && 9 === $post['post_author'], 'it waits for review under its author\'s name' );
$expect( 'Harvest \\o/ supper' === $post['post_title'] && '<p>C:\\new</p>x' === $post['post_content'], 'a backslash survives, a script does not' );
$expect( [ '_thumbnail_id' => 101 ] === $post['meta_input'], 'a picture of the Network becomes the featured picture' );
$expect( [ [ IARF_Submitted_Article_Service::NOTICE_HOOK, [ 70 ] ] ] === $GLOBALS['queued'], 'one notice is queued' );
IARF_Submitted_Article_Service::submit( [ 'title' => 'Plain', 'content' => 'Text' ], 9 );
$expect( [] === $GLOBALS['inserted'][1]['meta_input'], 'an article may have no picture' );
IARF_Submitted_Article_Service::submit( [ 'title' => 'Plain', 'content' => 'Text', 'featured_image' => 'https://example.test/wp-json/iarf/v1/media/33/file' ], 9 );
$expect( [] === $GLOBALS['inserted'][2]['meta_input'], 'an address that names something else than a picture is left out' );

$GLOBALS['broken'] = new WP_Error( 'db_insert_error' );
$GLOBALS['queued'] = [];
$answer = IARF_Submitted_Article_Service::submit( [ 'title' => 'Plain', 'content' => 'Text' ], 9 );
$expect( $answer === $GLOBALS['broken'] && [] === $GLOBALS['queued'], 'an article that could not be stored is reported, and announced to nobody' );

$article = new WP_Post();
$article->ID = 70;
$article->post_title = 'Bread & stories';
$article->post_status = 'pending';
$article->post_author = '9';
$GLOBALS['post'] = $article;
IARF_Submitted_Article_Service::send_notice( 70 );
IARF_Submitted_Article_Service::send_notice( 70 );
$expect( 1 === count( $GLOBALS['mails'] ), 'the notice is sent once' );
$mail = $GLOBALS['mails'][0];
$expect( 'office@example.test' === $mail['to'] && 'https://example.test/wp-admin/post.php?post=70&action=edit' === $mail['link'], 'it goes to the address for articles and opens this one' );
$expect( str_contains( $mail['content'], 'Anna &lt;b&gt;Trial&lt;/b&gt; has sent in' ) && str_contains( $mail['content'], 'Bread &amp; stories' ), 'names and titles are escaped' );
$expect( [ 0 ] === $GLOBALS['written_for'], 'staff mail is written in English' );

$expect( [] === ( $GLOBALS['retries'] ?? [] ), 'a notice that went out is not tried again' );

$GLOBALS['ledger'] = [];
$GLOBALS['post_office'] = false;
IARF_Submitted_Article_Service::send_notice( 70, 2 );
$expect( [ [ IARF_Submitted_Article_Service::NOTICE_HOOK, [ 70, 3 ], 2 ] ] === $GLOBALS['retries'], 'one that could not be sent is tried again later' );
$GLOBALS['post_office'] = true;

$GLOBALS['ledger'] = $GLOBALS['mails'] = [];
$article->post_status = 'publish';
IARF_Submitted_Article_Service::send_notice( 70 );
$article->post_status = 'pending';
$GLOBALS['address'] = '';
IARF_Submitted_Article_Service::send_notice( 70 );
$GLOBALS['address'] = 'office@example.test';
$GLOBALS['post'] = null;
IARF_Submitted_Article_Service::send_notice( 70 );
$expect( [] === $GLOBALS['mails'], 'no notice for an article that is published or gone, or without an address' );

echo "Submitted article: $checks checks passed.\n";
