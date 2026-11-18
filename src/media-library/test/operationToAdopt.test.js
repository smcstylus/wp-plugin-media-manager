/**
 * SMCStylus Media Manager – Tests for the operation to adopt.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

import {
	OPERATION_QUERY_VAR,
	operationToAdopt,
} from '../operationToAdopt';

const QUERY_ID = '11111111-1111-4111-8111-111111111111';
const ACTIVE_ID = '22222222-2222-4222-8222-222222222222';

describe( 'operationToAdopt', () => {
	it( 'prefers a valid redirect operation over the localized active rewrite', () => {
		const result = operationToAdopt(
			`https://example.test/upload.php?${ OPERATION_QUERY_VAR }=${ QUERY_ID }`,
			ACTIVE_ID
		);
		expect( result ).toEqual( { id: QUERY_ID, fromQuery: true } );
	} );

	it( 'falls back to the active rewrite when the query value is invalid', () => {
		const result = operationToAdopt(
			`https://example.test/upload.php?${ OPERATION_QUERY_VAR }=invalid`,
			ACTIVE_ID
		);
		expect( result ).toEqual( { id: ACTIVE_ID, fromQuery: false } );
	} );

	it( 'returns null when neither source contains a valid operation id', () => {
		expect(
			operationToAdopt( 'https://example.test/upload.php', 'invalid' )
		).toBeNull();
	} );
} );
