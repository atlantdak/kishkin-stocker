/**
 * The row's expand panel (design v2 §1.7, the WP mobile pattern): a `▾` toggle beside the primary cell that reveals
 * the hidden columns as `label: value` lines.
 */

/**
 * WordPress dependencies
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export function DetailsToggle( { expanded, onToggle, controls } ) {
	return (
		<button
			type="button"
			className="ks-lt__toggle"
			aria-expanded={ expanded }
			aria-controls={ controls }
			onClick={ onToggle }
		>
			<span className="screen-reader-text">
				{ __( 'Show more details', 'kishkin-stocker' ) }
			</span>
		</button>
	);
}

export function DetailsList( { id, entries } ) {
	return (
		<dl className="ks-lt__details" id={ id }>
			{ entries.map( ( entry ) => (
				<div className="ks-lt__detail" key={ entry.id }>
					<dt>{ entry.label }</dt>
					<dd>{ entry.value }</dd>
				</div>
			) ) }
		</dl>
	);
}

/**
 * Primary cell content plus the toggle and, when open, the details (used inside DataViews' primary column).
 *
 * @param {Object} props
 * @param {Object} props.children Primary cell content.
 * @param {Array}  props.entries  `{ id, label, value }` of the hidden columns.
 * @param {string} props.rowId    Unique row id.
 */
export default function RowDetails( { children, entries, rowId } ) {
	const [ open, setOpen ] = useState( false );
	const id = `ks-lt-details-${ rowId }`;

	if ( 0 === entries.length ) {
		return children;
	}
	return (
		<div className="ks-lt__primary">
			<div className="ks-lt__primary-line">
				{ children }
				<DetailsToggle
					expanded={ open }
					controls={ id }
					onToggle={ () => setOpen( ! open ) }
				/>
			</div>
			{ open && <DetailsList id={ id } entries={ entries } /> }
		</div>
	);
}
