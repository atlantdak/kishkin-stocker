/**
 * Add-on tabs for the Settings screen (spec §2.4.3.3): applies `stocker.settings.tabs` to Stocker's own tabs and
 * validates what comes back. An add-on tab owns its state and save button.
 */

/**
 * External dependencies
 */
import { ErrorBoundary } from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { SETTINGS_TABS_FILTER } from '../extension';
import { isSlug } from '../../shared/slot-rules';
import { collectAddonEntries } from './entries';

// Keys of Stocker's tabs. Reserved whether or not the tab shows (`data` is hidden without `canDeleteData`).
const RESERVED_KEYS = [
	'general',
	'holds',
	'notifications',
	'tools',
	'data',
	'modules',
];

/**
 * Why an entry cannot become an add-on tab, or null when its shape is fine.
 *
 * @param {*} entry Entry returned by the filter.
 * @return {string|null} The reason, or null.
 */
function shapeProblem( entry ) {
	if ( ! entry || 'object' !== typeof entry ) {
		return 'the entry is not an object';
	}
	if ( ! isSlug( entry.key ) ) {
		return 'the key must be 1 to 40 lowercase letters, digits or hyphens';
	}
	if ( 'string' !== typeof entry.label || '' === entry.label.trim() ) {
		return 'the label must be a non-empty string';
	}
	if ( 'function' !== typeof entry.render ) {
		return 'render must be a material';
	}
	return null;
}

// Stocker draws its own tabs; the filter only needs their keys and labels, so this stands in for their `render`.
const liteRender = () => null;

/**
 * Applies the tabs filter to Stocker's tabs and returns the add-on tabs.
 *
 * @param {Array}  liteTabs Stocker's visible tabs, in order: `{ key, label }`.
 * @param {Object} context  Passed to the filter: `{ boot }`.
 * @return {Array} Valid add-on tabs `{ key, label, render }`, in the order the filter returned them.
 */
export function applyTabsSlot( liteTabs, context ) {
	return collectAddonEntries( {
		slot: SETTINGS_TABS_FILTER,
		lite: liteTabs.map( ( tab ) => ( { ...tab, render: liteRender } ) ),
		context,
		idKey: 'key',
		reserved: RESERVED_KEYS,
		shapeProblem,
	} ).map( ( tab ) => ( {
		key: tab.key,
		label: tab.label,
		render: tab.render,
	} ) );
}

/**
 * Renders an add-on tab inside an error boundary. The tab gets no props: it owns its state and its save button.
 *
 * @param {Object} props
 * @param {Object} props.tab An entry returned by `applyTabsSlot()`.
 */
export function AddonTab( { tab } ) {
	const Render = tab.render;

	return (
		<ErrorBoundary
			key={ tab.key }
			fallback={
				<p className="ks-muted">
					{ __( 'This tab couldn’t load.', 'kishkin-stocker' ) }
				</p>
			}
		>
			<Render />
		</ErrorBoundary>
	);
}
