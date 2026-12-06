/**
 * WP_List_Table pagination (design v2 §1.7): `N items « ‹ [n] of M › »`, the same markup and classes as core's
 * `tablenav-pages`, so it takes the WooCommerce look. Replaces DataViews' own "Page 1 of 9" pager.
 */

/**
 * WordPress dependencies
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

export function formatCount( value ) {
	return new Intl.NumberFormat(
		document.documentElement.lang || undefined
	).format( value );
}

export function itemsLabel( totalItems ) {
	return sprintf(
		/* translators: %s: number of items in the list. */
		_n( '%s item', '%s items', totalItems, 'kishkin-stocker' ),
		formatCount( totalItems )
	);
}

function NavButton( { className, label, symbol, disabled, onClick } ) {
	if ( disabled ) {
		return (
			<span
				className="tablenav-pages-navspan button disabled"
				aria-hidden="true"
			>
				{ symbol }
			</span>
		);
	}
	return (
		<button
			type="button"
			className={ `${ className } button` }
			onClick={ onClick }
		>
			<span className="screen-reader-text">{ label }</span>
			<span aria-hidden="true">{ symbol }</span>
		</button>
	);
}

/**
 * @param {Object}   props
 * @param {number}   props.totalItems   Item count.
 * @param {number}   props.totalPages   Page count.
 * @param {number}   props.page         Current page, 1-based.
 * @param {Function} props.onChangePage Called with the next page.
 * @param {string}   props.idPrefix     Unique prefix for the page input's id (top and bottom bars differ).
 */
export default function TablePager( {
	totalItems = 0,
	totalPages = 1,
	page = 1,
	onChangePage,
	idPrefix = 'ks-pager',
} ) {
	const pages = Math.max( 1, totalPages || 1 );
	const current = Math.min( Math.max( 1, page || 1 ), pages );
	const [ draft, setDraft ] = useState( String( current ) );

	useEffect( () => setDraft( String( current ) ), [ current ] );

	const go = ( next ) => {
		const target = Math.min( Math.max( 1, next ), pages );
		setDraft( String( target ) );
		if ( target !== current ) {
			onChangePage?.( target );
		}
	};

	const commit = () => {
		const value = parseInt( draft, 10 );
		go( Number.isNaN( value ) ? current : value );
	};

	return (
		<div
			className={ `tablenav-pages ks-pager${
				pages <= 1 ? ' one-page' : ''
			}` }
		>
			<span className="displaying-num">{ itemsLabel( totalItems ) }</span>
			{ pages > 1 && (
				<span className="pagination-links">
					<NavButton
						className="first-page"
						label={ __( 'First page', 'kishkin-stocker' ) }
						symbol="«"
						disabled={ current <= 1 }
						onClick={ () => go( 1 ) }
					/>
					<NavButton
						className="prev-page"
						label={ __( 'Previous page', 'kishkin-stocker' ) }
						symbol="‹"
						disabled={ current <= 1 }
						onClick={ () => go( current - 1 ) }
					/>
					<span className="paging-input">
						<label
							htmlFor={ `${ idPrefix }-current` }
							className="screen-reader-text"
						>
							{ __( 'Current page', 'kishkin-stocker' ) }
						</label>
						<input
							id={ `${ idPrefix }-current` }
							className="current-page"
							type="text"
							inputMode="numeric"
							size={ String( pages ).length }
							value={ draft }
							onChange={ ( event ) =>
								setDraft( event.target.value )
							}
							onBlur={ commit }
							onKeyDown={ ( event ) => {
								if ( 'Enter' === event.key ) {
									event.preventDefault();
									commit();
								}
							} }
						/>
						<span className="tablenav-paging-text">
							{ ' ' }
							{ sprintf(
								/* translators: %s: total number of pages. */
								__( 'of %s', 'kishkin-stocker' ),
								formatCount( pages )
							) }
						</span>
					</span>
					<NavButton
						className="next-page"
						label={ __( 'Next page', 'kishkin-stocker' ) }
						symbol="›"
						disabled={ current >= pages }
						onClick={ () => go( current + 1 ) }
					/>
					<NavButton
						className="last-page"
						label={ __( 'Last page', 'kishkin-stocker' ) }
						symbol="»"
						disabled={ current >= pages }
						onClick={ () => go( pages ) }
					/>
				</span>
			) }
		</div>
	);
}
