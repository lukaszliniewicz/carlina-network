<?php
/**
 * A course's speakers, as a reader who cannot manage the course sees them.
 *
 * Internal flags are withheld from every such reader, and a signed-out visitor gets no
 * account id. A signed-in reader keeps the account id, because the speaker card offers a
 * message to it. Managers keep everything.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );

function __( string $text, string $domain = '' ): string { return $text; }
function esc_url_raw( $url ): string { return (string) $url; }
function esc_url( $url ): string { return (string) $url; }
function sanitize_text_field( $text ): string { return trim( strip_tags( (string) $text ) ); }
function sanitize_key( $key ): string { return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ); }
function wp_kses_post( $html ): string { return (string) $html; }
function wp_strip_all_tags( $text, $remove_breaks = false ): string { return strip_tags( (string) $text ); }
function wp_trim_words( $text, $num_words = 55, $more = null ): string { return (string) $text; }
function get_userdata( $user_id ) { return null; }
function get_avatar_url( $id_or_email, $args = null ): string { return 'https://img.test/avatar.jpg'; }

final class IARF_LMS_Access_Policy {
	public static function can_manage( $course, $user_id, $lock_staff = false ): bool {
		return (int) $user_id > 0 && (int) $user_id === (int) $GLOBALS['speaker_view_manager'];
	}

	public static function is_course_manager( $course, $user_id ): bool {
		return self::can_manage( $course, $user_id );
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-contributor-service.php';

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};

$speaker = [
	'id'                    => 1,
	'library_author_id'     => 31,
	'role'                  => 'contributor',
	'name'                  => 'Ann Speaker',
	'display_name'          => 'Ann Speaker',
	'photo_url'             => 'https://img.test/ann.jpg',
	'bio'                   => 'Ann works on water.',
	'profile_url'           => 'https://library.test/authors/31',
	'network_profile_url'   => 'https://network.test/members/ann',
	'author_type'           => 'network',
	'entity_type'           => 'person',
	'network_user_id'       => 8,
	'sort_order'            => 0,
	'grant_access'          => true,
	'receive_notifications' => true,
];

/** The course as the service receives it, with the speaker list it would read. */
function speaker_view( int $viewer_id, array $speaker, int $manager_id = 0 ) {
	$GLOBALS['speaker_view_manager'] = $manager_id;
	$course = (object) [ 'id' => 74, 'slug' => 'water', 'title' => 'Water', 'status' => 'published', 'sync_state' => 'dirty' ];
	return ( new IARF_LMS_Contributor_Service() )->attach_to_course(
		$course,
		$viewer_id,
		[ 'contributors' => [ $speaker ], 'organisers' => [] ]
	);
}

$signed_out = speaker_view( 0, $speaker );
$listed     = $signed_out->contributors[0];
$assert( 0 === (int) $listed['network_user_id'], 'A signed-out visitor was given the account id of a speaker.' );
$assert( ! array_key_exists( 'grant_access', $listed ) && ! array_key_exists( 'receive_notifications', $listed ), 'A reader who cannot manage the course was given the internal speaker flags.' );
$assert( 0 === (int) $signed_out->instructor_id && 0 === (int) $signed_out->instructor['id'], 'The instructor of a signed-out visitor carries an account id.' );
$assert( 'https://library.test/authors/31' === $listed['profile_url'] && 'Ann Speaker' === $listed['name'], 'The public speaker details were withheld with the internal ones.' );
$assert( ! isset( $signed_out->sync_state ), 'A reader who cannot manage the course was given the sync state.' );

$signed_in = speaker_view( 7, $speaker );
$assert( 8 === (int) $signed_in->contributors[0]['network_user_id'] && 8 === (int) $signed_in->instructor_id, 'A signed-in reader lost the account id that the speaker card needs to offer a message.' );
$assert( ! array_key_exists( 'grant_access', $signed_in->contributors[0] ) && ! array_key_exists( 'receive_notifications', $signed_in->contributors[0] ), 'A signed-in reader who cannot manage the course was given the internal speaker flags.' );
$assert( false === $signed_in->is_instructor, 'A signed-in reader who is not the speaker was marked as the instructor.' );

$managed = speaker_view( 9, $speaker, 9 );
$assert( true === $managed->contributors[0]['grant_access'] && true === $managed->contributors[0]['receive_notifications'], 'A course manager lost the speaker flags.' );
$assert( 8 === (int) $managed->contributors[0]['network_user_id'] && 'dirty' === $managed->sync_state, 'A course manager lost the speaker account id or the sync state.' );

echo "LMS speaker public view checks passed: {$assertion_count}\n";
