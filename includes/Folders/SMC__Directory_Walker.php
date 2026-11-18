<?php
/**
 * SMCStylus Media Manager – Resumable walk over the uploads tree.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Folders;

defined( 'ABSPATH' ) || exit;

use SMC__Media_Manager\Security\SMC__Path_Validator;

/**
 * Breadth-first walk over the uploads tree that can be stopped and resumed.
 *
 * A call returns once it has found $limit entries of interest or its time
 * budget is spent, together with an opaque cursor. The pending directories and
 * the position inside the current one live in a transient under that cursor,
 * so a chunk reads only the directories it needs: the cost of a chunk does not
 * grow with the size of the tree (it used to re-list every directory on every
 * chunk). A lost or expired cursor simply starts the walk again, which is safe
 * because everything built on it is idempotent.
 *
 * Symlinks are never followed or reported; denylisted top-level directories
 * (exact names or glob patterns, see SMC__Sync_Ignore_List) are never entered.
 */
final class SMC__Directory_Walker {

	public const KIND_DIRS  = 'dirs';
	public const KIND_FILES = 'files';

	private const TTL = 6 * HOUR_IN_SECONDS;

	/**
	 * @param string[] $denylist      Top-level directory names or globs to skip.
	 * @param string[] $ignored_names Entry names (any level) that are skipped.
	 */
	public function __construct( private array $denylist, private array $ignored_names = [] ) {
	}

	/**
	 * Advance a walk.
	 *
	 * KIND_DIRS reports every readable directory (relative path); KIND_FILES
	 * reports every regular file (normalised relative path).
	 *
	 * @param string      $kind        KIND_DIRS or KIND_FILES.
	 * @param string|null $cursor      Value returned by the previous call; null starts a walk.
	 * @param int         $limit       Entries of interest to return at most.
	 * @param float       $time_budget Seconds this call may take (checked after each entry).
	 * @return array{items:string[],cursor:?string,skipped:int} cursor is null when the walk is complete.
	 */
	public function step( string $kind, ?string $cursor, int $limit, float $time_budget = 15.0 ): array {
		$limit    = max( 1, $limit );
		$deadline = microtime( true ) + $time_budget;
		$basedir  = rtrim( (string) wp_upload_dir()['basedir'], '/' );
		$ignored  = array_fill_keys( $this->ignored_names, true );
		$token    = null !== $cursor && 1 === preg_match( '/^[a-f0-9\-]{36}$/', $cursor ) ? $cursor : '';
		$state    = '' === $token ? false : get_transient( $this->key( $token ) );
		if ( ! is_array( $state ) || ( $state['kind'] ?? '' ) !== $kind ) {
			$token = wp_generate_uuid4();
			$state = [ 'kind' => $kind, 'queue' => [ '' ], 'dir' => null, 'after' => null ];
		}

		$items   = [];
		$skipped = 0;
		while ( true ) {
			if ( null === $state['dir'] ) {
				if ( [] === $state['queue'] ) {
					break;
				}
				$state['dir']   = (string) array_shift( $state['queue'] );
				$state['after'] = null;
			}

			$relative = (string) $state['dir'];
			$absolute = '' === $relative ? $basedir : $basedir . '/' . $relative;
			$entries  = is_readable( $absolute ) ? scandir( $absolute ) : false;
			if ( ! is_array( $entries ) ) {
				$state['dir'] = null; // Became unreadable between acceptance and read.
				continue;
			}
			sort( $entries, SORT_STRING );

			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry || ( null !== $state['after'] && strcmp( $entry, (string) $state['after'] ) <= 0 ) ) {
					continue;
				}
				$state['after'] = $entry;
				$this->visit( $kind, $basedir, $relative, $entry, $ignored, $state, $items, $skipped );
				if ( count( $items ) >= $limit || microtime( true ) >= $deadline ) {
					return [ 'items' => $items, 'cursor' => $this->suspend( $token, $state ), 'skipped' => $skipped ];
				}
			}
			$state['dir'] = null;
			// Directories that yield nothing must not run past the budget either.
			if ( microtime( true ) >= $deadline && [] !== $state['queue'] ) {
				return [ 'items' => $items, 'cursor' => $this->suspend( $token, $state ), 'skipped' => $skipped ];
			}
		}

		delete_transient( $this->key( $token ) );
		return [ 'items' => $items, 'cursor' => null, 'skipped' => $skipped ];
	}

	/**
	 * Classify one directory entry: queue it for descent and/or report it.
	 *
	 * @param array<string,bool>   $ignored
	 * @param array<string,mixed>  $state
	 * @param string[]             $items
	 */
	private function visit( string $kind, string $basedir, string $relative, string $entry, array $ignored, array &$state, array &$items, int &$skipped ): void {
		$is_dirs = self::KIND_DIRS === $kind;
		if ( ! $is_dirs && isset( $ignored[ $entry ] ) ) {
			return;
		}
		$child_abs = ( '' === $relative ? $basedir : $basedir . '/' . $relative ) . '/' . $entry;
		$child_rel = '' === $relative ? $entry : $relative . '/' . $entry;

		// Symlink check FIRST: is_dir() follows links, and a link is never entered.
		if ( is_link( $child_abs ) ) {
			++$skipped;
			return;
		}
		if ( is_dir( $child_abs ) ) {
			if ( '' === $relative && SMC__Sync_Ignore_List::matches( $entry, $this->denylist ) ) {
				++$skipped;
				return;
			}
			if ( $is_dirs && ! is_readable( $child_abs ) ) {
				++$skipped;
				return;
			}
			$state['queue'][] = $child_rel;
			if ( $is_dirs ) {
				$items[] = $child_rel;
			}
			return;
		}
		if ( ! $is_dirs && is_file( $child_abs ) ) {
			$normalized = SMC__Path_Validator::normalize( $child_rel );
			if ( ! is_wp_error( $normalized ) && '' !== $normalized ) {
				$items[] = $normalized;
			} else {
				++$skipped; // A name the plugin refuses to handle is counted, not silently lost.
			}
		}
	}

	private function key( string $token ): string {
		return 'smc__media_manager_walk_' . $token;
	}

	/**
	 * Stores the walk state under a NEW token (the previous one is dropped), so every chunk of a long walk
	 * answers with a different cursor and a client can tell progress from a stuck walk.
	 */
	private function suspend( string $token, array $state ): string {
		$next = wp_generate_uuid4();
		delete_transient( $this->key( $token ) );
		set_transient( $this->key( $next ), $state, self::TTL );
		return $next;
	}
}
