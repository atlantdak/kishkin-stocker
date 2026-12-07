/**
 * Small building blocks of the Add-ons screen: brand buttons and links that open the product site in a new tab.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * A link to another site, opened in a new tab and announced as such.
 *
 * @param {Object} props
 * @param {string} props.href        URL.
 * @param {string} props.className   Classes.
 * @param {*}      props.children    Link text.
 * @param {string} props.describedBy Id of an element that describes the link, or empty.
 */
export function ExternalAnchor( {
	href,
	className = 'ks-ao-link',
	children,
	describedBy,
} ) {
	return (
		<a
			className={ className }
			href={ href }
			aria-describedby={ describedBy }
			target="_blank"
			rel="noopener noreferrer"
		>
			{ children }
			<span aria-hidden="true" className="ks-ao-ext">
				{ ' ↗' }
			</span>
			<span className="screen-reader-text">
				{ __( '(opens in a new tab)', 'kishkin-stocker' ) }
			</span>
		</a>
	);
}

/**
 * The card or panel action as a brand button: `primary` (rust, pressed edge) or `ghost` (ink ring).
 *
 * @param {Object}   props
 * @param {Object}   props.action      `{ kind, label, href?, external?, activate? }`.
 * @param {boolean}  props.block       Full width.
 * @param {boolean}  props.disabled    Disabled while a request runs.
 * @param {string}   props.busyLabel   Text while busy, or empty.
 * @param {string}   props.describedBy Id of the add-on title.
 * @param {Function} props.onActivate  Runs for the activate action.
 */
export function ActionButton( {
	action,
	block = false,
	disabled = false,
	busyLabel = '',
	describedBy,
	onActivate,
} ) {
	const className = `ks-kbtn ks-kbtn--${ action.kind }${
		block ? ' ks-kbtn--block' : ''
	}`;

	if ( action.activate ) {
		return (
			<button
				type="button"
				className={ className }
				disabled={ disabled }
				aria-describedby={ describedBy }
				onClick={ onActivate }
			>
				{ busyLabel || action.label }
			</button>
		);
	}

	if ( action.external ) {
		return (
			<ExternalAnchor
				className={ className }
				href={ action.href }
				describedBy={ describedBy }
			>
				{ action.label }
			</ExternalAnchor>
		);
	}

	return (
		<a
			className={ className }
			href={ action.href }
			aria-describedby={ describedBy }
		>
			{ action.label }
		</a>
	);
}
