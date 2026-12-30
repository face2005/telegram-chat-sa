<?php
/**
 * Запросы к Telegram Bot API.
 *
 * @package Telegram_SA
 */

defined( 'ABSPATH' ) || exit;

final class Telegram_SA_Api {

	const API_URL     = 'https://api.telegram.org/bot';
	const MAX_LENGTH  = 4096;
	const ERROR_OPTION = 'telegram_sa_last_error';

	/**
	 * Экранирование значения для parse_mode=HTML.
	 */
	public static function esc( $value ): string {
		return htmlspecialchars( (string) $value, ENT_NOQUOTES, 'UTF-8' );
	}

	/**
	 * Список chat_id из настроек (через запятую, пробел или с новой строки).
	 */
	public static function chat_ids(): array {
		$raw = (string) telegram_sa_options()['chat_ids'];
		$ids = preg_split( '/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );

		return array_values( array_unique( array_filter( $ids, array( __CLASS__, 'is_chat_id' ) ) ) );
	}

	/**
	 * Числовой ID (в т.ч. -100… для групп) или @username канала.
	 * Для ветки (темы) группы с темами — ID чата и номер темы через двоеточие: -1001234567890:12.
	 */
	public static function is_chat_id( string $id ): bool {
		return (bool) preg_match( '/^(-?\d+(:\d+)?|@[A-Za-z0-9_]{5,})$/', $id );
	}

	/**
	 * Чат без номера ветки: -1001234567890:12 → -1001234567890.
	 */
	public static function base_id( string $id ): string {
		return false !== strpos( $id, ':' ) ? (string) strstr( $id, ':', true ) : $id;
	}

	/**
	 * Базовые ID всех настроенных чатов (для проверки, откуда пришёл ответ).
	 */
	public static function base_chat_ids(): array {
		return array_values( array_unique( array_map( array( __CLASS__, 'base_id' ), self::chat_ids() ) ) );
	}

	/* ------------------------------------------------------------------
	 * Защита: URL, IP, лимиты, блокировки
	 * ------------------------------------------------------------------ */

	/**
	 * Адрес принадлежит этому сайту: сравниваются схема, хост и порт, а не начало строки
	 * (иначе https://example.com.evil.test прошёл бы проверку для https://example.com).
	 */
	public static function same_site_url( string $url ): bool {
		$a = wp_parse_url( $url );
		$b = wp_parse_url( home_url() );
		if ( ! is_array( $a ) || ! is_array( $b ) || empty( $a['host'] ) || empty( $b['host'] ) || empty( $a['scheme'] ) || empty( $b['scheme'] ) ) {
			return false;
		}

		$scheme = strtolower( $a['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || $scheme !== strtolower( $b['scheme'] ) ) {
			return false;
		}
		$port = static function ( array $u ): int {
			return isset( $u['port'] ) ? (int) $u['port'] : ( 'https' === strtolower( $u['scheme'] ) ? 443 : 80 );
		};

		return strtolower( $a['host'] ) === strtolower( $b['host'] ) && $port( $a ) === $port( $b );
	}

	/**
	 * IP посетителя. За прокси (Cloudflare, nginx, балансировщик) заголовкам верим только тогда,
	 * когда запрос пришёл с доверенного адреса:
	 * add_filter( 'telegram_sa_trusted_proxies', fn() => array( '10.0.0.1' ) );
	 */
	public static function client_ip(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) filter_var( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ), FILTER_VALIDATE_IP ) : '';
		$proxy  = array_filter( array_map( 'strval', (array) apply_filters( 'telegram_sa_trusted_proxies', array() ) ) );

		if ( '' !== $remote && $proxy && in_array( $remote, $proxy, true ) ) {
			foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR' ) as $header ) {
				if ( empty( $_SERVER[ $header ] ) ) {
					continue;
				}
				$chain = explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) );
				// Идём справа налево: первый адрес, не принадлежащий нашим прокси, и есть посетитель.
				foreach ( array_reverse( $chain ) as $candidate ) {
					$candidate = (string) filter_var( trim( $candidate ), FILTER_VALIDATE_IP );
					if ( '' !== $candidate && ! in_array( $candidate, $proxy, true ) ) {
						return $candidate;
					}
				}
			}
		}

		return $remote;
	}

	/**
	 * Ключ для лимитов: IP, а если его определить нельзя — отпечаток браузера,
	 * чтобы посетители без IP не делили один общий лимит.
	 */
	public static function visitor_key(): string {
		$ip = self::client_ip();
		if ( '' !== $ip ) {
			return md5( $ip );
		}
		$ua   = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$lang = isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) : '';

		return 'x' . md5( $ua . '|' . $lang );
	}

	/**
	 * Фиксированное окно: не больше $limit обращений за $window секунд.
	 *
	 * @return bool true — обращение разрешено и учтено.
	 */
	public static function hit( string $key, int $limit, int $window ): bool {
		$now  = time();
		$data = get_transient( $key );
		if ( ! is_array( $data ) || ! isset( $data['n'], $data['t'] ) || $now - (int) $data['t'] >= $window ) {
			$data = array( 'n' => 0, 't' => $now );
		}
		if ( (int) $data['n'] >= $limit ) {
			return false;
		}
		$data['n']++;
		set_transient( $key, $data, max( 1, $window - ( $now - (int) $data['t'] ) ) );

		return true;
	}

	/**
	 * Простая блокировка через уникальную строку в wp_options (add_option атомарен).
	 */
	public static function lock( string $name, int $wait = 3 ): bool {
		$key      = 'tgsa_lock_' . $name;
		$deadline = microtime( true ) + $wait;
		do {
			if ( add_option( $key, time(), '', 'no' ) ) {
				return true;
			}
			// Блокировку, которую забыли снять (упавший запрос), через 15 секунд считаем свободной.
			wp_cache_delete( $key, 'options' );
			if ( time() - (int) get_option( $key ) > 15 ) {
				delete_option( $key );
				continue;
			}
			usleep( 50000 );
		} while ( microtime( true ) < $deadline );

		return false;
	}

	public static function unlock( string $name ): void {
		delete_option( 'tgsa_lock_' . $name );
	}

	/* ------------------------------------------------------------------
	 * Отправка в фоне (WP-Cron или Action Scheduler)
	 * ------------------------------------------------------------------ */

	/**
	 * Поставить сообщение в очередь, чтобы не задерживать ответ посетителю.
	 * Не вышло поставить — отправляем сразу. Отключить очередь: add_filter( 'telegram_sa_async', '__return_false' );
	 *
	 * @param string $text Текст в HTML-разметке Telegram.
	 * @param array  $ctx  Контекст, вернётся в действиях telegram_sa_delivered / telegram_sa_delivery_failed.
	 * @return bool true — принято в очередь или отправлено.
	 */
	public static function send_async( string $text, array $ctx = array() ): bool {
		if ( apply_filters( 'telegram_sa_async', true ) ) {
			// Отправка уходит сразу после ответа посетителю (хук shutdown), без WP-Cron.
			if ( ! self::$pending ) {
				add_action( 'shutdown', array( __CLASS__, 'flush_pending' ), 20 );
			}
			self::$pending[] = array( $text, $ctx );

			return true;
		}

		$ok = self::send( $text );
		do_action( $ok ? 'telegram_sa_delivered' : 'telegram_sa_delivery_failed', $ctx );

		return $ok;
	}

	/** @var array[] Сообщения, ожидающие отправки в конце запроса. */
	private static $pending = array();

	/**
	 * Конец запроса: отдаём ответ посетителю и только потом пишем в Telegram.
	 * Не получилось — повтор через очередь (до трёх попыток всего).
	 */
	public static function flush_pending(): void {
		if ( ! self::$pending ) {
			return;
		}
		$items         = self::$pending;
		self::$pending = array();

		ignore_user_abort( true );
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}

		foreach ( $items as $item ) {
			list( $text, $ctx ) = $item;
			if ( self::send( $text ) ) {
				do_action( 'telegram_sa_delivered', $ctx );
			} elseif ( ! self::enqueue( array( $text, $ctx + array( 'q' => wp_generate_uuid4() ), 1 ), 60 ) ) {
				do_action( 'telegram_sa_delivery_failed', $ctx );
			}
		}
	}

	private static function enqueue( array $args, int $delay ): bool {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			return (bool) as_schedule_single_action( time() + $delay, 'telegram_sa_deliver', $args, 'telegram-sa' );
		}

		return true === wp_schedule_single_event( time() + $delay, 'telegram_sa_deliver', $args );
	}

	/**
	 * Обработчик очереди: до трёх попыток с растущей паузой.
	 */
	public static function deliver( $text = '', $ctx = array(), $attempt = 0 ): void {
		$ctx     = is_array( $ctx ) ? $ctx : array();
		$attempt = (int) $attempt;

		if ( self::send( (string) $text ) ) {
			do_action( 'telegram_sa_delivered', $ctx );
			return;
		}
		if ( $attempt < 2 ) {
			self::enqueue( array( (string) $text, $ctx, $attempt + 1 ), 60 * ( $attempt + 1 ) );
			return;
		}
		do_action( 'telegram_sa_delivery_failed', $ctx );
	}

	public static function is_configured(): bool {
		return '' !== self::token() && array() !== self::chat_ids();
	}

	private static function token(): string {
		return trim( (string) telegram_sa_options()['token'] );
	}

	/**
	 * Отправить текст во все чаты из настроек.
	 *
	 * @param string $text Текст в HTML-разметке Telegram.
	 * @return bool true, если хотя бы один чат принял сообщение.
	 */
	public static function send( string $text ): bool {
		$text = (string) apply_filters( 'telegram_sa_message', $text );
		if ( '' === trim( $text ) ) {
			return false;
		}
		$signature = self::signature();
		if ( '' !== $signature ) {
			$text .= "\n\n" . $signature;
		}
		if ( ! self::is_configured() ) {
			self::log_error( __( 'Bot token or chat_id is not set.', 'telegram-sa' ) );
			return false;
		}

		$sent = false;
		foreach ( self::chat_ids() as $chat_id ) {
			$sent = self::send_to( $chat_id, $text ) || $sent;
		}

		return $sent;
	}

	/**
	 * Подпись в конце каждого сообщения: название сайта и его адрес.
	 * Убрать или изменить — фильтром telegram_sa_signature.
	 */
	public static function signature(): string {
		$name = trim( html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) );
		$url  = home_url( '/' );
		$line = '🌐 ' . ( '' !== $name ? '<b>' . self::esc( $name ) . '</b> — ' : '' ) . self::esc( $url );

		return (string) apply_filters( 'telegram_sa_signature', $line, $name, $url );
	}

	private static function send_to( string $chat_id, string $text ): bool {
		$body = array(
			'chat_id'                  => self::base_id( $chat_id ),
			'text'                     => $text,
			'parse_mode'               => 'HTML',
			'disable_web_page_preview' => true,
		);

		// Ветка группы с темами: -1001234567890:12.
		if ( preg_match( '/:(\d+)$/', $chat_id, $m ) ) {
			$body['message_thread_id'] = (int) $m[1];
		}

		// Обрезка могла бы разорвать HTML-тег, поэтому длинный текст уходит без разметки.
		if ( mb_strlen( $text ) > self::MAX_LENGTH ) {
			$body['text'] = self::plain( $text, self::MAX_LENGTH );
			unset( $body['parse_mode'] );
		}

		$result = self::request( 'sendMessage', $body );

		// Битая разметка: повторяем простым текстом, чтобы заявка не потерялась.
		if ( is_wp_error( $result ) && isset( $body['parse_mode'] ) && false !== stripos( $result->get_error_message(), 'parse' ) ) {
			$body['text'] = self::plain( $text, self::MAX_LENGTH );
			unset( $body['parse_mode'] );
			$result = self::request( 'sendMessage', $body );
		}

		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$http = is_array( $data ) && ! empty( $data['http'] ) ? ' [HTTP ' . (int) $data['http'] . ']' : '';
			self::log_error( sprintf( 'chat_id %s%s: %s', $chat_id, $http, $result->get_error_message() ) );
			return false;
		}

		return true;
	}

	/**
	 * Вызов метода Bot API.
	 *
	 * @return array|WP_Error Поле result из ответа Telegram.
	 */
	public static function request( string $method, array $body = array(), int $timeout = 10 ) {
		$token = self::token();
		if ( '' === $token ) {
			return new WP_Error( 'telegram_sa_token', __( 'Bot token is not set.', 'telegram-sa' ) );
		}

		$response = wp_remote_post(
			self::API_URL . $token . '/' . $method,
			array(
				'timeout' => max( 1, (int) apply_filters( 'telegram_sa_http_timeout', $timeout, $method ) ),
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'telegram_sa_http', sprintf( /* translators: %s: HTTP status code */ __( 'Telegram returned an invalid response (HTTP %s).', 'telegram-sa' ), $code ), array( 'http' => $code ) );
		}
		if ( empty( $data['ok'] ) ) {
			return new WP_Error( 'telegram_sa_api', isset( $data['description'] ) ? (string) $data['description'] : __( 'Unknown Telegram error.', 'telegram-sa' ), array( 'http' => $code ) );
		}

		return isset( $data['result'] ) && is_array( $data['result'] ) ? $data['result'] : array();
	}

	private static function plain( string $html, int $limit ): string {
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );

		return mb_strlen( $text ) > $limit ? mb_substr( $text, 0, $limit - 1 ) . '…' : $text;
	}

	private static function log_error( string $message ): void {
		update_option(
			self::ERROR_OPTION,
			array(
				'time'    => time(),
				'message' => $message,
			),
			false
		);
	}
}
