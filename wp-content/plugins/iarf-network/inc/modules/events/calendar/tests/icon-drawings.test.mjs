// An icon class without a drawing falls back to an empty circle, which nobody notices in review.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.join( path.dirname( fileURLToPath( import.meta.url ) ), '..' );

function sources( directory ) {
	return readdirSync( path.join( root, directory ) ).flatMap( ( name ) => {
		const file = path.join( directory, name );
		if ( statSync( path.join( root, file ) ).isDirectory() ) return sources( file );
		return /\.(js|php)$/.test( name ) ? [ file ] : [];
	} );
}

test( 'every calendar icon in use has a drawing', () => {
	const styles = readFileSync( path.join( root, 'src/scss/partials/_icons.scss' ), 'utf8' );
	const drawn = new Set(
		[ ...styles.matchAll( /\.(iarf-cal-icon--[a-z0-9-]+)/g ) ].map( ( match ) => match[ 1 ] )
	);
	const missing = [ 'src/js', 'includes' ].flatMap( sources ).flatMap( ( file ) =>
		[ ...readFileSync( path.join( root, file ), 'utf8' ).matchAll( /iarf-cal-icon--[a-z0-9-]*[a-z0-9]/g ) ]
			.filter( ( [ name ] ) => ! drawn.has( name ) )
			.map( ( [ name ] ) => `${ name } in ${ file }` )
	);
	assert.ok( drawn.size > 40, 'the drawings were read' );
	assert.deepEqual( missing, [] );
} );
