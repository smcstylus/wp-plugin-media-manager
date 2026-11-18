/**
 * SMCStylus Media Manager – Tests for the folder filter.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

import { act } from 'react';
import { createElement, createRoot } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';

import FolderFilter from '../FolderFilter';
import { INDENT } from '../flattenTree';

jest.mock( '@wordpress/data', () => ( {
	useSelect: jest.fn(),
	useDispatch: jest.fn(),
} ) );

global.IS_REACT_ACT_ENVIRONMENT = true;

const QUERY_VAR = 'smc__media_manager_folder';

const TREE = {
	id: 0,
	name: 'Root',
	relative_path: '',
	count: 1,
	total_count: 3,
	children: [
		{
			id: 4,
			name: '2019',
			relative_path: '2019',
			count: 2,
			total_count: 2,
			children: [],
		},
	],
};

function makeProps( current ) {
	return {
		get: jest.fn( () => current ),
		set: jest.fn(),
		unset: jest.fn(),
	};
}

function changeSelect( selectEl, value ) {
	act( () => {
		selectEl.value = value;
		selectEl.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );
}

describe( 'FolderFilter', () => {
	let container;
	let root;
	let setTargetFolder;

	function mount( { tree = TREE, targetFolder = null, collection } = {} ) {
		useSelect.mockImplementation( () => ( { tree, targetFolder } ) );
		setTargetFolder = jest.fn();
		useDispatch.mockReturnValue( { setTargetFolder } );

		container = document.createElement( 'div' );
		document.body.appendChild( container );

		act( () => {
			root = createRoot( container );
			root.render( <FolderFilter collection={ collection } /> );
		} );

		const [ filterSelect, targetSelect ] =
			container.querySelectorAll( 'select' );
		return { filterSelect, targetSelect };
	}

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
		jest.clearAllMocks();
	} );

	it( 'renders both selects with the flattened, indented tree', () => {
		const { filterSelect, targetSelect } = mount( {
			collection: { props: makeProps( undefined ) },
		} );

		const labels = Array.from( filterSelect.options ).map(
			( option ) => option.textContent
		);
		expect( labels ).toEqual( [
			'All folders',
			'Root',
			`${ INDENT }2019`,
		] );
		// Picker value contract: All -> '' (unset), Root -> EXACT '0',
		// normal folders -> subtree-inclusive 'N:recursive'.
		expect(
			Array.from( filterSelect.options ).map( ( o ) => o.value )
		).toEqual( [ '', '0', '4:recursive' ] );

		expect( targetSelect.options[ 0 ].textContent ).toBe(
			'Upload to: default location'
		);
		// Root is NOT a separate upload target: targeting it no-ops the
		// upload router, i.e. it IS the default location.
		expect( targetSelect.options ).toHaveLength( 2 );
		expect(
			Array.from( targetSelect.options ).map( ( o ) => o.value )
		).toEqual( [ '', '4' ] );
	} );

	it( 'filters Root exactly: selecting Root sets the prop to "0"', () => {
		const props = makeProps( undefined );
		const { filterSelect } = mount( { collection: { props } } );

		changeSelect( filterSelect, '0' );
		expect( props.set ).toHaveBeenCalledWith( QUERY_VAR, '0' );
		expect( props.unset ).not.toHaveBeenCalled();
	} );

	it( 'writes the folder filter into collection.props and unsets for "All folders"', () => {
		const props = makeProps( undefined );
		const { filterSelect } = mount( { collection: { props } } );

		changeSelect( filterSelect, '4:recursive' );
		expect( props.set ).toHaveBeenCalledWith( QUERY_VAR, '4:recursive' );

		changeSelect( filterSelect, '' );
		expect( props.unset ).toHaveBeenCalledWith( QUERY_VAR );
	} );

	it( 'seeds the filter value from the collection props', () => {
		const props = makeProps( '4:recursive' );
		const { filterSelect } = mount( { collection: { props } } );
		expect( filterSelect.value ).toBe( '4:recursive' );
	} );

	it( 'dispatches setTargetFolder with an int id, and null for the default location', () => {
		const { targetSelect } = mount( {
			collection: { props: makeProps( undefined ) },
		} );

		changeSelect( targetSelect, '4' );
		expect( setTargetFolder ).toHaveBeenCalledWith( 4 );

		changeSelect( targetSelect, '' );
		expect( setTargetFolder ).toHaveBeenCalledWith( null );
	} );

	it( 'reflects the stored target folder in the upload select', () => {
		const { targetSelect } = mount( {
			targetFolder: 4,
			collection: { props: makeProps( undefined ) },
		} );
		expect( targetSelect.value ).toBe( '4' );
	} );

	it( 'renders and handles changes without a collection (silent degradation)', () => {
		const { filterSelect } = mount( { collection: undefined } );
		expect( () => changeSelect( filterSelect, '4' ) ).not.toThrow();
	} );

	it( 'renders only the defaults while the tree is still loading', () => {
		const { filterSelect, targetSelect } = mount( {
			tree: null,
			collection: { props: makeProps( undefined ) },
		} );
		expect( filterSelect.options ).toHaveLength( 1 );
		expect( targetSelect.options ).toHaveLength( 1 );
	} );
} );
