/**
 * Smart Request Manager - Admin UI Interactions
 * Zero external dependencies.
 */
( function () {
	'use strict';

	const l10n = window.srmAdminL10n || {
		copied: 'کپی شد',
		copyFailed: 'خطا در کپی',
	};

	/**
	 * Toggles the timeout input container when a rule status dropdown changes.
	 */
	function syncTimeoutField( select ) {
		const sig = select.getAttribute( 'data-srm-sig' );
		if ( ! sig ) {
			return;
		}
		const wrap = document.getElementById( 'srm-to-' + sig );
		if ( wrap ) {
			wrap.hidden = select.value !== 'timeout';
		}
	}

	/**
	 * Copies text to clipboard with execCommand fallback for non-HTTPS admin screens.
	 */
	function copyText( text, button ) {
		const original = button.textContent;

		const showFeedback = ( ok ) => {
			button.textContent = ok ? l10n.copied : l10n.copyFailed;
			window.setTimeout( () => {
				button.textContent = original;
			}, 1400 );
		};

		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( text ).then(
				() => showFeedback( true ),
				() => fallbackCopy( text, showFeedback )
			);
			return;
		}

		fallbackCopy( text, showFeedback );
	}

	function fallbackCopy( text, done ) {
		const area = document.createElement( 'textarea' );
		area.value = text;
		area.setAttribute( 'readonly', 'readonly' );
		area.style.position = 'fixed';
		area.style.opacity = '0';
		document.body.appendChild( area );
		area.select();

		let ok = false;
		try {
			ok = document.execCommand( 'copy' );
		} catch ( e ) {
			ok = false;
		}
		document.body.removeChild( area );
		done( ok );
	}

	/**
	 * Live-previews Screen Options feature toggles immediately before Apply is clicked.
	 */
	function previewFeatureToggle( checkbox ) {
		const key = checkbox.getAttribute( 'data-srm-pref' );
		if ( ! key ) {
			return;
		}

		if ( key === 'compact_mode' ) {
			const root = document.getElementById( 'srm-root' );
			if ( root ) {
				root.classList.toggle( 'srm-compact', checkbox.checked );
			}
			return;
		}

		document
			.querySelectorAll( '[data-srm-section="' + key + '"]' )
			.forEach( ( el ) => {
				el.hidden = ! checkbox.checked;
			} );
	}

	document.addEventListener( 'change', ( event ) => {
		const target = event.target;
		if ( ! ( target instanceof HTMLElement ) ) {
			return;
		}

		if ( target.matches( '.srm-status-select' ) ) {
			syncTimeoutField( target );
			return;
		}

		if ( target.matches( '[data-srm-pref]' ) ) {
			previewFeatureToggle( target );
		}
	} );

	document.addEventListener( 'click', ( event ) => {
		const target = event.target;
		if ( ! ( target instanceof HTMLElement ) ) {
			return;
		}

		const copyBtn = target.closest( '[data-srm-copy]' );
		if ( copyBtn ) {
			event.preventDefault();
			const text = copyBtn.getAttribute( 'data-srm-copy' ) || '';
			if ( text ) {
				copyText( text, copyBtn );
			}
			return;
		}

		const confirmBtn = target.closest( '[data-srm-confirm]' );
		if ( confirmBtn ) {
			const message = confirmBtn.getAttribute( 'data-srm-confirm' ) || '';
			if ( message && ! window.confirm( message ) ) {
				event.preventDefault();
			}
		}
	} );

	document.querySelectorAll( '.srm-status-select' ).forEach( syncTimeoutField );
} )();