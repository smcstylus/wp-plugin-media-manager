<?php
/**
 * SMCStylus Media Manager – Manages the SMCStylus Media Manager folder index.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\CLI;

defined( 'ABSPATH' ) || exit;

use SMC__Media_Manager\Database\SMC__Folders_Table;
use SMC__Media_Manager\Database\SMC__Schema;
use SMC__Media_Manager\Folders\SMC__Folder_Sync;
use SMC__Media_Manager\Operations\SMC__Batch_Runner;
use SMC__Media_Manager\Operations\SMC__Move_Engine;
use SMC__Media_Manager\Operations\SMC__Operation_Report;
use SMC__Media_Manager\Operations\SMC__Rollback_Engine;
use SMC__Media_Manager\Rewrite\SMC__Reference_Locator;
use SMC__Media_Manager\Rewrite\SMC__Reference_Rewriter;
use SMC__Media_Manager\Security\SMC__Csv_Safe;
use SMC__Media_Manager\Media\SMC__Thumbnail_Queue;
use SMC__Media_Manager\Media\SMC__Orphan_Registrar;

/**
 * Manages the SMCStylus Media Manager folder index.
 *
 * Thin wrappers over the already-tested sync services — no business logic
 * lives here. Dependencies are injected by SMC__Plugin::boot() so the CLI
 * shares the exact service instances (and hook wiring) the runtime uses;
 * the items export reads via the global $wpdb because the join against
 * postmeta is a read-only reporting query that belongs to no gateway.
 *
 * Output-path policy: `--output` is fopen()'d as given and any failure is a
 * clean WP_CLI::error. No path allowlisting — WP-CLI runs as the server
 * admin, who can already write anywhere the PHP user can; restricting the
 * destination would add friction without adding safety.
 */
final class SMC__Commands {

	public function __construct(
		private SMC__Folder_Sync $sync,
		private SMC__Folders_Table $folders_table,
		private ?SMC__Reference_Locator $reference_locator = null,
		private ?SMC__Reference_Rewriter $reference_rewriter = null,
		private ?SMC__Batch_Runner $batch_runner = null,
		private ?SMC__Move_Engine $move_engine = null,
		private ?SMC__Rollback_Engine $rollback_engine = null,
		private ?SMC__Operation_Report $operation_report = null,
		private ?SMC__Thumbnail_Queue $thumbnail_queue = null,
		private ?SMC__Orphan_Registrar $orphan_registrar = null
	) {
	}

	/**
	 * Runs the full library sync: directory discovery, attachment indexing, missing-folder marking.
	 *
	 * Reads the physical uploads tree and writes ONLY the plugin's own index
	 * tables — no media file is ever created, moved, or deleted.
	 *
	 * ## EXAMPLES
	 *
	 *     wp smcstylus-media-manager sync
	 *
	 * @subcommand sync
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Associative arguments (unused).
	 */
	public function sync( array $args = [], array $assoc_args = [] ): void {
		$totals = $this->sync->run_full();
		$report = is_array( $totals['reconciliation'] ?? null ) ? $totals['reconciliation'] : [];
		\WP_CLI::success(
			sprintf(
				/* translators: Values such as counts, operation IDs, formats or file paths. */
				__( 'Indexed %1$d folders, %2$d attachments; %3$d folders marked missing; reconciliation found %4$d missing and %5$d unregistered files.', 'smcstylus-media-manager' ),
				$totals['dirs'],
				$totals['attachments'],
				$totals['missing'],
				(int) ( $report['missing_files'] ?? 0 ),
				(int) ( $report['unregistered_files'] ?? 0 )
			)
		);
	}

	/**
	 * Rebuilds the attachment index only (no directory discovery), then re-flags missing folders.
	 *
	 * Runs the keyset-batched attachment pass to completion — every
	 * attachment's `_wp_attached_file` is re-projected into the items table,
	 * overwriting stale rows — and finishes with mark_missing_folders().
	 *
	 * ## EXAMPLES
	 *
	 *     wp smcstylus-media-manager rebuild-index
	 *
	 * @subcommand rebuild-index
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Associative arguments (unused).
	 */
	public function rebuild_index( array $args = [], array $assoc_args = [] ): void {
		$attachments = 0;
		$after_id    = 0;
		do {
			$result       = $this->sync->index_attachments( $after_id );
			$attachments += $result['indexed'];
			$after_id     = $result['after_id'];
		} while ( null !== $after_id );

		$missing = $this->sync->mark_missing_folders();

		\WP_CLI::success(
			sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Re-indexed %1$d attachments; %2$d folders marked missing.', 'smcstylus-media-manager' ), $attachments, $missing )
		);
	}

