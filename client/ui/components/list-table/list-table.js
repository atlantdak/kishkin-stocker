/**
 * ListTable (design v2 §1.7): the operational lists (Materials, Stock history, Costs products, Purchasing, Production
 * batches) on DataViews' table layout with the WooCommerce `wp-list-table` look (`.ks-lt`). The only module that
 * renders `@wordpress/dataviews`, so a DataViews upgrade touches one file.
 *
 * Adds to DataViews: column sizing and alignment from the field declarations (`minWidth`, `maxWidth`, `align`,
 * `priority`), priority-3 columns moved into a row expand panel at 783-1080px and, at <= 782px (the WP mobile
 * pattern), every column but the primary and one key value moved there too, WP_List_Table pagination at the top
 * and bottom, two distinct empty states and skeleton rows while loading.
 */

/**
 * WordPress dependencies
 */
import { Button } from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews/wp';
import { useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import '@wordpress/dataviews/build-style/style.css';

/**
 * Internal dependencies
 */
import ListTableNav, { hasListControls } from '../list-table-nav';
import { columnStyles, hiddenColumnIds, useWidthBand } from './columns';
import TablePager from './pager';
import RowDetails from './row-details';

const TABLE_ONLY = { table: {} };

function fieldValue( field, item ) {
	if ( field.render ) {
		const Render = field.render;
		return <Render item={ item } field={ field } />;
	}
	return field.getValue ? field.getValue( { item } ) : item[ field.id ];
}

/**
 * Whether a view narrows the list (filters or a search), which picks the "no match" empty state.
 *
 * @param {Object} view DataViews view.
 * @return {boolean} Filtered.
 */
export function isFiltered( view ) {
	return (
		( view?.filters?.length ?? 0 ) > 0 ||
		( 'string' === typeof view?.search && '' !== view.search )
	);
}

/**
 * The two empty states (§1.7), drawn inside the frame: nothing recorded yet, or the filters match nothing.
 *
 * @param {Object}   props
 * @param {boolean}  props.filtered       Whether filters are active.
 * @param {string}   props.message        "Nothing yet" line.
 * @param {Object}   props.action         Optional action beside the "nothing yet" line.
 * @param {string}   props.filteredText   "No match" line.
 * @param {Function} props.onClearFilters Clears the filters.
 */
export function ListEmpty( {
	filtered,
	message,
	action = null,
	filteredText,
	onClearFilters,
} ) {
	if ( filtered ) {
		return (
			<p className="ks-lt__empty is-filtered">
				{ filteredText ??
					__(
						'No items match these filters.',
						'kishkin-stocker'
					) }{ ' ' }
				<Button variant="link" onClick={ onClearFilters }>
					{ __( 'Clear filters', 'kishkin-stocker' ) }
				</Button>
			</p>
		);
	}
	return (
		<p className="ks-lt__empty">
			{ message ?? __( 'No items yet.', 'kishkin-stocker' ) }
			{ action && <> { action }</> }
		</p>
	);
}

function SkeletonTable( { columns } ) {
	return (
		<table className="ks-lt__table ks-lt__table--skeleton" aria-busy="true">
			<tbody>
				{ Array.from( { length: 5 }, ( _, row ) => (
					<tr className="ks-lt__row ks-lt__row--skeleton" key={ row }>
						{ Array.from(
							{ length: columns },
							( __unused, cell ) => (
								<td key={ cell }>
									<span className="ks-lt__skel" />
								</td>
							)
						) }
					</tr>
				) ) }
			</tbody>
		</table>
	);
}

/**
 * @param {Object}   props                DataViews props, plus:
 * @param {Object}   props.view           The DataViews view (its `type` is `table`).
 * @param {Function} props.onChangeView   Called with the next view.
 * @param {Object}   props.defaultLayouts Layouts offered; defaults to the table only.
 * @param {string}   props.tableName      Modifier naming the screen, added as `ks-items-table--<name>`.
 * @param {Object}   props.children       Optional custom composition of `DataViews.*` parts.
 * @param {Object}   props.viewLinks      Optional status links (`ViewLinks`), shown left of the search box.
 * @param {boolean}  props.search         Whether the search box shows (default true).
 * @param {string}   props.searchLabel    Label of the search box.
 * @param {Object}   props.empty          Custom empty content (overrides the two built-in states).
 * @param {string}   props.emptyMessage   "Nothing recorded yet" line.
 * @param {Object}   props.emptyAction    Action beside it.
 * @param {string}   props.emptyFiltered  "Filters match nothing" line.
 * @param {Function} props.onClearFilters Clears the filters (default: drops filters and search on the view).
 * @param {boolean}  props.isLoading      Shows 5 skeleton rows while there is no data yet.
 * @param {string}   props.primaryField   Id of the primary column when it is not the view's `titleField` (History
 *                                        keeps "When" first and makes "Material" primary).
 * @param {string}   props.keyField       On phones (<= 782px), the one column kept beside the primary one; defaults to
 *                                        the first other visible column.
 */
export default function ListTable( {
	tableName = '',
	search = true,
	searchLabel,
	children,
	viewLinks = null,
	view,
	onChangeView,
	defaultLayouts,
	empty,
	emptyMessage,
	emptyAction,
	emptyFiltered,
	onClearFilters,
	isLoading = false,
	primaryField,
	keyField,
	...props
} ) {
	const band = useWidthBand();
	const narrow = 'narrow' === band;
	const [ selection, setSelection ] = useState( [] );
	const fields = useMemo( () => props.fields ?? [], [ props.fields ] );
	const controls = hasListControls( fields, props.actions );
	// Without status links, bulk actions or filters, the search box and the count share the one row.
	const searchInBar = search && ! viewLinks && ! controls;
	const sized = fields.some(
		( field ) => field.minWidth || field.maxWidth || field.align
	);
	const primaryId = primaryField ?? view?.titleField ?? view?.fields?.[ 0 ];
	const visibleIds = view?.fields ?? [];
	const collapsing =
		'table' === view?.type && ( 'medium' === band || narrow );
	const hidden = collapsing
		? hiddenColumnIds(
				visibleIds
					.map( ( id ) =>
						fields.find( ( field ) => field.id === id )
					)
					.filter( Boolean ),
				band,
				primaryId,
				keyField ?? visibleIds.find( ( id ) => id !== primaryId )
			)
		: [];
	const hiddenKey = hidden.join( ',' );

	const shownFields = useMemo( () => {
		const ids = hiddenKey ? hiddenKey.split( ',' ) : [];
		if ( 0 === ids.length ) {
			return fields;
		}
		const hiddenFields = fields.filter( ( field ) =>
			ids.includes( field.id )
		);
		return fields.map( ( field ) => {
			if ( field.id !== primaryId ) {
				return field;
			}
			const Original = field.render;
			return {
				...field,
				render: ( { item } ) => (
					<RowDetails
						rowId={ String( props.getItemId?.( item ) ?? item.id ) }
						entries={ hiddenFields.map( ( hiddenField ) => ( {
							id: hiddenField.id,
							label: hiddenField.label,
							value: fieldValue( hiddenField, item ),
						} ) ) }
					>
						{ Original ? (
							<Original item={ item } field={ field } />
						) : (
							item[ field.id ]
						) }
					</RowDetails>
				),
			};
		} );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- getItemId is stable per screen.
	}, [ fields, hiddenKey, primaryId ] );

	const effectiveView = useMemo( () => {
		if ( ! view ) {
			return view;
		}
		const styles = sized ? columnStyles( fields, primaryId ) : {};
		return {
			...view,
			fields: visibleIds.filter( ( id ) => ! hidden.includes( id ) ),
			layout: {
				...( view.layout ?? {} ),
				styles: { ...styles, ...( view.layout?.styles ?? {} ) },
			},
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- hidden is keyed by hiddenKey.
	}, [ view, sized, fields, primaryId, hiddenKey ] );

	const changeView = ( next ) =>
		onChangeView?.( {
			...next,
			type: view.type,
			fields: view.fields,
			layout: view.layout,
		} );

	const totalItems = props.paginationInfo?.totalItems ?? 0;
	const totalPages = props.paginationInfo?.totalPages ?? 1;
	const pager = ( idPrefix ) => (
		<TablePager
			idPrefix={ `${ tableName || 'ks' }-${ idPrefix }` }
			totalItems={ totalItems }
			totalPages={ totalPages }
			page={ view?.page ?? 1 }
			onChangePage={ ( page ) => onChangeView?.( { ...view, page } ) }
		/>
	);
	const clearFilters =
		onClearFilters ??
		( () =>
			onChangeView?.( { ...view, filters: [], search: '', page: 1 } ) );
	const emptyContent = empty ?? (
		<ListEmpty
			filtered={ isFiltered( view ) }
			message={ emptyMessage }
			action={ emptyAction }
			filteredText={ emptyFiltered }
			onClearFilters={ clearFilters }
		/>
	);
	const loading = isLoading && 0 === ( props.data?.length ?? 0 );

	const classes = [
		'ks-items-table',
		'ks-lt',
		'ks-lt--page',
		tableName && `ks-items-table--${ tableName }`,
		sized && 'ks-lt--sized',
		narrow && 'table' === view?.type && 'ks-lt--narrow',
	]
		.filter( Boolean )
		.join( ' ' );

	return (
		<div className={ classes }>
			<DataViews
				defaultLayouts={ defaultLayouts ?? TABLE_ONLY }
				view={ effectiveView }
				onChangeView={ changeView }
				selection={ selection }
				onChangeSelection={ setSelection }
				empty={ emptyContent }
				isLoading={ isLoading }
				{ ...props }
				fields={ shownFields }
			>
				{ children ?? (
					<>
						{ ( viewLinks || ( search && ! searchInBar ) ) && (
							<div className="ks-list-top">
								{ viewLinks }
								{ search && ! searchInBar && (
									<DataViews.Search label={ searchLabel } />
								) }
							</div>
						) }
						<ListTableNav
							fields={ fields }
							view={ view }
							onChangeView={ onChangeView }
							actions={ props.actions }
							data={ props.data }
							selection={ selection }
							onChangeSelection={ setSelection }
							totalItems={ totalItems }
							getItemId={ props.getItemId }
							pager={ pager( 'top' ) }
							onClearFilters={ clearFilters }
						>
							{ searchInBar && (
								<DataViews.Search label={ searchLabel } />
							) }
						</ListTableNav>
						<div className="ks-list-body">
							{ loading ? (
								<SkeletonTable
									columns={ Math.max(
										1,
										effectiveView?.fields?.length ?? 1
									) }
								/>
							) : (
								<DataViews.Layout />
							) }
						</div>
						{ totalPages > 1 && (
							<div className="tablenav bottom ks-tablenav ks-tablenav--bottom">
								{ pager( 'bottom' ) }
							</div>
						) }
					</>
				) }
			</DataViews>
		</div>
	);
}
