/**
 * Product panel bundle entry point: mounts the requirement editor into the containers Task 20's PHP
 * prints on the WooCommerce product edit screen (simple product, variable parent, and each variation).
 */

/**
 * WordPress dependencies
 */
import { createRoot } from '@wordpress/element';

/**
 * Internal dependencies
 */
import '../shared/tokens.css';
import '../shared/fields.css';
import './product-panel.css';
import ProductPanel from './product-panel';
import VariationPanel from './variation-panel';

const globals = window.stockerProductPanel ?? null;
const roots = new Map();

function readConfig( node ) {
	try {
		return JSON.parse( node.dataset.config ?? '' );
	} catch {
		return null;
	}
}

function mount( node ) {
	const config = readConfig( node );

	if ( ! globals || ! config || roots.has( node ) ) {
		return;
	}

	const root = createRoot( node );
	roots.set( node, root );

	if ( 'variation' === node.dataset.stockerPanel ) {
		root.render(
			<VariationPanel
				container={
					node.closest( '.woocommerce_variation' ) ??
					node.parentElement
				}
				config={ config }
				globals={ globals }
			/>
		);
		return;
	}

	root.render(
		<ProductPanel
			config={ config }
			globals={ globals }
			isVariable={
				'variable' === document.getElementById( 'product-type' )?.value
			}
		/>
	);
}

function scan() {
	document.querySelectorAll( '[data-stocker-panel]' ).forEach( mount );
	roots.forEach( ( root, node ) => {
		if ( ! document.contains( node ) ) {
			root.unmount();
			roots.delete( node );
		}
	} );
}

scan();

// WooCommerce loads variation panels over AJAX and replaces them on save or pagination; observe instead of jQuery events.
const variations = document.getElementById( 'variable_product_options' );
if ( variations ) {
	const observer = new window.MutationObserver( scan );
	observer.observe( variations, { childList: true, subtree: true } );
}
