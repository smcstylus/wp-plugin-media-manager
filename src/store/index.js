/**
 * SMCStylus Media Manager – Shared folders data store.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

/**
 * Shared folders data store for the SMCStylus Media Manager.
 *
 * Registered under `smc__media-manager/folders`. Consumed by the media
 * library, media modal, and editor entries.
 */
import apiFetch from '@wordpress/api-fetch';
import { createReduxStore, register, select } from '@wordpress/data';
import { __ } from '@wordpress/i18n';

export const STORE_NAME = 'smc__media-manager/folders';

const API_BASE = '/smcstylus-media-manager/v1';

/**
 * apiFetch arguments for an endpoint under the plugin's REST namespace.
 *
 * Prefers the localized `restBase` (a FULL rest_url(), correct under
 * nonstandard REST prefixes and plain-permalink `?rest_route=` setups) as
 * an absolute `url`; falls back to the canonical namespace `path` when the
 * config global is absent (e.g. the editor bundle, tests). Read lazily so
 * bundle evaluation order never matters.
 *
 * @param {string} subpath Endpoint path starting with '/'.
 * @return {Object} `{ url }` or `{ path }` for apiFetch.
 */
function restArgs( subpath ) {
	const restBase = ( window.SMC__MediaManagerConfig || {} ).restBase;
	return restBase
		? { url: restBase + subpath }
		: { path: API_BASE + subpath };
}

/**
 * Hard bound on batches per driveLoop() call; a healthy server finishes
 * far earlier, so hitting this means the loop is not converging.
 *
 * @type {number}
 */
const SYNC_MAX_BATCHES = 5000;
const OPERATION_MAX_BATCHES = 5000;
const OPERATION_STALL_POLLS = 20;

const DEFAULT_STATE = {
	tree: null,
	selectedFolder: -1,
	targetFolder: null,
	lastError: null,
	activeOperation: null,
	reconciliation:
		( window.SMC__MediaManagerConfig || {} ).reconciliation || null,
};

/**
 * The ONE batch-driver loop shared by runSync and driveOperation.
 *
 * Repeatedly awaits `requestFn` until `isDone( response )`, guarding
 * against two failure modes: a hard batch cap (`maxBatches`) and a
 * stagnation check — two consecutive NON-done responses with the same
 * `opts.signature( response )` mean the server stopped advancing, so the
 * loop throws instead of hammering it forever.
 *
 * @param {Function} requestFn         Performs one batch request; awaited.
 * @param {Function} isDone            Predicate on the response.
 * @param {Object}   opts              Loop options.
 * @param {Function} opts.signature    Response → progress signature string.
 * @param {Function} opts.stalledError Factory for the stagnation error.
 * @param {Function} opts.limitError   Factory for the batch-cap error.
 * @param {Function} [opts.onResponse] Observer called with every response.
 * @param {number}   [opts.maxBatches] Batch cap (default SYNC_MAX_BATCHES).
 * @return {Promise<Object>} The final (done) response.
 */
async function driveLoop( requestFn, isDone, opts ) {
	const maxBatches = opts.maxBatches || SYNC_MAX_BATCHES;
	let previousSignature = null;
	let batches = 0;
	let response;

	do {
		batches++;

		if ( batches > maxBatches ) {
			throw opts.limitError();
		}

		response = await requestFn();

		if ( ! isDone( response ) ) {
			const signature = opts.signature( response );

			if ( signature === previousSignature ) {
				throw opts.stalledError();
			}

			previousSignature = signature;
		}

		if ( opts.onResponse ) {
			opts.onResponse( response );
		}
	} while ( ! isDone( response ) );

	return response;
}

/**
 * Normalize an apiFetch / WP_Error-shaped failure into `{ code, message }`.
 *
 * @param {Object} error Raw error thrown by apiFetch.
 * @return {Object} Normalized error.
 */
function normalizeError( error ) {
	return {
		code: error && error.code ? error.code : 'smc__unknown_error',
		message: error && error.message ? error.message : String( error ),
	};
}

const waitForNextPoll = () =>
	new Promise( ( resolve ) => window.setTimeout( resolve, 100 ) );

/**
 * REST run responses expose progress directly; operation detail nests it.
 */
