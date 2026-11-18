/**
 * SMCStylus Media Manager – Chooses which interrupted operation the panel adopts.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

import { getQueryArg } from '@wordpress/url';

export const OPERATION_QUERY_VAR = 'smc__media_manager_operation';

const UUID_PATTERN = /^[a-f0-9-]{36}$/i;

/**
 * Prefer a valid operation passed by a list-table redirect, then fall back to
 * the latest active rewrite localized by PHP.
 *
 * @param {string} url               Current browser URL.
 * @param {string} activeOperationId Localized active rewrite id.
 * @return {{ id: string, fromQuery: boolean }|null} Operation to adopt.
 */
export function operationToAdopt( url, activeOperationId = '' ) {
	const queryId = getQueryArg( url, OPERATION_QUERY_VAR );
	if ( 'string' === typeof queryId && UUID_PATTERN.test( queryId ) ) {
		return { id: queryId, fromQuery: true };
	}
	if (
		'string' === typeof activeOperationId &&
		UUID_PATTERN.test( activeOperationId )
	) {
		return { id: activeOperationId, fromQuery: false };
	}
	return null;
}
