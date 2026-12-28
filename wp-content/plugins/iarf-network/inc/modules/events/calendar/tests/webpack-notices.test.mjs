import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import {
	calendarNotices,
	FRONTEND_SOURCE,
	listBuild,
	packageOf,
	resourceOf,
	RUNTIME,
} from '../webpack-notices.cjs';

const MIT = ( holder ) =>
	`MIT License\n\nCopyright (c) ${ holder }\n\nPermission is hereby granted, free of charge, to any person obtaining a copy\nof this software, to deal in the Software without restriction.\n`;

const sha256 = ( file ) =>
	crypto
		.createHash( 'sha256' )
		.update( fs.readFileSync( file ) )
		.digest( 'hex' );

function writeFiles( root, files ) {
	for ( const [ name, content ] of Object.entries( files ) ) {
		const file = path.join( root, name );
		fs.mkdirSync( path.dirname( file ), { recursive: true } );
		fs.writeFileSync( file, content );
	}
}

// A calendar folder with first-party source, one package and the files of a build.
async function withFixtureCalendar( run ) {
	const base = fs.realpathSync(
		fs.mkdtempSync( path.join( os.tmpdir(), 'iarf-calendar-notices-' ) )
	);
	try {
		const calendar = path.join( base, 'calendar' );
		writeFiles( calendar, { 'src/index.js': 'export {};\n' } );
		writeFiles( path.join( calendar, 'node_modules/example-dependency' ), {
			'package.json': JSON.stringify( {
				name: 'example-dependency',
				version: '2.0.0',
				license: 'MIT',
				author: 'Example Author',
			} ),
			LICENSE: MIT( 'Example Authors' ),
			'index.js': 'module.exports = 1;\n',
			'style.css': '.example {}\n',
		} );
		writeFiles( path.join( calendar, 'node_modules/webpack' ), {
			'package.json': JSON.stringify( {
				name: 'webpack',
				version: '5.0.0',
				license: 'MIT',
				author: 'Example Webpack Authors',
			} ),
			LICENSE: MIT( 'Example Webpack Authors' ),
		} );
		const outDir = path.join( base, 'build' );
		writeFiles( outDir, {
			'index.js': 'built();\n',
			'index.css': '.example {}\n',
			'index-rtl.css': '.example {}\n',
			'index.asset.php': '<?php return [];\n',
		} );
		return await run( { base, calendar, outDir } );
	} finally {
		fs.rmSync( base, { recursive: true, force: true } );
	}
}

// The stats of that build: an entry script, a stylesheet, and the files webpack makes beside them.
function statsOf( calendar ) {
	const dependency = ( name ) =>
		path.join( calendar, 'node_modules/example-dependency', name );
	return {
		chunks: [
			{
				files: [ 'index.js' ],
				entry: true,
				modules: [
					{ identifier: path.join( calendar, 'src/index.js' ) },
					{
						identifier: `javascript/auto|${ dependency( 'index.js' ) }`,
					},
					{ identifier: 'external "react"' },
					{ type: 'runtime modules' },
				],
			},
			{
				files: [ 'index.css' ],
				entry: true,
				modules: [ { identifier: dependency( 'style.css' ) } ],
			},
		],
		assets: [
			{ name: 'index.js', info: {} },
			{ name: 'index.css', info: {} },
			{ name: 'index-rtl.css', info: {} },
			{ name: 'index.asset.php', info: {} },
		],
	};
}

test( 'a module identifier names its file, without loaders, layers or queries', () => {
	const context = '/calendar';
	assert.equal( resourceOf( 'external "react"', context ), null );
	assert.equal(
		resourceOf( 'webpack/runtime/make namespace object', context ),
		RUNTIME
	);
	assert.equal(
		resourceOf( 'javascript/auto|/a/b.js?query', context ),
		'/a/b.js'
	);
	assert.equal(
		resourceOf( '/a/loader.js!/a/file.css', context ),
		'/a/file.css'
	);
	assert.equal(
		resourceOf( './relative.js', context ),
		'/calendar/relative.js'
	);
} );

test( 'the list of a build names each output and asset, sorted, with the styles of a stylesheet', () => {
	const build = listBuild(
		{
			chunks: [
				{
					files: [ 'b.js', 'a.css' ],
					modules: [
						{ identifier: '/c/src/x.js' },
						{ identifier: '/c/n/style.css' },
					],
				},
			],
			assets: [
				{ name: 'z.svg', info: { sourceFilename: 'src/z.svg' } },
				{ name: 'a.js' },
			],
		},
		'/c'
	);
	assert.deepEqual(
		build.outputs.map( ( output ) => output.fileName ),
		[ 'a.css', 'b.js' ]
	);
	assert.deepEqual( build.outputs[ 0 ].moduleIds, [ '/c/n/style.css' ] );
	assert.deepEqual( build.assets, [
		{ fileName: 'a.js', originalFileNames: [] },
		{ fileName: 'z.svg', originalFileNames: [ '/c/src/z.svg' ] },
	] );
} );

test( 'a stylesheet names its module by the resource, and a metadata file is made from no module', () => {
	const build = listBuild(
		{
			chunks: [
				{
					files: [ 'x.css', 'x.asset.php', 'x.js' ],
					modules: [
						{
							identifier: 'css|/c/n/style.css|0|||}}',
							nameForCondition: '/c/n/style.css',
						},
						{ identifier: '/c/src/x.js' },
					],
				},
			],
			assets: [],
		},
		'/c'
	);
	const made = Object.fromEntries(
		build.outputs.map( ( output ) => [ output.fileName, output.moduleIds ] )
	);
	assert.deepEqual( made[ 'x.css' ], [ '/c/n/style.css' ] );
	assert.deepEqual( made[ 'x.asset.php' ], [] );
	assert.deepEqual( made[ 'x.js' ], [ '/c/n/style.css', '/c/src/x.js' ] );
} );

