/* ShivBodh Mail admin (no build step, no dependencies). */
( function () {
	'use strict';

	var cfg = window.sbmAdmin || {};

	// Confirm destructive buttons.
	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( ! form || ! form.getAttribute ) {
			return;
		}

		var message = form.getAttribute( 'data-confirm' );

		if ( ! message && form.id === 'sbm-bulk-form' ) {
			var op = form.querySelector( 'select[name="op"]' );
			if ( op && op.value === 'delete' ) {
				message = form.getAttribute( 'data-confirm-delete' );
			}
		}

		if ( message && ! window.confirm( message ) ) {
			event.preventDefault();
		}
	} );

	// Show only the settings of the chosen mailer.
	var form = document.getElementById( 'sbm-connection-form' );
	if ( form ) {
		var sections = form.querySelectorAll( '.sbm-mailer-fields' );

		var showMailer = function () {
			var checked = form.querySelector( 'input[name="mailer"]:checked' );
			var current = checked ? checked.value : '';

			Array.prototype.forEach.call( sections, function ( section ) {
				var active = section.getAttribute( 'data-mailer' ) === current;
				section.hidden = ! active;

				// Inactive sections must not block submit with "required".
				Array.prototype.forEach.call( section.querySelectorAll( 'input, select, textarea' ), function ( input ) {
					if ( input.hasAttribute( 'required' ) || input.hasAttribute( 'data-sbm-required' ) ) {
						input.setAttribute( 'data-sbm-required', '1' );
						if ( active ) {
							input.setAttribute( 'required', 'required' );
						} else {
							input.removeAttribute( 'required' );
						}
					}
				} );
			} );
		};

		form.addEventListener( 'change', function ( event ) {
			if ( event.target && event.target.name === 'mailer' ) {
				showMailer();
			}
		} );

		showMailer();

		// SMTP presets fill host, port, encryption and login.
		var preset = form.querySelector( '.sbm-preset' );
		if ( preset && cfg.presets ) {
			preset.addEventListener( 'change', function () {
				var data = cfg.presets[ preset.value ];
				if ( ! data ) {
					return;
				}

				var set = function ( key, value ) {
					var input = form.querySelector( '[name="s[smtp][' + key + ']"]' );
					if ( ! input ) {
						return;
					}
					if ( input.type === 'checkbox' ) {
						input.checked = !! value;
					} else {
						input.value = value;
					}
				};

				set( 'host', data.host );
				set( 'port', data.port );
				set( 'encryption', data.encryption );
				set( 'auth', data.auth );
				set( 'autotls', data.autotls );
				set( 'verify_peer', data.host !== 'localhost' );
			} );
		}
	}

	// Routing: add another condition row.
	var addCondition = document.querySelector( '.sbm-add-condition' );
	if ( addCondition ) {
		addCondition.addEventListener( 'click', function () {
			var rows = document.querySelectorAll( '.sbm-condition' );
			if ( ! rows.length ) {
				return;
			}

			var clone = rows[ rows.length - 1 ].cloneNode( true );
			var index = rows.length;

			Array.prototype.forEach.call( clone.querySelectorAll( 'input, select' ), function ( input ) {
				if ( input.tagName === 'INPUT' ) {
					input.value = '';
				} else {
					input.selectedIndex = 0;
				}
				if ( input.id ) {
					input.id = input.id.replace( /\d+$/, String( index ) );
				}
			} );
			Array.prototype.forEach.call( clone.querySelectorAll( 'label' ), function ( label ) {
				var target = label.getAttribute( 'for' );
				if ( target ) {
					label.setAttribute( 'for', target.replace( /\d+$/, String( index ) ) );
				}
			} );

			rows[ rows.length - 1 ].parentNode.insertBefore( clone, rows[ rows.length - 1 ].nextSibling );
		} );
	}

	// Log: select all rows.
	var selectAll = document.querySelector( '.sbm-select-all' );
	if ( selectAll ) {
		selectAll.addEventListener( 'change', function () {
			Array.prototype.forEach.call( document.querySelectorAll( 'input[name="ids[]"]' ), function ( box ) {
				box.checked = selectAll.checked;
			} );
		} );
	}
}() );
