<?php

/**
 * Small wpdb-shaped fixture for the email settings store contract test.
 * Query templates and bound values stay separate so tests exercise the real
 * store's prepared-SQL boundary without replacing the product store class.
 */
final class EmailSettingsStoreFixtureWpdb {
    public $options = 'wp_options';
    public $last_error = '';
    public $queries = [];
    public $suppress_error_state = false;

    private $rows = [];
    private $prepared = [];
    private $next_id = 1;

    public function prepare( $query, ...$arguments ) {
        $id = $this->next_id++;
        $this->prepared[ $id ] = [ (string) $query, $arguments ];
        return 'email-settings-fixture:' . $id;
    }

    public function get_row( $query ) {
        $prepared = $this->prepared_query( $query );
        if ( ! $prepared || false === strpos( $prepared[0], 'SELECT option_value' ) ) {
            $this->last_error = 'Invalid fixture SELECT.';
            return false;
        }
        [ $template, $arguments ] = $prepared;
        $this->queries[] = [ 'kind' => 'select', 'template' => $template, 'arguments' => $arguments ];
        $this->last_error = '';
        $option = (string) ( $arguments[1] ?? '' );
        $name = $this->matching_name( $option );
        if ( null === $name ) return null;
        return (object) [ 'option_value' => $this->rows[ $name ]['option_value'] ];
    }

    public function query( $query ) {
        $prepared = $this->prepared_query( $query );
        if ( ! $prepared ) {
            $this->last_error = 'Invalid fixture query.';
            return false;
        }
        [ $template, $arguments ] = $prepared;
        $kind = false !== strpos( $template, 'UPDATE %i SET option_value' ) ? 'update'
            : ( false !== strpos( $template, 'INSERT INTO %i (option_name, option_value, autoload)' ) ? 'insert' : 'unknown' );
        $this->queries[] = [ 'kind' => $kind, 'template' => $template, 'arguments' => $arguments ];
        $this->last_error = '';

        if ( 'update' === $kind ) {
            $option = (string) ( $arguments[2] ?? '' );
            $name = $this->matching_name( $option );
            if ( null === $name || ! is_string( $arguments[3] ?? null ) || $this->rows[ $name ]['option_value'] !== $arguments[3] ) return 0;
            $new_raw = (string) ( $arguments[1] ?? '' );
            $changed = $this->rows[ $name ]['option_value'] !== $new_raw || 'off' !== $this->rows[ $name ]['autoload'];
            $this->rows[ $name ] = [ 'option_value' => $new_raw, 'autoload' => 'off' ];
            return $changed ? 1 : 0;
        }

        if ( 'insert' === $kind ) {
            $option = (string) ( $arguments[1] ?? '' );
            if ( null !== $this->matching_name( $option ) ) {
                $this->last_error = 'Duplicate option_name.';
                return false;
            }
            $this->rows[ $option ] = [ 'option_value' => (string) ( $arguments[2] ?? '' ), 'autoload' => 'off' ];
            return 1;
        }

        $this->last_error = 'Unsupported fixture query.';
        return false;
    }

    public function suppress_errors( $suppress = null ) {
        $previous = $this->suppress_error_state;
        if ( null !== $suppress ) $this->suppress_error_state = (bool) $suppress;
        return $previous;
    }

    public function seed_option( $name, $raw, $autoload = 'off' ) {
        $this->rows[ (string) $name ] = [ 'option_value' => (string) $raw, 'autoload' => (string) $autoload ];
    }

    public function option_row( $name ) {
        $matched = $this->matching_name( (string) $name );
        return null === $matched ? null : $this->rows[ $matched ];
    }

    private function matching_name( $name ) {
        foreach ( array_keys( $this->rows ) as $existing ) {
            if ( 0 === strcasecmp( (string) $existing, (string) $name ) ) return $existing;
        }
        return null;
    }

    private function prepared_query( $query ) {
        if ( ! is_string( $query ) || 0 !== strpos( $query, 'email-settings-fixture:' ) ) return null;
        $id = (int) substr( $query, strlen( 'email-settings-fixture:' ) );
        return $this->prepared[ $id ] ?? null;
    }
}
