/**
 * SMCStylus Media Manager – Tests for the folder header middleware.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

import { createFolderHeaderMiddleware } from '../folderHeaderMiddleware';

const HEADER = 'X-SMC-Media-Manager-Folder';

describe( 'createFolderHeaderMiddleware', () => {
	const run = ( target, options ) => {
		const next = jest.fn( ( forwarded ) => forwarded );
		createFolderHeaderMiddleware( () => target )( options, next );
		expect( next ).toHaveBeenCalledTimes( 1 );
		return next.mock.calls[ 0 ][ 0 ];
	};

	it( 'attaches the folder header on POST /wp/v2/media', () => {
		const forwarded = run( 7, {
			method: 'POST',
			path: '/wp/v2/media',
			headers: { 'X-Existing': 'kept' },
		} );
		expect( forwarded.headers[ HEADER ] ).toBe( '7' );
		expect( forwarded.headers[ 'X-Existing' ] ).toBe( 'kept' );
	} );

	it( 'treats Root (0) as a valid explicit target', () => {
		const forwarded = run( 0, { method: 'POST', path: '/wp/v2/media' } );
		expect( forwarded.headers[ HEADER ] ).toBe( '0' );
	} );

	it( 'matches media paths that carry query args', () => {
		const forwarded = run( 3, {
			method: 'POST',
			path: '/wp/v2/media?_locale=user',
		} );
		expect( forwarded.headers[ HEADER ] ).toBe( '3' );
	} );

	it( 'leaves non-media POSTs alone', () => {
		const forwarded = run( 7, { method: 'POST', path: '/wp/v2/posts' } );
		expect( forwarded.headers?.[ HEADER ] ).toBeUndefined();
	} );

	it( 'leaves GET /wp/v2/media alone', () => {
		const forwarded = run( 7, { method: 'GET', path: '/wp/v2/media' } );
		expect( forwarded.headers?.[ HEADER ] ).toBeUndefined();
	} );

	it( 'does nothing when no target folder is set', () => {
		for ( const target of [ null, undefined, -1 ] ) {
			const forwarded = run( target, {
				method: 'POST',
				path: '/wp/v2/media',
			} );
			expect( forwarded.headers?.[ HEADER ] ).toBeUndefined();
		}
	} );

	it( 'survives a selector that throws (silent degradation)', () => {
		const next = jest.fn( ( forwarded ) => forwarded );
		const middleware = createFolderHeaderMiddleware( () => {
			throw new Error( 'store gone' );
		} );
		const options = { method: 'POST', path: '/wp/v2/media' };
		expect( () => middleware( options, next ) ).not.toThrow();
		expect( next ).toHaveBeenCalledWith( options );
	} );
} );
