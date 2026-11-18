/**
 * SMCStylus Media Manager – Media library sidebar app.
 *
 * Owns the store wiring (useSelect/useDispatch) and the browser-side filter
 * integration: grid mode drives the Backbone collection props, list mode
 * navigates with the folder query var. Rendering the tree itself is
 * delegated to the presentational FolderTree component.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { addQueryArgs, getQueryArg, removeQueryArgs } from '@wordpress/url';

import { folderFilterValue } from '../shared/folderFilterValue';
import { STORE_NAME } from '../store';
import { applyGridFilterWithRetry } from './applyGridFilterWithRetry';
import FolderTree from './FolderTree';
import {
	OPERATION_QUERY_VAR,
	operationToAdopt,
} from './operationToAdopt';
import OperationsPanel from './OperationsPanel';
import { SMC__ATTACHMENT_IDS_MIME } from './parseDropPayload';

const CONFIG = window.SMC__MediaManagerConfig || {};
const QUERY_VAR = CONFIG.queryVar || 'smc__media_manager_folder';
const CAPS = CONFIG.caps || {};

/**
 * Grid vs list detection. The `.media-frame` element only exists once
 * wp.media has booted, which happens AFTER this bundle runs on a fresh
 * load — so also check for `#wp-media-grid`, the server-printed grid
 * container that is present from the first paint.
 *
 * @return {boolean} Whether the media grid is active.
 */
function isGridMode() {
	return !! (
		document.getElementById( 'wp-media-grid' ) ||
		document.querySelector( '.media-frame' )
	);
}

/**
 * Grid mode: push the folder filter into the live attachments collection.
 * Every link in the chain is optional — if any is absent (frame not booted
 * yet, different content view), report failure and let the caller decide;
 * the URL param still carries the filter for the next full load.
 *
 * @param {number} folderId Folder id (-1 clears the filter server-side).
 * @return {boolean} Whether the filter reached the collection props.
 */
function applyGridFilter( folderId ) {
	try {
		const props = window.wp?.media?.frame?.content?.get()?.collection
			?.props;
		if ( ! props ) {
			return false;
		}
		props.set(
			QUERY_VAR,
			-1 === folderId ? String( folderId ) : folderFilterValue( folderId )
		);
		return true;
	} catch ( error ) {
		// Filtering is a convenience, never a hard failure.
		return false;
	}
}

/**
 * Ids to carry for a drag starting on the given attachment element.
 *
 * Selection-aware: when the grid is in select mode AND the dragged item is
 * part of the current wp.media selection, the whole selection moves; a drag
 * on an unselected item moves just that item. Every wp.media access is
 * optional — the chain differs across WP versions and boot states.
 *
 * @param {Element} attachmentEl The `.attachment[data-id]` element.
 * @return {number[]} Attachment ids for the drag payload.
 */
function dragPayloadIds( attachmentEl ) {
	const draggedId = parseInt(
		attachmentEl.getAttribute( 'data-id' ),
		10
	);
	if ( ! Number.isInteger( draggedId ) || draggedId <= 0 ) {
		return [];
	}
	try {
		const selection = window.wp?.media?.frame
			?.state?.()
			?.get?.( 'selection' );
		if ( selection && selection.get( draggedId ) ) {
			const ids = selection.models
				.map( ( model ) => parseInt( model.get( 'id' ), 10 ) )
				.filter( ( id ) => Number.isInteger( id ) && id > 0 );
			if ( ids.includes( draggedId ) ) {
				return ids;
			}
		}
	} catch ( error ) {
		// Selection introspection is a convenience; fall through to single.
	}
	return [ draggedId ];
}

/**
 * Build the current URL with the folder param applied (or removed for -1).
 *
 * @param {number} folderId Selected folder id.
 * @return {string} Updated URL.
 */
function urlWithSelection( folderId ) {
	return -1 === folderId
		? removeQueryArgs( window.location.href, QUERY_VAR )
		: addQueryArgs( window.location.href, {
				[ QUERY_VAR ]: folderFilterValue( folderId ),
		  } );
}

