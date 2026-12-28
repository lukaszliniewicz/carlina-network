/**
 * WordPress gettext bridge.
 *
 * The build declares wp-i18n as a dependency, so every call delegates to the
 * host's registered Jed catalogue at call time instead of at module load.
 * `host` is an internal lookup, not a translation helper.
 */
/* eslint-disable @wordpress/i18n-text-domain, @wordpress/i18n-no-variables --
   This module only forwards already-literal calls to the host wp.i18n singleton. */
const host = () => window.wp.i18n;

export const __ = ( text, domain ) => host().__( text, domain );
export const _n = ( single, plural, number, domain ) =>
	host()._n( single, plural, number, domain );
export const _x = ( text, context, domain ) =>
	host()._x( text, context, domain );
export const _nx = ( single, plural, number, context, domain ) =>
	host()._nx( single, plural, number, context, domain );
export const sprintf = ( format, ...args ) => host().sprintf( format, ...args );
