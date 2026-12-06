/**
 * Amount input with units: parses what a person types ("0,5 l", "5 000,25 ml"), converts it to the component's
 * unit with a decimal-point shift on the digits (never a float), and reports errors instead of rounding.
 *
 * The catalog (`units`) comes from the boot payload (`Stocker\Domain\Unit::payload()`): `{ code, group, factor,
 * label, aliases }`. A unit that is not in it is a custom label and is never converted. The parity fixture
 * `tests/fixtures/units-cases.json` runs the same cases in Jest and PHPUnit.
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	defaultLocale,
	formatQuantity,
	fromScaled,
	toScaled,
} from './quantity';

const DECIMALS = 4;
const MAX_SCALED = 900000000000000n;
const GROUP_SPACE = '[ \\u00a0\\u202f]';

// sign, integer part (plain or space-grouped by thousands), optional single decimal separator with its digits,
// then an optional unit token that starts with something that is not a digit or a separator.
const AMOUNT = new RegExp(
	`^([+\\-−]?)(\\d{1,3}(?:${ GROUP_SPACE }\\d{3})+|\\d*)(?:([.,])(\\d+))?(?:\\s*([^\\s\\d.,+\\-−][\\s\\S]*))?$`
);

/**
 * @param {Array}  units Catalog.
 * @param {string} code  Stored unit.
 * @return {Object|null} The catalog entry for an exact code.
 */
function catalogEntry( units, code ) {
	return units.find( ( unit ) => unit.code === code ) ?? null;
}

/**
 * Display label of a stored unit; a custom label is shown as it is.
 *
 * @param {string} code  Stored unit.
 * @param {Array}  units Catalog.
 * @return {string} Label.
 */
export function unitLabel( code, units = [] ) {
	return catalogEntry( units, code )?.label ?? code;
}

/**
 * Resolves a typed unit token to a catalog code (code or alias, case-insensitive), or null.
 *
 * @param {string} token Typed unit.
 * @param {Array}  units Catalog.
 * @return {string|null} Catalog code.
 */
function resolveCatalogCode( token, units ) {
	const wanted = token.trim().toLowerCase();

	for ( const unit of units ) {
		if (
			unit.code.toLowerCase() === wanted ||
			( unit.aliases ?? [] ).some(
				( alias ) => alias.toLowerCase() === wanted
			)
		) {
			return unit.code;
		}
	}

	return null;
}

/**
 * Canonical stored spelling of a unit: a catalog code for a code or alias, otherwise the trimmed text.
 *
 * @param {string} input Typed or stored unit.
 * @param {Array}  units Catalog.
 * @return {string} Unit.
 */
export function normalizeUnit( input, units = [] ) {
	const unit = String( input ?? '' ).trim();

	return resolveCatalogCode( unit, units ) ?? unit;
}

function exponent( factor ) {
	return String( factor ).length - 1;
}

/**
 * Moves the decimal point of `digits` (integer digits then fraction digits) by `shift` places.
 *
 * @param {string} integer  Integer digits.
 * @param {string} fraction Fraction digits.
 * @param {number} shift    Places to move the point right (negative = left).
 * @return {{whole: string, fraction: string}} Result digits, trimmed.
 */
function shiftPoint( integer, fraction, shift ) {
	let digits = integer + fraction;
	let point = integer.length + shift;

	if ( point < 0 ) {
		digits = '0'.repeat( -point ) + digits;
		point = 0;
	} else if ( point > digits.length ) {
		digits = digits.padEnd( point, '0' );
	}

	return {
		whole: digits.slice( 0, point ).replace( /^0+/, '' ) || '0',
		fraction: digits.slice( point ).replace( /0+$/, '' ),
	};
}

function error( code, message ) {
	return { value: null, display: '', error: { code, message } };
}

function compatibleLabels( entry, units ) {
	if ( ! entry ) {
		return '';
	}

	return units
		.filter( ( unit ) => unit.group === entry.group )
		.map( ( unit ) => unit.label )
		.join( ', ' );
}

function tooPreciseMessage( entry, units ) {
	const smallest = entry
		? units.find(
				( unit ) => unit.group === entry.group && 1 === unit.factor
			)
		: null;

	if ( entry && smallest && smallest.code !== entry.code ) {
		return sprintf(
			/* translators: 1: the component's unit, 2: a smaller unit to use instead. */
			__( 'Too precise for %1$s, use %2$s.', 'kishkin-stocker' ),
			entry.label,
			smallest.label
		);
	}

	return __( 'Too precise: use at most 4 decimals.', 'kishkin-stocker' );
}

/**
 * Parses a typed amount into the component's unit.
 *
 * @param {string} input   Typed text, for example `0,5 l` or `5 000,25 ml`.
 * @param {string} unit    The component's stored unit.
 * @param {Array}  units   Catalog from the boot payload.
 * @param {Object} options `{ sign, name, locale }`. `sign` is `positive` (default, > 0), `nonnegative` (>= 0) or
 *                         `any`; `name` is the component name for messages.
 * @return {{value: string|null, display: string, error: ({code: string, message: string}|null)}} `value` is the
 *         canonical decimal string (what the REST API takes); `error.code` is one of `empty`, `invalid`,
 *         `unit_incompatible`, `too_precise`, `too_large`, `not_positive`, `negative`.
 */
