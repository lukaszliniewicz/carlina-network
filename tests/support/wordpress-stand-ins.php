<?php
/**
 * Stand-ins for the WordPress functions that PHP tests use most, behaving as WordPress 7.2
 * does for the inputs tests give them. New tests load this file instead of copying their own.
 *
 * WP_Error follows wp-includes/class-wp-error.php. sanitize_text_field() runs the steps of
 * _sanitize_text_fields() in wp-includes/formatting.php on valid UTF-8 text: tags and comments
 * go, script and style blocks go with their content, runs of whitespace become one space, and
 * percent-encoded octets go. Invalid UTF-8 is not modelled.
 *
 * Each definition is guarded, so a test that also loads WordPress keeps the real functions.
 */

declare(strict_types=1);

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $errors     = array();
		public $error_data = array();

		public function __construct( $code = '', $message = '', $data = '' ) {
			if ( empty( $code ) ) {
				return;
			}
			$this->add( $code, $message, $data );
		}

		public function get_error_codes() {
			if ( empty( $this->errors ) ) {
				return array();
			}
			return array_keys( $this->errors );
		}

		public function get_error_code() {
			$codes = $this->get_error_codes();
			return empty( $codes ) ? '' : $codes[0];
		}

		public function get_error_messages( $code = '' ) {
			if ( empty( $code ) ) {
				$all_messages = array();
				foreach ( (array) $this->errors as $messages ) {
					$all_messages = array_merge( $all_messages, $messages );
				}
				return $all_messages;
			}
			return $this->errors[ $code ] ?? array();
		}

		public function get_error_message( $code = '' ) {
			if ( empty( $code ) ) {
				$code = $this->get_error_code();
			}
			$messages = $this->get_error_messages( $code );
			return empty( $messages ) ? '' : $messages[0];
		}

		public function get_error_data( $code = '' ) {
			if ( empty( $code ) ) {
				$code = $this->get_error_code();
			}
			return $this->error_data[ $code ] ?? null;
		}

		public function has_errors() {
			return count( $this->get_error_codes() ) > 0;
		}

		public function add( $code, $message, $data = '' ) {
			$this->errors[ $code ][] = $message;
			if ( ! empty( $data ) ) {
				$this->error_data[ $code ] = $data;
			}
		}

		public function add_data( $data, $code = '' ) {
			if ( empty( $code ) ) {
				$code = $this->get_error_code();
			}
			$this->error_data[ $code ] = $data;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ) {
		if ( is_object( $str ) || is_array( $str ) ) {
			return '';
		}
		$filtered = (string) $str;
		if ( str_contains( $filtered, '<' ) ) {
			$filtered = preg_replace_callback(
				'%<[^>]*?((?=<)|>|$)%',
				static fn( array $matches ): string => str_contains( $matches[0], '>' )
					? $matches[0]
					: htmlspecialchars( $matches[0], ENT_QUOTES, 'UTF-8', false ),
				$filtered
			);
			$filtered = preg_replace( '@<(script|style)[^>]*?>.*?</\1>@si', '', $filtered );
			$filtered = trim( strip_tags( $filtered ) );
			$filtered = str_replace( "<\n", "&lt;\n", $filtered );
		}
		$filtered = trim( preg_replace( '/[\r\n\t ]+/', ' ', $filtered ) );
		$found    = false;
		while ( preg_match( '/%[a-f0-9]{2}/i', $filtered, $match ) ) {
			$filtered = str_replace( $match[0], '', $filtered );
			$found    = true;
		}
		if ( $found ) {
			$filtered = trim( preg_replace( '/ +/', ' ', $filtered ) );
		}
		return $filtered;
	}
}
