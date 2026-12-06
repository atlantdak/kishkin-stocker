/**
 * REST calls of the setup wizard.
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

const BASE = '/stocker/v1';

/**
 * Saves the wizard's status and/or step.
 *
 * @param {Object} patch `{ status?, step? }`.
 * @return {Promise<Object>} The setup payload.
 */
export function saveSetup( patch ) {
	return apiFetch( { path: `${ BASE }/setup`, method: 'POST', data: patch } );
}

/**
 * Creates a component.
 *
 * @param {Object} item `{ name, unit, stock }`.
 * @return {Promise<Object>} The created item.
 */
export function createItem( item ) {
	return apiFetch( { path: `${ BASE }/items`, method: 'POST', data: item } );
}

/**
 * The active materials, name order, for the recipe table.
 *
 * @return {Promise<Array>} Items.
 */
export function listMaterials() {
	return apiFetch( {
		path: addQueryArgs( `${ BASE }/items`, {
			type: 'material',
			status: 'active',
			per_page: 100,
			orderby: 'name',
			order: 'asc',
		} ),
	} );
}

/**
 * Finds products by name, any status.
 *
 * @param {string} search Typed text.
 * @return {Promise<Array>} WooCommerce product rows.
 */
export function searchProducts( search ) {
	return apiFetch( {
		path: addQueryArgs( '/wc/v3/products', {
			search,
			per_page: 20,
			status: 'any',
			orderby: 'title',
			order: 'asc',
		} ),
	} );
}

/**
 * Creates a draft product to hang the first recipe on.
 *
 * @param {string} name Product name.
 * @return {Promise<Object>} The product.
 */
export function createSampleProduct( name ) {
	return apiFetch( {
		path: '/wc/v3/products',
		method: 'POST',
		data: { name, type: 'simple', status: 'draft', regular_price: '10' },
	} );
}

/**
 * A product's stored recipe.
 *
 * @param {number} id Product ID.
 * @return {Promise<Object>} `{ lines, stock_mode, ... }`.
 */
export function readRecipe( id ) {
	return apiFetch( { path: `${ BASE }/products/${ id }/requirements` } );
}

/**
 * Saves a product's recipe, and the counting mode when given. A variable product takes one mode for all its
 * variations (`product_mode`); the server refuses `stock_mode` on a variable parent.
 *
 * @param {number}      id        Product ID.
 * @param {Array}       lines     `[ { item_id, quantity } ]`.
 * @param {string|null} stockMode `off`, `items`, `ready_and_items` or null to keep it.
 * @param {boolean}     variable  Whether the product is a variable parent.
 * @return {Promise<Object>} The saved recipe.
 */
export function saveRecipe( id, lines, stockMode = null, variable = false ) {
	const data = { lines };

	if ( stockMode ) {
		data[ variable ? 'product_mode' : 'stock_mode' ] = stockMode;
	}

	return apiFetch( {
		path: `${ BASE }/products/${ id }/requirements`,
		method: 'PUT',
		data,
	} );
}
