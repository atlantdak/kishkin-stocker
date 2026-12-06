/**
 * Loading skeletons.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

export function SkeletonLine( { width = '100%', height = undefined } ) {
	return (
		<span className="ks-skel ks-skel--line" style={ { width, height } } />
	);
}

export function SkeletonCard( { rows = 3 } ) {
	return (
		<div className="ks-card" aria-hidden="true">
			<div className="ks-card__head">
				<SkeletonLine width="38%" height="16px" />
			</div>
			<div className="ks-card__body ks-stack ks-stack--compact">
				{ Array.from( { length: rows }, ( _, index ) => (
					<div className="ks-skel-row" key={ index }>
						<SkeletonLine
							width={ `${ 70 - ( ( index * 9 ) % 30 ) }%` }
						/>
						<SkeletonLine />
					</div>
				) ) }
			</div>
		</div>
	);
}

export function LoadingRegion( { children } ) {
	return (
		<div role="status" aria-live="polite">
			<span className="screen-reader-text">
				{ __( 'Loading…', 'kishkin-stocker' ) }
			</span>
			<div aria-hidden="true">{ children }</div>
		</div>
	);
}
