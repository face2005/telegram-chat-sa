/**
 * Онлайн-чат Telegram Chat SA: окно, отправка сообщений и опрос ответов менеджера.
 */
( () => {
	'use strict';

	const config = window.telegramSaChat;
	const root = document.querySelector( '[data-tgsa-chat]' );
	if ( ! config || ! root ) {
		return;
	}

	const i18n = config.i18n || {};

	const POLL_OPEN = 4000; // Окно открыто.
	const POLL_IDLE = 25000; // Окно закрыто, но переписка уже есть — ради значка непрочитанных.
	const STORE_KEY = 'telegramSaChat';

	const toggle = root.querySelector( '.tgsa-chat__toggle' );
	const panel = root.querySelector( '.tgsa-chat__panel' );
	const closeBtn = root.querySelector( '.tgsa-chat__close' );
	const body = root.querySelector( '.tgsa-chat__body' );
	const list = root.querySelector( '.tgsa-chat__list' );
	const form = root.querySelector( '.tgsa-chat__form' );
	const intro = root.querySelector( '.tgsa-chat__intro' );
	const textarea = form.elements.text;
	const sendBtn = root.querySelector( '.tgsa-chat__send' );
	const errorBox = root.querySelector( '.tgsa-chat__error' );
	const badge = root.querySelector( '.tgsa-chat__badge' );
	const muteBtn = root.querySelector( '.tgsa-chat__mute' );

	/* ---------- Состояние (localStorage может быть недоступен) ---------- */

	const load = () => {
		try {
			return JSON.parse( window.localStorage.getItem( STORE_KEY ) ) || {};
		} catch ( e ) {
			return {};
		}
	};

	const state = Object.assign( { session: '', named: false, active: false, lastId: 0, seenId: 0, open: false, muted: false }, load() );

	const persist = () => {
		try {
			window.localStorage.setItem(
				STORE_KEY,
				JSON.stringify( {
					session: state.session,
					named: state.named,
					active: state.active,
					seenId: state.seenId,
					open: state.open,
					muted: state.muted,
				} )
			);
		} catch ( e ) {
			// Приватный режим: чат работает в пределах страницы.
		}
	};

	if ( ! /^[a-f0-9]{32}$/.test( state.session ) ) {
		const bytes = new Uint8Array( 16 );
		window.crypto.getRandomValues( bytes );
		state.session = Array.from( bytes, ( b ) => b.toString( 16 ).padStart( 2, '0' ) ).join( '' );
		state.named = false;
		state.active = false;
		state.seenId = 0;
	}
	// История каждый раз загружается с сервера заново.
	state.lastId = 0;

	/* ---------- Звук ответа: короткий сигнал через Web Audio, без файлов ---------- */

	const sound = ( () => {
		let ctx = null;

		// Браузер разрешает звук только после действия пользователя — «размораживаем» на клике.
		const unlock = () => {
			try {
				if ( ! ctx ) {
					const AudioCtx = window.AudioContext || window.webkitAudioContext;
					if ( ! AudioCtx ) {
						return;
					}
					ctx = new AudioCtx();
				}
				if ( 'suspended' === ctx.state ) {
					ctx.resume();
				}
			} catch ( e ) {
				ctx = null;
			}
		};

		const play = () => {
			if ( state.muted || ! ctx || 'running' !== ctx.state ) {
				return;
			}
			const t = ctx.currentTime;
			// Две мягкие ноты вверх: ми6 → ля6.
			[ [ 1318.5, 0 ], [ 1760, 0.11 ] ].forEach( ( [ freq, delay ] ) => {
				const osc = ctx.createOscillator();
				const gain = ctx.createGain();
				osc.type = 'sine';
				osc.frequency.value = freq;
				gain.gain.setValueAtTime( 0.0001, t + delay );
				gain.gain.exponentialRampToValueAtTime( 0.16, t + delay + 0.012 );
				gain.gain.exponentialRampToValueAtTime( 0.0001, t + delay + 0.32 );
				osc.connect( gain ).connect( ctx.destination );
				osc.start( t + delay );
				osc.stop( t + delay + 0.35 );
			} );
		};

		return { unlock, play };
	} )();

	/* ---------- Заголовок вкладки: «(1) Нове повідомлення», пока вкладка в фоне ---------- */

	const baseTitle = document.title;
	let titleCount = 0;
	const notifyTitle = ( count ) => {
		if ( ! document.hidden ) {
			return;
		}
		titleCount += count;
		document.title = '(' + titleCount + ') ' + i18n.newMessage + ' · ' + baseTitle;
	};
	const resetTitle = () => {
		titleCount = 0;
		document.title = baseTitle;
	};

	/* ---------- Сеть ---------- */

	const request = async ( url, data ) => {
		const response = await fetch( url, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			credentials: 'omit',
			cache: 'no-store',
			body: JSON.stringify( Object.assign( { session: state.session, after: state.lastId, locale: config.locale || '' }, data ) ),
		} );
		const json = await response.json().catch( () => ( {} ) );
		if ( ! response.ok ) {
			const error = new Error( json.message || config.error );
			error.field = json.field || '';
			throw error;
		}
		return json;
	};

	/* ---------- Отрисовка ---------- */

	const nearBottom = () => body.scrollHeight - body.scrollTop - body.clientHeight < 80;
	const scrollDown = () => {
		body.scrollTop = body.scrollHeight;
	};

	const bubble = ( from, text, time ) => {
		const el = document.createElement( 'div' );
		el.className = 'tgsa-chat__msg tgsa-chat__msg--' + ( 'manager' === from ? 'manager' : 'user' );
		const p = document.createElement( 'p' );
		p.className = 'tgsa-chat__text';
		p.textContent = text;
		el.appendChild( p );
		if ( time ) {
			const t = document.createElement( 'span' );
			t.className = 'tgsa-chat__time';
			t.textContent = time;
			el.appendChild( t );
		}
		return el;
	};

	const render = ( messages ) => {
		if ( ! messages || ! messages.length ) {
			return;
		}
		const stick = nearBottom();
		let fresh = 0;
		messages.forEach( ( m ) => {
			if ( m.id <= state.lastId ) {
				return;
			}
			list.appendChild( bubble( m.from, m.text, m.time ) );
			state.lastId = m.id;
			if ( 'manager' === m.from ) {
				fresh++;
			}
		} );
		// Старую переписку при загрузке страницы не озвучиваем.
		if ( fresh && historyLoaded ) {
			sound.play();
			notifyTitle( fresh );
		}
		state.active = true;
		if ( state.open ) {
			state.seenId = state.lastId;
		}
		persist();
		updateBadge( messages );
		if ( stick || state.open ) {
			scrollDown();
		}
	};

	let unread = 0;
	const updateBadge = ( messages ) => {
		if ( state.open ) {
			unread = 0;
		} else {
			unread += messages.filter( ( m ) => 'manager' === m.from && m.id > state.seenId ).length;
		}
		badge.hidden = unread < 1;
		badge.textContent = unread > 9 ? '9+' : String( unread );
	};

	const syncIntro = () => {
		intro.hidden = state.named;
		form.elements.name.required = ! state.named;
	};

	const showError = ( text ) => {
		errorBox.textContent = text || '';
	};

	/* ---------- Опрос ---------- */

	let timer = 0;
	let polling = false;
	let historyLoaded = false;

	const schedule = () => {
		window.clearTimeout( timer );
		if ( ! state.open && ! state.active ) {
			return;
		}
		// В фоновой вкладке опрашиваем реже, но не перестаём — чтобы прозвучал ответ.
		timer = window.setTimeout( poll, state.open && ! document.hidden ? POLL_OPEN : POLL_IDLE );
	};

	const poll = async () => {
		if ( polling ) {
			return;
		}
		polling = true;
		try {
			const json = await request( config.pollUrl, {} );
			if ( json.named && ! state.named ) {
				state.named = true;
				syncIntro();
				persist();
			}
			render( json.messages );
			historyLoaded = true;
		} catch ( e ) {
			// Временная ошибка сети — попробуем на следующем круге.
		} finally {
			polling = false;
			schedule();
		}
	};

	/* ---------- Открытие / закрытие ---------- */

	const open = () => {
		state.open = true;
		panel.hidden = false;
		root.classList.add( 'is-open' );
		toggle.setAttribute( 'aria-expanded', 'true' );
		toggle.setAttribute( 'aria-label', i18n.close );
		state.seenId = state.lastId;
		unread = 0;
		updateBadge( [] );
		persist();
		scrollDown();
		const focusTarget = state.named ? textarea : form.elements.name;
		if ( window.matchMedia( '(hover: hover)' ).matches ) {
			focusTarget.focus( { preventScroll: true } );
		}
		poll();
	};

	const close = () => {
		state.open = false;
		panel.hidden = true;
		root.classList.remove( 'is-open' );
		toggle.setAttribute( 'aria-expanded', 'false' );
		toggle.setAttribute( 'aria-label', i18n.open );
		persist();
		schedule();
	};

	toggle.addEventListener( 'click', () => {
		sound.unlock();
		return state.open ? close() : open();
	} );

	// Вернувшийся посетитель с перепиской: разрешаем звук на первом же клике по странице.
	const unlockOnce = () => {
		if ( state.active ) {
			sound.unlock();
		}
	};
	document.addEventListener( 'pointerdown', unlockOnce, { passive: true } );
	document.addEventListener( 'keydown', unlockOnce );

	/* ---------- Кнопка звука ---------- */

	const syncMute = () => {
		if ( ! muteBtn ) {
			return;
		}
		muteBtn.setAttribute( 'aria-pressed', state.muted ? 'true' : 'false' );
		muteBtn.setAttribute( 'aria-label', state.muted ? i18n.soundOn : i18n.soundOff );
		muteBtn.title = muteBtn.getAttribute( 'aria-label' );
		root.classList.toggle( 'is-muted', state.muted );
	};
	if ( muteBtn ) {
		muteBtn.addEventListener( 'click', () => {
			state.muted = ! state.muted;
			syncMute();
			persist();
			if ( ! state.muted ) {
				sound.unlock();
				sound.play();
			}
		} );
	}

	// Внешние кнопки темы: <button data-tgsa-chat-open>.
	document.addEventListener( 'click', ( e ) => {
		const trigger = e.target.closest( '[data-tgsa-chat-open]' );
		if ( ! trigger ) {
			return;
		}
		e.preventDefault();
		sound.unlock();
		if ( ! state.open ) {
			open();
		}
	} );
	closeBtn.addEventListener( 'click', () => {
		close();
		toggle.focus();
	} );
	document.addEventListener( 'keydown', ( e ) => {
		if ( 'Escape' === e.key && state.open ) {
			close();
			toggle.focus();
		}
	} );
	document.addEventListener( 'visibilitychange', () => {
		if ( document.hidden ) {
			return;
		}
		resetTitle();
		if ( state.open || state.active ) {
			window.clearTimeout( timer );
			poll();
		}
	} );

	/* ---------- Эмодзи ---------- */

	const EMOJI = [
		'😀', '😃', '😄', '😁', '😊', '🙂', '😉', '😍',
		'🥰', '😘', '😎', '🤩', '🤗', '🤔', '😅', '😂',
		'🤣', '😇', '🙃', '😌', '😴', '😢', '😭', '😡',
		'😮', '😱', '🙏', '👍', '👎', '👌', '✌️', '🤝',
		'👏', '🙌', '💪', '👋', '🤞', '👀', '🔥', '✨',
		'❤️', '💔', '💯', '🎉', '🎁', '⭐', '✅', '❌',
		'❓', '❗', '⏰', '📞', '📧', '📍', '💬', '🛒',
		'💳', '🚚', '📦', '🏠', '☀️', '🌸', '☕', '🍀',
	];

	const emojiBtn = root.querySelector( '.tgsa-chat__emoji' );
	const emojiPanel = root.querySelector( '.tgsa-chat__emoji-panel' );

	const setEmojiOpen = ( open ) => {
		emojiPanel.hidden = ! open;
		emojiBtn.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
	};

	const insertEmoji = ( char ) => {
		const start = textarea.selectionStart;
		const end = textarea.selectionEnd;
		const max = parseInt( textarea.getAttribute( 'maxlength' ), 10 ) || Infinity;
		if ( textarea.value.length - ( end - start ) + char.length > max ) {
			return;
		}
		textarea.setRangeText( char, start, end, 'end' );
		textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		textarea.focus();
	};

	if ( emojiBtn && emojiPanel && config.emoji ) {
		EMOJI.forEach( ( char ) => {
			const b = document.createElement( 'button' );
			b.type = 'button';
			b.textContent = char;
			b.setAttribute( 'aria-label', char );
			emojiPanel.appendChild( b );
		} );

		emojiBtn.addEventListener( 'click', () => setEmojiOpen( emojiPanel.hidden ) );
		emojiPanel.addEventListener( 'click', ( e ) => {
			const b = e.target.closest( 'button' );
			if ( b ) {
				insertEmoji( b.textContent );
			}
		} );
		// Escape закрывает сначала панель эмодзи, и только потом окно чата.
		form.addEventListener( 'keydown', ( e ) => {
			if ( 'Escape' === e.key && ! emojiPanel.hidden ) {
				e.stopPropagation();
				setEmojiOpen( false );
				emojiBtn.focus();
			}
		} );
		document.addEventListener( 'pointerdown', ( e ) => {
			if ( ! emojiPanel.hidden && ! e.target.closest( '.tgsa-chat__emoji, .tgsa-chat__emoji-panel' ) ) {
				setEmojiOpen( false );
			}
		} );
	}

	/* ---------- Отправка ---------- */

	const autosize = () => {
		textarea.style.height = 'auto';
		textarea.style.height = Math.min( textarea.scrollHeight, 140 ) + 'px';
	};
	textarea.addEventListener( 'input', autosize );
	textarea.addEventListener( 'keydown', ( e ) => {
		if ( 'Enter' === e.key && ! e.shiftKey && ! e.isComposing ) {
			e.preventDefault();
			form.requestSubmit ? form.requestSubmit() : form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		}
	} );

	form.addEventListener( 'submit', async ( e ) => {
		e.preventDefault();
		sound.unlock();
		if ( sendBtn.disabled ) {
			return;
		}

		const text = textarea.value.trim();
		const name = form.elements.name.value.trim();
		showError( '' );
		form.querySelectorAll( '.is-invalid' ).forEach( ( el ) => el.classList.remove( 'is-invalid' ) );

		if ( ! state.named && ! name ) {
			form.elements.name.classList.add( 'is-invalid' );
			form.elements.name.focus();
			showError( i18n.nameNeeded );
			return;
		}
		if ( ! text ) {
			textarea.focus();
			return;
		}

		const pending = bubble( 'user', text, '' );
		pending.classList.add( 'is-pending' );
		list.appendChild( pending );
		scrollDown();
		textarea.value = '';
		autosize();
		if ( emojiPanel ) {
			setEmojiOpen( false );
		}
		sendBtn.disabled = true;

		try {
			const json = await request( config.sendUrl, {
				text,
				name,
				contact: form.elements.contact.value.trim(),
				website: form.elements.website.value,
				page: window.location.href,
			} );
			pending.remove();
			state.named = true;
			syncIntro();
			render( json.messages );
		} catch ( err ) {
			pending.remove();
			textarea.value = text;
			autosize();
			showError( err.message || config.error );
			const field = err.field && form.elements[ err.field ];
			if ( field ) {
				field.classList.add( 'is-invalid' );
				field.focus();
			}
		} finally {
			sendBtn.disabled = false;
			schedule();
		}
	} );

	/* ---------- Старт ---------- */

	syncIntro();
	syncMute();
	root.hidden = false;
	if ( state.open ) {
		open();
	} else if ( state.active ) {
		poll();
	}
} )();
