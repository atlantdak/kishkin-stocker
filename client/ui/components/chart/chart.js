/**
 * Stock chart (design v2 §1.13): own lightweight SVG bar + line chart.
 *
 * In (green) and Out (red) bars per bucket, an optional stock level line (accent, 2px), at most 4 horizontal
 * gridlines, a legend of toggles above, a hover/keyboard guide with a tooltip announced politely, a text summary
 * and a "Show data" toggle revealing the same numbers as a visible card table.
 */

/**
 * WordPress dependencies
 */
import {
	useEffect,
	useId,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import CardTable from '../list-table/card-table';
import { bandLayout, niceMax, seriesMax, ticks, yFor } from './scale';

const PAD = { top: 24, right: 8, bottom: 24, left: 48 };

// The viewBox follows the rendered width (1 unit = 1px), so axis text stays 11px and the plot keeps a fixed height:
// 240px, or 200px on narrow screens. Before the first measurement (and in tests) it is 640 wide.
function dimensions( width ) {
	const viewW = width > 0 ? width : 640;
	const viewH = width > 0 && width < 600 ? 200 : 240;
	return {
		viewW,
		viewH,
		plotW: viewW - PAD.left - PAD.right,
		plotH: viewH - PAD.top - PAD.bottom,
	};
}

export function formatNumber( value ) {
	return new Intl.NumberFormat( undefined, {
		maximumFractionDigits: 2,
	} ).format( value || 0 );
}

function withUnit( value, unit ) {
	return unit
		? `${ formatNumber( value ) } ${ unit }`
		: formatNumber( value );
}

/**
 * Text summary: "Out 1,240 ml, in 800 ml over 30 days", or counts when there is no unit.
 *
 * @param {Array}  buckets Buckets.
 * @param {string} unit    Unit label; empty means the chart counts stock changes.
 * @param {number} days    Days in the period.
 * @return {string} Summary.
 */
export function chartSummary( buckets, unit, days ) {
	const totalIn = buckets.reduce( ( sum, b ) => sum + ( b.in || 0 ), 0 );
	const totalOut = buckets.reduce( ( sum, b ) => sum + ( b.out || 0 ), 0 );
	if ( 0 === totalIn && 0 === totalOut ) {
		return __( 'No stock changes in this period.', 'kishkin-stocker' );
	}
	const period = sprintf(
		/* translators: %d: number of days. */
		_n( '%d day', '%d days', days, 'kishkin-stocker' ),
		days
	);
	if ( unit ) {
		return sprintf(
			/* translators: 1: amount out with unit, 2: amount in with unit, 3: period, e.g. "30 days". */
			__( 'Out %1$s, in %2$s over %3$s', 'kishkin-stocker' ),
			withUnit( totalOut, unit ),
			withUnit( totalIn, unit ),
			period
		);
	}
	return sprintf(
		/* translators: 1: number of outgoing stock changes, 2: number of incoming stock changes, 3: period, e.g. "30 days". */
		__( '%1$s stock changes out, %2$s in over %3$s', 'kishkin-stocker' ),
		formatNumber( totalOut ),
		formatNumber( totalIn ),
		period
	);
}

function bucketText( bucket, unit, showLevel ) {
	const parts = [
		bucket.label,
		sprintf(
			/* translators: %s: amount that came in. */
			__( 'In %s', 'kishkin-stocker' ),
			withUnit( bucket.in, unit )
		),
		sprintf(
			/* translators: %s: amount that went out. */
			__( 'Out %s', 'kishkin-stocker' ),
			withUnit( bucket.out, unit )
		),
	];
	if ( showLevel && null !== bucket.level && undefined !== bucket.level ) {
		parts.push(
			sprintf(
				/* translators: %s: stock level at the end of the period. */
				__( 'Stock %s', 'kishkin-stocker' ),
				withUnit( bucket.level, unit )
			)
		);
	}
	return parts.join( ', ' );
}

/**
 * @param {Object} props
 * @param {Array}  props.buckets `{ key, label, in, out, level? }` in date order.
 * @param {string} props.unit    Unit label ("ml"); empty for "Stock changes (count)".
 * @param {number} props.days    Days in the period, for the summary.
 * @param {string} props.label   Accessible name of the plot.
 */
export default function Chart( { buckets = [], unit = '', days = 30, label } ) {
	const frameRef = useRef( null );
	const [ width, setWidth ] = useState( 0 );
	const dims = dimensions( width );

	useEffect( () => {
		const frame = frameRef.current;
		if ( ! frame || 'undefined' === typeof window.ResizeObserver ) {
			return undefined;
		}
		const observer = new window.ResizeObserver( ( [ entry ] ) =>
			setWidth( Math.round( entry.contentRect.width ) )
		);
		observer.observe( frame );
		return () => observer.disconnect();
	}, [] );
	const hasLevel = buckets.some(
		( b ) => null !== b.level && undefined !== b.level
	);
	const [ visible, setVisible ] = useState( {
		in: true,
		out: true,
		level: true,
	} );
	const [ active, setActive ] = useState( null );
	const [ showData, setShowData ] = useState( false );
	const dataId = useId();

	const isEmpty = buckets.every( ( b ) => ! b.in && ! b.out );
	const show = { ...visible, level: visible.level && hasLevel };
	const max = niceMax( seriesMax( buckets, show ) );
	const grid = ticks( max );
	const layout = bandLayout( buckets.length, dims.plotW );
	const summary = chartSummary( buckets, unit, days );
	const activeBucket = null === active ? null : buckets[ active ];

	const levelPath = useMemo( () => {
		if ( ! show.level ) {
			return '';
		}
		return buckets
			.map( ( b, i ) =>
				null === b.level || undefined === b.level
					? null
					: `${ layout.center( i ) },${ yFor( b.level, max, dims.plotH ) }`
			)
			.filter( Boolean )
			.map( ( point, i ) => `${ i ? 'L' : 'M' }${ point }` )
			.join( ' ' );
	}, [ buckets, show.level, layout, max, dims.plotH ] );

	const series = [
		{ id: 'in', name: __( 'In', 'kishkin-stocker' ) },
		{ id: 'out', name: __( 'Out', 'kishkin-stocker' ) },
		...( hasLevel
			? [ { id: 'level', name: __( 'Stock level', 'kishkin-stocker' ) } ]
			: [] ),
	];

	function onKeyDown( event ) {
		if ( ! buckets.length ) {
			return;
		}
		const last = buckets.length - 1;
		let next = null;
		if ( 'ArrowRight' === event.key ) {
			next = null === active ? 0 : Math.min( last, active + 1 );
		} else if ( 'ArrowLeft' === event.key ) {
			next = null === active ? last : Math.max( 0, active - 1 );
		} else if ( 'Home' === event.key ) {
			next = 0;
		} else if ( 'End' === event.key ) {
			next = last;
		} else if ( 'Escape' === event.key ) {
			setActive( null );
			return;
		}
		if ( null !== next ) {
			event.preventDefault();
			setActive( next );
		}
	}

	function onPointerMove( event ) {
		const rect = event.currentTarget.getBoundingClientRect();
		if ( ! rect.width || ! buckets.length ) {
			return;
		}
		const x = ( ( event.clientX - rect.left ) / rect.width ) * dims.viewW;
		const index = Math.floor( ( x - PAD.left ) / layout.band );
		setActive( index >= 0 && index < buckets.length ? index : null );
	}

	const axisUnit = unit || __( 'changes', 'kishkin-stocker' );
	const tooltipLeft = activeBucket
		? ( ( PAD.left + layout.center( active ) ) / dims.viewW ) * 100
		: 0;

	const columns = [
		{ id: 'label', label: __( 'Period', 'kishkin-stocker' ) },
		{
			id: 'in',
			label: __( 'In', 'kishkin-stocker' ),
			align: 'end',
			render: ( row ) => withUnit( row.in, unit ),
		},
		{
			id: 'out',
			label: __( 'Out', 'kishkin-stocker' ),
			align: 'end',
			render: ( row ) => withUnit( row.out, unit ),
		},
		...( hasLevel
			? [
					{
						id: 'level',
						label: __( 'Stock level', 'kishkin-stocker' ),
						align: 'end',
						render: ( row ) =>
							null === row.level || undefined === row.level
								? '—'
								: withUnit( row.level, unit ),
					},
				]
			: [] ),
	];

	return (
		<div className="ks-chart">
			<div
				className="ks-chart__legend"
				role="group"
				aria-label={ __( 'Series', 'kishkin-stocker' ) }
			>
				{ series.map( ( s ) => (
					<button
						key={ s.id }
						type="button"
						className={ `ks-chart__toggle ks-chart__toggle--${ s.id }` }
						aria-pressed={ visible[ s.id ] }
						onClick={ () =>
							setVisible( {
								...visible,
								[ s.id ]: ! visible[ s.id ],
							} )
						}
					>
						<span className="ks-chart__swatch" aria-hidden="true" />
						{ s.name }
					</button>
				) ) }
			</div>
			<div className="ks-chart__frame" ref={ frameRef }>
				<svg
					className="ks-chart__plot"
					viewBox={ `0 0 ${ dims.viewW } ${ dims.viewH }` }
					role="img"
					aria-label={ label || summary }
					tabIndex={ 0 }
					onKeyDown={ onKeyDown }
					onPointerMove={ onPointerMove }
					onPointerLeave={ () => setActive( null ) }
					onBlur={ () => setActive( null ) }
				>
					<g transform={ `translate(${ PAD.left },${ PAD.top })` }>
						{ isEmpty ? (
							<line
								className="ks-chart__baseline ks-chart__baseline--empty"
								x1={ 0 }
								x2={ dims.plotW }
								y1={ dims.plotH }
								y2={ dims.plotH }
							/>
						) : (
							grid.map( ( tick ) => (
								<g key={ tick } className="ks-chart__tick">
									<line
										className="ks-chart__grid"
										x1={ 0 }
										x2={ dims.plotW }
										y1={ yFor( tick, max, dims.plotH ) }
										y2={ yFor( tick, max, dims.plotH ) }
									/>
									<text
										className="ks-chart__axis"
										x={ -6 }
										y={ yFor( tick, max, dims.plotH ) }
										dy="0.32em"
										textAnchor="end"
									>
										{ formatNumber( tick ) }
									</text>
								</g>
							) )
						) }
						{ ! isEmpty && (
							<text
								className="ks-chart__axis ks-chart__unit"
								x={ -6 }
								y={ -12 }
								textAnchor="end"
							>
								{ axisUnit }
							</text>
						) }
						{ activeBucket && (
							<line
								className="ks-chart__guide"
								x1={ layout.center( active ) }
								x2={ layout.center( active ) }
								y1={ 0 }
								y2={ dims.plotH }
							/>
						) }
						{ ! isEmpty &&
							buckets.map( ( b, i ) => {
								const c = layout.center( i );
								return (
									<g
										key={ b.key ?? i }
										className="ks-chart__bucket"
									>
										{ show.in && b.in > 0 && (
											<rect
												className="ks-chart__bar ks-chart__bar--in"
												x={ c - layout.bar }
												y={ yFor(
													b.in,
													max,
													dims.plotH
												) }
												width={ layout.bar }
												height={
													dims.plotH -
													yFor(
														b.in,
														max,
														dims.plotH
													)
												}
												rx={ 2 }
											/>
										) }
										{ show.out && b.out > 0 && (
											<rect
												className="ks-chart__bar ks-chart__bar--out"
												x={ c }
												y={ yFor(
													b.out,
													max,
													dims.plotH
												) }
												width={ layout.bar }
												height={
													dims.plotH -
													yFor(
														b.out,
														max,
														dims.plotH
													)
												}
												rx={ 2 }
											/>
										) }
									</g>
								);
							} ) }
						{ ! isEmpty && levelPath && (
							<path className="ks-chart__line" d={ levelPath } />
						) }
						{ buckets.map( ( b, i ) => {
							const slots = Math.max(
								2,
								Math.floor( dims.plotW / 72 )
							);
							const every = Math.ceil( buckets.length / slots );
							const last = buckets.length - 1;
							// Counted back from the last bucket, so today is always labelled and labels never collide.
							if ( ( last - i ) % every ) {
								return null;
							}
							return (
								<text
									key={ b.key ?? i }
									className="ks-chart__axis"
									x={ layout.center( i ) }
									y={ dims.plotH + 16 }
									textAnchor="middle"
								>
									{ b.label }
								</text>
							);
						} ) }
					</g>
				</svg>
				{ isEmpty && (
					<p className="ks-chart__empty">
						{ __(
							'No stock changes in this period.',
							'kishkin-stocker'
						) }
					</p>
				) }
				{ activeBucket && (
					<div
						className="ks-chart__tooltip"
						style={ { left: `${ tooltipLeft }%` } }
						aria-hidden="true"
					>
						<strong>{ activeBucket.label }</strong>
						<span className="is-in">
							{ __( 'In', 'kishkin-stocker' ) }{ ' ' }
							{ withUnit( activeBucket.in, unit ) }
						</span>
						<span className="is-out">
							{ __( 'Out', 'kishkin-stocker' ) }{ ' ' }
							{ withUnit( activeBucket.out, unit ) }
						</span>
						{ hasLevel &&
							null !== activeBucket.level &&
							undefined !== activeBucket.level && (
								<span className="is-level">
									{ __( 'Stock level', 'kishkin-stocker' ) }{ ' ' }
									{ withUnit( activeBucket.level, unit ) }
								</span>
							) }
					</div>
				) }
				<div className="screen-reader-text" aria-live="polite">
					{ activeBucket
						? bucketText( activeBucket, unit, hasLevel )
						: '' }
				</div>
			</div>
			<div className="ks-chart__foot">
				<p className="ks-chart__summary">{ summary }</p>
				{ ! isEmpty && (
					<button
						type="button"
						className="button-link ks-chart__data-toggle"
						aria-expanded={ showData }
						aria-controls={ dataId }
						onClick={ () => setShowData( ! showData ) }
					>
						{ showData
							? __( 'Hide data', 'kishkin-stocker' )
							: __( 'Show data', 'kishkin-stocker' ) }
					</button>
				) }
			</div>
			{ showData && ! isEmpty && (
				<div id={ dataId } className="ks-chart__data">
					<CardTable
						columns={ columns }
						rows={ buckets }
						getRowId={ ( row ) => row.key ?? row.label }
						limit={ buckets.length }
						caption={ label || summary }
					/>
				</div>
			) }
		</div>
	);
}
