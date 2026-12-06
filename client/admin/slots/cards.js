/**
 * Add-on cards for the Overview dashboard (spec §2.4.3.2): applies `stocker.overview.cards` to Stocker's own cards,
 * validates what comes back and orders every card per column.
 */

/**
 * External dependencies
 */
import { Card, ErrorBoundary } from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { OVERVIEW_CARDS_FILTER } from '../extension';
import { isSlug } from '../../shared/slot-rules';
import { collectAddonEntries } from './entries';

const COLUMNS = [ 'main', 'side' ];

/**
 * Why an entry cannot become an add-on card, or null when its shape is fine. Id uniqueness and collisions with Stocker's
 * ids are checked afterwards, across the whole list.
 *
 * @param {*} entry Entry returned by the filter.
 * @return {string|null} The reason, or null.
 */
function shapeProblem( entry ) {
	if ( ! entry || 'object' !== typeof entry ) {
		return 'the entry is not an object';
	}
	if ( ! isSlug( entry.id ) ) {
		return 'the id must be 1 to 40 lowercase letters, digits or hyphens';
	}
	if ( ! COLUMNS.includes( entry.column ) ) {
		return 'the column must be "main" or "side"';
	}
	if ( 'number' !== typeof entry.order || ! Number.isFinite( entry.order ) ) {
		return 'the order must be a finite number';
	}
	if ( 'function' !== typeof entry.render ) {
		return 'render must be a material';
	}
	return null;
}

/**
 * Renders an add-on card inside an error boundary. A stable component type, so a card keeps its state when `stats`
 * changes and the slot is applied again.
 *
 * @param {Object}   props
 * @param {Function} props.render The add-on's component; it gets `{ stats }` and nothing else.
 * @param {Object}   props.stats  Overview stats.
 */
export function AddonCard( { render: Render, stats } ) {
	return (
		<ErrorBoundary
			fallback={
				<Card>
					<div className="ks-card__body">
						<p className="ks-muted">
							{ __(
								'This card couldn’t load.',
								'kishkin-stocker'
							) }
						</p>
					</div>
				</Card>
			}
		>
			<Render stats={ stats } />
		</ErrorBoundary>
	);
}

/**
 * Applies the cards filter to Stocker's cards.
 *
 * Stocker's cards are exactly as Stocker defined them (the filter works on copies, so it cannot remove, move or replace
 * them). Valid add-on cards join them; each column is sorted by `order`, ties by registration order (Stocker's cards
 * first, then add-on cards in the order the filter returned them).
 *
 * @param {Array}  liteCards Stocker's cards: `{ id, column, order, render }`, where `render` takes `{ stats }`.
 * @param {Object} context   Passed to the filter: `{ stats }`.
 * @return {{main: Array, side: Array}} Per column, entries `{ id, column, order, render, addon }`; the screen
 *         renders add-on entries (`addon: true`) with `AddonCard`.
 */
export function applyCardsSlot( liteCards, context ) {
	const liteIds = liteCards.map( ( card ) => card.id );
	const addons = collectAddonEntries( {
		slot: OVERVIEW_CARDS_FILTER,
		lite: liteCards,
		context,
		idKey: 'id',
		reserved: liteIds,
		shapeProblem,
	} );
	// Only these add-on properties reach Stocker's screen. Entries stay plain data; the screen wraps add-on ones in
	// `AddonCard`.
	const cards = [
		...liteCards.map( ( card ) => ( { ...card, addon: false } ) ),
		...addons.map( ( card ) => ( {
			id: card.id,
			column: card.column,
			order: card.order,
			render: card.render,
			addon: true,
		} ) ),
	];
	// Array.prototype.sort is stable, so equal orders keep the registration order established above.
	cards.sort( ( a, b ) => a.order - b.order );

	return {
		main: cards.filter( ( card ) => 'main' === card.column ),
		side: cards.filter( ( card ) => 'side' === card.column ),
	};
}
