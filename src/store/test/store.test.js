/**
 * SMCStylus Media Manager – Tests for the store.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

import apiFetch from '@wordpress/api-fetch';
import { createReduxStore, register, dispatch, select } from '@wordpress/data';
import { storeConfig, STORE_NAME, registerFoldersStore } from '../index';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

describe( 'folders store', () => {
	beforeAll( () => {
		register( createReduxStore( STORE_NAME, storeConfig ) );
	} );

	it( 'defaults: selected -1, target null, tree null', () => {
		expect( select( STORE_NAME ).getSelectedFolder() ).toBe( -1 );
		expect( select( STORE_NAME ).getTargetFolder() ).toBeNull();
	} );

	it( 'setTree + selection round-trip', () => {
		const tree = { id: 0, name: 'Root', children: [] };
		dispatch( STORE_NAME ).setTree( tree );
		dispatch( STORE_NAME ).setSelectedFolder( 5 );
		expect( select( STORE_NAME ).getTree() ).toEqual( tree );
		expect( select( STORE_NAME ).getSelectedFolder() ).toBe( 5 );
	} );
} );

describe( 'folders store thunks', () => {
	beforeAll( () => {
		// No-op when the previous suite already registered the store.
		registerFoldersStore();
	} );

	beforeEach( () => {
		apiFetch.mockReset();
		dispatch( STORE_NAME ).setLastError( null );
	} );

	it( 'createFolder returns the folder and flags a failed tree refresh distinctly', async () => {
		const folder = { id: 7, parent_id: 0, name: 'New folder' };
		apiFetch
			.mockResolvedValueOnce( folder )
			.mockRejectedValueOnce( {
				code: 'internal_server_error',
				message: 'Tree fetch blew up.',
			} );

		const result = await dispatch( STORE_NAME ).createFolder(
			0,
			'New folder'
		);

		expect( result ).toEqual( folder );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( select( STORE_NAME ).getLastError() ).toEqual( {
			code: 'smc__tree_refresh_failed',
			message: 'Tree fetch blew up.',
		} );
	} );

	it( 'createFolder surfaces the server error and returns null on mutation failure', async () => {
		apiFetch.mockRejectedValueOnce( {
			code: 'smc__duplicate_folder',
			message: 'A folder with that name already exists.',
		} );

		const result = await dispatch( STORE_NAME ).createFolder( 0, 'Dup' );

		expect( result ).toBeNull();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( select( STORE_NAME ).getLastError() ).toEqual( {
			code: 'smc__duplicate_folder',
			message: 'A folder with that name already exists.',
		} );
	} );

	it( 'uses the configured restBase as an absolute url when present, path otherwise', async () => {
		apiFetch.mockResolvedValue( { tree: { id: 0, children: [] } } );

		window.SMC__MediaManagerConfig = {
			restBase: 'https://example.test/index.php?rest_route=/smcstylus-media-manager/v1',
		};
		try {
			await dispatch( STORE_NAME ).deleteFolder( 9 );
			expect( apiFetch ).toHaveBeenCalledWith(
				expect.objectContaining( {
					url: 'https://example.test/index.php?rest_route=/smcstylus-media-manager/v1/folders/9',
					method: 'DELETE',
				} )
			);
		} finally {
			delete window.SMC__MediaManagerConfig;
		}

		apiFetch.mockClear();
		apiFetch.mockResolvedValue( { tree: { id: 0, children: [] } } );
		await dispatch( STORE_NAME ).deleteFolder( 9 );
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/smcstylus-media-manager/v1/folders/9',
				method: 'DELETE',
			} )
		);
	} );

	it( 'runSync aborts with an error when the server stops advancing', async () => {
		apiFetch.mockResolvedValue( {
			phase: 'dirs',
			cursor: 'stuck-cursor',
			done: false,
			indexed: 0,
			operation_id: 'op-1',
		} );

		const result = await dispatch( STORE_NAME ).runSync();

		expect( result ).toBeNull();
		expect( select( STORE_NAME ).getLastError().code ).toBe(
			'smc__sync_stalled'
		);
		// Two identical responses are enough to detect the stall — no
		// runaway loop, no tree re-fetch afterwards.
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'runSync forwards the reconciliation subphase until the report completes', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				phase: 'reconcile',
				reconcile_stage: 'files',
				done: false,
				operation_id: 'op-reconcile',
			} )
			.mockResolvedValueOnce( {
				phase: 'reconcile',
				reconcile_stage: 'files',
				done: true,
				operation_id: 'op-reconcile',
				reconciliation: {
					missing_files: 1,
					unregistered_files: 2,
					total: 3,
				},
			} )
			.mockResolvedValueOnce( { tree: { id: 0, children: [] } } );

		const result = await dispatch( STORE_NAME ).runSync();

		expect( apiFetch ).toHaveBeenNthCalledWith(
			2,
			expect.objectContaining( {
				data: expect.objectContaining( {
					phase: 'reconcile',
					reconcile_stage: 'files',
					operation_id: 'op-reconcile',
				} ),
			} )
		);
		expect( result.reconciliation.total ).toBe( 3 );
		expect( select( STORE_NAME ).getReconciliation() ).toMatchObject( {
			missing_files: 1,
			unregistered_files: 2,
			total: 3,
		} );
	} );
} );
