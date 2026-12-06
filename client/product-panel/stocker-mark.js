/**
 * The Stocker mark inside the product panel: the colour favicon (docs/brand/stocker-favicon.svg), drawn by
 * product-panel.css as a background so the panel header and each variation block read as Stocker's. The tab in
 * WooCommerce's product data list keeps the mono admin menu glyph (product-panel.css).
 */

export default function StockerMark( { size = 20 } ) {
	return (
		<span
			className="ks-mark"
			style={ { width: size, height: size } }
			aria-hidden="true"
		/>
	);
}
