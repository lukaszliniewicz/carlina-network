<?php
if ( ! defined( 'ABSPATH' ) ) exit;

interface IARF_Media_Storage_Driver {
    public function id();
    public function is_available();
    public function put( $storage_key, $source_path );
    public function stat( $storage_key );
    public function read_range( $storage_key, $offset, $length, callable $sink );
    public function materialize( $storage_key );
    public function delete( $storage_key );
    public function exists( $storage_key );
}
