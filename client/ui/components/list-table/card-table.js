/**
 * Card table (design v2 §1.7): our own `<table>` inside a card (Overview, material detail). No selection, sorting or
 * pagination; at most `limit` (10) rows plus a "View all ›" link. Shares the `.ks-lt` look and the column contract
 * with `ListTable`, and inherits the card's corners.
 */

/**
 * WordPress dependencies
 */
import { Fragment, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { columnStyles, hiddenColumnIds, useWidthBand } from './columns';
import { DetailsList, DetailsToggle } from './row-details';

function cellStyle( style ) {
	if ( ! style ) {
		return undefined;
	}
	const { align, ...rest } = style;
	return rest;
}

function alignClass( column ) {
	return 'end' === column.align ? ' is-end' : '';
}

function value( column, row ) {
	return column.render ? column.render( row ) : row[ column.id ];
}

export function SkeletonRows( { columns, rows = 5 } ) {
	return Array.from( { length: rows }, ( _, index ) => (
		<tr className="ks-lt__row ks-lt__row--skeleton" key={ index }>
			{ Array.from( { length: columns }, ( __, cell ) => (
				<td key={ cell }>
					<span className="ks-lt__skel" />
				</td>
			) ) }
		</tr>
	) );
}

/**
 * @param {Object}   props
 * @param {Array}    props.columns   `{ id, label, render?, align?, minWidth?, maxWidth?, priority? }`; the first is primary.
 * @param {string}   props.primary   Id of the primary column (default: the first); it takes the remaining width.
 * @param {Array}    props.rows      Rows.
 * @param {Function} props.getRowId  Row id.
 * @param {string}   props.keyColumn On phones, the one column kept beside the primary one (default: the second).
 * @param {number}   props.limit     Rows shown (default 10).
 * @param {Object}   props.viewAll   "View all ›" link, shown under the table when there are more rows.
 * @param {boolean}  props.hasMore   Whether more rows exist than were passed (default: more rows than `limit`).
 * @param {Object}   props.empty     Shown inside the frame when there are no rows.
 * @param {boolean}  props.isLoading Shows 5 skeleton rows.
 * @param {string}   props.caption   Screen-reader caption.
 * @param {string}   props.className Extra class.
 */
export default function CardTable( {
	columns,
	primary,
	rows = [],
	getRowId = ( row ) => row.id,
	keyColumn,
	limit = 10,
	viewAll = null,
	hasMore,
	empty = null,
	isLoading = false,
	caption = '',
	className = '',
} ) {
	const band = useWidthBand();
	const [ open, setOpen ] = useState( {} );
	const primaryId = primary ?? columns[ 0 ]?.id;
	const hidden = hiddenColumnIds(
		columns,
		band,
		primaryId,
		keyColumn ?? columns.find( ( column ) => column.id !== primaryId )?.id
	);
	const shown = columns.filter(
		( column ) => ! hidden.includes( column.id )
	);
	const styles = columnStyles( columns, primaryId );
	const visibleRows = rows.slice( 0, limit );
	const more = hasMore ?? rows.length > limit;

	let body;
	if ( isLoading && 0 === rows.length ) {
		body = <SkeletonRows columns={ shown.length } />;
	} else if ( 0 === rows.length ) {
		body = (
			<tr className="ks-lt__empty-row">
				<td colSpan={ shown.length }>{ empty }</td>
			</tr>
		);
	} else {
		body = visibleRows.map( ( row ) => {
			const id = String( getRowId( row ) );
			const detailsId = `ks-ct-details-${ id }`;
			const expanded = !! open[ id ];
			return (
				<Fragment key={ id }>
					<tr className="ks-lt__row">
						{ shown.map( ( column ) => (
							<td
								key={ column.id }
								className={ `ks-lt__cell ks-lt__cell--${
									column.id
								}${ alignClass( column ) }${
									column.id === primaryId ? ' is-primary' : ''
								}` }
								style={ cellStyle( styles[ column.id ] ) }
							>
								{ column.id === primaryId &&
								hidden.length > 0 ? (
									<div className="ks-lt__primary-line">
										{ value( column, row ) }
										<DetailsToggle
											expanded={ expanded }
											controls={ detailsId }
											onToggle={ () =>
												setOpen( {
													...open,
													[ id ]: ! expanded,
												} )
											}
										/>
									</div>
								) : (
									value( column, row )
								) }
							</td>
						) ) }
					</tr>
					{ expanded && hidden.length > 0 && (
						<tr className="ks-lt__details-row">
							<td colSpan={ shown.length }>
								<DetailsList
									id={ detailsId }
									entries={ columns
										.filter( ( column ) =>
											hidden.includes( column.id )
										)
										.map( ( column ) => ( {
											id: column.id,
											label: column.label,
											value: value( column, row ),
										} ) ) }
								/>
							</td>
						</tr>
					) }
				</Fragment>
			);
		} );
	}

	return (
		<div className={ `ks-lt ks-lt--card ${ className }`.trim() }>
			<table className="ks-lt__table">
				{ caption && (
					<caption className="screen-reader-text">
						{ caption }
					</caption>
				) }
				<thead>
					<tr>
						{ shown.map( ( column ) => (
							<th
								key={ column.id }
								scope="col"
								className={ `ks-lt__head ks-lt__cell--${
									column.id
								}${ alignClass( column ) }` }
								style={ cellStyle( styles[ column.id ] ) }
							>
								{ column.label }
							</th>
						) ) }
					</tr>
				</thead>
				<tbody>{ body }</tbody>
			</table>
			{ more && viewAll && (
				<div className="ks-lt__more">{ viewAll }</div>
			) }
		</div>
	);
}
