/**
 * "Copy recipe from another product" (UX §3.3): pick a product, choose Replace or Add missing, see what changes, and
 * apply it to the recipe table. Nothing is written until the product is saved, so the dialog reads the other
 * product's stored recipe (`GET /products/{id}/requirements`) and merges it into the unsaved lines here, with the same
 * rules as the server's `POST /compositions/copy` (replace the lines, or add the components the product lacks).
 * The stock counting mode is never copied.
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	ComboboxControl,
	Modal,
	Notice,
	RadioControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { formatAmount } from '../shared/units';

/**
 * The lines the table has after a copy, by the same rules as the server.
 *
 * @param {Array}  current Lines now (rows with no component yet are dropped).
 * @param {Array}  source  Lines of the product copied from.
 * @param {string} mode    `replace` or `add_missing`.
 * @return {Array} New lines.
 */
export function copiedLines( current, source, mode ) {
	const copy = ( line ) => ( {
		item_id: line.item_id,
		quantity: line.quantity,
	} );

	if ( 'replace' === mode ) {
		return source.map( copy );
	}

	// Rows with no component chosen yet are not part of the recipe.
	const own = current.filter( ( line ) => line.item_id > 0 );
	const have = new Set( own.map( ( line ) => line.item_id ) );

	return [
		...own,
		...source.filter( ( line ) => ! have.has( line.item_id ) ).map( copy ),
	];
}

function ProductPicker( { currentId, product, onChange, restNamespace } ) {
	const [ input, setInput ] = useState( '' );
	const [ results, setResults ] = useState( [] );

	useEffect( () => {
		let active = true;
		const timer = setTimeout( () => {
			apiFetch( {
				path: addQueryArgs( '/wc/v3/products', {
					search: input,
					per_page: 20,
					status: 'any',
					orderby: 'title',
					order: 'asc',
				} ),
			} ).then(
				( rows ) =>
					active && Array.isArray( rows ) && setResults( rows ),
				() => active && setResults( [] )
			);
		}, 250 );

		return () => {
			active = false;
			clearTimeout( timer );
		};
	}, [ input, restNamespace ] );

	const options = results
		.filter( ( row ) => row.id !== currentId )
		.map( ( row ) => ( { value: String( row.id ), label: row.name } ) );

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
			label={ __( 'Copy from', 'kishkin-stocker' ) }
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

/**
 * @param {Object}   props
 * @param {number}   props.productId Product being edited.
 * @param {Array}    props.lines     The table's lines now.
 * @param {Object}   props.itemsById Components the table knows.
 * @param {Object}   props.globals   Panel globals (`restNamespace`, `units`).
 * @param {Function} props.onApply   `( lines, items )`: the new lines and the components they use.
 * @param {Function} props.onClose   Closes the dialog.
 */
export default function CopyRecipe( {
	productId,
	lines,
	itemsById,
	globals,
	onApply,
	onClose,
} ) {
	const units = globals.units ?? [];
	const [ product, setProduct ] = useState( null );
	const [ mode, setMode ] = useState( 'replace' );
	const [ source, setSource ] = useState( { lines: null, items: {} } );
	const [ failure, setFailure ] = useState( '' );

	useEffect( () => {
		if ( ! product ) {
			return undefined;
		}

		let active = true;
		setSource( { lines: null, items: {} } );
		setFailure( '' );
		apiFetch( {
			path: `/${ globals.restNamespace }/products/${ product.id }/requirements`,
		} ).then(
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

				setSource( { lines: rows, items } );
			},
			() =>
				active &&
				setFailure(
					__(
						'That recipe couldn’t be read. Try again.',
						'kishkin-stocker'
					)
				)
		);

		return () => {
			active = false;
		};
	}, [ product, globals.restNamespace ] );

	const next =
		null === source.lines ? null : copiedLines( lines, source.lines, mode );
	const known = { ...itemsById, ...source.items };
	const describe = ( rows ) =>
		rows
			.map( ( row ) => {
				const item = known[ row.item_id ];

				return item
					? `${ item.name } ${ formatAmount( row.quantity, item.unit, undefined, units ) }`
					: null;
			} )
			.filter( Boolean );
	const before = describe( lines.filter( ( line ) => line.item_id > 0 ) );
	const after = next ? describe( next ) : [];
	const unchanged =
		null !== next && JSON.stringify( before ) === JSON.stringify( after );

	return (
		<Modal
			title={ __(
				'Copy recipe from another product',
				'kishkin-stocker'
			) }
			onRequestClose={ onClose }
			size="medium"
			className="ks-copy"
			overlayClassName="ks-copy-overlay"
			focusOnMount="firstContentElement"
		>
			<div className="ks-copy__body">
				<ProductPicker
					currentId={ productId }
					product={ product }
					onChange={ setProduct }
					restNamespace={ globals.restNamespace }
				/>
				<RadioControl
					label={ __(
						'What to do with the current recipe',
						'kishkin-stocker'
					) }
					selected={ mode }
					options={ [
						{
							value: 'replace',
							label: __( 'Replace it', 'kishkin-stocker' ),
						},
						{
							value: 'add_missing',
							label: __(
								'Add the missing materials',
								'kishkin-stocker'
							),
						},
					] }
					onChange={ setMode }
				/>
				{ failure && (
					<Notice status="error" isDismissible={ false }>
						{ failure }
					</Notice>
				) }
				{ next && (
					<div className="ks-copy__diff" aria-live="polite">
						{ unchanged ? (
							<p>
								{ __(
									'This product has nothing to copy that the recipe doesn’t already have.',
									'kishkin-stocker'
								) }
							</p>
						) : (
							<>
								<p>
									{ sprintf(
										/* translators: %d: number of components in the recipe after the copy. */
										_n(
											'The recipe will have %d material:',
											'The recipe will have %d materials:',
											after.length,
											'kishkin-stocker'
										),
										after.length
									) }
								</p>
								<ul>
									{ after.map( ( text ) => (
										<li key={ text }>{ text }</li>
									) ) }
								</ul>
							</>
						) }
						<p className="ks-muted">
							{ __(
								'Nothing is saved until you update the product. Stock counting isn’t copied.',
								'kishkin-stocker'
							) }
						</p>
					</div>
				) }
				<div className="ks-dialog-actions">
					<Button
						__next40pxDefaultSize
						variant="secondary"
						onClick={ onClose }
					>
						{ __( 'Cancel', 'kishkin-stocker' ) }
					</Button>
					<Button
						__next40pxDefaultSize
						variant="primary"
						disabled={ ! next || unchanged }
						accessibleWhenDisabled
						onClick={ () => {
							onApply( next, source.items );
							onClose();
						} }
					>
						{ __( 'Copy recipe', 'kishkin-stocker' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}
