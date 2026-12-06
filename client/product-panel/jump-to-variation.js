/**
 * "Edit recipe" in the Variations summary: opens WooCommerce's Variations tab, expands the variation's panel and
 * scrolls it into view. WooCommerce loads the variation panels over AJAX the first time the tab opens, so when the
 * panel is not there yet this waits (up to `timeout` ms) for it to appear.
 */

function findPanel( variationId ) {
	const field = Array.from(
		document.querySelectorAll( 'input.variable_post_id' )
	).find( ( input ) => String( variationId ) === input.value );

	return field?.closest( '.woocommerce_variation' ) ?? null;
}

function reveal( panel ) {
	const content = panel.querySelector( '.woocommerce_variable_attributes' );
	const header = panel.querySelector( 'h3' );

	if ( header && content && 'none' === content.style.display ) {
		header.click();
	}

	panel.scrollIntoView?.( { block: 'start' } );
}

/**
 * @param {number} variationId Variation ID.
 * @param {number} timeout     Most milliseconds to wait for the panel to load.
 * @return {Promise<boolean>} Whether the variation panel was found.
 */
export default function jumpToVariation( variationId, timeout = 5000 ) {
	const tab = document.querySelector(
		'.variations_options a, .variations_tab a'
	);
	if ( tab ) {
		tab.click();
	}

	const ready = findPanel( variationId );
	if ( ready ) {
		reveal( ready );
		return Promise.resolve( true );
	}

	return new Promise( ( resolve ) => {
		const observer = new window.MutationObserver( () => {
			const panel = findPanel( variationId );
			if ( panel ) {
				finish( panel );
			}
		} );
		const timer = window.setTimeout( () => finish( null ), timeout );
		function finish( panel ) {
			observer.disconnect();
			window.clearTimeout( timer );
			if ( panel ) {
				reveal( panel );
			}
			resolve( !! panel );
		}
		observer.observe( document.body, { childList: true, subtree: true } );
	} );
}
