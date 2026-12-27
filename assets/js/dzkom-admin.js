/**
 * Product and Order Sync for DZKOM — admin JavaScript.
 *
 * WordPress admin AJAX (Plugin Handbook, D1 — AJAX in Plugins):
 * every request goes to wp-admin/admin-ajax.php with an `action`,
 * the localized nonce, and the response is JSON. jQuery is the
 * admin-side standard (the Handbook's AJAX example uses jQuery).
 *
 * Features: single-product confirm modal + AJAX import, bulk add
 * with per-product progress + summary popup, order Retry in the
 * WooCommerce orders list. No page reload anywhere.
 */
(function ( $ ) {
	'use strict';

	if ( typeof dzkomSync === 'undefined' ) {
		return;
	}

	var i18n = dzkomSync.i18n || {};

	function t( key, fallback ) {
		return i18n[ key ] || fallback;
	}

	/* ------------------------------------------------------------------
	 * Modal (DZKOM dialog styling — see dzkom-admin.css).
	 * ------------------------------------------------------------------ */

	function showModal( options ) {
		closeModal();

		var $overlay = $( '<div class="dzkom-modal-overlay"></div>' );
		var $dialog = $( '<div class="dzkom-modal" role="dialog" aria-modal="true"></div>' );

		if ( options.title ) {
			$dialog.append( $( '<h2></h2>' ).text( options.title ) );
		}

		if ( options.body ) {
			$dialog.append( $( '<div class="dzkom-modal-body"></div>' ).html( options.body ) );
		}

		var $actions = $( '<div class="dzkom-modal-actions"></div>' );

		( options.buttons || [] ).forEach( function ( button ) {
			var $btn = $( '<button type="button"></button>' )
				.addClass( 'button' + ( button.primary ? ' button-primary' : '' ) )
				.text( button.label );

			$btn.on( 'click', function () {
				if ( button.onClick ) {
					button.onClick();
				} else {
					closeModal();
				}
			} );

			$actions.append( $btn );
			$actions.append( document.createTextNode( ' ' ) );
		} );

		$dialog.append( $actions );
		$overlay.append( $dialog );
		$overlay.on( 'click', function ( e ) {
			if ( e.target === $overlay[0] ) {
				closeModal();
			}
		} );

		$( document.body ).append( $overlay );

		var $first = $dialog.find( '.button-primary' ).first();
		if ( $first.length ) {
			$first.focus();
		}

		return $overlay;
	}

	function closeModal() {
		$( '.dzkom-modal-overlay' ).remove();
	}

	$( document ).on( 'keydown', function ( e ) {
		if ( e.key === 'Escape' ) {
			closeModal();
		}
	} );

	function esc( text ) {
		return $( '<div></div>' ).text( text ).html();
	}

	/* ------------------------------------------------------------------
	 * Single import (AJAX).
	 * ------------------------------------------------------------------ */

	function importProduct( productId, productName, hints ) {
		hints = hints || {};
		return $.post( dzkomSync.ajaxUrl, {
			action: 'dzkom_import_product',
			nonce: dzkomSync.nonce,
			dzkom_product_id: productId,
			// Slug/SKU hints let the importer narrow its API search
			// instead of paging the whole catalog.
			dzkom_product_slug: hints.slug || '',
			dzkom_product_sku: hints.sku || ''
		} ).then(
			function ( response ) {
				if ( ! response || ! response.success ) {
					var message = ( response && response.data && response.data.message ) || t( 'failedTitle', 'Could not add product' );
					return $.Deferred().reject( message ).promise();
				}
				return response.data;
			},
			function ( xhr ) {
				var message = t( 'failedTitle', 'Could not add product' );
				if ( xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) {
					message = xhr.responseJSON.data.message;
				}
				return $.Deferred().reject( message ).promise();
			}
		);
	}

	function markRowAdded( productId ) {
		var $button = $( '.dzkom-add-product[data-product-id="' + productId + '"]' );
		if ( ! $button.length ) {
			return;
		}
		$button.replaceWith(
			'<span class="dzkom-pill dzkom-pill-green"><span class="dzkom-dot"></span>' + esc( t( 'alreadyAdded', 'Already Added' ) ) + '</span>'
		);
		var $checkbox = $( '.dzkom-bulk-checkbox[value="' + productId + '"]' );
		$checkbox.prop( 'checked', false ).prop( 'disabled', true );
		updateBulkButton();
	}

	$( document ).on( 'click', '.dzkom-add-product', function () {
		var $button = $( this );
		var productId = parseInt( $button.data( 'product-id' ), 10 );
		var productName = $button.data( 'product-name' ) || '';
		var hints = {
			slug: $button.data( 'product-slug' ) || '',
			sku: $button.data( 'product-sku' ) || ''
		};

		showModal( {
			title: t( 'confirmAddTitle', 'Add this product?' ),
			body: '<p>' + esc( t( 'confirmAddBody', 'Are you sure you want to add this product?' ) ) + '</p>' +
				( productName ? '<p><strong>' + esc( productName ) + '</strong></p>' : '' ),
			buttons: [
				{
					label: t( 'no', 'No' ),
					onClick: closeModal
				},
				{
					label: t( 'yes', 'Yes' ),
					primary: true,
					onClick: function () {
						showModal( {
							title: t( 'confirmAddTitle', 'Add this product?' ),
							body: '<p><span class="spinner is-active"></span> ' + esc( t( 'adding', 'Adding…' ) ) + '</p>',
							buttons: []
						} );

						importProduct( productId, productName, hints ).then(
							function ( data ) {
								var title = data.updated ? t( 'updatedTitle', 'Product updated' ) : t( 'addedTitle', 'Product added' );
								var body = '<p><strong>' + esc( data.name || productName ) + '</strong></p><p>';
								if ( data.view_url ) {
									body += '<a href="' + esc( data.view_url ) + '" target="_blank" rel="noopener">' + esc( t( 'view', 'View' ) ) + '</a> | ';
								}
								if ( data.edit_url ) {
									body += '<a href="' + esc( data.edit_url ) + '">' + esc( t( 'edit', 'Edit' ) ) + '</a>';
								}
								body += '</p>';

								markRowAdded( productId );

								showModal( {
									title: title,
									body: body,
									buttons: [
										{ label: t( 'close', 'Close' ), primary: true, onClick: closeModal }
									]
								} );
							},
							function ( message ) {
								showModal( {
									title: t( 'failedTitle', 'Could not add product' ),
									body: '<p>' + esc( message ) + '</p>',
									buttons: [
										{ label: t( 'close', 'Close' ), primary: true, onClick: closeModal }
									]
								} );
							}
						);
					}
				}
			]
		} );
	} );

	/* ------------------------------------------------------------------
	 * Bulk add (AJAX, one product at a time, with progress).
	 * ------------------------------------------------------------------ */

	function selectedProducts() {
		var selected = [];
		$( '.dzkom-bulk-checkbox:checked' ).each( function () {
			selected.push( {
				id: parseInt( $( this ).val(), 10 ),
				name: $( this ).data( 'product-name' ) || '',
				slug: $( this ).data( 'product-slug' ) || '',
				sku: $( this ).data( 'product-sku' ) || ''
			} );
		} );
		return selected;
	}

	function updateBulkButton() {
		var count = selectedProducts().length;
		var $button = $( '#dzkom-bulk-add' );
		$button.prop( 'disabled', count === 0 );
		$( '#dzkom-bulk-count' ).text(
			count > 0 ? t( 'productsSelected', '%d product(s) selected' ).replace( '%d', count ) : ''
		);
	}

	$( document ).on( 'change', '.dzkom-bulk-checkbox', updateBulkButton );

	// WordPress core toggles the row boxes via .prop(), which fires no
	// change event — refresh the button state on select-all clicks too.
	$( document ).on( 'click', '#cb-select-all-1, #cb-select-all-2', function () {
		setTimeout( updateBulkButton, 0 );
	} );

	updateBulkButton();

	$( document ).on( 'click', '#dzkom-bulk-add', function () {
		var selected = selectedProducts();

		if ( ! selected.length ) {
			showModal( {
				title: t( 'bulkDoneTitle', 'Products added' ),
				body: '<p>' + esc( t( 'selectProducts', 'Select at least one product first.' ) ) + '</p>',
				buttons: [
					{ label: t( 'close', 'Close' ), primary: true, onClick: closeModal }
				]
			} );
			return;
		}

		var $progress = $( '#dzkom-bulk-progress' );
		var $list = $( '#dzkom-bulk-progress-list' );
		$list.empty();

		selected.forEach( function ( item ) {
			$list.append(
				'<li data-product-id="' + item.id + '">' +
					'<span class="spinner is-active"></span> ' +
					'<span class="dzkom-progress-name">' + esc( item.name ) + '</span> ' +
					'<span class="dzkom-progress-status">' + esc( t( 'adding', 'Adding…' ) ) + '</span>' +
				'</li>'
			);
		} );

		$progress.prop( 'hidden', false );
		$( '#dzkom-bulk-add' ).prop( 'disabled', true );

		var added = 0;
		var failed = [];
		var index = 0;

		function next() {
			if ( index >= selected.length ) {
				finish();
				return;
			}

			var item = selected[ index ];
			index += 1;

			var $li = $list.find( 'li[data-product-id="' + item.id + '"]' );

			importProduct( item.id, item.name, item ).then(
				function () {
					added += 1;
					$li.find( '.spinner' ).replaceWith( '<span class="dashicons dashicons-yes-alt dzkom-status-done"></span>' );
					$li.find( '.dzkom-progress-status' ).text( '' );
					markRowAdded( item.id );
					next();
				},
				function ( message ) {
					failed.push( { name: item.name, message: message } );
					$li.find( '.spinner' ).replaceWith( '<span class="dashicons dashicons-no-alt dzkom-status-failed"></span>' );
					$li.find( '.dzkom-progress-status' ).text( message );
					next();
				}
			);
		}

		function finish() {
			$( '#dzkom-bulk-add' ).prop( 'disabled', false );
			updateBulkButton();

			var summary = t( 'bulkSummary', '%1$d product(s) added, %2$d failed.' )
				.replace( '%1$d', added )
				.replace( '%2$d', failed.length );

			var body = '<p>' + esc( summary ) + '</p>';

			if ( failed.length ) {
				body += '<ul>';
				failed.forEach( function ( failure ) {
					body += '<li><strong>' + esc( failure.name ) + '</strong> — ' + esc( failure.message ) + '</li>';
				} );
				body += '</ul>';
			}

			showModal( {
				title: t( 'bulkDoneTitle', 'Products added' ),
				body: body,
				buttons: [
					{ label: t( 'close', 'Close' ), primary: true, onClick: closeModal }
				]
			} );
		}

		next();
	} );

	/* ------------------------------------------------------------------
	 * Order Retry (WooCommerce orders list, AJAX).
	 * ------------------------------------------------------------------ */

	$( document ).on( 'click', '.dzkom-retry-order', function () {
		var $button = $( this );
		var orderId = parseInt( $button.data( 'order-id' ), 10 );
		var $cell = $button.closest( 'td' );
		var originalLabel = $button.text();

		$button.prop( 'disabled', true ).text( t( 'retrying', 'Retrying…' ) );

		$.post( dzkomSync.ajaxUrl, {
			action: 'dzkom_retry_order',
			nonce: dzkomSync.nonce,
			order_id: orderId
		} ).then(
			function ( response ) {
				if ( ! response || ! response.success ) {
					var message = ( response && response.data && response.data.message ) || t( 'retryFailedTitle', 'DZKOM sync failed' );
					$button.prop( 'disabled', false ).text( originalLabel );
					showModal( {
						title: t( 'retryFailedTitle', 'DZKOM sync failed' ),
						body: '<p>' + esc( message ) + '</p>',
						buttons: [
							{ label: t( 'close', 'Close' ), primary: true, onClick: closeModal }
						]
					} );
					return;
				}

				// Success only: the cell becomes the Delivered badge.
				if ( response.data && response.data.cell_html ) {
					$cell.html( response.data.cell_html );
				}
			},
			function ( xhr ) {
				var message = t( 'retryFailedTitle', 'DZKOM sync failed' );
				if ( xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) {
					message = xhr.responseJSON.data.message;
				}
				$button.prop( 'disabled', false ).text( originalLabel );
				showModal( {
					title: t( 'retryFailedTitle', 'DZKOM sync failed' ),
					body: '<p>' + esc( message ) + '</p>',
					buttons: [
						{ label: t( 'close', 'Close' ), primary: true, onClick: closeModal }
					]
				} );
			}
		);
	} );

})( jQuery );
