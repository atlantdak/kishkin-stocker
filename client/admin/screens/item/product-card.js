/**
 * The Product card of a ready units item: counting mode, shop stock and what can be made (spec §8).
 */

/**
 * External dependencies
 */
import { Card, SkeletonLine, countingLabel, errorMessage } from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { Notice } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { fetchRequirements } from '../../data/api';

export default function ProductCard( { item } ) {
	const [ state, setState ] = useState( { data: null, error: null } );

	useEffect( () => {
		let active = true;
		fetchRequirements( item.product_id ).then(
			( data ) => active && setState( { data, error: null } ),
			( error ) => active && setState( { data: null, error } )
		);
		return () => {
			active = false;
		};
	}, [ item.product_id, item.stock ] );

	return (
		<Card
			className="ks-detail__usedin"
			title={ __( 'Product', 'kishkin-stocker' ) }
			actions={
				item.product?.edit_url ? (
					<a
						className="ks-link ks-link--plain"
						href={ item.product.edit_url }
					>
						{ __( 'Edit product', 'kishkin-stocker' ) }
					</a>
				) : null
			}
		>
			<div className="ks-card__body">
				{ ! state.data && ! state.error && <SkeletonLine /> }
				{ state.error && (
					<Notice
						status="error"
						isDismissible={ false }
						className="ks-card-notice"
					>
						{ errorMessage(
							state.error,
							__(
								'The product couldn’t load.',
								'kishkin-stocker'
							)
						) }
					</Notice>
				) }
				{ state.data && (
					<dl className="ks-dl">
						<dt>{ __( 'Counting', 'kishkin-stocker' ) }</dt>
						<dd>{ countingLabel( state.data.stock_mode ) }</dd>
						<dt>{ __( 'Stock quantity', 'kishkin-stocker' ) }</dt>
						<dd>{ state.data.shop_stock ?? '—' }</dd>
						<dt>{ __( 'Can make', 'kishkin-stocker' ) }</dt>
						<dd>{ state.data.buildable ?? '—' }</dd>
					</dl>
				) }
			</div>
		</Card>
	);
}
