/**
 * The Overview screen (design v2 §3.1). A Setup block while nothing is set up, then two labelled zones: "Stock now"
 * (four KPI cards: current, store-wide state) and "Movement" (chart, then the store-wide Needs restocking and Products
 * limited by materials cards, then Recent changes). The chart and Recent changes follow the Period and Material filters,
 * which live in the URL and carry over to Stock history. Add-on cards (`stocker.overview.cards`) join the two equal
 * columns after Stocker's own.
 */

/**
 * External dependencies
 */
import {
	Card,
	CardTable,
	Chart,
	EmptyState,
	InlineNotices,
	PageHeader,
	Pill,
	RouteLink,
	RowActions,
	LoadingRegion,
	SkeletonCard,
	SkeletonLine,
	StockStatePill,
	TableTime,
	TitleAction,
	reasonLabel,
	errorMessage,
	useRouter,
} from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { Button, Notice } from '@wordpress/components';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import AddonHint from '../../components/addon-hint';
import {
	exampleErrorText,
	LoadExampleDialog,
	loadExample,
	removalSummary,
	removeExample,
} from '../../../shared/example-data';
import { formatQuantity } from '../../../shared/quantity';
import { formatAmount, unitLabel } from '../../../shared/units';
import { useAdjustStock } from '../../components/adjust-stock/context';
import {
	fetchItemOptions,
	fetchMovementStats,
	fetchStatsNow,
} from '../../data/api';
import {
	useCollection,
	useRefreshStockData,
	useSingleton,
} from '../../data/hooks';
import { AddonCard, applyCardsSlot } from '../../slots/cards';
import { ChangeCell, UserCell } from '../history/history-fields';
import {
	DEFAULT_PERIOD,
	chartBuckets,
	filtersFromQuery,
	historyQuery,
	periodOptions,
	queryFromFilters,
} from './filters';

const formatNumber = ( value ) => new Intl.NumberFormat().format( value );

const CHECKLIST = [
	{ key: 'components', label: __( 'Add materials', 'kishkin-stocker' ) },
	{ key: 'recipe', label: __( 'Build a recipe', 'kishkin-stocker' ) },
	{ key: 'counting', label: __( 'Turn on counting', 'kishkin-stocker' ) },
	{
		key: 'activity',
		label: __( 'Get a first order or adjust stock', 'kishkin-stocker' ),
	},
];

function ChecklistLink( { step, children } ) {
	const { boot } = useRouter();

	if ( 'components' === step || 'activity' === step ) {
		return (
			<RouteLink
				className="ks-link"
				target={ { module: 'stock', view: 'items' } }
			>
				{ children }
			</RouteLink>
		);
	}

	return (
		<a className="ks-link" href={ boot.wc?.productsUrl }>
			{ children }
		</a>
	);
}

