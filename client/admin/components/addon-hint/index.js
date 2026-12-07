/**
 * One quiet add-on hint under the page header of the Stocker screen where the add-on helps most (`boot.addonHints`,
 * from `AddonHints`). Shown only while the add-on is not installed; the close button and "Not now" hide it for good
 * for this user. Not an admin notice, never outside Stocker screens.
 */

/**
 * External dependencies
 */
import { useRouter } from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { dismissAddonHint } from '../../data/api';

export default function AddonHint() {
	const { boot, resolution } = useRouter();
	const [ hidden, setHidden ] = useState( false );
	const hint = ( boot?.addonHints ?? [] ).find(
		( entry ) =>
			entry.module === resolution?.module &&
			entry.view === resolution?.view
	);

	if ( ! hint || hidden ) {
		return null;
	}

	const dismiss = () => {
		setHidden( true );
		dismissAddonHint( hint.slug ).catch( () => {} );
	};
	const titleId = `ks-hint-${ hint.slug }`;

	return (
		<section className="ks-hint" aria-labelledby={ titleId }>
			<span className="ks-hint__tile">
				{ boot.brand?.addons?.[ hint.slug ] && (
					<img
						src={ boot.brand.addons[ hint.slug ] }
						alt=""
						width="52"
						height="52"
					/>
				) }
			</span>
			<div className="ks-hint__body">
				<span className="ks-hint__kicker">{ hint.kicker }</span>
				<h2 className="ks-hint__title" id={ titleId }>
					{ hint.title }
				</h2>
				<p className="ks-hint__text">{ hint.text }</p>
			</div>
			<div className="ks-hint__actions">
				<a
					className="ks-kbtn ks-kbtn--primary ks-kbtn--sm"
					href={ hint.url }
					aria-describedby={ titleId }
				>
					{ __( 'See how it works', 'kishkin-stocker' ) }
				</a>
				<button
					type="button"
					className="ks-hint__later"
					onClick={ dismiss }
				>
					{ __( 'Not now', 'kishkin-stocker' ) }
				</button>
			</div>
			<button
				type="button"
				className="ks-hint__close"
				aria-label={ __(
					'Dismiss this tip for good',
					'kishkin-stocker'
				) }
				onClick={ dismiss }
			>
				<span aria-hidden="true">×</span>
			</button>
		</section>
	);
}
