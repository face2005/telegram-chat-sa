/**
 * Отправка формы [telegram_sa_form] через admin-ajax.
 */
( () => {
	'use strict';

	const config = window.telegramSaForm;
	if ( ! config ) {
		return;
	}

	const setStatus = ( form, text, type ) => {
		const status = form.querySelector( '.tgsa-tg-form__status' );
		status.textContent = text;
		status.classList.toggle( 'is-error', 'error' === type );
		status.classList.toggle( 'is-success', 'success' === type );
	};

	const clearErrors = ( form ) => {
		form.querySelectorAll( '.is-invalid' ).forEach( ( el ) => {
			el.classList.remove( 'is-invalid' );
			el.removeAttribute( 'aria-invalid' );
		} );
	};

	const markErrors = ( form, fields ) => {
		Object.keys( fields || {} ).forEach( ( name, i ) => {
			const input = form.elements[ name ];
			if ( ! input ) {
				return;
			}
			input.classList.add( 'is-invalid' );
			input.setAttribute( 'aria-invalid', 'true' );
			if ( 0 === i ) {
				input.focus();
			}
		} );
	};

	document.addEventListener( 'submit', async ( event ) => {
		const form = event.target.closest( '.tgsa-tg-form' );
		if ( ! form ) {
			return;
		}
		event.preventDefault();

		const button = form.querySelector( '.tgsa-tg-form__submit' );
		if ( button.disabled ) {
			return;
		}

		clearErrors( form );
		setStatus( form, '', '' );
		button.disabled = true;
		form.classList.add( 'is-loading' );

		const data = new FormData( form );
		data.append( 'action', config.action );

		try {
			const response = await fetch( config.ajaxUrl, {
				method: 'POST',
				body: data,
				credentials: 'same-origin',
			} );
			const json = await response.json().catch( () => null );

			if ( json && json.success ) {
				form.reset();
				form.classList.add( 'is-sent' );
				setStatus( form, form.dataset.success, 'success' );
				return;
			}

			const payload = ( json && json.data ) || {};
			markErrors( form, payload.fields );
			setStatus( form, payload.message || config.error, 'error' );
		} catch ( e ) {
			setStatus( form, config.error, 'error' );
		} finally {
			button.disabled = false;
			form.classList.remove( 'is-loading' );
		}
	} );
} )();
