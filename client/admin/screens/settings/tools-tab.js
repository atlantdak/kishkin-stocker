/**
 * Settings → Tools (design v2 §2.1): one-off actions laid out like WooCommerce › Status › Tools, one row per tool with
 * its name and description on the left and its own button on the right; no Save. Export materials, recipes and stock
 * history as CSV, import a CSV in a modal, recalculate every product (with real background progress) and reconcile
 * an order.
 */

/**
 * External dependencies
 */
import {
	Card,
	ConfirmDialog,
	AlertIcon,
	SyncIcon,
	errorCode,
	errorMessage,
	useRouter,
} from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { Button, Notice, TextControl } from '@wordpress/components';
import { createInterpolateElement, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatSigned } from '../../../shared/quantity';
import { reconcileOrder } from '../../data/api';
import { exportUrl } from '../../data/export';
import { useRefreshStockData } from '../../data/hooks';
import { useRecalculation } from '../../data/recalculation';
import ImportModal from './import-card';

/**
 * One tool row: name and description (plus any result under them) left, the action right.
 *
 * @param {Object} props
 * @param {string} props.name        Tool name.
 * @param {*}      props.description One line on what it does.
 * @param {*}      props.action      The tool's button (or small form).
 * @param {*}      props.children    Progress or result shown under the description.
 */
function ToolRow( { name, description, action, children } ) {
	return (
		<tr>
			<th scope="row" className="ks-tools__text">
				<strong className="ks-tools__name">{ name }</strong>
				<p className="ks-help">{ description }</p>
				{ children }
			</th>
			<td className="ks-tools__action">{ action }</td>
		</tr>
	);
}

function ExportRow( { name, description, type, label } ) {
	const { boot } = useRouter();

	return (
		<ToolRow
			name={ name }
			description={ description }
			action={
				<Button
					__next40pxDefaultSize
					variant="secondary"
					href={ exportUrl( boot, type ) }
					aria-label={ sprintf(
						/* translators: 1: tool name, for example "Export materials", 2: button text. */
						__( '%1$s: %2$s', 'kishkin-stocker' ),
						name,
						label
					) }
				>
					{ label }
				</Button>
			}
		/>
	);
}

function ImportRow() {
	const [ open, setOpen ] = useState( false );

	return (
		<ToolRow
			name={ __( 'Import CSV', 'kishkin-stocker' ) }
			description={ __(
				'Add or update materials, or the materials products use, from a CSV in the export format. The file is checked first; nothing changes until you import.',
				'kishkin-stocker'
			) }
			action={
				<>
					<Button
						__next40pxDefaultSize
						variant="secondary"
						onClick={ () => setOpen( true ) }
					>
						{ __( 'Import CSV…', 'kishkin-stocker' ) }
					</Button>
					{ open && (
						<ImportModal onClose={ () => setOpen( false ) } />
					) }
				</>
			}
		/>
	);
}