	/**
	 * Exports the folder index (folders + attachment mappings) as JSON or CSV.
	 *
	 * All paths in the export are relative to the uploads root — absolute
	 * server paths never appear in the output.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - csv
	 * ---
	 *
	 * [--output=<path>]
	 * : Destination path. JSON defaults to STDOUT when omitted. CSV requires
	 * this option and writes two files: `<path>-folders.csv` and
	 * `<path>-items.csv`.
	 *
	 * ## EXAMPLES
	 *
	 *     wp smcstylus-media-manager export --format=json > index.json
	 *     wp smcstylus-media-manager export --format=json --output=/tmp/index.json
	 *     wp smcstylus-media-manager export --format=csv --output=/tmp/media-index
	 *
	 * @subcommand export
	 * @synopsis [--format=<format>] [--output=<path>]
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Associative arguments: format, output.
	 */
	public function export( array $args = [], array $assoc_args = [] ): void {
		$format = (string) ( $assoc_args['format'] ?? 'json' );
		$output = isset( $assoc_args['output'] ) ? (string) $assoc_args['output'] : null;

		if ( ! in_array( $format, [ 'json', 'csv' ], true ) ) {
			\WP_CLI::error( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Invalid format "%s". Use json or csv.', 'smcstylus-media-manager' ), $format ) );
		}

		$folders = $this->export_folders();
		$items   = $this->export_items();

		if ( 'csv' === $format ) {
			if ( null === $output ) {
				\WP_CLI::error( __( 'CSV export writes two files — provide --output=<path> as the base path.', 'smcstylus-media-manager' ) );
			}
			$this->write_csv( $output . '-folders.csv', [ 'id', 'parent_id', 'name', 'relative_path', 'status' ], $folders );
			$this->write_csv( $output . '-items.csv', [ 'attachment_id', 'folder_id', 'attached_file' ], $items );
			\WP_CLI::success(
				sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Exported %1$d folders and %2$d items to %3$s-folders.csv / %3$s-items.csv.', 'smcstylus-media-manager' ), count( $folders ), count( $items ), $output )
			);
			return;
		}

		$json = wp_json_encode(
			[
				'folders' => $folders,
				'items'   => $items,
			]
		);
		if ( ! is_string( $json ) ) {
			\WP_CLI::error( __( 'Failed to encode export as JSON.', 'smcstylus-media-manager' ) );
		}

		if ( null === $output ) {
			\WP_CLI::line( $json );
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- CLI-only local write; failure becomes a clean WP_CLI::error (the native warning would leak server paths).
		$handle = @fopen( $output, 'w' );
		if ( false === $handle ) {
			\WP_CLI::error( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Could not open "%s" for writing.', 'smcstylus-media-manager' ), $output ) );
		}
		fwrite( $handle, $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		\WP_CLI::success(
			sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Exported %1$d folders and %2$d items to %3$s.', 'smcstylus-media-manager' ), count( $folders ), count( $items ), $output )
		);
	}

	/**
	 * Dry-runs the v0.9 reference rewrite against posts, postmeta and options.
	 *
	 * Reads url_map rows and reports candidate replacements. This command
	 * never mutates content; it is the mandatory report before the first
	 * production rewrite pass.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : Maximum url_map pairs to inspect in this pass (at most 200). After a completed apply the next pass continues with the following mappings.
	 * ---
	 * default: 200
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp smcstylus-media-manager rewrite-dry-run
	 *     wp smcstylus-media-manager rewrite-dry-run --format=json
	 *
	 * @subcommand rewrite-dry-run
	 * @synopsis [--limit=<n>] [--format=<format>]
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Associative arguments: limit, format.
	 */
	public function rewrite_dry_run( array $args = [], array $assoc_args = [] ): void {
		if ( null === $this->reference_locator ) {
			\WP_CLI::error( __( 'Reference locator service is not available.', 'smcstylus-media-manager' ) );
		}

		$limit  = max( 1, (int) ( $assoc_args['limit'] ?? \SMC__Media_Manager\Rewrite\SMC__Reference_Locator::MAX_PAIRS_PER_PASS ) );
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( ! in_array( $format, [ 'table', 'json' ], true ) ) {
			\WP_CLI::error( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Invalid format "%s". Use table or json.', 'smcstylus-media-manager' ), $format ) );
		}

		$report = null !== $this->reference_rewriter
			? $this->reference_rewriter->dry_run( $limit )
			: $this->reference_locator->dry_run( $limit );
		if ( 'json' === $format ) {
			\WP_CLI::line( wp_json_encode( $report ) );
			return;
		}

		\WP_CLI::log(
			sprintf(
				/* translators: Values such as counts, operation IDs, formats or file paths. */
				__( 'Pairs: %1$d | replacements: %2$d | eligible: %3$d | skipped values: %4$d', 'smcstylus-media-manager' ),
				(int) $report['pairs'],
				(int) $report['total_replacements'],
				(int) ( $report['eligible_replacements'] ?? $report['total_replacements'] ),
				(int) $report['skipped']
			)
		);

		$items = array_map(
			static fn ( array $item ): array => [
				'type'         => (string) $item['type'],
				'id'           => (int) $item['id'],
				'name'         => (string) ( $item['name'] ?? '' ),
				'replacements' => (int) $item['replacements'],
				'skipped'      => empty( $item['skipped'] ) ? 'no' : 'yes',
			],
			$report['items']
		);
		if ( [] === $items ) {
			\WP_CLI::success( __( 'No references found.', 'smcstylus-media-manager' ) );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $items, [ 'type', 'id', 'name', 'replacements', 'skipped' ] );
	}

	/**
	 * Applies the most recent approved dry-run report.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : Maximum url_map pairs to inspect. Must match the dry-run.
	 * ---
	 * default: 200
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format (`table` or `json`).
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp smcstylus-media-manager rewrite-apply
	 *     wp smcstylus-media-manager rewrite-apply --format=json
	 *
	 * @subcommand rewrite-apply
	 * @synopsis [--limit=<n>] [--format=<format>]
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Associative arguments: limit, format.
	 */
	public function rewrite_apply( array $args = [], array $assoc_args = [] ): void {
		if ( null === $this->reference_rewriter ) {
			\WP_CLI::error( __( 'Reference rewriter service is not available.', 'smcstylus-media-manager' ) );
		}
		$limit  = max( 1, (int) ( $assoc_args['limit'] ?? \SMC__Media_Manager\Rewrite\SMC__Reference_Locator::MAX_PAIRS_PER_PASS ) );
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( ! in_array( $format, [ 'table', 'json' ], true ) ) {
			\WP_CLI::error( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Invalid format "%s". Use table or json.', 'smcstylus-media-manager' ), $format ) );
		}

		$result = $this->reference_rewriter->apply( $limit );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		if ( 'json' === $format ) {
			\WP_CLI::line( wp_json_encode( $result ) );
			return;
		}
		if ( '' === $result['operation_id'] ) {
			\WP_CLI::success( __( 'No references remain to rewrite.', 'smcstylus-media-manager' ) );
			return;
		}
		\WP_CLI::success(
			sprintf(
				/* translators: Values such as counts, operation IDs, formats or file paths. */
				__( 'Operation %1$s completed: %2$d rows rewritten (%3$d replacements), %4$d skipped, %5$d failed.', 'smcstylus-media-manager' ),
				$result['operation_id'],
				$result['completed'],
				$result['replacements'],
				$result['skipped'],
				$result['failed']
			)
		);
		if ( ! empty( $result['more_pairs'] ) && 0 === (int) $result['failed'] ) {
			\WP_CLI::log( __( 'More url_map mappings remain: run rewrite-dry-run and rewrite-apply again for the next pass.', 'smcstylus-media-manager' ) );
		}
	}

	/**
	 * Creates a persistent rewrite operation from the approved dry-run.
	 * Planning itself is chunked; --queue arms the background runner.
	 *
	 * ## EXAMPLES
	 *
	 *     wp smcstylus-media-manager rewrite-plan
	 *     wp smcstylus-media-manager rewrite-plan --queue
	 *
	 * @subcommand rewrite-plan
	 * @synopsis [--limit=<n>] [--queue] [--delay=<seconds>]
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Associative arguments: limit, queue, delay.
	 */
	public function rewrite_plan( array $args = [], array $assoc_args = [] ): void {
		if ( null === $this->reference_rewriter ) {
			\WP_CLI::error( __( 'Reference rewriter service is not available.', 'smcstylus-media-manager' ) );
		}
		$queue = array_key_exists( 'queue', $assoc_args );
		$delay = max( 1, (int) ( $assoc_args['delay'] ?? 1 ) );
		if ( $queue && null === $this->batch_runner ) {
			\WP_CLI::error( __( 'Batch runner service is not available.', 'smcstylus-media-manager' ) );
		}
		$operation_id = $this->reference_rewriter->plan_operation( max( 1, (int) ( $assoc_args['limit'] ?? \SMC__Media_Manager\Rewrite\SMC__Reference_Locator::MAX_PAIRS_PER_PASS ) ) );
		if ( is_wp_error( $operation_id ) ) {
			\WP_CLI::error( $operation_id->get_error_message() );
		}
		if ( $queue && ! $this->batch_runner->kick( $operation_id, $delay ) ) {
			\WP_CLI::warning( __( 'The operation was planned, but no background driver could be armed.', 'smcstylus-media-manager' ) );
		}
		\WP_CLI::success(
			$queue
				/* translators: %s: operation ID. */
				? sprintf( __( 'Operation %s planned and queued.', 'smcstylus-media-manager' ), $operation_id )
				/* translators: %s: operation ID. */
				: sprintf( __( 'Operation %s planned.', 'smcstylus-media-manager' ), $operation_id )
		);
	}

	/**
	 * Drives one operation chunk, or all chunks when --until-complete is set.
	 *
	 * ## EXAMPLES
	 *
	 *     wp smcstylus-media-manager operation-run <operation-id>
	 *     wp smcstylus-media-manager operation-run <operation-id> --until-complete
	 *
	 * @subcommand operation-run
	 * @synopsis <operation-id> [--batch=<n>] [--time-budget=<seconds>] [--until-complete] [--format=<format>]
	 *
	 * @param string[] $args       First argument is the operation UUID.
	 * @param array    $assoc_args Associative arguments.
	 */
	public function operation_run( array $args = [], array $assoc_args = [] ): void {
		if ( null === $this->batch_runner ) {
			\WP_CLI::error( __( 'Batch runner service is not available.', 'smcstylus-media-manager' ) );
		}
		$operation_id = sanitize_text_field( (string) ( $args[0] ?? '' ) );
		if ( '' === $operation_id ) {
			\WP_CLI::error( __( 'Provide an operation ID.', 'smcstylus-media-manager' ) );
		}
		$batch          = max( 1, (int) ( $assoc_args['batch'] ?? 100 ) );
		$time_budget    = max( 1, (int) ( $assoc_args['time-budget'] ?? 20 ) );
		$until_complete = array_key_exists( 'until-complete', $assoc_args );
		$format         = (string) ( $assoc_args['format'] ?? 'table' );
		if ( ! in_array( $format, [ 'table', 'json' ], true ) ) {
			\WP_CLI::error( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Invalid format "%s". Use table or json.', 'smcstylus-media-manager' ), $format ) );
		}

		$result = $this->drive_operation( $operation_id, $batch, $time_budget, $until_complete );

		if ( 'json' === $format ) {
			\WP_CLI::line( wp_json_encode( $result ) );
			$this->exit_on_failed_rows( (int) $result['counts']['failed'] );
			return;
		}
		\WP_CLI::success(
			sprintf(
				/* translators: Values such as counts, operation IDs, formats or file paths. */
				__( 'Operation %1$s: %2$s; completed %3$d, failed %4$d, pending %5$d.', 'smcstylus-media-manager' ),
				$operation_id,
				$result['done'] ? __( 'finished', 'smcstylus-media-manager' ) : (string) ( $result['phase'] ?? 'running' ),
				(int) $result['counts']['completed'],
				(int) $result['counts']['failed'],
				(int) $result['counts']['pending']
			)
		);
		$this->exit_on_failed_rows( (int) $result['counts']['failed'] );
	}

	/**
	 * Shows value-safe progress and poll-kicks a stalled operation.
	 *
	 * @subcommand operation-status
	 * @synopsis <operation-id> [--format=<format>]
	 *
	 * @param string[] $args       First argument is the operation UUID.
	 * @param array    $assoc_args Associative arguments: format.
	 */
	public function operation_status( array $args = [], array $assoc_args = [] ): void {
		if ( null === $this->batch_runner ) {
			\WP_CLI::error( __( 'Batch runner service is not available.', 'smcstylus-media-manager' ) );
		}
		$operation_id = sanitize_text_field( (string) ( $args[0] ?? '' ) );
		if ( '' === $operation_id ) {
			\WP_CLI::error( __( 'Provide an operation ID.', 'smcstylus-media-manager' ) );
		}
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( ! in_array( $format, [ 'table', 'json' ], true ) ) {
			\WP_CLI::error( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Invalid format "%s". Use table or json.', 'smcstylus-media-manager' ), $format ) );
		}
		$status = $this->batch_runner->status( $operation_id, true );
		if ( is_wp_error( $status ) ) {
			\WP_CLI::error( $status->get_error_message() );
		}
		if ( 'json' === $format ) {
			\WP_CLI::line( wp_json_encode( $status ) );
			return;
		}
		\WP_CLI::log(
			sprintf(
				/* translators: Values such as counts, operation IDs, formats or file paths. */
				__( '%1$s | %2$s | phase: %3$s | %4$d/%5$d complete | %6$d failed', 'smcstylus-media-manager' ),
				$status['operation_id'],
				$status['status'],
				$status['phase'],
				$status['done_items'],
				$status['total_items'],
				$status['failed_items']
			)
		);
		$rows = [];
		foreach ( $status['counts'] as $row_status => $count ) {
			$rows[] = [ 'status' => $row_status, 'count' => $count ];
		}
		\WP_CLI\Utils\format_items( 'table', $rows, [ 'status', 'count' ] );
	}

	/**
	 * Plans a physical attachment move and optionally queues or executes it.
	 *
	 * Planning is the safe default: without --queue or --execute, no file is
	 * changed. The returned operation can be inspected with operation-report
	 * and driven later with operation-run.
	 *
	 * ## EXAMPLES
	 *
	 *     wp smcstylus-media-manager move 12 15 --to-folder=8 --yes
	 *     wp smcstylus-media-manager move 12,15 --to-folder=8 --queue --yes
	 *     wp smcstylus-media-manager move 12 15 --to-folder=8 --execute --yes
	 *
	 * @subcommand move
	 * @synopsis <attachment-id>... --to-folder=<id> [--move-translations=<bool>] [--queue] [--execute] [--batch=<n>] [--time-budget=<seconds>] [--format=<format>] [--yes]
	 *
	 * @param string[] $args       Attachment ids, individually or comma-separated.
	 * @param array    $assoc_args Destination and execution options.
	 */
	public function move( array $args = [], array $assoc_args = [] ): void {
		if ( null === $this->move_engine || null === $this->batch_runner ) {
			\WP_CLI::error( __( 'Move services are not available.', 'smcstylus-media-manager' ) );
		}
		$to_folder = $this->folder_id_arg( $assoc_args['to-folder'] ?? null );
		$attachment_ids = $this->attachment_ids( $args );
		if ( [] === $attachment_ids ) {
			\WP_CLI::error( __( 'Provide at least one positive attachment ID.', 'smcstylus-media-manager' ) );
		}
		$queue   = array_key_exists( 'queue', $assoc_args );
		$execute = array_key_exists( 'execute', $assoc_args );
		if ( $queue && $execute ) {
			\WP_CLI::error( __( 'Use either --queue or --execute, not both.', 'smcstylus-media-manager' ) );
		}
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$this->validate_format( $format, [ 'table', 'json' ] );

		if ( ! array_key_exists( 'yes', $assoc_args ) ) {
			$count = count( $attachment_ids );
			/* translators: 1: number of attachments, 2: folder ID. */
			$question = $execute ? __( 'Plan and execute a physical move for %1$d attachment(s) to folder %2$d?', 'smcstylus-media-manager' )
				/* translators: 1: number of attachments, 2: folder ID. */
				: ( $queue ? __( 'Plan and queue a physical move for %1$d attachment(s) to folder %2$d?', 'smcstylus-media-manager' )
				/* translators: 1: number of attachments, 2: folder ID. */
				: __( 'Plan a physical move for %1$d attachment(s) to folder %2$d?', 'smcstylus-media-manager' ) );
			\WP_CLI::confirm( sprintf( $question, $count, $to_folder ) );
		}

		$options = [];
		if ( isset( $assoc_args['move-translations'] ) ) {
			$options['move_translations'] = filter_var(
				$assoc_args['move-translations'],
				FILTER_VALIDATE_BOOLEAN,
				FILTER_NULL_ON_FAILURE
			);
			if ( null === $options['move_translations'] ) {
				\WP_CLI::error( __( '--move-translations must be true or false.', 'smcstylus-media-manager' ) );
			}
		}

		$operation_id = $this->move_engine->plan_move(
			$attachment_ids,
			$to_folder,
			$options
		);
		if ( is_wp_error( $operation_id ) ) {
			\WP_CLI::error( $operation_id->get_error_message() );
		}

		if ( $queue && ! $this->batch_runner->kick( $operation_id ) ) {
			\WP_CLI::warning( __( 'The move was planned, but no background driver could be armed.', 'smcstylus-media-manager' ) );
		}

		$result = null;
		if ( $execute ) {
			$batch       = max( 1, (int) ( $assoc_args['batch'] ?? 100 ) );
			$time_budget = max( 1, (int) ( $assoc_args['time-budget'] ?? 20 ) );
			$result      = $this->drive_operation( $operation_id, $batch, $time_budget, true );
		}

		$output = [
			'operation_id' => $operation_id,
			'mode'         => $execute ? 'executed' : ( $queue ? 'queued' : 'planned' ),
			'result'       => $result,
		];
		$failed = (int) ( $result['counts']['failed'] ?? 0 );
		if ( 'json' === $format ) {
			\WP_CLI::line( wp_json_encode( $output ) );
			$this->exit_on_failed_rows( $failed );
			return;
		}
		\WP_CLI::success(
			sprintf(
				/* translators: Values such as counts, operation IDs, formats or file paths. */
				__( 'Move operation %1$s %2$s. Inspect it with: wp smcstylus-media-manager operation-report %1$s', 'smcstylus-media-manager' ),
				$operation_id,
				$output['mode']
			)
		);
		$this->exit_on_failed_rows( $failed );
	}

	/**
	 * Lists recent operations with optional status/type filters.
	 *
	 * @subcommand operations
	 * @synopsis [--limit=<n>] [--status=<status>] [--type=<type>] [--format=<format>] [--output=<path>]
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Report filters and output options.
	 */
	public function operations( array $args = [], array $assoc_args = [] ): void {
		if ( null === $this->operation_report ) {
			\WP_CLI::error( __( 'Operation report service is not available.', 'smcstylus-media-manager' ) );
		}
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$this->validate_format( $format, [ 'table', 'json', 'csv' ] );
		$rows = $this->operation_report->latest(
			max( 1, min( 500, (int) ( $assoc_args['limit'] ?? 50 ) ) ),
			(string) ( $assoc_args['status'] ?? '' ),
			(string) ( $assoc_args['type'] ?? '' )
		);

		if ( 'table' === $format ) {
			\WP_CLI\Utils\format_items(
				'table',
				$rows,
				[ 'operation_id', 'operation_type', 'status', 'total_items', 'done_items', 'failed_items', 'created_at', 'completed_at' ]
			);
			return;
		}
		if ( 'json' === $format ) {
			$this->emit_text( wp_json_encode( $rows ), $assoc_args['output'] ?? null );
			return;
		}
		$this->emit_csv(
			[ 'operation_id', 'operation_type', 'status', 'user_id', 'total_items', 'done_items', 'failed_items', 'created_at', 'completed_at' ],
			$rows,
			$assoc_args['output'] ?? null
		);
	}

	/**
	 * Exports one operation header, status counts, and value-safe journal rows.
	 *
	 * @subcommand operation-report
	 * @synopsis <operation-id> [--format=<format>] [--output=<path>]
	 *
	 * @param string[] $args       First argument is the operation UUID.
	 * @param array    $assoc_args Output options.
	 */
	public function operation_report( array $args = [], array $assoc_args = [] ): void {
		if ( null === $this->operation_report ) {
			\WP_CLI::error( __( 'Operation report service is not available.', 'smcstylus-media-manager' ) );
		}
		$operation_id = sanitize_text_field( (string) ( $args[0] ?? '' ) );
		if ( '' === $operation_id ) {
			\WP_CLI::error( __( 'Provide an operation ID.', 'smcstylus-media-manager' ) );
		}
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$this->validate_format( $format, [ 'table', 'json', 'csv' ] );
		$report = $this->operation_report->detail( $operation_id );
		if ( is_wp_error( $report ) ) {
			\WP_CLI::error( $report->get_error_message() );
		}

		if ( 'json' === $format ) {
			$this->emit_text( wp_json_encode( $report ), $assoc_args['output'] ?? null );
			return;
		}
		if ( 'csv' === $format ) {
			$csv_rows = array_map(
				static fn ( array $row ): array => [
					'operation_id'     => $report['operation']['operation_id'],
					'operation_type'   => $report['operation']['operation_type'],
					'operation_status' => $report['operation']['status'],
				] + $row,
				$report['rows']
			);
			$this->emit_csv(
				[ 'operation_id', 'operation_type', 'operation_status', 'id', 'attachment_id', 'source', 'destination', 'status', 'error_code', 'completed_at', 'rollback_status' ],
				$csv_rows,
				$assoc_args['output'] ?? null
			);
			return;
		}

		\WP_CLI::log(
			sprintf(
				/* translators: Values such as counts, operation IDs, formats or file paths. */
				__( '%1$s | %2$s | %3$s | %4$d/%5$d done | %6$d failed', 'smcstylus-media-manager' ),
				$report['operation']['operation_id'],
				$report['operation']['operation_type'],
				$report['operation']['status'],
				$report['operation']['done_items'],
				$report['operation']['total_items'],
				$report['operation']['failed_items']
			)
		);
		if ( [] === $report['rows'] ) {
			\WP_CLI::log( __( 'No journal rows.', 'smcstylus-media-manager' ) );
			return;
		}
		\WP_CLI\Utils\format_items(
			'table',
			$report['rows'],
			[ 'id', 'attachment_id', 'source', 'destination', 'status', 'error_code', 'rollback_status' ]
		);
	}

	/**
	 * Requests safe cancellation of an active bulk operation.
	 *
	 * @subcommand operation-cancel
	 * @synopsis <operation-id> [--format=<format>]
	 */
	public function operation_cancel( array $args = [], array $assoc_args = [] ): void {
		if ( null === $this->batch_runner ) {
			\WP_CLI::error( __( 'Batch runner service is not available.', 'smcstylus-media-manager' ) );
		}
		$operation_id = sanitize_text_field( (string) ( $args[0] ?? '' ) );
		if ( '' === $operation_id ) {
			\WP_CLI::error( __( 'Provide an operation ID.', 'smcstylus-media-manager' ) );
		}
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$this->validate_format( $format, [ 'table', 'json' ] );
		$result = $this->batch_runner->cancel( $operation_id );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		if ( 'json' === $format ) {
			\WP_CLI::line( wp_json_encode( $result ) );
			return;
		}
		\WP_CLI::success( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Cancellation requested for operation %s.', 'smcstylus-media-manager' ), $operation_id ) );
	}

	/**
	 * Reverse-replays any terminal move/folder-rename/rewrite operation.
	 *
	 * @subcommand operation-rollback
	 * @synopsis <operation-id> [--format=<format>] [--yes]
	 */
	public function operation_rollback( array $args = [], array $assoc_args = [] ): void {
		if ( null === $this->rollback_engine ) {
			\WP_CLI::error( __( 'Rollback service is not available.', 'smcstylus-media-manager' ) );
		}
		$operation_id = sanitize_text_field( (string) ( $args[0] ?? '' ) );
		if ( '' === $operation_id ) {
			\WP_CLI::error( __( 'Provide an operation ID.', 'smcstylus-media-manager' ) );
		}
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$this->validate_format( $format, [ 'table', 'json' ] );
		if ( null !== $this->operation_report ) {
			$report = $this->operation_report->detail( $operation_id );
			if ( is_wp_error( $report ) ) {
				\WP_CLI::error( $report->get_error_message() );
			}
			if ( ! in_array( $report['operation']['status'], [ 'completed', 'failed', 'cancelled' ], true ) ) {
				\WP_CLI::error( __( 'This operation is still running. Wait for it to finish before rolling it back.', 'smcstylus-media-manager' ) );
			}
		}
		if ( ! array_key_exists( 'yes', $assoc_args ) ) {
			\WP_CLI::confirm( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Rollback operation %s?', 'smcstylus-media-manager' ), $operation_id ) );
		}
		$result = $this->rollback_engine->rollback_operation( $operation_id );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		if ( 'json' === $format ) {
			\WP_CLI::line( wp_json_encode( $result ) );
			$this->exit_on_failed_rows( (int) $result['failed'] );
			return;
		}
		\WP_CLI::success(
			sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Rolled back %1$d rows; %2$d rows could not be restored.', 'smcstylus-media-manager' ), $result['rolled_back'], $result['failed'] )
		);
		$this->exit_on_failed_rows( (int) $result['failed'] );
	}

	/**
	 * Restores one completed reference rewrite operation from its journal.
	 *
	 * ## EXAMPLES
	 *
	 *     wp smcstylus-media-manager rewrite-rollback <operation-id>
	 *
	 * @subcommand rewrite-rollback
	 * @synopsis <operation-id> [--yes]
	 *
	 * @param string[] $args       First argument is the operation UUID.
	 * @param array    $assoc_args Associative arguments (unused).
	 */
	public function rewrite_rollback( array $args = [], array $assoc_args = [] ): void {
		if ( null === $this->reference_rewriter ) {
			\WP_CLI::error( __( 'Reference rewriter service is not available.', 'smcstylus-media-manager' ) );
		}
		$operation_id = sanitize_text_field( (string) ( $args[0] ?? '' ) );
		if ( '' === $operation_id ) {
			\WP_CLI::error( __( 'Provide the reference rewrite operation ID.', 'smcstylus-media-manager' ) );
		}
		if ( ! array_key_exists( 'yes', $assoc_args ) ) {
			\WP_CLI::confirm( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Rollback operation %s?', 'smcstylus-media-manager' ), $operation_id ) );
		}
		$result = $this->reference_rewriter->rollback_operation( $operation_id );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		\WP_CLI::success(
			sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Rolled back %1$d rows; %2$d rows could not be restored.', 'smcstylus-media-manager' ), $result['rolled_back'], $result['failed'] )
		);
		$this->exit_on_failed_rows( (int) $result['failed'] );
	}

	/**
	 * Regenerates thumbnails for selected attachments or the full library.
	 *
	 * @subcommand thumbnails-regenerate
	 * @synopsis [<attachment-ids>...] [--all] [--background] [--only-missing] [--delete-unregistered]
	 */
	public function thumbnails_regenerate( array $args = [], array $assoc_args = [] ): void {
		if ( null === $this->thumbnail_queue ) {
			\WP_CLI::error( __( 'Thumbnail queue service is not available.', 'smcstylus-media-manager' ) );
		}
		$ids = $this->attachment_ids( $args );
		if ( [] === $ids && ! array_key_exists( 'all', $assoc_args ) ) {
			\WP_CLI::error( __( 'Provide attachment IDs or use --all.', 'smcstylus-media-manager' ) );
		}
		$result = $this->thumbnail_queue->start(
			$ids,
			array_key_exists( 'only-missing', $assoc_args ),
			array_key_exists( 'delete-unregistered', $assoc_args )
		);
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		if ( array_key_exists( 'background', $assoc_args ) ) {
			\WP_CLI::success( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Queued %d images for background regeneration.', 'smcstylus-media-manager' ), $result['total'] ) );
			return;
		}
		do {
			$processed = (int) ( $result['processed'] ?? -1 );
			$result    = $this->thumbnail_queue->run();
			if ( (int) $result['processed'] === $processed ) {
				sleep( 2 ); // Another worker holds the queue, or a move holds a folder: do not spin.
			}
			\WP_CLI::log( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( '%1$d/%2$d processed; %3$d failed.', 'smcstylus-media-manager' ), $result['processed'], $result['total'], $result['failed'] ) );
		} while ( 'running' === $result['status'] );
		\WP_CLI::success( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Regeneration complete: %1$d generated, %2$d skipped, %3$d deleted, %4$d failed.', 'smcstylus-media-manager' ), $result['generated'], $result['skipped'], $result['deleted'], $result['failed'] ) );
	}

	/**
	 * Displays persistent thumbnail queue progress.
	 *
	 * @subcommand thumbnails-status
	 */
	public function thumbnails_status( array $args = [], array $assoc_args = [] ): void {
		unset( $args, $assoc_args );
		if ( null === $this->thumbnail_queue ) {
			\WP_CLI::error( __( 'Thumbnail queue service is not available.', 'smcstylus-media-manager' ) );
		}
		\WP_CLI::line( wp_json_encode( $this->thumbnail_queue->status(), JSON_PRETTY_PRINT ) );
	}

	/**
	 * Cancels the persistent thumbnail queue before its next item.
	 *
	 * @subcommand thumbnails-cancel
	 */
	public function thumbnails_cancel( array $args = [], array $assoc_args = [] ): void {
		unset( $args, $assoc_args );
		if ( null === $this->thumbnail_queue ) {
			\WP_CLI::error( __( 'Thumbnail queue service is not available.', 'smcstylus-media-manager' ) );
		}
		$result = $this->thumbnail_queue->cancel();
		\WP_CLI::success( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Thumbnail queue is %1$s after %2$d processed items.', 'smcstylus-media-manager' ), $result['status'], $result['processed'] ) );
	}

	/**
	 * Registers an existing uploads file in the Media Library without moving it.
	 *
	 * @subcommand register-orphan
	 * @synopsis <relative-path>
	 */
	public function register_orphan( array $args = [], array $assoc_args = [] ): void {
		unset( $assoc_args );
		if ( null === $this->orphan_registrar ) {
			\WP_CLI::error( __( 'Orphan registrar service is not available.', 'smcstylus-media-manager' ) );
		}
		$path = (string) ( $args[0] ?? '' );
		$result = $this->orphan_registrar->register_file( $path );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		\WP_CLI::success( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Registered attachment %1$d from %2$s.', 'smcstylus-media-manager' ), $result, $path ) );
	}

	/**
	 * Folder rows shaped for export. relative_path is stored relative to the
	 * uploads root by construction (plugin path invariant).
	 *
	 * @return array<int, array{id: int, parent_id: int, name: string, relative_path: string, status: string}>
	 */
	private function export_folders(): array {
		$rows = [];
		foreach ( $this->folders_table->all() as $row ) {
			$rows[] = [
				'id'            => (int) $row->id,
				'parent_id'     => (int) $row->parent_id,
				'name'          => (string) $row->name,
				'relative_path' => (string) $row->relative_path,
				'status'        => (string) $row->status,
			];
		}
		return $rows;
	}

	/**
	 * Item rows (attachment → folder) with each attachment's `_wp_attached_file`.
	 *
	 * `_wp_attached_file` is relative to the uploads root by WordPress
	 * convention; the basedir strip below is defensive normalisation for the
	 * rare plugins that store it absolute — the export NEVER emits absolute
	 * server paths.
	 *
	 * @return array<int, array{attachment_id: int, folder_id: int, attached_file: string}>
	 */
	private function export_items(): array {
		global $wpdb;

		$items_table = SMC__Schema::items_table();
		$results     = $wpdb->get_results(
			"SELECT i.attachment_id, i.folder_id, pm.meta_value AS attached_file
			 FROM {$items_table} i
			 LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = i.attachment_id AND pm.meta_key = '_wp_attached_file'
			 ORDER BY i.attachment_id ASC" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only, no user input.
		);

		$basedir = rtrim( (string) wp_upload_dir()['basedir'], '/' );
		$rows    = [];
		foreach ( $results as $row ) {
			$file = (string) ( $row->attached_file ?? '' );
			if ( '' !== $basedir && str_starts_with( $file, $basedir ) ) {
				$file = ltrim( substr( $file, strlen( $basedir ) ), '/' );
			}
			$rows[] = [
				'attachment_id' => (int) $row->attachment_id,
				'folder_id'     => (int) $row->folder_id,
				'attached_file' => $file,
			];
		}
		return $rows;
	}

	/**
	 * Write one CSV file (header + rows) or die with a clean CLI error.
	 *
	 * @param string                    $path    Destination file path.
	 * @param string[]                  $header  Column names.
	 * @param array<int, array<mixed>>  $rows    Row maps in header order.
	 */
	private function write_csv( string $path, array $header, array $rows ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- CLI-only local write; failure becomes a clean WP_CLI::error (the native warning would leak server paths).
		$handle = @fopen( $path, 'w' );
		if ( false === $handle ) {
			\WP_CLI::error( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Could not open "%s" for writing.', 'smcstylus-media-manager' ), $path ) );
		}
		fputcsv( $handle, $header );
		foreach ( $rows as $row ) {
			fputcsv( $handle, SMC__Csv_Safe::row( array_values( $row ) ) );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/** A folder id must be a whole number: a typo or a bare flag must not turn into Root or folder 1. */
	private function folder_id_arg( mixed $value ): int {
		if ( ! is_string( $value ) || ! ctype_digit( $value ) ) {
			\WP_CLI::error( __( 'Provide --to-folder=<id> as a whole number (0 is the Root folder).', 'smcstylus-media-manager' ) );
		}
		return (int) $value;
	}

	/**
	 * Runs batches of an operation. When a batch makes no progress (another worker holds the folder, a row is
	 * still being claimed) it waits instead of hammering the database.
	 *
	 * @return array<string,mixed>
	 */
	private function drive_operation( string $operation_id, int $batch, int $time_budget, bool $until_complete ): array {
		$previous = null;
		do {
			$result = $this->batch_runner->run( $operation_id, $batch, $time_budget );
			if ( is_wp_error( $result ) ) {
				\WP_CLI::error( $result->get_error_message() );
			}
			if ( $until_complete && ! $result['done'] ) {
				if ( $previous === $result['counts'] ) {
					sleep( 2 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.sleep_sleep -- CLI only.
				}
				$previous = $result['counts'];
			}
		} while ( $until_complete && ! $result['done'] );
		return $result;
	}

	/** A script must be able to tell that some rows failed: exit status 1 (the report was already printed). */
	private function exit_on_failed_rows( int $failed ): void {
		if ( $failed > 0 ) {
			\WP_CLI::warning( sprintf( /* translators: %d: number of rows. */ __( '%d row(s) failed. Inspect them with operation-report.', 'smcstylus-media-manager' ), $failed ) );
			\WP_CLI::halt( 1 );
		}
	}

	/** @return int[] */
	private function attachment_ids( array $args ): array {
		$ids = [];
		foreach ( $args as $arg ) {
			foreach ( explode( ',', (string) $arg ) as $value ) {
				$id = absint( trim( $value ) );
				if ( $id > 0 ) {
					$ids[ $id ] = true;
				}
			}
		}
		return array_keys( $ids );
	}

	/** @param string[] $allowed */
	private function validate_format( string $format, array $allowed ): void {
		if ( ! in_array( $format, $allowed, true ) ) {
			\WP_CLI::error( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Invalid format "%1$s". Use %2$s.', 'smcstylus-media-manager' ), $format, implode( ', ', $allowed ) ) );
		}
	}

	private function emit_text( string|false $text, mixed $output ): void {
		if ( false === $text ) {
			\WP_CLI::error( __( 'Failed to encode the report.', 'smcstylus-media-manager' ) );
		}
		if ( null === $output || '' === (string) $output ) {
			\WP_CLI::line( $text );
			return;
		}
		$this->write_text_file( (string) $output, $text );
		\WP_CLI::success( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Report written to %s.', 'smcstylus-media-manager' ), (string) $output ) );
	}

	/** @param string[] $header */
	private function emit_csv( array $header, array $rows, mixed $output ): void {
		$handle = fopen( 'php://temp', 'w+' );
		if ( false === $handle ) {
			\WP_CLI::error( __( 'Failed to create the CSV report.', 'smcstylus-media-manager' ) );
		}
		fputcsv( $handle, $header, ',', '"', '\\' );
		foreach ( $rows as $row ) {
			$values = [];
			foreach ( $header as $column ) {
				$values[] = SMC__Csv_Safe::value( $row[ $column ] ?? '' );
			}
			fputcsv( $handle, $values, ',', '"', '\\' );
		}
		rewind( $handle );
		$csv = stream_get_contents( $handle );
		fclose( $handle );
		if ( false === $csv ) {
			\WP_CLI::error( __( 'Failed to create the CSV report.', 'smcstylus-media-manager' ) );
		}
		if ( null === $output || '' === (string) $output ) {
			\WP_CLI::line( rtrim( $csv, "\r\n" ) );
			return;
		}
		$this->write_text_file( (string) $output, $csv );
		\WP_CLI::success( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Report written to %s.', 'smcstylus-media-manager' ), (string) $output ) );
	}

	private function write_text_file( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- CLI-only write; warning is suppressed to avoid leaking server paths.
		$handle = @fopen( $path, 'w' );
		if ( false === $handle ) {
			\WP_CLI::error( sprintf( /* translators: Values such as counts, operation IDs, formats or file paths. */ __( 'Could not open "%s" for writing.', 'smcstylus-media-manager' ), $path ) );
		}
		fwrite( $handle, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}
}
