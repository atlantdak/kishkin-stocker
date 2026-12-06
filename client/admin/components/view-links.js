/**
 * The `subsubsub` views links above a list (All (12) | Low (3) | Out (1)), in WordPress' own markup.
 */

/**
 * @param {Object}   props
 * @param {string}   props.label    Accessible name of the navigation.
 * @param {Array}    props.views    `{ key, label, count, href }` for each link; a view with `count` of `null` shows
 *                                  no number.
 * @param {string}   props.current  Key of the current view.
 * @param {Function} props.onSelect Called with the key when a link is followed without a modifier key.
 */
export default function ViewLinks( { label, views, current, onSelect } ) {
	return (
		<ul className="subsubsub ks-views" aria-label={ label }>
			{ views.map( ( view, index ) => (
				<li key={ view.key } className={ view.key }>
					<a
						href={ view.href }
						className={ current === view.key ? 'current' : '' }
						aria-current={
							current === view.key ? 'page' : undefined
						}
						onClick={ ( event ) => {
							if (
								event.metaKey ||
								event.ctrlKey ||
								event.shiftKey ||
								event.altKey ||
								0 !== event.button
							) {
								return;
							}
							event.preventDefault();
							onSelect( view.key );
						} }
					>
						{ view.label }
						{ null !== view.count && (
							<>
								{ ' ' }
								<span className="count">({ view.count })</span>
							</>
						) }
					</a>
					{ index < views.length - 1 && ' |\u00a0' }
				</li>
			) ) }
		</ul>
	);
}
