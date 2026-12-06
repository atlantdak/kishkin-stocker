/**
 * Combobox that finds a component by name: known items first, the REST search once the user types. With `onCreate` its
 * last option is "+ Create “text”" while the typed text names no component yet (UX §5).
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { ComboboxControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

const CREATE = '__create';

export default function ItemSearch( {
	label,
	value,
	known,
	exclude,
	onSelect,
	onCreate = null,
	restNamespace,
} ) {
	const [ input, setInput ] = useState( '' );
	const [ results, setResults ] = useState( [] );
	// The text the current `results` answer; "+ Create" waits for it, so a component that exists is never offered as new
	// just because its search has not come back yet.
	const [ answered, setAnswered ] = useState( '' );
	const wrapper = useRef( null );

	useEffect( () => {
		// Known items are offered immediately; the REST search starts once the user types.
		if ( '' === input.trim() ) {
			return undefined;
		}
		let active = true;
		const timer = setTimeout( () => {
			apiFetch( {
				path: addQueryArgs( `/${ restNamespace }/items`, {
					type: 'material',
					status: 'active',
					search: input,
					per_page: 20,
					orderby: 'name',
					order: 'asc',
				} ),
			} ).then(
				( rows ) => {
					if ( active ) {
						setResults( Array.isArray( rows ) ? rows : [] );
						setAnswered( input );
					}
				},
				() => {
					if ( active ) {
						setResults( [] );
						setAnswered( input );
					}
				}
			);
		}, 250 );
		return () => {
			active = false;
			clearTimeout( timer );
		};
	}, [ input, restNamespace ] );

	const byId = new Map(
		[ ...known, ...results ].map( ( item ) => [ item.id, item ] )
	);
	const options = [ ...byId.values() ]
		.filter(
			( item ) => item.id === value || ! exclude.includes( item.id )
		)
		.map( ( item ) => ( { value: String( item.id ), label: item.name } ) );
	const typed = input.trim();

	if (
		onCreate &&
		'' !== typed &&
		answered === input &&
		! [ ...byId.values() ].some(
			( item ) => item.name.toLowerCase() === typed.toLowerCase()
		)
	) {
		options.push( {
			value: CREATE,
			/* translators: %s: the name typed in the component search. */
			label: sprintf( __( '+ Create “%s”', 'kishkin-stocker' ), typed ),
		} );
	}
	// The field's own width can be too narrow for a long item name (native `ComboboxControl`
	// input behaviour); the wrapper's `title` keeps the full name available on hover/focus
	// even when the input's text is visually clipped.
	const selectedItem = value ? byId.get( value ) : null;

	return (
		<div
			className="ks-item-search"
			ref={ wrapper }
			title={ selectedItem ? selectedItem.name : undefined }
		>
			<ComboboxControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ label }
				hideLabelFromVision
				value={ value ? String( value ) : null }
				options={ options }
				onFilterValueChange={ setInput }
				onChange={ ( selected ) => {
					if ( CREATE === selected ) {
						onCreate( typed, wrapper.current );
						return;
					}

					const item = byId.get( Number( selected ) );
					if ( item ) {
						onSelect( item );
					}
				} }
				placeholder={ __(
					'Type to find a material',
					'kishkin-stocker'
				) }
			/>
		</div>
	);
}
