<?php
if ( ! defined( 'ABSPATH' ) ) exit;

interface IARF_Email_Transport {
    /**
     * Submit a normalized envelope.  A successful result means provider
     * acceptance only; it does not claim inbox delivery.
     */
    public function send( IARF_Outbound_Email $email );

    public function key();

    public function capabilities();
}
