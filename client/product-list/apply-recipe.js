/**
 * "Apply recipe from…" on the Products list (UX §3.3): pick the product to copy from, choose Replace or Add missing,
 * see "N products will change" from a dry run, then apply it to the selected products through
 * `POST stocker/v1/compositions/copy`. The stock counting mode is never copied.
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

export const MAX_TARGETS = 500;
const COPY_PATH = '/stocker/v1/compositions/copy';
const SHOWN_CHANGES = 10;

function SourcePicker( { source, onChange } ) {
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
	}, [ input ] );

	const options = results.map( ( row ) => ( {
		value: String( row.id ),
		label: row.name,
	} ) );

	if (
		source &&
		! options.some( ( o ) => o.value === String( source.id ) )
	) {
		options.unshift( { value: String( source.id ), label: source.name } );
	}

	return (
		<ComboboxControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ __( 'Apply the recipe of', 'kishkin-stocker' ) }
			value={ source ? String( source.id ) : null }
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

function request( sourceId, ids, mode, dryRun, preview ) {
	return apiFetch( {
		path: COPY_PATH,
		method: 'POST',
		data: {
			source_id: sourceId,
			target_ids: ids,
			mode,
			dry_run: dryRun,
			// Apply saves only what the preview showed: the server compares these under its locks.
			...( preview
				? {
						fingerprints: preview.fingerprints ?? {},
						source_fingerprint: preview.source_fingerprint ?? '',
					}
				: {} ),
		},
	} );
}

/**
 * @param {Object}   props
 * @param {number[]} props.ids     The selected products.
 * @param {Function} props.onClose Closes the dialog; `( applied: boolean )`.
 */