function operationPatch( response ) {
	const progress = response.progress || response;
	const patch = {
		done: !! progress.done,
		cancellable: !! progress.cancellable,
	};
	const fields = {
		status: progress.status,
		type: progress.operation_type,
		total: progress.total_items,
		counts: progress.counts || response.counts,
		processed: progress.processed_items,
		remaining: progress.remaining_items,
		percent: progress.progress_percent,
		eta: progress.eta_seconds,
		phase: progress.phase,
	};
	if ( undefined !== progress.status ) {
		patch.cancelRequested = 'cancel_requested' === progress.status;
	}
	Object.keys( fields ).forEach( ( key ) => {
		if ( undefined !== fields[ key ] ) {
			patch[ key ] = fields[ key ];
		}
	} );
	return patch;
}

/**
 * Fetch the folder tree from REST and push it into the store.
 *
 * @param {Object} dispatch Bound store dispatch.
 */
async function refreshTree( dispatch ) {
	const response = await apiFetch( restArgs( '/folders' ) );
	dispatch.setTree( response.tree );
}

/**
 * Refresh the tree after a mutation that already succeeded server-side.
 *
 * A refresh failure must not read as a mutation failure: it is reported
 * under the distinct `smc__tree_refresh_failed` code so consumers can tell
 * "succeeded but the tree is stale" apart from "failed".
 *
 * @param {Object} dispatch Bound store dispatch.
 */
async function refreshTreeAfterMutation( dispatch ) {
	try {
		await refreshTree( dispatch );
	} catch ( error ) {
		dispatch.setLastError( {
			code: 'smc__tree_refresh_failed',
			message: normalizeError( error ).message,
		} );
	}
}

