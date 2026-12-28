// The notice data of the calendar build, written beside its files as third-party.json. For each
// file the build makes, it names the packages in it with their licence facts, and it gives a
// checksum of every file. The packaging step reads it (frontend/scripts/third-party-notices.mjs),
// so the calendar's node_modules are needed to build the calendar, not to pack the plugin.
const crypto = require( 'node:crypto' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { pathToFileURL } = require( 'node:url' );

// The name that CALENDAR_NOTICES_FILE has in frontend/scripts/third-party-notices.mjs.
const NOTICES_FILE = 'third-party.json';
// The packaging step's reader of package facts, so that both sides describe a package alike.
const FRONTEND_NOTICES = path.resolve(
	__dirname,
	'../../../../../../../frontend/scripts/third-party-notices.mjs'
);
// The frontend's source is first-party too: the calendar build bundles some of it (shared utilities).
const FRONTEND_SOURCE = path.resolve(
	__dirname,
	'../../../../../../../frontend/src'
);
const RUNTIME = '\0webpack/runtime';
const STYLESHEET = /\.(?:s[ac]ss|css|less)$/;
const SHIPPED_FILE =
	/\.(?:m?js|css|woff2?|ttf|otf|eot|svg|png|jpe?g|gif|webp|ico)$/i;
const RIGHT_TO_LEFT = /-rtl\.css$/;

function compare( a, b ) {
	if ( a === b ) {
		return 0;
	}
	return a < b ? -1 : 1;
}

// The file that a module identifier names, or null for an external that WordPress provides.
function resourceOf( identifier, context ) {
	if ( ! identifier ) {
		return null;
	}
	if ( identifier.startsWith( 'external ' ) ) {
		return null;
	}
	if ( identifier.startsWith( 'webpack/runtime/' ) ) {
		return RUNTIME;
	}
	// The file comes after the loaders, and a layer such as "javascript/auto|" comes before its path.
	const resource = identifier
		.split( '!' )
		.at( -1 )
		.replace( /^[\w/.-]+\|(?=\/)/, '' )
		.replace( /\?.*$/, '' );
	return path.isAbsolute( resource )
		? resource
		: path.resolve( context, resource );
}

// The files that the modules of a chunk name. A concatenated module names the files it holds.
function moduleFiles( modules, context, files = new Set() ) {
	for ( const mod of modules ?? [] ) {
		if ( mod.modules?.length ) {
			moduleFiles( mod.modules, context, files );
			continue;
		}
		// Webpack's own runtime code has no file in the stats; it is webpack's, and it is named so.
		if ( mod.type === 'runtime modules' ) {
			files.add( RUNTIME );
			continue;
		}
		// The resource of a module is its nameForCondition; the identifier carries loaders and extra fields too.
		const identifier =
			mod.nameForCondition || mod.identifier || mod.name || '';
		if ( ! identifier ) {
			// A group the stats hide has no name of its own, so the notices of its modules cannot be found.
			throw new Error(
				`A module of type ${ mod.type } has no name, so no notice can be found for it`
			);
		}
		const file = resourceOf( identifier, context );
		if ( file ) {
			files.add( file );
		}
	}
	return files;
}

// What one build makes, and from which modules and sources: its outputs and assets, sorted by name.
function listBuild( stats, context ) {
	const outputs = [];
	const outputNames = new Set();
	for ( const chunk of stats.chunks ?? [] ) {
		if ( chunk.filteredModules ) {
			throw new Error(
				`The chunk ${ chunk.names?.join( ', ' ) ?? chunk.id } hides ${ chunk.filteredModules } module(s) from its stats, so its notices would be incomplete`
			);
		}
		const files = [ ...moduleFiles( chunk.modules, context ) ].sort(
			compare
		);
		for ( const fileName of chunk.files ?? [] ) {
			if ( typeof fileName !== 'string' ) {
				throw new Error(
					`The chunk ${ chunk.names?.join( ', ' ) ?? chunk.id } names a file that is not a name`
				);
			}
			outputNames.add( fileName );
			// A script is made from every module of its chunk, a stylesheet from its style modules, and a
			// metadata file such as .asset.php from none.
			let moduleIds = [];
			if ( /\.m?js$/.test( fileName ) ) {
				moduleIds = files;
			} else if ( /\.css$/.test( fileName ) ) {
				moduleIds = files.filter( ( file ) => STYLESHEET.test( file ) );
			}
			outputs.push( {
				fileName,
				isEntry: Boolean( chunk.entry ),
				moduleIds,
			} );
		}
	}
	const assets = ( stats.assets ?? [] )
		.filter( ( asset ) => ! outputNames.has( asset.name ) )
		.map( ( asset ) => {
			const source = asset.info?.sourceFilename;
			return {
				fileName: asset.name,
				originalFileNames: source
					? [ path.resolve( context, source ) ]
					: [],
			};
		} );
	const byName = ( a, b ) => compare( a.fileName, b.fileName );
	return { outputs: outputs.sort( byName ), assets: assets.sort( byName ) };
}

// The package folder that a module file belongs to, or null for the calendar's own code.
function packageOf( file, calendarRoot ) {
	if ( file === RUNTIME ) {
		return path.dirname(
			require.resolve( 'webpack/package.json', {
				paths: [ calendarRoot ],
			} )
		);
	}
	// The innermost node_modules folder names the package, which is scoped when its name starts with @.
	const marker = `${ path.sep }node_modules${ path.sep }`;
	const at = file.lastIndexOf( marker );
	if ( at !== -1 ) {
		const names = file.slice( at + marker.length ).split( path.sep );
		const size = names[ 0 ].startsWith( '@' ) ? 2 : 1;
		const directory =
			file.slice( 0, at + marker.length ) +
			names.slice( 0, size ).join( path.sep );
		if ( fs.existsSync( path.join( directory, 'package.json' ) ) ) {
			return directory;
		}
		throw new Error(
			`${ file } has no notice: its package folder has no package.json`
		);
	}
	if (
		file.startsWith( calendarRoot + path.sep ) ||
		file.startsWith( FRONTEND_SOURCE + path.sep )
	) {
		return null;
	}
	throw new Error(
		`${ file } has no notice: it is neither in a package folder nor in the calendar or the frontend's source`
	);
}

function sha256Of( file ) {
	return crypto
		.createHash( 'sha256' )
		.update( fs.readFileSync( file ) )
		.digest( 'hex' );
}

// The notice data of one build. A stylesheet made from another (-rtl.css) takes the packages of
// the stylesheet it comes from. A script or stylesheet that names no source stops the build.
async function calendarNotices( { stats, context, outDir, calendarRoot } ) {
	const { readPackageFacts } = await import(
		pathToFileURL( FRONTEND_NOTICES ).href
	);
	const build = listBuild( stats, context );
	const outputs = new Map(
		build.outputs.map( ( output ) => [ output.fileName, output ] )
	);
	const packagesIn = new Map();
	const add = ( directory, fileName ) => {
		if ( ! packagesIn.has( directory ) ) {
			packagesIn.set( directory, new Set() );
		}
		packagesIn.get( directory ).add( fileName );
	};
	const ownersOf = ( files ) =>
		files
			.map( ( file ) => packageOf( file, calendarRoot ) )
			.filter( Boolean );

	for ( const output of build.outputs ) {
		for ( const directory of ownersOf( output.moduleIds ) ) {
			add( directory, output.fileName );
		}
	}
	const rightToLeft = [];
	for ( const asset of build.assets ) {
		if ( RIGHT_TO_LEFT.test( asset.fileName ) ) {
			rightToLeft.push( asset );
			continue;
		}
		if (
			SHIPPED_FILE.test( asset.fileName ) &&
			asset.originalFileNames.length === 0
		) {
			throw new Error(
				`${ asset.fileName } names no source in the calendar build, so it has no notice`
			);
		}
		for ( const directory of ownersOf( asset.originalFileNames ) ) {
			add( directory, asset.fileName );
		}
	}
	for ( const asset of rightToLeft ) {
		const base = asset.fileName.replace( RIGHT_TO_LEFT, '.css' );
		if ( ! outputs.has( base ) ) {
			throw new Error(
				`${ asset.fileName } is made from ${ base }, which the calendar build does not make`
			);
		}
		for ( const names of packagesIn.values() ) {
			if ( names.has( base ) ) {
				names.add( asset.fileName );
			}
		}
	}

	const entries = [ ...packagesIn ]
		.map( ( [ directory, names ] ) => ( {
			facts: readPackageFacts( directory ),
			names: [ ...names ].sort( compare ),
		} ) )
		.sort(
			( a, b ) =>
				compare( a.facts.name, b.facts.name ) ||
				compare( a.facts.version, b.facts.version )
		);
	const licenceTexts = new Map();
	const packages = entries.map( ( { facts, names } ) => {
		for ( const text of facts.texts ) {
			if ( ! licenceTexts.has( text.family ) ) {
				licenceTexts.set( text.family, text.text );
			}
		}
		return {
			name: facts.name,
			version: facts.version,
			expression: facts.expression,
			author: facts.author,
			copyright: facts.copyright,
			families: [
				...new Set( facts.texts.map( ( text ) => text.family ) ),
			].sort( compare ),
			notices: facts.notices,
			in: names,
		};
	} );

	const emitted = [
		...outputs.keys(),
		...build.assets.map( ( asset ) => asset.fileName ),
	].sort( compare );
	return {
		schema: 1,
		files: emitted.map( ( name ) => ( {
			name,
			sha256: sha256Of( path.join( outDir, name ) ),
		} ) ),
		packages,
		licenceTexts: Object.fromEntries(
			[ ...licenceTexts ].sort( ( [ a ], [ b ] ) => compare( a, b ) )
		),
	};
}

// Writes the notice data once the build has emitted its files, unless the build has errors.
class CalendarNoticesPlugin {
	apply( compiler ) {
		compiler.hooks.afterEmit.tapPromise(
			'IarfCalendarNotices',
			async ( compilation ) => {
				if ( compilation.errors.length ) {
					return;
				}
				// The resolved folder: the raw options may leave output.path to the wp-scripts defaults.
				const outDir = compilation.outputOptions.path;
				// Assets come from the compilation, which lists every file the build emits. Modules come from
				// the stats, with none hidden or grouped: a module left out would be a gap in the notices.
				const { chunks } = compilation.getStats().toJson( {
					all: false,
					chunks: true,
					chunkModules: true,
					nestedModules: true,
					dependentModules: true,
					orphanModules: true,
					cachedModules: true,
					runtimeModules: true,
					excludeModules: [],
					modulesSpace: Infinity,
					groupModulesByAttributes: false,
					groupModulesByCacheStatus: false,
					groupModulesByExtension: false,
					groupModulesByLayer: false,
					groupModulesByPath: false,
					groupModulesByType: false,
				} );
				const assets = compilation
					.getAssets()
					.map( ( { name, info } ) => ( { name, info } ) );
				const notices = await calendarNotices( {
					stats: { chunks, assets },
					context: compiler.options.context ?? process.cwd(),
					outDir,
					calendarRoot: __dirname,
				} );
				fs.writeFileSync(
					path.join( outDir, NOTICES_FILE ),
					`${ JSON.stringify( notices, null, 2 ) }\n`
				);
			}
		);
	}
}

module.exports = {
	CalendarNoticesPlugin,
	FRONTEND_SOURCE,
	NOTICES_FILE,
	RUNTIME,
	calendarNotices,
	listBuild,
	packageOf,
	resourceOf,
};
