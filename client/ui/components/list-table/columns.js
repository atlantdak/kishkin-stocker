/**
 * Column contract shared by `ListTable` and `CardTable` (design v2 §1.7): every column may declare `minWidth`,
 * `maxWidth`, `align` (`start` | `end`) and `priority` (1-3). Numbers are right-aligned (`end`), header included;
 * priority-3 columns hide at medium widths (783-1080px) and on phones every column but the primary and one key value
 * moves into the row's expand panel.
 */

/**
 * WordPress dependencies
 */
import { useEffect, useState } from '@wordpress/element';

export const PRIMARY_MIN_WIDTH = 200;

// An undeclared column (an add-on's) would otherwise shrink to nothing: cells clip with an ellipsis, so their
// min-content width is 0.
export const DEFAULT_MIN_WIDTH = 80;

const NARROW = '(max-width: 782px)';
const MEDIUM = '(min-width: 783px) and (max-width: 1080px)';

/**
 * Width band of the viewport: `narrow` (≤ 782px, WP's mobile breakpoint), `medium` (783-1080px) or `wide`.
 *
 * @return {string} The band.
 */
function currentBand() {
	if ( window.matchMedia?.( NARROW ).matches ) {
		return 'narrow';
	}
	if ( window.matchMedia?.( MEDIUM ).matches ) {
		return 'medium';
	}
	return 'wide';
}

export function useWidthBand() {
	const [ band, setBand ] = useState( currentBand );

	useEffect( () => {
		const lists = [ NARROW, MEDIUM ]
			.map( ( query ) => window.matchMedia?.( query ) )
			.filter( Boolean );
		const onChange = () => setBand( currentBand() );
		lists.forEach( ( list ) =>
			list.addEventListener( 'change', onChange )
		);
		return () =>
			lists.forEach( ( list ) =>
				list.removeEventListener( 'change', onChange )
			);
	}, [] );

	return band;
}

function px( value ) {
	return 'number' === typeof value ? `${ value }px` : value;
}

/**
 * DataViews `layout.styles` built from the column declarations; the primary column gets the 200px floor and the
 * remaining space, every other column shrinks to its content (`width: 1%`) within its bounds.
 *
 * @param {Array}  columns   Fields or card-table columns.
 * @param {string} primaryId Id of the primary column.
 * @return {Object} Styles keyed by column id.
 */
export function columnStyles( columns = [], primaryId = '' ) {
	const styles = {};

	columns.forEach( ( column ) => {
		const style = {};
		// A primary column that caps itself below the floor (a date as History's title) keeps its own bounds.
		const capped = column.maxWidth && column.maxWidth < PRIMARY_MIN_WIDTH;
		const minWidth =
			column.id === primaryId && ! capped
				? Math.max( column.minWidth ?? 0, PRIMARY_MIN_WIDTH )
				: ( column.minWidth ??
					( column.width
						? 0
						: Math.min(
								DEFAULT_MIN_WIDTH,
								column.maxWidth ?? DEFAULT_MIN_WIDTH
							) ) );
		if ( minWidth ) {
			style.minWidth = px( minWidth );
		}
		if ( column.maxWidth && ( column.id !== primaryId || capped ) ) {
			style.maxWidth = px( column.maxWidth );
		}
		if ( column.width ) {
			style.width = px( column.width );
		} else if ( column.id !== primaryId ) {
			// Shrink to content (within min/max): the primary column takes the remaining space.
			style.width = '1%';
		}
		if ( 'end' === column.align ) {
			style.align = 'end';
		}
		if ( Object.keys( style ).length > 0 ) {
			styles[ column.id ] = style;
		}
	} );

	return styles;
}

/**
 * Ids of the visible columns that move into the expand panel at the given band.
 *
 * @param {Array}  columns   Columns, in display order.
 * @param {string} band      `narrow`, `medium` or `wide`.
 * @param {string} primaryId Id of the primary column (never hidden).
 * @param {string} keyId     On phones, the one value kept beside the primary column.
 * @return {string[]} Hidden ids.
 */
export function hiddenColumnIds( columns, band, primaryId, keyId = '' ) {
	if ( 'medium' === band ) {
		return columns
			.filter(
				( column ) => column.id !== primaryId && 3 === column.priority
			)
			.map( ( column ) => column.id );
	}
	if ( 'narrow' === band ) {
		return columns
			.filter(
				( column ) => column.id !== primaryId && column.id !== keyId
			)
			.map( ( column ) => column.id );
	}
	return [];
}