// The Setup block (UX §2.1, §6): the first-run welcome while there are no components, then the four-step checklist
// until every step is done. The checklist comes from real data (`stats.setup.checklist`), not from the wizard.
function SetupBlock( { stats, firstRun, onLoadExample } ) {
	const { boot } = useRouter();
	const checklist = stats.setup?.checklist ?? {};

	if ( firstRun ) {
		return (
			<EmptyState
				title={ __( 'Welcome to Stocker', 'kishkin-stocker' ) }
				actions={
					<>
						<Button
							__next40pxDefaultSize
							variant="primary"
							href={ boot.setupUrl }
						>
							{ __( 'Start setup', 'kishkin-stocker' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="secondary"
							onClick={ onLoadExample }
						>
							{ __( 'Load perfume example', 'kishkin-stocker' ) }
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
					'Materials are what your products are made of. Add them, tell each product how much it uses, and Stocker keeps stock quantity in step.',
					'kishkin-stocker'
				) }
			</EmptyState>
		);
	}

	return (
		<Card
			title={ __( 'Setup', 'kishkin-stocker' ) }
			actions={
				<a className="ks-link ks-link--plain" href={ boot.setupUrl }>
					{ __( 'Open the setup guide', 'kishkin-stocker' ) }
				</a>
			}
		>
			<ol className="ks-card__body ks-setup__list">
				{ CHECKLIST.map( ( { key, label } ) => (
					<li key={ key }>
						<ChecklistLink step={ key }>{ label }</ChecklistLink>{ ' ' }
						<span className="ks-muted">
							{ checklist[ key ]
								? __( '— done', 'kishkin-stocker' )
								: __( '— to do', 'kishkin-stocker' ) }
						</span>
					</li>
				) ) }
			</ol>
		</Card>
	);
}

// Tells the person the perfume example is in their data and removes it on request (R17); afterwards it says what was
// deleted and what was archived instead.
function ExampleNotice( { stats } ) {
	const refresh = useRefreshStockData();
	const [ busy, setBusy ] = useState( false );
	const [ result, setResult ] = useState( '' );
	const [ failure, setFailure ] = useState( '' );

	const remove = () => {
		setBusy( true );
		setFailure( '' );
		removeExample().then(
			( data ) => {
				setBusy( false );
				setResult( removalSummary( data.removed ) );
				refresh();
			},
			( error ) => {
				setBusy( false );
				setFailure( exampleErrorText( error ) );
			}
		);
	};

	if ( failure ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ failure }
			</Notice>
		);
	}

	if ( result ) {
		return (
			<Notice
				status="success"
				onRemove={ () => setResult( '' ) }
				className="ks-inline-notice"
			>
				{ result }
			</Notice>
		);
	}

	if ( stats.setup?.example_loaded ) {
		return (
			<Notice
				status="info"
				isDismissible={ false }
				className="ks-inline-notice"
				actions={ [
					{
						label: __( 'Remove example', 'kishkin-stocker' ),
						onClick: remove,
						variant: 'secondary',
						disabled: busy,
					},
				] }
			>
				{ __(
					'The perfume example is loaded: sample materials and a draft product. Remove it when you are ready to add your own.',
					'kishkin-stocker'
				) }
			</Notice>
		);
	}

	return null;
}

