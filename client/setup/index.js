/**
 * Setup wizard bundle entry point: mounts the wizard into the full-screen page `SetupPage` prints.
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
import '../product-panel/product-panel.css';
import './setup.css';
import Wizard from './wizard';

const boot = window.stockerSetup;
const node = document.getElementById( 'stocker-setup-root' );

if ( boot && node ) {
	createRoot( node ).render( <Wizard boot={ boot } /> );
}
