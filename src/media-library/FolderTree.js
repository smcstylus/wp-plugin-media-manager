/**
 * SMCStylus Media Manager – Presentational, recursive folder tree node.
 *
 * All data and behavior arrive as props; the only local state is the
 * ephemeral inline create/rename form. Cap gating is expressed by the
 * PRESENCE of the onCreate/onRename/onDelete callbacks: an absent callback
 * hides its button. Rename/delete are additionally offered only for empty
 * folders (count === 0, no children) that are not Root — mirroring the
 * server-side v0.5 rule, which stays authoritative. `busy` (the owner's
 * in-flight thunk key) disables every mutation control while an operation
 * runs, so nothing is silently swallowed by the owner's re-entrancy guard.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */
import { createElement, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import {
	SMC__ATTACHMENT_IDS_MIME,
	parseDropPayload,
} from './parseDropPayload';

/**
 * Whether a drag carries our attachment-ids payload. During dragover the
 * payload itself is sealed by the browser; only the type list is readable.
 *
 * @param {DragEvent} event Drag event.
 * @return {boolean} Whether this is an attachment drag.
 */
function isAttachmentDrag( event ) {
	const types = event.dataTransfer && event.dataTransfer.types;
	return !! types && Array.from( types ).includes( SMC__ATTACHMENT_IDS_MIME );
}

export default function FolderTree( {
	node,
	selectedId,
	onSelect,
	onCreate,
	onRename,
	onDelete,
	onDropAttachments,
	expandedIds,
	onToggle,
	busy,
} ) {
	const [ form, setForm ] = useState( null ); // null | 'create' | 'rename'
	const [ value, setValue ] = useState( '' );
	const [ isDropTarget, setIsDropTarget ] = useState( false );

	const hasChildren = !! node.children && node.children.length > 0;
	const isExpanded = expandedIds.includes( node.id );
	const isSelected = selectedId === node.id;
	const isRoot = 0 === node.id;
	const isEmpty = 0 === node.count && ! hasChildren;
	const canRename = !! onRename && isEmpty && ! isRoot;
	const canDelete = !! onDelete && isEmpty && ! isRoot;
	// Badge == what a click filters to: Root filters EXACT ('0'), so its
	// badge is the DIRECT count; normal folders filter subtree-inclusively
	// ('N:recursive'), so their badges stay total_count.
	const badgeCount = isRoot ? node.count : node.total_count;
	const badgeTitle = isRoot
		? __(
				'Attachments directly in the uploads root',
				'smcstylus-media-manager'
		  )
		: __(
				'Attachments in this folder and its subfolders',
				'smcstylus-media-manager'
		  );

	const openForm = ( type ) => {
		setForm( type );
		setValue( 'rename' === type ? node.name : '' );
	};

	const closeForm = () => {
		setForm( null );
		setValue( '' );
	};

	const submitForm = async ( event ) => {
		event.preventDefault();
		const name = value.trim();
		if ( ! name ) {
			return;
		}
		const result = await Promise.resolve(
			'create' === form
				? onCreate( node.id, name )
				: onRename( node.id, name )
		);
		// Keep the form (and the typed name) open on failure; the error
		// surfaces through the store's lastError.
		if ( result ) {
			closeForm();
		}
	};

	// Drop-target wiring exists only when the owner passes the callback
	// (cap-gated, like the mutation buttons). Every real folder row — Root
	// (id 0) included — accepts drops; the "All folders" (-1) pseudo-row
	// lives outside this component and never gets these handlers.
	const dropHandlers = onDropAttachments
		? {
				onDragOver: ( event ) => {
					if ( ! isAttachmentDrag( event ) ) {
						return;
					}
					event.preventDefault();
					event.dataTransfer.dropEffect = 'move';
					setIsDropTarget( true );
				},
				onDragLeave: () => setIsDropTarget( false ),
				onDrop: ( event ) => {
					event.preventDefault();
					setIsDropTarget( false );
					const ids = parseDropPayload( event.dataTransfer );
					if ( ids.length ) {
						onDropAttachments( ids, node.id );
					}
				},
		  }
		: {};

	const handleDelete = () => {
		const confirmed = window.confirm(
			sprintf(
				/* translators: %s: folder name. */
				__(
					'Delete the empty folder "%s"?',
					'smcstylus-media-manager'
				),
				node.name
			)
		);
		if ( confirmed ) {
			onDelete( node.id );
		}
	};

	return (
		<li className="smc__media-manager__node">
			<div
				className={
					'smc__media-manager__row' +
					( isSelected ? ' is-selected' : '' ) +
					( isDropTarget
						? ' smc__media-manager__folder-item--drop'
						: '' )
				}
				{ ...dropHandlers }
			>
				{ hasChildren ? (
					<button
						type="button"
						className="smc__media-manager__expander"
						onClick={ () => onToggle( node.id ) }
						aria-expanded={ isExpanded }
						aria-label={
							isExpanded
								? __( 'Collapse', 'smcstylus-media-manager' )
								: __( 'Expand', 'smcstylus-media-manager' )
						}
					>
						<span
							className={
								'dashicons ' +
								( isExpanded
									? 'dashicons-arrow-down-alt2'
									: 'dashicons-arrow-right-alt2' )
							}
						/>
					</button>
				) : (
					<span
						className="smc__media-manager__expander is-leaf"
						aria-hidden="true"
					/>
				) }
				<button
					type="button"
					className="smc__media-manager__name"
					onClick={ () => onSelect( node.id ) }
					aria-current={ isSelected ? 'true' : undefined }
				>
					{ node.name }
				</button>
				<span
					className="smc__media-manager__count"
					title={ badgeTitle }
				>
					{ badgeCount }
				</span>
				<span className="smc__media-manager__actions">
					{ !! onCreate && (
						<button
							type="button"
							className="smc__media-manager__action"
							onClick={ () => openForm( 'create' ) }
							disabled={ !! busy }
							aria-label={ __(
								'New subfolder',
								'smcstylus-media-manager'
							) }
						>
							<span className="dashicons dashicons-plus-alt2" />
						</button>
					) }
					{ canRename && (
						<button
							type="button"
							className="smc__media-manager__action"
							onClick={ () => openForm( 'rename' ) }
							disabled={ !! busy }
							aria-label={ __(
								'Rename folder',
								'smcstylus-media-manager'
							) }
						>
							<span className="dashicons dashicons-edit" />
						</button>
					) }
					{ canDelete && (
						<button
							type="button"
							className="smc__media-manager__action"
							onClick={ handleDelete }
							disabled={ !! busy }
							aria-label={ __(
								'Delete folder',
								'smcstylus-media-manager'
							) }
						>
							<span className="dashicons dashicons-trash" />
						</button>
					) }
				</span>
			</div>
			{ !! form && (
				<form
					className="smc__media-manager__form"
					onSubmit={ submitForm }
				>
					<input
						type="text"
						className="smc__media-manager__form-input"
						value={ value }
						onChange={ ( event ) => setValue( event.target.value ) }
						placeholder={ __(
							'Folder name',
							'smcstylus-media-manager'
						) }
						// eslint-disable-next-line jsx-a11y/no-autofocus
						autoFocus
					/>
					<button
						type="submit"
						className="button button-small"
						disabled={ !! busy }
					>
						{ 'create' === form
							? __( 'Create', 'smcstylus-media-manager' )
							: __( 'Rename', 'smcstylus-media-manager' ) }
					</button>
					<button
						type="button"
						className="button button-small"
						onClick={ closeForm }
					>
						{ __( 'Cancel', 'smcstylus-media-manager' ) }
					</button>
				</form>
			) }
			{ hasChildren && isExpanded && (
				<ul className="smc__media-manager__children">
					{ node.children.map( ( child ) => (
						<FolderTree
							key={ child.id }
							node={ child }
							selectedId={ selectedId }
							onSelect={ onSelect }
							onCreate={ onCreate }
							onRename={ onRename }
							onDelete={ onDelete }
							onDropAttachments={ onDropAttachments }
							expandedIds={ expandedIds }
							onToggle={ onToggle }
							busy={ busy }
						/>
					) ) }
				</ul>
			) }
		</li>
	);
}
