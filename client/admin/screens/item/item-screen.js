/**
 * Item details screen (S3): create, edit, duplicate, stock card, where used, history and add-on panels (prototype
 * `renderItem()`, `savebar()`, `menuAction()`).
 */

/**
 * External dependencies
 */
import {
	Card,
	EmptyState,
	ConfirmDialog,
	MoreIcon,
	InlineNotices,
	PageHeader,
	RouteButton,
	SaveBar,
	LoadingRegion,
	SkeletonCard,
	SkeletonLine,
	countingLabel,
	ItemStatusPill,
	errorCode,
	errorMessage,
	fieldErrorCodes,
	useStockerNotices,
	useDirty,
	useRouter,
} from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { Button, DropdownMenu, Modal, Notice } from '@wordpress/components';
import {
	createInterpolateElement,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useAdjustStock } from '../../components/adjust-stock/context';
import MakeUnitsForm from '../../components/make-units/make-units-form';
import { useLastUnit } from '../../../shared/last-unit';
import { unitLabel } from '../../../shared/units';
import { useRecord, useRefreshStockData, useSaveItem } from '../../data/hooks';
import {
	applyItemFormSlot,
	fieldErrorsFromRest,
	initialExtra,
	validateExtra,
	visibleFields,
} from '../../slots/item-form';
import DetailsCard from './details-card';
import ExtensionPanels from './extension-panels';
import HistoryCard from './history-card';
import {
	draftFromItem,
	duplicateDraft,
	emptyDraft,
	isDraftDirty,
	recordFromDraft,
	SAVE_NOTICE_ID,
	validateDraft,
} from './item-form';
import ProductCard from './product-card';
import StockCard from './stock-card';
import UsedInCard from './used-in-card';

const itemsCrumb = () => ( {
	label: __( 'Materials', 'kishkin-stocker' ),
	target: { module: 'stock', view: 'items' },
} );

function ItemSkeleton() {
	return (
		<LoadingRegion>
			<div className="ks-page-header">
				<SkeletonLine width="160px" height="10px" />
				<SkeletonLine width="260px" height="26px" />
			</div>
			<div className="ks-detail">
				<div className="ks-stack">
					<SkeletonCard rows={ 4 } />
					<SkeletonCard rows={ 3 } />
				</div>
				<div className="ks-stack">
					<SkeletonCard rows={ 3 } />
					<SkeletonCard rows={ 3 } />
				</div>
			</div>
		</LoadingRegion>
	);
}

function ItemNotFound() {
	return (
		<>
			<PageHeader
				title={ __( 'Material not found', 'kishkin-stocker' ) }
				crumbs={ [
					itemsCrumb(),
					{ label: __( 'Not found', 'kishkin-stocker' ) },
				] }
			/>
			<Card>
				<EmptyState
					centered
					title={ __(
						'This material doesn’t exist or was deleted',
						'kishkin-stocker'
					) }
					actions={
						<>
							<RouteButton
								variant="primary"
								target={ { module: 'stock', view: 'items' } }
							>
								{ __( 'Back to materials', 'kishkin-stocker' ) }
							</RouteButton>
							<RouteButton
								variant="secondary"
								target={ { module: 'stock', view: 'history' } }
							>
								{ __(
									'Open stock history',
									'kishkin-stocker'
								) }
							</RouteButton>
						</>
					}
				>
					{ __(
						'The link may be old, or the material was deleted. Its past stock history is still listed in Stock history.',
						'kishkin-stocker'
					) }
				</EmptyState>
			</Card>
		</>
	);
}

