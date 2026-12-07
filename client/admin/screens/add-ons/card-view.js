/**
 * What an add-on card says and offers for its install and licence state: a chip, a short note, one main action and
 * the extra links. The footer has the same geometry in every state, so nothing jumps when the state changes.
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * A price in US dollars.
 *
 * @param {number} amount Whole dollars.
 * @return {string} For example `$29`.
 */
export function money( amount ) {
	/* translators: %s: whole US dollars, for example 29. */
	return sprintf( __( '$%s', 'kishkin-stocker' ), String( amount ) );
}

/**
 * @param {Object}  addon               Card from REST `/addons`.
 * @param {Object}  context
 * @param {boolean} context.bundleOwned A bundle licence is active.
 * @param {boolean} context.canActivate The user has `activate_plugins`.
 * @param {string}  context.portal      Customer portal URL.
 * @param {Object}  context.prices      `prices.addon` from REST.
 * @param {boolean} context.demo        The screen is in `demo` mode (REST `mode`).
 * @return {{chip: {tone: string, label: string}, note: string, price: boolean, action: Object|null, secondary: Object|null, keyUrl: string, canDeactivate: boolean}} The view.
 */
export function cardView(
	addon,
	{ bundleOwned, canActivate, portal, prices, demo = false }
) {
	if ( demo ) {
		return demoView( addon, canActivate );
	}

	const view = {
		chip: { tone: 'none', label: __( 'Not installed', 'kishkin-stocker' ) },
		note: '',
		price: false,
		action: null,
		secondary: null,
		keyUrl: '',
		canDeactivate: false,
	};
	const license = addon.license ?? null;

	if ( 'not_installed' === addon.status ) {
		if ( bundleOwned ) {
			view.note = __( 'Included in your bundle', 'kishkin-stocker' );
			view.action = {
				kind: 'ghost',
				label: __( 'Download from your account', 'kishkin-stocker' ),
				href: portal,
				external: true,
			};
		} else if ( addon.links?.buy ) {
			view.price = true;
			view.action = {
				kind: 'primary',
				label: sprintf(
					/* translators: %s: add-on name, for example Costs. */
					__( 'Buy %s', 'kishkin-stocker' ),
					addon.name
				),
				href: addon.links.buy,
				external: true,
			};
		}

		return view;
	}

	if ( 'inactive' === addon.status ) {
		if ( ! addon.compatible ) {
			view.chip = {
				tone: 'none',
				label: sprintf(
					/* translators: %s: Stocker version, for example 1.1. */
					__( 'Needs Stocker %s', 'kishkin-stocker' ),
					addon.requires
				),
			};
			view.note = __( 'Update Stocker first', 'kishkin-stocker' );
			return view;
		}

		view.chip = {
			tone: 'low',
			label: __( 'Installed, off', 'kishkin-stocker' ),
		};
		view.note = canActivate
			? __( 'Its data is kept', 'kishkin-stocker' )
			: __( 'Ask an administrator to activate it', 'kishkin-stocker' );
		view.action = canActivate
			? {
					kind: 'primary',
					label: sprintf(
						/* translators: %s: add-on name, for example Costs. */
						__( 'Activate %s', 'kishkin-stocker' ),
						addon.name
					),
					activate: true,
				}
			: null;

		return view;
	}

	view.chip = { tone: 'ok', label: __( 'Active', 'kishkin-stocker' ) };
	view.canDeactivate = canActivate && !! addon.open_url;

	if ( addon.open_url ) {
		view.action = {
			kind: 'ghost',
			label: sprintf(
				/* translators: %s: add-on name, for example Costs. */
				__( 'Open %s', 'kishkin-stocker' ),
				addon.name
			),
			href: addon.open_url,
		};
	}

	if ( ! license ) {
		return view;
	}

	if ( 'expired' === license.state ) {
		view.chip = {
			tone: 'bad',
			label: __( 'License expired', 'kishkin-stocker' ),
		};
		view.note = __( 'Works, no updates', 'kishkin-stocker' );
		view.action = {
			kind: 'primary',
			label: sprintf(
				/* translators: %s: yearly price, for example $29. */
				__( 'Renew for %s/yr', 'kishkin-stocker' ),
				money( prices?.price ?? 29 )
			),
			href: addon.links?.renew || portal,
		};
	} else if ( 'none' === license.state ) {
		view.note = __( 'No license key yet', 'kishkin-stocker' );
		view.keyUrl = license.activation_url;
	} else if ( 'bundle' === license.state ) {
		view.note = __( 'Included in bundle', 'kishkin-stocker' );
	} else if ( license.expires ) {
		view.note = sprintf(
			/* translators: %s: date, for example March 12, 2027. */
			__( 'Renews %s', 'kishkin-stocker' ),
			license.expires
		);
	}

	return view;
}

/**
 * Demo mode: the price and a Buy link to the add-on's site page on every card, the Activate/Deactivate control kept,
 * and a chip that says whether the add-on is switched on for this demo. No licence state.
 *
 * @param {Object}  addon       Card from REST `/addons`.
 * @param {boolean} canActivate The user has `activate_plugins`.
 * @return {Object} The view, shaped like `cardView()`'s.
 */
function demoView( addon, canActivate ) {
	const view = {
		chip: { tone: 'none', label: __( 'Not installed', 'kishkin-stocker' ) },
		note: '',
		price: !! addon.links?.buy,
		action: addon.links?.buy
			? {
					kind: 'primary',
					label: __( 'Buy', 'kishkin-stocker' ),
					href: addon.links.buy,
					external: true,
				}
			: null,
		secondary: null,
		keyUrl: '',
		canDeactivate: false,
		demo: true,
	};

	if ( 'active' === addon.status ) {
		view.chip = {
			tone: 'ok',
			label: __( 'Demo: enabled for you', 'kishkin-stocker' ),
		};
		view.canDeactivate = canActivate && !! addon.open_url;

		if ( addon.open_url ) {
			view.secondary = {
				kind: 'ghost',
				label: __( 'Open', 'kishkin-stocker' ),
				href: addon.open_url,
			};
		}
	} else if ( 'inactive' === addon.status && ! addon.compatible ) {
		view.chip = {
			tone: 'none',
			label: sprintf(
				/* translators: %s: Stocker version, for example 1.1. */
				__( 'Needs Stocker %s', 'kishkin-stocker' ),
				addon.requires
			),
		};
	} else if ( 'inactive' === addon.status ) {
		view.chip = {
			tone: 'low',
			label: __( 'Demo: off, try it', 'kishkin-stocker' ),
		};

		if ( canActivate ) {
			view.secondary = {
				kind: 'ghost',
				label: __( 'Activate', 'kishkin-stocker' ),
				activate: true,
			};
		}
	}

	return view;
}