export default function ApplyRecipe( { ids, onClose } ) {
	const [ source, setSource ] = useState( null );
	const [ mode, setMode ] = useState( 'replace' );
	const [ preview, setPreview ] = useState( null );
	const [ failure, setFailure ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ applied, setApplied ] = useState( null );
	const tooMany = ids.length > MAX_TARGETS;

	useEffect( () => {
		setPreview( null );
		setFailure( '' );

		if ( ! source || tooMany || ids.length < 1 ) {
			return undefined;
		}

		let active = true;
		request( source.id, ids, mode, true ).then(
			( data ) => active && setPreview( data ),
			() =>
				active &&
				setFailure(
					__(
						'The changes couldn’t be previewed. Try again.',
						'kishkin-stocker'
					)
				)
		);

		return () => {
			active = false;
		};
	}, [ source, mode, ids, tooMany ] );

	const apply = () => {
		setBusy( true );
		request( source.id, ids, mode, false, preview ).then(
			( data ) => {
				setBusy( false );
				setApplied( data );
			},
			() => {
				setBusy( false );
				setFailure(
					__(
						'The recipe couldn’t be applied. Try again.',
						'kishkin-stocker'
					)
				);
			}
		);
	};

	const changed = preview?.changed ?? [];
	const failed = preview?.failed ?? [];

	if ( applied ) {
		return (
			<Modal
				title={ __( 'Apply recipe from…', 'kishkin-stocker' ) }
				onRequestClose={ () => onClose( true ) }
				size="medium"
				className="ks-apply"
				overlayClassName="ks-apply-overlay"
			>
				<div className="ks-apply__body">
					<p aria-live="polite">
						{ sprintf(
							/* translators: %d: number of products whose recipe changed. */
							_n(
								'The recipe was applied to %d product.',
								'The recipe was applied to %d products.',
								applied.changed.length,
								'kishkin-stocker'
							),
							applied.changed.length
						) }
					</p>
					{ applied.failed.length > 0 && (
						<Notice status="warning" isDismissible={ false }>
							{ sprintf(
								/* translators: %d: number of products that were not changed. */
								_n(
									'%d product was not changed because it changed meanwhile or can’t hold a recipe.',
									'%d products were not changed because they changed meanwhile or can’t hold a recipe.',
									applied.failed.length,
									'kishkin-stocker'
								),
								applied.failed.length
							) }
						</Notice>
					) }
					<div className="ks-dialog-actions">
						<Button
							__next40pxDefaultSize
							variant="primary"
							onClick={ () => onClose( true ) }
						>
							{ __( 'Done', 'kishkin-stocker' ) }
						</Button>
					</div>
				</div>
			</Modal>
		);
	}

	return (
		<Modal
			title={ __( 'Apply recipe from…', 'kishkin-stocker' ) }
			onRequestClose={ () => onClose( false ) }
			size="large"
			className="ks-apply"
			overlayClassName="ks-apply-overlay"
			focusOnMount="firstContentElement"
		>
			<div className="ks-apply__body">
				{ ids.length < 1 && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'Select the products first, then choose this action.',
							'kishkin-stocker'
						) }
					</Notice>
				) }
				{ tooMany && (
					<Notice status="error" isDismissible={ false }>
						{ sprintf(
							/* translators: %d: most products one action takes. */
							__(
								'Select at most %d products at a time.',
								'kishkin-stocker'
							),
							MAX_TARGETS
						) }
					</Notice>
				) }
				<p>
					{ sprintf(
						/* translators: %d: number of selected products. */
						_n(
							'%d product is selected.',
							'%d products are selected.',
							ids.length,
							'kishkin-stocker'
						),
						ids.length
					) }
				</p>
				<SourcePicker source={ source } onChange={ setSource } />
				<RadioControl
					label={ __(
						'What to do with their current recipes',
						'kishkin-stocker'
					) }
					selected={ mode }
					options={ [
						{
							value: 'replace',
							label: __( 'Replace them', 'kishkin-stocker' ),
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
				{ preview && (
					<div className="ks-apply__diff" aria-live="polite">
						<p>
							<strong>
								{ sprintf(
									/* translators: %d: number of products that will change. */
									_n(
										'%d product will change.',
										'%d products will change.',
										changed.length,
										'kishkin-stocker'
									),
									changed.length
								) }
							</strong>{ ' ' }
							{ preview.unchanged > 0 &&
								sprintf(
									/* translators: %d: number of products that already have this recipe. */
									_n(
										'%d product already has it.',
										'%d products already have it.',
										preview.unchanged,
										'kishkin-stocker'
									),
									preview.unchanged
								) }
						</p>
						{ changed.length > 0 && (
							<ul>
								{ changed
									.slice( 0, SHOWN_CHANGES )
									.map( ( row ) => (
										<li key={ row.product_id }>
											{ sprintf(
												/* translators: 1: product name, 2: components before, 3: components after. */
												__(
													'%1$s: %2$d → %3$d materials',
													'kishkin-stocker'
												),
												row.name,
												row.before.lines.length,
												row.after.lines.length
											) }
										</li>
									) ) }
								{ changed.length > SHOWN_CHANGES && (
									<li>
										{ sprintf(
											/* translators: %d: number of further products. */
											_n(
												'and %d more product',
												'and %d more products',
												changed.length - SHOWN_CHANGES,
												'kishkin-stocker'
											),
											changed.length - SHOWN_CHANGES
										) }
									</li>
								) }
							</ul>
						) }
						{ failed.length > 0 && (
							<p className="ks-muted">
								{ sprintf(
									/* translators: %d: number of products that can't be changed. */
									_n(
										'%d product can’t be changed (it can’t hold a recipe).',
										'%d products can’t be changed (they can’t hold a recipe).',
										failed.length,
										'kishkin-stocker'
									),
									failed.length
								) }
							</p>
						) }
						<p className="ks-muted">
							{ __(
								'Stock counting isn’t copied. Nothing changes until you apply.',
								'kishkin-stocker'
							) }
						</p>
					</div>
				) }
				<div className="ks-dialog-actions">
					<Button
						__next40pxDefaultSize
						variant="secondary"
						onClick={ () => onClose( false ) }
					>
						{ __( 'Cancel', 'kishkin-stocker' ) }
					</Button>
					<Button
						__next40pxDefaultSize
						variant="primary"
						isBusy={ busy }
						disabled={ busy || ! preview || changed.length < 1 }
						accessibleWhenDisabled
						onClick={ apply }
					>
						{ __( 'Apply recipe', 'kishkin-stocker' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}
