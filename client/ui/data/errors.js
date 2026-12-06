/**
 * Reads the REST error contract (`stocker_invalid`, `stocker_not_found`, …) from `apiFetch()` errors.
 */

/**
 * Human-readable message for an error, falling back when the server did not send one.
 *
 * A REST error is always a plain `{ code, message, data }` object (see `normalizeApiError()` and
 * `@wordpress/api-fetch`'s own `fetch_error`/`offline_error`/`invalid_json` shapes). A non-HTTP failure — a
 * network exception `apiFetch()` didn't catch, a `response.json()` parse failure, or any other JS exception —
 * surfaces as a native `Error` (`TypeError`, `SyntaxError`, …) instead, whose `.message` is browser/engine text
 * ("Failed to fetch", "Unexpected token < in JSON…") never meant for people. Only a plain object's `.message` is
 * trusted; a native `Error` always falls back.
 *
 * @param {*}      error    The caught error.
 * @param {string} fallback Fallback message.
 * @return {string} The message.
 */
export function errorMessage( error, fallback ) {
	return error &&
		! ( error instanceof Error ) &&
		'string' === typeof error.message &&
		'' !== error.message
		? error.message
		: fallback;
}

/**
 * The REST error code, or an empty string when absent.
 *
 * @param {*} error The caught error.
 * @return {string} The error code.
 */
export function errorCode( error ) {
	return error && 'string' === typeof error.code ? error.code : '';
}

/**
 * Field → code map for a `stocker_invalid` validation error.
 *
 * @param {*} error The caught error.
 * @return {Record<string, string>} Field error codes.
 */
export function fieldErrorCodes( error ) {
	const errors = error?.data?.errors;

	return 'stocker_invalid' === errorCode( error ) &&
		errors &&
		'object' === typeof errors
		? errors
		: {};
}

/**
 * Field → message map for a validation error that carries its messages in `error.data.params` (the WordPress REST
 * `rest_invalid_param` shape).
 *
 * @param {*} error The caught error.
 * @return {Record<string, string>} Field error messages, or an empty object when there are none.
 */
export function fieldErrorMessages( error ) {
	const params = error?.data?.params;

	return params && 'object' === typeof params ? params : {};
}

/**
 * Whether a value looks like a fetch `Response` (see `normalizeApiError()`).
 *
 * @param {*} value The value.
 * @return {boolean} Whether it is Response-like.
 */
export function isResponseLike( value ) {
	return (
		!! value &&
		'object' === typeof value &&
		'number' === typeof value.status &&
		'function' === typeof value.json
	);
}

/**
 * Normalizes a `core-data` read-resolution error into the parsed REST error shape (`{ code, message, data }`).
 *
 * WP 7.1's `getEntityRecord()`/`getEntityRecords()` resolvers call `apiFetch( { parse: false } )` (see
 * "I6. core-data read errors are raw Responses" in `docs/learnings/2026-09-14-wp71-admin-ui-stack.md`), so a
 * failed read stores the raw, unparsed `Response` as the resolution error instead of the parsed body
 * `saveEntityRecord()` errors already carry. This reads that body once and returns the same shape
 * `errorCode()`/`errorMessage()`/`fieldErrorCodes()` already expect, so a plain (already-parsed) error passes
 * through unchanged.
 *
 * @param {*} error The raw resolution error, an already-parsed error, or null/undefined.
 * @return {Promise<Object|null>} The normalized error, or null.
 */
export async function normalizeApiError( error ) {
	if ( null === error || undefined === error ) {
		return null;
	}

	if ( ! isResponseLike( error ) ) {
		return error;
	}

	const status = error.status;

	try {
		const body = await error.json();

		return body && 'object' === typeof body && 'string' === typeof body.code
			? { ...body, data: { status, ...( body.data ?? {} ) } }
			: { code: '', message: '', data: { status } };
	} catch {
		return { code: '', message: '', data: { status } };
	}
}
