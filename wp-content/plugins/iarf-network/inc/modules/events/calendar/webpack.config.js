const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const { CalendarNoticesPlugin } = require( './webpack-notices.cjs' );

// Keep entry manifests stable; lazy modules must not reuse stale browser assets.
module.exports = {
	...defaultConfig,
	output: {
		...defaultConfig.output,
		chunkFilename: '[name].[contenthash:8].js',
	},
	// Every build writes the notice data for its files beside them (see webpack-notices.cjs).
	plugins: [
		...( defaultConfig.plugins ?? [] ),
		new CalendarNoticesPlugin(),
	],
};
