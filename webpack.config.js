/**
 * External dependencies
 */
const DependencyExtractionWebpackPlugin = require( '@wordpress/dependency-extraction-webpack-plugin' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

module.exports = {
	...defaultConfig,
	entry: {
		'admin-api': './client/admin-api/index.js',
		// Not `admin`: WP-CLI make-json (used for translate.wordpress.org language packs) strips `/.min.js$/` with
		// unescaped dots, so `build/admin.js` would become `build/a.js` and its JSON catalog would never load.
		app: './client/admin/index.js',
		ui: './client/ui/index.js',
		'product-panel': './client/product-panel/index.js',
		'product-list': './client/product-list/index.js',
		setup: './client/setup/index.js',
	},
	plugins: [
		// The default DependencyExtractionWebpackPlugin instance externalizes every `@wordpress/*` request,
		// including package stylesheet imports (e.g. `@wordpress/dataviews/build-style/style.css`), as a
		// script handle dependency (`wp-dataviews/build-style/style.css`) that WordPress never registers —
		// which makes `wp_enqueue_script()` refuse the whole bundle. Replace it with one whose
		// `requestToExternal` opts `.css` requests out of externalization so they are bundled into
		// app.css / app-rtl.css (or ui.css / ui-rtl.css) instead. It also maps the UI kit specifier
		// `@stocker/ui` to the `window.stocker.ui` global published by the `ui` entry and to the script
		// handle `stocker-ui`, so a bundle importing the kit gets that handle as a dependency in its
		// `.asset.php`. Everything else falls back to the default behaviour.
		...defaultConfig.plugins.filter(
			( plugin ) =>
				'DependencyExtractionWebpackPlugin' !== plugin.constructor.name
		),
		new DependencyExtractionWebpackPlugin( {
			requestToExternal( request ) {
				if ( '@stocker/ui' === request ) {
					return [ 'stocker', 'ui' ];
				}

				return request.endsWith( '.css' ) ? false : undefined;
			},
			requestToHandle( request ) {
				return '@stocker/ui' === request ? 'stocker-ui' : undefined;
			},
		} ),
	],
	module: {
		...defaultConfig.module,
		rules: [
			...defaultConfig.module.rules,
			// `@wordpress/dataviews` (like many packages) declares `"sideEffects": false` in its package.json.
			// Once the plugin change above stops externalizing its stylesheet, production tree-shaking would
			// still drop the plain `import '…/style.css'` as "unused" on that claim alone. A `.css` import's
			// only purpose is its side effect, so mark every CSS module as side-effectful, overriding any
			// package's `sideEffects: false`.
			{ test: /\.css$/, sideEffects: true },
		],
	},
	optimization: {
		...defaultConfig.optimization,
		splitChunks: {
			...defaultConfig.optimization.splitChunks,
			cacheGroups: {
				...defaultConfig.optimization.splitChunks.cacheGroups,
				// The default `style` cache group force-splits any module literally named `style.css` (or
				// `.scss`/`.pcss`) into its own `style-<entry>.css` chunk — a convention for block.json's
				// separate front-end `style.css`, which this plugin (no blocks) never enqueues. It otherwise
				// catches `@wordpress/dataviews/build-style/style.css` by filename coincidence and strands it
				// in a chunk `AdminAssets` never registers, so the CSS is built but never loaded.
				style: false,
			},
		},
	},
};
