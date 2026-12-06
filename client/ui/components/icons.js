/**
 * Local SVG icon components for the Stocker admin app (no `@wordpress/icons`). Paths from prototype v2 `ICON`.
 */

const Svg = ( { children, className = '', size = 24 } ) => (
	<svg
		className={ className }
		width={ size }
		height={ size }
		viewBox="0 0 24 24"
		aria-hidden="true"
		focusable="false"
	>
		{ children }
	</svg>
);

export const ChevronIcon = ( props ) => (
	<Svg { ...props } className={ `ks-flip ${ props.className ?? '' }` }>
		<path d="M10.6 6 9.5 7.1l4.9 4.9-4.9 4.9 1.1 1.1 6-6z" />
	</Svg>
);
export const PlusIcon = ( props ) => (
	<Svg { ...props }>
		<path d="M11.25 5h1.5v6.25H19v1.5h-6.25V19h-1.5v-6.25H5v-1.5h6.25z" />
	</Svg>
);
export const BoxIcon = ( props ) => (
	<Svg { ...props }>
		<path d="M12 3l8 4v10l-8 4-8-4V7zm0 2.2L6.5 8 12 10.8 17.5 8zM5.5 9.3v6.8l5.75 2.9v-6.8zm13 0l-5.75 2.9V19l5.75-2.9z" />
	</Svg>
);
export const MoreIcon = ( props ) => (
	<Svg { ...props }>
		<path d="M5 10.5a1.5 1.5 0 110 3 1.5 1.5 0 010-3zm7 0a1.5 1.5 0 110 3 1.5 1.5 0 010-3zm7 0a1.5 1.5 0 110 3 1.5 1.5 0 010-3z" />
	</Svg>
);
export const CloseIcon = ( props ) => (
	<Svg { ...props }>
		<path d="M12 10.94 17.47 5.47l1.06 1.06L13.06 12l5.47 5.47-1.06 1.06L12 13.06l-5.47 5.47-1.06-1.06L10.94 12 5.47 6.53l1.06-1.06z" />
	</Svg>
);
export const CheckIcon = ( props ) => (
	<Svg { ...props }>
		<path d="M16.7 7.1 10.2 15.8 6.8 13.3l-.9 1.2 4.6 3.4 7.4-10z" />
	</Svg>
);
export const AlertIcon = ( props ) => (
	<Svg { ...props }>
		<path d="M12 4a8 8 0 100 16 8 8 0 000-16zm-.75 4h1.5v5h-1.5zm0 6.5h1.5V16h-1.5z" />
	</Svg>
);
export const SyncIcon = ( props ) => (
	<Svg { ...props }>
		<path d="M12 5a7 7 0 016.3 4H16v1.5h4.5V6H19v1.9A8.5 8.5 0 003.5 12H5a7 7 0 017-7zm7 7a7 7 0 01-12.3 3H9v-1.5H4.5V18H6v-1.9A8.5 8.5 0 0020.5 12z" />
	</Svg>
);

const REASON_PATHS = {
	order: 'M3 4h2.6l.6 2H21l-2.2 8H8.4l.4 1.5H19V17H7.6L4.5 5.5H3zm4.2 3.5 1.1 5h9.3l1.3-5zM9 18.5a1.25 1.25 0 110 2.5 1.25 1.25 0 010-2.5zm8 0a1.25 1.25 0 110 2.5 1.25 1.25 0 010-2.5z',
	delivery:
		'M12 3l8 4v10l-8 4-8-4V7zm0 2.2L6.5 8 12 10.8 17.5 8zM5.5 9.3v6.8l5.75 2.9v-6.8zm13 0l-5.75 2.9V19l5.75-2.9z',
	refund: 'M12 4a8 8 0 11-7.7 10.2l1.4-.4A6.5 6.5 0 1012 5.5a6.4 6.4 0 00-4.6 1.9H10V9H4.5V3.5H6v2.8A8 8 0 0112 4z',
	loss: 'M12 3.5 21 19.5H3zm0 3.1L5.6 18h12.8zm-.75 3.9h1.5v4h-1.5zm0 5h1.5V17h-1.5z',
	count: 'M8 4h8v2h3v15H5V6h3zm1.5 1.5v2h5v-2zM6.5 7.5v12h11v-12H16V9H8V7.5zM8 11h8v1.5H8zm0 3h5v1.5H8z',
	other: 'M15.6 4.4 19.6 8.4 9 19H5v-4zm0 2.1-8.8 8.8v2.2H9l8.8-8.8z',
};

const REASON_ICON = {
	order: 'order',
	order_edit: 'order',
	restore: 'refund',
	refund: 'refund',
	delivery: 'delivery',
	loss: 'loss',
	count: 'count',
	production: 'delivery',
};

export const ReasonIcon = ( { reason, small = false } ) => {
	const key = REASON_ICON[ reason ] ?? 'other';
	return (
		<span
			className={ `ks-reason ks-reason--${ key }${ small ? ' ks-reason--sm' : '' }` }
		>
			<Svg size={ small ? 14 : 18 }>
				<path d={ REASON_PATHS[ key ] } />
			</Svg>
		</span>
	);
};
