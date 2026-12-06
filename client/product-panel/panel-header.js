/**
 * The Recipe tab's header (design v2 §3.5): the Stocker mark and "Stocker Recipe", what the tab does, and a link to the
 * Materials list, so the panel reads as Stocker's even to someone who does not know the mark.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import StockerMark from './stocker-mark';

export default function PanelHeader( { materialsUrl, variable = false } ) {
	return (
		<div className="ks-panel-head">
			<div className="ks-panel-head__text">
				<h3 className="ks-panel-head__title">
					<StockerMark />
					{ __( 'Stocker Recipe', 'kishkin-stocker' ) }
				</h3>
				<p className="ks-panel-head__help">
					{ variable
						? __(
								'Materials used to make one unit of each variation. Stocker counts their stock from them.',
								'kishkin-stocker'
							)
						: __(
								'Materials used to make one unit. Stocker counts this product’s stock from them.',
								'kishkin-stocker'
							) }
				</p>
			</div>
			{ materialsUrl && (
				<a className="ks-panel-head__link" href={ materialsUrl }>
					{ __( 'Manage materials ›', 'kishkin-stocker' ) }
				</a>
			) }
		</div>
	);
}
