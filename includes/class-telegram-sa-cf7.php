<?php
/**
 * Заявки Contact Form 7 → Telegram.
 *
 * @package Telegram_SA
 */

defined( 'ABSPATH' ) || exit;

final class Telegram_SA_Cf7 {

	/** Типы полей, которые не попадают в сообщение. */
	const SKIP_TYPES = array( 'submit', 'honeypot', 'acceptance', 'quiz', 'captchac', 'captchar', 'recaptcha', 'response' );

	/** Подписи по умолчанию для стандартных имён полей (переводятся в labels()). */
	private static function labels(): array {
		$phone = __( 'Phone', 'telegram-sa' );

		return array(
			'your-name'    => __( 'Name', 'telegram-sa' ),
			'your-email'   => __( 'Email', 'telegram-sa' ),
			'your-phone'   => $phone,
			'your-tel'     => $phone,
			'tel'          => $phone,
			'phone'        => $phone,
			'your-subject' => __( 'Subject', 'telegram-sa' ),
			'your-message' => __( 'Message', 'telegram-sa' ),
		);
	}

	public static function init(): void {
		// До отправки письма: заявка уйдёт в Telegram, даже если почта на сервере не работает.
		add_action( 'wpcf7_before_send_mail', array( __CLASS__, 'on_submit' ), 10, 3 );
	}

	/**
	 * @param WPCF7_ContactForm $form       Форма.
	 * @param bool              $abort      Отмена отправки (не меняем).
	 * @param WPCF7_Submission  $submission Отправка.
	 */
	public static function on_submit( $form, &$abort = false, $submission = null ): void {
		$o = telegram_sa_options();
		if ( empty( $o['cf7_enabled'] ) || $abort ) {
			return;
		}
		if ( $o['cf7_forms'] && ! in_array( (int) $form->id(), $o['cf7_forms'], true ) ) {
			return;
		}

		$submission = $submission ? $submission : WPCF7_Submission::get_instance();
		if ( ! $submission ) {
			return;
		}

		$text = Telegram_SA_I18n::manager(
			static function () use ( $form, $submission ): string {
				return self::build_message( $form, $submission );
			}
		);
		$text = (string) apply_filters( 'telegram_sa_cf7_message', $text, $form, $submission );

		if ( '' === trim( $text ) ) {
			return;
		}

		// В фоне: CF7 не ждёт Telegram, посетитель получает ответ сразу.
		Telegram_SA_Api::send_async( $text, array( 'source' => 'cf7' ) );
	}

	private static function build_message( $form, $submission ): string {
		$posted = $submission->get_posted_data();
		$markup = (string) $form->prop( 'form' );
		$files  = $submission->uploaded_files();
		$lines  = array();

		foreach ( $form->scan_form_tags() as $tag ) {
			if ( '' === $tag->name || '_' === $tag->name[0] || in_array( $tag->basetype, self::SKIP_TYPES, true ) ) {
				continue;
			}

			if ( 'file' === $tag->basetype ) {
				$names = empty( $files[ $tag->name ] ) ? array() : array_map( 'wp_basename', (array) $files[ $tag->name ] );
				$value = $names ? implode( ', ', $names ) . ' ' . __( '(attached to the email)', 'telegram-sa' ) : '';
			} else {
				$value = $posted[ $tag->name ] ?? '';
				$value = is_array( $value ) ? implode( ', ', array_filter( array_map( 'strval', $value ), 'strlen' ) ) : (string) $value;
			}

			$value = trim( $value );
			if ( '' === $value ) {
				continue;
			}
			if ( mb_strlen( $value ) > 2000 ) {
				$value = mb_substr( $value, 0, 2000 ) . '…';
			}

			$label = self::label( $tag, $markup );
			$value = Telegram_SA_Api::esc( $value );
			// Многострочный текст — с новой строки под подписью.
			$lines[] = false !== strpos( $value, "\n" ) || 'textarea' === $tag->basetype
				? '<b>' . Telegram_SA_Api::esc( $label ) . ':</b>' . "\n" . $value
				: '<b>' . Telegram_SA_Api::esc( $label ) . ':</b> ' . $value;
		}

		if ( ! $lines ) {
			return '';
		}

		/* translators: %s: form title */
		$head = '📩 <b>' . Telegram_SA_Api::esc( sprintf( __( 'New request: %s', 'telegram-sa' ), $form->title() ) ) . '</b>';
		$meta = array();
		$url  = (string) $submission->get_meta( 'url' );
		if ( $url ) {
			$meta[] = '🔗 ' . Telegram_SA_Api::esc( $url );
		}
		$time   = (int) $submission->get_meta( 'timestamp' );
		$meta[] = '🕒 ' . wp_date( 'd.m.Y H:i', $time ? $time : time() );

		return $head . "\n\n" . implode( "\n", $lines ) . "\n\n" . implode( "\n", $meta );
	}

	/**
	 * Подпись поля: текст из <label> вокруг тега → placeholder → стандартное имя → имя поля.
	 */
	private static function label( $tag, string $markup ): string {
		$pattern = '/<label[^>]*>([^<\[]*)\[' . preg_quote( $tag->type, '/' ) . '\s+' . preg_quote( $tag->name, '/' ) . '[\s\]]/u';
		if ( preg_match( $pattern, $markup, $m ) ) {
			$label = trim( preg_replace( '/\s*\([^)]*\)\s*$/u', '', wp_strip_all_tags( $m[1] ) ) );
			if ( '' !== $label ) {
				return $label;
			}
		}

		if ( ( $tag->has_option( 'placeholder' ) || $tag->has_option( 'watermark' ) ) && ! empty( $tag->values[0] ) ) {
			return (string) $tag->values[0];
		}

		$labels = self::labels();

		return $labels[ $tag->name ] ?? $tag->name;
	}
}
