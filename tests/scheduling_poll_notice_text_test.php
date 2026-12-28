<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-mail-locale.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-scheduling-poll-notification-service.php';

// A Polish reader sees each translated piece tagged, so a sentence that skipped the translation call shows as English.
function __( $text, $domain = 'default' ) {
    return 'pl_PL' === IARF_Mail_Locale::active_locale() ? '[pl]' . $text : (string) $text;
}

function _n( $single, $plural, $number, $domain = 'default' ) {
    $text = 1 === (int) $number ? $single : $plural;
    return 'pl_PL' === IARF_Mail_Locale::active_locale() ? '[pl]' . $text : $text;
}

function scheduling_notice_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Scheduling poll notice text test failed: {$message}\n" );
        exit( 1 );
    }
}

$assertions = 0;
$check = static function ( bool $condition, string $message ) use ( &$assertions ): void {
    $assertions++;
    scheduling_notice_assert( $condition, $message );
};

$service = 'IARF_Scheduling_Poll_Notification_Service';
$event = [ 'participant_name' => 'Ann', 'poll_title' => 'Team lunch', 'response_count' => 2, 'event_type' => 'created' ];

$check(
    'Ann submitted availability for “Team lunch” · 2 responses so far' === $service::event_text( $event ),
    'the English sentence keeps its order and its plural count'
);
$check(
    '[pl]Ann submitted availability for “Team lunch” · [pl]2 responses so far' === IARF_Mail_Locale::in_locale_for_locale( 'pl_PL', static function () use ( $service, $event ) {
        return $service::event_text( $event );
    } ),
    'a Polish reader gets the sentence in Polish, with the values in their places'
);
$check(
    'Ann updated their availability for “Team lunch” · 1 response so far' === $service::event_text( array_merge( $event, [ 'event_type' => 'updated', 'response_count' => 1 ] ) ),
    'an update uses its own sentence and the singular count'
);
$check(
    'Ann’s availability was removed from “Team lunch” · 1 response so far' === $service::event_text( array_merge( $event, [ 'event_type' => 'deleted', 'response_count' => 1 ] ) ),
    'a removal uses its own sentence'
);
$check(
    'A participant submitted availability for “your scheduling poll” · 0 responses so far' === $service::event_text( [ 'event_type' => 'created' ] ),
    'missing names fall back to the translated phrases'
);

$rollup = new ReflectionMethod( $service, 'rollup_summary' );
$rollup->setAccessible( true );
$title = new ReflectionMethod( $service, 'poll_title_text' );
$title->setAccessible( true );

$check(
    '1 new response, 2 updates, 1 removal' === $rollup->invoke( null, 1, 2, 1 ),
    'the digest summary joins its counts in order, singular and plural'
);
$check(
    'Scheduling availability changed' === $rollup->invoke( null, 0, 0, 0 ),
    'a digest with no counts says availability changed'
);
$check(
    '[pl]1 new response, [pl]2 updates, [pl]1 removal' === IARF_Mail_Locale::in_locale_for_locale( 'pl_PL', static function () use ( $rollup ) {
        return $rollup->invoke( null, 1, 2, 1 );
    } ),
    'the digest summary is built in the language of the locale it runs in'
);
$check( 'Team lunch' === $title->invoke( null, [ 'poll_title' => 'Team lunch' ] ), 'a titled poll keeps its title' );
$check(
    '[pl]Scheduling poll' === IARF_Mail_Locale::in_locale_for_locale( 'pl_PL', static function () use ( $title ) {
        return $title->invoke( null, [ 'poll_title' => '' ] );
    } ),
    'an untitled poll is named in the locale of the message'
);

echo "Scheduling poll notice text checks passed ({$assertions} assertions).\n";
