<?php
/**
 * Image import idempotency records are kept for their 24-hour window and no longer. The prune command counts the
 * expired ones by default, deletes them only with --apply, and keeps any record that was claimed again meanwhile.
 *
 * @package IARF_Network_Tests
 *
 * phpcs:disable WordPress.Files.FileName -- Established CLI fixture naming.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'DAY_IN_SECONDS', 86400 );

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
}

/** The options the command reads and deletes, by name. */
$GLOBALS['prune_options'] = [];
/** Reads of each option name in the current run. */
$GLOBALS['prune_reads'] = [];
/** A record that is claimed again between the count and the delete: it becomes live at its second read. */
$GLOBALS['prune_renewed_name'] = '';

function get_option( string $name, $default = false ) {
    $GLOBALS['prune_reads'][ $name ] = ( $GLOBALS['prune_reads'][ $name ] ?? 0 ) + 1;
    if ( $name === $GLOBALS['prune_renewed_name'] && 2 === $GLOBALS['prune_reads'][ $name ] ) {
        $GLOBALS['prune_options'][ $name ]['expires_at'] = time() + 3600;
    }
    return array_key_exists( $name, $GLOBALS['prune_options'] ) ? $GLOBALS['prune_options'][ $name ] : $default;
}

function delete_option( string $name ): bool {
    if ( ! array_key_exists( $name, $GLOBALS['prune_options'] ) ) {
        return false;
    }
    unset( $GLOBALS['prune_options'][ $name ] );
    return true;
}

/** Turns a LIKE pattern as WordPress escapes it into a regular expression. */
function prune_like_to_regex( string $pattern ): string {
    $regex = '';
    $length = strlen( $pattern );
    for ( $i = 0; $i < $length; $i++ ) {
        $character = $pattern[ $i ];
        if ( '\\' === $character && $i + 1 < $length ) {
            $regex .= preg_quote( $pattern[ ++$i ], '~' );
        } elseif ( '%' === $character ) {
            $regex .= '.*';
        } elseif ( '_' === $character ) {
            $regex .= '.';
        } else {
            $regex .= preg_quote( $character, '~' );
        }
    }
    return '~^' . $regex . '$~s';
}

/** An in-memory stand-in for $wpdb with the three methods the prune query uses. */
final class Prune_Test_DB {
    public string $options = 'wp_options';

    public function esc_like( string $text ): string {
        return addcslashes( $text, '_%\\' );
    }

    public function prepare( string $sql, ...$args ): string {
        return str_replace( '%s', "'" . $args[0] . "'", $sql );
    }

    public function get_col( string $sql ): array {
        if ( ! preg_match( "/LIKE '((?:[^'\\\\]|\\\\.)*)'/", $sql, $match ) ) {
            return [];
        }
        $regex = prune_like_to_regex( $match[1] );
        return array_values( array_filter(
            array_keys( $GLOBALS['prune_options'] ),
            static fn( string $name ): bool => 1 === preg_match( $regex, $name )
        ) );
    }
}

function prune_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Image import idempotency prune test failed: {$message}\n" );
        exit( 1 );
    }
}

/** Five idempotency records and one option that only looks like one; the time is taken from the same clock the command uses. */
function prune_seed(): void {
    $now = time();
    $GLOBALS['prune_options'] = [
        '_iarf_img_imp_expired_complete' => [ 'state' => 'complete', 'attachment_id' => 5, 'expires_at' => $now - 100 ],
        '_iarf_img_imp_live_processing' => [ 'state' => 'processing', 'expires_at' => $now + 3600 ],
        '_iarf_img_imp_expired_claim' => [ 'state' => 'processing', 'expires_at' => $now - 5 ],
        '_iarf_img_imp_no_expiry' => [ 'state' => 'complete', 'attachment_id' => 9 ],
        '_iarf_img_imp_unreadable' => 'not a claim',
        'iarf_img_imp_other_plugin' => [ 'state' => 'complete', 'expires_at' => $now - 100 ],
    ];
    $GLOBALS['prune_reads'] = [];
    $GLOBALS['prune_renewed_name'] = '';
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-image-import-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-image-import-idempotency-command.php';

$GLOBALS['wpdb'] = new Prune_Test_DB();

prune_assert( '_iarf_img_imp_' === IARF_Image_Import_Service::IDEMPOTENCY_OPTION_PREFIX, 'the claim option prefix is the one stored claims use' );

// Counting changes nothing.
prune_seed();
$counted = IARF_Image_Import_Idempotency_Command::prune( false );
prune_assert( [ 'expired' => 2, 'deleted' => 0 ] === $counted, 'count mode reports the two expired claims and deletes none' );
prune_assert( 6 === count( $GLOBALS['prune_options'] ), 'count mode leaves every option in place' );

// Applying deletes only the expired claims. A claim that is claimed again after the count is kept.
prune_seed();
$GLOBALS['prune_renewed_name'] = '_iarf_img_imp_expired_claim';
$GLOBALS['prune_reads'] = [];
$applied = IARF_Image_Import_Idempotency_Command::prune( true );
prune_assert( [ 'expired' => 2, 'deleted' => 1 ] === $applied, 'apply mode deletes one expired claim and keeps the one claimed again' );

$remaining = array_keys( $GLOBALS['prune_options'] );
sort( $remaining );
prune_assert(
    [ '_iarf_img_imp_expired_claim', '_iarf_img_imp_live_processing', '_iarf_img_imp_no_expiry', '_iarf_img_imp_unreadable', 'iarf_img_imp_other_plugin' ] === $remaining,
    'apply mode removes only the expired claim under the prefix'
);
prune_assert(
    isset( $GLOBALS['prune_options']['_iarf_img_imp_expired_claim']['expires_at'] ) && $GLOBALS['prune_options']['_iarf_img_imp_expired_claim']['expires_at'] > time(),
    'the claim that was renewed is kept with its renewed window'
);

echo "Image import idempotency prune test passed.\n";
