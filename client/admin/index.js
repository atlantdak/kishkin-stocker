/**
 * WordPress dependencies
 */
import { store as coreStore } from '@wordpress/core-data';
import { dispatch } from '@wordpress/data';
import { createRoot } from '@wordpress/element';

/**
 * Internal dependencies
 */
import './app.css';
import './components/adjust-stock/adjust-stock.css';
import './screens/item/item.css';
import './screens/overview/overview.css';
import './screens/add-ons/addons.css';
import './screens/settings/settings.css';
import App from './app';
import { readBoot } from './boot';
import { entities } from './data/entities';

const container = document.getElementById( 'stocker-root' );

if ( container ) {
	dispatch( coreStore ).addEntities( entities );
	createRoot( container ).render(
		<App boot={ readBoot( window.stockerBoot ) } />
	);
}
