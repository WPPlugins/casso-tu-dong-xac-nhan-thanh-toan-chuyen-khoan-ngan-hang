/**
 * Đăng ký các phương thức Casso Flow (mỗi ngân hàng một phương thức casso_up_<mã ngân hàng>) cho WooCommerce Checkout Block.
 *
 * Viết thẳng bằng wp.element.createElement, không cần build. Giao diện giống plugin VietQR (class vietqr-*).
 */
( function () {
	'use strict';

	var el = window.wp.element.createElement;
	var decodeEntities = window.wp.htmlEntities.decodeEntities;
	var registerPaymentMethod = window.wc.wcBlocksRegistry.registerPaymentMethod;
	var settings = window.wc.wcSettings.getSetting( 'casso_flow_data', {} );
	var methods = Array.isArray( settings.methods ) ? settings.methods : [];
	var banks = Array.isArray( settings.banks ) ? settings.banks : [];

	function Banks() {
		return el(
			'span',
			{ className: 'vietqr-banks' },
			banks.map( function ( bank ) {
				return el(
					'span',
					{ className: 'vietqr-banks__item', key: bank.bin },
					el( 'img', {
						className: 'vietqr-banks__logo',
						src: bank.logo,
						alt: bank.shortName,
						title: bank.shortName,
						loading: 'lazy',
						decoding: 'async',
					} )
				);
			} ),
			settings.others_count > 0 &&
				el(
					'span',
					{ className: 'vietqr-banks__item vietqr-banks__item--more', title: settings.others_names },
					settings.others_label
				)
		);
	}

	methods.forEach( function ( method ) {
		var content = el(
			'div',
			{ className: 'vietqr-checkout' },
			el( 'p', { className: 'vietqr-checkout__desc' }, decodeEntities( method.description || '' ) ),
			el( 'div', { className: 'power_by' }, decodeEntities( settings.power_by || '' ) ),
			el( Banks )
		);
		registerPaymentMethod( {
			name: method.name,
			label: el(
				'span',
				{ className: 'vietqr-checkout__label' },
				el( 'span', null, decodeEntities( method.title || '' ) ),
				settings.logo_url &&
					el( 'img', { className: 'vietqr-checkout__label-logo casso-checkout__logo', src: settings.logo_url, alt: '' } )
			),
			ariaLabel: decodeEntities( method.title || settings.aria_label || '' ),
			canMakePayment: function () {
				return true;
			},
			content: content,
			edit: content,
			supports: { features: method.supports || [] },
		} );
	} );
} )();
