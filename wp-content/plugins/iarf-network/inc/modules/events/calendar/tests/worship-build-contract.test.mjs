import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

test( 'Calendar lazy modules are content-addressed while entry manifests remain stable', () => {
	const config = readFileSync(
		new URL( '../webpack.config.js', import.meta.url ),
		'utf8'
	);

	// The project extends the canonical wp-scripts configuration rather than
	// replacing it, so entry filenames and asset manifests stay stable.
	assert.match(
		config,
		/require\(\s*['"]@wordpress\/scripts\/config\/webpack\.config['"]\s*\)/
	);
	assert.match( config, /\.\.\.defaultConfig\.output/ );

	// Lazy chunks must carry a content hash so an already-open tab cannot keep
	// executing an older module after an upgrade.
	assert.match(
		config,
		/chunkFilename:\s*['"]\[name\]\.\[contenthash:8\]\.js['"]/
	);

	// Entry filenames stay manifest-driven. Overriding filename would flatten
	// the entry hash back into the stable manifest contract.
	assert.doesNotMatch( config, /^\s*filename\s*:/m );
} );
