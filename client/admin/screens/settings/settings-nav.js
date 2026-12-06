/**
 * Settings tabs in WordPress' own `nav-tab` markup: Settings, Tools, then the add-on tabs.
 */

/**
 * External dependencies
 */
import { useRouter } from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { liteTabs } from './settings-form';

export default function SettingsNav( { current, addonTabs } ) {
	const { navigate, urlFor } = useRouter();
	const tabs = [ ...liteTabs(), ...addonTabs ];
	// Design v2 §2.1: any tab switch with unsaved changes asks "Leave without saving?"; leaving drops the draft.

	return (
		<nav
			className="nav-tab-wrapper"
			aria-label={ __( 'Settings sections', 'kishkin-stocker' ) }
		>
			{ tabs.map( ( { key, label } ) => {
				const target = {
					module: 'settings',
					tab: 'general' === key ? '' : key,
				};

				return (
					<a
						key={ key }
						href={ urlFor( target ) }
						className={
							current === key
								? 'nav-tab nav-tab-active'
								: 'nav-tab'
						}
						aria-current={ current === key ? 'page' : undefined }
						onClick={ ( event ) => {
							if (
								event.metaKey ||
								event.ctrlKey ||
								event.shiftKey ||
								event.altKey ||
								0 !== event.button
							) {
								return;
							}
							event.preventDefault();
							// The current tab is already open: navigating would only ask about the unsaved draft.
							if ( current !== key ) {
								navigate( target );
							}
						} }
					>
						{ label }
					</a>
				);
			} ) }
		</nav>
	);
}
