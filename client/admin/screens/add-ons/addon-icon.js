/**
 * The 48px add-on icon (design v2 §2.2): the add-on's beaver mascot when the core ships one (`boot.brand.addons`),
 * otherwise a glyph on its tinted square. Unknown add-ons get the Stocker box.
 */

const PATHS = {
	// A price tag.
	'stocker-costs':
		'M11.6 3H20a1 1 0 011 1v8.4a1 1 0 01-.3.7l-8.6 8.6a1 1 0 01-1.4 0l-7.4-7.4a1 1 0 010-1.4l8.6-8.6a1 1 0 01.7-.3zm.6 1.5-8.1 8.1 6.8 6.8 8.1-8.1V4.5zM16 6.5a1.5 1.5 0 110 3 1.5 1.5 0 010-3z',
	// A shopping cart.
	'stocker-purchasing':
		'M3 4h2.6l.6 2H21l-2.2 8H8.4l.4 1.5H19V17H7.6L4.5 5.5H3zm4.2 3.5 1.1 5h9.3l1.3-5zM9 18.5a1.25 1.25 0 110 2.5 1.25 1.25 0 010-2.5zm8 0a1.25 1.25 0 110 2.5 1.25 1.25 0 010-2.5z',
	// A flask.
	'stocker-production':
		'M9 3h6v1.5h-1v4.6l5.4 9.1A1.5 1.5 0 0118.1 20.5H5.9a1.5 1.5 0 01-1.3-2.3L10 9.1V4.5H9zm2.5 1.5v5L9.3 13.2h5.4L12.5 9.5v-5zM8.4 14.7 6.2 19h11.6l-2.2-4.3z',
};

const BOX =
	'M12 3l8 4v10l-8 4-8-4V7zm0 2.2L6.5 8 12 10.8 17.5 8zM5.5 9.3v6.8l5.75 2.9v-6.8zm13 0l-5.75 2.9V19l5.75-2.9z';

export default function AddonIcon( { slug, src = '' } ) {
	if ( src ) {
		return (
			<img
				className="ks-addon__icon ks-addon__icon--brand"
				src={ src }
				alt=""
				width="48"
				height="48"
			/>
		);
	}

	return (
		<span className={ `ks-addon__icon ks-addon__icon--${ slug }` }>
			<svg
				width="28"
				height="28"
				viewBox="0 0 24 24"
				aria-hidden="true"
				focusable="false"
			>
				<path d={ PATHS[ slug ] ?? BOX } />
			</svg>
		</span>
	);
}
