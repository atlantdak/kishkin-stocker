/**
 * Products list script: opens "Apply recipe from…" for the bulk action Stocker adds to the list.
 */

/**
 * WordPress dependencies
 */
import { createRoot } from '@wordpress/element';

/**
 * Internal dependencies
 */
import '../shared/tokens.css';
import './product-list.css';
import ApplyRecipe from './apply-recipe';
import hookBulkAction from './bulk-action';

const action = window.stockerProductList?.action;

if ( action ) {
	hookBulkAction( {
		action,
		open( ids ) {
			const node = document.createElement( 'div' );
			document.body.appendChild( node );
			const root = createRoot( node );
			const close = ( applied ) => {
				root.unmount();
				node.remove();

				if ( applied ) {
					window.location.reload();
				}
			};

			root.render( <ApplyRecipe ids={ ids } onClose={ close } /> );
		},
	} );
}
