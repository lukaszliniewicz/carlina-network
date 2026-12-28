<?php
/**
 * Stands in for WordPress's schema upgrade file in the worship gate test: dbDelta records that a table was asked for.
 */

if ( ! function_exists( 'dbDelta' ) ) {
	function dbDelta( $sql ) {
		unset( $sql );
		++$GLOBALS['worship_gate_dbdelta'];
		return array();
	}
}
