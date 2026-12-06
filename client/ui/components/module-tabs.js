/**
 * Sub-navigation tabs within a module, in WordPress' own `nav-tab-wrapper` markup (UX §9 rule 6).
 */

/**
 * Internal dependencies
 */
import RouteLink from './route-link';

export function ModuleTabs( { module, current, label, items } ) {
	return (
		<nav className="nav-tab-wrapper" aria-label={ label }>
			{ items.map( ( item ) => (
				<RouteLink
					key={ item.view }
					className={
						current === item.view
							? 'nav-tab nav-tab-active'
							: 'nav-tab'
					}
					target={ { module, view: item.view } }
					aria-current={ current === item.view ? 'page' : undefined }
				>
					{ item.label }
				</RouteLink>
			) ) }
		</nav>
	);
}
