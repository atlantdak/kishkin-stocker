/**
 * One variation's recipe block (UX §3.2): Same as base / Base + extra / Own recipe, with a table only for the last two.
 * The counting mode is the product's (R12): it is chosen once on the parent's Recipe tab.
 */

/**
 * WordPress dependencies
 */
import { Button, SelectControl } from '@wordpress/components';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	effectiveLines,
	hasLines as computeHasLines,
	parseLines,
	previewLines,
	serializeLines,
} from './lines';
import { backordersOffNote } from './product-panel';
import RecipeSummary from './recipe-summary';
import RequirementsEditor from './requirements-editor';
import { ProductPanelSections } from './sections';
import { afterSaving, displayedMode } from './stock-mode-model';
import { lockStockField } from './stock-field';
import StockerMark from './stocker-mark';

function modeHelp( mode ) {
	return {
		inherit: __(
			'Uses the base recipe from the Recipe tab.',
			'kishkin-stocker'
		),
		extend: __(
			'Uses the base recipe plus the materials listed here. Example: 30 ml bottle = base + Alcohol 21 ml + Bottle 30 ml.',
			'kishkin-stocker'
		),
		override: __(
			'Ignores the base recipe and uses only the materials listed here.',
			'kishkin-stocker'
		),
	}[ mode ];
}

function setField( container, selector, value ) {
	const input = container.querySelector( selector );
	if ( input ) {
		input.value = value;
		// WooCommerce marks the variation as needing an update from bubbling change events.
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}
}

export default function VariationPanel( { container, config, globals } ) {
	const [ mode, setMode ] = useState( config.mode ?? 'inherit' );
	const [ own, setOwn ] = useState( config.lines );
	const [ parent, setParent ] = useState( () =>
		parseLines(
			document.getElementById( 'stocker_requirements' )?.value ?? '[]'
		)
	);
	const [ known, setKnown ] = useState( () =>
		Object.fromEntries( config.items.map( ( item ) => [ item.id, item ] ) )
	);
	const effective = useMemo(
		() => effectiveLines( mode, parent, own ),
		[ mode, parent, own ]
	);
	const preview = useMemo(
		() => previewLines( effective, known ),
		[ effective, known ]
	);
	const ownPreview = useMemo(
		() => previewLines( own, known ),
		[ own, known ]
	);

	// The product's counting mode picked on the parent in this session, if any.
	const [ picked, setPicked ] = useState( null );
	const hasLines = computeHasLines( effective );
	const stockMode = displayedMode( {
		picked,
		stored: !! config.stockModeStored,
		storedMode: config.stockMode ?? 'off',
		hasLines,
	} );
	const stockArgs = {
		mode: stockMode,
		hasLines,
		buildable: preview.invalid ? null : preview.buildable,
		countingAtLoad: !! config.counting,
		ready: config.ready ?? null,
		currentStock: config.currentStock ?? null,
	};
	const after = afterSaving( { ...stockArgs, readyFromStock: true } );

	useEffect( () => {
		const onMode = ( event ) =>
			setPicked(
				[ 'off', 'items', 'ready_and_items' ].includes( event.detail )
					? event.detail
					: null
			);
		document.addEventListener( 'stocker:parent-mode', onMode );
		return () =>
			document.removeEventListener( 'stocker:parent-mode', onMode );
	}, [] );

	useEffect( () => {
		const onParent = ( event ) =>
			setParent( Array.isArray( event.detail ) ? event.detail : [] );
		document.addEventListener( 'stocker:parent-lines', onParent );
		return () =>
			document.removeEventListener( 'stocker:parent-lines', onParent );
	}, [] );

	useEffect( () => {
		lockStockField(
			container.querySelector(
				`input[name="variable_stock[${ config.loop }]"]`
			),
			after.counts
		);
	}, [ container, config.loop, after.counts ] );

	const markDirty = () => {
		setField( container, '.stocker-variation-dirty', '1' );
	};

	const changeMode = ( next ) => {
		setMode( next );
		markDirty();
		setField( container, '.stocker-variation-mode', next );
	};

	const changeOwn = ( next ) => {
		setOwn( next );
		markDirty();
		setField(
			container,
			'.stocker-variation-lines',
			serializeLines( next )
		);
	};

	return (
		<div className="ks-variation">
			<h4 className="ks-variation__title">
				<StockerMark />
				{ __(
					'Recipe for this variation · Stocker',
					'kishkin-stocker'
				) }
			</h4>
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				className="ks-w-m"
				label={ __( 'Recipe for this variation', 'kishkin-stocker' ) }
				hideLabelFromVision
				value={ mode }
				onChange={ changeMode }
				help={ modeHelp( mode ) }
				options={ [
					{
						value: 'inherit',
						label: __( 'Same as base', 'kishkin-stocker' ),
					},
					{
						value: 'extend',
						label: __(
							'Base + extra materials',
							'kishkin-stocker'
						),
					},
					{
						value: 'override',
						label: __( 'Own recipe only', 'kishkin-stocker' ),
					},
				] }
			/>
			{ 'inherit' !== mode && (
				<>
					{ own.length > 0 && (
						<RequirementsEditor
							lines={ own }
							itemsById={ known }
							preview={ ownPreview }
							onChange={ changeOwn }
							onKnownItem={ ( item ) =>
								setKnown( { ...known, [ item.id ]: item } )
							}
							globals={ globals }
						/>
					) }
					<div>
						<Button
							variant="secondary"
							size="compact"
							onClick={ () =>
								changeOwn( [
									...own,
									{ item_id: 0, quantity: '1' },
								] )
							}
						>
							{ __( 'Add material', 'kishkin-stocker' ) }
						</Button>
					</div>
				</>
			) }
			<RecipeSummary
				preview={ preview }
				itemsById={ known }
				units={ globals.units ?? [] }
				lineCount={ effective.length }
				mode={ stockMode }
				after={ after }
				currentStock={ config.currentStock ?? null }
			/>
			<ProductPanelSections
				productId={ config.productId }
				parentId={ config.parentId }
				kind="variation"
				lines={ effective }
				ownLines={ own }
				variationMode={ mode }
				stockMode={ stockMode }
				itemsById={ known }
				preview={ preview }
			/>
			{ config.backordersOff && after.counts && (
				<p className="ks-panel-note">{ backordersOffNote() }</p>
			) }
		</div>
	);
}
