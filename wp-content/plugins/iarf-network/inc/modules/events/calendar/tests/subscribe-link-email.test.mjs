import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

// The subscribe link is copied from the page's own address and never carries an e-mail address. The page passes
// no address to the script, and an old link that still carries one loses it when it is copied.
const root = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const main = fs.readFileSync( path.join( root, 'src/js/main.js' ), 'utf8' );
const plugin = fs.readFileSync( path.join( root, 'iarf-cal.php' ), 'utf8' );

test( 'the subscribe link is built without reading or adding an e-mail address', () => {
	const start = main.indexOf( 'getSubscribeLink( button ) {' );
	assert.ok( start > 0, 'the link builder exists' );
	const body = main.slice( start, main.indexOf( '\n\t},', start ) );

	assert.doesNotMatch( body, /subscribe-email|\.value\b/ );
	assert.doesNotMatch( body, /searchParams\.set\(\s*'email'/ );
	assert.match( body, /searchParams\.delete\(\s*'email'\s*\)/ );
} );

test( 'the page passes no address to the script, and the script does not prefill one', () => {
	assert.doesNotMatch( main, /prefill_email/ );
	assert.doesNotMatch( main, /#iarf-cal-subscribe-email/ );
	assert.doesNotMatch( plugin, /prefill_email/ );
} );
