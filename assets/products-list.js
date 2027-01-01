/* Labhly: fill the Quick Edit cost field on the WooCommerce Products list. */
( function ( $ ) {
	'use strict';
	if ( typeof window.inlineEditPost === 'undefined' ) {
		return;
	}
	var original = window.inlineEditPost.edit;
	window.inlineEditPost.edit = function ( id ) {
		original.apply( this, arguments );
		var postId = typeof id === 'object' ? parseInt( this.getId( id ), 10 ) : parseInt( id, 10 );
		if ( ! postId ) {
			return;
		}
		var row = $( '#edit-' + postId );
		var data = $( '#labhly_inline_' + postId );
		if ( ! data.length ) {
			return;
		}
		row.find( 'input[name="labhly_qe_cost"]' ).val( data.attr( 'data-cost' ) || '' );
		row.find( 'input[name="labhly_qe_loaded"]' ).val( '1' );
	};
} )( jQuery );
