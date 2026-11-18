/**
 * SMCStylus Media Manager – Folder controls rendered inside the media modal toolbar.
 *
 * Two selects:
 *  - "Filter by folder": one-way INTO the Backbone attachments collection —
 *    on change we write `collection.props.set( QUERY_VAR, id )` and Backbone
 *    refetches through ajax_query_attachments_args; we never listen to the
 *    collection, so the select keeps its own local value state. "All
 *    folders" unsets the prop (server: unset = no folder restriction).
 *  - "Upload to folder": dispatches setTargetFolder into the shared store,
 *    where the wp.Uploader BeforeUpload wiring (plupload multipart param)
 *    and the editor apiFetch middleware (REST header) read it back.
 *
 * The tree arrives via the store's getTree resolver, which fires on first
 * useSelect access — i.e. when the modal actually opens.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { createElement, Fragment, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { folderFilterValue } from '../shared/folderFilterValue';
import { STORE_NAME } from '../store';
import { flattenTree } from './flattenTree';

const CONFIG = window.SMC__MediaManagerConfig || {};
const QUERY_VAR = CONFIG.queryVar || 'smc__media_manager_folder';

export default function FolderFilter( { collection } ) {
	const { tree, targetFolder } = useSelect(
		( select ) => ( {
			tree: select( STORE_NAME ).getTree(),
			targetFolder: select( STORE_NAME ).getTargetFolder(),
		} ),
		[]
	);
	const { setTargetFolder } = useDispatch( STORE_NAME );

	// Local, one-way select state seeded from the collection (a reopened
	// browser view may already carry a filter from a previous interaction).
	const [ filterValue, setFilterValue ] = useState( () => {
		const current = collection?.props?.get?.( QUERY_VAR );
		return undefined === current || null === current
			? ''
			: String( current );
	} );

	const options = flattenTree( tree );
	// Upload targets exclude Root: targeting Root (id 0) no-ops the
	// upload_dir router — identical to no target at all — so it would be a
	// duplicate of the "default location" option (where the usual yyyy/mm
	// rules apply).
	const targetOptions = options.filter( ( option ) => 0 !== option.id );

	const onFilterChange = ( event ) => {
		const { value } = event.target;
		setFilterValue( value );

		const props = collection?.props;
		if ( ! props ) {
			return;
		}
		if ( '' === value ) {
			props.unset( QUERY_VAR );
		} else {
			props.set( QUERY_VAR, value );
		}
	};

	const onTargetChange = ( event ) => {
		const { value } = event.target;
		setTargetFolder( '' === value ? null : Number( value ) );
	};

	const targetValue =
		null === targetFolder || undefined === targetFolder
			? ''
			: String( targetFolder );

	return (
		<>
			<select
				className="smc__media-manager__modal-filter-select"
				value={ filterValue }
				onChange={ onFilterChange }
				aria-label={ __(
					'Filter by media folder',
					'smcstylus-media-manager'
				) }
			>
				<option value="">
					{ __( 'All folders', 'smcstylus-media-manager' ) }
				</option>
				{ options.map( ( option ) => (
					// Shared picker semantics (folderFilterValue): Root is
					// exact ('0'), branch folders are subtree-inclusive so
					// selecting one surfaces the files in its subfolders.
					<option
						key={ option.id }
						value={ folderFilterValue( option.id ) }
					>
						{ option.label }
					</option>
				) ) }
			</select>
			<select
				className="smc__media-manager__modal-target-select"
				value={ targetValue }
				onChange={ onTargetChange }
				aria-label={ __(
					'Upload to folder',
					'smcstylus-media-manager'
				) }
			>
				<option value="">
					{ __(
						'Upload to: default location',
						'smcstylus-media-manager'
					) }
				</option>
				{ targetOptions.map( ( option ) => (
					<option key={ option.id } value={ String( option.id ) }>
						{ option.label }
					</option>
				) ) }
			</select>
		</>
	);
}
