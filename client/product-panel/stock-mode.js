/**
 * The stock counting control of a product or variation panel (D9: Off, From components, Ready + components), the
 * ready units row and the transition notice (spec §7).
 */

/**
 * WordPress dependencies
 */
import { Button, CheckboxControl, Notice } from '@wordpress/components';
import { createInterpolateElement, useId } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { modeOptions, readyCheckboxLabel } from './stock-mode-model';

export default function StockMode( {
	config,
	globals,
	mode,
	onMode,
	readyFromStock,
	onReadyFromStock,
	hasLines,
	notice,
	after,
	onTurnOff,
	alwaysShow = false,
	mixed = false,
} ) {
	const options = modeOptions();
	const name = useId();
	const savedReady =
		config.stockModeStored &&
		'ready_and_items' === config.stockMode &&
		config.ready;

	let readyRow = null;
	if ( hasLines && 'ready_and_items' === mode ) {
		readyRow = savedReady
			? createInterpolateElement(
					sprintf(
						/* translators: %d: ready units. */
						__(
							'Ready units: <strong>%d</strong> · <a>Make units in Stocker</a>',
							'kishkin-stocker'
						),
						config.ready.units
					),
					{
						strong: <strong />,
						a: (
							// eslint-disable-next-line jsx-a11y/anchor-has-content
							<a
								className="ks-link"
								href={ `${ globals.itemUrl }${ config.ready.itemId }` }
							/>
						),
					}
				)
			: createInterpolateElement(
					sprintf(
						/* translators: %d: ready units after saving. */
						__(
							'Ready units after saving: <strong>%d</strong>',
							'kishkin-stocker'
						),
						after.ready
					),
					{ strong: <strong /> }
				);
	}

	return (
		<div className="ks-stock-mode">
			{ ( alwaysShow || hasLines ) && (
				<fieldset className="ks-mode">
					<legend>
						{ __( 'Stock counting', 'kishkin-stocker' ) }
					</legend>
					<ul className="ks-mode__options">
						{ options.map( ( { value, label, help } ) => (
							<li key={ value }>
								<input
									type="radio"
									id={ `${ name }-${ value }` }
									name={ name }
									value={ value }
									checked={ ! mixed && mode === value }
									onChange={ () => onMode( value ) }
									aria-describedby={ `${ name }-${ value }-help` }
								/>
								<label htmlFor={ `${ name }-${ value }` }>
									{ label }
								</label>
								<span
									className="ks-mode__help"
									id={ `${ name }-${ value }-help` }
								>
									{ help }
								</span>
							</li>
						) ) }
					</ul>
					{ mixed && (
						<p className="description">
							{ __(
								'Mixed: the variations are counted differently. Choose one to apply it to all of them.',
								'kishkin-stocker'
							) }
						</p>
					) }
				</fieldset>
			) }
			{ readyRow && <p className="ks-ready-row">{ readyRow }</p> }
			{ notice && (
				<Notice
					status={ notice.tone }
					isDismissible={ false }
					className="ks-stock-notice"
					spokenMessage={ notice.text }
				>
					<p>{ notice.text }</p>
					{ notice.offerCheckbox && (
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ readyCheckboxLabel(
								config.currentStock,
								config.ready ?? null
							) }
							checked={ readyFromStock }
							onChange={ onReadyFromStock }
						/>
					) }
					{ notice.offerReadyButton && (
						<Button
							__next40pxDefaultSize
							variant="secondary"
							onClick={ () => {
								onReadyFromStock( true );
								onMode( 'ready_and_items' );
							} }
						>
							{ sprintf(
								/* translators: %d: current stock quantity of the product. */
								_n(
									'Count %d current unit as ready stock',
									'Count %d current units as ready stock',
									config.currentStock,
									'kishkin-stocker'
								),
								config.currentStock
							) }
						</Button>
					) }
					{ notice.offerTurnOff && (
						<>
							<Button
								__next40pxDefaultSize
								variant="secondary"
								onClick={ onTurnOff }
							>
								{ __(
									'Turn off stock management',
									'kishkin-stocker'
								) }
							</Button>
							<p className="ks-muted">
								{ __(
									'WooCommerce then shows In stock or Out of stock instead of a quantity.',
									'kishkin-stocker'
								) }
							</p>
						</>
					) }
				</Notice>
			) }
		</div>
	);
}
