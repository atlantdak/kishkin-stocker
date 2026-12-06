/**
 * The Recipe tab's panel: the stock counting switch, the recipe table, "Add material" and "Copy recipe from another
 * product", and the live "You can make N" line. A variable parent shows the counting switch for all variations, the
 * base recipe and the Variations summary.
 */

/**
 * WordPress dependencies
 */
import { Button, CheckboxControl } from '@wordpress/components';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import CopyRecipe from './copy-recipe';
import PanelHeader from './panel-header';
import {
	hasLines as computeHasLines,
	parseLines,
	previewLines,
	serializeLines,
} from './lines';
import RecipeSummary from './recipe-summary';
import RequirementsEditor from './requirements-editor';
import { ProductPanelSections } from './sections';
import StockMode from './stock-mode';
import { turnOffManageStock, useReadyFromStock } from './stock-mode-actions';
import {
	afterSaving,
	displayedMode,
	transitionNotice,
} from './stock-mode-model';
import { lockStockField } from './stock-field';
import VariationsSummary from './variations-summary';

function writeHidden( id, value ) {
	const input = document.getElementById( id );
	if ( input ) {
		input.value = value;
	}
}

export function backordersOffNote() {
	return __(
		'Backorders are off for this product because Stocker is set to stop selling when materials run out. Its “Allow backorders” setting is kept for when you change that.',
		'kishkin-stocker'
	);
}

