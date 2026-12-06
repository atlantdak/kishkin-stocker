/**
 * Add-on panels registered through `ITEM_PANELS_FILTER` (spec §4.7), each rendered in its own card inside an
 * error boundary.
 */

/**
 * External dependencies
 */
import { Card, ErrorBoundary } from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { useMemo } from '@wordpress/element';
import { applyFilters } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { ITEM_PANELS_FILTER } from '../../extension';

export default function ExtensionPanels( { item } ) {
	const panels = useMemo( () => {
		const filtered = applyFilters( ITEM_PANELS_FILTER, [], { item } );
		return Array.isArray( filtered )
			? filtered.filter(
					( panel ) =>
						panel &&
						'string' === typeof panel.id &&
						'string' === typeof panel.title &&
						panel.render
				)
			: [];
	}, [ item ] );

	return panels.map( ( panel ) => {
		const Panel = panel.render;
		return (
			<Card key={ panel.id } title={ panel.title }>
				<div className="ks-card__body">
					<ErrorBoundary
						fallback={
							<p className="ks-muted">
								{ __(
									'This panel couldn’t load.',
									'kishkin-stocker'
								) }
							</p>
						}
					>
						<Panel item={ item } />
					</ErrorBoundary>
				</div>
			</Card>
		);
	} );
}