const actions = {
	setTree: ( tree ) => ( { type: 'SET_TREE', tree } ),

	setSelectedFolder: ( folderId ) => ( {
		type: 'SET_SELECTED_FOLDER',
		folderId,
	} ),

	setTargetFolder: ( folderId ) => ( {
		type: 'SET_TARGET_FOLDER',
		folderId,
	} ),

	setLastError: ( error ) => ( { type: 'SET_LAST_ERROR', error } ),

	setActiveOperation: ( operation ) => ( {
		type: 'SET_ACTIVE_OPERATION',
		operation,
	} ),

	setReconciliation: ( reconciliation ) => ( {
		type: 'SET_RECONCILIATION',
		reconciliation,
	} ),

	updateActiveOperation: ( patch ) => ( {
		type: 'UPDATE_ACTIVE_OPERATION',
		patch,
	} ),

	createFolder:
		( parentId, name ) =>
		async ( { dispatch } ) => {
			let folder;

			try {
				folder = await apiFetch( {
					...restArgs( '/folders' ),
					method: 'POST',
					data: { parent_id: parentId, name },
				} );
			} catch ( error ) {
				dispatch.setLastError( normalizeError( error ) );
				return null;
			}

			await refreshTreeAfterMutation( dispatch );
			return folder;
		},

	renameFolder:
		( id, name ) =>
		async ( { dispatch } ) => {
			let folder;

			try {
				folder = await apiFetch( {
					...restArgs( `/folders/${ id }` ),
					method: 'PATCH',
					data: { name },
				} );
			} catch ( error ) {
				dispatch.setLastError( normalizeError( error ) );
				return null;
			}

			// The server found files inside the folder (the index said empty): the rename is an operation.
			if ( folder?.operation_id ) {
				return dispatch.adoptOperation( folder.operation_id );
			}

			await refreshTreeAfterMutation( dispatch );
			return folder;
		},

	deleteFolder:
		( id ) =>
		async ( { dispatch } ) => {
			let response;

			try {
				response = await apiFetch( {
					...restArgs( `/folders/${ id }` ),
					method: 'DELETE',
				} );
			} catch ( error ) {
				dispatch.setLastError( normalizeError( error ) );
				return null;
			}

			await refreshTreeAfterMutation( dispatch );
			return response;
		},

	runSync:
		() =>
		async ( { dispatch } ) => {
			let response;

			try {
				let payload = {};

				response = await driveLoop(
					() =>
						apiFetch( {
							...restArgs( '/sync' ),
							method: 'POST',
							data: payload,
						} ),
					( res ) => !! res.done,
					{
						signature: ( res ) =>
							[
								res.phase,
								res.reconcile_stage || '',
								null == res.cursor ? '' : res.cursor,
								null == res.after_id ? '' : res.after_id,
							].join( '|' ),
						onResponse: ( res ) => {
							payload = {
								phase: res.phase,
								operation_id: res.operation_id,
							};
							if ( res.reconcile_stage ) {
								payload.reconcile_stage = res.reconcile_stage;
							}

							if ( null != res.cursor ) {
								payload.cursor = res.cursor;
							}

							if ( null != res.after_id ) {
								payload.after_id = res.after_id;
							}
						},
						stalledError: () => ( {
							code: 'smc__sync_stalled',
							message: __(
								'Folder sync stalled without advancing and was aborted.',
								'smcstylus-media-manager'
							),
						} ),
						limitError: () => ( {
							code: 'smc__sync_loop_limit',
							message: __(
								'Folder sync exceeded the maximum number of batches and was aborted.',
								'smcstylus-media-manager'
							),
						} ),
					}
				);
			} catch ( error ) {
				dispatch.setLastError( normalizeError( error ) );
				return null;
			}

			await refreshTreeAfterMutation( dispatch );
			if ( response.reconciliation ) {
				dispatch.setReconciliation( {
					...response.reconciliation,
					lastReconciled: response.last_reconciled,
				} );
			}
			return response;
		},

	moveAttachments:
		( attachmentIds, folderId, options = {} ) =>
		async ( { dispatch } ) => {
			const ids = attachmentIds.map( ( id ) => parseInt( id, 10 ) );
			// Single-item moves go through /move (base cap); multi-item ones
			// require the bulk cap and its dedicated /bulk-move route.
			const endpoint =
				ids.length > 1
					? '/attachments/bulk-move'
					: '/attachments/move';
			const data = { attachment_ids: ids, folder_id: folderId };

			if ( undefined !== options.moveTranslations ) {
				data.move_translations = options.moveTranslations;
			}

			let planned;

			try {
				planned = await apiFetch( {
					...restArgs( endpoint ),
					method: 'POST',
					data,
				} );
			} catch ( error ) {
				// Planning refusals (e.g. smc__health_check_failed — its
				// message explains the fix, keep it VERBATIM) surface both
				// globally and on the operation slot the panel renders.
				const normalized = normalizeError( error );
				dispatch.setLastError( normalized );
				dispatch.setActiveOperation( {
					id: null,
					total: ids.length,
					done: true,
					counts: null,
					error: normalized,
					rollback: null,
				} );
				return null;
			}

			dispatch.setActiveOperation( {
				id: planned.operation_id,
				total: planned.total,
				type: planned.type,
				status: planned.status,
				cancellable: !! planned.cancellable,
				processed: 0,
				remaining: planned.total,
				percent: 0,
				eta: null,
				done: false,
				counts: null,
				error: null,
				rollback: null,
			} );

			return dispatch.driveOperation( planned.operation_id );
		},

	driveOperation:
		( operationId ) =>
		async ( { dispatch } ) => {
			let response;
			let previousSignature = null;
			let stagnantPolls = 0;

			try {
				for ( let batch = 0; batch < OPERATION_MAX_BATCHES; batch++ ) {
					const active = select( STORE_NAME ).getActiveOperation();
					if ( active?.id && active.id !== operationId ) {
						return null; // Another operation owns the panel now: this loop must not write into it.
					}
					const cancelling =
						!! active?.cancelRequested ||
						'cancel_requested' === active?.status;
					response = await apiFetch(
						cancelling
							? restArgs( `/operations/${ operationId }/status` )
							: {
							...restArgs( `/operations/${ operationId }/run` ),
							method: 'POST',
							data: {},
						}
					);
					const patch = operationPatch( response );
					const owner = select( STORE_NAME ).getActiveOperation();
					if ( owner?.id && owner.id !== operationId ) {
						return null;
					}
					dispatch.updateActiveOperation( patch );
					if ( patch.done ) {
						break;
					}

					const signature = JSON.stringify( [
						patch.status,
						patch.counts,
						patch.processed,
					] );
					stagnantPolls =
						signature === previousSignature ? stagnantPolls + 1 : 0;
					previousSignature = signature;
						if ( stagnantPolls >= OPERATION_STALL_POLLS ) {
							const type =
								select( STORE_NAME ).getActiveOperation()?.type;
							throw {
								code: 'smc__operation_stalled',
								message:
									'reference_rewrite' === type
										? __(
												'The URL rewrite is still queued in the background. Resume it to continue processing and monitoring.',
												'smcstylus-media-manager'
										  )
										: __(
												'The move operation is still queued in the background. Resume it to continue processing and monitoring.',
												'smcstylus-media-manager'
										  ),
						};
					}
					if ( cancelling || stagnantPolls > 0 ) {
						await waitForNextPoll();
					}
				}
					if ( ! response || ! operationPatch( response ).done ) {
						const type =
							select( STORE_NAME ).getActiveOperation()?.type;
						throw {
							code: 'smc__operation_loop_limit',
							message:
								'reference_rewrite' === type
									? __(
											'The URL rewrite exceeded the monitoring limit and continues in the background.',
											'smcstylus-media-manager'
									  )
									: __(
											'The move operation exceeded the monitoring limit and continues in the background.',
											'smcstylus-media-manager'
									  ),
					};
				}
			} catch ( error ) {
				const normalized = normalizeError( error );
				dispatch.setLastError( normalized );
				dispatch.updateActiveOperation( {
					error: normalized,
				} );
				return null;
			}

			await refreshTreeAfterMutation( dispatch );
			return response;
		},

	adoptOperation:
		( operationId ) =>
		async ( { dispatch } ) => {
			try {
				const detail = await apiFetch(
					restArgs( `/operations/${ operationId }/status` )
				);
				const patch = operationPatch( detail );
				dispatch.setActiveOperation( {
					id: operationId,
					...patch,
					error: null,
					rollback: null,
				} );
				return patch.done
					? detail
					: dispatch.driveOperation( operationId );
			} catch ( error ) {
				dispatch.setLastError( normalizeError( error ) );
				return null;
			}
			},

		resumeOperation:
			( operationId ) =>
			async ( { dispatch } ) => {
				dispatch.setLastError( null );
				dispatch.updateActiveOperation( { error: null } );
				return dispatch.driveOperation( operationId );
			},

		cancelOperation:
		( operationId ) =>
		async ( { dispatch } ) => {
			dispatch.updateActiveOperation( {
				cancelRequested: true,
				cancellable: false,
			} );
			try {
				const response = await apiFetch( {
					...restArgs( `/operations/${ operationId }/cancel` ),
					method: 'POST',
				} );
				dispatch.updateActiveOperation( operationPatch( response ) );
				return response;
			} catch ( error ) {
				const normalized = normalizeError( error );
				dispatch.setLastError( normalized );
				dispatch.updateActiveOperation( {
					cancelRequested: false,
					error: normalized,
				} );
				return null;
			}
		},

	rollbackOperation:
		( operationId ) =>
		async ( { dispatch } ) => {
			let response;

			try {
				response = await apiFetch( {
					...restArgs( `/operations/${ operationId }/rollback` ),
					method: 'POST',
				} );
			} catch ( error ) {
				const normalized = normalizeError( error );
				dispatch.setLastError( normalized );
				dispatch.updateActiveOperation( { error: normalized } );
				return null;
			}

			dispatch.updateActiveOperation( {
				rollback: {
					rolledBack: response.rolled_back,
					failed: response.failed,
				},
			} );

			await refreshTreeAfterMutation( dispatch );
			return response;
		},
};

