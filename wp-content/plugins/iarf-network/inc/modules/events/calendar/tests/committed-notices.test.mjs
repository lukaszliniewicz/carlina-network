import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

// The committed notice data must fit the committed build. This reads only the build folder, so it
// runs in a tree without the calendar's node_modules, as the release check has it.
const calendar = path.resolve(
	path.dirname( fileURLToPath( import.meta.url ) ),
	'..'
);
const build = path.join( calendar, 'build' );
const raw = fs.readFileSync( path.join( build, 'third-party.json' ), 'utf8' );
const notices = JSON.parse( raw );
const sha256 = ( name ) =>
	crypto
		.createHash( 'sha256' )
		.update( fs.readFileSync( path.join( build, name ) ) )
		.digest( 'hex' );

test( 'the notice data is in the form the build writes', () => {
	assert.equal( notices.schema, 1 );
	assert.equal( raw, `${ JSON.stringify( notices, null, 2 ) }\n` );
} );

test( 'the notice data names every file of the committed build, with its checksum', () => {
	const onDisk = fs
		.readdirSync( build )
		.filter( ( name ) => name !== 'third-party.json' )
		.sort();
	assert.deepEqual(
		notices.files.map( ( file ) => file.name ),
		onDisk
	);
	for ( const file of notices.files ) {
		assert.equal(
			file.sha256,
			sha256( file.name ),
			`${ file.name } differs from the notice data`
		);
	}
} );

test( 'each package points at files the notice data names, and has a licence text for each family', () => {
	const named = new Set( notices.files.map( ( file ) => file.name ) );
	for ( const pkg of notices.packages ) {
		for ( const name of pkg.in ) {
			assert.ok(
				named.has( name ),
				`${ pkg.name } is in ${ name }, which is not named`
			);
		}
		for ( const family of pkg.families ) {
			assert.ok(
				notices.licenceTexts[ family ],
				`no licence text for ${ family } (${ pkg.name })`
			);
		}
	}
} );

test( 'the notice data holds no path of this machine', () => {
	const names = [
		...notices.files.map( ( file ) => file.name ),
		...notices.packages.flatMap( ( pkg ) => pkg.in ),
	];
	for ( const name of names ) {
		assert.doesNotMatch(
			name,
			/^\/|\\/,
			`${ name } is not a file name of the build`
		);
	}
} );
