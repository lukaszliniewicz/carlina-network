<?php

declare(strict_types=1);
define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
ini_set( 'error_log', '/dev/null' );
final class WP_Error {
    public function get_error_message(): string { return 'test failure'; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = 'default' ): string { return $text; }
function add_action( ...$args ): void {}
function add_filter( ...$args ): void {}
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function current_time( $format, $gmt = false ): string { return '2026-10-20 12:00:00'; }
function get_user_meta( $id, $key, $single = true ) { return 'iarf_approval_status' === $key ? 'approved' : ( $GLOBALS['share_prefs'][ $id ] ?? [] ); }
function update_user_meta( $id, $key, $value ): bool { $GLOBALS['share_prefs'][ $id ] = $value; return true; }
function get_userdata( $id ) { return $id === 7 ? (object) [ 'ID' => 7, 'user_email' => 'recipient@example.test' ] : false; }
function iarf_send_notification_email( $args ) {
    $GLOBALS['share_email'][] = $args;
    return share_transport_result( 'email' );
}
function iarf_send_web_push( $id, $payload ) {
    $GLOBALS['share_push'][] = [ $id, $payload ];
    return share_transport_result( 'push' );
}
function share_transport_result( string $channel ) {
    $result = array_key_exists( $channel, $GLOBALS['share_results'] ) ? $GLOBALS['share_results'][ $channel ] : true;
    if ( $result instanceof Throwable ) throw $result;
    return $result;
}
final class IARF_Push_Device_Service {
    public function transport_devices( $id ): array { return $GLOBALS['share_devices'] ?? [ [ 'id' => 'device' ] ]; }
}
/** Only the SQL persistence boundary is mocked; the actual ledger owns claims/statuses. */
final class Share_Test_DB {
    public string $prefix = 'wp_';
    public array $rows = [];
    public bool $fail_claim = false;
    public bool $fail_read = false;
    public string $last_error = '';
    public $during_claim = null;
    public function prepare( $sql, ...$args ): string { return json_encode( [ $sql, $args ] ); }
    public function suppress_errors( bool $value ): bool { return false; }
    public function get_row( string $query ): ?object {
        [ $sql, $args ] = json_decode( $query, true );
        if ( ! str_starts_with( $sql, 'SELECT status FROM %i' ) ) throw new RuntimeException( 'Unexpected ledger read' );
        $key = implode( '|', array_slice( $args, 1, 4 ) );
        if ( $this->fail_read ) $this->last_error = 'Synthetic failed read';
        return isset( $this->rows[$key] ) ? (object) $this->rows[$key] : null;
    }
    public function query( string $query ) {
        [ $sql, $args ] = json_decode( $query, true );
        if ( $this->fail_claim ) return false;
        if ( str_contains( $sql, 'INSERT IGNORE' ) ) {
            $key = implode( '|', array_slice( $args, 0, 4 ) );
            if ( isset( $this->rows[ $key ] ) ) return 0;
            $this->rows[ $key ] = [ 'status' => 'processing', 'attempts' => 1 ];
            if ( is_callable( $this->during_claim ) ) {
                $callback = $this->during_claim;
                $this->during_claim = null;
                $callback();
            }
            return 1;
        }
        if ( str_contains( $sql, "SET status = 'processing'" ) ) {
            $key = implode( '|', array_slice( $args, 2, 4 ) );
            if ( ( $this->rows[ $key ]['status'] ?? '' ) !== 'failed' ) return 0;
            $this->rows[ $key ]['status'] = 'processing';
            ++$this->rows[ $key ]['attempts'];
            return 1;
        }
        throw new RuntimeException( 'Unexpected ledger SQL' );
    }
    public function update( $table, $data, $where ): int {
        $key = implode( '|', array_values( $where ) );
        $this->rows[ $key ] = array_merge( $this->rows[ $key ], $data );
        return 1;
    }
}
function share_assert( bool $condition, string $message ): void {
    if ( ! $condition ) throw new RuntimeException( $message );
}
$root = dirname( __DIR__ );
require $root . '/wp-content/plugins/iarf-network/inc/notifications/preferences.php';
require $root . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require $root . '/wp-content/plugins/iarf-network/inc/notifications/delivery.php';
require $root . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-stream-registry.php';
require $root . '/wp-content/plugins/iarf-network/inc/notifications/class-library-share-notification-gateway.php';
share_assert( IARF_Library_Share_Notification_Gateway::contract_version() === 1, 'adapter exposes v1' );
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'email' ) === 'retry', 'absent Library Access helper retries' );
if ( ! class_exists( 'Free_Library_Share_Notification_Access' ) ) {
    final class Free_Library_Share_Notification_Access {
        public static function resolve( int $id ) {
            $GLOBALS['share_resolves'][] = $id;
            if ( isset( $GLOBALS['share_context_sequence'] ) && $GLOBALS['share_context_sequence'] !== [] ) return array_shift( $GLOBALS['share_context_sequence'] );
            if ( ( $GLOBALS['share_context'] ?? null ) instanceof Throwable ) throw $GLOBALS['share_context'];
            return $GLOBALS['share_context'] ?? null;
        }
    }
}
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'email' ) === 'retry', 'absent Library Presentation helper retries' );
if ( ! class_exists( 'Free_Library_Share_Notification_Presentation' ) ) {
    final class Free_Library_Share_Notification_Presentation {
        public static function message( array $context ) {
            return $GLOBALS['share_message'] ?? [ 'subject' => 'Shared title', 'text' => 'Shared plain body', 'html' => '<p>Shared body</p>', 'heading' => 'Shared heading', 'link' => $context['url'] ];
        }
    }
}
function share_reset(): void {
    $GLOBALS['wpdb'] = new Share_Test_DB();
    $GLOBALS['share_context'] = [ 'grant_id' => 81, 'entity_type' => 'item', 'entity_id' => 12, 'recipient_id' => 7, 'sender_id' => 3, 'title' => 'Resource', 'url' => 'https://example.test/library/items/12' ];
    $GLOBALS['share_prefs'] = [ 7 => [ 'push_enabled' => true ] ];
    $GLOBALS['share_email'] = $GLOBALS['share_push'] = $GLOBALS['share_in_app'] = $GLOBALS['share_resolves'] = $GLOBALS['share_results'] = [];
    $GLOBALS['share_devices'] = [ [ 'id' => 'device' ] ];
    unset( $GLOBALS['share_message'], $GLOBALS['share_context_sequence'] );
}
share_reset();
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'in_app' ) === 'retry', 'absent shared BP helper retries without standalone fallback' );
if ( ! class_exists( 'Free_Library_Share_Notification_Delivery' ) ) {
    final class Free_Library_Share_Notification_Delivery {
        public static function add_in_app( array $context ) {
            $GLOBALS['share_in_app'][] = $context;
            return share_transport_result( 'in_app' );
        }
    }
}
share_reset();
$GLOBALS['share_context'] = null;
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'email' ) === 'cancelled', 'missing/revoked/denied access cancels' );
$GLOBALS['share_context'] = new WP_Error();
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'email' ) === 'retry', 'transient eligibility error retries' );
$GLOBALS['share_context'] = new RuntimeException( 'resolver failure' );
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'email' ) === 'retry', 'resolver throw retries' );
share_reset();
foreach ( [ 0, -1 ] as $id ) share_assert( IARF_Library_Share_Notification_Gateway::deliver( $id, 'email' ) === 'retry', 'non-positive grant rejects' );
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'unknown' ) === 'retry', 'unknown channel retries' );
foreach ( [ [], [ 'recipient_id' => 0 ], [ 'grant_id' => 80 ], [ 'entity_type' => 'other' ], [ 'url' => 'javascript:alert(1)' ], [ 'title' => [] ] ] as $bad ) {
    share_reset();
    $GLOBALS['share_context'] = $bad === [] ? [] : array_replace( $GLOBALS['share_context'], $bad );
    share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'email' ) === 'retry', 'malformed safe context cannot deliver' );
    share_assert( $GLOBALS['share_email'] === [], 'malformed context has no transport effect' );
}
share_reset();
$GLOBALS['share_prefs'][7] = [ 'push_enabled' => true, 'library_sharing' => [ 'email_enabled' => false, 'push_enabled' => false, 'in_app_enabled' => false ] ];
foreach ( [ 'email', 'in_app', 'push' ] as $channel ) share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, $channel ) === 'skipped', 'category off skips each channel' );
share_assert( $GLOBALS['share_email'] === [] && $GLOBALS['share_push'] === [] && $GLOBALS['share_in_app'] === [] && $GLOBALS['wpdb']->rows === [], 'category off never transports or claims' );
share_reset();
$GLOBALS['share_prefs'][7] = [ 'schema_version' => 6, 'email_frequency' => 'none', 'push_enabled' => false, 'in_app_enabled' => false, 'library_sharing' => [ 'email_enabled' => true, 'push_enabled' => true, 'in_app_enabled' => true ] ];
foreach ( [ 'email', 'in_app', 'push' ] as $channel ) share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, $channel ) === 'skipped', 'global off is a hard ceiling even over category on' );
share_reset();
$GLOBALS['share_prefs'][7]['email_frequency'] = 'weekly';
$GLOBALS['share_context']['raw_secret'] = 'never forward';
$GLOBALS['share_results']['email'] = false;
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'email' ) === 'retry', 'transport failure is retryable' );
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'in_app' ) === 'sent', 'one channel failure does not prevent another delivery' );
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'push' ) === 'sent', 'push succeeds independently' );
$GLOBALS['share_results']['email'] = true;
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'email' ) === 'sent', 'private share email remains immediate for weekly activity preference' );
foreach ( [ 'email', 'in_app', 'push' ] as $channel ) share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, $channel ) === 'sent', 'duplicate terminal delivery returns success' );
share_assert( count( $GLOBALS['share_email'] ) === 2 && count( $GLOBALS['share_push'] ) === 1 && count( $GLOBALS['share_in_app'] ) === 1, 'real ledger retries only failed channel and calls canonical shared BP path once' );
share_assert( array_keys( $GLOBALS['wpdb']->rows ) === [ 'library_share|81|7|email', 'library_share|81|7|in_app', 'library_share|81|7|push' ] && $GLOBALS['wpdb']->rows['library_share|81|7|email']['attempts'] === 2, 'stable grant incarnation is preserved in real ledger identities' );
$email = $GLOBALS['share_email'][1];
share_assert( $email['stream'] === 'library_share' && $email['target_user']->ID === 7 && $email['to'] === 'recipient@example.test' && $email['link'] === $GLOBALS['share_context']['url'] && $email['display_title'] === 'Shared heading' && $email['content'] === '<p>Shared body</p>', 'email receives authorized recipient, presentation, stream and exact canonical link' );
share_assert( is_string( $email['button_text'] ?? null ) && '' !== trim( $email['button_text'] ), 'email template requires a visible action label to render its canonical link' );
share_assert( $GLOBALS['share_push'][0] === [ 7, [ 'title' => 'Shared title', 'body' => 'Shared plain body', 'url' => $GLOBALS['share_context']['url'], 'tag' => 'library-share-81' ] ], 'push uses plain presentation and canonical URL with stable tag' );
share_assert( ! isset( $GLOBALS['share_in_app'][0]['raw_secret'] ) && count( $GLOBALS['share_in_app'][0] ) === 7, 'shared BP receives only safe context with no grant tokens' );
share_reset();
$GLOBALS['share_devices'] = [];
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'push' ) === 'sent' && $GLOBALS['share_push'] === [], 'no-device terminal success follows existing ledger preflight' );
share_assert( $GLOBALS['wpdb']->rows['library_share|81|7|push']['status'] === 'skipped' && $GLOBALS['wpdb']->rows['library_share|81|7|push']['last_error'] === 'no_push_device', 'real ledger records no-device skipped reason' );
foreach ( [ 'email', 'in_app', 'push' ] as $channel ) {
    share_reset();
    $GLOBALS['wpdb']->during_claim = static function(): void { $GLOBALS['share_context'] = null; };
    share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, $channel ) === 'cancelled', 'eligibility is rechecked after ledger claim for each channel' );
    share_assert( $GLOBALS['share_resolves'] === [ 81, 81 ] && $GLOBALS['share_email'] === [] && $GLOBALS['share_push'] === [] && $GLOBALS['share_in_app'] === [], 'revocation before delivery never reaches transport' );
    share_reset();
    $GLOBALS['share_results'][ $channel ] = new WP_Error();
    share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, $channel ) === 'retry' && $GLOBALS['wpdb']->rows[ 'library_share|81|7|' . $channel ]['status'] === 'failed', 'WP_Error never becomes ledger success' );
    share_reset();
    $GLOBALS['share_results'][ $channel ] = new RuntimeException( 'transport exception' );
    share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, $channel ) === 'retry', 'transport throw retries each channel' );
}
share_reset();
foreach ( [ 'email', 'in_app', 'push' ] as $channel ) {
    $GLOBALS['share_results'][ $channel ] = null;
    share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, $channel ) === 'retry', 'malformed transport return does not become success' );
}
share_reset();
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'in_app' ) === 'sent', 'first incarnation reaches shared BP helper' );
$GLOBALS['share_context']['grant_id'] = 82;
$GLOBALS['share_context']['entity_type'] = 'collection';
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 82, 'in_app' ) === 'sent' && count( $GLOBALS['share_in_app'] ) === 2, 'new grant incarnation permits its own collection notification' );
share_assert( isset( $GLOBALS['wpdb']->rows['library_share|82|7|in_app'] ), 'regrant uses new positive source identity' );
share_reset();
$GLOBALS['wpdb']->during_claim = static function(): void { $GLOBALS['share_context']['recipient_id'] = 8; };
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'email' ) === 'retry' && $GLOBALS['share_email'] === [], 'changed resolver recipient cannot hijack the claimed recipient identity' );
share_reset();
$GLOBALS['wpdb']->during_claim = static function(): void { $GLOBALS['share_prefs'][7]['library_sharing'] = [ 'email_enabled' => false ]; };
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'email' ) === 'skipped' && $GLOBALS['share_email'] === [], 'category preference is rechecked inside the ledger claim' );
share_reset();
$GLOBALS['wpdb']->fail_claim = true;
share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'email' ) === 'retry' && $GLOBALS['share_email'] === [], 'ledger write failure prevents transport' );
foreach ( [ null, [], [ 'subject' => 'x', 'text' => 'x', 'html' => '<p>x</p>', 'heading' => 'x', 'link' => 'https://example.test/secret?grant=token' ] ] as $bad ) {
    share_reset();
    $GLOBALS['share_message'] = $bad ?? [];
    share_assert( IARF_Library_Share_Notification_Gateway::deliver( 81, 'email' ) === 'retry' && $GLOBALS['share_email'] === [], 'malformed/mismatching presentation link retries without transport' );
}
$stream = IARF_Email_Stream_Registry::get( 'library_share' );
share_assert( $stream['optional'] && $stream['identity'] === 'notifications' && $stream['reply_mode'] === 'fixed' && ! $stream['one_click'], 'Library stream is optional with fixed identity/replies and no one-click unsubscribe' );
// The domain lease may expire before the later-acquired channel ledger lease.
share_reset();
$key = 'library_share|81|7|email';
$GLOBALS['wpdb']->rows[$key] = [ 'status' => 'processing', 'attempts' => 1 ];
share_assert( 'retry' === IARF_Library_Share_Notification_Gateway::deliver( 81, 'email' ) && [] === $GLOBALS['share_email'], 'A still-processing ledger never falsely acknowledges a recovered outbox job' );
foreach ( [ 'sent', 'skipped' ] as $terminal ) {
    $GLOBALS['wpdb']->rows[$key]['status'] = $terminal;
    share_assert( 'sent' === IARF_Library_Share_Notification_Gateway::deliver( 81, 'email' ) && [] === $GLOBALS['share_email'], 'A persisted terminal witness acknowledges recovery without another send' );
}
$GLOBALS['wpdb']->fail_read = true;
share_assert( 'retry' === IARF_Library_Share_Notification_Gateway::deliver( 81, 'email' ) && [] === $GLOBALS['share_email'], 'A failed terminal read cannot reuse a stale sent witness' );
echo "Library share notification gateway test passed.\n";
