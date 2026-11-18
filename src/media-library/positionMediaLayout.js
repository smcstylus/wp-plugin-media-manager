/**
 * SMCStylus Media Manager – Positions the folder panel next to the Media Library list or grid.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

const LIST_LAYOUT_CLASS = 'smc__media-manager__list-layout';
const LIST_CONTENT_CLASS = 'smc__media-manager__list-content';
const GRID_LAYOUT_CLASS = 'smc__media-manager__grid-layout';
const POSITIONED_CLASS = 'is-positioned';
const gridObservers = new WeakMap();

/**
 * Keep the Media Library heading and filters full width, then place the
 * folder panel beside list rows or thumbnails.
 *
 * @param {HTMLElement} rootElement React mount point.
 * @param {Document}    doc         Injectable document for tests.
 * @return {boolean} Whether a layout was installed synchronously.
 */
export function positionMediaLayout( rootElement, doc = document ) {
	if ( ! rootElement ) {
		return false;
	}

	if (
		doc
			.querySelector(
				`.${ LIST_LAYOUT_CLASS }, .${ GRID_LAYOUT_CLASS }`
			)
			?.contains( rootElement )
	) {
		return true;
	}

	if ( installListLayout( rootElement, doc ) ) {
		return true;
	}

	if ( installGridLayout( rootElement, doc ) ) {
		return true;
	}

	observeGridLayout( rootElement, doc );
	return false;
}

function installListLayout( rootElement, doc ) {
	const form = doc.getElementById( 'posts-filter' );
	const topNav = form?.querySelector( '.tablenav.top' );
	const table = form?.querySelector( 'table.wp-list-table' );
	const bottomNav = form?.querySelector( '.tablenav.bottom' );

	if ( ! form || ! topNav || ! table ) {
		return false;
	}

	const layout = doc.createElement( 'div' );
	layout.className = LIST_LAYOUT_CLASS;

	const listContent = doc.createElement( 'div' );
	listContent.className = LIST_CONTENT_CLASS;

	form.insertBefore( layout, topNav );
	layout.appendChild( rootElement );
	layout.appendChild( listContent );
	listContent.appendChild( topNav );
	listContent.appendChild( table );
	if ( bottomNav ) {
		listContent.appendChild( bottomNav );
	}

	rootElement.classList.add( POSITIONED_CLASS );
	return true;
}

function installGridLayout( rootElement, doc ) {
	const browser = doc.querySelector(
		'#wp-media-grid .attachments-browser'
	);
	const toolbar = browser?.querySelector( ':scope > .media-toolbar' );
	const attachments = browser?.querySelector(
		':scope > .attachments-wrapper'
	);

	if ( ! browser || ! toolbar || ! attachments ) {
		return false;
	}

	const layout = doc.createElement( 'div' );
	layout.className = GRID_LAYOUT_CLASS;
	browser.insertBefore( layout, attachments );
	layout.appendChild( rootElement );
	layout.appendChild( attachments );
	rootElement.classList.add( POSITIONED_CLASS );

	const observer = gridObservers.get( rootElement );
	observer?.disconnect();
	gridObservers.delete( rootElement );
	doc.defaultView?.dispatchEvent( new doc.defaultView.Event( 'resize' ) );
	return true;
}

function observeGridLayout( rootElement, doc ) {
	const grid = doc.getElementById( 'wp-media-grid' );
	const Observer = doc.defaultView?.MutationObserver;

	if ( ! grid || ! Observer || gridObservers.has( rootElement ) ) {
		return;
	}

	const observer = new Observer( () => {
		installGridLayout( rootElement, doc );
	} );
	observer.observe( grid, { childList: true, subtree: true } );
	gridObservers.set( rootElement, observer );
}
