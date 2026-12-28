<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    private string $code;
    private string $message;
    private array $data;
    public function __construct( string $code, string $message, array $data = [] ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}

$GLOBALS['messaging_contract_users'] = [
    8    => (object) [ 'ID' => 8, 'display_name' => 'Luke' ],
    1116 => (object) [ 'ID' => 1116, 'display_name' => 'Approved before first login' ],
    1117 => (object) [ 'ID' => 1117, 'display_name' => 'Pending user' ],
];
$GLOBALS['messaging_contract_approved'] = [ 8 => true, 1116 => true, 1117 => false ];

function get_userdata( $user_id ) { return $GLOBALS['messaging_contract_users'][ (int) $user_id ] ?? false; }
function iarf_user_is_approved( $user_id ): bool { return ! empty( $GLOBALS['messaging_contract_approved'][ (int) $user_id ] ); }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

function messaging_contract_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Messaging approved-recipient contract failed: {$message}\n" );
        exit( 1 );
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';

$service = new IARF_Messaging_Service();
$method = new ReflectionMethod( $service, 'validate_new_conversation_participants' );
$method->setAccessible( true );

$approved_before_login = $method->invoke( $service, [ 8, 1116 ] );
messaging_contract_assert(
    $approved_before_login === [ 8, 1116 ],
    'an approved account without any login/activity marker was not accepted'
);

$pending = $method->invoke( $service, [ 8, 1117 ] );
messaging_contract_assert(
    $pending instanceof WP_Error && $pending->get_error_code() === 'recipient_not_approved',
    'a pending account was accepted as a new conversation recipient'
);

$missing = $method->invoke( $service, [ 8, 9999 ] );
messaging_contract_assert(
    $missing instanceof WP_Error && $missing->get_error_code() === 'invalid_recipient',
    'a nonexistent account was accepted as a new conversation recipient'
);

$source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php' );
$start = strpos( $source, 'private function validate_new_conversation_participants' );
$end = strpos( $source, 'private function create_thread_for_participants', $start ?: 0 );
$validator_source = ( false !== $start && false !== $end ) ? substr( $source, $start, $end - $start ) : '';
messaging_contract_assert( $validator_source !== '', 'recipient validator source could not be located' );
messaging_contract_assert(
    ! str_contains( $validator_source, 'last_login' ) && ! str_contains( $validator_source, 'last_activity' ),
    'recipient eligibility regressed to a first-login/last-activity requirement'
);

echo "Messaging approved-recipient contract passed.\n";
