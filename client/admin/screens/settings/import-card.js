/**
 * Settings → Tools → "Import CSV" modal: choose what the file contains and the file, check it, then import it
 * (`POST /import`). `ImportForm` is the modal's body.
 */

/**
 * External dependencies
 */
import { errorMessage, fieldErrorCodes } from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { Button, Modal, Notice, SelectControl } from '@wordpress/components';
import { useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { importCsv } from '../../data/api';
import { useRefreshStockData } from '../../data/hooks';

function fileErrorMessage( code ) {
	return {
		required: __( 'Choose a CSV file.', 'kishkin-stocker' ),
		too_large: __(
			'The file is larger than 2 MB. Split it into smaller files.',
			'kishkin-stocker'
		),
		too_many_rows: __(
			'The file has more than 5,000 rows. Split it into smaller files.',
			'kishkin-stocker'
		),
		not_utf8: __(
			'Save the file as “CSV UTF-8” and choose it again.',
			'kishkin-stocker'
		),
		empty: __( 'The file is empty.', 'kishkin-stocker' ),
		upload_failed: __(
			'The file didn’t upload completely. Choose it again.',
			'kishkin-stocker'
		),
		not_uploaded: __(
			'The file couldn’t be read. Choose it again.',
			'kishkin-stocker'
		),
	}[ code ];
}

export function rowErrorMessage( { field, code } ) {
	const notFound = {
		id: __( 'No material has this ID.', 'kishkin-stocker' ),
		item: __( 'No material matches this row.', 'kishkin-stocker' ),
		product: __( 'No product matches this row.', 'kishkin-stocker' ),
	};
	const invalidMessage = () =>
		/* translators: %s: CSV column name. */
		sprintf( __( '“%s” isn’t valid.', 'kishkin-stocker' ), field );

	switch ( code ) {
		case 'missing_column':
			return sprintf(
				/* translators: %s: CSV column name. */
				__( 'The file has no “%s” column.', 'kishkin-stocker' ),
				field
			);
		case 'not_found':
			return notFound[ field ] ?? invalidMessage();
		case 'duplicate':
			return sprintf(
				/* translators: %s: CSV column name. */
				__(
					'“%s” is used more than once in the file or by another material.',
					'kishkin-stocker'
				),
				field
			);
		case 'required':
			return sprintf(
				/* translators: %s: CSV column name. */
				__( '“%s” is empty.', 'kishkin-stocker' ),
				field
			);
		case 'too_long':
			return sprintf(
				/* translators: %s: CSV column name. */
				__( '“%s” is too long.', 'kishkin-stocker' ),
				field
			);
		case 'negative':
			return sprintf(
				/* translators: %s: CSV column name. */
				__( '“%s” can’t be below 0.', 'kishkin-stocker' ),
				field
			);
		case 'unsupported':
			return __(
				'This product type can’t use materials.',
				'kishkin-stocker'
			);
		case 'not_variation':
			return __(
				'Only variations have a variation mode.',
				'kishkin-stocker'
			);
		case 'conflict':
			return __(
				'This variation has different modes in the file.',
				'kishkin-stocker'
			);
		case 'linked_item':
			return __(
				'Ready units keep the name, unit and status of their product.',
				'kishkin-stocker'
			);
		case 'whole_units':
			return __(
				'Ready units are counted in whole numbers.',
				'kishkin-stocker'
			);
		case 'ready_units_item':
			return __(
				'Ready units can’t be used as a material line.',
				'kishkin-stocker'
			);
		default:
			return invalidMessage();
	}
}

function ImportSummary( { report } ) {
	const hidden = report.error_count - report.errors.length;

	return (
		<div className="ks-stack ks-stack--compact">
			<p role="status">
				{ sprintf(
					/* translators: 1: new records, 2: updated records, 3: unchanged records. */
					__(
						'New: %1$d · Updated: %2$d · Unchanged: %3$d',
						'kishkin-stocker'
					),
					report.created,
					report.updated,
					report.unchanged
				) }
			</p>
			{ report.error_count > 0 && (
				<Notice status="error" isDismissible={ false }>
					<p>
						{ sprintf(
							/* translators: %d: number of problems. */
							_n(
								'Fix %d problem in the file, then check it again. Nothing was imported.',
								'Fix %d problems in the file, then check it again. Nothing was imported.',
								report.error_count,
								'kishkin-stocker'
							),
							report.error_count
						) }
					</p>
					<ul
						className="ks-log"
						aria-label={ __(
							'Problems in the file',
							'kishkin-stocker'
						) }
					>
						{ report.errors.map( ( error ) => (
							<li
								key={ `${ error.row }-${ error.field }-${ error.code }` }
							>
								<span>
									{ sprintf(
										/* translators: %d: spreadsheet row number. */
										__( 'Row %d', 'kishkin-stocker' ),
										error.row
									) }
								</span>
								<span>{ rowErrorMessage( error ) }</span>
							</li>
						) ) }
					</ul>
					{ hidden > 0 && (
						<p>
							{ sprintf(
								/* translators: %d: number of problems not listed. */
								_n(
									'…and %d more.',
									'…and %d more.',
									hidden,
									'kishkin-stocker'
								),
								hidden
							) }
						</p>
					) }
				</Notice>
			) }
			{ 0 === report.error_count &&
				0 === report.created + report.updated && (
					<p>
						{ __(
							'Everything in the file already matches Stocker.',
							'kishkin-stocker'
						) }
					</p>
				) }
		</div>
	);
}

export function ImportForm( { onClose } ) {
	const refresh = useRefreshStockData();
	const [ type, setType ] = useState( 'items' );
	const [ file, setFile ] = useState( null );
	const [ busy, setBusy ] = useState( '' );
	const [ report, setReport ] = useState( null );
	const [ failure, setFailure ] = useState( '' );
	const [ done, setDone ] = useState( null );
	const canImport =
		!! report &&
		0 === report.error_count &&
		report.created + report.updated > 0;

	let reason = '';
	if ( ! file ) {
		reason = __( 'Choose a CSV file to check it.', 'kishkin-stocker' );
	} else if ( ! report && ! done && '' === busy ) {
		reason = __( 'Check the file before importing it.', 'kishkin-stocker' );
	}

	// Bumped on every `startOver()` and every new `run()` so a response for an abandoned request (e.g. the
	// user starts over, or fires a new request, before an earlier one resolves) can recognize itself as
	// stale and skip updating state instead of clobbering whatever the UI shows by then.
	const requestGeneration = useRef( 0 );

	const startOver = () => {
		requestGeneration.current += 1;
		setBusy( '' );
		setReport( null );
		setFailure( '' );
		setDone( null );
	};

	const run = async ( dryRun ) => {
		const thisRequest = ++requestGeneration.current;
		const isStale = () => thisRequest !== requestGeneration.current;

		setBusy( dryRun ? 'check' : 'import' );
		setFailure( '' );

		try {
			const result = await importCsv( type, file, dryRun );

			if ( isStale() ) {
				return;
			}

			if ( dryRun || result.error_count > 0 ) {
				// Row errors block the apply the same way on a real import as on a check (validation is
				// all-or-nothing), so a real import with errors is shown as a check result, not a success.
				setReport( result );
				setDone( null );
			} else {
				setReport( null );
				setDone( result );
				refresh();
			}
		} catch ( error ) {
			if ( isStale() ) {
				return;
			}

			setReport( null );
			setFailure(
				fileErrorMessage( fieldErrorCodes( error ).file ) ??
					errorMessage(
						error,
						__(
							'The file couldn’t be checked. Try again.',
							'kishkin-stocker'
						)
					)
			);
		}

		setBusy( '' );
	};

	return (
		<div className="ks-stack ks-stack--form ks-import">
			<p className="ks-help">
				{ __(
					'Use the columns from Download CSV. Check the file first: nothing changes until you import.',
					'kishkin-stocker'
				) }
			</p>
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				className="ks-w-m"
				label={ __( 'What the file contains', 'kishkin-stocker' ) }
				value={ type }
				disabled={ '' !== busy }
				options={ [
					{
						value: 'items',
						label: __( 'Materials', 'kishkin-stocker' ),
					},
					{
						value: 'compositions',
						label: __(
							'Materials used by products',
							'kishkin-stocker'
						),
					},
				] }
				onChange={ ( value ) => {
					setType( value );
					startOver();
				} }
			/>
			<div className="ks-stack ks-stack--compact">
				<label htmlFor="stocker-import-file">
					{ __( 'CSV file', 'kishkin-stocker' ) }
				</label>
				<input
					className="ks-import__file"
					id="stocker-import-file"
					type="file"
					accept=".csv,text/csv"
					disabled={ '' !== busy }
					onChange={ ( event ) => {
						setFile( event.target.files?.[ 0 ] ?? null );
						startOver();
					} }
				/>
			</div>
			{ failure && (
				<Notice status="error" isDismissible={ false }>
					{ failure }
				</Notice>
			) }
			{ report && <ImportSummary report={ report } /> }
			{ done?.failed && (
				<Notice status="error" isDismissible={ false }>
					{ sprintf(
						/* translators: %d: number of stock items or products already imported. */
						_n(
							'The import stopped after %d change because of a database error. Details are in WooCommerce → Status → Logs. Check the file again to see what is left.',
							'The import stopped after %d changes because of a database error. Details are in WooCommerce → Status → Logs. Check the file again to see what is left.',
							done.applied,
							'kishkin-stocker'
						),
						done.applied
					) }
				</Notice>
			) }
			{ done && ! done.failed && (
				<Notice status="success" isDismissible={ false }>
					{ sprintf(
						/* translators: 1: new records, 2: updated records. */
						__(
							'Import finished: %1$d new, %2$d updated.',
							'kishkin-stocker'
						),
						done.created,
						done.updated
					) }
				</Notice>
			) }
			<div className="ks-import__actions">
				{ reason && (
					<p className="ks-help ks-import__reason">{ reason }</p>
				) }
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onClose }
				>
					{ done
						? __( 'Close', 'kishkin-stocker' )
						: __( 'Cancel', 'kishkin-stocker' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="secondary"
					onClick={ () => run( true ) }
					isBusy={ 'check' === busy }
					disabled={ ! file || '' !== busy }
					accessibleWhenDisabled
				>
					{ __( 'Check file', 'kishkin-stocker' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					onClick={ () => run( false ) }
					isBusy={ 'import' === busy }
					disabled={ ! canImport || '' !== busy }
					accessibleWhenDisabled
				>
					{ __( 'Import', 'kishkin-stocker' ) }
				</Button>
			</div>
		</div>
	);
}

/**
 * @param {Object}   props
 * @param {Function} props.onClose Closes the modal.
 */
export default function ImportModal( { onClose } ) {
	return (
		<Modal
			title={ __( 'Import CSV', 'kishkin-stocker' ) }
			size="medium"
			className="ks-import-modal"
			onRequestClose={ onClose }
		>
			<ImportForm onClose={ onClose } />
		</Modal>
	);
}
