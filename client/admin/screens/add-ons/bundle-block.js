/**
 * The bundle block: the founding offer, or a calm "your bundle" status once a bundle licence is active.
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { money } from './card-view';
import { ExternalAnchor } from './parts';

function Stage( { addons } ) {
	return (
		<div className="ks-ao-stage" aria-hidden="true">
			<div className="ks-ao-stage__tiles">
				{ addons
					.filter( ( addon ) => addon.icon && addon.tagline )
					.map( ( addon ) => (
						<div className="ks-ao-stage__tile" key={ addon.slug }>
							<img
								src={ addon.icon }
								alt=""
								width="64"
								height="64"
							/>
							<span>{ addon.name }</span>
						</div>
					) ) }
				<div className="ks-ao-stage__tile is-future">
					<span className="ks-ao-stage__plus">+</span>
					<span>{ __( 'More soon', 'kishkin-stocker' ) }</span>
				</div>
			</div>
		</div>
	);
}

/**
 * @param {Object}  props
 * @param {Object}  props.bundle  `bundle` from REST `/addons`.
 * @param {Object}  props.prices  `prices` from REST `/addons`.
 * @param {Object}  props.license `license` from REST `/addons`.
 * @param {Array}   props.addons  Cards.
 * @param {boolean} props.demo    Demo mode: always the offer, priced as "All N for X instead of Y".
 */
export default function BundleBlock( {
	bundle,
	prices,
	license,
	addons,
	demo = false,
} ) {
	const count = addons.filter( ( addon ) => addon.tagline ).length;
	const missing = addons.some(
		( addon ) => addon.tagline && 'not_installed' === addon.status
	);

	if ( bundle.owned && ! demo ) {
		return (
			<section
				className="ks-ao-bundle is-owned"
				aria-labelledby="ks-ao-bundle-title"
			>
				<span className="ks-ao-bundle__tag">
					{ __( 'Your bundle', 'kishkin-stocker' ) }
				</span>
				<div className="ks-ao-bundle__main">
					<span className="ks-ao-kicker">
						{ __( 'All add-ons', 'kishkin-stocker' ) }
					</span>
					<h2 className="ks-ao-bundle__title" id="ks-ao-bundle-title">
						{ __( 'Every add-on is yours', 'kishkin-stocker' ) }
					</h2>
					<ul className="ks-ao-checks">
						{ bundle.renews && (
							<li>
								{ sprintf(
									/* translators: 1: date, 2: yearly price, for example $69. */
									__(
										'Renews %1$s for %2$s/yr',
										'kishkin-stocker'
									),
									bundle.renews,
									money( prices.bundle.price )
								) }
							</li>
						) }
						<li>
							{ __(
								'Updates and e-mail support included',
								'kishkin-stocker'
							) }
						</li>
						{ missing && (
							<li>
								{ __(
									'Download the rest from your account, one zip each',
									'kishkin-stocker'
								) }
							</li>
						) }
					</ul>
					<div className="ks-ao-bundle__buy">
						<a
							className="ks-kbtn ks-kbtn--ghost"
							href={ license.account_url }
						>
							{ __( 'Manage license', 'kishkin-stocker' ) }
						</a>
					</div>
				</div>
				<Stage addons={ addons } />
			</section>
		);
	}

	return (
		<section className="ks-ao-bundle" aria-labelledby="ks-ao-bundle-title">
			<span className="ks-ao-bundle__tag">
				{ __( 'Founding price', 'kishkin-stocker' ) }
			</span>
			<div className="ks-ao-bundle__main">
				<span className="ks-ao-kicker">
					{ __( 'All add-ons', 'kishkin-stocker' ) }
				</span>
				<h2 className="ks-ao-bundle__title" id="ks-ao-bundle-title">
					{ __(
						'Get all three, and the ones we make next',
						'kishkin-stocker'
					) }
				</h2>
				<ul className="ks-ao-checks">
					<li>
						{ __(
							'Costs, Purchasing and Production on one license',
							'kishkin-stocker'
						) }
					</li>
					<li>
						{ __(
							'Future add-ons included while your license is active',
							'kishkin-stocker'
						) }
					</li>
					<li>
						{ __(
							'Updates and e-mail support for a year',
							'kishkin-stocker'
						) }
					</li>
				</ul>
				<div className="ks-ao-bundle__buy">
					{ demo ? (
						<p className="ks-ao-bundle__price is-demo">
							{ sprintf(
								/* translators: 1: number of add-ons, 2: bundle first-year price, for example $49, 3: the add-ons' yearly prices added up, for example $87. */
								__(
									'All %1$d for %2$s instead of %3$s',
									'kishkin-stocker'
								),
								count,
								money( prices.bundle.founding ),
								money( prices.addon.price * count )
							) }
						</p>
					) : (
						<div className="ks-ao-bundle__price">
							<span className="ks-ao-bundle__num">
								{ money( prices.bundle.founding ) }
							</span>
							<span>
								{ __( 'first year', 'kishkin-stocker' ) }
							</span>
							<s>
								<span className="screen-reader-text">
									{ __(
										'Regular price:',
										'kishkin-stocker'
									) }
								</span>
								{ money( prices.bundle.price ) }
							</s>
						</div>
					) }
					{ bundle.buy && (
						<ExternalAnchor
							className="ks-kbtn ks-kbtn--primary"
							href={ bundle.buy }
						>
							{ __( 'Buy all add-ons', 'kishkin-stocker' ) }
						</ExternalAnchor>
					) }
				</div>
				{ ! demo && (
					<p className="ks-ao-bundle__compare">
						{ sprintf(
							/* translators: 1: first-year total, for example $57, 2: yearly total after that, 3: bundle yearly price. */
							__(
								'One by one: %1$s first year, then %2$s/yr. The bundle renews at %3$s/yr.',
								'kishkin-stocker'
							),
							money( prices.addon.founding * count ),
							money( prices.addon.price * count ),
							money( prices.bundle.price )
						) }
					</p>
				) }
			</div>
			<Stage addons={ addons } />
		</section>
	);
}
