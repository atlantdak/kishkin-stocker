/**
 * Decimal-string quantities with four decimals, matching the PHP Quantity value object.
 */
const SCALE = 10000n;
const PATTERN = /^([+-]?)(\d*)(?:\.(\d{0,4}))?$/;

/**
 * Best-effort BCP 47 tag for `Intl`. Never throws: an invalid or unsupported tag falls back to `en`.
 *
 * @return {string} A tag `Intl` accepts.
 */
export function defaultLocale() {
	const lang =
		( typeof document !== 'undefined' && document.documentElement.lang ) ||
		'en-US';

	try {
		// Only used to validate the tag: construction throws on an invalid or unsupported one.
		new Intl.NumberFormat( lang );
		return lang;
	} catch {
		return 'en';
	}
}

export function normalizeInput( input ) {
	return String( input ?? '' )
		.trim()
		.replace( /[−–]/g, '-' )
		.replace( ',', '.' )
		.replace( /\s/g, '' );
}

export function toScaled( value ) {
	const match = PATTERN.exec( normalizeInput( value ) );

	if ( ! match || ( '' === match[ 2 ] && ! match[ 3 ] ) ) {
		return null;
	}

	const scaled =
		BigInt( match[ 2 ] || '0' ) * SCALE +
		BigInt( ( match[ 3 ] || '' ).padEnd( 4, '0' ) );

	return '-' === match[ 1 ] ? -scaled : scaled;
}

export function fromScaled( scaled ) {
	const negative = scaled < 0n;
	const absolute = negative ? -scaled : scaled;
	const fraction = ( absolute % SCALE )
		.toString()
		.padStart( 4, '0' )
		.replace( /0+$/, '' );
	const text = fraction
		? `${ absolute / SCALE }.${ fraction }`
		: `${ absolute / SCALE }`;

	return negative ? `-${ text }` : text;
}

export function parseQuantity( input ) {
	const scaled = toScaled( input );

	return null === scaled ? null : fromScaled( scaled );
}

export function addQuantities( a, b ) {
	return fromScaled( ( toScaled( a ) ?? 0n ) + ( toScaled( b ) ?? 0n ) );
}

export function subtractQuantities( a, b ) {
	return fromScaled( ( toScaled( a ) ?? 0n ) - ( toScaled( b ) ?? 0n ) );
}

export function compareQuantities( a, b ) {
	const left = toScaled( a ) ?? 0n;
	const right = toScaled( b ) ?? 0n;

	if ( left === right ) {
		return 0;
	}

	return left < right ? -1 : 1;
}

export function enoughFor( stock, perUnit ) {
	const per = toScaled( perUnit );
	const available = toScaled( stock );

	if ( null === per || per <= 0n || null === available ) {
		return null;
	}

	return available <= 0n ? 0 : Number( available / per );
}

/**
 * Formats a quantity through `Intl.NumberFormat`, feeding it the canonical decimal *string* so large values keep
 * their precision (never `Number( value )`, which would lose precision beyond ~2^53).
 *
 * @param {string} value  Quantity as a decimal string.
 * @param {string} unit   Unit label, appended when non-empty.
 * @param {string} locale BCP 47 locale tag.
 * @return {string} Formatted quantity, or an em dash for an unparsable value.
 */
export function formatQuantity( value, unit = '', locale = defaultLocale() ) {
	const scaled = toScaled( value );

	if ( null === scaled ) {
		return '—';
	}

	let formatter;
	try {
		formatter = new Intl.NumberFormat( locale, {
			maximumFractionDigits: 4,
		} );
	} catch {
		formatter = new Intl.NumberFormat( 'en', { maximumFractionDigits: 4 } );
	}

	const number = formatter.format( fromScaled( scaled ) ).replace( '-', '−' );

	return unit ? `${ number } ${ unit }` : number;
}

export function formatSigned( value, unit = '', locale = defaultLocale() ) {
	const scaled = toScaled( value );
	const text = formatQuantity( value, unit, locale );

	return null !== scaled && scaled > 0n ? `+${ text }` : text;
}
