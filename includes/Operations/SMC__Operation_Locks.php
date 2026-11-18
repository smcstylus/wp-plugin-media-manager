<?php
/**
 * SMCStylus Media Manager – Named, auto-expiring operation locks.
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

/**
 * Named auto-expiring operation locks (spec 12.23).
 *
 * Each lock is a single non-autoloaded wp_options row created through
 * `add_option()`. Core's "already exists" refusal is a cache-backed
 * `get_option()` PRE-CHECK, and the actual write is `INSERT … ON DUPLICATE
 * KEY UPDATE` — so two processes racing past the pre-check on a free key
 * can BOTH see `add_option()` return true, the later write silently
 * overwriting the earlier row. acquire() therefore fences every successful
 * add with a read-back straight from the DB: it reports success only while
 * the row still carries its own holder. Last writer wins; the overwritten
 * loser detects the steal and reports failure.
 *
 * Locks carry a TTL and are self-healing: an acquire that collides with an
 * EXPIRED lock deletes the stale row and retries the add exactly once, so a
 * crashed operation can never wedge a folder forever. THE TTL IS THE
 * CONTRACT — once it elapses the lock is reclaimable by anyone, even if the
 * owning operation is still running; healing an over-TTL lock is by design
 * (auto-expiry per spec 12.23). Long operations renew their leases through
 * refresh(). Release is holder-scoped — a caller can only delete a lock it
 * actually owns.
 *
 * Lock NAMES used by the move engine:
 * - `folder:{relative_path}` — one per source dir and one for the
 *   destination dir of a move operation (see NAME_PREFIX_FOLDER).
 * - `folder-structure:{relative_path}` — acquired by folder rename/delete
 *   (see NAME_PREFIX_FOLDER_STRUCTURE).
 */
final class SMC__Operation_Locks {

	/**
	 * Lock name prefix guarding a folder's CONTENTS: acquired for each
	 * source dir and for the destination dir of a move operation.
	 * Full name: `folder:{relative_path}`.
	 */
	public const NAME_PREFIX_FOLDER = 'folder:';

	/**
	 * Lock name prefix guarding a folder's STRUCTURE: acquired by folder
	 * rename and folder delete. Full name: `folder-structure:{relative_path}`.
	 */
	public const NAME_PREFIX_FOLDER_STRUCTURE = 'folder-structure:';

	/** Default lock lifetime in seconds. */
	public const DEFAULT_TTL = 300;

	/** Option-key prefix; the md5 of the lock name is appended. */
	private const OPTION_PREFIX = 'smc__media_manager_lock_';

	/**
	 * Try to take the named lock for $holder.
	 *
	 * @param string $name   Lock name (see NAME_PREFIX_* constants).
	 * @param string $holder Opaque holder id (e.g. operation UUID).
	 * @param int    $ttl    Lifetime in seconds from now. The TTL is the
	 *                       contract: once it elapses the lock becomes
	 *                       reclaimable by anyone, even if the owning
	 *                       operation is still running. Long-running callers
	 *                       refresh the lease before it expires. A value <= 0
	 *                       creates a born-expired lock.
	 * @return bool True when the lock was acquired, false when busy.
	 */
	public function acquire( string $name, string $holder, int $ttl = self::DEFAULT_TTL ): bool {
		$key   = $this->option_key( $name );
		$value = array(
			'holder'  => $holder,
			'expires' => time() + $ttl,
		);

		if ( $this->add_lock_option( $key, $value ) ) {
			return $this->confirm_ownership( $key, $holder );
		}

		// The add was refused against an existing row. Busy — unless that
		// lock already expired, in which case it self-heals (spec 12.23).
		if ( ! $this->has_expired( $this->read_lock_option( $key ) ) ) {
			return false;
		}

		// Re-read straight from the DB immediately before deleting: the
		// first read may be request-cache stale, and healing must never
		// delete a lock a live holder has replaced or refreshed meanwhile.
		wp_cache_delete( $key, 'options' );
		if ( ! $this->has_expired( $this->read_lock_option( $key ) ) ) {
			return false;
		}

		delete_option( $key );

		// Exactly one retry: if another process wins the re-insert race,
		// the lock is legitimately busy again.
		if ( $this->add_lock_option( $key, $value ) ) {
			return $this->confirm_ownership( $key, $holder );
		}

		return false;
	}

