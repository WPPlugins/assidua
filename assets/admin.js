/**
 * Assidua : comportements des écrans d'administration.
 * - Fiche de session : formations du LMS choisi, filtre et cases des stagiaires.
 * - Réglages : choix du logo dans la médiathèque.
 */
( function () {
	'use strict';

	function ready( fn ) {
		if ( document.readyState !== 'loading' ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	function each( list, fn ) {
		Array.prototype.forEach.call( list, fn );
	}

	/* Fiche de session : n'afficher que les formations du LMS choisi. */
	function sessionLms() {
		var sel = document.getElementById( 'assidua-lms' );
		var lists = document.querySelectorAll( '.assidua-formations' );
		if ( ! sel || lists.length < 2 ) {
			return;
		}
		function show() {
			each( lists, function ( d ) {
				var on = d.getAttribute( 'data-lms' ) === sel.value;
				d.style.display = on ? '' : 'none';
				each( d.querySelectorAll( 'input' ), function ( i ) {
					i.disabled = ! on;
				} );
			} );
		}
		sel.addEventListener( 'change', show );
		show();
	}

	/* Fiche de session : filtre, tout cocher, tout décocher, compteur. */
	function sessionLearners() {
		var box = document.getElementById( 'assidua-stagiaires' );
		var q = document.getElementById( 'assidua-filtre' );
		var n = document.getElementById( 'assidua-compte' );
		if ( ! box || ! q || ! n ) {
			return;
		}
		function count() {
			n.textContent = box.querySelectorAll( 'input:checked' ).length + ' coché(s)';
		}
		function visible() {
			return Array.prototype.filter.call( box.querySelectorAll( 'label' ), function ( l ) {
				return l.style.display !== 'none';
			} );
		}
		function setAll( value ) {
			visible().forEach( function ( l ) {
				l.querySelector( 'input' ).checked = value;
			} );
			count();
		}
		q.addEventListener( 'input', function () {
			var v = q.value.toLowerCase();
			each( box.querySelectorAll( 'label' ), function ( l ) {
				l.style.display = ( l.getAttribute( 'data-q' ) || '' ).indexOf( v ) > -1 ? '' : 'none';
			} );
		} );
		var all = document.getElementById( 'assidua-tous' );
		var none = document.getElementById( 'assidua-aucun' );
		if ( all ) {
			all.addEventListener( 'click', function () { setAll( true ); } );
		}
		if ( none ) {
			none.addEventListener( 'click', function () { setAll( false ); } );
		}
		box.addEventListener( 'change', count );
		count();
	}

	/* Réglages : logo de l'organisme depuis la médiathèque. */
	function settingsLogo() {
		var choose = document.getElementById( 'assidua-logo-choisir' );
		var remove = document.getElementById( 'assidua-logo-retirer' );
		var field = document.getElementById( 'assidua-logo' );
		var preview = document.getElementById( 'assidua-logo-apercu' );
		if ( ! choose || ! field || ! window.wp || ! window.wp.media ) {
			return;
		}
		var frame;
		choose.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			frame = frame || window.wp.media( { title: 'Logo de l’organisme', library: { type: 'image' }, multiple: false } );
			frame.off( 'select' ).on( 'select', function () {
				var a = frame.state().get( 'selection' ).first().toJSON();
				field.value = a.id;
				if ( preview ) {
					preview.src = a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url;
					preview.style.display = '';
				}
			} );
			frame.open();
		} );
		if ( remove ) {
			remove.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				field.value = 0;
				if ( preview ) {
					preview.style.display = 'none';
				}
			} );
		}
	}

	ready( function () {
		sessionLms();
		sessionLearners();
		settingsLogo();
	} );
}() );
