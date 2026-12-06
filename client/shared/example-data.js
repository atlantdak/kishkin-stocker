/**
 * The perfume example (R17): the confirm dialog, the REST calls and the "Remove example" report, shared by the Overview
 * and the setup wizard. Both bundles import it by relative path, so it depends on `@wordpress/*` only.
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, Modal } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

const PATH = '/stocker/v1/setup/example';

/**
 * Creates the example. Rejects with the REST error (`code`, `message`, `data.errors`).
 *
 * @return {Promise<Object>} The setup payload, including `example`.
 */
export function loadExample() {
	return apiFetch( { path: PATH, method: 'POST' } );
}

/**
 * Removes the example. Resolves with the setup payload; `removed` says what was deleted and what was archived instead.
 *
 * @return {Promise<Object>} The setup payload.
 */
export function removeExample() {
	return apiFetch( { path: PATH, method: 'DELETE' } );
}

/**
 * A sentence for the result of a removal: nothing is hidden, so archived components are named.
 *
 * @param {Object} removed `removed` of the DELETE response.
 * @return {string} The sentence.
 */
export function removalSummary( removed ) {
	const archived = removed.items_archived ?? [];
	const done = sprintf(
		/* translators: %d: number of example components deleted. */
		_n(
			'The example was removed: %d material deleted.',
			'The example was removed: %d materials deleted.',
			removed.items_deleted,
			'kishkin-stocker'
		),
		removed.items_deleted
	);

	if ( 0 === archived.length ) {
		return done;
	}

	return `${ done } ${ sprintf(
		/* translators: %s: names of the components that were archived instead of deleted. */
		__(
			'These were archived because they are used elsewhere or have history: %s.',
			'kishkin-stocker'
		),
		archived.map( ( item ) => item.name ).join( ', ' )
	) }`;
}

/**
 * The confirm dialog: says exactly what loading creates.
 *
 * @param {Object}   props
 * @param {boolean}  props.busy      Whether the request is running.
 * @param {string}   props.failure   Error text to show, if any.
 * @param {Function} props.onConfirm Loads the example.
 * @param {Function} props.onCancel  Closes the dialog.
 */
export function LoadExampleDialog( { busy, failure, onConfirm, onCancel } ) {
	return (
		<Modal
			title={ __( 'Load the perfume example', 'kishkin-stocker' ) }
			onRequestClose={ onCancel }
			size="medium"
			role="alertdialog"
			focusOnMount="firstContentElement"
		>
			<p>
				{ __(
					'This adds 8 materials (rose oil, alcohol, water, a bottle, a cap, a label, a gift box and a ribbon) and one draft product, “Perfume Rose (example)”, with its recipe.',
					'kishkin-stocker'
				) }
			</p>
			<p>
				{ __(
					'Nothing is published, and one button removes it all again.',
					'kishkin-stocker'
				) }
			</p>
			{ failure && (
				<p className="ks-field-error" role="alert">
					{ failure }
				</p>
			) }
			<div className="ks-dialog-actions">
				<Button
					__next40pxDefaultSize
					variant="secondary"
					onClick={ onCancel }
					disabled={ busy }
				>
					{ __( 'Cancel', 'kishkin-stocker' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					isBusy={ busy }
					disabled={ busy }
					onClick={ onConfirm }
				>
					{ __( 'Load example', 'kishkin-stocker' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * The text of a failed example request.
 *
 * @param {Object} error The rejection of `apiFetch`.
 * @return {string} A sentence for the person.
 */
export function exampleErrorText( error ) {
	if ( 'stocker_invalid' === error?.code && error?.data?.errors?.example ) {
		return __( 'The example is already loaded.', 'kishkin-stocker' );
	}

	return 'string' === typeof error?.message && '' !== error.message
		? error.message
		: __( 'The request failed. Try again.', 'kishkin-stocker' );
}
