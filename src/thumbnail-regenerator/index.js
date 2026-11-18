/**
 * SMCStylus Media Manager – Thumbnail regeneration screen entry.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

import apiFetch from '@wordpress/api-fetch';
import { createElement, createRoot, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

const CONFIG = window.SMC__ThumbnailRegeneratorConfig || {};
const IDLE = { status: 'idle', total: 0, processed: 0, remaining: 0, generated: 0, skipped: 0, deleted: 0, failed: 0 };

function App() {
	const [ onlyMissing, setOnlyMissing ] = useState( CONFIG.onlyMissing !== false );
	const [ deleteUnregistered, setDeleteUnregistered ] = useState( !! CONFIG.deleteUnregistered );
	const [ queue, setQueue ] = useState( CONFIG.queue || IDLE );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const selectedIds = Array.isArray( CONFIG.initialIds ) ? CONFIG.initialIds : [];

	const refresh = async () => {
		try {
			setQueue( await apiFetch( { url: `${ CONFIG.restBase }/queue` } ) );
		} catch ( requestError ) {
			setError( requestError.message || __( 'Could not read the queue status.', 'smcstylus-media-manager' ) );
		}
	};

	useEffect( () => {
		refresh();
		const timer = window.setInterval( refresh, 2000 );
		return () => window.clearInterval( timer );
	}, [] );

	const start = async () => {
		setBusy( true );
		setError( '' );
		try {
			setQueue( await apiFetch( {
				url: `${ CONFIG.restBase }/queue`,
				method: 'POST',
				data: { ids: selectedIds, only_missing: onlyMissing, delete_unregistered: deleteUnregistered },
			} ) );
		} catch ( requestError ) {
			setError( requestError.message || __( 'Could not start thumbnail regeneration.', 'smcstylus-media-manager' ) );
		} finally {
			setBusy( false );
		}
	};

	const cancel = async () => {
		setBusy( true );
		setError( '' );
		try {
			setQueue( await apiFetch( { url: `${ CONFIG.restBase }/queue`, method: 'DELETE' } ) );
		} catch ( requestError ) {
			setError( requestError.message || __( 'Could not cancel thumbnail regeneration.', 'smcstylus-media-manager' ) );
		} finally {
			setBusy( false );
		}
	};

	const running = queue.status === 'running';
	const hasResult = queue.status !== 'idle';

	return (
		<div className="smc__thumbnail-regenerator">
			<p>{ selectedIds.length ? sprintf( _n( '%d selected image is ready.', '%d selected images are ready.', selectedIds.length, 'smcstylus-media-manager' ), selectedIds.length ) : __( 'Regenerate all supported images in the Media Library.', 'smcstylus-media-manager' ) }</p>
			<label><input type="checkbox" checked={ onlyMissing } disabled={ running || busy } onChange={ ( event ) => setOnlyMissing( event.target.checked ) } /> { __( 'Only missing or changed sizes', 'smcstylus-media-manager' ) }</label>
			<br />
			<label><input type="checkbox" checked={ deleteUnregistered } disabled={ running || busy } onChange={ ( event ) => setDeleteUnregistered( event.target.checked ) } /> { __( 'Delete unregistered metadata sizes', 'smcstylus-media-manager' ) }</label>
			<p>
				{ ! running && <button className="button button-primary" disabled={ busy } onClick={ start }>{ selectedIds.length ? __( 'Start regeneration', 'smcstylus-media-manager' ) : __( 'Regenerate all images', 'smcstylus-media-manager' ) }</button> }
				{ running && <button className="button" disabled={ busy } onClick={ cancel }>{ __( 'Cancel', 'smcstylus-media-manager' ) }</button> }
			</p>
			{ error && <div className="notice notice-error inline"><p>{ error }</p></div> }
			{ hasResult && <progress value={ queue.processed } max={ Math.max( 1, queue.total ) } /> }
			{ hasResult && <p>{ sprintf( __( '%1$d of %2$d processed; %3$d generated, %4$d skipped, %5$d deleted, %6$d failed. Status: %7$s.', 'smcstylus-media-manager' ), queue.processed, queue.total, queue.generated, queue.skipped, queue.deleted, queue.failed, queue.status ) }</p> }
		</div>
	);
}

const root = document.getElementById( 'smc__thumbnail-regenerator-root' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
