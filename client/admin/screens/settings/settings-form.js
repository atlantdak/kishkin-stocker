/**
 * Shared Settings draft helpers: tab lists, the draft shape and field error messages.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

// Design v2 §2.1: two tabs. "Settings" is the one form (Stock counting, Email alerts and, for a user BootPayload's
// `canDeleteData` flag allows, Data); "Tools" holds one-off actions and has no Save. The old `notifications`, `data`,
// `holds` and `modules` addresses are unknown tabs now, so SettingsScreen redirects them to Settings.

// Stocker's tabs in order; add-on tabs follow them.
export function liteTabs() {
	return [
		{ key: 'general', label: __( 'Settings', 'kishkin-stocker' ) },
		{ key: 'tools', label: __( 'Tools', 'kishkin-stocker' ) },
	];
}

// Every tab key that resolves: Stocker's, then the add-ons' (`stocker.settings.tabs`).
export function settingsTabs( addonTabs = [] ) {
	return [
		...liteTabs().map( ( tab ) => tab.key ),
		...addonTabs.map( ( tab ) => tab.key ),
	];
}

export const SETTINGS_NOTICE_ID = 'stocker-settings-save';

export function settingsDraft( record ) {
	return {
		hold_stock: !! record.hold_stock,
		delete_data_on_uninstall: !! record.delete_data_on_uninstall,
		backorder_policy:
			'strict' === record.backorder_policy ? 'strict' : 'soft',
	};
}

export function settingsFieldMessage() {
	return __( 'Check this field.', 'kishkin-stocker' );
}
