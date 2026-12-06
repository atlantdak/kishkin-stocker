/**
 * Reads and validates the inline boot payload for the admin app.
 */

/**
 * Validates the shape of the inline boot payload before it is trusted.
 *
 * @param {*} raw Raw `window.stockerBoot` value.
 * @return {Object|null} The payload, or null when malformed.
 */
export function readBoot( raw ) {
	if (
		! raw ||
		'object' !== typeof raw ||
		! Array.isArray( raw.routes ) ||
		'string' !== typeof raw.adminUrl ||
		! raw.current ||
		'object' !== typeof raw.current
	) {
		return null;
	}

	return raw;
}
