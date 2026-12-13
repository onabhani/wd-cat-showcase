/**
 * Frontend behaviour for the category showcase:
 *
 *  1. Switch sub-category tabs in place (no page reload). Clicking a
 *     `.wdcs__child` fetches that category's grid from the public REST endpoint
 *     and swaps `.wdcs__products`, then fires `wood-images-loaded` so Woodmart
 *     re-inits product hovers/swatches and the DM cart stepper re-binds. Chips
 *     keep their href, so without JS (or on error) they navigate normally.
 *
 *  2. Edge-fade affordance on the chips row: the native scrollbar is hidden
 *     (CSS); JS toggles fade masks on whichever side still has hidden chips.
 *     Geometry-based (first/last child vs container) so it is correct in RTL.
 */
( function () {
	'use strict';

	function restRoot() {
		var link = document.querySelector( 'link[rel="https://api.w.org/"]' );
		if ( link && link.href ) {
			return link.href.replace( /\/$/, '' ) + '/';
		}
		return ( window.location.origin || '' ) + '/wp-json/';
	}

	var ROOT = restRoot();

	function reinit() {
		// Woodmart + DM cart stepper both listen to this on ajax product reload.
		if ( window.jQuery ) {
			window.jQuery( document.body ).trigger( 'wood-images-loaded' );
		} else {
			document.body.dispatchEvent( new Event( 'wood-images-loaded' ) );
		}
	}

	function makeFader( nav ) {
		function update() {
			var kids = nav.children;
			if ( ! kids.length ) {
				return;
			}
			var cr    = nav.getBoundingClientRect();
			var first = kids[ 0 ].getBoundingClientRect();
			var last  = kids[ kids.length - 1 ].getBoundingClientRect();
			var leftMost  = Math.min( first.left, last.left );
			var rightMost = Math.max( first.right, last.right );
			nav.classList.toggle( 'wdcs--fade-l', ( cr.left - leftMost ) > 2 );
			nav.classList.toggle( 'wdcs--fade-r', ( rightMost - cr.right ) > 2 );
		}

		var ticking = false;
		function onScroll() {
			if ( ticking ) {
				return;
			}
			ticking = true;
			window.requestAnimationFrame( function () {
				update();
				ticking = false;
			} );
		}

		nav.addEventListener( 'scroll', onScroll, { passive: true } );
		window.addEventListener( 'resize', onScroll, { passive: true } );
		window.addEventListener( 'load', update );
		update();
		return update;
	}

	function init( section ) {
		var nav  = section.querySelector( '.wdcs__children' );
		var grid = section.querySelector( '.wdcs__products' );
		if ( ! nav ) {
			return;
		}

		var refreshFades = makeFader( nav );

		if ( ! grid ) {
			return;
		}

		var block = section.id || '';
		var count   = parseInt( section.getAttribute( 'data-count' ) || '4', 10 ) || 4;
		var spacing = section.getAttribute( 'data-spacing' ) || '16';
		var select  = {};
		try {
			select = JSON.parse( section.getAttribute( 'data-select' ) || '{}' ) || {};
		} catch ( err ) {
			select = {};
		}

		nav.addEventListener( 'click', function ( e ) {
			var chip = e.target.closest( '.wdcs__child' );
			if ( ! chip || ! nav.contains( chip ) ) {
				return;
			}

			var cat = chip.getAttribute( 'data-category' );
			if ( ! cat ) {
				return; // no id -> let the link work normally.
			}

			// Ctrl/Cmd/Shift/Alt or non-primary clicks keep the browser's own link behavior.
			if ( e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ) {
				return;
			}

			e.preventDefault();

			if ( chip.classList.contains( 'wdcs__child--active' ) || grid.getAttribute( 'aria-busy' ) === 'true' ) {
				return;
			}

			var mode = chip.getAttribute( 'data-mode' ) === 'random' ? 'random' : 'best';

			var actives = nav.querySelectorAll( '.wdcs__child--active' );
			for ( var i = 0; i < actives.length; i++ ) {
				actives[ i ].classList.remove( 'wdcs__child--active' );
			}
			chip.classList.add( 'wdcs__child--active' );

			grid.setAttribute( 'aria-busy', 'true' );
			grid.classList.add( 'wdcs--loading' );

			// Plain permalinks give a root like "/?rest_route=/", which already has a query string.
			var sep = ROOT.indexOf( '?' ) === -1 ? '?' : '&';
			var url = ROOT + 'wdcs/v1/products' + sep + 'category=' + encodeURIComponent( cat ) +
				'&mode=' + encodeURIComponent( mode ) +
				'&count=' + encodeURIComponent( count ) +
				'&spacing=' + encodeURIComponent( spacing ) +
				'&source=' + encodeURIComponent( select.productSource || 'bestselling' ) +
				'&orderby=' + encodeURIComponent( select.orderby || 'popularity' ) +
				'&order=' + encodeURIComponent( select.order || 'DESC' ) +
				'&instock=' + ( select.hideOutOfStock === false ? '0' : '1' ) +
				'&block=' + encodeURIComponent( block );

			fetch( url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( data ) {
					if ( data && typeof data.html === 'string' && data.html !== '' ) {
						grid.innerHTML = data.html;
						reinit();
					} else if ( chip.href ) {
						window.location.href = chip.href;
					}
				} )
				.catch( function () {
					if ( chip.href ) {
						window.location.href = chip.href;
					}
				} )
				.then( function () {
					grid.removeAttribute( 'aria-busy' );
					grid.classList.remove( 'wdcs--loading' );
				} );
		} );
	}

	function boot() {
		var sections = document.querySelectorAll( '.wdcs' );
		for ( var i = 0; i < sections.length; i++ ) {
			init( sections[ i ] );
		}
	}

	if ( document.readyState !== 'loading' ) {
		boot();
	} else {
		document.addEventListener( 'DOMContentLoaded', boot );
	}
} )();