	/**
	 * Extend a lock lease only while the same holder still owns the exact
	 * value read. The compare-and-swap prevents a stale worker from
	 * overwriting a replacement lock acquired between its read and write.
	 */
	public function refresh( string $name, string $holder, int $ttl = self::DEFAULT_TTL ): bool {
		global $wpdb;

		$key = $this->option_key( $name );
		wp_cache_delete( $key, 'options' );
		$existing = get_option( $key );
		if ( ! is_array( $existing ) || ( $existing['holder'] ?? null ) !== $holder ) {
			return false;
		}

		$replacement = [
			'holder'  => $holder,
			'expires' => time() + $ttl,
		];
		$updated     = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options}
				 SET option_value = %s
				 WHERE option_name = %s AND option_value = %s",
				maybe_serialize( $replacement ),
				$key,
				maybe_serialize( $existing )
			)
		);
		wp_cache_delete( $key, 'options' );

		return false !== $updated && $this->confirm_ownership( $key, $holder );
	}

	/**
	 * Release the named lock — but only if $holder actually owns it.
	 * Never deletes someone else's lock.
	 */
	public function release( string $name, string $holder ): void {
		$key      = $this->option_key( $name );
		$existing = get_option( $key );

		if ( ! is_array( $existing ) || ( $existing['holder'] ?? null ) !== $holder ) {
			return;
		}

		delete_option( $key );
	}

	/**
	 * Whether the named lock is currently held: present AND unexpired.
	 */
	public function is_locked( string $name ): bool {
		$key = $this->option_key( $name );
		// Straight from the database: a persistent object cache may still hold a lock another process released
		// or took a moment ago, and the two-phase checks below depend on seeing the other side's lock.
		wp_cache_delete( $key, 'options' );
		return ! $this->has_expired( get_option( $key ) );
	}

	/**
	 * Whether a rename or delete holds the structure lock of the folder or of any parent of it.
	 *
	 * @param string $dir Folder path relative to uploads ('' = the uploads root, which has no lock).
	 */
	public function structure_locked_above( string $dir ): bool {
		$path = '';
		foreach ( explode( '/', trim( $dir, '/' ) ) as $segment ) {
			if ( '' === $segment ) {
				continue;
			}
			$path = '' === $path ? $segment : $path . '/' . $segment;
			if ( $this->is_locked( self::NAME_PREFIX_FOLDER_STRUCTURE . $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Post-add fencing against core's `INSERT … ON DUPLICATE KEY UPDATE`:
	 * a concurrent acquire can overwrite the row we just inserted while
	 * still returning true to us. Re-read the row from the DB — dropping
	 * the request-local cache, which still holds our own write — and only
	 * report success while it still carries our holder. Last writer wins;
	 * the loser detects the steal here.
	 */
	private function confirm_ownership( string $key, string $holder ): bool {
		wp_cache_delete( $key, 'options' );
		$current = $this->read_lock_option( $key );

		return is_array( $current ) && ( $current['holder'] ?? null ) === $holder;
	}

	private function option_key( string $name ): string {
		return self::OPTION_PREFIX . md5( $name );
	}

	/** @phpstan-impure */
	private function add_lock_option( string $key, array $value ): bool {
		return add_option( $key, $value, '', false );
	}

	/** @phpstan-impure */
	private function read_lock_option( string $key ): mixed {
		return get_option( $key );
	}

	/**
	 * An absent (false), malformed, or past-`expires` value all count as
	 * expired — anything but a well-formed, still-live lock is reclaimable.
	 *
	 * @param mixed $value Raw option value (false when the option is absent).
	 * @phpstan-impure Time-sensitive by design: a live lock can expire between calls.
	 */
	private function has_expired( $value ): bool {
		if ( ! is_array( $value ) || ! isset( $value['expires'] ) ) {
			return true;
		}

		return (int) $value['expires'] <= time();
	}
}
