/**
 * Dates in tables (design v2 §1.7): full-page lists show the absolute date and time in the site's time zone; card
 * tables may show relative time for the last 7 days, with the absolute timestamp in a `Tooltip` on a focusable
 * `<time>` (reachable by keyboard and by tap), never only in `title`.
 */

/**
 * WordPress dependencies
 */
import { Tooltip } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatDateTime } from '../../../shared/format';

const WEEK = 7 * 24 * 60 * 60 * 1000;

export function siteTimeZone() {
	try {
		// `wp-date` settings carry the site's time zone when that script is on the page.
		return window.wp?.date?.getSettings?.()?.timezone?.string || undefined;
	} catch {
		return undefined;
	}
}

export function absoluteTime( value ) {
	return formatDateTime( value, undefined, siteTimeZone() );
}

/**
 * Relative wording for a moment less than 7 days ago, or null when it is older (or in the future).
 *
 * @param {string|Date} value Moment.
 * @param {number}      now   Current time in ms (tests pass it).
 * @return {string|null} The wording.
 */
export function relativeTime( value, now = Date.now() ) {
	const time = new Date( value ).getTime();
	const diff = now - time;

	if ( Number.isNaN( time ) || diff < 0 || diff >= WEEK ) {
		return null;
	}
	const minutes = Math.floor( diff / 60000 );
	if ( minutes < 1 ) {
		return __( 'Just now', 'kishkin-stocker' );
	}
	if ( minutes < 60 ) {
		return sprintf(
			/* translators: %d: number of minutes. */
			_n( '%d minute ago', '%d minutes ago', minutes, 'kishkin-stocker' ),
			minutes
		);
	}
	const hours = Math.floor( minutes / 60 );
	if ( hours < 24 ) {
		return sprintf(
			/* translators: %d: number of hours. */
			_n( '%d hour ago', '%d hours ago', hours, 'kishkin-stocker' ),
			hours
		);
	}
	const days = Math.floor( hours / 24 );
	return sprintf(
		/* translators: %d: number of days. */
		_n( '%d day ago', '%d days ago', days, 'kishkin-stocker' ),
		days
	);
}

/**
 * @param {Object}      props
 * @param {string|Date} props.value    The moment (ISO string).
 * @param {boolean}     props.relative Relative wording for the last 7 days (card tables).
 */
export default function TableTime( { value, relative = false } ) {
	const absolute = absoluteTime( value );
	const iso = new Date( value ).toISOString?.() ?? '';
	const near = relative ? relativeTime( value ) : null;

	if ( ! near ) {
		return (
			<time className="ks-lt__time" dateTime={ iso }>
				{ absolute }
			</time>
		);
	}
	return (
		<Tooltip text={ absolute }>
			<time className="ks-lt__time" dateTime={ iso } tabIndex={ 0 }>
				{ near }
			</time>
		</Tooltip>
	);
}
