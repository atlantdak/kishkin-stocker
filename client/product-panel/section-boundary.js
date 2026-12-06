/**
 * Error boundary around one add-on section of the product panel. The panel bundle has no UI kit (the kit is not
 * loaded in the product editor), so this is its own small boundary instead of `ErrorBoundary` from `@stocker/ui`.
 */

/**
 * WordPress dependencies
 */
import { Component } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export default class SectionBoundary extends Component {
	constructor( props ) {
		super( props );
		this.state = { failed: false };
	}

	static getDerivedStateFromError() {
		return { failed: true };
	}

	render() {
		if ( this.state.failed ) {
			return (
				<p className="ks-muted">
					{ __( 'This section couldn’t load.', 'kishkin-stocker' ) }
				</p>
			);
		}

		return this.props.children;
	}
}
