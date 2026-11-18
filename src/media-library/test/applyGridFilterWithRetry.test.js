/**
 * SMCStylus Media Manager – Tests for the apply grid filter with retry.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

import { applyGridFilterWithRetry } from '../applyGridFilterWithRetry';

jest.useFakeTimers();

describe( 'applyGridFilterWithRetry', () => {
	it( 'stops on first success without scheduling retries', () => {
		const apply = jest.fn( () => true );

		applyGridFilterWithRetry( apply, { tries: 5, interval: 200 } );
		jest.advanceTimersByTime( 2000 );

		expect( apply ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'retries until the frame is ready, then stops', () => {
		const apply = jest
			.fn()
			.mockReturnValueOnce( false )
			.mockReturnValueOnce( false )
			.mockReturnValue( true );
		const onGiveUp = jest.fn();

		applyGridFilterWithRetry( apply, { tries: 10, interval: 200, onGiveUp } );
		jest.advanceTimersByTime( 5000 );

		expect( apply ).toHaveBeenCalledTimes( 3 );
		expect( onGiveUp ).not.toHaveBeenCalled();
	} );

	it( 'gives up after the configured attempts and calls the fallback once', () => {
		const apply = jest.fn( () => false );
		const onGiveUp = jest.fn();

		applyGridFilterWithRetry( apply, { tries: 5, interval: 200, onGiveUp } );
		jest.advanceTimersByTime( 5000 );

		expect( apply ).toHaveBeenCalledTimes( 5 );
		expect( onGiveUp ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'tolerates a missing onGiveUp on the give-up path', () => {
		const apply = jest.fn( () => false );

		applyGridFilterWithRetry( apply, { tries: 3, interval: 200 } );

		expect( () => jest.advanceTimersByTime( 2000 ) ).not.toThrow();
		expect( apply ).toHaveBeenCalledTimes( 3 );
	} );

	it( 'cancel stops pending retries and prevents the fallback', () => {
		const apply = jest.fn( () => false );
		const onGiveUp = jest.fn();

		const cancel = applyGridFilterWithRetry( apply, {
			tries: 5,
			interval: 200,
			onGiveUp,
		} );
		jest.advanceTimersByTime( 300 );
		cancel();
		jest.advanceTimersByTime( 5000 );

		expect( onGiveUp ).not.toHaveBeenCalled();
		expect( apply.mock.calls.length ).toBeLessThan( 5 );
	} );
} );
