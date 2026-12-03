/**
 * Mounts the Product Sync admin app once every screen file has loaded.
 *
 * @package Svmpforge\ProductSync
 */
( function () {
	'use strict';
	var boot = window.svmpBoot || {};
	// The Website Connections menu page opens straight on its screen.
	if ( boot.initialRoute && ( '' === window.location.hash || '#' === window.location.hash || '#/' === window.location.hash ) ) {
		window.location.hash = '#' + boot.initialRoute;
	}
	if ( window.svmp ) {
		window.svmp.mount();
	}
} )();
