/**
 * Step 2 (UX §6): pick a product (or create a sample one) and fill its recipe in the same table as the Recipe tab,
 * with the live "You can make N" line. "Next" saves the lines.
 */

/**
 * WordPress dependencies
 */
import { Button, ComboboxControl, Notice } from '@wordpress/components';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	hasLines,
	parseLines,
	previewLines,
	serializeLines,
} from '../../product-panel/lines';
import RecipeSummary from '../../product-panel/recipe-summary';
import RequirementsEditor from '../../product-panel/requirements-editor';
import {
	createSampleProduct,
	listMaterials,
	readRecipe,
	saveRecipe,
	searchProducts,
} from '../api';

// Product types a recipe can be saved on; the picker offers nothing else (grouped, external, bundles).
const RECIPE_TYPES = [ 'simple', 'variable' ];

function ProductPicker( { product, onChange } ) {
	const [ input, setInput ] = useState( '' );
	const [ results, setResults ] = useState( [] );

	useEffect( () => {
		let active = true;
		const timer = setTimeout( () => {
			searchProducts( input ).then(
				( rows ) =>
					active && Array.isArray( rows ) && setResults( rows ),
				() => active && setResults( [] )
			);
		}, 250 );

		return () => {
			active = false;
			clearTimeout( timer );
		};
	}, [ input ] );

	const options = results
		.filter( ( row ) => RECIPE_TYPES.includes( row.type ) )
		.map( ( row ) => ( {
			value: String( row.id ),
			label: row.name,
		} ) );

	if (
		product &&
		! options.some( ( o ) => o.value === String( product.id ) )
	) {
		options.unshift( { value: String( product.id ), label: product.name } );
	}

	return (
		<ComboboxControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ __( 'Product', 'kishkin-stocker' ) }
			value={ product ? String( product.id ) : null }
			options={ options }
			onFilterValueChange={ setInput }
			onChange={ ( value ) =>
				onChange(
					results.find( ( row ) => String( row.id ) === value ) ??
						null
				)
			}
			placeholder={ __( 'Type to find a product', 'kishkin-stocker' ) }
		/>
	);
}

export default function RecipeStep( {
	boot,
	product,
	onProduct,
	lines,
	onLines,
	known,
	onKnown,
	registerNext,
} ) {
	const globals = useMemo(
		() => ( {
			restNamespace: boot.restNamespace,
			units: boot.units,
			itemUrl: boot.urls.item,
		} ),
		[ boot ]
	);
	const setKnown = onKnown;
	// The product whose stored recipe `lines` hold: Next and the table wait for the chosen product to match it.
	const [ loadedFor, setLoadedFor ] = useState( null );
	const [ readFailed, setReadFailed ] = useState( false );
	const [ failure, setFailure ] = useState( '' );
	const ready = null !== product && loadedFor === product.id;
	const preview = useMemo(
		() => previewLines( lines, known ),
		[ lines, known ]
	);

	// The components known so far: everything that can go in a recipe, for the stock and "Enough for" columns.
	useEffect( () => {
		listMaterials().then(
			( rows ) =>
				Array.isArray( rows ) &&
				setKnown( ( current ) => ( {
					...Object.fromEntries(
						rows.map( ( row ) => [ row.id, row ] )
					),
					...current,
				} ) ),
			() => {}
		);
	}, [ setKnown ] );

	// A product chosen (or created) brings its stored recipe. The previous product's lines go first, so they can
	// never be saved onto the new one.
	useEffect( () => {
		onLines( [] );
		setLoadedFor( null );
		setReadFailed( false );

		if ( ! product ) {
			return undefined;
		}

		let active = true;
		readRecipe( product.id ).then(
			( data ) => {
				if ( ! active ) {
					return;
				}

				const items = {};
				const rows = ( data.lines ?? [] ).map( ( row ) => {
					if ( row.item ) {
						items[ row.item_id ] = { id: row.item_id, ...row.item };
					}

					return { item_id: row.item_id, quantity: row.quantity };
				} );

				setKnown( ( current ) => ( { ...current, ...items } ) );
				onLines( rows );
				setLoadedFor( product.id );
			},
			() => {
				if ( active ) {
					setReadFailed( true );
					setFailure(
						__(
							'That recipe couldn’t be read. Try again.',
							'kishkin-stocker'
						)
					);
				}
			}
		);

		return () => {
			active = false;
		};
	}, [ product?.id ] ); // eslint-disable-line react-hooks/exhaustive-deps

	registerNext( async () => {
		setFailure( '' );

		if ( ! product ) {
			setFailure(
				__(
					'Choose a product, or create a sample product.',
					'kishkin-stocker'
				)
			);
			return false;
		}

		if ( ! ready ) {
			setFailure(
				readFailed
					? __(
							'That recipe couldn’t be read. Try again.',
							'kishkin-stocker'
						)
					: __(
							'Wait until the recipe has loaded, then try again.',
							'kishkin-stocker'
						)
			);
			return false;
		}

		if ( preview.invalid || ! hasLines( lines ) ) {
			setFailure(
				__(
					'Add at least one material with a valid amount.',
					'kishkin-stocker'
				)
			);
			return false;
		}

		try {
			await saveRecipe(
				product.id,
				parseLines( serializeLines( lines ) )
			);
		} catch ( error ) {
			setFailure(
				'string' === typeof error?.message
					? error.message
					: __(
							'The recipe couldn’t be saved. Try again.',
							'kishkin-stocker'
						)
			);
			return false;
		}

		return true;
	} );

	const createSample = async () => {
		setFailure( '' );

		try {
			onProduct(
				await createSampleProduct(
					__( 'My first product', 'kishkin-stocker' )
				)
			);
		} catch ( error ) {
			setFailure(
				'string' === typeof error?.message
					? error.message
					: __(
							'The product couldn’t be created. Try again.',
							'kishkin-stocker'
						)
			);
		}
	};

	return (
		<div className="ks-wizard__step">
			<h2>{ __( 'What is it made of?', 'kishkin-stocker' ) }</h2>
			<p className="description">
				{ __(
					'Pick a product and say how much of each material one unit uses.',
					'kishkin-stocker'
				) }
			</p>
			{ failure && (
				<Notice status="error" isDismissible={ false }>
					{ failure }
				</Notice>
			) }
			<div className="ks-wizard__picker">
				<ProductPicker product={ product } onChange={ onProduct } />
				<Button variant="link" onClick={ createSample }>
					{ __( 'Create a sample product', 'kishkin-stocker' ) }
				</Button>
			</div>
			{ ready && (
				<div className="stocker-product-panel ks-wizard__recipe">
					{ lines.length > 0 && (
						<RequirementsEditor
							lines={ lines }
							itemsById={ known }
							preview={ preview }
							onChange={ onLines }
							onKnownItem={ ( item ) =>
								setKnown( ( current ) => ( {
									...current,
									[ item.id ]: item,
								} ) )
							}
							globals={ globals }
						/>
					) }
					<div className="ks-recipe-actions">
						<Button
							variant="secondary"
							onClick={ () =>
								onLines( [
									...lines,
									{ item_id: 0, quantity: '1' },
								] )
							}
						>
							{ __( 'Add material', 'kishkin-stocker' ) }
						</Button>
					</div>
					<RecipeSummary
						preview={ preview }
						itemsById={ known }
						units={ boot.units }
						lineCount={ lines.length }
						mode="items"
						after={ null }
					/>
				</div>
			) }
		</div>
	);
}