function RecalculateRow() {
	const { state, start } = useRecalculation();
	const [ confirming, setConfirming ] = useState( false );
	const [ failedCount, setFailedCount ] = useState( 0 );
	const done = state.total - state.pending;

	const polling = 'polling' === state.status;

	return (
		<ToolRow
			name={ __( 'Recalculate stock', 'kishkin-stocker' ) }
			description={ createInterpolateElement(
				__(
					'Rebuilds stock quantity for every product from current materials. Use it after an import or if numbers look wrong. Same as <code>wp stocker recalc --all</code>.',
					'kishkin-stocker'
				),
				{ code: <code className="ks-mono" /> }
			) }
			action={
				<Button
					__next40pxDefaultSize
					variant="secondary"
					icon={ <SyncIcon /> }
					onClick={ () => setConfirming( true ) }
					isBusy={ 'starting' === state.status || polling }
					disabled={ 'starting' === state.status || polling }
					accessibleWhenDisabled
				>
					{ __( 'Recalculate all', 'kishkin-stocker' ) }
				</Button>
			}
		>
			<div className="ks-tools__result ks-stack ks-stack--compact">
				{ 'done' === state.status && (
					<Notice status="success" isDismissible={ false }>
						{ __(
							'Stock quantity recalculated.',
							'kishkin-stocker'
						) }
					</Notice>
				) }
				{ 'done' === state.status && failedCount > 0 && (
					<Notice status="error" isDismissible={ false }>
						{ sprintf(
							/* translators: %d: number of products that couldn’t be recalculated. */
							_n(
								'%d product couldn’t be recalculated. It was queued for retry; see WooCommerce › Status › Logs.',
								'%d products couldn’t be recalculated. They were queued for retry; see WooCommerce › Status › Logs.',
								failedCount,
								'kishkin-stocker'
							),
							failedCount
						) }
					</Notice>
				) }
				{ 'error' === state.status && (
					<Notice status="error" isDismissible={ false }>
						{ state.error }
					</Notice>
				) }
				{ polling && (
					<>
						<div
							className="ks-progress"
							role="progressbar"
							aria-label={ __(
								'Recalculating products',
								'kishkin-stocker'
							) }
							aria-valuemin={ 0 }
							aria-valuemax={ state.total }
							aria-valuenow={ done }
						>
							<i
								style={ {
									width: `${
										state.total
											? Math.round(
													( done / state.total ) * 100
												)
											: 0
									}%`,
								} }
							/>
						</div>
						<p className="ks-help" role="status">
							{ sprintf(
								/* translators: 1: products done, 2: products in total. */
								__(
									'%1$d of %2$d products recalculated. You can leave this page; it keeps running.',
									'kishkin-stocker'
								),
								done,
								state.total
							) }
						</p>
					</>
				) }
			</div>
			{ confirming && (
				<ConfirmDialog
					title={ __(
						'Recalculate all products?',
						'kishkin-stocker'
					) }
					confirmLabel={ __( 'Recalculate', 'kishkin-stocker' ) }
					onCancel={ () => setConfirming( false ) }
					onConfirm={ async () => {
						setConfirming( false );
						setFailedCount( 0 );

						const outcome = await start();

						if (
							outcome?.ok &&
							outcome.result.failed?.length > 0
						) {
							setFailedCount( outcome.result.failed.length );
						}
					} }
				>
					{ __(
						'Stocker rebuilds stock quantity for every product that uses materials. Large shops finish in the background; you can leave this page.',
						'kishkin-stocker'
					) }
				</ConfirmDialog>
			) }
		</ToolRow>
	);
}

