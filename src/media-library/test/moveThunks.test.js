/**
 * SMCStylus Media Manager – Tests for the move thunks.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

import apiFetch from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';

import { STORE_NAME, registerFoldersStore } from '../../store';
import { SMC__ATTACHMENT_IDS_MIME, parseDropPayload } from '../parseDropPayload';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

const API = '/smcstylus-media-manager/v1';
const TREE_RESPONSE = { tree: { id: 0, name: 'Root', children: [] } };

describe( 'move thunks', () => {
	beforeAll( () => {
		registerFoldersStore();
	} );

	beforeEach( () => {
		apiFetch.mockReset();
		dispatch( STORE_NAME ).setLastError( null );
		dispatch( STORE_NAME ).setActiveOperation( null );
	} );

	it( 'a rename that the server turns into an operation is driven to the end', async () => {
		apiFetch
			.mockResolvedValueOnce( { operation_id: 'op-r' } ) // PATCH /folders/4
			.mockResolvedValueOnce( { done: false, counts: { pending: 1 } } ) // /status (adopt)
			.mockResolvedValueOnce( { done: true, counts: { completed: 1 } } ) // /run
			.mockResolvedValue( TREE_RESPONSE );

		const result = await dispatch( STORE_NAME ).renameFolder( 4, 'new' );

		expect( result ).toBeTruthy();
		expect( apiFetch ).toHaveBeenNthCalledWith(
			2,
			expect.objectContaining( { path: `${ API }/operations/op-r/status` } )
		);
		expect( select( STORE_NAME ).getActiveOperation().id ).toBe( 'op-r' );
	} );

	it( 'a loop of an older operation leaves the panel of a newer one alone', async () => {
		dispatch( STORE_NAME ).setActiveOperation( { id: 'op-new', done: false } );
		apiFetch.mockResolvedValue( { done: true, counts: { completed: 1 } } );

		const result = await dispatch( STORE_NAME ).driveOperation( 'op-old' );

		expect( result ).toBeNull();
		expect( apiFetch ).not.toHaveBeenCalled();
		expect( select( STORE_NAME ).getActiveOperation().done ).toBe( false );
	} );

	it( 'moveAttachments (single id) posts /attachments/move, drives the run loop until done, and refetches the tree', async () => {
		const runningCounts = { pending: 1, completed: 0, failed: 0 };
		const doneCounts = { pending: 0, completed: 1, failed: 0 };
		apiFetch
			.mockResolvedValueOnce( { operation_id: 'op-1', total: 1 } )
			.mockResolvedValueOnce( { done: false, counts: runningCounts } )
			.mockResolvedValueOnce( { done: true, counts: doneCounts } )
			.mockResolvedValueOnce( TREE_RESPONSE );

		const result = await dispatch( STORE_NAME ).moveAttachments( [ 5 ], 3 );

		expect( apiFetch ).toHaveBeenNthCalledWith(
			1,
			expect.objectContaining( {
				path: `${ API }/attachments/move`,
				method: 'POST',
				data: expect.objectContaining( {
					attachment_ids: [ 5 ],
					folder_id: 3,
				} ),
			} )
		);
		expect( apiFetch ).toHaveBeenNthCalledWith(
			2,
			expect.objectContaining( {
				path: `${ API }/operations/op-1/run`,
				method: 'POST',
			} )
		);
		expect( apiFetch ).toHaveBeenNthCalledWith(
			3,
			expect.objectContaining( {
				path: `${ API }/operations/op-1/run`,
				method: 'POST',
			} )
		);
		// Final call is the tree refetch after done.
		expect( apiFetch ).toHaveBeenCalledTimes( 4 );
		expect( apiFetch ).toHaveBeenLastCalledWith(
			expect.objectContaining( { path: `${ API }/folders` } )
		);

		expect( result ).toMatchObject( { done: true } );
		expect( select( STORE_NAME ).getActiveOperation() ).toMatchObject( {
			id: 'op-1',
			total: 1,
			done: true,
			counts: doneCounts,
			error: null,
		} );
		expect( select( STORE_NAME ).getTree() ).toEqual( TREE_RESPONSE.tree );
	} );

	it( 'moveAttachments routes multiple ids through /attachments/bulk-move', async () => {
		apiFetch
			.mockResolvedValueOnce( { operation_id: 'op-2', total: 2 } )
			.mockResolvedValueOnce( {
				done: true,
				counts: { pending: 0, completed: 2, failed: 0 },
			} )
			.mockResolvedValueOnce( TREE_RESPONSE );

		await dispatch( STORE_NAME ).moveAttachments( [ 5, 6 ], 3, {
			moveTranslations: true,
		} );

		expect( apiFetch ).toHaveBeenNthCalledWith(
			1,
			expect.objectContaining( {
				path: `${ API }/attachments/bulk-move`,
				method: 'POST',
				data: expect.objectContaining( {
					attachment_ids: [ 5, 6 ],
					folder_id: 3,
					move_translations: true,
				} ),
			} )
		);
	} );

	it( 'surfaces the 409 health-check message VERBATIM in lastError and activeOperation.error', async () => {
		const serverError = {
			code: 'smc__health_check_failed',
			message:
				'Moves are blocked: the 404→301 fallback health check is not green. Fix the fallback rule and re-run the health check before moving files.',
		};
		apiFetch.mockRejectedValueOnce( serverError );

		const result = await dispatch( STORE_NAME ).moveAttachments( [ 5 ], 3 );

		expect( result ).toBeNull();
		// Planning failed — no run loop, no tree refetch.
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( select( STORE_NAME ).getLastError() ).toEqual( serverError );
		expect( select( STORE_NAME ).getActiveOperation().error ).toEqual(
			serverError
		);
	} );

	it( 'parseDropPayload round-trips the DnD MIME payload and returns [] for garbage', () => {
		const ids = [ 5, 9, 12 ];
		const dataTransfer = {
			getData: ( type ) =>
				type === SMC__ATTACHMENT_IDS_MIME ? JSON.stringify( ids ) : '',
		};
		expect( SMC__ATTACHMENT_IDS_MIME ).toBe(
			'application/x-smc-attachment-ids'
		);
		expect( parseDropPayload( dataTransfer ) ).toEqual( ids );

		expect( parseDropPayload( null ) ).toEqual( [] );
		expect( parseDropPayload( { getData: () => '' } ) ).toEqual( [] );
		expect( parseDropPayload( { getData: () => 'not json' } ) ).toEqual(
			[]
		);
		expect( parseDropPayload( { getData: () => '{"a":1}' } ) ).toEqual(
			[]
		);
		// Non-positive and non-numeric entries are dropped, valid ones kept.
		expect(
			parseDropPayload( { getData: () => '[5,"x",-2,0,null]' } )
		).toEqual( [ 5 ] );
		expect(
			parseDropPayload( {
				getData: () => {
					throw new Error( 'no DataTransfer access' );
				},
			} )
		).toEqual( [] );
	} );

	it( 'driveOperation tolerates temporary stale snapshots before reporting background monitoring', async () => {
		// Identical non-done responses are tolerated because REST, Cron, and
		// Action Scheduler workers may overlap without advancing every poll.
		apiFetch.mockResolvedValue( {
			done: false,
			counts: { pending: 1, completed: 0, failed: 0 },
		} );
		dispatch( STORE_NAME ).setActiveOperation( {
			id: 'op-9',
			total: 1,
			done: false,
			counts: null,
			error: null,
		} );

		const result = await dispatch( STORE_NAME ).driveOperation( 'op-9' );

		expect( result ).toBeNull();
		expect( apiFetch ).toHaveBeenCalledTimes( 22 );
		expect( select( STORE_NAME ).getLastError().code ).toBe(
			'smc__operation_stalled'
		);
		const operation = select( STORE_NAME ).getActiveOperation();
		expect( operation.error.code ).toBe( 'smc__operation_stalled' );
		expect( operation.done ).toBe( false );
	} );

	it( 'driveOperation polls the light /status route (not run, not the full log) while a cancel drains', async () => {
		apiFetch.mockResolvedValueOnce( {
			progress: { status: 'cancelled', done: true, counts: { skipped: 2 } },
			counts: { skipped: 2 },
		} );
		dispatch( STORE_NAME ).setActiveOperation( {
			id: 'op-drain',
			total: 2,
			done: false,
			cancelRequested: true,
			status: 'cancel_requested',
			error: null,
		} );

		await dispatch( STORE_NAME ).driveOperation( 'op-drain' );

		expect( apiFetch ).toHaveBeenCalledTimes( 2 ); // status poll + tree refresh
		expect( apiFetch.mock.calls[ 0 ][ 0 ] ).toEqual(
			expect.objectContaining( {
				path: `${ API }/operations/op-drain/status`,
			} )
		);
		expect( apiFetch.mock.calls[ 0 ][ 0 ].method ).toBeUndefined();
	} );

	it( 'cancelOperation requests safe bulk cancellation and stores terminal progress', async () => {
		dispatch( STORE_NAME ).setActiveOperation( {
			id: 'op-cancel',
			type: 'bulk_move',
			total: 3,
			done: false,
			cancellable: true,
			error: null,
		} );
		apiFetch.mockResolvedValueOnce( {
			operation_id: 'op-cancel',
			operation_type: 'bulk_move',
			status: 'cancelled',
			done: true,
			total_items: 3,
			processed_items: 3,
			remaining_items: 0,
			progress_percent: 100,
			cancellable: false,
			counts: { completed: 1, skipped: 2 },
		} );

		const result = await dispatch( STORE_NAME ).cancelOperation(
			'op-cancel'
		);

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: `${ API }/operations/op-cancel/cancel`,
				method: 'POST',
			} )
		);
		expect( result.status ).toBe( 'cancelled' );
		expect( select( STORE_NAME ).getActiveOperation() ).toMatchObject( {
			done: true,
			status: 'cancelled',
			processed: 3,
			remaining: 0,
			percent: 100,
			cancellable: false,
		} );
	} );

	it( 'adoptOperation restores a completed list-table operation from REST', async () => {
		apiFetch.mockResolvedValueOnce( {
			operation: {
				operation_id: 'op-adopt',
				operation_type: 'bulk_move',
				status: 'completed',
			},
			progress: {
				operation_id: 'op-adopt',
				operation_type: 'bulk_move',
				status: 'completed',
				done: true,
				total_items: 4,
				processed_items: 4,
				remaining_items: 0,
				progress_percent: 100,
				cancellable: false,
				phase: 'applying',
				counts: { completed: 4 },
			},
		} );

		const result = await dispatch( STORE_NAME ).adoptOperation(
			'op-adopt'
		);

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: `${ API }/operations/op-adopt/status`,
			} )
		);
		expect( result.progress.done ).toBe( true );
		expect( select( STORE_NAME ).getActiveOperation() ).toMatchObject( {
			id: 'op-adopt',
			type: 'bulk_move',
			phase: 'applying',
			total: 4,
			done: true,
		} );
	} );

	it( 'resumeOperation clears a stalled error and continues the same operation', async () => {
		dispatch( STORE_NAME ).setLastError( {
			code: 'smc__operation_stalled',
			message: 'stalled',
		} );
		dispatch( STORE_NAME ).setActiveOperation( {
			id: 'op-resume',
			type: 'reference_rewrite',
			status: 'in_progress',
			total: 2,
			done: false,
			error: { code: 'smc__operation_stalled', message: 'stalled' },
		} );
		apiFetch
			.mockResolvedValueOnce( {
				operation_id: 'op-resume',
				operation_type: 'reference_rewrite',
				status: 'completed',
				phase: 'applying',
				done: true,
				total_items: 2,
				processed_items: 2,
				remaining_items: 0,
				progress_percent: 100,
				cancellable: false,
				counts: { completed: 2 },
			} )
			.mockResolvedValueOnce( TREE_RESPONSE );

		const result = await dispatch( STORE_NAME ).resumeOperation(
			'op-resume'
		);

		expect( apiFetch ).toHaveBeenNthCalledWith(
			1,
			expect.objectContaining( {
				path: `${ API }/operations/op-resume/run`,
				method: 'POST',
			} )
		);
		expect( result.done ).toBe( true );
		expect( select( STORE_NAME ).getLastError() ).toBeNull();
		expect( select( STORE_NAME ).getActiveOperation() ).toMatchObject( {
			id: 'op-resume',
			type: 'reference_rewrite',
			phase: 'applying',
			done: true,
			error: null,
		} );
	} );
} );
