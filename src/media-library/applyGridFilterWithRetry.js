/**
 * SMCStylus Media Manager – Retry driver for applying the grid folder filter on page load.
 *
 * On a grid-mode reload the initial `query-attachments` request carries no
 * folder param (the grid bypasses pre_get_posts), so the filter must be
 * pushed into the live Backbone collection — but `wp.media.frame` boots
 * asynchronously after our bundle runs. This helper calls `apply` until it
 * reports success, polling on an interval, and invokes `onGiveUp` exactly
 * once when the attempts are exhausted so the caller can clear any visual
 * selection instead of showing a filter that is not actually applied.
 *
 * @param {Function} apply              Attempt the filter; returns true on success.
 * @param {Object}   options            Options.
 * @param {number}   options.tries      Total attempts, including the immediate one.
 * @param {number}   options.interval   Milliseconds between attempts.
 * @param {Function} [options.onGiveUp] Called once when every attempt failed.
 * @return {Function} Cancel function: stops pending retries (and the fallback).
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */
export function applyGridFilterWithRetry(
	apply,
	{ tries = 25, interval = 200, onGiveUp } = {}
) {
	if ( apply() ) {
		return () => {};
	}

	let attempts = 1;
	const timer = setInterval( () => {
		attempts++;

		if ( apply() ) {
			clearInterval( timer );
			return;
		}

		if ( attempts >= tries ) {
			clearInterval( timer );
			if ( onGiveUp ) {
				onGiveUp();
			}
		}
	}, interval );

	return () => clearInterval( timer );
}
