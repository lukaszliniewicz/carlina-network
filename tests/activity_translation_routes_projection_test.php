<?php
declare(strict_types=1);
require __DIR__ . '/activity_translation_routes_fixture.php';
// The launch set and the media authorizer are native runtime functions on a real site.
$GLOBALS['translation_served_languages'] = [ 'en', 'pl', 'de' ];
function iarf_network_public_content_languages(): array { return $GLOBALS['translation_served_languages']; }
function iarf_authorize_activity_inline_media_html( $html ): string { return str_replace( 'SECRET-MEDIA', 'REDACTED', (string) $html ); }
$fixture = [ 'id' => 41, 'content' => [ 'rendered' => '<p>Original</p>' ], 'comments' => [ 7 => (object) [ 'id' => 42, 'content' => [ 'rendered' => 'Reply' ], 'comments' => [] ] ] ];
$service = new TranslationFixtureService();
$service->views = [ 41 => [ 'status' => 'active', 'html' => '<p>Polski</p>', 'title' => 'Polski tytuł', 'language' => 'pl', 'source_language' => 'en', 'active_revision' => 2, 'reason' => '', 'private_management' => 'discard' ], 42 => [ 'status' => 'stale', 'html' => 'must never escape', 'title' => 'must never escape', 'language' => 'pl', 'reason' => 'source_changed' ] ];
$request = new WP_REST_Request( 'GET', '/buddypress/v1/activity', [ 'translation_language' => 'pl' ] );
$response = IARF_Activity_Translation_Projection::project( new WP_REST_Response( [ $fixture ], 200, [ 'ETag' => 'old' ] ), null, $request, $service );
$data = $response->get_data();
translation_assert( count( $service->calls ) === 1 && $service->calls[0] === [ [ 41, 42 ], 'pl', 17 ], 'one bulk call includes numeric-keyed comments and current actor' );
translation_assert( $data[0]['content'] === $fixture['content'], 'original native body unchanged' );
translation_assert( $data[0]['content_translation']['html'] === '<p>Polski</p>' && ! isset( $data[0]['content_translation']['private_management'] ), 'active translation uses only view fields' );
translation_assert( ( $data[0]['content_translation']['title'] ?? null ) === 'Polski tytuł', 'an active translated title reaches the feed JSON under the one title key' );
translation_assert( ! isset( $data[0]['comments'][7]->content_translation['html'] ) && ! isset( $data[0]['comments'][7]->content_translation['title'] ) && ! isset( $fixture['comments'][7]->content_translation ), 'stale HTML and title withheld and original object unmutated' );
translation_assert( ! isset( $response->get_headers()['ETag'] ) && str_contains( $response->get_headers()['Cache-Control'], 'no-store' ), 'projected content cannot reuse validators/caches' );
foreach ( [ false, true ] as $enabled ) {
    IARF_Activity_Translation_Schema::$enabled = $enabled;
    $s = new TranslationFixtureService();
    $r = new WP_REST_Request( 'GET', '/buddypress/v1/activity', $enabled ? [] : [ 'translation_language' => 'pl' ] );
    IARF_Activity_Translation_Projection::project( new WP_REST_Response( [ $fixture ] ), null, $r, $s );
    translation_assert( $s->calls === [], 'disabled/no language has zero target resolution' );
}
IARF_Activity_Translation_Schema::$enabled = true;
$service->views = new WP_Error( 'source_denied' );
$r = IARF_Activity_Translation_Projection::project( new WP_REST_Response( [ $fixture ] ), null, $request, $service );
translation_assert( $r->get_data() === [ $fixture ], 'source/authority failure leaves whole response original' );
$service->views = [ 41 => [ 'status' => 'active', 'html' => 'partial' ] ];
$r = IARF_Activity_Translation_Projection::project( new WP_REST_Response( [ $fixture ] ), null, $request, $service );
translation_assert( $r->get_data() === [ $fixture ], 'incomplete bulk view never produces partial projection' );
$large = []; for ( $id = 1; $id <= 301; $id++ ) $large[] = [ 'id' => $id, 'content' => 'Original' ];
$service->calls = [];
IARF_Activity_Translation_Projection::project( new WP_REST_Response( $large ), null, $request, $service );
translation_assert( $service->calls === [], 'over-budget traversal fails without a target read' );
$feed = []; $views = [];
for ( $id = 1; $id <= 150; $id++ ) { $feed[] = [ 'id' => $id, 'content' => 'Original' ]; $views[ $id ] = [ 'status' => 'unavailable', 'language' => 'pl', 'reason' => 'missing' ]; }
$service->views = $views; $service->calls = [];
$r = IARF_Activity_Translation_Projection::project( new WP_REST_Response( $feed ), null, $request, $service );
translation_assert( 2 === count( $service->calls ) && 100 === count( $service->calls[0][0] ) && 50 === count( $service->calls[1][0] ), 'a feed above 100 units resolves in service-sized chunks' );
translation_assert( isset( $r->get_data()[149]['content_translation'] ), 'every chunk is projected' );
$summary = [ (object) [ 'id' => 41, 'root_excerpt' => 'Topic index id is not activity id' ] ];
$service->calls = [];
IARF_Activity_Translation_Projection::project( new WP_REST_Response( $summary ), null, new WP_REST_Request( 'GET', '/iarf/v1/groups/7/topics', [ 'translation_language' => 'pl' ] ), $service );
translation_assert( $service->calls === [], 'topic index identities never reach activity domain' );
$service->views = [ 41 => [ 'status' => 'active', 'html' => 'Private' ], 42 => [ 'status' => 'unavailable', 'reason' => 'unsupported' ] ];
$r = IARF_Activity_Translation_Projection::project( new WP_REST_Response( [ 'activity' => $fixture, 'root_id' => 41 ] ), null, new WP_REST_Request( 'GET', '/iarf/v1/groups/7/topics/shared-thread', [ 'translation_language' => 'pl' ] ), $service );
translation_assert( isset( $r->get_data()['activity']['content_translation'] ), 'custom topic formatter tree supported' );
$metadata = IARF_Activity_Translation_Projection::query_metadata( [ '/buddypress/v1/activity/(?P<id>[\\d]+)' => [ [ 'methods' => [ 'GET' => true ] ], [ 'methods' => [ 'POST' => true ] ] ] ] );
translation_assert( isset( $metadata['/buddypress/v1/activity/(?P<id>[\\d]+)'][0]['args']['translation_language'] ) && ! isset( $metadata['/buddypress/v1/activity/(?P<id>[\\d]+)'][1]['args']['translation_language'] ), 'query metadata only on read handlers' );
translation_assert( [ 'pl', 'de' ] === $metadata['/buddypress/v1/activity/(?P<id>[\\d]+)'][0]['args']['translation_language']['enum'], 'the enum reflects the launched languages without English' );
translation_assert( 'Optional body translation into a launched language; native content and visibility remain authoritative.' === $metadata['/buddypress/v1/activity/(?P<id>[\\d]+)'][0]['args']['translation_language']['description'], 'the query description names launched languages only' );

