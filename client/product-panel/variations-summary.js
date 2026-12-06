/**
 * The Variations summary under a variable product's base recipe (UX §3.2): which recipe each variation uses, what it
 * can make and what limits it, with a jump to the variation's own panel. It shows the saved state.
 */

/**
 * WordPress dependencies
 */
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import jumpToVariation from './jump-to-variation';

export function recipeLabel( recipe ) {
	return {
		inherit: __( 'Same as base', 'kishkin-stocker' ),
		extend: __( 'Base + extra', 'kishkin-stocker' ),
		override: __( 'Own recipe', 'kishkin-stocker' ),
	}[ recipe ];
}

export default function VariationsSummary( { variations } ) {
	if ( variations.length < 1 ) {
		return null;
	}

	return (
		<div className="ks-variations-summary">
			<h3>{ __( 'Variations', 'kishkin-stocker' ) }</h3>
			<table className="ks-variations-table">
				<thead>
					<tr>
						<th scope="col">
							{ __( 'Variation', 'kishkin-stocker' ) }
						</th>
						<th scope="col">
							{ __( 'Recipe', 'kishkin-stocker' ) }
						</th>
						<th scope="col">
							{ __( 'Can make', 'kishkin-stocker' ) }
						</th>
						<th scope="col">
							{ __( 'Limited by', 'kishkin-stocker' ) }
						</th>
						<th scope="col">
							<span className="screen-reader-text">
								{ __( 'Actions', 'kishkin-stocker' ) }
							</span>
						</th>
					</tr>
				</thead>
				<tbody>
					{ variations.map( ( variation ) => (
						<tr key={ variation.id }>
							<td>{ variation.label }</td>
							<td>
								{ recipeLabel( variation.recipe ) ??
									variation.recipe }
							</td>
							<td>
								{ null === variation.canMake
									? '—'
									: variation.canMake }
							</td>
							<td>{ variation.limitedBy ?? '—' }</td>
							<td>
								<Button
									variant="link"
									onClick={ () =>
										jumpToVariation( variation.id )
									}
								>
									{ __( 'Edit recipe', 'kishkin-stocker' ) }
								</Button>
							</td>
						</tr>
					) ) }
				</tbody>
			</table>
			<p className="description">
				{ __(
					'Shows the saved recipes. Save the product to refresh it.',
					'kishkin-stocker'
				) }
			</p>
		</div>
	);
}