const selectors = {
	getTree: ( state ) => state.tree,
	getSelectedFolder: ( state ) => state.selectedFolder,
	getTargetFolder: ( state ) => state.targetFolder,
	getLastError: ( state ) => state.lastError,
	getActiveOperation: ( state ) => state.activeOperation,
	getReconciliation: ( state ) => state.reconciliation,
};

const resolvers = {
	getTree:
		() =>
		async ( { dispatch } ) => {
			try {
				await refreshTree( dispatch );
			} catch ( error ) {
				dispatch.setLastError( normalizeError( error ) );
			}
		},
};

export const storeConfig = {
	reducer( state = DEFAULT_STATE, action = {} ) {
		switch ( action.type ) {
			case 'SET_TREE':
				return { ...state, tree: action.tree };
			case 'SET_SELECTED_FOLDER':
				return { ...state, selectedFolder: action.folderId };
			case 'SET_TARGET_FOLDER':
				return { ...state, targetFolder: action.folderId };
			case 'SET_LAST_ERROR':
				return { ...state, lastError: action.error };
			case 'SET_ACTIVE_OPERATION':
				return { ...state, activeOperation: action.operation };
			case 'SET_RECONCILIATION':
				return { ...state, reconciliation: action.reconciliation };
			case 'UPDATE_ACTIVE_OPERATION':
				// A patch without a slot to land on is dropped, not invented:
				// it would fabricate an operation with no id.
				return null === state.activeOperation
					? state
					: {
							...state,
							activeOperation: {
								...state.activeOperation,
								...action.patch,
							},
					  };
			default:
				return state;
		}
	},
	actions,
	selectors,
	resolvers,
};

/**
 * Register the folders store, tolerating repeat calls: multiple entry
 * bundles may load on the same screen and each one registers defensively.
 *
 * @return {void}
 */
export function registerFoldersStore() {
	try {
		if ( select( STORE_NAME ) ) {
			return;
		}

		register( createReduxStore( STORE_NAME, storeConfig ) );
	} catch ( error ) {
		// Another bundle won the registration race; the shared registry
		// already has the store, so there is nothing left to do.
	}
}
