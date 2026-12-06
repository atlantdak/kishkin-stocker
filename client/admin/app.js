/**
 * Stocker admin app root: resolves the current screen, wraps it in the router and an error boundary.
 */

/**
 * External dependencies
 */
import {
	Snackbars,
	ErrorBoundary,
	NotFound,
	ScreenFailed,
	RouterProvider,
	useRouter,
} from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { useMemo } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { AdjustStockProvider } from './components/adjust-stock/context';
import { findComponent, getRouteComponents } from './routes';

function Screen( { entries } ) {
	const { resolution } = useRouter();

	if ( 'unknown_module' === resolution.status ) {
		return <NotFound module={ resolution.module } />;
	}

	const ScreenComponent = findComponent(
		entries,
		resolution.module,
		resolution.view
	);

	if ( ! ScreenComponent ) {
		return <ScreenFailed />;
	}

	return (
		<ErrorBoundary
			key={ `${ resolution.module }/${ resolution.view }/${ resolution.id }` }
			fallback={ <ScreenFailed /> }
		>
			<ScreenComponent />
		</ErrorBoundary>
	);
}

export default function App( { boot } ) {
	// Filters are read at first render: every add-on script is a dependency of this bundle and has already run.
	const entries = useMemo( getRouteComponents, [] );

	if ( ! boot ) {
		return <ScreenFailed />;
	}

	return (
		<ErrorBoundary fallback={ <ScreenFailed /> }>
			<RouterProvider boot={ boot }>
				<AdjustStockProvider>
					<Screen entries={ entries } />
					<Snackbars />
				</AdjustStockProvider>
			</RouterProvider>
		</ErrorBoundary>
	);
}
