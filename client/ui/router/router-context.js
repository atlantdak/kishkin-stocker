/**
 * The Stocker admin router: `pushState`/`replaceState`/`popstate` navigation, canonical-URL replace, the dirty
 * guard and title/focus/`speak()` announcement (spec §4.6 "Navigation").
 */

/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';
import {
	createContext,
	useCallback,
	useContext,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import ConfirmDialog from '../components/confirm-dialog';
import { syncAdminMenu } from './menu-sync';
import { menuEntryFor, resolveLocation, routeTarget } from './resolve';
import { parseLocation, routeUrl } from './url';

const RouterContext = createContext( null );
RouterContext.displayName = 'StockerRouter';

function titleSuffix( documentTitle, bootTitle ) {
	return bootTitle && documentTitle.startsWith( bootTitle )
		? documentTitle.slice( bootTitle.length )
		: ' ‹ Stocker';
}

export function RouterProvider( { boot, children } ) {
	const [ location, setLocation ] = useState( () =>
		parseLocation( window.location.search )
	);
	const [ pending, setPending ] = useState( null );
	const dirty = useRef( new Set() );
	const announce = useRef( false );
	const lastHref = useRef( window.location.href );
	const suffix = useRef(
		titleSuffix( document.title, boot.current?.title ?? '' )
	);
	const resolution = useMemo(
		() => resolveLocation( boot.routes, location ),
		[ boot.routes, location ]
	);

	const urlFor = useCallback(
		( target, query = {} ) =>
			routeUrl(
				boot.adminUrl,
				routeTarget( boot.routes, target ),
				query
			),
		[ boot.adminUrl, boot.routes ]
	);

	const commit = useCallback( ( href, method ) => {
		window.history[ method ]( null, '', href );
		lastHref.current = window.location.href;
		setLocation( parseLocation( window.location.search ) );
	}, [] );

	const navigate = useCallback(
		(
			target,
			{
				query = {},
				replace = false,
				force = false,
				preserveDirty = false,
			} = {}
		) => {
			const href = urlFor( target, query );
			const proceed = () => {
				if ( ! preserveDirty ) {
					dirty.current.clear();
				}
				announce.current = true;
				commit( href, replace ? 'replaceState' : 'pushState' );
			};

			// `force` skips the guard after a successful save or an explicit Cancel; `preserveDirty` keeps the
			// guard armed for moves inside a still-mounted screen (Settings sub-tabs share one draft).
			if ( dirty.current.size > 0 && ! force && ! preserveDirty ) {
				setPending( () => proceed );
				return;
			}
			proceed();
		},
		[ urlFor, commit ]
	);

	const setQuery = useCallback(
		( query ) => {
			commit(
				urlFor(
					{
						module: resolution.module,
						view: resolution.view,
						id: resolution.id,
						tab: resolution.tab,
					},
					query
				),
				'replaceState'
			);
		},
		[ urlFor, commit, resolution ]
	);

	const linkProps = useCallback(
		( target, query = {} ) => ( {
			href: urlFor( target, query ),
			onClick: ( event ) => {
				if (
					event.defaultPrevented ||
					0 !== event.button ||
					event.metaKey ||
					event.ctrlKey ||
					event.shiftKey ||
					event.altKey
				) {
					return;
				}
				event.preventDefault();
				navigate( target, { query } );
			},
		} ),
		[ urlFor, navigate ]
	);

	const registerDirty = useCallback( ( token, isDirty ) => {
		if ( isDirty ) {
			dirty.current.add( token );
		} else {
			dirty.current.delete( token );
		}
	}, [] );

	useEffect( () => {
		if ( 'ok' === resolution.status && ! resolution.canonical ) {
			commit(
				urlFor(
					{
						module: resolution.module,
						view: resolution.view,
						id: resolution.id,
						tab: resolution.tab,
					},
					location.query
				),
				'replaceState'
			);
		}
	}, [ resolution, location.query, urlFor, commit ] );

	useEffect( () => {
		syncAdminMenu( menuEntryFor( resolution ) );
	}, [ resolution ] );

	useEffect( () => {
		const onPopState = () => {
			const target = window.location.href;

			if ( dirty.current.size > 0 ) {
				window.history.pushState( null, '', lastHref.current );
				setPending( () => () => {
					dirty.current.clear();
					announce.current = true;
					commit( target, 'pushState' );
				} );
				return;
			}

			announce.current = true;
			lastHref.current = target;
			setLocation( parseLocation( window.location.search ) );
		};
		const onBeforeUnload = ( event ) => {
			if ( dirty.current.size > 0 ) {
				event.preventDefault();
				event.returnValue = '';
			}
		};

		window.addEventListener( 'popstate', onPopState );
		window.addEventListener( 'beforeunload', onBeforeUnload );

		return () => {
			window.removeEventListener( 'popstate', onPopState );
			window.removeEventListener( 'beforeunload', onBeforeUnload );
		};
	}, [ commit ] );

	const value = useMemo(
		() => ( {
			boot,
			resolution,
			query: location.query,
			navigate,
			setQuery,
			urlFor,
			linkProps,
			registerDirty,
			announce,
			titleSuffix: suffix.current,
		} ),
		[
			boot,
			resolution,
			location.query,
			navigate,
			setQuery,
			urlFor,
			linkProps,
			registerDirty,
		]
	);

	return (
		<RouterContext.Provider value={ value }>
			{ children }
			{ pending && (
				<ConfirmDialog
					title={ __( 'Leave without saving?', 'kishkin-stocker' ) }
					confirmLabel={ __(
						'Leave without saving',
						'kishkin-stocker'
					) }
					cancelLabel={ __(
						'Stay and keep editing',
						'kishkin-stocker'
					) }
					isDestructive
					onCancel={ () => setPending( null ) }
					onConfirm={ () => {
						const proceed = pending;
						setPending( null );
						proceed();
					} }
				>
					{ __(
						'Your changes on this screen haven’t been saved. If you leave now, they’ll be lost.',
						'kishkin-stocker'
					) }
				</ConfirmDialog>
			) }
		</RouterContext.Provider>
	);
}

export function useOptionalRouter() {
	return useContext( RouterContext );
}

/**
 * Stable since 1.0.0: `boot`, `query`, `urlFor`, `navigate`, `setQuery` (docs/hooks.md); the other members are internal.
 */
export function useRouter() {
	const context = useContext( RouterContext );

	if ( ! context ) {
		throw new Error( 'useRouter() must be used inside RouterProvider.' );
	}

	return context;
}

/**
 * Stable since 1.0.0 (docs/hooks.md): arms the unsaved-changes guard while `isDirty` is true.
 *
 * @param {boolean} isDirty Whether the screen has unsaved changes.
 */
export function useDirty( isDirty ) {
	const { registerDirty } = useRouter();
	const token = useRef( {} );

	useEffect( () => {
		const current = token.current;
		registerDirty( current, isDirty );
		return () => registerDirty( current, false );
	}, [ isDirty, registerDirty ] );
}

export function useScreenTitle( title, ready, headingRef ) {
	const context = useContext( RouterContext );

	useEffect( () => {
		if ( ! context || ! ready || ! title ) {
			return;
		}

		document.title = `${ title }${ context.titleSuffix }`;

		if ( context.announce.current ) {
			context.announce.current = false;
			headingRef.current?.focus();
			speak( title );
		}
	}, [ context, ready, title, headingRef ] );
}
