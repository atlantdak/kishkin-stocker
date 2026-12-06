/**
 * In-app navigation link/button that renders a real `<a href>` and intercepts unmodified clicks.
 */

/**
 * WordPress dependencies
 */
import { Button } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { useRouter } from '../router/router-context';

export default function RouteLink( { target, query, children, ...props } ) {
	const { linkProps } = useRouter();

	return (
		<a { ...props } { ...linkProps( target, query ) }>
			{ children }
		</a>
	);
}

// Button styling with real link semantics (`Button` renders an `<a>` when given `href`).
export function RouteButton( { target, query, children, ...props } ) {
	const { linkProps } = useRouter();

	return (
		<Button
			__next40pxDefaultSize
			{ ...props }
			{ ...linkProps( target, query ) }
		>
			{ children }
		</Button>
	);
}
