<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Count, and with --apply delete, the image import idempotency records whose window has passed.
 * Once its window has passed a key is free to use again, so an expired record is only room taken
 * in the options table. Deleting one also frees a key that is reused with different input, which
 * the import refuses while the record exists.
 *
 * Usage:
 *   wp iarf image-import prune-idempotency           # count only
 *   wp iarf image-import prune-idempotency --apply   # delete the expired records
 */
class IARF_Image_Import_Idempotency_Command {

    /** @return array{expired: int, deleted: int} */
    public static function prune( bool $apply ): array {
        global $wpdb;

        $names = $wpdb->get_col( $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like( IARF_Image_Import_Service::IDEMPOTENCY_OPTION_PREFIX ) . '%'
        ) );

        $expired = 0;
        $deleted = 0;
        foreach ( $names as $name ) {
            if ( ! self::is_expired( (string) $name ) ) continue;
            $expired++;
            // A key used again since the count was taken has a new claim, which is read and kept here.
            if ( $apply && self::is_expired( (string) $name ) && delete_option( (string) $name ) ) $deleted++;
        }

        return [ 'expired' => $expired, 'deleted' => $deleted ];
    }

    private static function is_expired( string $name ): bool {
        $record = get_option( $name, null );
        if ( ! is_array( $record ) || empty( $record['expires_at'] ) ) return false;
        return (int) $record['expires_at'] < time();
    }

    public function __invoke( $args, $assoc_args ) {
        $apply = ! empty( $assoc_args['apply'] );
        $result = self::prune( $apply );

        if ( $apply ) {
            WP_CLI::success( 'Deleted ' . $result['deleted'] . ' expired image import idempotency records.' );
            return;
        }
        WP_CLI::success( $result['expired'] . ' expired image import idempotency records. Run again with --apply to delete them.' );
    }
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command( 'iarf image-import prune-idempotency', 'IARF_Image_Import_Idempotency_Command' );
}
