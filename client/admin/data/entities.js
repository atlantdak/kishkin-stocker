/**
 * `core-data` entity config for the Stocker REST resources.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

export const KIND = 'stocker';

const BASE = '/stocker/v1';

export const entities = [
	{
		kind: KIND,
		name: 'item',
		baseURL: `${ BASE }/items`,
		baseURLParams: {},
		key: 'id',
		plural: 'items',
		label: __( 'Material', 'kishkin-stocker' ),
		supportsPagination: true,
	},
	{
		kind: KIND,
		name: 'movement',
		baseURL: `${ BASE }/movements`,
		baseURLParams: {},
		key: 'id',
		plural: 'movements',
		label: __( 'Stock change', 'kishkin-stocker' ),
		supportsPagination: true,
	},
	{
		kind: KIND,
		name: 'product',
		baseURL: `${ BASE }/products`,
		baseURLParams: {},
		key: 'id',
		plural: 'products',
		label: __( 'Product', 'kishkin-stocker' ),
		supportsPagination: true,
	},
	{
		kind: KIND,
		name: 'settings',
		baseURL: `${ BASE }/settings`,
		baseURLParams: {},
		label: __( 'Stocker settings', 'kishkin-stocker' ),
		supportsPagination: false,
	},
	{
		kind: KIND,
		name: 'stats',
		baseURL: `${ BASE }/stats`,
		baseURLParams: {},
		label: __( 'Stock overview', 'kishkin-stocker' ),
		supportsPagination: false,
	},
	{
		kind: KIND,
		name: 'stats-items',
		baseURL: `${ BASE }/stats/items`,
		baseURLParams: {},
		label: __( 'Material counts', 'kishkin-stocker' ),
		supportsPagination: false,
	},
];
