/* CT Media S3 Upload - bucket manager */
( function ( $ ) {
	'use strict';

	var cfg = window.ctMediaS3 || {};
	var t = cfg.i18n || {};
	var $wrap = $( '#ct-s3-form-wrap' );
	var $form = $( '#ct-s3-form' );
	var $result = $( '#ct-s3-result' );
	var $save = $( '#ct-s3-save' );
	var $test = $( '#ct-s3-test' );
	var testedSignature = null;

	function signature() {
		// Everything except "Name" affects the connection.
		return $form.find( ':input' ).not( '[name="label"]' ).serialize();
	}

	function setBusy( busy ) {
		$test.prop( 'disabled', busy );
		$save.prop( 'disabled', busy || testedSignature !== signature() );
	}

	function esc( s ) {
		return $( '<div>' ).text( s == null ? '' : String( s ) ).html();
	}

	function showMessage( type, html ) {
		$result.attr( 'class', 'ct-s3-result notice notice-' + type ).html( html ).prop( 'hidden', false );
	}

	function renderTest( r, headline ) {
		var html = '<p><strong>' + esc( headline ) + '</strong></p><ul>';
		( r.steps || [] ).forEach( function ( s ) {
			html += '<li>' + ( s.ok ? '✅ ' : '❌ ' ) + esc( s.msg ) + '</li>';
		} );
		( r.warnings || [] ).forEach( function ( w ) {
			html += '<li>⚠️ ' + esc( w ) + '</li>';
		} );
		return html + '</ul>';
	}

	function openForm( data ) {
		$form[ 0 ].reset();
		$form.find( '[name="id"]' ).val( '' );
		$form.find( '[name="sites[]"]' ).prop( 'checked', false );
		$result.prop( 'hidden', true ).empty();
		testedSignature = null;

		if ( data ) {
			$( '#ct-s3-form-title' ).text( t.editTitle );
			[ 'id', 'label', 'endpoint', 'region', 'bucket', 'access_key', 'acl', 'prefix' ].forEach( function ( k ) {
				$form.find( '[name="' + k + '"]' ).val( data[ k ] );
			} );
			$form.find( '[name="path_style"]' ).prop( 'checked', !! data.path_style );
			$form.find( '[name="delete_objects"]' ).prop( 'checked', !! data.delete_objects );
			$form.find( '[name="secret"]' ).attr( 'placeholder', t.secretKeep ).prop( 'required', false );
			if ( data.sites === 'all' ) {
				$form.find( '[name="sites_mode"][value="all"]' ).prop( 'checked', true );
			} else {
				$form.find( '[name="sites_mode"][value="selected"]' ).prop( 'checked', true );
				( data.sites || [] ).forEach( function ( id ) {
					$form.find( '[name="sites[]"][value="' + parseInt( id, 10 ) + '"]' ).prop( 'checked', true );
				} );
			}
		} else {
			$( '#ct-s3-form-title' ).text( t.addTitle );
			$form.find( '[name="secret"]' ).attr( 'placeholder', '' ).prop( 'required', true );
		}
		setBusy( false );
		$wrap.prop( 'hidden', false );
		$( 'html, body' ).animate( { scrollTop: $wrap.offset().top - 40 }, 200 );
	}

	function post( action, data ) {
		return $.post( cfg.ajaxUrl, data + '&action=ct_media_s3_' + action + '&nonce=' + encodeURIComponent( cfg.nonce ) );
	}

	function failRequest( xhr ) {
		var msg = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
		showMessage( 'error', '<p>' + esc( t.requestError ) + ' ' + esc( msg || ( xhr.status + ' ' + xhr.statusText ) ) + '</p>' );
	}

	$( '#ct-s3-add' ).on( 'click', function () {
		openForm( null );
	} );

	$( '.ct-s3-edit' ).on( 'click', function () {
		openForm( $( this ).data( 'bucket' ) );
	} );

	$( '#ct-s3-cancel' ).on( 'click', function () {
		$wrap.prop( 'hidden', true );
	} );

	$form.on( 'input change', ':input', function () {
		if ( testedSignature !== null && testedSignature !== signature() ) {
			testedSignature = null;
			showMessage( 'warning', '<p>' + esc( t.changed ) + '</p>' );
		}
		setBusy( false );
	} );

	$test.on( 'click', function () {
		var sig = signature();
		setBusy( true );
		showMessage( 'info', '<p>' + esc( t.testing ) + '</p>' );
		post( 'test', $form.serialize() )
			.done( function ( res ) {
				if ( ! res.success ) {
					showMessage( 'error', '<p>' + esc( res.data && res.data.message ).replace( /\n/g, '<br>' ) + '</p>' );
					return;
				}
				var r = res.data;
				testedSignature = r.ok ? sig : null;
				showMessage( r.ok ? ( r.warnings && r.warnings.length ? 'warning' : 'success' ) : 'error', renderTest( r, r.ok ? t.testOk : t.testFail ) );
			} )
			.fail( failRequest )
			.always( function () {
				setBusy( false );
			} );
	} );

	$form.on( 'submit', function ( e ) {
		e.preventDefault();
		if ( testedSignature !== signature() ) {
			return;
		}
		setBusy( true );
		showMessage( 'info', '<p>' + esc( t.saving ) + '</p>' );
		post( 'save', $form.serialize() )
			.done( function ( res ) {
				if ( res.success ) {
					window.location.reload();
					return;
				}
				testedSignature = null;
				var d = res.data || {};
				showMessage( 'error', d.test ? renderTest( d.test, d.message ) : '<p>' + esc( d.message ).replace( /\n/g, '<br>' ) + '</p>' );
				setBusy( false );
			} )
			.fail( function ( xhr ) {
				failRequest( xhr );
				setBusy( false );
			} );
	} );

	$( '.ct-s3-toggle' ).on( 'click', function () {
		var $b = $( this ).prop( 'disabled', true );
		post( 'toggle', 'id=' + encodeURIComponent( $b.data( 'id' ) ) + '&enable=' + encodeURIComponent( $b.data( 'enable' ) ) )
			.done( function ( res ) {
				if ( res.success ) {
					window.location.reload();
				} else {
					window.alert( res.data && res.data.message );
					$b.prop( 'disabled', false );
				}
			} )
			.fail( function ( xhr ) {
				window.alert( t.requestError + ' ' + xhr.status );
				$b.prop( 'disabled', false );
			} );
	} );

	$( '.ct-s3-delete' ).on( 'click', function () {
		if ( ! window.confirm( t.confirmDelete ) ) {
			return;
		}
		var $b = $( this ).prop( 'disabled', true );
		post( 'delete', 'id=' + encodeURIComponent( $b.data( 'id' ) ) )
			.done( function ( res ) {
				if ( res.success ) {
					window.location.reload();
				} else {
					window.alert( res.data && res.data.message );
					$b.prop( 'disabled', false );
				}
			} )
			.fail( function ( xhr ) {
				window.alert( t.requestError + ' ' + xhr.status );
				$b.prop( 'disabled', false );
			} );
	} );
} )( jQuery );
