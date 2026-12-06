/**
 * Hooks the Products list's bulk action form: choosing "Apply recipe from…" and pressing Apply opens the dialog with
 * the checked products instead of submitting the form.
 */

/**
 * Selected product IDs of the list table.
 *
 * @param {HTMLFormElement} form The list's `#posts-filter` form.
 * @return {number[]} IDs.
 */
export function checkedIds( form ) {
	return Array.from(
		form.querySelectorAll( 'tbody input[name="post[]"]:checked' )
	)
		.map( ( input ) => parseInt( input.value, 10 ) )
		.filter( ( id ) => id > 0 );
}

/**
 * The bulk action the pressed button belongs to: `#doaction` uses the top selector, `#doaction2` the bottom one.
 *
 * @param {HTMLFormElement}    form      The form.
 * @param {HTMLElement | null} submitter The button that submitted it.
 * @return {string} The selected action, or an empty string.
 */
export function chosenAction( form, submitter ) {
	const selector =
		'doaction2' === submitter?.id
			? '#bulk-action-selector-bottom'
			: '#bulk-action-selector-top';

	return form.querySelector( selector )?.value ?? '';
}

/**
 * @param {Object}   args
 * @param {string}   args.action Bulk action value to take over.
 * @param {Function} args.open   `( ids: number[] ) => void`, opens the dialog.
 * @return {boolean} Whether the form was found and hooked.
 */
export default function hookBulkAction( { action, open } ) {
	const form = document.getElementById( 'posts-filter' );

	if ( ! form ) {
		return false;
	}

	form.addEventListener( 'submit', ( event ) => {
		if ( action !== chosenAction( form, event.submitter ) ) {
			return;
		}

		event.preventDefault();
		open( checkedIds( form ) );
	} );

	return true;
}
