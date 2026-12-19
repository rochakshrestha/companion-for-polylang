/**
 * Companion for Polylang admin interactions.
 *
 * Progressive enhancement only: every screen and form still works without this file.
 */
( function () {
	'use strict';

	/**
	 * Machine translation: show the Gemini model only for Gemini and update the
	 * provider links as soon as the dropdown changes.
	 */
	const provider = document.getElementById( 'cfpll-mt-provider' );
	if ( provider ) {
		const modelRow = document.getElementById( 'cfpll-mt-model-row' );
		const links = document.querySelector( '.cfpll-mt-links' );
		const updateProvider = () => {
			const prefix = provider.value === 'gemini' ? 'gemini' : 'google';
			if ( modelRow ) {
				modelRow.hidden = prefix !== 'gemini';
			}
			if ( ! links ) {
				return;
			}
			const key = links.querySelector( '.cfpll-mt-link-key' );
			const usage = links.querySelector( '.cfpll-mt-link-usage' );
			const updateLink = ( anchor, name ) => {
				if ( ! anchor ) {
					return;
				}
				const href = links.getAttribute( 'data-' + prefix + '-' + name + '-href' );
				const label = links.getAttribute( 'data-' + prefix + '-' + name + '-label' );
				if ( href ) {
					anchor.setAttribute( 'href', href );
				}
				if ( label ) {
					anchor.textContent = label;
				}
			};
			updateLink( key, 'key' );
			updateLink( usage, 'usage' );
		};
		provider.addEventListener( 'change', updateProvider );
		updateProvider();
	}

	/**
	 * Module cards: live count, card state and On/Off badge while toggling.
	 */
	const moduleInputs = document.querySelectorAll( '.cfpll-module-card input[type="checkbox"]' );
	if ( moduleInputs.length ) {
		const grid = document.querySelector( '.cfpll-module-grid' );
		const onLabel = grid ? grid.getAttribute( 'data-on-label' ) || 'On' : 'On';
		const offLabel = grid ? grid.getAttribute( 'data-off-label' ) || 'Off' : 'Off';
		const updateCounts = () => {
			const enabled = document.querySelectorAll( '.cfpll-module-card input[type="checkbox"]:checked' ).length;
			document.querySelectorAll( '.cfpll-modules-count, .cfpll-stat-modules' ).forEach( ( node ) => {
				const template = node.getAttribute( 'data-template' );
				const total = node.getAttribute( 'data-total' ) || '';
				if ( template ) {
					node.textContent = template
						.replace( '%1$d', String( enabled ) )
						.replace( '%2$d', total );
				}
			} );
		};
		moduleInputs.forEach( ( input ) => {
			input.addEventListener( 'change', () => {
				const card = input.closest( '.cfpll-module-card' );
				const badge = card ? card.querySelector( '.cfpll-state-badge' ) : null;
				if ( card ) {
					card.classList.toggle( 'is-on', input.checked );
					card.classList.toggle( 'is-off', ! input.checked );
				}
				if ( badge ) {
					badge.classList.toggle( 'is-on', input.checked );
					badge.classList.toggle( 'is-off', ! input.checked );
					badge.textContent = input.checked ? onLabel : offLabel;
				}
				updateCounts();
			} );
		} );
	}

	/**
	 * Modules tab: search and category filter.
	 */
	const moduleSearch = document.getElementById( 'cfpll-module-search' );
	const moduleGroup = document.getElementById( 'cfpll-module-group' );
	if ( moduleSearch || moduleGroup ) {
		const noMatch = document.getElementById( 'cfpll-modules-no-match' );
		const filterModules = () => {
			const query = moduleSearch ? moduleSearch.value.trim().toLowerCase() : '';
			const group = moduleGroup ? moduleGroup.value : '';
			let shown = 0;
			document.querySelectorAll( '.cfpll-module-card' ).forEach( ( card ) => {
				const search = ( card.getAttribute( 'data-search' ) || card.textContent || '' ).toLowerCase();
				const matchesQuery = ! query || search.indexOf( query ) !== -1;
				const matchesGroup = ! group || card.getAttribute( 'data-group' ) === group;
				const visible = matchesQuery && matchesGroup;
				card.hidden = ! visible;
				if ( visible ) {
					shown++;
				}
			} );
			if ( noMatch ) {
				noMatch.hidden = shown > 0;
			}
		};
		if ( moduleSearch ) {
			moduleSearch.addEventListener( 'input', filterModules );
			moduleSearch.addEventListener( 'keydown', ( event ) => {
				if ( event.key === 'Enter' ) {
					event.preventDefault();
				}
			} );
		}
		if ( moduleGroup ) {
			moduleGroup.addEventListener( 'change', filterModules );
		}
	}

	/**
	 * Settings forms: unsaved-changes indicator and navigation warning.
	 */
	const forms = document.querySelectorAll( 'form.cfpll-form' );
	if ( forms.length ) {
		forms.forEach( ( form ) => {
			const indicator = form.querySelector( '.cfpll-unsaved' );
			let dirty = false;
			const setDirty = ( value ) => {
				if ( dirty === value ) {
					return;
				}
				dirty = value;
				form.dataset.cfpllDirty = value ? '1' : '0';
				if ( indicator ) {
					indicator.hidden = ! value;
				}
			};
			const onChange = ( event ) => {
				if ( event.target && event.target.closest && event.target.closest( '.cfpll-module-toolbar' ) ) {
					return;
				}
				setDirty( true );
			};
			form.addEventListener( 'input', onChange );
			form.addEventListener( 'change', onChange );
			form.addEventListener( 'submit', () => setDirty( false ) );
		} );
		window.addEventListener( 'beforeunload', ( event ) => {
			let dirty = false;
			document.querySelectorAll( 'form.cfpll-form' ).forEach( ( form ) => {
				if ( form.dataset.cfpllDirty === '1' ) {
					dirty = true;
				}
			} );
			if ( ! dirty ) {
				return;
			}
			event.preventDefault();
			event.returnValue = '';
			return '';
		} );
	}
} )();
