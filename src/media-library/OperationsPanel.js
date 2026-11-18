/**
 * SMCStylus Media Manager – Move-operation status panel, mounted under the folder tree.
 *
 * Renders the store's `activeOperation` slot: progress while the run loop
 * drives batches, a per-status summary once done, the error line (incl.
 * the VERBATIM health-check message — it explains the fix), and the
 * Rollback button. Rollback is gated on caps.rollback AND on the operation
 * having completed rows to reverse; its busy state is local component
 * state keyed on the awaited thunk, never isResolving.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { createElement, Fragment, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { STORE_NAME } from '../store';

const CAPS = ( window.SMC__MediaManagerConfig || {} ).caps || {};

/**
 * Human labels for the journal statuses worth summarizing at done.
 * In-flight engine states (claimed/copied/…) collapse to nothing here:
 * a done operation only ever holds terminal rows.
 */
export default function OperationsPanel() {
	const operation = useSelect(
		( select ) => select( STORE_NAME ).getActiveOperation(),
		[]
	);
	const {
		cancelOperation,
		resumeOperation,
		rollbackOperation,
		setActiveOperation,
	} =
		useDispatch( STORE_NAME );
	const [ rollingBack, setRollingBack ] = useState( false );
	const [ resuming, setResuming ] = useState( false );

	if ( ! operation ) {
		return null;
	}

	const counts = operation.counts || {};
	const finished = ( counts.completed || 0 ) + ( counts.failed || 0 );
	const total = operation.total || 0;
	const processed =
		undefined === operation.processed ? finished : operation.processed;
	const percent =
		undefined === operation.percent
			? total > 0
				? Math.floor( ( processed / total ) * 100 )
				: 0
			: operation.percent;
	const driving = ! operation.done && ! operation.error;
	const isRewrite = 'reference_rewrite' === operation.type;
	const cancelling =
		!! operation.cancelRequested ||
		'cancel_requested' === operation.status;
	const canCancel =
		! operation.done && operation.cancellable && ! cancelling;
	const canResume =
		!! operation.id &&
		! operation.done &&
		!! operation.error &&
		! cancelling;
	const canRollback =
		!! CAPS.rollback &&
		operation.done &&
		! operation.rollback &&
		!! operation.id &&
		( counts.completed || 0 ) > 0;

	const handleRollback = async () => {
		if ( rollingBack ) {
			return;
		}
		setRollingBack( true );
		try {
			await rollbackOperation( operation.id );
		} finally {
			setRollingBack( false );
		}
	};

	const handleCancel = () => {
		if ( operation.id && operation.cancellable && ! cancelling ) {
			cancelOperation( operation.id );
		}
	};

	const handleResume = async () => {
		if ( resuming || ! canResume ) {
			return;
		}
		setResuming( true );
		try {
			await resumeOperation( operation.id );
		} finally {
			setResuming( false );
		}
	};

	const statusLabels = {
		completed: isRewrite
			? __( 'rewritten', 'smcstylus-media-manager' )
			: __( 'moved', 'smcstylus-media-manager' ),
		failed: __( 'failed', 'smcstylus-media-manager' ),
		rolled_back: __( 'rolled back', 'smcstylus-media-manager' ),
		skipped: __( 'skipped', 'smcstylus-media-manager' ),
	};
	const summary = Object.keys( statusLabels )
		.filter( ( status ) => ( counts[ status ] || 0 ) > 0 )
		.map( ( status ) => `${ counts[ status ] } ${ statusLabels[ status ] }` )
		.join( ', ' );

	return (
		<div className="smc__media-manager__operations" role="status">
			<div className="smc__media-manager__operations-header">
				<span className="smc__media-manager__operations-title">
					{ isRewrite
						? __( 'URL rewrite', 'smcstylus-media-manager' )
						: __( 'Move operation', 'smcstylus-media-manager' ) }
				</span>
				{ ! driving && ! rollingBack && (
					<button
						type="button"
						className="smc__media-manager__error-dismiss"
						onClick={ () => setActiveOperation( null ) }
						aria-label={ __(
							'Dismiss operation status',
							'smcstylus-media-manager'
						) }
					>
						<span className="dashicons dashicons-no-alt" />
					</button>
				) }
			</div>
			{ driving && (
				<>
					<p className="smc__media-manager__operations-progress">
						<span className="spinner is-active" />
						{ cancelling
							? __( 'Cancelling safely…', 'smcstylus-media-manager' )
							: isRewrite && 'planning' === operation.phase
							? sprintf(
									/* translators: 1: planned references, 2: total references. */
									__(
										'Planning references… %1$d / %2$d',
										'smcstylus-media-manager'
									),
									processed,
									total
							  )
							: isRewrite
							? sprintf(
									/* translators: 1: rewritten references, 2: total references. */
									__(
										'Rewriting… %1$d / %2$d',
										'smcstylus-media-manager'
									),
									processed,
									total
							  )
							: sprintf(
									/* translators: 1: processed items, 2: total items. */
									__(
										'Moving… %1$d / %2$d',
										'smcstylus-media-manager'
									),
									processed,
									total
							  ) }
					</p>
					<div
						className="smc__media-manager__operations-meter"
						aria-label={ sprintf(
							/* translators: %d: progress percentage. */
							__( '%d%% complete', 'smcstylus-media-manager' ),
							percent
						) }
					>
						<span style={ { width: `${ percent }%` } } />
					</div>
					<p className="smc__media-manager__operations-meta">
						{ `${ percent }%` }
						{ null != operation.eta &&
							` · ${ sprintf(
								/* translators: %d: estimated seconds remaining. */
								__( 'about %d seconds left', 'smcstylus-media-manager' ),
								operation.eta
							) }` }
					</p>
				</>
			) }
			{ ! driving && ! operation.error && (
				<p className="smc__media-manager__operations-summary">
					{ summary ||
						( isRewrite
							? __( 'Nothing to rewrite.', 'smcstylus-media-manager' )
							: __( 'Nothing to move.', 'smcstylus-media-manager' ) ) }
				</p>
			) }
			{ !! operation.error && (
				<p className="smc__media-manager__operations-error" role="alert">
					{ operation.error.message }
				</p>
			) }
			{ !! operation.rollback && (
				<p className="smc__media-manager__operations-summary">
					{ sprintf(
						/* translators: 1: rolled back items, 2: failed items. */
						__(
							'Rollback: %1$d rolled back, %2$d failed.',
							'smcstylus-media-manager'
						),
						operation.rollback.rolledBack,
						operation.rollback.failed
					) }
				</p>
			) }
			{ ( canCancel || canResume || canRollback ) && (
				<div className="smc__media-manager__operations-actions">
					{ canCancel && (
						<button
							type="button"
							className="button button-small"
							onClick={ handleCancel }
							disabled={ cancelling }
						>
							{ __( 'Cancel', 'smcstylus-media-manager' ) }
						</button>
					) }
					{ canResume && (
						<button
							type="button"
							className="button button-small"
							onClick={ handleResume }
							disabled={ resuming }
						>
							{ resuming
								? __( 'Resuming…', 'smcstylus-media-manager' )
								: __( 'Resume', 'smcstylus-media-manager' ) }
						</button>
					) }
					{ canRollback && (
						<button
							type="button"
							className="button button-small"
							onClick={ handleRollback }
							disabled={ rollingBack }
						>
							{ rollingBack
								? __( 'Rolling back…', 'smcstylus-media-manager' )
								: __( 'Rollback', 'smcstylus-media-manager' ) }
						</button>
					) }
				</div>
			) }
		</div>
	);
}
