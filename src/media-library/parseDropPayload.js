/**
 * SMCStylus Media Manager – Parser for the drag-and-drop payload that carries attachment ids.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

/**
 * The custom DataTransfer MIME type carrying dragged attachment ids as a
 * JSON array. Namespaced so foreign drags (files, text, images) can never
 * be mistaken for an attachment move.
 *
 * @type {string}
 */
export const SMC__ATTACHMENT_IDS_MIME = 'application/x-smc-attachment-ids';

/**
 * Parse dragged attachment ids out of a DataTransfer.
 *
 * Pure and defensive: any malformed payload — missing DataTransfer, empty
 * or non-JSON data, a non-array, non-positive or non-numeric entries —
 * degrades to an empty result, never a throw. Drops are a convenience;
 * garbage in means "not our drag", not an error.
 *
 * @param {DataTransfer} dataTransfer The drop event's dataTransfer.
 * @return {number[]} Positive integer attachment ids ([] when invalid).
 */
export function parseDropPayload( dataTransfer ) {
	if ( ! dataTransfer || 'function' !== typeof dataTransfer.getData ) {
		return [];
	}

	let raw;

	try {
		raw = dataTransfer.getData( SMC__ATTACHMENT_IDS_MIME );
	} catch ( error ) {
		return [];
	}

	if ( ! raw ) {
		return [];
	}

	let parsed;

	try {
		parsed = JSON.parse( raw );
	} catch ( error ) {
		return [];
	}

	if ( ! Array.isArray( parsed ) ) {
		return [];
	}

	return parsed
		.map( ( id ) => parseInt( id, 10 ) )
		.filter( ( id ) => Number.isInteger( id ) && id > 0 );
}
