/**
 * History list-state helpers: DataViews `view` <-> URL query <-> REST query for `GET /movements`.
 */

/**
 * External dependencies
 */
import { reasonLabels } from '@stocker/ui';

const PERIODS = { today: 0, 7: 7, 30: 30, 90: 90 };

const DAY = /^\d{4}-\d{2}-\d{2}$/;
const ID = /^[1-9]\d*$/;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

// Design v2 §3.4: When, Material (the primary column), Change, Stock after, Reason, Order, By.
export const HISTORY_COLUMNS = [
	'created_at',
	'item_name',
	'delta',
	'stock_after',
	'reason',
	'order_id',
	'user_name',
];

/**
 * Whether a string is a real calendar day, not just digit-shaped. `Date`'s ISO string grammar accepts
 * out-of-range components like `2026-02-30` and silently rolls them into the next month, so the shape
 * regex alone isn't enough: this also re-formats the parsed local date and requires an exact round trip.
 *
 * @param {string} candidate Candidate day, expected `YYYY-MM-DD`.
 * @return {boolean} Whether `candidate` is a real, unambiguous calendar day.
 */
export function isCalendarDay( candidate ) {
	if ( ! DAY.test( candidate ?? '' ) ) {
		return false;
	}

	const date = new Date( `${ candidate }T00:00:00` );

	if ( Number.isNaN( date.getTime() ) ) {
		return false;
	}

	const year = String( date.getFullYear() ).padStart( 4, '0' );
	const month = String( date.getMonth() + 1 ).padStart( 2, '0' );
	const day = String( date.getDate() ).padStart( 2, '0' );

	return `${ year }-${ month }-${ day }` === candidate;
}

/**
 * Builds a DataViews `view` from the History screen's URL query.
 *
 * Always the table layout: on phones `ListTable` keeps Material and Change and moves the rest into each row's
 * expand panel.
 *
 * @param {Object} query Parsed URL query (`item_id, product_id, reason, user_id, order_id, batch_id, period,
 *                       date_from, date_to, paged`).
 * @return {Object} A DataViews `view`.
 */
export function historyViewFromQuery( query ) {
	const filters = [];
	const from = isCalendarDay( query.date_from ) ? query.date_from : null;
	const to = isCalendarDay( query.date_to ) ? query.date_to : null;

	// `material` is the link form used by the material screen's History card (design v2 §3.3).
	const itemId = query.item_id ?? query.material ?? '';
	if ( ID.test( itemId ) ) {
		filters.push( {
			field: 'item_id',
			operator: 'is',
			value: Number( itemId ),
		} );
	}
	if ( ID.test( query.product_id ?? '' ) ) {
		filters.push( {
			field: 'product_id',
			operator: 'is',
			value: Number( query.product_id ),
		} );
	}
	// Read off the labels the `reason` field itself offers, so the allow-list cannot drift from them.
	if ( Object.keys( reasonLabels() ).includes( query.reason ) ) {
		filters.push( {
			field: 'reason',
			operator: 'is',
			value: query.reason,
		} );
	}
	if ( Object.hasOwn( PERIODS, query.period ?? '' ) ) {
		filters.push( {
			field: 'created_at',
			operator: 'inThePast',
			value: { value: PERIODS[ query.period ], unit: 'days' },
		} );
	} else if ( from && to ) {
		filters.push( {
			field: 'created_at',
			operator: 'between',
			value: [ from, to ],
		} );
	} else if ( from ) {
		filters.push( {
			field: 'created_at',
			operator: 'afterInc',
			value: from,
		} );
	} else if ( to ) {
		filters.push( {
			field: 'created_at',
			operator: 'beforeInc',
			value: to,
		} );
	}
	if ( ID.test( query.user_id ?? '' ) ) {
		filters.push( {
			field: 'user_id',
			operator: 'is',
			value: Number( query.user_id ),
		} );
	}
	if ( ID.test( query.order_id ?? '' ) ) {
		filters.push( {
			field: 'order_id',
			operator: 'is',
			value: Number( query.order_id ),
		} );
	}
	// A production batch: every movement it wrote (the Production screen's history links here).
	if ( UUID.test( query.batch_id ?? '' ) ) {
		filters.push( {
			field: 'batch_id',
			operator: 'is',
			value: query.batch_id,
		} );
	}

	return {
		type: 'table',
		search: '',
		page: Math.max( 1, parseInt( query.paged, 10 ) || 1 ),
		perPage: 20,
		filters,
		fields: HISTORY_COLUMNS,
		layout: {},
	};
}