test( 'a chunk whose stats hide modules stops the build', () => {
	assert.throws(
		() =>
			listBuild(
				{
					chunks: [
						{ files: [ 'a.js' ], filteredModules: 2, modules: [] },
					],
					assets: [],
				},
				'/c'
			),
		/hides 2 module\(s\) from its stats/
	);
} );

test( 'a file is owned by the innermost package folder, scoped names included', async () => {
	await withFixtureCalendar( ( { calendar } ) => {
		writeFiles( path.join( calendar, 'node_modules/@scope/tool' ), {
			'package.json': '{"name":"@scope/tool","version":"1.0.0"}',
			'x.js': '',
		} );
		writeFiles(
			path.join( calendar, 'node_modules/outer/node_modules/inner' ),
			{
				'package.json': '{"name":"inner","version":"1.0.0"}',
				'y.js': '',
			}
		);
		assert.equal(
			packageOf(
				path.join( calendar, 'node_modules/@scope/tool/x.js' ),
				calendar
			),
			path.join( calendar, 'node_modules/@scope/tool' )
		);
		assert.equal(
			packageOf(
				path.join(
					calendar,
					'node_modules/outer/node_modules/inner/y.js'
				),
				calendar
			),
			path.join( calendar, 'node_modules/outer/node_modules/inner' )
		);
		assert.equal(
			packageOf( path.join( calendar, 'src/index.js' ), calendar ),
			null
		);
	} );
} );

test( 'the frontend source is first-party, and a module elsewhere stops the build', async () => {
	await withFixtureCalendar( ( { calendar } ) => {
		assert.equal(
			packageOf(
				path.join( FRONTEND_SOURCE, 'shared/utils/example.ts' ),
				calendar
			),
			null
		);
		assert.throws(
			() => packageOf( '/elsewhere/module.js', calendar ),
			/has no notice: it is neither in a package folder nor in the calendar or the frontend's source/
		);
	} );
} );

test( 'a package folder without a package.json stops the build', async () => {
	await withFixtureCalendar( ( { calendar } ) => {
		writeFiles( path.join( calendar, 'node_modules/bare' ), {
			'index.js': '',
		} );
		assert.throws(
			() =>
				packageOf(
					path.join( calendar, 'node_modules/bare/index.js' ),
					calendar
				),
			/its package folder has no package\.json/
		);
	} );
} );

test( 'the notice data names each file, the packages in it and their licence facts', async () => {
	await withFixtureCalendar( async ( { calendar, outDir } ) => {
		const notices = await calendarNotices( {
			stats: statsOf( calendar ),
			context: calendar,
			outDir,
			calendarRoot: calendar,
		} );
		assert.equal( notices.schema, 1 );
		assert.deepEqual(
			notices.files.map( ( file ) => file.name ),
			[ 'index-rtl.css', 'index.asset.php', 'index.css', 'index.js' ]
		);
		for ( const file of notices.files ) {
			assert.equal(
				file.sha256,
				sha256( path.join( outDir, file.name ) )
			);
		}
		assert.deepEqual( notices.packages, [
			{
				name: 'example-dependency',
				version: '2.0.0',
				expression: 'MIT',
				author: 'Example Author',
				copyright: [ 'Copyright (c) Example Authors' ],
				families: [ 'MIT' ],
				notices: [],
				in: [ 'index-rtl.css', 'index.css', 'index.js' ],
			},
			{
				name: 'webpack',
				version: '5.0.0',
				expression: 'MIT',
				author: 'Example Webpack Authors',
				copyright: [ 'Copyright (c) Example Webpack Authors' ],
				families: [ 'MIT' ],
				notices: [],
				in: [ 'index.js' ],
			},
		] );
		assert.deepEqual( Object.keys( notices.licenceTexts ), [ 'MIT' ] );
		assert.match(
			notices.licenceTexts.MIT,
			/Permission is hereby granted/
		);
		assert.doesNotMatch( notices.licenceTexts.MIT, /Copyright \(c\)/ );
	} );
} );

test( 'the same build gives the same notice data, byte for byte', async () => {
	await withFixtureCalendar( async ( { calendar, outDir } ) => {
		const run = () =>
			calendarNotices( {
				stats: statsOf( calendar ),
				context: calendar,
				outDir,
				calendarRoot: calendar,
			} );
		assert.equal(
			JSON.stringify( await run() ),
			JSON.stringify( await run() )
		);
	} );
} );

test( 'a module with no name stops the build', async () => {
	await withFixtureCalendar( async ( { calendar, outDir } ) => {
		const stats = statsOf( calendar );
		stats.chunks[ 0 ].modules.push( { type: 'javascript/auto' } );
		await assert.rejects(
			calendarNotices( {
				stats,
				context: calendar,
				outDir,
				calendarRoot: calendar,
			} ),
			/A module of type javascript\/auto has no name, so no notice can be found for it/
		);
	} );
} );

test( 'a script the build emits with no source stops the build', async () => {
	await withFixtureCalendar( async ( { calendar, outDir } ) => {
		const stats = statsOf( calendar );
		stats.assets.push( { name: 'loose.js', info: {} } );
		writeFiles( outDir, { 'loose.js': 'loose();\n' } );
		await assert.rejects(
			calendarNotices( {
				stats,
				context: calendar,
				outDir,
				calendarRoot: calendar,
			} ),
			/loose\.js names no source in the calendar build, so it has no notice/
		);
	} );
} );
