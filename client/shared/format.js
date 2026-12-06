/**
 * Locale-aware date and datetime formatting.
 */

/**
 * Internal dependencies
 */
import { defaultLocale } from './quantity';

function format( value, locale, options ) {
	const date =
		null === value || undefined === value ? null : new Date( value );

	if ( ! date || Number.isNaN( date.getTime() ) ) {
		return '';
	}

	// `Intl.DateTimeFormat` throws on an invalid or unsupported locale or option (e.g. a bad time zone) —
	// retry with a locale known to be valid before giving up (J2).
	try {
		return new Intl.DateTimeFormat( locale, options ).format( date );
	} catch {
		try {
			return new Intl.DateTimeFormat( 'en', options ).format( date );
		} catch {
			return '';
		}
	}
}

export function formatDateTime(
	value,
	locale = defaultLocale(),
	timeZone = undefined
) {
	return format( value, locale, {
		dateStyle: 'medium',
		timeStyle: 'short',
		timeZone,
	} );
}

export function formatDate(
	value,
	locale = defaultLocale(),
	timeZone = undefined
) {
	return format( value, locale, { dateStyle: 'medium', timeZone } );
}