function dateFilter( view ) {
	return view.filters?.find( ( entry ) => 'created_at' === entry.field );
}

// The preset key of an `inThePast` filter (`today`, `7`, `30`, `90`), or undefined.
function periodKey( filter ) {
	if ( 'inThePast' !== filter?.operator ) {
		return undefined;
	}
	const days = Number( filter.value?.value );

	return Object.keys( PERIODS ).find( ( key ) => PERIODS[ key ] === days );
}

function dates( view ) {
	const filter = dateFilter( view );

	if ( ! filter || 'inThePast' === filter.operator ) {
		return { from: undefined, to: undefined };
	}
	if ( 'between' === filter.operator && Array.isArray( filter.value ) ) {
		return {
			from: filter.value[ 0 ] || undefined,
			to: filter.value[ 1 ] || undefined,
		};
	}

	return 'afterInc' === filter.operator
		? { from: filter.value || undefined, to: undefined }
		: { from: undefined, to: filter.value || undefined };
}

function value( view, field ) {
	return view.filters?.find( ( entry ) => entry.field === field )?.value;
}

function id( view, field, cast ) {
	const entry = value( view, field );

	return entry ? cast( entry ) : undefined;
}

const compact = ( object ) =>
	Object.fromEntries(
		Object.entries( object ).filter(
			( [ , entry ] ) =>
				undefined !== entry && null !== entry && '' !== entry
		)
	);

/**
 * Builds the History screen's URL query (list state args, replaceState) from its `view`.
 *
 * @param {Object} view A DataViews `view`.
 * @return {Object} `{ item_id, product_id, reason, period, date_from, date_to, user_id, order_id, batch_id, paged }`, set keys.
 */
export function queryFromHistoryView( view ) {
	const { from, to } = dates( view );
	const period = periodKey( dateFilter( view ) );

	return compact( {
		item_id: id( view, 'item_id', String ),
		product_id: id( view, 'product_id', String ),
		reason: value( view, 'reason' ),
		period: period ?? ( from || to ? 'custom' : undefined ),
		date_from: from,
		date_to: to,
		user_id: id( view, 'user_id', String ),
		order_id: id( view, 'order_id', String ),
		batch_id: value( view, 'batch_id' ),
		paged: view.page > 1 ? String( view.page ) : undefined,
	} );
}

/**
 * Builds the `GET /movements` REST query args from a `view`. Dates go as calendar days (`day_from`, `day_to`) or a
 * day count (`days`); the server turns them into boundaries in the site timezone, not the browser's.
 *
 * @param {Object} view A DataViews `view`.
 * @return {Object} `{ page, per_page, item_id, product_id, reason, user_id, order_id, batch_id, days, day_from,
 *                  day_to }`, set keys.
 */
export function restQueryFromHistoryView( view ) {
	const period = periodKey( dateFilter( view ) );
	const { from, to } = undefined === period ? dates( view ) : {};

	return compact( {
		page: view.page,
		per_page: view.perPage,
		item_id: id( view, 'item_id', Number ),
		product_id: id( view, 'product_id', Number ),
		reason: value( view, 'reason' ),
		user_id: id( view, 'user_id', Number ),
		order_id: id( view, 'order_id', Number ),
		batch_id: value( view, 'batch_id' ),
		// "Last 7 days" is today and the 6 days before it; "Today" is one day.
		days:
			undefined === period ? undefined : Math.max( 1, PERIODS[ period ] ),
		day_from: isCalendarDay( from ) ? from : undefined,
		day_to: isCalendarDay( to ) ? to : undefined,
	} );
}
