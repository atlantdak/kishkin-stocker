/**
 * Screen page header in the WordPress admin form (UX §9 rule 2): breadcrumbs, `h1.wp-heading-inline`, the title action
 * as `a.page-title-action`, `hr.wp-header-end` and the sub-navigation. WordPress moves admin notices after the
 * `wp-header-end` rule, so the markup is the one core screens use.
 */

/**
 * WordPress dependencies
 */
import { useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useOptionalRouter, useScreenTitle } from '../router/router-context';
import { ChevronIcon } from './icons';
import RouteLink from './route-link';

/**
 * The button next to the screen title (Add component, Add new). Renders a link when it has a `target` (in-app route)
 * or an `href`, a button otherwise; both carry WordPress' `page-title-action` look.
 *
 * @param {Object}   props
 * @param {Object}   [props.target]  In-app route target, see `RouteLink`.
 * @param {Object}   [props.query]   Extra query of the route.
 * @param {string}   [props.href]    Plain link.
 * @param {Function} [props.onClick] Click handler of the button form.
 * @param {Object}   props.children  The label.
 */
export function TitleAction( { target, query, href, onClick, children } ) {
	if ( target ) {
		return (
			<RouteLink
				className="page-title-action"
				target={ target }
				query={ query }
			>
				{ children }
			</RouteLink>
		);
	}

	if ( href ) {
		return (
			<a className="page-title-action" href={ href }>
				{ children }
			</a>
		);
	}

	return (
		<button type="button" className="page-title-action" onClick={ onClick }>
			{ children }
		</button>
	);
}

/**
 * Page header (design v2 §1.6): breadcrumb, a row with the title and its status pill on the left and the action group
 * on the right, then the meta row and the sub-navigation. Wrap priority: the title wraps (two lines at most, then an
 * ellipsis with the full title in `title`); the action group never shrinks and moves to its own row first; at 782px
 * and below it always sits under the title.
 *
 * @param {Object}  props
 * @param {string}  props.title   Screen title.
 * @param {boolean} props.ready   Whether the title is final (announced to screen readers once ready).
 * @param {Array}   props.crumbs  `[ { label, target, query } ]`; the last entry is the current page.
 * @param {*}       props.pill    Status pill next to the title.
 * @param {Array}   props.meta    Meta row entries, joined by a middle dot.
 * @param {*}       props.actions Header buttons: secondary first, at most one primary, then the overflow menu.
 * @param {*}       props.tabs    Secondary navigation.
 * @param {string}  [props.brand] Add-on slug whose mascot icon (from `boot.brand.addons`) leads the title.
 */
export default function PageHeader( {
	title,
	ready = true,
	crumbs = [],
	pill = null,
	meta = [],
	actions = null,
	tabs = null,
	brand = '',
} ) {
	const headingRef = useRef( null );
	const router = useOptionalRouter();
	const icon = brand ? router?.boot?.brand?.addons?.[ brand ] : null;
	useScreenTitle( title, ready, headingRef );

	return (
		<header className="ks-page-header">
			{ crumbs.length > 0 && (
				<nav aria-label={ __( 'Breadcrumb', 'kishkin-stocker' ) }>
					<ol className="ks-crumbs">
						{ crumbs.map( ( crumb, index ) =>
							index < crumbs.length - 1 ? (
								<li key={ crumb.label }>
									<RouteLink
										target={ crumb.target }
										query={ crumb.query }
									>
										{ crumb.label }
									</RouteLink>
									<ChevronIcon size={ 12 } />
								</li>
							) : (
								<li key={ crumb.label }>
									<span aria-current="page">
										{ crumb.label }
									</span>
								</li>
							)
						) }
					</ol>
				</nav>
			) }
			<div className="ks-page-header__row">
				<div className="ks-page-header__title">
					{ icon && (
						<img
							className="ks-page-header__brand"
							src={ icon }
							alt=""
							width="40"
							height="40"
						/>
					) }
					<h1
						className="wp-heading-inline"
						ref={ headingRef }
						tabIndex={ -1 }
						title={ 'string' === typeof title ? title : undefined }
					>
						{ title }
					</h1>
					{ pill }
				</div>
				{ actions && (
					<div className="ks-header-actions ks-page-header__actions">
						{ actions }
					</div>
				) }
			</div>
			<hr className="wp-header-end" />
			{ meta.length > 0 && (
				<p className="ks-meta">
					{ meta.map( ( entry, index ) => (
						<span key={ index }>{ entry }</span>
					) ) }
				</p>
			) }
			{ tabs }
		</header>
	);
}
