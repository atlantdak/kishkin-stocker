/**
 * DataViews row/bulk actions for the Components table: receive, adjust, edit, view movements, archive/restore.
 */

/**
 * External dependencies
 */
import {
	PlusIcon,
	SyncIcon,
	errorMessage,
	useStockerNotices,
	useRouter,
} from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { Button } from '@wordpress/components';
import { useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useAdjustStock } from '../../components/adjust-stock/context';
import { useRefreshStockData, useSaveItem } from '../../data/hooks';

function StatusModal( { items, closeModal, status } ) {
	const [ busy, setBusy ] = useState( false );
	const save = useSaveItem();
	const refresh = useRefreshStockData();
	const notices = useStockerNotices();
	const archiving = 'archived' === status;

	const successMessage = ( count ) =>
		archiving
			? /* translators: %d: number of stock items. */ sprintf(
					_n(
						'%d material archived.',
						'%d materials archived.',
						count,
						'kishkin-stocker'
					),
					count
				)
			: /* translators: %d: number of stock items. */ sprintf(
					_n(
						'%d material restored.',
						'%d materials restored.',
						count,
						'kishkin-stocker'
					),
					count
				);

	const confirm = async () => {
		setBusy( true );

		const results = await Promise.allSettled(
			items.map( ( item ) => save( { id: item.id, status } ) )
		);
		// Always refresh once settled: some saves may have succeeded even when the overall batch reports a
		// failure below, and the table should never keep showing stale status for those.
		refresh();

		const failures = results.filter(
			( result ) => 'rejected' === result.status
		);
		const succeeded = results.length - failures.length;

		if ( 0 === failures.length ) {
			notices.success( successMessage( succeeded ) );
			closeModal();
			return;
		}

		if ( succeeded > 0 ) {
			notices.success( successMessage( succeeded ) );
			notices.error(
				sprintf(
					/* translators: 1: number of stock items that weren't changed, 2: total number of selected stock items. */
					_n(
						'%1$d of %2$d material wasn’t changed. Try again.',
						'%1$d of %2$d materials weren’t changed. Try again.',
						results.length,
						'kishkin-stocker'
					),
					failures.length,
					results.length
				)
			);
			closeModal();
			return;
		}

		setBusy( false );
		notices.error(
			errorMessage(
				failures[ 0 ].reason,
				__( 'The status wasn’t changed. Try again.', 'kishkin-stocker' )
			)
		);
	};

	return (
		<>
			<p>
				{ archiving
					? __(
							'Archived materials remain in stock history and past orders. Products that use them count them as out of stock. They no longer appear in material search. Restore them using the Archived filter.',
							'kishkin-stocker'
						)
					: __(
							'Restored materials appear in material search again.',
							'kishkin-stocker'
						) }
			</p>
			<div className="ks-dialog-actions">
				<Button
					__next40pxDefaultSize
					variant="secondary"
					onClick={ closeModal }
					disabled={ busy }
				>
					{ __( 'Cancel', 'kishkin-stocker' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					isDestructive={ archiving }
					isBusy={ busy }
					disabled={ busy }
					onClick={ confirm }
				>
					{ archiving
						? /* translators: %d: number of stock items. */ sprintf(
								_n(
									'Archive %d material',
									'Archive %d materials',
									items.length,
									'kishkin-stocker'
								),
								items.length
							)
						: /* translators: %d: number of stock items. */ sprintf(
								_n(
									'Restore %d material',
									'Restore %d materials',
									items.length,
									'kishkin-stocker'
								),
								items.length
							) }
				</Button>
			</div>
		</>
	);
}

export function useItemActions() {
	const { navigate } = useRouter();
	const adjust = useAdjustStock();

	return useMemo(
		() => [
			{
				id: 'receive',
				label: __( 'Receive', 'kishkin-stocker' ),
				icon: <PlusIcon />,
				isEligible: ( item ) => 'active' === item.status,
				callback: ( [ item ] ) =>
					adjust.open( { item, kind: 'receive' } ),
			},
			{
				id: 'adjust',
				label: __( 'Adjust', 'kishkin-stocker' ),
				icon: <SyncIcon />,
				isEligible: ( item ) => 'active' === item.status,
				callback: ( [ item ] ) =>
					adjust.open( { item, kind: 'adjust' } ),
			},
			{
				id: 'edit',
				label: __( 'Edit', 'kishkin-stocker' ),
				callback: ( [ item ] ) =>
					navigate( { module: 'stock', view: 'item', id: item.id } ),
			},
			{
				id: 'history',
				label: __( 'View stock history', 'kishkin-stocker' ),
				callback: ( [ item ] ) =>
					navigate(
						{ module: 'stock', view: 'history' },
						{ query: { item_id: item.id } }
					),
			},
			{
				id: 'archive',
				label: __( 'Archive', 'kishkin-stocker' ),
				supportsBulk: true,
				isEligible: ( item ) => 'active' === item.status,
				modalHeader: __( 'Archive materials?', 'kishkin-stocker' ),
				RenderModal: ( props ) => (
					<StatusModal { ...props } status="archived" />
				),
			},
			{
				id: 'restore',
				label: __( 'Restore', 'kishkin-stocker' ),
				supportsBulk: true,
				isEligible: ( item ) => 'archived' === item.status,
				modalHeader: __( 'Restore materials?', 'kishkin-stocker' ),
				RenderModal: ( props ) => (
					<StatusModal { ...props } status="active" />
				),
			},
		],
		[ adjust, navigate ]
	);
}
