// Loads the calendar's browser modules in Node for behaviour tests. It provides a jsdom window as
// the globals the modules expect, and import hooks that resolve extensionless relative imports and
// stand in for stylesheets and the Splide slider.
import fs from 'node:fs';
import { registerHooks } from 'node:module';
// jsdom is locked as a dependency of @wordpress/scripts. It is not declared here, because declaring it
// would change the lockfile, which needs an install this check does not run.
// eslint-disable-next-line import/no-extraneous-dependencies
import { JSDOM } from 'jsdom';

const dom = new JSDOM( '<!doctype html><html><body></body></html>', {
	url: 'https://calendar.test/',
} );

// The untranslated catalogue of WordPress's wp.i18n: it returns the source text.
const i18n = {
	__: ( text ) => text,
	_x: ( text ) => text,
	_n: ( single, plural, count ) =>
		Number( count ) === 1 ? single : plural,
	_nx: ( single, plural, count ) =>
		Number( count ) === 1 ? single : plural,
	sprintf: ( format, ...args ) => {
		let next = 0;
		return String( format ).replace(
			/%(\d+\$)?([sd])/g,
			( match, position ) =>
				String(
					position
						? args[ Number.parseInt( position, 10 ) - 1 ]
						: args[ next++ ]
				)
		);
	},
};

globalThis.window = dom.window;
window.wp = { i18n };
globalThis.document = dom.window.document;
globalThis.DOMParser = dom.window.DOMParser;
globalThis.HTMLElement = dom.window.HTMLElement;
globalThis.Element = dom.window.Element;
globalThis.Node = dom.window.Node;

registerHooks( {
	resolve( specifier, context, nextResolve ) {
		if (
			/\.s?css$/.test( specifier ) ||
			specifier.startsWith( '@splidejs/' )
		) {
			return { url: `stub:${ specifier }`, shortCircuit: true };
		}
		if (
			( specifier.startsWith( './' ) || specifier.startsWith( '../' ) ) &&
			! /\.[cm]?js$/.test( specifier )
		) {
			// The app's shared helpers are TypeScript, the calendar's own modules are not.
			const typed = new URL( `${ specifier }.ts`, context.parentURL );
			return nextResolve(
				`${ specifier }${ fs.existsSync( typed ) ? '.ts' : '.js' }`,
				context
			);
		}
		return nextResolve( specifier, context );
	},
	load( url, context, nextLoad ) {
		if ( url.startsWith( 'stub:' ) ) {
			return {
				format: 'module',
				source: `
					// Splide stand-in: slides are added to the list as Splide adds them (an array
					// adds each entry, a string adds its first element), and tests fire events.
					const instances = globalThis.splideStubs ??= [];
					export default class Splide {
						constructor( root ) {
							this.root = root;
							this.index = 0;
							this.length = 0;
							this.listeners = {};
							instances.push( this );
						}
						list() {
							return this.root?.querySelector( '.splide__list' ) ?? null;
						}
						on( name, handler ) {
							( this.listeners[ name ] ??= [] ).push( handler );
							return this;
						}
						off() { return this; }
						emit( name, ...args ) {
							( this.listeners[ name ] ?? [] ).forEach( ( handler ) => handler( ...args ) );
							return this;
						}
						mount() {
							this.length = this.list()?.children.length ?? 0;
							return this;
						}
						add( slides ) {
							const list = this.list();
							for ( const slide of Array.isArray( slides ) ? slides : [ slides ] ) {
								const holder = document.createElement( 'div' );
								holder.innerHTML = slide;
								if ( list && holder.firstElementChild ) {
									list.append( holder.firstElementChild );
								}
							}
							this.length = this.list()?.children.length ?? 0;
							return this;
						}
						destroy() { return this; }
						go() { return this; }
						refresh() { return this; }
						sync() { return this; }
					}
				`,
				shortCircuit: true,
			};
		}
		if ( url.includes( '/src/js/' ) && url.endsWith( '.js' ) ) {
			return {
				format: 'module',
				source: fs.readFileSync( new URL( url ), 'utf8' ),
				shortCircuit: true,
			};
		}
		return nextLoad( url, context );
	},
} );

export { dom };
