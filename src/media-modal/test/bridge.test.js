/**
 * SMCStylus Media Manager – Tests for the media modal bridge, using Backbone-shaped fakes.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

/**
 * Bridge installer tests against Backbone-shaped FAKES — the real wp.media
 * integration is human-eyes territory (Task 20); here we verify the
 * install/guard/chaining mechanics that do not need wp.media at all.
 */
import { act } from 'react';
import { dispatch } from '@wordpress/data';

import { registerFoldersStore, STORE_NAME } from '../../store';
import { installMediaModalBridge, installUploaderTargetWiring } from '../bridge';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn( () => Promise.resolve( { tree: null } ) ),
} ) );

global.IS_REACT_ACT_ENVIRONMENT = true;

const TARGET_FIELD = 'smc__media_manager_target_folder';

/**
 * Minimal Backbone-alike: extend() copies statics onto the child (the
 * double-install guard relies on exactly that Backbone behavior).
 */
function fakeBackboneClass() {
	function Base() {}
	Base.extend = function ( protoProps, staticProps ) {
		const Parent = this;
		function Child() {}
		Object.assign( Child, Parent, staticProps );
		Child.prototype = Object.create( Parent.prototype );
		Object.assign( Child.prototype, protoProps );
		return Child;
	};
	return Base;
}

function windowWithBrowser( Base, config = { modalUi: true } ) {
	return {
		SMC__MediaManagerConfig: config,
		wp: { media: { view: { AttachmentsBrowser: Base } } },
	};
}

beforeAll( () => {
	registerFoldersStore();
} );

describe( 'installMediaModalBridge', () => {
	it( 'reassigns AttachmentsBrowser to a subclass and installs only once', () => {
		const Base = fakeBackboneClass();
		const win = windowWithBrowser( Base );

		expect( installMediaModalBridge( win ) ).toBe( true );

		const Bridged = win.wp.media.view.AttachmentsBrowser;
		expect( Bridged ).not.toBe( Base );
		expect( new Bridged() ).toBeInstanceOf( Base );
		expect( Bridged.smc__folderFilterBridged ).toBe( true );

		// Second evaluation: the static flag (inherited by any further
		// subclass through Backbone extend) refuses a double install.
		expect( installMediaModalBridge( win ) ).toBe( false );
		expect( win.wp.media.view.AttachmentsBrowser ).toBe( Bridged );
	} );

	it( 'no-ops when the kill-switch is off or wp.media is missing', () => {
		const Base = fakeBackboneClass();
		const win = windowWithBrowser( Base, { modalUi: false } );

		expect( installMediaModalBridge( win ) ).toBe( false );
		expect( win.wp.media.view.AttachmentsBrowser ).toBe( Base );

		expect( installMediaModalBridge( { wp: {} } ) ).toBe( false );
		expect( installMediaModalBridge( undefined ) ).toBe( false );
	} );

	it( 'createToolbar chains the original, mounts into the toolbar, dispose unmounts and chains', async () => {
		const Base = fakeBackboneClass();
		const originalCreateToolbar = jest.fn();
		const originalDispose = jest.fn( () => 'original-dispose-result' );
		Base.prototype.createToolbar = originalCreateToolbar;
		Base.prototype.dispose = originalDispose;

		const win = windowWithBrowser( Base );
		installMediaModalBridge( win );

		const Bridged = win.wp.media.view.AttachmentsBrowser;
		const instance = new Bridged();
		instance.collection = { props: { get: () => undefined } };
		instance.toolbar = { el: document.createElement( 'div' ) };
		document.body.appendChild( instance.toolbar.el );

		await act( async () => {
			instance.createToolbar( 'arg1', 'arg2' );
		} );

		expect( originalCreateToolbar ).toHaveBeenCalledWith( 'arg1', 'arg2' );

		const mountNode = instance.toolbar.el.querySelector(
			'.smc__media-manager__modal-filter'
		);
		expect( mountNode ).not.toBeNull();
		expect( mountNode.querySelectorAll( 'select' ) ).toHaveLength( 2 );
		expect( instance.smc__root ).toBeTruthy();

		let disposeResult;
		act( () => {
			disposeResult = instance.dispose();
		} );
		expect( originalDispose ).toHaveBeenCalled();
		expect( disposeResult ).toBe( 'original-dispose-result' );
		expect( instance.smc__root ).toBeNull();
		expect( mountNode.querySelectorAll( 'select' ) ).toHaveLength( 0 );

		instance.toolbar.el.remove();
	} );

	it( 'createToolbar survives a missing toolbar silently', () => {
		const Base = fakeBackboneClass();
		Base.prototype.createToolbar = jest.fn();
		const win = windowWithBrowser( Base );
		installMediaModalBridge( win );

		const instance = new win.wp.media.view.AttachmentsBrowser();
		expect( () => instance.createToolbar() ).not.toThrow();
		expect( instance.smc__root ).toBeUndefined();
	} );
} );

