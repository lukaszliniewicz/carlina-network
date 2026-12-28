const wpConfig = require( '@wordpress/scripts/config/eslint.config.cjs' );

module.exports = [
	...wpConfig,
	{
		files: [ '**/*.js' ],
		languageOptions: {
			globals: {
				confirm: 'readonly',
				location: 'readonly',
				tinymce: 'readonly',
			},
		},
		rules: {
			'@wordpress/no-unused-vars-before-return': 'off',
			camelcase: 'off',
			'no-alert': 'off',
			'no-console': [ 'error', { allow: [ 'warn', 'error' ] } ],
		},
	},
];
