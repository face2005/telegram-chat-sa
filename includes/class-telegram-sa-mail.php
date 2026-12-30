<?php
/**
 * Письма сайта → Telegram: заявки из любых плагинов форм, которые отправляют их по почте.
 *
 * Перехватывается wp_mail(): форме не нужна отдельная интеграция. Пересылаются письма,
 * отправленные на выбранные адреса, либо все письма сайта.
 *
 * @package Telegram_SA
 */

defined( 'ABSPATH' ) || exit;

final class Telegram_SA_Mail {

	const BODY_LIMIT = 3000;

	/** @var string[] Хэши уже пересланных писем в этом запросе (одно письмо может уйти нескольким получателям). */
	private static $done = array();

	public static function init(): void {
		// Фильтр срабатывает до отправки: заявка придёт в Telegram, даже если почта на сервере не работает.
		add_filter( 'wp_mail', array( __CLASS__, 'on_mail' ), 99 );
	}

	/**
	 * @param array $atts Аргументы wp_mail(): to, subject, message, headers, attachments.
	 * @return array Без изменений.
	 */
	public static function on_mail( $atts ) {
		if ( ! is_array( $atts ) ) {
			return $atts;
		}

		try {
			self::forward( $atts );
		} catch ( \Throwable $e ) {
			// Пересылка не должна ломать отправку самого письма.
			unset( $e );
		}

		return $atts;
	}

	/**
	 * Режим пересылки: off, match (только выбранные адреса), any (все письма).
	 */
	public static function mode(): string {
		$mode = (string) telegram_sa_options()['mail_mode'];

		return in_array( $mode, array( 'match', 'any' ), true ) ? $mode : 'off';
	}