describe( 'installUploaderTargetWiring', () => {
	function fakeUploaderWindow() {
		function Uploader() {}
		Uploader.prototype.init = jest.fn();
		return {
			SMC__MediaManagerConfig: { modalUi: true },
			wp: { Uploader },
		};
	}

	afterEach( () => {
		dispatch( STORE_NAME ).setTargetFolder( null );
	} );

	it( 'patches init once and flags the prototype', () => {
		const win = fakeUploaderWindow();
		const originalInit = win.wp.Uploader.prototype.init;

		expect( installUploaderTargetWiring( win ) ).toBe( true );
		expect( win.wp.Uploader.prototype.init ).not.toBe( originalInit );
		expect( win.wp.Uploader.prototype.smc__targetFolderPatched ).toBe(
			true
		);

		const patchedInit = win.wp.Uploader.prototype.init;
		expect( installUploaderTargetWiring( win ) ).toBe( false );
		expect( win.wp.Uploader.prototype.init ).toBe( patchedInit );
	} );

	it( 'respects the kill-switch and a missing wp.Uploader', () => {
		const win = fakeUploaderWindow();
		win.SMC__MediaManagerConfig = { modalUi: false };
		expect( installUploaderTargetWiring( win ) ).toBe( false );

		expect( installUploaderTargetWiring( { wp: {} } ) ).toBe( false );
		expect( installUploaderTargetWiring( undefined ) ).toBe( false );
	} );

	it( 'BeforeUpload attaches the store target as multipart param, removes it when unset', () => {
		const win = fakeUploaderWindow();
		const originalInit = win.wp.Uploader.prototype.init;
		installUploaderTargetWiring( win );

		const handlers = {};
		const instance = new win.wp.Uploader();
		instance.uploader = {
			bind: ( event, callback ) => {
				handlers[ event ] = callback;
			},
		};

		instance.init( 'a', 'b' );
		expect( originalInit ).toHaveBeenCalledWith( 'a', 'b' );
		expect( typeof handlers.BeforeUpload ).toBe( 'function' );

		const up = { settings: { multipart_params: { existing: 'kept' } } };

		dispatch( STORE_NAME ).setTargetFolder( 5 );
		handlers.BeforeUpload( up );
		expect( up.settings.multipart_params[ TARGET_FIELD ] ).toBe( '5' );
		expect( up.settings.multipart_params.existing ).toBe( 'kept' );

		// Root (0) is a valid explicit target.
		dispatch( STORE_NAME ).setTargetFolder( 0 );
		handlers.BeforeUpload( up );
		expect( up.settings.multipart_params[ TARGET_FIELD ] ).toBe( '0' );

		// Default location: the param must be REMOVED, not left stale.
		dispatch( STORE_NAME ).setTargetFolder( null );
		handlers.BeforeUpload( up );
		expect(
			up.settings.multipart_params[ TARGET_FIELD ]
		).toBeUndefined();
		expect( up.settings.multipart_params.existing ).toBe( 'kept' );

		// Missing multipart_params object: created, not crashed on.
		dispatch( STORE_NAME ).setTargetFolder( 7 );
		const bare = { settings: {} };
		handlers.BeforeUpload( bare );
		expect( bare.settings.multipart_params[ TARGET_FIELD ] ).toBe( '7' );
	} );
} );
