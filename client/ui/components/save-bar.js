/**
 * The sticky save bar: unsaved/new/saved status plus save and cancel actions (prototype `savebar()`).
 */

/**
 * WordPress dependencies
 */
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { CheckIcon } from './icons';

export default function SaveBar( {
	status,
	onSave,
	onCancel,
	isSaving = false,
	saveLabel,
	message,
	cancelLabel,
	saveDisabled = false,
	children,
} ) {
	if ( 'hidden' === status ) {
		return null;
	}

	if ( 'saved' === status ) {
		return (
			<div className="ks-savebar">
				<span className="ks-savebar__status is-saved" role="status">
					<CheckIcon size={ 18 } />
					{ __( 'All changes saved', 'kishkin-stocker' ) }
				</span>
			</div>
		);
	}

	return (
		<div className="ks-savebar">
			<span className="ks-savebar__status" role="status">
				<span className="ks-dot ks-dot--warning" />
				{ message ||
					( 'new' === status
						? __( 'Not saved yet', 'kishkin-stocker' )
						: __( 'Unsaved changes', 'kishkin-stocker' ) ) }
			</span>
			{ children }
			<div className="ks-savebar__actions">
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onCancel }
					disabled={ isSaving }
				>
					{ cancelLabel || __( 'Cancel', 'kishkin-stocker' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					onClick={ onSave }
					isBusy={ isSaving }
					disabled={ isSaving || saveDisabled }
					accessibleWhenDisabled
				>
					{ saveLabel }
				</Button>
			</div>
		</div>
	);
}
