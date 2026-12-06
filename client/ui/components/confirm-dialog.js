/**
 * Confirmation modal (`role="alertdialog"`) used for the dirty-navigation guard and destructive actions.
 */

/**
 * WordPress dependencies
 */
import { Button, Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export default function ConfirmDialog( {
	title,
	children,
	confirmLabel,
	cancelLabel,
	isDestructive = false,
	isBusy = false,
	onConfirm,
	onCancel,
} ) {
	return (
		<Modal
			title={ title }
			onRequestClose={ onCancel }
			size="medium"
			role="alertdialog"
			focusOnMount="firstContentElement"
			className="ks-confirm"
		>
			<p className="ks-confirm__body">{ children }</p>
			<div className="ks-dialog-actions">
				<Button
					__next40pxDefaultSize
					variant="secondary"
					onClick={ onCancel }
					disabled={ isBusy }
				>
					{ cancelLabel ?? __( 'Cancel', 'kishkin-stocker' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					isDestructive={ isDestructive }
					isBusy={ isBusy }
					disabled={ isBusy }
					onClick={ onConfirm }
				>
					{ confirmLabel }
				</Button>
			</div>
		</Modal>
	);
}
