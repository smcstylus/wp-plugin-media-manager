/**
 * SMCStylus Media Manager – End-to-end tests for the folder workflow.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

const { test, expect } = require( '@playwright/test' );

const USERNAME = process.env.SMC_E2E_USER;
const PASSWORD = process.env.SMC_E2E_PASSWORD;
const PNG = Buffer.from(
	'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
	'base64'
);

async function login( page ) {
	await page.goto( '/wp-login.php' );
	await page.locator( '#user_login' ).fill( USERNAME );
	await page.locator( '#user_pass' ).fill( PASSWORD );
	await page.locator( '#wp-submit' ).click();
	await expect( page.locator( '#wpadminbar' ) ).toBeVisible();
}

async function rest( page, path, options = {} ) {
	return page.evaluate(
		async ( { path: requestPath, options: requestOptions } ) => {
			const nonce = window.wpApiSettings?.nonce;
			const response = await fetch( requestPath, {
				credentials: 'same-origin',
				...requestOptions,
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': nonce,
					...( requestOptions.headers || {} ),
				},
			} );
			const body = await response.json();
			if ( ! response.ok ) {
				throw new Error( `${ response.status }: ${ body.message || body.code }` );
			}
			return body;
		},
		{ path, options }
	);
}

test( 'media folders, modal upload, move, rollback and editor integrations', async ( { page } ) => {
	test.skip( ! USERNAME || ! PASSWORD, 'Set SMC_E2E_USER and SMC_E2E_PASSWORD for an isolated local test account.' );

	const token = Date.now().toString( 36 );
	const sourceName = `SMC E2E Source ${ token }`;
	const targetName = `SMC E2E Target ${ token }`;
	let sourceFolder;
	let targetFolder;
	let attachmentId;

	await login( page );
	await page.goto( '/wp-admin/upload.php?mode=list' );
	await expect( page.getByRole( 'heading', { name: 'Media Library' } ) ).toBeVisible();
	await expect( page.getByRole( 'heading', { name: 'Folders' } ) ).toBeVisible();

	const listPanel = await page.locator( '#smc__media-manager-root' ).boundingBox();
	const listTable = await page.locator( '.wp-list-table' ).boundingBox();
	expect( listPanel.x ).toBeLessThan( listTable.x );
	expect( Math.abs( listPanel.y - listTable.y ) ).toBeLessThan( 80 );

	try {
		sourceFolder = await rest( page, '/wp-json/smcstylus-media-manager/v1/folders', {
			method: 'POST',
			body: JSON.stringify( { parent_id: 0, name: sourceName } ),
		} );
		targetFolder = await rest( page, '/wp-json/smcstylus-media-manager/v1/folders', {
			method: 'POST',
			body: JSON.stringify( { parent_id: 0, name: targetName } ),
		} );

		await page.reload();
		await expect( page.getByRole( 'button', { name: sourceName } ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: targetName } ) ).toBeVisible();

		await page.evaluate( () => window.wp.media( { title: 'SMC E2E Upload', multiple: false } ).open() );
		await page.getByRole( 'tab', { name: 'Media Library' } ).click();
		await expect( page.getByLabel( 'Filter by media folder' ) ).toBeVisible();
		await page.getByLabel( 'Upload to folder' ).selectOption( String( sourceFolder.id ) );
		await page.getByRole( 'tab', { name: 'Upload files' } ).click();
		await page.locator( '.media-modal input[type="file"]' ).setInputFiles( {
			name: `smc-e2e-${ token }.png`,
			mimeType: 'image/png',
			buffer: PNG,
		} );
		await page.getByRole( 'tab', { name: 'Media Library' } ).click();
		const uploadedAttachment = page.getByRole( 'checkbox', { name: `smc-e2e-${ token }`, exact: true } );
		await expect( uploadedAttachment ).toBeVisible( { timeout: 30_000 } );
		attachmentId = Number( await uploadedAttachment.getAttribute( 'data-id' ) );

		expect( attachmentId ).toBeGreaterThan( 0 );

		await page.locator( '.media-modal-close' ).click();
		await page.goto( '/wp-admin/upload.php?mode=grid' );
		await expect( page.getByRole( 'button', { name: targetName } ) ).toBeVisible( { timeout: 30_000 } );
		await page.getByRole( 'button', { name: 'All folders' } ).click();
		await expect( page.locator( `.attachment[data-id="${ attachmentId }"]` ) ).toBeVisible( { timeout: 30_000 } );

		await page.evaluate( ( { id, destination } ) => {
			const source = document.querySelector( `.attachment[data-id="${ id }"]` );
			const target = [ ...document.querySelectorAll( '.smc__media-manager__row' ) ]
				.find( ( row ) => row.querySelector( '.smc__media-manager__name' )?.textContent.trim() === destination );
			const transfer = new DataTransfer();
			transfer.setData( 'application/x-smc-attachment-ids', JSON.stringify( [ id ] ) );
			source.dispatchEvent( new DragEvent( 'dragstart', { bubbles: true, dataTransfer: transfer } ) );
			target.dispatchEvent( new DragEvent( 'dragover', { bubbles: true, cancelable: true, dataTransfer: transfer } ) );
			target.dispatchEvent( new DragEvent( 'drop', { bubbles: true, cancelable: true, dataTransfer: transfer } ) );
		}, { id: attachmentId, destination: targetName } );

		const rollbackButton = page.getByRole( 'button', { name: 'Rollback' } );
		await expect( rollbackButton ).toBeVisible( { timeout: 30_000 } );
		await rollbackButton.evaluate( ( button ) => button.click() );
		await expect( page.getByText( /Rollback: 1 rolled back, 0 failed/ ) ).toBeVisible( { timeout: 30_000 } );

		for ( const adminPath of [ '/wp-admin/post-new.php', '/wp-admin/post-new.php?post_type=product' ] ) {
			await page.goto( adminPath );
			await page.waitForFunction( () => !! window.wp?.media );
			await page.evaluate( () => window.wp.media( { title: 'SMC E2E Modal', multiple: false } ).open() );
			await page.getByRole( 'tab', { name: 'Media Library' } ).click();
			await expect( page.getByLabel( 'Filter by media folder' ) ).toBeVisible();
			await expect( page.getByLabel( 'Upload to folder' ) ).toBeVisible();
			await page.locator( '.media-modal-close' ).click();
		}
	} finally {
		await page.goto( '/wp-admin/upload.php' );
		if ( attachmentId ) {
			await rest( page, `/wp-json/wp/v2/media/${ attachmentId }?force=true`, { method: 'DELETE' } ).catch( () => {} );
		}
		for ( const folder of [ targetFolder, sourceFolder ] ) {
			if ( folder?.id ) {
				await rest( page, `/wp-json/smcstylus-media-manager/v1/folders/${ folder.id }`, { method: 'DELETE' } ).catch( () => {} );
			}
		}
	}
} );
