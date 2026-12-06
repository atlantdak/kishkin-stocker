/**
 * Locks WooCommerce's native stock quantity field while Stocker materializes it, with an explanatory note and a link
 * to the Recipe tab.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

const NOTE_CLASS = 'stocker-stock-note';

// Opens WooCommerce's own Recipe tab, the one Stocker adds to Product data.
function openRecipeTab( event ) {
	event.preventDefault();
	document.querySelector( '.stocker_tab a' )?.click();
}

// Native stock quantity is materialized by Stocker; the server corrects manual edits (MaterializationService).
export function lockStockField( input, managed ) {
	if ( ! input ) {
		return;
	}

	input.readOnly = managed;
	const holder = input.closest( 'p' ) ?? input.parentElement;
	const existing = holder?.querySelector( `.${ NOTE_CLASS }` );

	if ( managed && holder && ! existing ) {
		// Under the disabled field, inside its row, so it lines up with the input in both Woo layouts.
		const note = document.createElement( 'span' );
		note.className = NOTE_CLASS;
		note.append(
			`${ __( 'Calculated from materials by Stocker.', 'kishkin-stocker' ) } `
		);

		const link = document.createElement( 'a' );
		link.href = '#stocker_product_data';
		link.textContent = __( 'Edit recipe', 'kishkin-stocker' );
		link.addEventListener( 'click', openRecipeTab );
		note.append( link );
		holder.append( note );
	}

	if ( ! managed && existing ) {
		existing.remove();
	}
}
