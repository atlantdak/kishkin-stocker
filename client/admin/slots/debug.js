/**
 * Developer diagnostics for the extension slots: invalid entries are dropped silently unless the site runs with
 * `SCRIPT_DEBUG`, in which case each one is logged here.
 */

/**
 * Logs why a slot entry was dropped, only when the boot payload says `SCRIPT_DEBUG` is on. The admin app reads it from
 * `window.stockerBoot`; the product editor bundle, which has no boot payload, from `window.stockerProductPanel`.
 *
 * @param {string} slot   Filter name of the slot.
 * @param {string} reason Why the entry was dropped.
 * @param {*}      entry  The dropped entry, as the add-on supplied it.
 */
export function warnInvalid( slot, reason, entry ) {
	const payload = window.stockerBoot ?? window.stockerProductPanel;

	if ( true !== payload?.scriptDebug ) {
		return;
	}

	// eslint-disable-next-line no-console
	console.warn(
		`Stocker: ignored an entry of "${ slot }": ${ reason }.`,
		entry
	);
}
