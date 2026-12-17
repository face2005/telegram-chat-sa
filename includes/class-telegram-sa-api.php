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
			self::log_error( sprintf( 'chat_id %s: %s', $chat_id, $result->get_error_message() ) );
			return false;
		}

		return true;
	}

	/**
	 * Вызов метода Bot API.
	 *
	 * @return array|WP_Error Поле result из ответа Telegram.
	 */
	public static function request( string $method, array $body = array() ) {
		$token = self::token();
		if ( '' === $token ) {
			return new WP_Error( 'telegram_sa_token', __( 'Bot token is not set.', 'telegram-sa' ) );
		}

		$response = wp_remote_post(
			self::API_URL . $token . '/' . $method,
			array(
				'timeout' => 10,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'telegram_sa_http', sprintf( /* translators: %s: HTTP status code */ __( 'Telegram returned an invalid response (HTTP %s).', 'telegram-sa' ), wp_remote_retrieve_response_code( $response ) ) );
		}
		if ( empty( $data['ok'] ) ) {
			return new WP_Error( 'telegram_sa_api', isset( $data['description'] ) ? (string) $data['description'] : __( 'Unknown Telegram error.', 'telegram-sa' ) );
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
