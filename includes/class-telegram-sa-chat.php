<?php
/**
 * Онлайн-чат: кнопка на сайте → Telegram, ответы менеджера (Reply) → обратно в окно чата.
 *
 * Сообщения посетителя уходят в Telegram с меткой #chat_<код>. Менеджер отвечает
 * через «Відповісти», Telegram присылает ответ на вебхук, сайт кладёт его в переписку,
 * а окно чата забирает новые сообщения опросом REST.
 *
 * @package Telegram_SA
 */

defined( 'ABSPATH' ) || exit;

final class Telegram_SA_Chat {

	const NS            = 'telegram-sa/v1';
	const SECRET_OPTION = 'telegram_sa_webhook_secret';
	const SEEN_OPTION   = 'telegram_sa_seen_chats';
	const HOOK_OPTION   = 'telegram_sa_last_hook';
	const THREAD_TTL    = 7 * DAY_IN_SECONDS;
	const MAX_MESSAGES  = 200;
	const MAX_LENGTH    = 2000;
	const TAG           = '#chat_';

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_footer', array( __CLASS__, 'render' ) );
		add_action( 'update_option_' . TELEGRAM_SA_OPTION, array( __CLASS__, 'on_options_saved' ), 10, 2 );
		add_action( 'add_option_' . TELEGRAM_SA_OPTION, array( __CLASS__, 'on_options_added' ), 10, 2 );
	}

	/* ------------------------------------------------------------------
	 * Включён ли чат
	 * ------------------------------------------------------------------ */

	public static function enabled(): bool {
		return self::switched_on( telegram_sa_options() ) && Telegram_SA_Api::is_configured();
	}

	/**
	 * Чат нужен, если включена кнопка на сайте или задан элемент, по клику на который он открывается.
	 */
	public static function switched_on( array $o ): bool {
		return ! empty( $o['chat_enabled'] ) || '' !== trim( (string) ( $o['chat_trigger'] ?? '' ) );
	}

	/**
	 * Выводится ли виджет на текущей странице (для кнопок темы с data-tgsa-chat-open).
	 */
	public static function visible(): bool {
		return self::enabled() && ! is_admin() && (bool) apply_filters( 'telegram_sa_chat_show', true );
	}

	/* ------------------------------------------------------------------
	 * Вебхук
	 * ------------------------------------------------------------------ */

	public static function webhook_url(): string {
		// Фильтр нужен для локальной разработки: туда подставляют публичный адрес туннеля (ngrok и т.п.).
		return (string) apply_filters( 'telegram_sa_webhook_url', rest_url( self::NS . '/webhook' ) );
	}

	private static function secret(): string {
		$secret = (string) get_option( self::SECRET_OPTION, '' );
		if ( '' === $secret ) {
			$secret = wp_generate_password( 48, false, false );
			update_option( self::SECRET_OPTION, $secret, false );
		}

		return $secret;
	}

	/**
	 * Подключить вебхук, если чат включён, иначе отключить.
	 *
	 * @return true|WP_Error
	 */
	public static function sync_webhook() {
		if ( '' === trim( (string) telegram_sa_options()['token'] ) ) {
			return true;
		}

		if ( ! self::switched_on( telegram_sa_options() ) ) {
			$result = Telegram_SA_Api::request( 'deleteWebhook' );
		} else {
			$result = Telegram_SA_Api::request(
				'setWebhook',
				array(
					'url'             => self::webhook_url(),
					'secret_token'    => self::secret(),
					'allowed_updates' => wp_json_encode( array( 'message', 'channel_post' ) ),
					'max_connections' => 5,
				)
			);
		}

		return is_wp_error( $result ) ? $result : true;
	}

	public static function on_options_saved( $old, $new ): void {
		delete_transient( Telegram_SA_Settings::STATUS_KEY );
		$old = is_array( $old ) ? $old : array();
		$new = is_array( $new ) ? $new : array();
		if ( ( $old['token'] ?? '' ) === ( $new['token'] ?? '' ) && self::switched_on( $old ) === self::switched_on( $new ) ) {
			return;
		}
		self::report_sync( self::sync_webhook() );
	}

	public static function on_options_added( $option, $value ): void {
		self::on_options_saved( array(), $value );
	}

	private static function report_sync( $result ): void {
		if ( is_wp_error( $result ) && function_exists( 'add_settings_error' ) ) {
			/* translators: %s: error message */
			add_settings_error( TELEGRAM_SA_OPTION, 'webhook', sprintf( __( 'Chat: could not connect the Telegram webhook — %s', 'telegram-sa' ), $result->get_error_message() ) );
		}
	}

	/* ------------------------------------------------------------------
	 * REST
	 * ------------------------------------------------------------------ */

	public static function routes(): void {
		$session = array(
			'required'          => true,
			'type'              => 'string',
			'validate_callback' => static function ( $value ) {
				return is_string( $value ) && (bool) preg_match( '/^[a-f0-9]{32}$/', $value );
			},
		);
		$after   = array(
			'type'              => 'integer',
			'default'           => 0,
			'sanitize_callback' => 'absint',
		);

		register_rest_route(
			self::NS,
			'/chat/send',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_send' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'session' => $session,
					'after'   => $after,
				),
			)
		);

		register_rest_route(
			self::NS,
			'/chat/poll',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_poll' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'session' => $session,
					'after'   => $after,
				),
			)
		);

		register_rest_route(
			self::NS,
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_webhook' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Посетитель отправил сообщение.
	 */
	public static function rest_send( WP_REST_Request $request ) {
		// REST не знает язык страницы WPML: берём его из запроса, чтобы ошибки были на языке посетителя.
		Telegram_SA_I18n::adopt_request_locale( $request->get_param( 'locale' ) );

		if ( ! self::enabled() ) {
			return self::error( __( 'Chat is temporarily unavailable.', 'telegram-sa' ), 503 );
		}

		// Ловушка для ботов.
		if ( '' !== (string) $request->get_param( 'website' ) ) {
			return self::response( array( 'messages' => array(), 'named' => true ) );
		}

		$session = (string) $request->get_param( 'session' );
		$code    = self::code( $session );
		$thread  = self::thread( $code );

		// Длину режем до очистки: на сервере нельзя полагаться на maxlength в HTML.
		$text = trim( sanitize_textarea_field( self::param( $request, 'text', self::MAX_LENGTH ) ) );
		if ( '' === $text ) {
			return self::error( __( 'Please write a message.', 'telegram-sa' ), 422, 'text' );
		}
		$text = mb_substr( $text, 0, self::MAX_LENGTH );

		if ( '' === $thread['name'] ) {
			$name    = trim( sanitize_text_field( self::param( $request, 'name', 60 ) ) );
			$contact = trim( sanitize_text_field( self::param( $request, 'contact', 80 ) ) );
			if ( '' === $name ) {
				return self::error( __( 'Please tell us how to address you.', 'telegram-sa' ), 422, 'name' );
			}
			$thread['name']    = $name;
			$thread['contact'] = $contact;
		}

		// Не чаще раза в 2 секунды в одном чате, не больше 30 сообщений за 10 минут на сессию
		// и 60 — с одного адреса (за прокси адрес общий, поэтому лимит по сессии отдельный).
		if ( get_transient( 'tgsa_chat_lock_' . $code ) ) {
			return self::error( __( 'Please wait a second before the next message.', 'telegram-sa' ), 429 );
		}
		if (
			! Telegram_SA_Api::hit( 'tgsa_chat_s_' . $code, 30, 10 * MINUTE_IN_SECONDS )
			|| ! Telegram_SA_Api::hit( 'tgsa_chat_ip_' . Telegram_SA_Api::visitor_key(), 60, 10 * MINUTE_IN_SECONDS )
		) {
			return self::error( __( 'Too many messages. Please try again a little later.', 'telegram-sa' ), 429 );
		}
		set_transient( 'tgsa_chat_lock_' . $code, 1, 2 );

		$page = esc_url_raw( self::param( $request, 'page', 500 ) );
		if ( $page && ! Telegram_SA_Api::same_site_url( $page ) ) {
			$page = '';
		}

		$is_new = ! $thread['messages'];
		$tg_page = $page && $page !== $thread['page'] ? $page : '';
		$tg      = Telegram_SA_I18n::manager(
			static function () use ( $thread, $code, $text, $is_new, $tg_page ): string {
				return self::telegram_text( $thread, $code, $text, $is_new, $tg_page );
			}
		);

		if ( ! Telegram_SA_Api::send( $tg ) ) {
			return self::error( __( 'Could not send the message. Please try again.', 'telegram-sa' ), 502 );
		}

		// Перечитываем под блокировкой: за время запроса к Telegram мог прийти ответ менеджера,
		// и запись без блокировки затёрла бы его.
		$locked           = Telegram_SA_Api::lock( $code );
		$fresh            = self::thread( $code );
		$fresh['name']    = $thread['name'];
		$fresh['contact'] = $thread['contact'];
		if ( $page ) {
			$fresh['page'] = $page;
		}
		$fresh = self::append( $fresh, 'user', $text );
		self::save( $code, $fresh );
		if ( $locked ) {
			Telegram_SA_Api::unlock( $code );
		}

		return self::response(
			array(
				'messages' => self::after( $fresh, (int) $request->get_param( 'after' ) ),
				'named'    => true,
			)
		);
	}

	/**
	 * Окно чата забирает новые сообщения.
	 */
	public static function rest_poll( WP_REST_Request $request ) {
		$code = self::code( (string) $request->get_param( 'session' ) );

		// Опрос: не чаще 5 раз за 10 секунд на сессию и 120 раз в минуту с одного адреса.
		if ( ! Telegram_SA_Api::hit( 'tgsa_poll_s_' . $code, 5, 10 ) || ! Telegram_SA_Api::hit( 'tgsa_poll_ip_' . Telegram_SA_Api::visitor_key(), 120, MINUTE_IN_SECONDS ) ) {
			$response = self::error( __( 'Too many requests.', 'telegram-sa' ), 429 );
			$response->header( 'Retry-After', '10' );

			return $response;
		}

		$thread = self::thread( $code );

		return self::response(
			array(
				'messages' => self::after( $thread, (int) $request->get_param( 'after' ) ),
				'named'    => '' !== $thread['name'],
			)
		);
	}

	/**
	 * Telegram прислал обновление.
	 */
	public static function rest_webhook( WP_REST_Request $request ) {
		$secret = (string) get_option( self::SECRET_OPTION, '' );
		$header = (string) $request->get_header( 'X-Telegram-Bot-Api-Secret-Token' );
		if ( '' === $secret || ! hash_equals( $secret, $header ) ) {
			self::hook_log( 'secret' );
			return new WP_REST_Response( array( 'ok' => false ), 403 );
		}

		$update  = $request->get_json_params();
		// Из групп и личных чатов приходит message, из каналов — channel_post.
		$message = null;
		foreach ( array( 'message', 'channel_post' ) as $key ) {
			if ( is_array( $update ) && isset( $update[ $key ] ) && is_array( $update[ $key ] ) ) {
				$message = $update[ $key ];
				break;
			}
		}
		if ( ! $message || empty( $message['chat']['id'] ) ) {
			self::hook_log( 'no_message' );
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		$chat_id = (string) $message['chat']['id'];
		self::remember_chat( $message['chat'] );

		// Принимаем ответы только из чатов, указанных в настройках.
		if ( ! in_array( $chat_id, Telegram_SA_Api::base_chat_ids(), true ) ) {
			self::hook_log( 'chat_not_allowed', $chat_id );
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		$source = '';
		if ( ! empty( $message['reply_to_message'] ) ) {
			$reply  = $message['reply_to_message'];
			$source = (string) ( $reply['text'] ?? $reply['caption'] ?? '' );
		}
		$text = trim( (string) ( $message['text'] ?? $message['caption'] ?? '' ) );

		$code = self::find_code( $source );
		// Без «Відповісти» можно написать: #chat_код текст.
		if ( '' === $code && preg_match( '/^' . preg_quote( self::TAG, '/' ) . '([a-f0-9]{10})\s+/u', $text, $m ) ) {
			$code = $m[1];
			$text = trim( mb_substr( $text, mb_strlen( $m[0] ) ) );
		}
		if ( '' === $code ) {
			self::hook_log( empty( $message['reply_to_message'] ) ? 'not_reply' : 'no_code', $chat_id );
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		$message_id = (int) $message['message_id'];
		if ( '' === $text ) {
			self::hook_log( 'no_text', $chat_id );
			self::notify_manager( $chat_id, $message_id, __( 'The visitor can only be sent text.', 'telegram-sa' ) );
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		// Чтение и запись диалога — под блокировкой, чтобы не потерять сообщение посетителя,
		// которое сайт записывает одновременно.
		$update_id = is_array( $update ) && isset( $update['update_id'] ) ? (int) $update['update_id'] : 0;
		$locked    = Telegram_SA_Api::lock( $code );
		$thread    = self::thread( $code );

		if ( ! $thread['messages'] ) {
			if ( $locked ) {
				Telegram_SA_Api::unlock( $code );
			}
			self::hook_log( 'no_thread', $chat_id );
			self::notify_manager( $chat_id, $message_id, __( 'Chat not found: it has expired or the visitor cleared their browser data.', 'telegram-sa' ) );
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		// Telegram повторяет доставку, если вебхук не ответил вовремя: тот же update не добавляем дважды.
		if ( $update_id && in_array( $update_id, $thread['updates'], true ) ) {
			if ( $locked ) {
				Telegram_SA_Api::unlock( $code );
			}
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}
		if ( $update_id ) {
			$thread['updates'][] = $update_id;
			$thread['updates']   = array_slice( $thread['updates'], -20 );
		}

		self::save( $code, self::append( $thread, 'manager', mb_substr( $text, 0, 4000 ) ) );
		if ( $locked ) {
			Telegram_SA_Api::unlock( $code );
		}
		self::hook_log( 'delivered', $chat_id );

		// Отметка в Telegram, что ответ доставлен на сайт.
		Telegram_SA_Api::request(
			'setMessageReaction',
			array(
				'chat_id'    => $chat_id,
				'message_id' => $message_id,
				'reaction'   => wp_json_encode( array( array( 'type' => 'emoji', 'emoji' => '👍' ) ) ),
			),
			5
		);

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Что вебхук сделал с последним сообщением из Telegram — для диагностики в настройках.
	 */
	private static function hook_log( string $result, string $chat_id = '' ): void {
		// Публичный адрес: одинаковые отказы (например, неверный секрет) пишем в базу не чаще раза в минуту.
		$prev = get_option( self::HOOK_OPTION );
		if (
			'delivered' !== $result && is_array( $prev )
			&& ( $prev['result'] ?? '' ) === $result && (string) ( $prev['chat_id'] ?? '' ) === $chat_id
			&& time() - (int) ( $prev['time'] ?? 0 ) < MINUTE_IN_SECONDS
		) {
			return;
		}

		update_option(
			self::HOOK_OPTION,
			array(
				'time'    => time(),
				'result'  => $result,
				'chat_id' => $chat_id,
			),
			false
		);
	}

	/**
	 * Человекочитаемый итог последнего события вебхука: array( type, text ) или пустой массив.
	 */
	public static function last_hook(): array {
		$log = get_option( self::HOOK_OPTION );
		if ( ! is_array( $log ) || empty( $log['result'] ) ) {
			return array();
		}

		$chat = (string) ( $log['chat_id'] ?? '' );
		switch ( $log['result'] ) {
			case 'delivered':
				$res = array( 'success', __( 'the reply was delivered to the site chat.', 'telegram-sa' ) );
				break;
			case 'secret':
				$res = array( 'error', __( 'rejected: wrong secret. Click “Connect webhook” again.', 'telegram-sa' ) );
				break;
			case 'chat_not_allowed':
				/* translators: %s: Telegram chat ID */
				$res = array( 'error', sprintf( __( 'ignored: the chat %s is not listed in Chat ID.', 'telegram-sa' ), $chat ) );
				break;
			case 'not_reply':
				$res = array( 'warning', __( 'ignored: the message was not a reply. Press “Reply” on the bot message “New chat from the site”.', 'telegram-sa' ) );
				break;
			case 'no_code':
				$res = array( 'warning', __( 'ignored: you replied to a message that is not a chat message. Reply to the bot message “New chat from the site” or to a visitor message.', 'telegram-sa' ) );
				break;
			case 'no_text':
				$res = array( 'warning', __( 'ignored: the reply has no text.', 'telegram-sa' ) );
				break;
			case 'no_thread':
				$res = array( 'warning', __( 'ignored: the conversation was not found (it expired after 7 days or its data was lost).', 'telegram-sa' ) );
				break;
			default:
				$res = array( 'warning', __( 'ignored: no message in the update.', 'telegram-sa' ) );
		}

		return array(
			'type' => $res[0],
			'text' => wp_date( 'd.m.Y H:i', (int) $log['time'] ) . ' — ' . $res[1],
		);
	}

	/* ------------------------------------------------------------------
	 * Переписка
	 * ------------------------------------------------------------------ */

	/**
	 * Публичный код переписки: по нему отвечает менеджер, но по нему нельзя прочитать чат.
	 */
	private static function code( string $session ): string {
		return substr( hash_hmac( 'sha256', $session, wp_salt( 'auth' ) ), 0, 10 );
	}

	private static function find_code( string $text ): string {
		return preg_match( '/' . preg_quote( self::TAG, '/' ) . '([a-f0-9]{10})\b/', $text, $m ) ? $m[1] : '';
	}

	private static function thread( string $code ): array {
		$thread = get_transient( 'tgsa_chat_' . $code );

		return wp_parse_args(
			is_array( $thread ) ? $thread : array(),
			array(
				'seq'      => 0,
				'updates'  => array(),
				'name'     => '',
				'contact'  => '',
				'page'     => '',
				'messages' => array(),
			)
		);
	}

	private static function save( string $code, array $thread ): void {
		set_transient( 'tgsa_chat_' . $code, $thread, self::THREAD_TTL );
	}

	private static function append( array $thread, string $from, string $text ): array {
		$thread['seq']++;
		$thread['messages'][] = array(
			'id'   => $thread['seq'],
			'from' => $from,
			'text' => $text,
			'time' => time(),
		);
		if ( count( $thread['messages'] ) > self::MAX_MESSAGES ) {
			$thread['messages'] = array_slice( $thread['messages'], -self::MAX_MESSAGES );
		}

		return $thread;
	}

	private static function after( array $thread, int $after ): array {
		$list = array();
		foreach ( $thread['messages'] as $message ) {
			if ( $message['id'] > $after ) {
				$list[] = array(
					'id'   => (int) $message['id'],
					'from' => $message['from'],
					'text' => $message['text'],
					'time' => wp_date( 'H:i', (int) $message['time'] ),
				);
			}
		}

		return $list;
	}

	private static function telegram_text( array $thread, string $code, string $text, bool $is_new, string $page ): string {
		$e     = array( 'Telegram_SA_Api', 'esc' );
		$tag   = self::TAG . $code;
		$lines = array();

		if ( $is_new ) {
			$lines[] = '💬 <b>' . $e( __( 'New chat from the site', 'telegram-sa' ) ) . '</b> ' . $tag;
			$lines[] = '<b>' . $e( __( 'Name', 'telegram-sa' ) ) . ':</b> ' . $e( $thread['name'] );
			if ( '' !== $thread['contact'] ) {
				$lines[] = '<b>' . $e( __( 'Contact', 'telegram-sa' ) ) . ':</b> ' . $e( $thread['contact'] );
			}
		} else {
			$lines[] = '💬 <b>' . $e( $thread['name'] ) . '</b> ' . $tag;
		}
		if ( $page ) {
			$lines[] = '🔗 ' . $e( $page );
		}
		$lines[] = '';
		$lines[] = $e( $text );
		if ( $is_new ) {
			$lines[] = '';
			$lines[] = '<i>↩️ ' . $e( __( 'To reply to the visitor, press “Reply” on this message.', 'telegram-sa' ) ) . '</i>';
		}

		return (string) apply_filters( 'telegram_sa_chat_message', implode( "\n", $lines ), $thread, $text );
	}

	private static function notify_manager( string $chat_id, int $message_id, string $text ): void {
		Telegram_SA_Api::request(
			'sendMessage',
			array(
				'chat_id'          => $chat_id,
				'text'             => '⚠️ ' . $text,
				'reply_parameters' => wp_json_encode( array( 'message_id' => $message_id, 'allow_sending_without_reply' => true ) ),
			),
			5
		);
	}

	/**
	 * Чаты, из которых писали боту, — для «Знайти chat_id», пока активен вебхук.
	 */
	private static function remember_chat( array $chat ): void {
		$seen = get_option( self::SEEN_OPTION, array() );
		$seen = is_array( $seen ) ? $seen : array();
		$id   = (string) $chat['id'];
		if ( isset( $seen[ $id ] ) ) {
			return;
		}

		$title = $chat['title'] ?? trim( ( $chat['first_name'] ?? '' ) . ' ' . ( $chat['last_name'] ?? '' ) );
		if ( ! empty( $chat['username'] ) ) {
			$title .= ' (@' . $chat['username'] . ')';
		}
		$seen[ $id ] = array(
			'id'    => $id,
			'title' => $title,
			'type'  => $chat['type'] ?? '',
		);
		update_option( self::SEEN_OPTION, array_slice( $seen, -20, null, true ), false );
	}

	public static function seen_chats(): array {
		$seen = get_option( self::SEEN_OPTION, array() );

		return is_array( $seen ) ? array_values( $seen ) : array();
	}

	private static function response( array $data ): WP_REST_Response {
		$response = new WP_REST_Response( $data, 200 );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	private static function error( string $message, int $status, string $field = '' ): WP_REST_Response {
		$response = new WP_REST_Response( array( 'message' => $message, 'field' => $field ), $status );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Строковый параметр запроса, обрезанный до $max символов (до любой очистки).
	 */
	private static function param( WP_REST_Request $request, string $key, int $max ): string {
		$value = $request->get_param( $key );

		return is_scalar( $value ) ? mb_substr( (string) $value, 0, $max ) : '';
	}

	/* ------------------------------------------------------------------
	 * Виджет
	 * ------------------------------------------------------------------ */

	private static function telegram_link(): string {
		$link = (string) telegram_sa_options()['chat_link'];
		return preg_match( '#^(https?://|tg://)#i', $link ) ? $link : '';
	}

	public static function assets(): void {
		if ( ! self::visible() ) {
			return;
		}

		wp_enqueue_style( 'telegram-sa-chat', TELEGRAM_SA_URL . 'assets/css/chat.css', array(), TELEGRAM_SA_VERSION );
		wp_enqueue_script( 'telegram-sa-chat', TELEGRAM_SA_URL . 'assets/js/chat.js', array(), TELEGRAM_SA_VERSION, true );
		wp_localize_script(
			'telegram-sa-chat',
			'telegramSaChat',
			array(
				'sendUrl' => rest_url( self::NS . '/chat/send' ),
				'pollUrl' => rest_url( self::NS . '/chat/poll' ),
				'error'   => __( 'Could not send. Check your connection and try again.', 'telegram-sa' ),
				'locale'  => determine_locale(),
				'emoji'   => self::emoji_enabled(),
				'trigger' => (string) telegram_sa_options()['chat_trigger'],
				'i18n'    => array(
					'open'        => __( 'Open Telegram chat', 'telegram-sa' ),
					'close'       => __( 'Close Telegram chat', 'telegram-sa' ),
					'newMessage'  => __( 'New message', 'telegram-sa' ),
					'nameNeeded'  => __( 'Please tell us how to address you.', 'telegram-sa' ),
					'emoji'       => __( 'Insert emoji', 'telegram-sa' ),
					'soundOn'     => __( 'Turn sound on', 'telegram-sa' ),
					'soundOff'    => __( 'Turn sound off', 'telegram-sa' ),
					'voiceStart'  => __( 'Dictate a message', 'telegram-sa' ),
					'voiceStop'   => __( 'Stop dictation', 'telegram-sa' ),
					'voiceDenied' => __( 'Allow access to the microphone in your browser settings.', 'telegram-sa' ),
					'voiceNoMic'  => __( 'Microphone not found.', 'telegram-sa' ),
					'voiceError'  => __( 'Voice input is not available right now. Please type your message.', 'telegram-sa' ),
				),
			)
		);
	}

	const COLOR_DEFAULTS = array(
		'bg'     => '#0e0b0a',
		'text'   => '#f1e4d8',
		'accent' => '#d8b49a',
	);

	/**
	 * Готовые палитры: ключ => array( название, фон, текст, акцент ).
	 */
	public static function presets(): array {
		return array(
			'gold' => array( __( 'Dark & gold', 'telegram-sa' ), '#0e0b0a', '#f1e4d8', '#d8b49a' ),
			'blue' => array( __( 'Telegram blue', 'telegram-sa' ), '#0f1720', '#e8f0f7', '#2aabee' ),
			'green' => array( __( 'Graphite & green', 'telegram-sa' ), '#111827', '#e5e7eb', '#34d399' ),
			'teal' => array( __( 'Deep teal', 'telegram-sa' ), '#08201f', '#e6f6f4', '#2dd4bf' ),
			'violet' => array( __( 'Violet night', 'telegram-sa' ), '#17112a', '#ece8ff', '#a78bfa' ),
			'rose' => array( __( 'Rose night', 'telegram-sa' ), '#1f0f16', '#fbe8ef', '#f472b6' ),
			'amber' => array( __( 'Amber', 'telegram-sa' ), '#1c1208', '#fdf0dc', '#f59e0b' ),
			'crimson' => array( __( 'Crimson', 'telegram-sa' ), '#190b0d', '#fbe9ea', '#ef4444' ),
			'mono' => array( __( 'Monochrome', 'telegram-sa' ), '#000000', '#ffffff', '#ffffff' ),
			'light' => array( __( 'Light', 'telegram-sa' ), '#ffffff', '#1f2937', '#2563eb' ),
			'cream' => array( __( 'Cream & terracotta', 'telegram-sa' ), '#fbf6ee', '#3b2f26', '#a94a22' ),
			'mint' => array( __( 'Light mint', 'telegram-sa' ), '#f4fbf7', '#14342b', '#0b7a52' ),
			'lavender' => array( __( 'Light lavender', 'telegram-sa' ), '#faf7ff', '#2e1f4d', '#7c3aed' ),
			'slate' => array( __( 'Light slate', 'telegram-sa' ), '#f3f4f6', '#1f2937', '#374151' ),
		);
	}

	/**
	 * CSS-переменные окна чата из выбранных в настройках цветов.
	 *
	 * @param array $o     Настройки.
	 * @param bool  $force Вернуть палитру, даже если цвета не заданы (для предпросмотра).
	 * @return array Имя переменной => значение.
	 */
	public static function palette( array $o, bool $force = false ): array {
		$c   = array();
		$any = false;
		foreach ( self::COLOR_DEFAULTS as $key => $default ) {
			$value = sanitize_hex_color( (string) ( $o[ 'chat_color_' . $key ] ?? '' ) );
			$any   = $any || (bool) $value;
			$c[ $key ] = $value ? $value : $default;
		}
		if ( ! $any && ! $force ) {
			return array();
		}

		$rgb = static function ( string $hex ): array {
			$hex = ltrim( $hex, '#' );
			if ( 3 === strlen( $hex ) ) {
				$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
			}

			return array( hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) );
		};
		$rgba = static function ( array $v, string $alpha ): string {
			return 'rgba(' . implode( ',', $v ) . ',' . $alpha . ')';
		};
		$bg     = $rgb( $c['bg'] );
		$text   = $rgb( $c['text'] );
		$accent = $rgb( $c['accent'] );
		$raised = array();
		foreach ( array( 0, 1, 2 ) as $i ) {
			$raised[ $i ] = (int) round( $bg[ $i ] * .92 + $text[ $i ] * .08 );
		}

		return array(
			'--jc-bg'     => $c['bg'],
			'--jc-text'   => $c['text'],
			'--jc-gold'   => $c['accent'],
			'--jc-muted'  => $rgba( $text, '.6' ),
			'--jc-line'   => $rgba( $accent, '.45' ),
			'--jc-soft'   => $rgba( $accent, '.14' ),
			'--jc-bubble' => $rgba( $text, '.06' ),
			'--jc-raised' => 'rgb(' . implode( ',', $raised ) . ')',
		);
	}

	public static function palette_style( array $o, bool $force = false ): string {
		$css = '';
		foreach ( self::palette( $o, $force ) as $name => $value ) {
			$css .= $name . ':' . $value . ';';
		}

		return $css;
	}

	/**
	 * Кнопка выбора эмодзи в поле ввода: включается в настройках, фильтр telegram_sa_chat_emoji имеет приоритет.
	 */
	private static function emoji_enabled(): bool {
		return (bool) apply_filters( 'telegram_sa_chat_emoji', ! empty( telegram_sa_options()['chat_emoji'] ) );
	}

	public static function render(): void {
		if ( ! self::visible() ) {
			return;
		}

		$o    = telegram_sa_options();
		$link = self::telegram_link();
		?>
		<?php $palette = self::palette_style( $o ); ?>
		<?php $icon_only = 'icon' === $o['chat_button']; ?>
		<div class="tgsa-chat<?php echo $icon_only ? ' tgsa-chat--icon' : ''; ?><?php echo 'none' === $o['chat_button'] || empty( $o['chat_enabled'] ) ? ' tgsa-chat--nobutton' : ''; ?>" data-tgsa-chat hidden<?php echo $palette ? ' style="' . esc_attr( $palette ) . '"' : ''; ?>>
			<button class="tgsa-chat__toggle" type="button" aria-expanded="false" aria-controls="tgsa-chat-panel" aria-label="<?php esc_attr_e( 'Open Telegram chat', 'telegram-sa' ); ?>"<?php echo $icon_only ? ' title="' . esc_attr( $o['chat_label'] ) . '"' : ''; ?>>
				<span class="tgsa-chat__icons" aria-hidden="true">
					<svg class="tgsa-chat__icon tgsa-chat__icon--open" viewBox="0 0 24 24"><path d="M20.5 4.5 3.5 11.2l5.6 2 2.1 6.3 3-3.6 4.6 3.4 1.7-14.8Z"/><path d="m9.1 13.2 8-6.2-5.9 7.2"/></svg>
					<svg class="tgsa-chat__icon tgsa-chat__icon--close" viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></svg>
				</span>
				<span class="tgsa-chat__label" aria-hidden="true"><?php echo esc_html( $o['chat_label'] ); ?></span>
				<span class="tgsa-chat__badge" hidden></span>
			</button>

			<section class="tgsa-chat__panel" id="tgsa-chat-panel" role="dialog" aria-modal="false" tabindex="-1" aria-label="<?php echo esc_attr( $o['chat_title'] ); ?>" hidden>
				<header class="tgsa-chat__head">
					<span class="tgsa-chat__head-icon" aria-hidden="true">
						<svg viewBox="0 0 24 24"><path d="M20.5 4.5 3.5 11.2l5.6 2 2.1 6.3 3-3.6 4.6 3.4 1.7-14.8Z"/><path d="m9.1 13.2 8-6.2-5.9 7.2"/></svg>
					</span>
					<div class="tgsa-chat__head-text">
						<p class="tgsa-chat__title"><?php echo esc_html( $o['chat_title'] ); ?></p>
						<?php if ( '' !== $o['chat_subtitle'] ) : ?>
							<p class="tgsa-chat__subtitle"><?php echo esc_html( $o['chat_subtitle'] ); ?></p>
						<?php endif; ?>
					</div>
					<button class="tgsa-chat__mute" type="button" aria-pressed="false" aria-label="<?php esc_attr_e( 'Turn sound off', 'telegram-sa' ); ?>" title="<?php esc_attr_e( 'Turn sound off', 'telegram-sa' ); ?>">
						<svg class="tgsa-chat__sound-on" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9.5h3.5L12 5.5v13l-4.5-4H4v-5Z"/><path d="M15.5 9a4 4 0 0 1 0 6M18 6.5a7.5 7.5 0 0 1 0 11"/></svg>
						<svg class="tgsa-chat__sound-off" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9.5h3.5L12 5.5v13l-4.5-4H4v-5Z"/><path d="m16 9.5 5 5M21 9.5l-5 5"/></svg>
					</button>
					<button class="tgsa-chat__close" type="button" aria-label="<?php esc_attr_e( 'Close chat', 'telegram-sa' ); ?>">
						<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
					</button>
				</header>

				<div class="tgsa-chat__body">
					<?php if ( '' !== $o['chat_welcome'] ) : ?>
						<div class="tgsa-chat__msg tgsa-chat__msg--manager tgsa-chat__msg--welcome"><p class="tgsa-chat__text"><?php echo esc_html( $o['chat_welcome'] ); ?></p></div>
					<?php endif; ?>
					<div class="tgsa-chat__list" aria-live="polite"></div>
				</div>

				<form class="tgsa-chat__form" novalidate>
					<div class="tgsa-chat__intro">
						<input class="tgsa-chat__input" type="text" name="name" maxlength="60" autocomplete="name" placeholder="<?php esc_attr_e( 'Your name', 'telegram-sa' ); ?>" aria-label="<?php esc_attr_e( 'Your name', 'telegram-sa' ); ?>" required>
						<input class="tgsa-chat__input" type="text" name="contact" maxlength="80" autocomplete="tel" placeholder="<?php esc_attr_e( 'Phone or email (optional)', 'telegram-sa' ); ?>" aria-label="<?php esc_attr_e( 'Phone or email', 'telegram-sa' ); ?>">
					</div>
					<div class="tgsa-chat__hp" aria-hidden="true"><input type="text" name="website" tabindex="-1" autocomplete="off"></div>
					<?php if ( ! empty( $o['chat_voice'] ) ) : ?>
						<div class="tgsa-chat__wave" hidden>
							<span class="tgsa-chat__wave-text" role="status"><?php esc_html_e( 'Listening…', 'telegram-sa' ); ?></span>
							<span class="tgsa-chat__wave-bars" aria-hidden="true"></span>
						</div>
					<?php endif; ?>
					<div class="tgsa-chat__compose">
						<?php if ( self::emoji_enabled() ) : ?>
							<button class="tgsa-chat__emoji" type="button" aria-expanded="false" aria-controls="tgsa-chat-emoji" aria-label="<?php esc_attr_e( 'Insert emoji', 'telegram-sa' ); ?>" title="<?php esc_attr_e( 'Insert emoji', 'telegram-sa' ); ?>">
								<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8.5 14.2a4.2 4.2 0 0 0 7 0"/><path d="M9 9.8h.01M15 9.8h.01"/></svg>
							</button>
							<div class="tgsa-chat__emoji-panel" id="tgsa-chat-emoji" hidden></div>
						<?php endif; ?>
						<textarea class="tgsa-chat__textarea" name="text" rows="1" maxlength="<?php echo (int) self::MAX_LENGTH; ?>" placeholder="<?php esc_attr_e( 'Write a message…', 'telegram-sa' ); ?>" aria-label="<?php esc_attr_e( 'Message', 'telegram-sa' ); ?>"></textarea>
						<?php if ( ! empty( $o['chat_voice'] ) ) : ?>
							<button class="tgsa-chat__voice" type="button" aria-pressed="false" aria-label="<?php esc_attr_e( 'Dictate a message', 'telegram-sa' ); ?>" title="<?php esc_attr_e( 'Dictate a message', 'telegram-sa' ); ?>" hidden>
								<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21M9 21h6"/></svg>
							</button>
						<?php endif; ?>
						<button class="tgsa-chat__send" type="submit" aria-label="<?php esc_attr_e( 'Send', 'telegram-sa' ); ?>">
							<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4.5 12 20 4.5 15.5 20l-3-6.5-8-1.5Z"/><path d="m12.5 13.5 3.5-5"/></svg>
							<span><?php esc_html_e( 'Send', 'telegram-sa' ); ?></span>
						</button>
					</div>
					<p class="tgsa-chat__error" role="alert"></p>
				</form>

				<?php if ( $link ) : ?>
					<a class="tgsa-chat__tg" href="<?php echo esc_url( $link, array( 'http', 'https', 'tg' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Message us on Telegram', 'telegram-sa' ); ?></a>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}
}
