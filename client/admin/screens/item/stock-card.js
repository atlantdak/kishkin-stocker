/**
 * The material's Stock card (design v2 §3.3): in stock, held for orders, available and the low stock level, each with
 * its unit.
 */

/**
 * External dependencies
 */
import { Card, useRouter } from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatQuantity } from '../../../shared/quantity';
import { unitLabel } from '../../../shared/units';

export default function StockCard( { item } ) {
	const { boot } = useRouter();
	const unit = unitLabel( item.unit, boot.units ?? [] );
	const hasLow = null !== ( item.low_stock ?? null ) && '' !== item.low_stock;

	return (
		<Card
			className="ks-detail__stock"
			title={ __( 'Stock', 'kishkin-stocker' ) }
		>
			<div className="ks-card__body">
				<dl className="ks-dl ks-stock-dl">
					<dt className="is-strong">
						{ __( 'In stock', 'kishkin-stocker' ) }
					</dt>
					<dd className="is-strong">
						{ formatQuantity( item.stock, unit ) }
					</dd>
					<dt>{ __( 'Held for orders', 'kishkin-stocker' ) }</dt>
					<dd>{ formatQuantity( item.held ?? '0', unit ) }</dd>
					<dt>{ __( 'Available', 'kishkin-stocker' ) }</dt>
					<dd>
						{ formatQuantity( item.available ?? item.stock, unit ) }
					</dd>
					<dt>{ __( 'Low stock at', 'kishkin-stocker' ) }</dt>
					<dd>
						{ hasLow ? (
							formatQuantity( item.low_stock, unit )
						) : (
							<span className="ks-muted">
								{ __( 'Not set', 'kishkin-stocker' ) }
							</span>
						) }
					</dd>
				</dl>
			</div>
		</Card>
	);
}
