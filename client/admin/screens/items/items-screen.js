/**
 * Materials screen (design v2 §3.2): the WordPress-style list with the All / Low / Out / Archived views, search,
 * sort, pagination and row/bulk actions, wired to the URL through `view-state.js`. "Add material" opens the create
 * popover (UX §5) instead of a page.
 */

/**
 * External dependencies
 */
import {
	CreateComponent,
	EmptyState,
	ListTable,
	InlineNotices,
	PageHeader,
	TitleAction,
	errorMessage,
	useRouter,
	useStockerNotices,
} from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { Button, Notice } from '@wordpress/components';
import { useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import AddonHint from '../../components/addon-hint';
import ViewLinks from '../../components/view-links';
import {
	useCollection,
	useRefreshStockData,
	useSaveItem,
	useSingleton,
} from '../../data/hooks';
import { useLastUnit } from '../../../shared/last-unit';
import { viewWithAddonFields } from '../../slots/fields';
import { useItemActions } from './item-actions';
import { itemFieldsWithAddons } from './item-fields';
import {
	itemsViewFromQuery,
	queryFromItemsView,
	restQueryFromItemsView,
	scopeFromQuery,
} from './view-state';

// The view with its `status` filter set: the "Archived" link shows archived materials, every other link active ones.
function viewWithStatus( view, status ) {
	return {
		...view,
		page: 1,
		filters: [
			...( view.filters ?? [] ).filter(
				( filter ) => 'status' !== filter.field
			),
			{ field: 'status', operator: 'is', value: status },
		],
	};
}

function statusOf( view ) {
	return view.filters?.find( ( filter ) => 'status' === filter.field )?.value;
}

function scopeViews( counts, urlFor, view ) {
	const href = ( scope ) =>
		urlFor(
			{ module: 'stock', view: 'items' },
			queryFromItemsView(
				viewWithStatus(
					view,
					'archived' === scope ? 'archived' : 'active'
				),
				'archived' === scope ? 'all' : scope
			)
		);
	return [
		{
			key: 'all',
			label: __( 'All', 'kishkin-stocker' ),
			count: counts ? counts.active : null,
			href: href( 'all' ),
		},
		{
			key: 'low',
			label: __( 'Low stock', 'kishkin-stocker' ),
			count: counts ? counts.low : null,
			href: href( 'low' ),
		},
		{
			key: 'out',
			label: __( 'Out of stock', 'kishkin-stocker' ),
			count: counts ? counts.out : null,
			href: href( 'out' ),
		},
		{
			key: 'archived',
			label: __( 'Archived', 'kishkin-stocker' ),
			count: counts ? counts.total - counts.active : null,
			href: href( 'archived' ),
		},
	];
}

function emptyFilterMessage( view ) {
	return view.search
		? sprintf(
				/* translators: %s: search term. */
				__( 'No materials match “%s”.', 'kishkin-stocker' ),
				view.search
			)
		: __( 'No materials match these filters.', 'kishkin-stocker' );
}

export default function ItemsScreen() {
	const { boot, query, setQuery, urlFor } = useRouter();
	const notices = useStockerNotices();
	const save = useSaveItem();
	const refresh = useRefreshStockData();
	const { lastUnit, rememberUnit } = useLastUnit();
	const [ creating, setCreating ] = useState( false );
	const [ anchor, setAnchor ] = useState( null );
	// The slot is applied once per mount: add-ons register before the app renders, and the field list must stay
	// stable for DataViews. `context.view` is the view as the URL describes it, before add-on columns join it.
	const [ slot ] = useState( () =>
		itemFieldsWithAddons( itemsViewFromQuery( query ) )
	);
	const [ scope, setScope ] = useState( () => scopeFromQuery( query ) );
	const [ view, setView ] = useState( () =>
		viewWithAddonFields( itemsViewFromQuery( query ), slot )
	);
	const restQuery = useMemo(
		() => restQueryFromItemsView( view, scope ),
		[ view, scope ]
	);
	const { records, totalItems, totalPages, isLoading, error, retry } =
		useCollection( 'item', restQuery );
	const stats = useSingleton( 'stats-items' );
	const fields = slot.fields;
	const actions = useItemActions();
	const counts = stats.record?.items ?? null;

	const onChangeView = ( next ) => {
		setView( next );
		setQuery( queryFromItemsView( next, scope ) );
	};

	const archivedView = 'archived' === statusOf( view );
	const changeScope = ( next ) => {
		const archived = 'archived' === next;
		const first = viewWithStatus( view, archived ? 'archived' : 'active' );
		const nextScope = archived ? 'all' : next;

		setScope( nextScope );
		setView( first );
		setQuery( queryFromItemsView( first, nextScope ) );
	};

	const create = async ( { name, unit, stock } ) => {
		const item = await save( { name, unit, stock } );

		rememberUnit( unit );
		refresh();
		notices.success(
			sprintf(
				/* translators: %s: component name. */
				__( '%s created.', 'kishkin-stocker' ),
				item?.name ?? name
			)
		);
	};

	const popover = creating && (
		<CreateComponent
			anchor={ anchor }
			units={ boot.units ?? [] }
			initialUnit={ lastUnit }
			onSubmit={ create }
			onClose={ () => setCreating( false ) }
			errorText={ ( failure ) => errorMessage( failure, '' ) }
		/>
	);

	const header = (
		<>
			<PageHeader
				title={ __( 'Materials', 'kishkin-stocker' ) }
				actions={
					<>
						<span ref={ setAnchor }>
							<TitleAction onClick={ () => setCreating( true ) }>
								{ __( 'Add material', 'kishkin-stocker' ) }
							</TitleAction>
						</span>
					</>
				}
			/>
			<AddonHint />
		</>
	);

	if ( counts && 0 === counts.total ) {
		return (
			<>
				{ header }
				{ popover }
				<EmptyState
					title={ __( 'No materials yet', 'kishkin-stocker' ) }
					actions={
						<>
							<Button
								__next40pxDefaultSize
								variant="primary"
								onClick={ () => setCreating( true ) }
							>
								{ __( 'Add material', 'kishkin-stocker' ) }
							</Button>
							<Button
								__next40pxDefaultSize
								variant="secondary"
								href={ boot.setupUrl }
							>
								{ __(
									'Open the setup wizard',
									'kishkin-stocker'
								) }
							</Button>
						</>
					}
					steps={ [
						{
							title: __( 'Add materials', 'kishkin-stocker' ),
							text: __(
								'Bottles, oil, boxes: anything a product is made of.',
								'kishkin-stocker'
							),
						},
						{
							title: __( 'Write a recipe', 'kishkin-stocker' ),
							text: __(
								'On each product, say how much of every material it uses.',
								'kishkin-stocker'
							),
						},
						{
							title: __(
								'Let stock follow orders',
								'kishkin-stocker'
							),
							text: __(
								'Materials are used up as orders come in.',
								'kishkin-stocker'
							),
						},
					] }
				>
					{ __(
						'Materials are what your products are made of. Add the first one, or let the setup wizard walk you through it.',
						'kishkin-stocker'
					) }
				</EmptyState>
			</>
		);
	}

	return (
		<>
			{ header }
			{ popover }
			<InlineNotices />
			{ error && (
				<Notice
					status="error"
					isDismissible={ false }
					actions={ [
						{
							label: __( 'Retry', 'kishkin-stocker' ),
							onClick: retry,
						},
					] }
					className="ks-inline-notice"
				>
					<strong>
						{ __( 'Materials couldn’t load.', 'kishkin-stocker' ) }
					</strong>{ ' ' }
					{ errorMessage(
						error,
						__(
							'Nothing was changed. Check your connection, then retry.',
							'kishkin-stocker'
						)
					) }
				</Notice>
			) }
			<ListTable
				tableName="items"
				viewLinks={
					<ViewLinks
						label={ __( 'Material views', 'kishkin-stocker' ) }
						views={ scopeViews( counts, urlFor, view ) }
						current={ archivedView ? 'archived' : scope }
						onSelect={ changeScope }
					/>
				}
				data={ records }
				fields={ fields }
				view={ view }
				onChangeView={ onChangeView }
				actions={ actions }
				isLoading={ isLoading }
				paginationInfo={ { totalItems, totalPages } }
				keyField="stock"
				getItemId={ ( item ) => String( item.id ) }
				isItemClickable={ () => false }
				search
				searchLabel={ __( 'Search by name or SKU', 'kishkin-stocker' ) }
				emptyFiltered={ emptyFilterMessage( view ) }
				onClearFilters={ () => {
					setScope( 'all' );
					setView(
						viewWithAddonFields( itemsViewFromQuery( {} ), slot )
					);
					setQuery( {} );
				} }
			/>
		</>
	);
}