function ItemEditor( { item, initialDraft, duplicateMissing } ) {
	const isNew = ! item;
	const { navigate, boot, query, setQuery } = useRouter();
	const adjust = useAdjustStock();
	const saveItem = useSaveItem();
	const refresh = useRefreshStockData();
	const notices = useStockerNotices();
	const { rememberUnit } = useLastUnit();
	// The add-on fields depend on the item only, so the filter runs again only when the item changes.
	const fields = useMemo(
		() => applyItemFormSlot( { item, isNew } ),
		[ item, isNew ]
	);
	const shownFields = useMemo(
		() => visibleFields( fields, item ),
		[ fields, item ]
	);
	const [ startDraft ] = useState( () => ( {
		...initialDraft,
		extra: initialExtra( fields, item ),
	} ) );
	const [ draft, setDraft ] = useState( startDraft );
	const [ baseline, setBaseline ] = useState( startDraft );
	const [ errors, setErrors ] = useState( {} );
	const [ addonErrors, setAddonErrors ] = useState( {} );
	const [ saving, setSaving ] = useState( false );
	const [ saved, setSaved ] = useState( false );
	const [ confirmStatus, setConfirmStatus ] = useState( false );
	const dirty = isDraftDirty( draft, baseline );
	const saveError = __(
		'Changes weren’t saved. Fix the highlighted fields, then save again.',
		'kishkin-stocker'
	);
	const linked = ! isNew && null !== ( item.product_id ?? null );
	// Coarse gate: mode + status only. Whether the composition is actually non-empty is unknown here (the item
	// payload carries no `managed` flag); an empty composition is instead caught once the dialog opens, where
	// `makePreview()` disables "Make N" with an explanation (make-units-model.js).
	const canMake =
		linked &&
		'active' === item.status &&
		'ready_and_items' === item.product?.stock_mode;
	const [ making, setMaking ] = useState( false );
	const [ makeBusy, setMakeBusy ] = useState( false );
	// Fallback for `Modal`'s own `useFocusReturn`, mirroring `AdjustStockProvider`: remembers the element that
	// opened the dialog so focus can be restored to it if it's ever left on `document.body` after a successful
	// make refreshes the screen's data and closes the dialog.
	const makeOpenerRef = useRef( null );
	const openMake = () => {
		// This admin screen never runs inside an editor iframe, so the top-level `document` is always the
		// right one — unlike the components the `no-global-active-element` rule guards.
		// eslint-disable-next-line @wordpress/no-global-active-element
		const opener = document.activeElement;
		makeOpenerRef.current =
			opener instanceof window.HTMLElement && document.body !== opener
				? opener
				: null;
		setMakeBusy( false );
		setMaking( true );
	};

	useDirty( dirty );

	// `&do=receive` (e.g. the Purchasing list's Receive row action) opens the receive dialog once, then leaves the URL.
	const receiveLink = ! isNew && 'receive' === query?.do;
	useEffect( () => {
		if ( ! receiveLink ) {
			return;
		}
		const { do: kind, ...rest } = query;
		setQuery( rest );
		if ( 'active' === item.status ) {
			adjust.open( { item, kind } );
		}
		// Once per link: the item and the dialog opener are read as they are then.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ receiveLink ] );

	useEffect( () => {
		if ( making || ! makeOpenerRef.current ) {
			return undefined;
		}

		const opener = makeOpenerRef.current;
		makeOpenerRef.current = null;

		// Runs once the Modal has unmounted and had its own chance to return focus; only steps in when
		// nothing has focus at all, never taking focus away from something else.
		const timer = setTimeout( () => {
			// eslint-disable-next-line @wordpress/no-global-active-element
			const active = document.activeElement;
			if (
				opener.isConnected &&
				( null === active || document.body === active )
			) {
				opener.focus();
			}
		}, 0 );

		return () => clearTimeout( timer );
	}, [ making ] );

	useEffect( () => {
		if ( ! saved ) {
			return undefined;
		}
		const timer = setTimeout( () => setSaved( false ), 4000 );
		return () => clearTimeout( timer );
	}, [ saved ] );

	const change = ( next ) => {
		setDraft( next );
		setSaved( false );
	};

	const changeExtra = ( id, value ) => {
		setAddonErrors( ( current ) => {
			const { [ id ]: cleared, ...rest } = current;
			return cleared ? rest : current;
		} );
		change( { ...draft, extra: { ...draft.extra, [ id ]: value } } );
	};

	const save = async () => {
		const clientErrors = validateDraft( draft );
		const clientAddonErrors = validateExtra( shownFields, draft.extra );

		if (
			Object.keys( clientErrors ).length > 0 ||
			Object.keys( clientAddonErrors ).length > 0
		) {
			setErrors( clientErrors );
			setAddonErrors( clientAddonErrors );
			notices.error( saveError, SAVE_NOTICE_ID );
			return;
		}

		setSaving( true );

		try {
			const record = recordFromDraft( draft, {
				linked,
				fields: shownFields,
			} );
			const result = await saveItem(
				isNew ? record : { id: item.id, ...record }
			);
			notices.remove( SAVE_NOTICE_ID );
			setErrors( {} );
			setAddonErrors( {} );
			setSaving( false );
			refresh();

			rememberUnit( draft.unit );

			if ( isNew ) {
				notices.success(
					sprintf(
						/* translators: %s: stock item name. */
						__(
							'“%s” created. Receive its first delivery next.',
							'kishkin-stocker'
						),
						result.name
					)
				);
				navigate(
					{ module: 'stock', view: 'item', id: result.id },
					{ replace: true, force: true }
				);
				return;
			}

			const next = {
				...draftFromItem( result ),
				extra: initialExtra( fields, result ),
			};
			setDraft( next );
			setBaseline( next );
			setSaved( true );
			notices.success( __( 'Material saved.', 'kishkin-stocker' ) );
		} catch ( error ) {
			const codes = fieldErrorCodes( error );
			const addonMessages = fieldErrorsFromRest( shownFields, error );
			setSaving( false );
			setErrors( codes );
			setAddonErrors( addonMessages );
			notices.error(
				Object.keys( codes ).length > 0 ||
					Object.keys( addonMessages ).length > 0
					? saveError
					: errorMessage(
							error,
							__(
								'Changes weren’t saved. Try again.',
								'kishkin-stocker'
							)
						),
				SAVE_NOTICE_ID
			);
		}
	};

	const cancel = () => {
		notices.remove( SAVE_NOTICE_ID );
		if ( isNew ) {
			navigate( { module: 'stock', view: 'items' }, { force: true } );
			return;
		}
		setDraft( baseline );
		setErrors( {} );
		setAddonErrors( {} );
	};

	const toggleStatus = async () => {
		const status = 'active' === item.status ? 'archived' : 'active';
		try {
			await saveItem( { id: item.id, status } );
			setBaseline( { ...baseline, status } );
			setDraft( { ...draft, status } );
			refresh();
			notices.success(
				'archived' === status
					? __( 'Material archived.', 'kishkin-stocker' )
					: __( 'Material restored.', 'kishkin-stocker' )
			);
		} catch ( error ) {
			notices.error(
				errorMessage(
					error,
					__(
						'The status wasn’t changed. Try again.',
						'kishkin-stocker'
					)
				)
			);
		}
		setConfirmStatus( false );
	};

	const title = isNew ? __( 'New material', 'kishkin-stocker' ) : item.name;
	let barStatus = 'hidden';
	if ( isNew ) {
		barStatus = 'new';
	} else if ( dirty ) {
		barStatus = 'dirty';
	} else if ( saved ) {
		barStatus = 'saved';
	}

	const details = (
		<DetailsCard
			draft={ draft }
			errors={ errors }
			onChange={ change }
			units={ boot.units }
			isNew={ isNew }
			disabled={ saving }
			linked={ linked }
			item={ item }
			addonFields={ shownFields }
			addonErrors={ addonErrors }
			onAddonChange={ changeExtra }
		/>
	);

	let headerMeta;
	if ( isNew ) {
		headerMeta = [
			__(
				'Stock, stock history and products appear after you save',
				'kishkin-stocker'
			),
		];
	} else if ( linked ) {
		headerMeta = [
			createInterpolateElement(
				__( 'Ready units of <product />', 'kishkin-stocker' ),
				{
					product: item.product?.edit_url ? (
						<a href={ item.product.edit_url }>
							{ item.product.name }
						</a>
					) : (
						<span>
							{ item.product?.name ?? `#${ item.product_id }` }
						</span>
					),
				}
			),
			countingLabel( item.product?.stock_mode ),
		];
	} else {
		const usedIn = sprintf(
			/* translators: %d: number of products. */
			_n(
				'Used in %d product',
				'Used in %d products',
				item.products_count,
				'kishkin-stocker'
			),
			item.products_count
		);
		headerMeta = [
			sprintf(
				/* translators: %s: unit. */
				__( 'Unit: %s', 'kishkin-stocker' ),
				unitLabel( item.unit, boot.units ?? [] )
			),
			item.sku
				? sprintf(
						/* translators: %s: SKU. */
						__( 'SKU %s', 'kishkin-stocker' ),
						item.sku
					)
				: null,
			item.products_count > 0 ? (
				<a
					className="ks-link"
					href="#ks-used-in"
					onClick={ ( event ) => {
						const target = document.getElementById( 'ks-used-in' );
						if ( target ) {
							event.preventDefault();
							target.scrollIntoView( { block: 'start' } );
							target.focus?.( { preventScroll: true } );
						}
					} }
				>
					{ usedIn }
				</a>
			) : (
				usedIn
			),
		].filter( Boolean );
	}

	let headerActions = null;
	if ( ! isNew && linked ) {
		headerActions = (
			<>
				{ canMake && (
					<Button
						__next40pxDefaultSize
						variant="primary"
						onClick={ openMake }
					>
						{ __( 'Make units', 'kishkin-stocker' ) }
					</Button>
				) }
				{ 'active' === item.status && (
					<Button
						__next40pxDefaultSize
						variant={ canMake ? 'secondary' : 'primary' }
						onClick={ () => adjust.open( { item } ) }
					>
						{ __( 'Adjust stock', 'kishkin-stocker' ) }
					</Button>
				) }
				<DropdownMenu
					icon={ <MoreIcon /> }
					label={ __(
						'More actions for this material',
						'kishkin-stocker'
					) }
					toggleProps={ { __next40pxDefaultSize: true } }
					controls={ [
						{
							title: __(
								'View stock history',
								'kishkin-stocker'
							),
							onClick: () =>
								navigate(
									{ module: 'stock', view: 'history' },
									{ query: { item_id: item.id } }
								),
						},
					] }
				/>
			</>
		);
	} else if ( ! isNew ) {
		headerActions = (
			<>
				{ 'active' === item.status && (
					<>
						<Button
							__next40pxDefaultSize
							variant="secondary"
							onClick={ () =>
								adjust.open( { item, kind: 'adjust' } )
							}
						>
							{ __( 'Adjust stock', 'kishkin-stocker' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="primary"
							onClick={ () =>
								adjust.open( { item, kind: 'receive' } )
							}
						>
							{ __( 'Receive', 'kishkin-stocker' ) }
						</Button>
					</>
				) }
				<DropdownMenu
					icon={ <MoreIcon /> }
					label={ __(
						'More actions for this material',
						'kishkin-stocker'
					) }
					toggleProps={ { __next40pxDefaultSize: true } }
					controls={ [
						{
							title: __( 'Duplicate', 'kishkin-stocker' ),
							onClick: () =>
								navigate(
									{
										module: 'stock',
										view: 'item',
										id: 'new',
									},
									{ query: { duplicate: item.id } }
								),
						},
						{
							title: __(
								'View stock history',
								'kishkin-stocker'
							),
							onClick: () =>
								navigate(
									{ module: 'stock', view: 'history' },
									{ query: { item_id: item.id } }
								),
						},
						{
							title:
								'active' === item.status
									? __( 'Archive', 'kishkin-stocker' )
									: __( 'Restore', 'kishkin-stocker' ),
							onClick: () => setConfirmStatus( true ),
						},
					] }
				/>
			</>
		);
	}

	return (
		<>
			<PageHeader
				title={ title }
				crumbs={ [ itemsCrumb(), { label: title } ] }
				pill={ isNew ? null : <ItemStatusPill item={ item } /> }
				meta={ headerMeta }
				actions={ headerActions }
			/>
			<InlineNotices />
			{ isNew ? (
				<div className="ks-stack ks-new-item">
					{ duplicateMissing && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'The material you tried to duplicate couldn’t be found — it may have been deleted. Starting a blank material instead.',
								'kishkin-stocker'
							) }
						</Notice>
					) }
					{ details }
					<Notice status="info" isDismissible={ false }>
						{ __(
							'After you create the material you can receive its first delivery and add it to products.',
							'kishkin-stocker'
						) }
					</Notice>
				</div>
			) : (
				<div className="ks-detail ks-detail--material">
					<div className="ks-detail__main ks-stack">
						{ details }
						<HistoryCard item={ item } />
					</div>
					<div className="ks-detail__side ks-stack">
						<StockCard item={ item } />
						{ linked ? (
							<ProductCard item={ item } />
						) : (
							<UsedInCard item={ item } />
						) }
						<ExtensionPanels item={ item } />
					</div>
				</div>
			) }
			<SaveBar
				status={ barStatus }
				onSave={ save }
				onCancel={ cancel }
				isSaving={ saving }
				saveLabel={
					isNew
						? __( 'Create material', 'kishkin-stocker' )
						: __( 'Save', 'kishkin-stocker' )
				}
			/>
			{ making && (
				<Modal
					title={ sprintf(
						/* translators: %s: product name. */
						__( 'Make units of %s', 'kishkin-stocker' ),
						item.product?.name ?? item.name
					) }
					onRequestClose={ () => ! makeBusy && setMaking( false ) }
					shouldCloseOnClickOutside={ ! makeBusy }
					size="medium"
				>
					<MakeUnitsForm
						productId={ item.product_id }
						productName={ item.product?.name ?? item.name }
						onClose={ () => setMaking( false ) }
						onBusyChange={ setMakeBusy }
						showName={ false }
					/>
				</Modal>
			) }
			{ confirmStatus && (
				<ConfirmDialog
					title={
						'active' === item.status
							? /* translators: %s: stock item name. */ sprintf(
									__( 'Archive %s?', 'kishkin-stocker' ),
									item.name
								)
							: /* translators: %s: stock item name. */ sprintf(
									__( 'Restore %s?', 'kishkin-stocker' ),
									item.name
								)
					}
					confirmLabel={
						'active' === item.status
							? __( 'Archive', 'kishkin-stocker' )
							: __( 'Restore', 'kishkin-stocker' )
					}
					isDestructive={ 'active' === item.status }
					onCancel={ () => setConfirmStatus( false ) }
					onConfirm={ toggleStatus }
				>
					{ 'active' === item.status
						? __(
								'The material remains in stock history and past orders. Products that use it count it as out of stock. It no longer appears in material search. Restore it using the Archived filter.',
								'kishkin-stocker'
							)
						: __(
								'The material appears in material search again.',
								'kishkin-stocker'
							) }
				</ConfirmDialog>
			) }
		</>
	);
}

function NewItem( { duplicateId } ) {
	const source = useRecord( 'item', duplicateId );
	// A new component starts on the unit used last (R11); the global default unit setting is gone.
	const { lastUnit } = useLastUnit();

	if ( source.isLoading ) {
		return <ItemSkeleton />;
	}

	// A duplicate source that failed to load (deleted between the "Duplicate" click and this render, or any
	// other read failure) falls back to a blank draft below; `duplicateMissing` tells `ItemEditor` to say so
	// instead of silently opening an empty form (J4).
	const duplicateMissing = null !== duplicateId && ! source.record;
	const draft = source.record
		? duplicateDraft( source.record )
		: emptyDraft( lastUnit );

	return (
		<ItemEditor
			key={ duplicateId ?? 'new' }
			item={ null }
			initialDraft={ draft }
			duplicateMissing={ duplicateMissing }
		/>
	);
}

function ExistingItem( { id } ) {
	const { record, isLoading, error, retry } = useRecord( 'item', id );

	if ( ! record && isLoading ) {
		return <ItemSkeleton />;
	}

	if ( ! record && 'stocker_not_found' === errorCode( error ) ) {
		return <ItemNotFound />;
	}

	if ( ! record ) {
		return (
			<>
				<PageHeader
					title={ __( 'Material', 'kishkin-stocker' ) }
					crumbs={ [
						itemsCrumb(),
						{ label: __( 'Material', 'kishkin-stocker' ) },
					] }
				/>
				<Notice
					status="error"
					isDismissible={ false }
					actions={ [
						{
							label: __( 'Retry', 'kishkin-stocker' ),
							onClick: retry,
						},
					] }
				>
					<strong>
						{ __(
							'This material couldn’t load.',
							'kishkin-stocker'
						) }
					</strong>{ ' ' }
					{ errorMessage(
						error,
						__(
							'Check your connection, then retry.',
							'kishkin-stocker'
						)
					) }
				</Notice>
			</>
		);
	}

	return (
		<ItemEditor
			key={ record.id }
			item={ record }
			initialDraft={ draftFromItem( record ) }
		/>
	);
}

export default function ItemScreen() {
	const { resolution, query } = useRouter();

	if ( 'new' === resolution.id ) {
		const duplicate = /^[1-9]\d*$/.test( query.duplicate ?? '' )
			? Number( query.duplicate )
			: null;
		return <NewItem duplicateId={ duplicate } />;
	}

	if ( 'number' !== typeof resolution.id ) {
		return <ItemNotFound />;
	}

	return <ExistingItem id={ resolution.id } />;
}
