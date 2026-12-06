/**
 * Shared card and empty-state layout primitives.
 *
 * Card (design v2 §1.8): white, 1px border, 4px radius, no shadow; a 48px header with the title and one action,
 * divided from the body by a light divider; no grey header bands. A table goes straight into the card (or into a
 * `ks-card__body--flush` body) and uses the card frame.
 */

/**
 * WordPress dependencies
 */
import { createElement } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { BoxIcon } from './icons';

export function Card( {
	title,
	help,
	actions,
	headingLevel = 2,
	footer,
	className = '',
	children,
	...props
} ) {
	return (
		<section className={ `ks-card ${ className }`.trim() } { ...props }>
			{ title && (
				<div className="ks-card__head">
					<div className="ks-card__head-text">
						{ createElement(
							`h${ headingLevel }`,
							{ className: 'ks-h2' },
							title
						) }
						{ help && <p className="ks-card__help">{ help }</p> }
					</div>
					{ actions }
				</div>
			) }
			{ children }
			{ footer && <div className="ks-card__foot">{ footer }</div> }
		</section>
	);
}

/**
 * Empty state (UX §9 rule 6). By default a card of its own: an icon, a headline, one paragraph, the primary and the
 * secondary action and, on first-run screens, a numbered hint of the three steps. `centered` is the inline form for a
 * place that already sits in a card or a table ("No materials match"): the same text, no card of its own, no icon.
 *
 * @param {Object}  props
 * @param {string}  props.title
 * @param {*}       props.children     The explanation paragraph.
 * @param {*}       props.actions      The primary and secondary buttons.
 * @param {boolean} props.centered     Inline form without a card.
 * @param {Array}   props.steps        Optional `[ { title, text } ]` hint, shown as a numbered list.
 * @param {*}       props.icon         Optional icon node; a box by default.
 * @param {number}  props.headingLevel
 */
export function EmptyState( {
	title,
	children,
	actions,
	centered = false,
	steps = null,
	icon = <BoxIcon size={ 28 } />,
	headingLevel = 2,
} ) {
	return (
		<div
			className={
				centered
					? 'ks-empty ks-empty--center'
					: 'ks-card ks-empty ks-empty--center ks-empty--card'
			}
		>
			{ ! centered && (
				<span className="ks-empty__icon" aria-hidden="true">
					{ icon }
				</span>
			) }
			{ createElement( `h${ headingLevel }`, null, title ) }
			{ children && <p>{ children }</p> }
			{ actions && <div className="ks-header__actions">{ actions }</div> }
			{ steps && (
				<ol className="ks-empty__steps">
					{ steps.map( ( step ) => (
						<li key={ step.title }>
							<strong>{ step.title }</strong>
							<span>{ step.text }</span>
						</li>
					) ) }
				</ol>
			) }
		</div>
	);
}
