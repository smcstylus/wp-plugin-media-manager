/**
 * SMCStylus Media Manager – Tests for the position media layout.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

import { positionMediaLayout } from '../positionMediaLayout';

describe( 'positionMediaLayout', () => {
	afterEach( () => {
		document.body.className = '';
		document.body.innerHTML = '';
	} );

	it( 'keeps filters full width and groups the panel with list controls', () => {
		document.body.innerHTML = `
			<div id="smc__media-manager-root"></div>
			<div class="wrap">
				<form id="posts-filter">
					<div class="wp-filter">Filters</div>
					<div class="tablenav top">Bulk actions</div>
					<table class="wp-list-table"><tbody><tr><td>File</td></tr></tbody></table>
					<div class="tablenav bottom">Bottom actions</div>
				</form>
			</div>
		`;

		const root = document.getElementById( 'smc__media-manager-root' );

		expect( positionMediaLayout( root ) ).toBe( true );

		const form = document.getElementById( 'posts-filter' );
		const layout = form.querySelector(
			'.smc__media-manager__list-layout'
		);
		const content = layout.querySelector(
			'.smc__media-manager__list-content'
		);

		expect( form.firstElementChild.className ).toBe( 'wp-filter' );
		expect( layout.firstElementChild ).toBe( root );
		expect( content.children ).toEqual(
			expect.objectContaining( { length: 3 } )
		);
		expect( content.firstElementChild.className ).toContain( 'top' );
		expect( root.classList.contains( 'is-positioned' ) ).toBe( true );
	} );

	it( 'is idempotent after the list layout is installed', () => {
		document.body.innerHTML = `
			<div id="smc__media-manager-root"></div>
			<form id="posts-filter">
				<div class="tablenav top"></div>
				<table class="wp-list-table"></table>
				<div class="tablenav bottom"></div>
			</form>
		`;
		const root = document.getElementById( 'smc__media-manager-root' );

		expect( positionMediaLayout( root ) ).toBe( true );
		expect( positionMediaLayout( root ) ).toBe( true );
		expect(
			document.querySelectorAll( '.smc__media-manager__list-layout' )
		).toHaveLength( 1 );
	} );

	it( 'keeps the grid toolbar full width and groups the panel with thumbnails', () => {
		document.body.innerHTML = `
			<div id="smc__media-manager-root"></div>
			<div id="wp-media-grid">
				<h1>Media Library</h1>
				<div class="attachments-browser">
					<div class="media-toolbar">Filters</div>
					<h2>Media items</h2>
					<div class="attachments-wrapper">Thumbnails</div>
				</div>
			</div>
		`;
		const root = document.getElementById( 'smc__media-manager-root' );

		expect( positionMediaLayout( root ) ).toBe( true );

		const browser = document.querySelector( '.attachments-browser' );
		const layout = browser.querySelector(
			'.smc__media-manager__grid-layout'
		);
		expect( browser.firstElementChild.className ).toBe( 'media-toolbar' );
		expect( layout.firstElementChild ).toBe( root );
		expect( layout.lastElementChild.className ).toBe(
			'attachments-wrapper'
		);
		expect( root.classList.contains( 'is-positioned' ) ).toBe( true );
	} );

	it( 'waits for Backbone to build the thumbnail browser', async () => {
		document.body.innerHTML =
			'<div id="smc__media-manager-root"></div><div id="wp-media-grid"><h1>Media Library</h1></div>';
		const root = document.getElementById( 'smc__media-manager-root' );

		expect( positionMediaLayout( root ) ).toBe( false );
		expect( root.classList.contains( 'is-positioned' ) ).toBe( false );

		document.getElementById( 'wp-media-grid' ).insertAdjacentHTML(
			'beforeend',
			`<div class="attachments-browser">
				<div class="media-toolbar">Filters</div>
				<div class="attachments-wrapper">Thumbnails</div>
			</div>`
		);
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect(
			document.querySelector( '.smc__media-manager__grid-layout' )
		).not.toBeNull();
		expect( root.classList.contains( 'is-positioned' ) ).toBe( true );
	} );
} );
