/**
 * SMCStylus Media Manager – Tests for the operations panel.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

import { act } from 'react';
import { createElement, createRoot } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';

import OperationsPanel from '../OperationsPanel';

jest.mock( '@wordpress/data', () => ( {
	useSelect: jest.fn(),
	useDispatch: jest.fn(),
} ) );

global.IS_REACT_ACT_ENVIRONMENT = true;

describe( 'OperationsPanel reference rewrite controls', () => {
	let container;
	let root;
	let operation;
	let controls;

	function mount() {
		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				getActiveOperation: () => operation,
			} ) )
		);
		controls = {
			cancelOperation: jest.fn(),
			resumeOperation: jest.fn( () => Promise.resolve() ),
			rollbackOperation: jest.fn(),
			setActiveOperation: jest.fn(),
		};
		useDispatch.mockReturnValue( controls );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		act( () => {
			root = createRoot( container );
			root.render( <OperationsPanel /> );
		} );
	}

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
		jest.clearAllMocks();
	} );

	it( 'shows rewrite planning progress and safe cancellation', () => {
		operation = {
			id: 'rewrite-1',
			type: 'reference_rewrite',
			status: 'in_progress',
			phase: 'planning',
			total: 10,
			processed: 4,
			percent: 40,
			done: false,
			cancellable: true,
			counts: {},
			error: null,
		};
		mount();

		expect(
			container.querySelector(
				'.smc__media-manager__operations-title'
			).textContent
		).toBe( 'URL rewrite' );
		expect( container.textContent ).toContain(
			'Planning references… 4 / 10'
		);
		const cancel = Array.from( container.querySelectorAll( 'button' ) ).find(
			( button ) => 'Cancel' === button.textContent
		);
		act( () => cancel.click() );
		expect( controls.cancelOperation ).toHaveBeenCalledWith( 'rewrite-1' );
	} );

	it( 'resumes the same stalled rewrite operation', async () => {
		operation = {
			id: 'rewrite-2',
			type: 'reference_rewrite',
			status: 'in_progress',
			phase: 'applying',
			total: 10,
			processed: 5,
			percent: 50,
			done: false,
			cancellable: true,
			counts: { completed: 5 },
			error: { code: 'smc__operation_stalled', message: 'stalled' },
		};
		mount();

		const resume = Array.from( container.querySelectorAll( 'button' ) ).find(
			( button ) => 'Resume' === button.textContent
		);
		await act( async () => resume.click() );
		expect( controls.resumeOperation ).toHaveBeenCalledWith( 'rewrite-2' );
	} );
} );
