/**
 * Cross-cutting screen states: unknown module, missing screen component, and the render-error boundary.
 * Copy from prototype v2 `renderSystem()`.
 */

/**
 * WordPress dependencies
 */
import { Button } from '@wordpress/components';
import { Component } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Card, EmptyState } from './card';
import PageHeader from './page-header';
import { RouteButton } from './route-link';

export function NotFound( { module } ) {
	return (
		<>
			<PageHeader title={ __( 'Page not found', 'kishkin-stocker' ) } />
			<Card>
				<EmptyState
					centered
					title={ __(
						'There’s no Stocker screen at this address',
						'kishkin-stocker'
					) }
					actions={
						<>
							<RouteButton
								variant="primary"
								target={ { module: 'home' } }
							>
								{ __( 'Go to Overview', 'kishkin-stocker' ) }
							</RouteButton>
							<RouteButton
								variant="secondary"
								target={ {
									module: 'settings',
									tab: 'modules',
								} }
							>
								{ __( 'See modules', 'kishkin-stocker' ) }
							</RouteButton>
						</>
					}
				>
					{ sprintf(
						/* translators: %s: module key from the address bar. */
						__(
							'The link points to “%s”, which isn’t an active module. It may belong to an add-on that was removed.',
							'kishkin-stocker'
						),
						module
					) }
				</EmptyState>
			</Card>
		</>
	);
}

export function ScreenFailed() {
	return (
		<>
			<PageHeader
				title={ __( 'This screen failed to load', 'kishkin-stocker' ) }
			/>
			<Card>
				<EmptyState
					centered
					title={ __(
						'Stocker couldn’t show this screen',
						'kishkin-stocker'
					) }
					actions={
						<Button
							__next40pxDefaultSize
							variant="primary"
							onClick={ () => window.location.reload() }
						>
							{ __( 'Reload page', 'kishkin-stocker' ) }
						</Button>
					}
				>
					{ __(
						'Reload the page. If it keeps happening, the add-on that adds this screen may be inactive or broken.',
						'kishkin-stocker'
					) }
				</EmptyState>
			</Card>
		</>
	);
}

export class ErrorBoundary extends Component {
	constructor( props ) {
		super( props );
		this.state = { failed: false };
	}

	static getDerivedStateFromError() {
		return { failed: true };
	}

	render() {
		return this.state.failed ? this.props.fallback : this.props.children;
	}
}