export default function App() {
	const { tree, selectedFolder, lastError, reconciliation } = useSelect(
		( select ) => ( {
			tree: select( STORE_NAME ).getTree(),
			selectedFolder: select( STORE_NAME ).getSelectedFolder(),
			lastError: select( STORE_NAME ).getLastError(),
			reconciliation: select( STORE_NAME ).getReconciliation(),
		} ),
		[]
	);
	const {
		setSelectedFolder,
		setLastError,
		createFolder,
		renameFolder,
		deleteFolder,
		runSync,
		moveAttachments,
		adoptOperation,
	} = useDispatch( STORE_NAME );

	const [ expandedIds, setExpandedIds ] = useState( [ 0 ] );
	// Busy state is keyed on the awaited thunk (per the store contract), so
	// concurrent mutations are rejected and the Sync button can report state.
	const [ busy, setBusy ] = useState( null );
	// Cancel handle for the mount-time grid-filter retry loop: a manual
	// selection must kill any pending retry, or a late retry success would
	// stomp the user's newer choice with the stale URL filter.
	const retryCancelRef = useRef( null );

	// The list-table bulk action redirects with its queued operation id.
	// Adopt it once, then remove the transient arg from the address bar.
	useEffect( () => {
		const candidate = operationToAdopt(
			window.location.href,
			CONFIG.activeOperationId
		);
		if ( ! candidate ) {
			return;
		}
		if ( candidate.fromQuery ) {
			window.history.replaceState(
				null,
				'',
				removeQueryArgs( window.location.href, OPERATION_QUERY_VAR )
			);
		}
		adoptOperation( candidate.id );
	}, [ adoptOperation ] );

	// Adopt a filter already present in the URL (list-mode navigation and
	// grid-mode reloads land here with the param set).
	useEffect( () => {
		const raw = getQueryArg( window.location.href, QUERY_VAR );
		if ( undefined === raw ) {
			return;
		}
		const parsed = parseInt( String( raw ), 10 );
		if ( isNaN( parsed ) || parsed < 0 ) {
			return;
		}
		setSelectedFolder( parsed );
		// List mode is already filtered server-side (pre_get_posts). Grid
		// mode is NOT: its initial query-attachments request carries no
		// folder param, so re-apply the filter to the live collection.
		// wp.media.frame boots asynchronously after this bundle, so retry
		// until it is reachable (~5s); if it never is, clear the visual
		// selection so the sidebar never claims a filter that is not
		// actually applied. The cleanup cancels pending retries on unmount.
		if ( ! isGridMode() ) {
			return;
		}
		const cancel = applyGridFilterWithRetry(
			() => applyGridFilter( parsed ),
			{
				tries: 25,
				interval: 200,
				onGiveUp: () => setSelectedFolder( -1 ),
			}
		);
		retryCancelRef.current = cancel;
		return () => {
			cancel();
			if ( retryCancelRef.current === cancel ) {
				retryCancelRef.current = null;
			}
		};
	}, [ setSelectedFolder ] );

	// Grid DnD source wiring (cap-gated): the grid re-renders attachments
	// constantly, so both hooks are DELEGATED on a stable ancestor —
	// `mouseover` lazily flips `draggable` on (the grid never sets it), and
	// `dragstart` stamps the ids payload into the DataTransfer.
	useEffect( () => {
		if ( ! CAPS.move || ! isGridMode() ) {
			return;
		}
		const container =
			document.getElementById( 'wp-media-grid' ) || document;

		const handleMouseOver = ( event ) => {
			const attachment =
				event.target &&
				event.target.closest &&
				event.target.closest( '.attachment[data-id]' );
			if ( attachment && ! attachment.draggable ) {
				attachment.draggable = true;
			}
		};

		const handleDragStart = ( event ) => {
			const attachment =
				event.target &&
				event.target.closest &&
				event.target.closest( '.attachment[data-id]' );
			if ( ! attachment || ! event.dataTransfer ) {
				return;
			}
			const ids = dragPayloadIds( attachment );
			if ( ! ids.length ) {
				return;
			}
			event.dataTransfer.setData(
				SMC__ATTACHMENT_IDS_MIME,
				JSON.stringify( ids )
			);
			event.dataTransfer.effectAllowed = 'move';
		};

		container.addEventListener( 'mouseover', handleMouseOver );
		container.addEventListener( 'dragstart', handleDragStart );
		return () => {
			container.removeEventListener( 'mouseover', handleMouseOver );
			container.removeEventListener( 'dragstart', handleDragStart );
		};
	}, [] );

	const handleSelect = ( folderId ) => {
		// A manual pick supersedes any pending mount-time retry.
		if ( retryCancelRef.current ) {
			retryCancelRef.current();
			retryCancelRef.current = null;
		}
		setSelectedFolder( folderId );
		if ( isGridMode() ) {
			applyGridFilter( folderId );
			// Always reflect the selection in the URL so reloads keep it.
			window.history.replaceState( null, '', urlWithSelection( folderId ) );
		} else {
			window.location = urlWithSelection( folderId );
		}
	};

	const handleToggle = ( folderId ) => {
		setExpandedIds( ( ids ) =>
			ids.includes( folderId )
				? ids.filter( ( id ) => id !== folderId )
				: [ ...ids, folderId ]
		);
	};

	const withBusy = async ( key, thunk ) => {
		if ( busy ) {
			return null;
		}
		setBusy( key );
		try {
			return await thunk();
		} finally {
			setBusy( null );
		}
	};

	const handleCreate = ( parentId, name ) =>
		withBusy( `create:${ parentId }`, async () => {
			const folder = await createFolder( parentId, name );
			if ( folder ) {
				setExpandedIds( ( ids ) =>
					ids.includes( parentId ) ? ids : [ ...ids, parentId ]
				);
			}
			return folder;
		} );

	const handleRename = ( folderId, name ) =>
		withBusy( `rename:${ folderId }`, () => renameFolder( folderId, name ) );

	const handleDelete = ( folderId ) =>
		withBusy( `delete:${ folderId }`, async () => {
			const result = await deleteFolder( folderId );
			if ( result && folderId === selectedFolder ) {
				handleSelect( -1 ); // Also clears the list/grid filter, not only the sidebar highlight.
			}
			return result;
		} );

	const handleSync = () => withBusy( 'sync', () => runSync() );
	const syncDescription = __(
		'Scans uploads, refreshes folder assignments, and reports missing or unregistered files. Media files are not moved or deleted.',
		'smcstylus-media-manager'
	);

	const handleDropAttachments = ( ids, folderId ) =>
		withBusy( `move:${ folderId }`, () => moveAttachments( ids, folderId ) );

	return (
		<div className="smc__media-manager__panel">
			<div className="smc__media-manager__header">
				<h2 className="smc__media-manager__title">
					{ __( 'Folders', 'smcstylus-media-manager' ) }
				</h2>
				{ !! CAPS.manage && (
					<div className="smc__media-manager__header-actions">
						<button
							type="button"
							className="button button-small smc__media-manager__sync"
							onClick={ handleSync }
							disabled={ !! busy }
							title={ syncDescription }
						>
							<span
								className="dashicons dashicons-update"
								aria-hidden="true"
							/>
							<span>
								{ 'sync' === busy
									? __(
											'Scanning…',
											'smcstylus-media-manager'
									  )
									: __(
											'Scan library',
											'smcstylus-media-manager'
									  ) }
							</span>
						</button>
						<span
							className="smc__media-manager__sync-help"
							tabIndex="0"
							aria-label={ syncDescription }
						>
							<span
								className="dashicons dashicons-editor-help"
								aria-hidden="true"
							/>
							<span
								className="smc__media-manager__sync-tooltip"
								role="tooltip"
							>
								{ syncDescription }
							</span>
						</span>
					</div>
				) }
			</div>
			{ !! lastError && (
				<div className="smc__media-manager__error" role="alert">
					<span>{ lastError.message }</span>
					<button
						type="button"
						className="smc__media-manager__error-dismiss"
						onClick={ () => setLastError( null ) }
						aria-label={ __( 'Dismiss error', 'smcstylus-media-manager' ) }
					>
						<span className="dashicons dashicons-no-alt" />
					</button>
				</div>
			) }
			{ !! reconciliation && (
				<div className="smc__media-manager__reconciliation" role="status">
					<p>
						{ sprintf(
							/* translators: 1: missing file count, 2: unregistered file count. */
							__(
								'Reconciliation: %1$d missing, %2$d unregistered.',
								'smcstylus-media-manager'
							),
							reconciliation.missing_files || 0,
							reconciliation.unregistered_files || 0
						) }
					</p>
					<p className="smc__media-manager__reconciliation-meta">
						{ 'running' === reconciliation.cronStatus
							? __(
									'Nightly reconciliation is running.',
									'smcstylus-media-manager'
							  )
							: 'failed' === reconciliation.cronStatus
							? __(
									'The last nightly reconciliation failed.',
									'smcstylus-media-manager'
							  )
							: reconciliation.lastReconciled
							? sprintf(
									/* translators: %s: UTC reconciliation timestamp. */
									__(
										'Last reconciled: %s UTC',
										'smcstylus-media-manager'
									),
									reconciliation.lastReconciled
							  )
							: __(
									'No reconciliation has completed yet.',
									'smcstylus-media-manager'
							  ) }
					</p>
					{ !! reconciliation.downloadUrl && (
						<a
							className="smc__media-manager__reconciliation-download"
							href={ reconciliation.downloadUrl }
						>
							<span
								className="dashicons dashicons-download"
								aria-hidden="true"
							/>
							{ __( 'Download CSV', 'smcstylus-media-manager' ) }
						</a>
					) }
				</div>
			) }
			<ul className="smc__media-manager__tree">
				<li className="smc__media-manager__node">
					<div
						className={
							'smc__media-manager__row' +
							( -1 === selectedFolder ? ' is-selected' : '' )
						}
					>
						<span
							className="smc__media-manager__expander is-leaf"
							aria-hidden="true"
						/>
						<button
							type="button"
							className="smc__media-manager__name"
							onClick={ () => handleSelect( -1 ) }
							aria-current={
								-1 === selectedFolder ? 'true' : undefined
							}
						>
							{ __( 'All folders', 'smcstylus-media-manager' ) }
						</button>
					</div>
				</li>
				{ !! tree && (
					<FolderTree
						node={ tree }
						selectedId={ selectedFolder }
						onSelect={ handleSelect }
						onCreate={ CAPS.create ? handleCreate : undefined }
						onRename={ CAPS.rename ? handleRename : undefined }
						onDelete={ CAPS.delete ? handleDelete : undefined }
						onDropAttachments={
							CAPS.move ? handleDropAttachments : undefined
						}
						expandedIds={ expandedIds }
						onToggle={ handleToggle }
						busy={ busy }
					/>
				) }
			</ul>
			{ ! tree && (
				<p className="smc__media-manager__loading">
					{ __( 'Loading folders…', 'smcstylus-media-manager' ) }
				</p>
			) }
			<OperationsPanel />
		</div>
	);
}
