/**
 * Pure scaling helpers for the stock chart (design v2 §1.13). No DOM, so they are unit-tested directly.
 */

/**
 * Rounds a maximum up to a "nice" value (1, 2, 2.5, 5 or 10 × 10^n) so gridlines land on round numbers.
 *
 * @param {number} max Largest value drawn.
 * @return {number} Nice ceiling, at least 1.
 */
export function niceMax( max ) {
	if ( ! Number.isFinite( max ) || max <= 0 ) {
		return 1;
	}
	const power = Math.pow( 10, Math.floor( Math.log10( max ) ) );
	const steps = [ 1, 2, 2.5, 5, 10 ];
	for ( const step of steps ) {
		if ( max <= step * power + 1e-9 ) {
			return step * power;
		}
	}
	return 10 * power;
}

/**
 * Gridline values from 0 to the nice maximum; at most 4 lines above the baseline.
 *
 * @param {number} max Nice maximum.
 * @return {number[]} Tick values, ascending, starting at 0.
 */
export function ticks( max ) {
	const count = 4;
	const step = max / count;
	return Array.from( { length: count + 1 }, ( _, i ) =>
		Number( ( step * i ).toPrecision( 12 ) )
	);
}

/**
 * Band layout: each bucket gets an equal band; bars fill 60% of it (In and Out side by side).
 *
 * @param {number} count Number of buckets.
 * @param {number} width Plot width.
 * @return {{band:number, bar:number, center:Function}} Band width, single bar width, band center by index.
 */
export function bandLayout( count, width ) {
	const band = count > 0 ? width / count : width;
	const bar = ( band * 0.6 ) / 2;
	return {
		band,
		bar,
		center: ( index ) => band * index + band / 2,
	};
}

/**
 * Maps a value to a y coordinate (0 at the top of the plot).
 *
 * @param {number} value  Value.
 * @param {number} max    Nice maximum.
 * @param {number} height Plot height.
 * @return {number} Y coordinate.
 */
export function yFor( value, max, height ) {
	return height - ( Math.max( 0, value ) / max ) * height;
}

/**
 * Largest value across the visible series.
 *
 * @param {Array}  buckets `{ in, out, level? }`.
 * @param {Object} visible `{ in, out, level }` booleans.
 * @return {number} Maximum.
 */
export function seriesMax( buckets, visible ) {
	return buckets.reduce( ( max, bucket ) => {
		const values = [];
		if ( visible.in ) {
			values.push( bucket.in || 0 );
		}
		if ( visible.out ) {
			values.push( bucket.out || 0 );
		}
		if (
			visible.level &&
			null !== bucket.level &&
			undefined !== bucket.level
		) {
			values.push( bucket.level );
		}
		return Math.max( max, ...values, 0 );
	}, 0 );
}
