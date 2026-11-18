/**
 * SMCStylus Media Manager – Tests for the bridge guard.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

import { shouldActivateBridge, shouldPatchUploader } from '../bridgeGuard';

const winWithBrowser = ( config ) => ( {
	SMC__MediaManagerConfig: config,
	wp: { media: { view: { AttachmentsBrowser: function () {} } } },
} );

describe( 'shouldActivateBridge', () => {
	it( 'activates when the config enables the modal UI and wp.media is present', () => {
		expect(
			shouldActivateBridge( winWithBrowser( { modalUi: true } ) )
		).toBe( true );
	} );

	it( 'activates when the config global is absent (kill-switch defaults to on)', () => {
		expect( shouldActivateBridge( winWithBrowser( undefined ) ) ).toBe(
			true
		);
	} );

	it( 'refuses when modalUi is explicitly false', () => {
		expect(
			shouldActivateBridge( winWithBrowser( { modalUi: false } ) )
		).toBe( false );
	} );

	it( 'refuses when wp.media.view.AttachmentsBrowser is missing', () => {
		expect(
			shouldActivateBridge( {
				SMC__MediaManagerConfig: { modalUi: true },
			} )
		).toBe( false );
		expect(
			shouldActivateBridge( {
				SMC__MediaManagerConfig: { modalUi: true },
				wp: { media: { view: {} } },
			} )
		).toBe( false );
	} );

	it( 'refuses on a missing window', () => {
		expect( shouldActivateBridge( undefined ) ).toBe( false );
	} );
} );

describe( 'shouldPatchUploader', () => {
	const winWithUploader = ( config, proto = {} ) => ( {
		SMC__MediaManagerConfig: config,
		wp: { Uploader: { prototype: proto } },
	} );

	it( 'patches when the modal UI is enabled and wp.Uploader exists', () => {
		expect(
			shouldPatchUploader( winWithUploader( { modalUi: true } ) )
		).toBe( true );
		expect( shouldPatchUploader( winWithUploader( undefined ) ) ).toBe(
			true
		);
	} );

	it( 'refuses when modalUi is explicitly false', () => {
		expect(
			shouldPatchUploader( winWithUploader( { modalUi: false } ) )
		).toBe( false );
	} );

	it( 'refuses when wp.Uploader is missing', () => {
		expect(
			shouldPatchUploader( {
				SMC__MediaManagerConfig: { modalUi: true },
				wp: {},
			} )
		).toBe( false );
		expect( shouldPatchUploader( undefined ) ).toBe( false );
	} );

	it( 'refuses when the prototype is already patched (double-patch guard)', () => {
		expect(
			shouldPatchUploader(
				winWithUploader(
					{ modalUi: true },
					{ smc__targetFolderPatched: true }
				)
			)
		).toBe( false );
	} );
} );
