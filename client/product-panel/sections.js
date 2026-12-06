/**
 * Add-on sections for the product panel (spec §2.4.4): applies `stocker.productPanel.sections`, validates what
 * comes back and renders every section below the result strip inside an error boundary. Sections are displays only:
 * the panel saves through hidden inputs on the WooCommerce form, so a section must not render named form controls.
 */

/**
 * WordPress dependencies
 */
import { useEffect, useMemo, useRef } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { collectAddonEntries } from '../admin/slots/entries';
import { isSlug } from '../shared/slot-rules';
import SectionBoundary from './section-boundary';

export const PRODUCT_PANEL_SECTIONS_FILTER = 'stocker.productPanel.sections';

/**
 * Why an entry cannot become an add-on section, or null when its shape is fine. Id uniqueness is checked afterwards,
 * across the whole list.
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
	if ( 'string' !== typeof entry.title || '' === entry.title.trim() ) {
		return 'the title must be a non-empty string';
	}
	if ( 'function' !== typeof entry.render ) {
		return 'render must be a material';
	}
	return null;
}

/**
 * Applies the sections filter. Stocker has no sections of its own, so the filter starts from an empty list and every valid
 * entry it returns is an add-on section, in the order returned. Invalid and duplicate entries are dropped (logged under
 * `SCRIPT_DEBUG`); a filter that throws or returns a non-array yields none.
 *
 * @param {Object} context Passed to the filter; see `buildContext()`.
 * @return {Array} Sections as `{ id, title, render }`.
 */
export function applySectionsSlot( context ) {
	return collectAddonEntries( {
		slot: PRODUCT_PANEL_SECTIONS_FILTER,
		lite: [],
		context,
		idKey: 'id',
		reserved: [],
		shapeProblem,
	} ).map( ( entry ) => ( {
		id: entry.id,
		title: entry.title,
		render: entry.render,
	} ) );
}

/**
 * Builds the context an add-on sees: copies of the panel's state, so an add-on cannot change what the panel renders.
 *
 * @param {Object} state The panel's live state: `productId`, `parentId`, `kind`, `lines`, `ownLines`,
 *                       `variationMode`, `stockMode`, `itemsById` and `preview`.
 * @return {Object} The context.
 */
export function buildContext( state ) {
	const copyLines = ( lines ) =>
		lines.map( ( line ) => ( {
			item_id: line.item_id,
			quantity: line.quantity,
		} ) );

	return {
		productId: state.productId,
		parentId: state.parentId,
		kind: state.kind,
		lines: copyLines( state.lines ),
		ownLines: copyLines( state.ownLines ),
		variationMode: state.variationMode,
		stockMode: state.stockMode,
		itemsById: Object.fromEntries(
			Object.entries( state.itemsById ).map( ( [ id, item ] ) => [
				id,
				{ ...item },
			] )
		),
		preview: {
			buildable: state.preview.buildable,
			bottleneckItemId: state.preview.bottleneckItemId,
			invalid: state.preview.invalid,
		},
	};
}

/**
 * One add-on section. A stable component type, so a section keeps its state while the panel's context changes and the
 * slot is applied again.
 *
 * @param {Object} props
 * @param {Object} props.section Valid section: `{ id, title, render }`; `render` is the add-on's component.
 * @param {Object} props.context Props handed to the section's component, and nothing else.
 */
export function AddonSection( { section, context } ) {
	const { id, title, render: Render } = section;
	const body = useRef( null );
	const warned = useRef( false );

	// Under SCRIPT_DEBUG, tell the developer a section renders a form control the panel would not save.
	useEffect( () => {
		if (
			warned.current ||
			true !== window.stockerProductPanel?.scriptDebug
		) {
			return;
		}

		const control = body.current?.querySelector( '[name]' );

		if ( control ) {
			warned.current = true;
			// eslint-disable-next-line no-console
			console.warn(
				`Stocker: the "${ id }" section of "${ PRODUCT_PANEL_SECTIONS_FILTER }" renders a control named "${ control.getAttribute(
					'name'
				) }". Sections are displays only: the panel saves through hidden inputs, so save through your own REST call.`
			);
		}
	} );

	return (
		<section className="ks-addon-section" data-section={ id }>
			<h4>{ title }</h4>
			<div ref={ body }>
				<SectionBoundary>
					<Render { ...context } />
				</SectionBoundary>
			</div>
		</section>
	);
}

/**
 * Renders the add-on sections for one panel.
 *
 * @param {Object} props The panel's live state; see `buildContext()`.
 */
export function ProductPanelSections( props ) {
	const {
		productId,
		parentId,
		kind,
		lines,
		ownLines,
		variationMode,
		stockMode,
		itemsById,
		preview,
	} = props;
	const state = {
		productId,
		parentId,
		kind,
		lines,
		ownLines,
		variationMode,
		stockMode,
		itemsById,
		preview,
	};
	const context = useMemo(
		() => buildContext( state ),
		// eslint-disable-next-line react-hooks/exhaustive-deps -- `state` is rebuilt every render from these.
		[
			productId,
			parentId,
			kind,
			lines,
			ownLines,
			variationMode,
			stockMode,
			itemsById,
			preview,
		]
	);
	// The filter gets its own copy: whatever it does to it, the sections render from `context`.
	const sections = useMemo(
		() => applySectionsSlot( buildContext( context ) ),
		[ context ]
	);

	return sections.map( ( section ) => (
		<AddonSection
			key={ section.id }
			section={ section }
			context={ context }
		/>
	) );
}
