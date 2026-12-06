/**
 * Internal dependencies
 */
import { PAGE } from './url';

const SELECTOR = '#toplevel_page_stocker .wp-submenu a';

/**
 * Cosmetic highlight sync after in-app navigation. The server-side `submenu_file` filter stays authoritative on load.
 *
 * @param {{module: string|null, view: string|null}} entry Submenu entry parameters.
 * @param {Document|Element}                         root  Search root.
 * @return {boolean} Whether an entry matched.
 */
export function syncAdminMenu( entry, root = document ) {
	let matched = false;

	root.querySelectorAll( SELECTOR ).forEach( ( link ) => {
		const params = new URL(
			link.getAttribute( 'href' ),
			'https://example.invalid/wp-admin/'
		).searchParams;
		const isCurrent =
			! matched &&
			PAGE === params.get( 'page' ) &&
			( params.get( 'module' ) ?? null ) === entry.module &&
			( params.get( 'view' ) ?? null ) === entry.view;

		matched = matched || isCurrent;
		link.classList.toggle( 'current', isCurrent );
		link.closest( 'li' )?.classList.toggle( 'current', isCurrent );

		if ( isCurrent ) {
			link.setAttribute( 'aria-current', 'page' );
		} else {
			link.removeAttribute( 'aria-current' );
		}
	} );

	return matched;
}
