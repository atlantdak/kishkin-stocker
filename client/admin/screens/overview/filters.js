/**
 * Overview filters (design v2 §3.1): Period and Material live in the URL query, drive the Movement zone and carry
 * over to Stock history, whose query uses the same `period` keys and `item_id`.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

export const DEFAULT_PERIOD = '30';

const DAYS = { today: 1, 7: 7, 30: 30, 90: 90 };

const ID = /^[1-9]\d*$/;

/**
 * The Period options, in menu order.
 *
 * @return {Array<{value: string, label: string}>} Options.
 */
export function periodOptions() {
	return [
		{ value: 'today', label: __( 'Today', 'kishkin-stocker' ) },
		{ value: '7', label: __( 'Last 7 days', 'kishkin-stocker' ) },
		{ value: '30', label: __( 'Last 30 days', 'kishkin-stocker' ) },
		{ value: '90', label: __( 'Last 90 days', 'kishkin-stocker' ) },
	];
}

/**
 * Reads the filters from the URL query; unknown values fall back to Last 30 days and All materials.
 *
 * @param {Object} query URL query.
 * @return {{period: string, material: number|null, days: number}} Filters.
 */
export function filtersFromQuery( query = {} ) {
	const period = Object.hasOwn( DAYS, query.period ?? '' )
		? query.period
		: DEFAULT_PERIOD;
	const material = ID.test( query.material ?? '' )
		? Number( query.material )
		: null;

	return { period, material, days: DAYS[ period ] };
}

/**
 * The Overview URL query for a filter state; defaults are left out so the plain URL stays plain.
 *
 * @param {Object}      filters          Filters.
 * @param {string}      filters.period   Period key.
 * @param {number|null} filters.material Stock item id.
 * @return {Object} Query.
 */
export function queryFromFilters( { period, material } ) {
	const query = {};
	if ( period && DEFAULT_PERIOD !== period ) {
		query.period = period;
	}
	if ( material ) {
		query.material = String( material );
	}
	return query;
}

/**
 * Stock history's URL query for the same filters ("Open stock history ›").
 *
 * @param {Object}      filters          Filters.
 * @param {string}      filters.period   Period key.
 * @param {number|null} filters.material Stock item id.
 * @return {Object} Query.
 */
export function historyQuery( { period, material } ) {
	const query = { period };
	if ( material ) {
		query.item_id = String( material );
	}
	return query;
}

/**
 * Turns `stats/movement` buckets into chart buckets: counts for All materials, quantities and the level line for
 * one material.
 *
 * @param {Object}  data   `stats/movement` response.
 * @param {boolean} single Whether one material is selected.
 * @param {string}  locale BCP 47 locale for labels.
 * @return {Array} `{ key, label, in, out, level? }`.
 */
export function chartBuckets( data, single, locale ) {
	if ( ! data?.buckets ) {
		return [];
	}
	const format = new Intl.DateTimeFormat(
		locale,
		'month' === data.bucket
			? { month: 'short', year: 'numeric', timeZone: 'UTC' }
			: { month: 'short', day: 'numeric', timeZone: 'UTC' }
	);

	return data.buckets.map( ( bucket ) => {
		const row = {
			key: bucket.start,
			label: format.format( new Date( `${ bucket.start }T00:00:00Z` ) ),
			in: single ? bucket.in : bucket.in_count,
			out: single ? bucket.out : bucket.out_count,
		};
		if ( single && undefined !== bucket.level ) {
			row.level = bucket.level;
		}
		return row;
	} );
}
