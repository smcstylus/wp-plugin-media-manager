/**
 * SMCStylus Media Manager – Tests for the folder tree.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

import { act } from 'react';
import { createElement, createRoot } from '@wordpress/element';

import FolderTree from '../FolderTree';

global.IS_REACT_ACT_ENVIRONMENT = true;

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
			children: [],
		},
	],
};

describe( 'FolderTree badges', () => {
	let container;
	let root;

	function mount( node ) {
		container = document.createElement( 'ul' );
		document.body.appendChild( container );
		act( () => {
			root = createRoot( container );
			root.render(
				<FolderTree
					node={ node }
					selectedId={ -1 }
					onSelect={ () => {} }
					expandedIds={ [ 0 ] }
					onToggle={ () => {} }
					busy={ null }
				/>
			);
		} );
	}

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	it( 'Root badge shows the DIRECT count (its click filters exact "0"), children keep total_count', () => {
		mount( TREE );
		const badges = Array.from(
			container.querySelectorAll( '.smc__media-manager__count' )
		).map( ( el ) => el.textContent );
		// Root first (count, not total_count), then the expanded child
		// (total_count, matching its subtree-inclusive filter).
		expect( badges ).toEqual( [ '2', '7' ] );
	} );
} );
