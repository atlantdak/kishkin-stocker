/**
 * Our own labels for the few strings that bundled WordPress packages translate in the `default` domain.
 *
 * `@wordpress/dataviews` is bundled into Stocker's build, so its strings (the table's "Actions" column header) are
 * looked up in WordPress' `default` domain, whose JS catalog is not loaded on Stocker's screens: they would show in
 * English. A `i18n.gettext_default` filter swaps them for Stocker's translation, only while WordPress itself has none.
 */

/**
 * WordPress dependencies
 */
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

/**
 * The `default`-domain strings Stocker translates itself, keyed by their English text.
 *
 * @return {Object<string, string>} English text → Stocker translation.
 */
export function packageStrings() {
	return {
		Actions: __( 'Actions', 'kishkin-stocker' ),
	};
}

/**
 * Filter of `i18n.gettext_default`: Stocker's label when WordPress left the string untranslated.
 *
 * @param {string} translation WordPress' translation.
 * @param {string} text        English text.
 * @return {string} The label to show.
 */
export function translatePackageString( translation, text ) {
	if ( translation !== text ) {
		return translation;
	}
	const own = packageStrings()[ text ];
	return own ?? translation;
}

let registered = false;

export function registerPackageStrings() {
	if ( registered ) {
		return;
	}
	registered = true;
	addFilter(
		'i18n.gettext_default',
		'stocker/package-strings',
		translatePackageString
	);
}