export function parseAmount( input, unit, units = [], options = {} ) {
	const { sign = 'positive', name = '', locale = defaultLocale() } = options;
	const text = String( input ?? '' ).trim();

	if ( '' === text ) {
		return error( 'empty', __( 'Enter an amount.', 'kishkin-stocker' ) );
	}

	const invalid = error(
		'invalid',
		__( 'Enter a number, for example 20 or 2.5.', 'kishkin-stocker' )
	);
	const match = AMOUNT.exec( text );

	if ( ! match ) {
		return invalid;
	}

	const [ , signText, integerText, separator, fractionText, token ] = match;

	// "1e3" is an exponent, not a one with a unit called "e3".
	if ( token && /^e[+-]?\d/i.test( token ) ) {
		return invalid;
	}

	const integer = integerText.replace( new RegExp( GROUP_SPACE, 'g' ), '' );
	const fraction = fractionText ?? '';

	if ( '' === integer && '' === fraction ) {
		return invalid;
	}

	// "1,000" could be a thousand or exactly one: refuse to guess. A leading zero ("0,001") cannot be a group.
	if ( ',' === separator && 3 === fraction.length && '0' !== integer ) {
		return invalid;
	}

	const target = catalogEntry( units, unit );
	let shift = 0;

	if ( token ) {
		const code = resolveCatalogCode( token, units );
		const from = code ? catalogEntry( units, code ) : null;

		if ( target && from && from.group === target.group ) {
			shift = exponent( from.factor ) - exponent( target.factor );
		} else if ( ! (
			! target &&
			! from &&
			token.trim().toLowerCase() === unit.toLowerCase()
		) ) {
			return error(
				'unit_incompatible',
				sprintf(
					/* translators: 1: component name, 2: its unit, 3: units that can be typed instead. */
					__(
						'%1$s is measured in %2$s, use %3$s.',
						'kishkin-stocker'
					),
					name || __( 'This material', 'kishkin-stocker' ),
					unitLabel( unit, units ),
					compatibleLabels( target, units ) ||
						unitLabel( unit, units )
				)
			);
		}
	}

	const moved = shiftPoint( integer, fraction, shift );

	if ( moved.fraction.length > DECIMALS ) {
		return error( 'too_precise', tooPreciseMessage( target, units ) );
	}

	const magnitude =
		BigInt( moved.whole ) * 10000n +
		BigInt( moved.fraction.padEnd( DECIMALS, '0' ) );

	if ( magnitude > MAX_SCALED ) {
		return error(
			'too_large',
			__( 'That amount is too large.', 'kishkin-stocker' )
		);
	}

	const scaled = '' !== signText && '+' !== signText ? -magnitude : magnitude;

	if ( 'positive' === sign && scaled <= 0n ) {
		return error(
			'not_positive',
			__( 'Enter an amount greater than 0.', 'kishkin-stocker' )
		);
	}

	if ( 'nonnegative' === sign && scaled < 0n ) {
		return error( 'negative', __( 'Enter 0 or more.', 'kishkin-stocker' ) );
	}

	const value = fromScaled( scaled );

	return {
		value,
		display: formatAmount( value, unit, locale, units ),
		error: null,
	};
}

/**
 * Formats a stored quantity with its unit label and the locale's digit grouping.
 *
 * @param {string} value  Canonical decimal string.
 * @param {string} unit   Stored unit.
 * @param {string} locale BCP 47 tag.
 * @param {Array}  units  Catalog.
 * @return {string} For example `5,000.25 ml`.
 */
export function formatAmount(
	value,
	unit,
	locale = defaultLocale(),
	units = []
) {
	return formatQuantity( value, unitLabel( unit, units ), locale );
}

/**
 * Grey hint for large mass and volume amounts: 1500 ml -> "(1.5 l)". Empty below 1000 of the base unit, for units
 * that are not a mass or volume base unit, and for custom units.
 *
 * @param {string} value  Canonical decimal string.
 * @param {string} unit   Stored unit.
 * @param {Array}  units  Catalog.
 * @param {string} locale BCP 47 tag.
 * @return {string} The hint with parentheses, or an empty string.
 */
export function largeHint( value, unit, units = [], locale = defaultLocale() ) {
	const entry = catalogEntry( units, unit );
	const scaled = toScaled( value );

	if (
		! entry ||
		null === scaled ||
		1 !== entry.factor ||
		! [ 'mass', 'volume' ].includes( entry.group )
	) {
		return '';
	}

	const bigger = units.find(
		( candidate ) =>
			candidate.group === entry.group && 1000 === candidate.factor
	);
	const magnitude = scaled < 0n ? -scaled : scaled;

	if ( ! bigger || magnitude < 1000n * 10000n ) {
		return '';
	}

	// Hundredths of the bigger unit, rounded half up: a hint, not a stored value.
	const hundredths = ( magnitude + 50000n ) / 100000n;
	const converted = fromScaled(
		( scaled < 0n ? -hundredths : hundredths ) * 100n
	);

	return `(${ formatQuantity( converted, bigger.label, locale ) })`;
}
