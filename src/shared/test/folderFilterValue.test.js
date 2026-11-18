/**
 * SMCStylus Media Manager – Tests for the folder filter value.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

import { folderFilterValue } from '../folderFilterValue';

/**
 * Pins the picker value contract (server: parse_folder_param):
 * Root -> exact '0', normal folders -> 'N:recursive'. "All folders" (-1)
 * never goes through this helper — callers unset the param / send '-1'.
 */
describe( 'folderFilterValue', () => {
	it( 'Root (0) is EXACT — never recursive', () => {
		expect( folderFilterValue( 0 ) ).toBe( '0' );
	} );

	it( 'normal folders stay subtree-inclusive', () => {
		expect( folderFilterValue( 4 ) ).toBe( '4:recursive' );
		expect( folderFilterValue( 123 ) ).toBe( '123:recursive' );
	} );
} );