/* Any launched language is projected, and active HTML is media-authorized ---- */
$de_request = new WP_REST_Request( 'GET', '/buddypress/v1/activity', [ 'translation_language' => 'de' ] );
$de_service = new TranslationFixtureService();
$de_service->views = [ 41 => [ 'status' => 'active', 'html' => '<p>Deutsch SECRET-MEDIA</p>', 'language' => 'de', 'source_language' => 'en', 'active_revision' => 1, 'reason' => '' ], 42 => [ 'status' => 'stale', 'html' => 'SECRET-MEDIA must never escape', 'language' => 'de', 'reason' => 'source_changed' ] ];
$de = IARF_Activity_Translation_Projection::project( new WP_REST_Response( [ $fixture ] ), null, $de_request, $de_service );
translation_assert( [ [ 41, 42 ], 'de', 17 ] === $de_service->calls[0], 'a launched target language other than Polish reaches the service' );
translation_assert( '<p>Deutsch REDACTED</p>' === $de->get_data()[0]['content_translation']['html'], 'active translated HTML is passed through inline-media authorization' );
translation_assert( ! isset( $de->get_data()[0]['comments'][7]->content_translation['html'] ), 'a stale node is never emitted or media-authorized' );
translation_assert( '<p>Original</p>' === $de->get_data()[0]['content']['rendered'], 'native content stays authoritative' );
foreach ( [ 'en', 'fr' ] as $ignored ) {
    $s = new TranslationFixtureService();
    $r = IARF_Activity_Translation_Projection::project( new WP_REST_Response( [ $fixture ] ), null, new WP_REST_Request( 'GET', '/buddypress/v1/activity', [ 'translation_language' => $ignored ] ), $s );
    translation_assert( $s->calls === [] && [ $fixture ] === $r->get_data(), $ignored . ' is not projected' );
}
$GLOBALS['translation_served_languages'] = [ 'en', 'hu' ];
$hu_request = new WP_REST_Request( 'GET', '/buddypress/v1/activity', [ 'translation_language' => 'HU' ] );
$hu_service = new TranslationFixtureService();
$hu_service->views = [ 41 => [ 'status' => 'active', 'html' => '<p>Magyar</p>', 'language' => 'hu' ] ];
$hu = IARF_Activity_Translation_Projection::project( new WP_REST_Response( [ [ 'id' => 41, 'content' => [ 'rendered' => 'Original' ] ] ] ), null, $hu_request, $hu_service );
translation_assert( [ [ 41 ], 'hu', 17 ] === $hu_service->calls[0] && '<p>Magyar</p>' === $hu->get_data()[0]['content_translation']['html'], 'the served list follows a re-launched language set and lowercase matching' );
$GLOBALS['translation_served_languages'] = [ 'en', 'pl', 'de' ];
echo 'PASS activity translation projection (', $GLOBALS['translation_assertions'], " assertions; bulk service double).\n";