function ReconcileRow() {
	const refresh = useRefreshStockData();
	const [ value, setValue ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ invalid, setInvalid ] = useState( '' );
	const [ result, setResult ] = useState( null );

	const check = async () => {
		const match = /^#?\s*(\d+)$/.exec( value.trim() );

		if ( ! match || 0 === Number( match[ 1 ] ) ) {
			setInvalid(
				__( 'Enter an order number, like 1042.', 'kishkin-stocker' )
			);
			setResult( null );
			return;
		}

		const orderId = Number( match[ 1 ] );
		setInvalid( '' );
		setBusy( true );

		try {
			const response = await reconcileOrder( orderId );
			refresh();
			setResult( { ok: true, response } );
		} catch ( error ) {
			setResult( {
				ok: false,
				message:
					'stocker_not_found' === errorCode( error )
						? sprintf(
								/* translators: %d: order number. */
								__(
									'Order #%d doesn’t exist.',
									'kishkin-stocker'
								),
								orderId
							)
						: errorMessage(
								error,
								__(
									'The order couldn’t be checked. Try again.',
									'kishkin-stocker'
								)
							),
			} );
		}
		setBusy( false );
	};

	const summary = ( response ) =>
		0 === response.movements.length
			? sprintf(
					/* translators: 1: order number, 2: number of lines. */
					_n(
						'Order #%1$d: %2$d line checked. Nothing to fix.',
						'Order #%1$d: %2$d lines checked. Nothing to fix.',
						response.lines,
						'kishkin-stocker'
					),
					response.order_id,
					response.lines
				)
			: sprintf(
					/* translators: 1: order number, 2: number of lines, 3: number of stock items fixed. */
					_n(
						'Order #%1$d: %2$d line checked, %3$d material fixed.',
						'Order #%1$d: %2$d lines checked, %3$d materials fixed.',
						response.lines,
						'kishkin-stocker'
					),
					response.order_id,
					response.lines,
					response.movements.length
				);

	return (
		<ToolRow
			name={ __( 'Reconcile an order', 'kishkin-stocker' ) }
			description={ createInterpolateElement(
				__(
					'Checks that an order’s stock changes match what it contains, and fixes any difference. Same as <code>wp stocker reconcile</code>.',
					'kishkin-stocker'
				),
				{ code: <code className="ks-mono" /> }
			) }
			action={
				<form
					className={ `ks-tools__form${
						invalid ? ' ks-field--invalid' : ''
					}` }
					onSubmit={ ( event ) => {
						event.preventDefault();
						check();
					} }
				>
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						className="ks-w-s ks-num"
						label={ __( 'Order number', 'kishkin-stocker' ) }
						hideLabelFromVision
						value={ value }
						onChange={ setValue }
						inputMode="numeric"
						placeholder={ __( 'Order number', 'kishkin-stocker' ) }
						aria-invalid={ !! invalid }
					/>
					<Button
						__next40pxDefaultSize
						variant="secondary"
						type="submit"
						isBusy={ busy }
						disabled={ busy }
						accessibleWhenDisabled
					>
						{ __( 'Check order', 'kishkin-stocker' ) }
					</Button>
				</form>
			}
		>
			{ invalid && (
				<p className="ks-field-error" role="alert">
					<AlertIcon size={ 16 } />
					{ invalid }
				</p>
			) }
			{ result && ! result.ok && (
				<Notice status="error" isDismissible={ false }>
					{ result.message }
				</Notice>
			) }
			{ result && result.ok && (
				<ul
					className="ks-log ks-tools__result"
					aria-label={ __( 'Reconcile result', 'kishkin-stocker' ) }
				>
					{ result.response.movements.map( ( movement ) => (
						<li key={ movement.id }>
							<span>
								{ movement.item_name ??
									__(
										'Deleted material',
										'kishkin-stocker'
									) }
							</span>
							<span className="ks-num">
								{ formatSigned(
									movement.delta,
									movement.item_unit ?? ''
								) }
							</span>
						</li>
					) ) }
					<li>
						<strong>{ summary( result.response ) }</strong>
					</li>
				</ul>
			) }
		</ToolRow>
	);
}

export default function ToolsTab() {
	return (
		<Card
			className="ks-tools"
			aria-label={ __( 'Tools', 'kishkin-stocker' ) }
		>
			<table className="ks-tools__table">
				<tbody>
					<ExportRow
						name={ __( 'Export materials', 'kishkin-stocker' ) }
						description={ __(
							'Download every material with its stock, unit and thresholds as a CSV file. It imports back with Import CSV.',
							'kishkin-stocker'
						) }
						type="items"
						label={ __( 'Download CSV', 'kishkin-stocker' ) }
					/>
					<ExportRow
						name={ __( 'Export recipes', 'kishkin-stocker' ) }
						description={ __(
							'Download which materials each product uses, and how much, as a CSV file.',
							'kishkin-stocker'
						) }
						type="compositions"
						label={ __( 'Download CSV', 'kishkin-stocker' ) }
					/>
					<ExportRow
						name={ __( 'Export stock history', 'kishkin-stocker' ) }
						description={ __(
							'Download every stock change with date, material, amount and reason as a CSV file.',
							'kishkin-stocker'
						) }
						type="history"
						label={ __( 'Download CSV', 'kishkin-stocker' ) }
					/>
					<ImportRow />
					<RecalculateRow />
					<ReconcileRow />
				</tbody>
			</table>
		</Card>
	);
}
