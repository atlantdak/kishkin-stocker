/**
 * Status pill (design v2 §1.9): 20px high, text always, a leading dot in the tone colour.
 *
 * Tones: `green`, `amber`, `red`, `grey`, `blue` (the older `success`, `warning`, `error`, `neutral`, `info` names map
 * onto them). `outline` is the grey outline form ("Not installed"). `quantity` is shown in bold after the label, as
 * "Uses held stock" needs the held quantity next to it.
 */

const TONES = {
	green: 'success',
	amber: 'warning',
	red: 'error',
	grey: 'neutral',
	gray: 'neutral',
	blue: 'info',
};

/**
 * Maps a tone name to the class suffix.
 *
 * @param {string} tone Tone name.
 * @return {string} Class suffix.
 */
export function pillTone( tone ) {
	return TONES[ tone ] || tone;
}

export default function Pill( {
	tone = 'grey',
	outline = false,
	quantity = null,
	children,
} ) {
	return (
		<span
			className={ `ks-pill ks-pill--${
				outline ? 'outline' : pillTone( tone )
			}` }
		>
			{ children }
			{ null !== quantity && undefined !== quantity && (
				<strong className="ks-pill__qty">{ quantity }</strong>
			) }
		</span>
	);
}
