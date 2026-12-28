import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

// The planning screen went with the old roster scripts, and its unescaped names and roles went with it. The roster
// screens are the app's now, and the app escapes what it shows. A planning script that comes back must be reviewed
// for its markup first, so this test fails until that review has happened.
const root = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const retired = 'src/js/modules/planning-admin.js';

function sourceFiles( directory ) {
	return fs
		.readdirSync( path.join( root, directory ), { recursive: true } )
		.map( ( name ) => path.join( root, directory, String( name ) ) )
		.filter( ( file ) => /\.(?:js|php)$/.test( file ) && fs.statSync( file ).isFile() );
}

test( 'the planning admin script is retired and nothing loads it', () => {
	assert.equal( fs.existsSync( path.join( root, retired ) ), false, 'the planning admin script is not in the calendar' );

	const loaders = [ ...sourceFiles( 'src' ), ...sourceFiles( 'includes' ), path.join( root, 'iarf-cal.php' ) ].filter(
		( file ) => ! file.includes( `${ path.sep }build${ path.sep }` )
	);
	const callers = loaders.filter( ( file ) => fs.readFileSync( file, 'utf8' ).includes( 'planning-admin' ) );
	assert.deepEqual( callers.map( ( file ) => path.relative( root, file ) ), [], 'no source file refers to the planning admin script' );
} );
