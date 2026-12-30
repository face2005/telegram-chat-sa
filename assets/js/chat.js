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
	let failures = 0;

	const schedule = () => {
		window.clearTimeout( timer );
		if ( ! state.open && ! state.active ) {
			return;
		}
		// В фоновой вкладке опрашиваем реже, но не перестаём — чтобы прозвучал ответ.
		// После ошибок (сеть, лимит 429) пауза удваивается, но не больше минуты.
		const base = state.open && ! document.hidden ? POLL_OPEN : POLL_IDLE;
		const delay = Math.min( base * Math.pow( 2, Math.min( failures, 4 ) ), 60000 );
		timer = window.setTimeout( poll, delay );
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
			failures = 0;
		} catch ( e ) {
			// Временная ошибка сети или лимит запросов — повторим позже, с растущей паузой.
			failures++;
		} finally {
			polling = false;
			schedule();
		}
	};

	/* ---------- Открытие / закрытие ---------- */

	// На узких экранах окно занимает весь экран (см. chat.css) и ведёт себя как модальное.
	const fullscreen = window.matchMedia( '(max-width: 576px)' );
	let opener = null;

	const focusables = () =>
		Array.from( panel.querySelectorAll( 'a[href], button, input, textarea, select, [tabindex]:not([tabindex="-1"])' ) ).filter(
			( el ) => ! el.disabled && ! el.closest( '[hidden]' ) && el.offsetParent !== null
		);

	const syncModal = () => {
		panel.setAttribute( 'aria-modal', state.open && fullscreen.matches ? 'true' : 'false' );
	};
	if ( fullscreen.addEventListener ) {
		fullscreen.addEventListener( 'change', syncModal );
	}

	// Фокус не должен уходить на страницу за полноэкранным окном.
	panel.addEventListener( 'keydown', ( e ) => {
		if ( 'Tab' !== e.key || ! state.open || ! fullscreen.matches ) {
			return;
		}
		const items = focusables();
		if ( ! items.length ) {
			return;
		}
		const first = items[ 0 ];
		const last = items[ items.length - 1 ];
		if ( e.shiftKey && ( document.activeElement === first || document.activeElement === panel ) ) {
			e.preventDefault();
			last.focus();
		} else if ( ! e.shiftKey && document.activeElement === last ) {
			e.preventDefault();
			first.focus();
		}
	} );
	document.addEventListener( 'focusin', ( e ) => {
		if ( state.open && fullscreen.matches && ! panel.contains( e.target ) ) {
			panel.focus( { preventScroll: true } );
		}
	} );

	const restoreFocus = () => {
		const target = opener && document.contains( opener ) && opener.offsetParent !== null ? opener : toggle;
		opener = null;
		target.focus();
	};

	const open = () => {
		if ( ! state.open && ! root.contains( document.activeElement ) ) {
			opener = document.activeElement;
		}
		state.open = true;
		panel.hidden = false;
		syncModal();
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
		} else {
			// На touch-устройствах поле сразу не фокусируем (выскочит клавиатура), но фокус переводим в диалог.
			panel.focus( { preventScroll: true } );
		}
		poll();
	};

	const close = () => {
		cancelVoice();
		state.open = false;
		panel.hidden = true;
		syncModal();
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

	// Внешние кнопки темы: <button data-tgsa-chat-open> и селекторы из настроек.
	const triggers = [ '[data-tgsa-chat-open]' ].concat( String( config.trigger || '' ).split( ',' ) );
	const isTrigger = ( target ) =>
		triggers.some( ( selector ) => {
			try {
				return !! selector.trim() && !! target.closest( selector.trim() );
			} catch ( e ) {
				return false; // Ошибка в одном селекторе не ломает остальные.
			}
		} );
	// Перехват на фазе погружения: меню и попапы темы часто останавливают всплытие клика.
	document.addEventListener( 'click', ( e ) => {
		// Клики внутри самого чата не считаются, даже если селектор задан слишком широко.
		if ( ! e.target.closest || root.contains( e.target ) || ! isTrigger( e.target ) ) {
			return;
		}
		e.preventDefault();
		sound.unlock();
		if ( ! state.open ) {
			open();
		}
	}, true );
	closeBtn.addEventListener( 'click', () => {
		close();
		restoreFocus();
	} );
	document.addEventListener( 'keydown', ( e ) => {
		if ( 'Escape' === e.key && state.open ) {
			close();
			restoreFocus();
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

	/* ---------- Голосовой ввод: распознавание речи средствами браузера ---------- */

	// Кнопка есть в разметке, только если голосовой ввод включён в настройках.
	const voiceBtn = root.querySelector( '.tgsa-chat__voice' );
	const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
	let recognition = null;
	// В Brave и Opera функция распознавания объявлена, но не работает.
	const brokenBrowser = !! window.navigator.brave || /OPR\//.test( window.navigator.userAgent );
	const voiceLang = String( config.locale || document.documentElement.lang ).split( /[_-]/ ).slice( 0, 2 ).join( '-' );
	const BROKEN_KEY = 'telegramSaChatNoVoice';
	const knownBroken = () => {
		try {
			return !! window.sessionStorage.getItem( BROKEN_KEY );
		} catch ( e ) {
			return false;
		}
	};
	// Распознавание отказало по вине браузера: убираем кнопку до конца визита.
	const disableVoice = () => {
		voiceBtn.hidden = true;
		try {
			window.sessionStorage.setItem( BROKEN_KEY, '1' );
		} catch ( e ) {
			// Приватный режим: кнопка скрыта только на этой странице.
		}
	};

	/* Диаграмма громкости под время диктовки: видно, что голос слышно. */
	const wave = root.querySelector( '.tgsa-chat__wave' );
	const bars = [];
	// Второй захват микрофона на телефонах и в Safari может помешать распознаванию,
	// поэтому настоящую громкость измеряем только в настольных Chrome и Edge,
	// в остальных столбики двигаются, пока браузер слышит речь.
	const canMeasure = /Chrome\//.test( window.navigator.userAgent ) && ! /Android|Mobile/i.test( window.navigator.userAgent );
	let meter = null;
	let speaking = false;
	let heardAt = 0;

	const stopMeter = () => {
		if ( ! meter ) {
			return;
		}
		window.clearInterval( meter.timer );
		if ( meter.stream ) {
			meter.stream.getTracks().forEach( ( track ) => track.stop() );
		}
		if ( meter.ctx ) {
			meter.ctx.close();
		}
		meter = null;
		wave.hidden = true;
	};

	const startMeter = () => {
		if ( ! wave ) {
			return;
		}
		const box = wave.querySelector( '.tgsa-chat__wave-bars' );
		while ( bars.length < 32 ) {
			bars.push( box.appendChild( document.createElement( 'i' ) ) );
		}
		const levels = bars.map( () => 0 );
		const current = { stream: null, ctx: null, analyser: null, data: null };
		meter = current;
		speaking = false;
		heardAt = 0;
		bars.forEach( ( bar ) => {
			bar.style.transform = '';
		} );
		wave.hidden = false;

		current.timer = window.setInterval( () => {
			let level = 0;
			if ( current.analyser ) {
				current.analyser.getByteTimeDomainData( current.data );
				const sum = current.data.reduce( ( acc, v ) => acc + Math.pow( ( v - 128 ) / 128, 2 ), 0 );
				level = Math.min( 1, Math.sqrt( sum / current.data.length ) * 5 );
			} else if ( speaking || Date.now() - heardAt < 700 ) {
				level = 0.25 + Math.random() * 0.75;
			}
			// Новое значение справа, старые уезжают влево.
			levels.shift();
			levels.push( level );
			bars.forEach( ( bar, i ) => {
				bar.style.transform = 'scaleY(' + Math.max( 0.12, levels[ i ] ).toFixed( 2 ) + ')';
			} );
		}, 80 );

		const AudioCtx = window.AudioContext || window.webkitAudioContext;
		if ( ! canMeasure || ! AudioCtx || ! window.navigator.mediaDevices ) {
			return;
		}
		// Контекст создаём сразу, по клику: позже браузер может не дать его запустить.
		current.ctx = new AudioCtx();
		window.navigator.mediaDevices.getUserMedia( { audio: true } ).then(
			( stream ) => {
				// Пока ждали разрешения, диктовку могли уже остановить.
				if ( current !== meter ) {
					stream.getTracks().forEach( ( track ) => track.stop() );
					return;
				}
				current.stream = stream;
				current.analyser = current.ctx.createAnalyser();
				current.analyser.fftSize = 512;
				current.data = new Uint8Array( current.analyser.fftSize );
				current.ctx.createMediaStreamSource( stream ).connect( current.analyser );
				current.ctx.resume();
			},
			() => {
				// Отказ в доступе покажет само распознавание.
			}
		);
	};

	const syncVoice = ( recording ) => {
		stopMeter();
		if ( recording ) {
			startMeter();
		}
		const label = recording ? i18n.voiceStop : i18n.voiceStart;
		voiceBtn.classList.toggle( 'is-recording', recording );
		voiceBtn.setAttribute( 'aria-pressed', recording ? 'true' : 'false' );
		voiceBtn.setAttribute( 'aria-label', label );
		voiceBtn.title = label;
	};

	// Прервать диктовку: всё, что уже в поле, остаётся, запоздавшие результаты не принимаются.
	const cancelVoice = () => {
		if ( ! recognition ) {
			return;
		}
		const current = recognition;
		recognition = null;
		current.abort();
		syncVoice( false );
	};

	const startVoice = () => {
		const current = new Recognition();
		const before = textarea.value.replace( /\s+$/, '' );
		const max = parseInt( textarea.getAttribute( 'maxlength' ), 10 ) || Infinity;

		current.lang = voiceLang;
		current.interimResults = true;
		// Chrome на Android в непрерывном режиме дублирует фразы — там слушаем по одной.
		current.continuous = ! /Android/i.test( window.navigator.userAgent );

		current.onresult = ( e ) => {
			if ( current !== recognition ) {
				return;
			}
			heardAt = Date.now();
			const spoken = Array.from( e.results, ( r ) => r[ 0 ].transcript.trim() ).filter( Boolean ).join( ' ' );
			textarea.value = [ before, spoken ].filter( Boolean ).join( ' ' ).slice( 0, max );
			autosize();
			textarea.scrollTop = textarea.scrollHeight;
		};
		current.onspeechstart = () => {
			speaking = true;
		};
		current.onspeechend = () => {
			speaking = false;
		};
		current.onerror = ( e ) => {
			if ( current !== recognition || 'aborted' === e.error || 'no-speech' === e.error ) {
				return;
			}
			if ( 'not-allowed' === e.error || 'service-not-allowed' === e.error ) {
				showError( i18n.voiceDenied );
			} else {
				showError( 'audio-capture' === e.error ? i18n.voiceNoMic : i18n.voiceError );
				// «network» без интернета — временная ошибка, кнопку не трогаем.
				if ( 'language-not-supported' === e.error || ( 'network' === e.error && window.navigator.onLine ) ) {
					disableVoice();
				}
			}
		};
		current.onend = () => {
			if ( current === recognition ) {
				recognition = null;
				syncVoice( false );
			}
		};

		showError( '' );
		try {
			current.start();
		} catch ( e ) {
			showError( i18n.voiceError );
			return;
		}
		recognition = current;
		syncVoice( true );
	};

	// Без поддержки браузера или без HTTPS кнопка остаётся скрытой.
	if ( voiceBtn && Recognition && false !== window.isSecureContext && ! brokenBrowser && ! knownBroken() ) {
		// Firefox распознаёт только на устройстве и без модели языка просит посетителя её скачать.
		// Поэтому кнопку показываем, лишь когда браузер отвечает, что всё уже готово.
		if ( ! /Firefox\//.test( window.navigator.userAgent ) ) {
			voiceBtn.hidden = false;
		} else if ( Recognition.available ) {
			Recognition.available( { langs: [ voiceLang ], processLocally: true } ).then(
				( status ) => {
					voiceBtn.hidden = 'available' !== status;
				},
				() => {
					// Браузер не смог ответить — кнопка остаётся скрытой.
				}
			);
		}
		voiceBtn.addEventListener( 'click', () => {
			if ( recognition ) {
				// stop(), а не abort(): последняя фраза ещё успеет распознаться.
				recognition.stop();
			} else if ( ! sendBtn.disabled ) {
				startVoice();
			}
		} );
		// Посетитель начал печатать сам (или вставил эмодзи) — диктовка не должна затирать правки.
		textarea.addEventListener( 'input', cancelVoice );
	}

	/* ---------- Отправка ---------- */

	const autosize = () => {
		textarea.style.height = 'auto';
		// scrollHeight не учитывает рамку: без поправки у поля появляется лишняя прокрутка.
		const border = textarea.offsetHeight - textarea.clientHeight;
		textarea.style.height = Math.min( textarea.scrollHeight + border, 140 ) + 'px';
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

		cancelVoice();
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
