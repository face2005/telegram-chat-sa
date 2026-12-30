<?php
/**
 * Шорткод [telegram_sa_form]: имя, телефон, сообщение → Telegram (AJAX).
 *
 * @package Telegram_SA
 */

defined( 'ABSPATH' ) || exit;

final class Telegram_SA_Form {

	const ACTION   = 'telegram_sa_form';
	const COOLDOWN = 30; // Секунд между отправками с одного IP.

	public static function init(): void {
		add_shortcode( 'telegram_sa_form', array( __CLASS__, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	public static function register_assets(): void {
		wp_register_style( 'telegram-sa-form', TELEGRAM_SA_URL . 'assets/css/form.css', array(), TELEGRAM_SA_VERSION );
		wp_register_script( 'telegram-sa-form', TELEGRAM_SA_URL . 'assets/js/form.js', array(), TELEGRAM_SA_VERSION, true );
		wp_localize_script(
			'telegram-sa-form',
			'telegramSaForm',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::ACTION,
				'error'   => __( 'Could not send. Please try again or call us.', 'telegram-sa' ),
				'locale'  => determine_locale(),
			)
		);
	}

	public static function shortcode( $atts ): string {
		$atts = shortcode_atts(
			array(
				'title'   => '',
				'button'  => __( 'Send', 'telegram-sa' ),
				'success' => __( 'Thank you! We will contact you shortly.', 'telegram-sa' ),
				'subject' => '',
			),
			$atts,
			'telegram_sa_form'
		);

		wp_enqueue_style( 'telegram-sa-form' );
		wp_enqueue_script( 'telegram-sa-form' );

		$uid = wp_unique_id( 'tgsa-tg-' );

		ob_start();
		?>
		<form class="tgsa-tg-form" method="post" novalidate data-success="<?php echo esc_attr( $atts['success'] ); ?>">
			<?php if ( '' !== $atts['title'] ) : ?>
				<p class="tgsa-tg-form__title"><?php echo esc_html( $atts['title'] ); ?></p>
			<?php endif; ?>

			<div class="tgsa-tg-form__field">
				<label class="tgsa-tg-form__label" for="<?php echo esc_attr( $uid ); ?>-name"><?php esc_html_e( 'Name', 'telegram-sa' ); ?></label>
				<input class="tgsa-tg-form__input" id="<?php echo esc_attr( $uid ); ?>-name" type="text" name="name" autocomplete="name" maxlength="100" required>
			</div>

			<div class="tgsa-tg-form__field">
				<label class="tgsa-tg-form__label" for="<?php echo esc_attr( $uid ); ?>-phone"><?php esc_html_e( 'Phone', 'telegram-sa' ); ?></label>
				<input class="tgsa-tg-form__input" id="<?php echo esc_attr( $uid ); ?>-phone" type="tel" name="phone" autocomplete="tel" inputmode="tel" maxlength="30" placeholder="+380" required>
			</div>

			<div class="tgsa-tg-form__field">
				<label class="tgsa-tg-form__label" for="<?php echo esc_attr( $uid ); ?>-message"><?php esc_html_e( 'Message', 'telegram-sa' ); ?></label>
				<textarea class="tgsa-tg-form__input tgsa-tg-form__textarea" id="<?php echo esc_attr( $uid ); ?>-message" name="message" rows="4" maxlength="2000"></textarea>
			</div>

			<?php // Ловушка для ботов: поле скрыто от людей. ?>
			<div class="tgsa-tg-form__hp" aria-hidden="true">
				<label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
			</div>

			<input type="hidden" name="subject" value="<?php echo esc_attr( $atts['subject'] ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_url( self::current_url() ); ?>">
			<input type="hidden" name="locale" value="<?php echo esc_attr( determine_locale() ); ?>">
			<input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce( self::ACTION ) ); ?>">

			<button class="tgsa-tg-form__submit" type="submit"><?php echo esc_html( $atts['button'] ); ?></button>
			<p class="tgsa-tg-form__status" role="status" aria-live="polite"></p>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	public static function handle(): void {
		// admin-ajax не знает язык страницы WPML: берём его из формы.
		Telegram_SA_I18n::adopt_request_locale( wp_unslash( $_POST['locale'] ?? '' ) );

		if ( ! check_ajax_referer( self::ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'The page has expired. Reload it and try again.', 'telegram-sa' ) ), 403 );
		}

		// Бот заполнил скрытое поле: делаем вид, что всё отправлено.
		if ( ! empty( $_POST['website'] ) ) {
			wp_send_json_success();
		}

		// Длину режем до очистки, не полагаясь на maxlength в HTML.
		$field   = static function ( string $key, int $max ): string {
			return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? mb_substr( (string) wp_unslash( $_POST[ $key ] ), 0, $max ) : '';
		};
		$name    = sanitize_text_field( $field( 'name', 100 ) );
		$phone   = sanitize_text_field( $field( 'phone', 30 ) );
		$message = sanitize_textarea_field( $field( 'message', 2000 ) );
		$subject = sanitize_text_field( $field( 'subject', 100 ) );
		$page    = esc_url_raw( $field( 'page', 500 ) );
		if ( ! Telegram_SA_Api::same_site_url( $page ) ) {
			$page = '';
		}

		$errors = array();
		if ( '' === $name ) {
			$errors['name'] = __( 'Please enter your name.', 'telegram-sa' );
		}
		if ( strlen( preg_replace( '/\D+/', '', $phone ) ) < 9 ) {
			$errors['phone'] = __( 'Please enter a valid phone number.', 'telegram-sa' );
		}
		if ( $errors ) {
			wp_send_json_error( array( 'message' => __( 'Please check the form fields.', 'telegram-sa' ), 'fields' => $errors ), 422 );
		}

		$ip_key = 'tgsa_rate_' . Telegram_SA_Api::visitor_key();
		if ( get_transient( $ip_key ) || ! Telegram_SA_Api::hit( 'tgsa_rate_h_' . Telegram_SA_Api::visitor_key(), 20, HOUR_IN_SECONDS ) ) {
			wp_send_json_error( array( 'message' => __( 'You have already sent a message. Please wait a little.', 'telegram-sa' ) ), 429 );
		}

		$text = Telegram_SA_I18n::manager(
			static function () use ( $name, $phone, $message, $subject, $page ): string {
				$e     = array( 'Telegram_SA_Api', 'esc' );
				$lines = array(
					'💬 <b>' . $e( $subject ? mb_substr( $subject, 0, 100 ) : __( 'Message from the site', 'telegram-sa' ) ) . '</b>',
					'',
					'<b>' . $e( __( 'Name', 'telegram-sa' ) ) . ':</b> ' . $e( mb_substr( $name, 0, 100 ) ),
					'<b>' . $e( __( 'Phone', 'telegram-sa' ) ) . ':</b> ' . $e( mb_substr( $phone, 0, 30 ) ),
				);
				if ( '' !== $message ) {
					$lines[] = '<b>' . $e( __( 'Message', 'telegram-sa' ) ) . ':</b>' . "\n" . $e( mb_substr( $message, 0, 2000 ) );
				}
				$lines[] = '';
				if ( $page ) {
					$lines[] = '🔗 ' . $e( $page );
				}
				$lines[] = '🕒 ' . wp_date( 'd.m.Y H:i' );

				return implode( "\n", $lines );
			}
		);
		$text = (string) apply_filters( 'telegram_sa_form_message', $text, compact( 'name', 'phone', 'message', 'subject', 'page' ) );

		if ( ! Telegram_SA_Api::send( $text ) ) {
			wp_send_json_error( array( 'message' => __( 'Could not send. Please try again or call us.', 'telegram-sa' ) ), 500 );
		}

		set_transient( $ip_key, 1, self::COOLDOWN );
		wp_send_json_success();
	}

	private static function current_url(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';

		return home_url( $uri );
	}
}
