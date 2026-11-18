/**
 * SMCStylus Media Manager – Tests for the flatten tree.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

import { flattenTree, INDENT } from '../flattenTree';

const TREE = {
	id: 0,
	name: 'Root',
	relative_path: '',
	count: 2,
	total_count: 9,
	children: [
		{
			id: 4,
			name: '2019',
			relative_path: '2019',
			count: 3,
			total_count: 7,
			children: [
				{
					id: 9,
					name: '03',
					relative_path: '2019/03',
					count: 4,
					total_count: 4,
					children: [],
				},
			],
		},
		{
			id: 6,
			name: 'logos',
			relative_path: 'logos',
			count: 0,
			total_count: 0,
			children: [],
		},
	],
};

describe( 'flattenTree', () => {
	it( 'returns an empty list for a missing tree', () => {
		expect( flattenTree( null ) ).toEqual( [] );
		expect( flattenTree( undefined ) ).toEqual( [] );
	} );

	it( 'puts Root first, then children depth-first in tree order', () => {
		const ids = flattenTree( TREE ).map( ( option ) => option.id );
		expect( ids ).toEqual( [ 0, 4, 9, 6 ] );
	} );

	it( 'indents labels by depth', () => {
		const options = flattenTree( TREE );
		expect( options[ 0 ] ).toEqual( {
			id: 0,
			depth: 0,
			label: 'Root',
		} );
		expect( options[ 1 ].label ).toBe( `${ INDENT }2019` );
		expect( options[ 2 ].label ).toBe( `${ INDENT }${ INDENT }03` );
		expect( options[ 3 ].label ).toBe( `${ INDENT }logos` );
	} );

	it( 'tolerates nodes without a children array', () => {
		expect(
			flattenTree( { id: 0, name: 'Root' } )
		).toEqual( [ { id: 0, depth: 0, label: 'Root' } ] );
	} );
} );