	/**
	 * Адреса и маски из настроек: name@example.com или *@example.com.
	 */
	public static function patterns(): array {
		$raw = (string) telegram_sa_options()['mail_to'];

		return array_values( array_unique( array_filter( array_map( 'strtolower', preg_split( '/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY ) ) ) ) );
	}

	/**
	 * Допустимая запись списка адресов: почта или маска домена.
	 */
	public static function is_pattern( string $value ): bool {
		return (bool) preg_match( '/^(\*?@[a-z0-9.-]+\.[a-z]{2,}|[^@\s*]+@[a-z0-9.-]+\.[a-z]{2,})$/i', $value );
	}

	private static function forward( array $atts ): void {
		$mode = self::mode();
		if ( 'off' === $mode || ! Telegram_SA_Api::is_configured() ) {
			return;
		}

		$to      = self::addresses( $atts['to'] ?? array() );
		$subject = trim( wp_strip_all_tags( (string) ( $atts['subject'] ?? '' ) ) );
		$message = (string) ( $atts['message'] ?? '' );
		$headers = is_array( $atts['headers'] ?? null ) ? implode( "\n", array_map( 'strval', $atts['headers'] ) ) : (string) ( $atts['headers'] ?? '' );

		if ( ! $to || self::skip( $mode, $to, $subject, $message ) ) {
			return;
		}

		$hash = md5( $subject . '|' . $message );
		if ( isset( self::$done[ $hash ] ) ) {
			return;
		}
		self::$done[ $hash ] = true;

		$files = array_filter( (array) ( $atts['attachments'] ?? array() ) );
		$text  = Telegram_SA_I18n::manager(
			static function () use ( $to, $subject, $message, $headers, $files ): string {
				return self::build_message( $to, $subject, $message, $headers, count( $files ) );
			}
		);
		$text  = (string) apply_filters( 'telegram_sa_mail_message', $text, $atts );

		if ( '' !== trim( $text ) ) {
			Telegram_SA_Api::send_async( $text, array( 'source' => 'mail' ) );
		}
	}

	/**
	 * Нужно ли пропустить письмо.
	 */
	private static function skip( string $mode, array $to, string $subject, string $message ): bool {
		$o = telegram_sa_options();

		if ( 'match' === $mode && ! self::matches( $to ) ) {
			return true;
		}

		// Письма со ссылками для входа и сброса пароля в чат никогда не уходят.
		if ( preg_match( '/wp-login\.php\?[^\s"\'<>]*\b(action=(rp|resetpass|confirmaction)|key=)/i', $message ) ) {
			return true;
		}

		// Заявки CF7 и заказы Woo уже отправляет их собственная интеграция: не дублируем.
		if ( ! empty( $o['cf7_enabled'] ) && class_exists( 'WPCF7_Submission' ) && WPCF7_Submission::get_instance() ) {
			return true;
		}
		if ( ! empty( $o['woo_enabled'] ) && class_exists( 'WC_Email' ) && self::from_woocommerce() ) {
			return true;
		}

		return (bool) apply_filters( 'telegram_sa_mail_skip', false, $to, $subject, $message );
	}

	private static function from_woocommerce(): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 15 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
			if ( isset( $frame['class'] ) && 'WC_Email' === $frame['class'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Совпадает ли хотя бы один получатель с адресом или маской из настроек.
	 */
	private static function matches( array $to ): bool {
		foreach ( self::patterns() as $pattern ) {
			foreach ( $to as $address ) {
				if ( $address === $pattern ) {
					return true;
				}
				// *@example.com и @example.com — любой адрес домена.
				if ( 0 === strpos( $pattern, '*@' ) || 0 === strpos( $pattern, '@' ) ) {
					$domain = '@' . ltrim( $pattern, '*@' );
					if ( substr( $address, -strlen( $domain ) ) === $domain ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Адреса получателей в нижнем регистре: «Имя <a@b.c>, d@e.f» → a@b.c, d@e.f.
	 */
	private static function addresses( $to ): array {
		$list = is_array( $to ) ? $to : explode( ',', (string) $to );
		$out  = array();
		foreach ( $list as $item ) {
			$item = trim( (string) $item );
			if ( preg_match( '/<([^>]+)>/', $item, $m ) ) {
				$item = $m[1];
			}
			$item = strtolower( trim( $item ) );
			if ( is_email( $item ) ) {
				$out[] = $item;
			}
		}

		return array_values( array_unique( $out ) );
	}

	private static function build_message( array $to, string $subject, string $message, string $headers, int $files ): string {
		$e     = array( 'Telegram_SA_Api', 'esc' );
		$lines = array(
			'📧 <b>' . $e( '' !== $subject ? mb_substr( $subject, 0, 200 ) : __( 'Message from the site', 'telegram-sa' ) ) . '</b>',
			'',
		);

		$reply = '';
		if ( preg_match( '/^reply-to:\s*(.+)$/im', $headers, $m ) ) {
			$reply = trim( $m[1] );
		}
		if ( '' !== $reply ) {
			$lines[] = '<b>' . $e( __( 'Reply to', 'telegram-sa' ) ) . ':</b> ' . $e( $reply );
		}
		$lines[] = '<b>' . $e( __( 'To', 'telegram-sa' ) ) . ':</b> ' . $e( implode( ', ', $to ) );

		$body = self::plain( $message, preg_match( '/content-type:\s*text\/html/i', $headers ) || $message !== wp_strip_all_tags( $message ) );
		if ( '' !== $body ) {
			$lines[] = '';
			$lines[] = $e( $body );
		}
		if ( $files > 0 ) {
			/* translators: %d: number of attachments */
			$lines[] = '📎 ' . $e( sprintf( __( 'Attachments: %d (in the email)', 'telegram-sa' ), $files ) );
		}
		$lines[] = '';
		$lines[] = '🕒 ' . wp_date( 'd.m.Y H:i' );

		return implode( "\n", $lines );
	}

	/**
	 * Тело письма простым текстом: HTML превращается в строки, лишние пустые строки убираются.
	 */
	private static function plain( string $message, bool $html ): string {
		if ( $html ) {
			$message = preg_replace( '#<(style|script)\b[^>]*>.*?</\1>#is', '', $message );
			$message = preg_replace( '#<br\s*/?>|</(p|div|tr|li|h[1-6])>#i', "\n", (string) $message );
			$message = preg_replace( '#</t[dh]>#i', ' ', (string) $message );
			$message = wp_strip_all_tags( (string) $message );
		}
		$message = html_entity_decode( $message, ENT_QUOTES, 'UTF-8' );
		$message = preg_replace( "/[ \t]+/", ' ', $message );
		$message = trim( (string) preg_replace( "/\s*\n\s*(\n\s*)+/", "\n\n", (string) $message ) );

		return mb_strlen( $message ) > self::BODY_LIMIT ? mb_substr( $message, 0, self::BODY_LIMIT ) . '…' : $message;
	}
}