export default function ProductPanel( {
	config,
	globals,
	isVariable: initialIsVariable,
} ) {
	// `index.js` reads `#product-type` once at mount time, but that container stays in the DOM (WooCommerce
	// toggles it with show_if_simple/show_if_variable rather than remounting) — re-derive on every change
	// so switching the product type doesn't leave the panel on a stale value (J10).
	const [ isVariable, setIsVariable ] = useState( initialIsVariable );

	useEffect( () => {
		const select = document.getElementById( 'product-type' );
		if ( ! select ) {
			return undefined;
		}

		const onChange = () => setIsVariable( 'variable' === select.value );
		select.addEventListener( 'change', onChange );
		return () => select.removeEventListener( 'change', onChange );
	}, [] );

	const [ lines, setLines ] = useState( config.lines );
	const [ known, setKnown ] = useState( () =>
		Object.fromEntries( config.items.map( ( item ) => [ item.id, item ] ) )
	);
	const preview = useMemo(
		() => previewLines( lines, known ),
		[ lines, known ]
	);

	const [ copying, setCopying ] = useState( false );
	const [ picked, setPicked ] = useState( null );
	const [ productPicked, setProductPicked ] = useState( null );
	const [ variationsReady, setVariationsReady ] = useState( true );
	const [ readyFromStock, setReadyFromStock ] = useState( true );
	const hasLines = computeHasLines( lines );
	const mode = displayedMode( {
		picked,
		stored: !! config.stockModeStored,
		storedMode: config.stockMode ?? 'off',
		hasLines,
	} );
	const stockArgs = {
		mode,
		hasLines,
		buildable: preview.invalid ? null : preview.buildable,
		countingAtLoad: !! config.counting,
		ready: config.ready ?? null,
		currentStock: config.currentStock ?? null,
	};
	const after = afterSaving( { ...stockArgs, readyFromStock } );
	const notice = isVariable
		? null
		: transitionNotice( {
				...stockArgs,
				loadMode: config.stockMode ?? 'off',
				after,
			} );

	useEffect( () => {
		writeHidden( 'stocker_requirements', serializeLines( config.lines ) );
	}, [ config.lines ] );

	useEffect( () => {
		lockStockField(
			document.getElementById( '_stock' ),
			! isVariable && after.counts
		);
	}, [ after.counts, isVariable ] );

	const writeReadyFromStock = useCallback( ( fromStock, shown ) => {
		writeHidden( 'stocker_ready_from_stock', fromStock );
		writeHidden( 'stocker_ready_shown', shown );
	}, [] );

	useReadyFromStock( {
		picked,
		counting: !! config.counting,
		currentStock: config.currentStock ?? null,
		readyFromStock,
		write: writeReadyFromStock,
	} );

	const change = ( next ) => {
		setLines( next );
		writeHidden( 'stocker_requirements', serializeLines( next ) );
		writeHidden( 'stocker_requirements_dirty', '1' );
		document.dispatchEvent(
			new CustomEvent( 'stocker:parent-lines', {
				detail: parseLines( serializeLines( next ) ),
			} )
		);
	};

	const pick = ( next ) => {
		setPicked( next );
		writeHidden( 'stocker_stock_mode', next );
		writeHidden( 'stocker_requirements_dirty', '1' );
	};

	const turnOff = () =>
		turnOffManageStock( document.getElementById( '_manage_stock' ) );

	// Variable products: one counting mode for every variation (R12). The server applies it to each variation.
	const productMode = productPicked ?? config.productMode ?? 'off';
	const variations = config.variations ?? [];
	const offerVariationsReady =
		'ready_and_items' === productPicked &&
		variations.some(
			( variation ) => ! variation.counting && null !== variation.stock
		);

	useEffect( () => {
		if ( null === productPicked ) {
			return;
		}
		writeHidden(
			'stocker_ready_from_stock',
			'ready_and_items' === productPicked && variationsReady ? '1' : '0'
		);
	}, [ productPicked, variationsReady ] );

	const pickProductMode = ( next ) => {
		setProductPicked( next );
		writeHidden( 'stocker_product_mode', next );
		writeHidden( 'stocker_requirements_dirty', '1' );
		document.dispatchEvent(
			new CustomEvent( 'stocker:parent-mode', { detail: next } )
		);
	};

	const stockMode = ! isVariable && (
		<StockMode
			config={ config }
			globals={ globals }
			mode={ mode }
			onMode={ pick }
			readyFromStock={ readyFromStock }
			onReadyFromStock={ setReadyFromStock }
			hasLines={ hasLines }
			notice={ notice }
			after={ after }
			onTurnOff={ turnOff }
			alwaysShow
		/>
	);
	const table = lines.length > 0 && (
		<RequirementsEditor
			lines={ lines }
			itemsById={ known }
			preview={ preview }
			onChange={ change }
			onKnownItem={ ( item ) =>
				setKnown( ( current ) => ( { ...current, [ item.id ]: item } ) )
			}
			globals={ globals }
		/>
	);
	const actions = (
		<div className="ks-recipe-actions">
			<Button
				__next40pxDefaultSize
				variant="secondary"
				onClick={ () =>
					change( [ ...lines, { item_id: 0, quantity: '1' } ] )
				}
			>
				{ __( 'Add material', 'kishkin-stocker' ) }
			</Button>
			{ ! isVariable && (
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ () => setCopying( true ) }
				>
					{ __(
						'Copy recipe from another product',
						'kishkin-stocker'
					) }
				</Button>
			) }
		</div>
	);
	const copyDialog = copying && (
		<CopyRecipe
			productId={ config.productId }
			lines={ lines }
			itemsById={ known }
			globals={ globals }
			onApply={ ( next, items ) => {
				setKnown( ( current ) => ( { ...current, ...items } ) );
				change( next );
			} }
			onClose={ () => setCopying( false ) }
		/>
	);
	const sections = (
		<ProductPanelSections
			productId={ config.productId }
			parentId={ null }
			kind={ isVariable ? 'parent' : 'product' }
			lines={ lines }
			ownLines={ lines }
			variationMode={ null }
			stockMode={ mode }
			itemsById={ known }
			preview={ preview }
		/>
	);
	const backorders = ! isVariable && after.counts && config.backordersOff && (
		<p className="ks-panel-note">{ backordersOffNote() }</p>
	);
	const header = (
		<PanelHeader
			materialsUrl={ globals.materialsUrl }
			variable={ isVariable }
		/>
	);
	if ( ! isVariable ) {
		return (
			<div className="ks-panel ks-recipe">
				{ header }
				{ stockMode }
				{ ! globals.hasItems && 0 === lines.length && (
					<p className="description">
						{ __(
							'Materials are what your products are made of. Add a material, then type a name to create the first one.',
							'kishkin-stocker'
						) }
					</p>
				) }
				{ table }
				{ actions }
				<RecipeSummary
					preview={ preview }
					itemsById={ known }
					units={ globals.units ?? [] }
					lineCount={ lines.length }
					mode={ mode }
					after={ after }
					currentStock={ config.currentStock ?? null }
				/>
				{ sections }
				{ backorders }
				{ copyDialog }
			</div>
		);
	}

	return (
		<div className="ks-panel ks-recipe">
			{ header }
			<StockMode
				config={ config }
				globals={ globals }
				mode={ productMode }
				mixed={ 'mixed' === productMode }
				onMode={ pickProductMode }
				readyFromStock={ variationsReady }
				onReadyFromStock={ setVariationsReady }
				hasLines={ false }
				notice={ null }
				after={ after }
				onTurnOff={ turnOff }
				alwaysShow
			/>
			{ offerVariationsReady && (
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __(
						'Count the current stock of variations that are not counted yet as ready units',
						'kishkin-stocker'
					) }
					checked={ variationsReady }
					onChange={ setVariationsReady }
				/>
			) }
			<div>
				<h3>{ __( 'Base recipe', 'kishkin-stocker' ) }</h3>
				<p>
					{ __(
						'Materials every variation uses. A variation can use only this, add its own, or have its own recipe in the Variations tab.',
						'kishkin-stocker'
					) }
				</p>
			</div>
			{ table }
			<div className="ks-recipe-actions">
				<Button
					__next40pxDefaultSize
					variant="secondary"
					onClick={ () =>
						change( [ ...lines, { item_id: 0, quantity: '1' } ] )
					}
				>
					{ __( 'Add material', 'kishkin-stocker' ) }
				</Button>
			</div>
			<VariationsSummary variations={ variations } />
			{ sections }
		</div>
	);
}
