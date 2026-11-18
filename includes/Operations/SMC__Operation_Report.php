<?php
/**
 * SMCStylus Media Manager – Read-only, value-safe operational reports for CLI and future UI surfaces.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Operations;

defined( 'ABSPATH' ) || exit;

use SMC__Media_Manager\Database\SMC__Journal_Table;
use SMC__Media_Manager\Database\SMC__Operations_Table;

/**
 * Read-only, value-safe operational reports for CLI and future UI surfaces.
 */
final class SMC__Operation_Report {

	public function __construct(
		private SMC__Operations_Table $operations,
		private SMC__Journal_Table $journal
	) {
	}

	/**
	 * @return array<int,array<string,int|string|null>>
	 */
	public function latest( int $limit = 50, string $status = '', string $type = '' ): array {
		return array_map(
			[ $this, 'serialize_operation' ],
			$this->operations->report_rows( $limit, sanitize_key( $status ), sanitize_key( $type ) )
		);
	}

	/**
	 * @return array{operation:array<string,int|string|null>,counts:array<string,int>,rows:array<int,array<string,int|string|null>>}|\WP_Error
	 */
	public function detail( string $operation_id ): array|\WP_Error {
		$operation = $this->operations->get( $operation_id );
		if ( null === $operation ) {
			return new \WP_Error(
				'smc__operation_not_found',
				__( 'The requested media operation was not found.', 'smcstylus-media-manager' )
			);
		}

		$rows = array_map(
			static fn ( object $row ): array => [
				'id'          => (int) $row->id,
				'attachment_id' => null === $row->attachment_id ? null : (int) $row->attachment_id,
				'source'      => (string) $row->source_relative_path,
				'destination' => (string) $row->destination_relative_path,
				'status'      => (string) $row->status,
				'error_code'  => null === $row->error_code ? null : (string) $row->error_code,
				'completed_at' => null === $row->completed_at ? null : (string) $row->completed_at,
				'rollback_status' => null === $row->rollback_status ? null : (string) $row->rollback_status,
			],
			$this->journal->rows_for_operation( $operation_id )
		);

		return [
			'operation' => $this->serialize_operation( $operation ),
			'counts'    => $this->journal->counts_for_operation( $operation_id ),
			'rows'      => $rows,
		];
	}

	/** @return array<string,int|string|null> */
	private function serialize_operation( object $operation ): array {
		return [
			'operation_id'   => (string) $operation->operation_id,
			'operation_type' => (string) $operation->operation_type,
			'status'         => (string) $operation->status,
			'user_id'        => (int) $operation->user_id,
			'total_items'    => (int) $operation->total_items,
			'done_items'     => (int) $operation->done_items,
			'failed_items'   => (int) $operation->failed_items,
			'created_at'     => (string) $operation->created_at,
			'completed_at'   => null === $operation->completed_at ? null : (string) $operation->completed_at,
		];
	}
}
