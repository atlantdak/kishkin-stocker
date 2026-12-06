/**
 * The "Used in" card: the first page of products that use this stock item (prototype `renderItem()` used-in
 * card).
 */

/**
 * External dependencies
 */
import {
	Card,
	EmptyState,
	Pill,
	SkeletonCard,
	errorMessage,
	useRouter,
} from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { Notice } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatQuantity } from '../../../shared/quantity';
import { unitLabel } from '../../../shared/units';
import { fetchItemProducts } from '../../data/api';

export default function UsedInCard( { item } ) {
	const { boot } = useRouter();
	const unit = unitLabel( item.unit, boot.units ?? [] );
	const [ state, setState ] = useState( {
		rows: [],
		total: 0,
		loading: true,
		error: null,
	} );

	useEffect( () => {
		let active = true;
		fetchItemProducts( item.id, 5 ).then(
			( result ) =>
				active &&
				setState( { ...result, loading: false, error: null } ),
			( error ) =>
				active &&
				setState( { rows: [], total: 0, loading: false, error } )
		);
		return () => {
			active = false;
		};
	}, [ item.id, item.stock ] );

	if ( state.loading ) {
		return (
			<div id="ks-used-in" className="ks-detail__usedin">
				<SkeletonCard rows={ 3 } />
			</div>
		);
	}

	const count = sprintf(
		/* translators: %d: number of products. */
		_n( '%d product', '%d products', state.total, 'kishkin-stocker' ),
		state.total
	);

	return (
		<Card
			id="ks-used-in"
			tabIndex={ -1 }
			className="ks-detail__usedin"
			title={ __( 'Used in', 'kishkin-stocker' ) }
			actions={ <span className="ks-muted ks-num">{ count }</span> }
			footer={
				state.total > state.rows.length ? (
					<span>
						{ sprintf(
							/* translators: %d: number of further products. */ _n(
								'and %d more product',
								'and %d more products',
								state.total - state.rows.length,
								'kishkin-stocker'
							),
							state.total - state.rows.length
						) }
					</span>
				) : null
			}
		>
			{ state.error && (
				<Notice
					status="error"
					isDismissible={ false }
					className="ks-card-notice"
				>
					{ errorMessage(
						state.error,
						__( 'Products couldn’t load.', 'kishkin-stocker' )
					) }
				</Notice>
			) }
			{ ! state.error && 0 === state.rows.length && (
				<EmptyState
					centered
					headingLevel={ 3 }
					title={ __(
						'Not used by any product yet',
						'kishkin-stocker'
					) }
				>
					{ __(
						'Open a product and add this material on its Recipe tab.',
						'kishkin-stocker'
					) }
				</EmptyState>
			) }
			{ state.rows.length > 0 && (
				<ul className="ks-list ks-usedin">
					{ state.rows.map( ( row ) => (
						<li key={ row.id }>
							<div>
								<a
									className="ks-cell-title"
									href={ row.edit_url }
								>
									{ row.name }
								</a>
								<div className="ks-list__sub">
									{ null === row.per_unit &&
										__(
											'Not used by its current settings',
											'kishkin-stocker'
										) }
									{ null !== row.per_unit &&
										'variable' === row.type &&
										/* translators: %s: quantity per unit with unit. */ sprintf(
											__(
												'%s each · shared by its variations',
												'kishkin-stocker'
											),
											formatQuantity( row.per_unit, unit )
										) }
									{ null !== row.per_unit &&
										'variable' !== row.type &&
										/* translators: 1: quantity per unit with unit, 2: number of units. */ sprintf(
											__(
												'%1$s each · enough for %2$d',
												'kishkin-stocker'
											),
											formatQuantity(
												row.per_unit,
												unit
											),
											row.enough_for ?? 0
										) }
								</div>
							</div>
							<div className="ks-list__qty">
								{ null !== row.buildable && (
									<div>
										<span className="ks-muted">
											{ __(
												'can make',
												'kishkin-stocker'
											) }
										</span>{ ' ' }
										<strong className="ks-num">
											{ row.buildable }
										</strong>
									</div>
								) }
								{ row.bottleneck &&
									row.bottleneck.item_id === item.id && (
										<Pill tone="red">
											{ __(
												'Limits',
												'kishkin-stocker'
											) }
										</Pill>
									) }
								{ row.bottleneck &&
									row.bottleneck.item_id !== item.id && (
										<span className="ks-list__sub">
											{ sprintf(
												/* translators: %s: stock item name. */
												__(
													'limited by %s',
													'kishkin-stocker'
												),
												row.bottleneck.name
											) }
										</span>
									) }
							</div>
						</li>
					) ) }
				</ul>
			) }
		</Card>
	);
}