// Runs a request and re-runs it when `deps` change; `stats` is one of them on the Overview, so a stock change that
// refreshes the stats singleton also refreshes the counts, the chart and the recent changes.
function useRequest( fetcher, deps ) {
	const [ state, setState ] = useState( {
		data: null,
		error: null,
		isLoading: true,
	} );

	useEffect( () => {
		let live = true;
		const pending = fetcher();
		if ( ! pending ) {
			return undefined;
		}
		setState( ( previous ) =>
			previous.isLoading ? previous : { ...previous, isLoading: true }
		);
		Promise.resolve( pending ).then(
			( data ) =>
				live && setState( { data, error: null, isLoading: false } ),
			( error ) =>
				live && setState( { data: null, error, isLoading: false } )
		);
		return () => {
			live = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, deps );

	return state;
}

function MaterialLink( { id, name } ) {
	return name ? (
		<RouteLink
			className="ks-lt__primary-link"
			target={ { module: 'stock', view: 'item', id } }
		>
			{ name }
		</RouteLink>
	) : (
		<span className="ks-muted">
			{ __( 'Deleted material', 'kishkin-stocker' ) }
		</span>
	);
}

function ViewAll( { target, query, href, children } ) {
	const label = children ?? __( 'View all ›', 'kishkin-stocker' );
	if ( href ) {
		return (
			<a className="ks-link ks-link--plain" href={ href }>
				{ label }
			</a>
		);
	}
	return (
		<RouteLink
			className="ks-link ks-link--plain"
			target={ target }
			query={ query }
		>
			{ label }
		</RouteLink>
	);
}

function OverviewFilters( { filters, materials, onChange } ) {
	return (
		<div
			className="ks-overview__filters"
			role="group"
			aria-label={ __( 'Movement filters', 'kishkin-stocker' ) }
		>
			<label className="screen-reader-text" htmlFor="ks-overview-period">
				{ __( 'Filter by period', 'kishkin-stocker' ) }
			</label>
			<select
				id="ks-overview-period"
				className="ks-select"
				value={ filters.period }
				onChange={ ( event ) =>
					onChange( { ...filters, period: event.target.value } )
				}
			>
				{ periodOptions().map( ( option ) => (
					<option key={ option.value } value={ option.value }>
						{ option.label }
					</option>
				) ) }
			</select>
			<label
				className="screen-reader-text"
				htmlFor="ks-overview-material"
			>
				{ __( 'Filter by material', 'kishkin-stocker' ) }
			</label>
			<select
				id="ks-overview-material"
				className="ks-select"
				value={ filters.material ? String( filters.material ) : '' }
				onChange={ ( event ) =>
					onChange( {
						...filters,
						material: Number( event.target.value ) || null,
					} )
				}
			>
				<option value="">
					{ __( 'All materials', 'kishkin-stocker' ) }
				</option>
				{ filters.material &&
					! materials.some(
						( item ) => item.id === filters.material
					) && (
						<option value={ String( filters.material ) }>
							{ sprintf(
								/* translators: %d: stock item id. */
								__( 'Material #%d', 'kishkin-stocker' ),
								filters.material
							) }
						</option>
					) }
				{ materials.map( ( item ) => (
					<option key={ item.id } value={ String( item.id ) }>
						{ item.name }
					</option>
				) ) }
			</select>
		</div>
	);
}

function KpiCard( { label, value, tone, target, query, href } ) {
	const content = (
		<>
			<span className="ks-kpi__label">{ label }</span>
			<span
				className={ `ks-kpi__value${
					tone && value > 0 ? ` ks-kpi__value--${ tone }` : ''
				}` }
			>
				{ null === value ? '—' : formatNumber( value ) }
			</span>
		</>
	);

	return (
		<li className="ks-kpi">
			{ href ? (
				<a className="ks-kpi__link" href={ href }>
					{ content }
				</a>
			) : (
				<RouteLink
					className="ks-kpi__link"
					target={ target }
					query={ query }
				>
					{ content }
				</RouteLink>
			) }
		</li>
	);
}

// Zone "Stock now" (design v2 §3.1): store-wide current state; ignores Period and Material, no deltas.
function StockNow( { now } ) {
	const counts = now.data ?? {};
	const value = ( key ) =>
		'number' === typeof counts[ key ] ? counts[ key ] : null;
	const items = { module: 'stock', view: 'items' };

	return (
		<section className="ks-overview__zone" aria-labelledby="ks-zone-now">
			<h2 className="ks-overview__zone-title" id="ks-zone-now">
				{ __( 'Stock now', 'kishkin-stocker' ) }
			</h2>
			{ now.error ? (
				<p className="ks-muted">
					{ __(
						'The stock counts couldn’t load.',
						'kishkin-stocker'
					) }
				</p>
			) : (
				<ul className="ks-kpis">
					<KpiCard
						label={ __( 'Materials', 'kishkin-stocker' ) }
						value={ value( 'materials' ) }
						target={ items }
					/>
					<KpiCard
						label={ __( 'Low stock', 'kishkin-stocker' ) }
						value={ value( 'low_stock' ) }
						tone="amber"
						target={ items }
						query={ { stock_state: 'low' } }
					/>
					<KpiCard
						label={ __( 'Out of stock', 'kishkin-stocker' ) }
						value={ value( 'out_of_stock' ) }
						tone="red"
						target={ items }
						query={ { stock_state: 'out' } }
					/>
					<KpiCard
						label={ __(
							'Products limited by materials',
							'kishkin-stocker'
						) }
						value={ value( 'products_limited' ) }
						href="#ks-card-limited"
					/>
				</ul>
			) }
		</section>
	);
}

function MovementChart( { movement, filters, unit } ) {
	const { boot } = useRouter();
	const single = !! filters.material;
	const buckets = chartBuckets( movement.data, single, boot.locale );

	let body;
	if ( movement.error ) {
		body = (
			<p className="ks-muted">
				{ errorMessage(
					movement.error,
					__( 'The chart couldn’t load.', 'kishkin-stocker' )
				) }
			</p>
		);
	} else if ( ! movement.data ) {
		body = <SkeletonLine />;
	} else {
		body = (
			<Chart
				buckets={ buckets }
				unit={ single ? unit : '' }
				days={ filters.days }

				label={
					single
						? undefined
						: __( 'Stock changes', 'kishkin-stocker' )
				}
			/>
		);
	}

	return (
		<Card
			className="ks-overview__chart"
			title={
				single
					? sprintf(
							/* translators: %s: unit label, e.g. "ml". */
							__( 'Stock in and out (%s)', 'kishkin-stocker' ),
							unit
						)
					: __( 'Stock changes (count)', 'kishkin-stocker' )
			}
		>
			<div className="ks-card__body">{ body }</div>
		</Card>
	);
}

function RestockCard( { stats } ) {
	const { boot } = useRouter();
	const adjust = useAdjustStock();
	const units = boot.units ?? [];
	const items = [ ...stats.out_of_stock, ...stats.low_stock ];
	const amount = ( value, unit ) =>
		formatAmount( value, unit, boot.locale, units );

	const columns = [
		{
			id: 'name',
			label: __( 'Material', 'kishkin-stocker' ),
			render: ( item ) => (
				<div className="ks-lt__name">
					<MaterialLink id={ item.id } name={ item.name } />
					<RowActions
						label={ sprintf(
							/* translators: %s: material name. */
							__( 'Actions for %s', 'kishkin-stocker' ),
							item.name
						) }
					>
						<Button
							variant="link"
							onClick={ () =>
								adjust.open( { item, kind: 'receive' } )
							}
							aria-label={ sprintf(
								/* translators: %s: component name. */
								__( 'Receive %s', 'kishkin-stocker' ),
								item.name
							) }
						>
							{ __( 'Receive', 'kishkin-stocker' ) }
						</Button>
					</RowActions>
				</div>
			),
		},
		{
			id: 'status',
			label: __( 'Status', 'kishkin-stocker' ),
			// No maxWidth: a status pill or a date is short but longer in other languages, and must not be cut.
			minWidth: 110,
			priority: 2,
			render: ( item ) => <StockStatePill state={ item.stock_state } />,
		},
		{
			id: 'stock',
			label: __( 'In stock', 'kishkin-stocker' ),
			align: 'end',
			// Fixed width: the threshold line wraps in long languages, and at its narrowest it would take three lines.
			minWidth: 140,
			maxWidth: 140,
			render: ( item ) => (
				<span className="ks-overview__stock">
					<span className="ks-num">
						{ amount( item.stock, item.unit ) }
					</span>
					{ null !== item.low_stock && (
						<span className="ks-overview__threshold">
							{ sprintf(
								/* translators: %s: low stock threshold with unit, e.g. "100 ml". */
								__( 'low at %s', 'kishkin-stocker' ),
								// The line may wrap (long translations); the amount and its unit stay together.
								amount( item.low_stock, item.unit ).replace(
									/ /g,
									'\u00a0'
								)
							) }
						</span>
					) }
				</span>
			),
		},
	];

	return (
		<Card
			title={ __( 'Needs restocking', 'kishkin-stocker' ) }
			actions={
				<ViewAll
					target={ { module: 'stock', view: 'items' } }
					query={ { stock_state: 'low' } }
				/>
			}
		>
			<CardTable
				columns={ columns }
				rows={ items }
				keyColumn="stock"
				caption={ __( 'Needs restocking', 'kishkin-stocker' ) }
				empty={ __(
					'Everything is above its low stock threshold.',
					'kishkin-stocker'
				) }
			/>
		</Card>
	);
}

function LimitedProductsCard( { stats } ) {
	const { boot } = useRouter();
	const units = boot.units ?? [];
	const products = stats.limited_products ?? [];

	const columns = [
		{
			id: 'name',
			label: __( 'Product', 'kishkin-stocker' ),
			render: ( product ) => (
				<a className="ks-lt__primary-link" href={ product.edit_url }>
					{ product.name }
				</a>
			),
		},
		{
			id: 'can_make',
			label: __( 'Can make', 'kishkin-stocker' ),
			align: 'end',
			minWidth: 80,
			maxWidth: 100,
			render: ( product ) => {
				if ( null === product.can_make ) {
					return '—';
				}
				return 0 === product.can_make ? (
					<Pill tone="red">{ __( 'None', 'kishkin-stocker' ) }</Pill>
				) : (
					<span className="ks-num">{ product.can_make }</span>
				);
			},
		},
		{
			id: 'limited_by',
			label: __( 'Limited by', 'kishkin-stocker' ),
			minWidth: 140,
			priority: 2,
			render: ( product ) =>
				product.limited_by ? (
					<>
						<MaterialLink
							id={ product.limited_by.item_id }
							name={ product.limited_by.name }
						/>
						<span className="ks-overview__threshold">
							{ formatQuantity(
								product.limited_by.stock,
								unitLabel(
									product.limited_by.unit ?? '',
									units
								)
							) }
						</span>
					</>
				) : (
					<span className="ks-muted">—</span>
				),
		},
	];

	return (
		<Card
			id="ks-card-limited"
			title={ __( 'Products limited by materials', 'kishkin-stocker' ) }
			// "View all" opens the Products list on its own "Counted by Stocker" filter: the products this card ranks.
			actions={
				boot.wc?.productsUrl && (
					<ViewAll
						href={ addQueryArgs( boot.wc.productsUrl, {
							stocker_counting: 'items',
						} ) }
					/>
				)
			}
		>
			<CardTable
				columns={ columns }
				rows={ products }
				getRowId={ ( product ) => product.product_id }
				keyColumn="can_make"
				caption={ __(
					'Products limited by materials',
					'kishkin-stocker'
				) }
				empty={ __(
					'Products that count stock from materials show up here, fewest first.',
					'kishkin-stocker'
				) }
			/>
		</Card>
	);
}

function RecentChangesCard( { recent, filters, filtered } ) {
	const columns = [
		{
			id: 'created_at',
			label: __( 'When', 'kishkin-stocker' ),
			// No maxWidth: a status pill or a date is short but longer in other languages, and must not be cut.
			minWidth: 110,
			priority: 2,
			render: ( item ) => (
				<TableTime value={ item.created_at } relative />
			),
		},
		{
			id: 'item_name',
			label: __( 'Material', 'kishkin-stocker' ),
			render: ( item ) => (
				<MaterialLink id={ item.item_id } name={ item.item_name } />
			),
		},
		{
			id: 'delta',
			label: __( 'Change', 'kishkin-stocker' ),
			align: 'end',
			minWidth: 90,
			maxWidth: 120,
			render: ( item ) => <ChangeCell item={ item } />,
		},
		{
			id: 'reason',
			label: __( 'Reason', 'kishkin-stocker' ),
			minWidth: 110,
			priority: 2,
			render: ( item ) => (
				<span className="ks-lt__nowrap">
					{ reasonLabel( item.reason ) }
				</span>
			),
		},
		{
			id: 'order_id',
			label: __( 'Order', 'kishkin-stocker' ),
			minWidth: 70,
			maxWidth: 90,
			priority: 3,
			render: ( item ) =>
				item.order_id ? (
					<a className="ks-link" href={ item.order_url }>
						{ sprintf(
							/* translators: %d: order number. */
							__( '#%d', 'kishkin-stocker' ),
							item.order_id
						) }
					</a>
				) : (
					<span className="ks-muted">—</span>
				),
		},
		{
			id: 'user_name',
			label: __( 'By', 'kishkin-stocker' ),
			minWidth: 100,
			maxWidth: 140,
			priority: 3,
			render: ( item ) => <UserCell item={ item } />,
		},
	];

	return (
		<Card
			title={ __( 'Recent changes', 'kishkin-stocker' ) }
			actions={
				<ViewAll
					target={ { module: 'stock', view: 'history' } }
					query={ historyQuery( filters ) }
				>
					{ __( 'Open stock history ›', 'kishkin-stocker' ) }
				</ViewAll>
			}
		>
			<CardTable
				columns={ columns }
				primary="item_name"
				rows={ recent.records ?? [] }
				limit={ RECENT_ROWS }
				keyColumn="delta"
				isLoading={ recent.isLoading }
				caption={ __( 'Recent changes', 'kishkin-stocker' ) }
				empty={
					filtered
						? __(
								'No stock changes match this period and material.',
								'kishkin-stocker'
							)
						: __(
								'No stock changes yet. They appear after the first receive, sale or adjustment.',
								'kishkin-stocker'
							)
				}
			/>
		</Card>
	);
}

// Stocker's two equal columns (design v2 §3.1). Add-on cards (`stocker.overview.cards`) join a column by `order`.
const LITE_CARDS = [
	{
		id: 'restock',
		column: 'main',
		order: 10,
		render: RestockCard,
	},
	{
		id: 'limited-products',
		column: 'side',
		order: 10,
		render: LimitedProductsCard,
	},
];

const RECENT_ROWS = 8;

function OverviewCards( { stats } ) {
	const columns = useMemo(
		() => applyCardsSlot( LITE_CARDS, { stats } ),
		[ stats ]
	);

	return (
		<>
			<p className="ks-muted ks-overview__scope">
				{ __(
					'Needs restocking and Products limited by materials show the whole store right now; Period and Material do not apply to them.',
					'kishkin-stocker'
				) }
			</p>
			<div className="ks-grid-overview">
				{ [ columns.main, columns.side ].map( ( cards, index ) => (
					<div className="ks-stack" key={ index }>
						{ cards.map( ( { id, render: Render, addon } ) =>
							addon ? (
								<AddonCard
									key={ id }
									render={ Render }
									stats={ stats }
								/>
							) : (
								<Render key={ id } stats={ stats } />
							)
						) }
					</div>
				) ) }
			</div>
		</>
	);
}

// Zone "Movement" (design v2 §3.1): the chart first, then the restocking cards, then Recent changes. The cards in
// between (`children`) stay store-wide; only the chart and Recent changes follow Period and Material.
function Movement( { stats, filters, materials, children } ) {
	const { boot } = useRouter();
	const movement = useRequest(
		() =>
			fetchMovementStats( {
				days: filters.days,
				material: filters.material ?? undefined,
			} ),
		[ filters.days, filters.material, stats ]
	);
	const recentQuery = useMemo(
		() => ( {
			per_page: RECENT_ROWS,
			item_id: filters.material ?? undefined,
			days: filters.days,
		} ),
		[ filters.days, filters.material ]
	);
	const recent = useCollection( 'movement', recentQuery );
	const material = materials.find( ( item ) => item.id === filters.material );
	const unit = unitLabel(
		movement.data?.unit ?? material?.unit ?? '',
		boot.units ?? []
	);
	const periodLabel =
		periodOptions().find( ( option ) => option.value === filters.period )
			?.label ?? '';
	const materialLabel = filters.material
		? ( material?.name ??
			sprintf(
				/* translators: %d: stock item id. */
				__( 'Material #%d', 'kishkin-stocker' ),
				filters.material
			) )
		: __( 'All materials', 'kishkin-stocker' );

	return (
		<section
			className="ks-overview__zone"
			aria-labelledby="ks-zone-movement"
		>
			<h2 className="ks-overview__zone-title" id="ks-zone-movement">
				{ __( 'Movement', 'kishkin-stocker' ) }
				<span className="ks-overview__zone-filters">
					{ ` · ${ periodLabel } · ${ materialLabel }` }
				</span>
			</h2>
			<MovementChart
				movement={ movement }
				filters={ filters }
				unit={ unit }
			/>
			{ children }
			<RecentChangesCard
				recent={ recent }
				filters={ filters }
				filtered={
					DEFAULT_PERIOD !== filters.period || !! filters.material
				}
			/>
		</section>
	);
}

function OverviewLoading() {
	return (
		<LoadingRegion>
			<div className="ks-grid-overview">
				<div className="ks-stack">
					<SkeletonCard rows={ 4 } />
				</div>
				<div className="ks-stack">
					<SkeletonCard rows={ 4 } />
				</div>
			</div>
		</LoadingRegion>
	);
}

export default function OverviewScreen() {
	const adjust = useAdjustStock();
	const refresh = useRefreshStockData();
	const { record: stats, isLoading, error, retry } = useSingleton( 'stats' );
	const firstRun = !! stats && 0 === stats.items.total;
	const [ loading, setLoading ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ loadFailure, setLoadFailure ] = useState( '' );
	const { query, setQuery } = useRouter();
	const filters = filtersFromQuery( query );
	const ready = !! stats && ! firstRun;
	const now = useRequest(
		() => ( ready ? fetchStatsNow() : null ),
		[ ready, stats ]
	);
	const options = useRequest(
		() => ( ready ? fetchItemOptions() : null ),
		[ ready ]
	);
	const materials = ( options.data ?? [] ).filter(
		( item ) => 'archived' !== item.status || item.id === filters.material
	);

	const load = () => {
		setBusy( true );
		setLoadFailure( '' );
		loadExample().then(
			() => {
				setBusy( false );
				setLoading( false );
				refresh();
			},
			( failure ) => {
				setBusy( false );
				setLoadFailure( exampleErrorText( failure ) );
			}
		);
	};

	const header = (
		<>
			<PageHeader
				title={ __( 'Overview', 'kishkin-stocker' ) }
				actions={
					ready ? (
						<>
							<OverviewFilters
								filters={ filters }
								materials={ materials }
								onChange={ ( next ) =>
									setQuery( queryFromFilters( next ) )
								}
							/>
							<TitleAction
								onClick={ () =>
									adjust.open( { picker: true } )
								}
							>
								{ __( 'Receive stock', 'kishkin-stocker' ) }
							</TitleAction>
						</>
					) : null
				}
			/>
			<AddonHint />
		</>
	);

	if ( ! stats && isLoading ) {
		return (
			<>
				{ header }
				<OverviewLoading />
			</>
		);
	}

	if ( ! stats ) {
		return (
			<>
				{ header }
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
						{ __(
							'The overview couldn’t load.',
							'kishkin-stocker'
						) }
					</strong>{ ' ' }
					{ errorMessage(
						error,
						__(
							'Your stock data is safe. Check your connection, then retry.',
							'kishkin-stocker'
						)
					) }
				</Notice>
				<EmptyState
					centered
					title={ __(
						'Nothing to show until the overview loads',
						'kishkin-stocker'
					) }
				>
					<RouteLink
						className="ks-link"
						target={ { module: 'stock', view: 'items' } }
					>
						{ __( 'Materials', 'kishkin-stocker' ) }
					</RouteLink>
					{ ' · ' }
					<RouteLink
						className="ks-link"
						target={ { module: 'stock', view: 'history' } }
					>
						{ __( 'Stock history', 'kishkin-stocker' ) }
					</RouteLink>
				</EmptyState>
			</>
		);
	}

	const needsSetup = stats.setup && ! stats.setup.checklist?.done;

	return (
		<>
			{ header }
			<InlineNotices />
			<ExampleNotice stats={ stats } />
			{ firstRun ? (
				<SetupBlock
					stats={ stats }
					firstRun
					onLoadExample={ () => setLoading( true ) }
				/>
			) : (
				<>
					{ needsSetup && <SetupBlock stats={ stats } /> }
					<div className="ks-overview">
						<StockNow now={ now } />
						<Movement
							stats={ stats }
							filters={ filters }
							materials={ materials }
						>
							<OverviewCards stats={ stats } />
						</Movement>
					</div>
				</>
			) }
			{ loading && (
				<LoadExampleDialog
					busy={ busy }
					failure={ loadFailure }
					onConfirm={ load }
					onCancel={ () => setLoading( false ) }
				/>
			) }
		</>
	);
}
