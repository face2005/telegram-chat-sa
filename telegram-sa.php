<?php
/**
 * Plugin Name:       Telegram Chat SA
 * Plugin URI:        https://shapoval.agency
 * Description:       Online chat with Telegram on your site, plus Contact Form 7 requests, new WooCommerce orders and the [telegram_sa_form] form.
 * Version:           1.10.8
 * Author:            Shapoval Agency
 * Author URI:        https://shapoval.agency
 * Requires PHP:      7.4
 * Requires at least: 6.0
 * License:           GPL-2.0+
 * Text Domain:       telegram-sa
 * Domain Path:       /languages
 *
 * @package Telegram_SA
 */

defined( 'ABSPATH' ) || exit;

define( 'TELEGRAM_SA_VERSION', '1.10.8' );
define( 'TELEGRAM_SA_FILE', __FILE__ );
define( 'TELEGRAM_SA_DIR', plugin_dir_path( __FILE__ ) );
define( 'TELEGRAM_SA_URL', plugin_dir_url( __FILE__ ) );
define( 'TELEGRAM_SA_OPTION', 'telegram_sa_options' );

require_once TELEGRAM_SA_DIR . 'includes/class-telegram-sa-i18n.php';
require_once TELEGRAM_SA_DIR . 'includes/class-telegram-sa-api.php';
require_once TELEGRAM_SA_DIR . 'includes/class-telegram-sa-settings.php';
require_once TELEGRAM_SA_DIR . 'includes/class-telegram-sa-cf7.php';
require_once TELEGRAM_SA_DIR . 'includes/class-telegram-sa-woo.php';
require_once TELEGRAM_SA_DIR . 'includes/class-telegram-sa-mail.php';
require_once TELEGRAM_SA_DIR . 'includes/class-telegram-sa-form.php';
require_once TELEGRAM_SA_DIR . 'includes/class-telegram-sa-chat.php';

/**
 * Значения по умолчанию. Тексты чата переводятся на язык текущего запроса.
 */
function telegram_sa_defaults(): array {
	return array(
		'token'         => '',
		'chat_ids'      => '',
		'cf7_enabled'   => 1,
		'cf7_forms'     => array(),
		'woo_enabled'   => 1,
		'mail_mode'     => 'off', // off — не пересылать, match — письма на выбранные адреса, any — все письма сайта.
		'mail_to'       => '',
		'chat_enabled'  => 0,
		'chat_title'    => __( 'Online consultant', 'telegram-sa' ),
		'chat_subtitle' => __( 'We usually reply within a few minutes', 'telegram-sa' ),
		'chat_welcome'  => __( 'Welcome! Write your question — a manager will reply right here in this window.', 'telegram-sa' ),
		'chat_link'     => '',
		'chat_emoji'    => 1, // Кнопка эмодзи в поле сообщения.
		'chat_voice'    => 0, // Голосовой ввод: кнопка микрофона в поле сообщения.
		'chat_button'   => 'text', // text — иконка и текст, icon — только иконка, none — без кнопки.
		'chat_trigger'  => '', // CSS-селекторы через запятую: клик по такому элементу открывает чат.
		'chat_label'    => __( 'Telegram chat', 'telegram-sa' ),
		// Цвета окна чата: пусто — стандартная палитра.
		'chat_color_bg'     => '',
		'chat_color_text'   => '',
		'chat_color_accent' => '',
	);
}

/**
 * Настройки плагина с подставленными значениями по умолчанию.
 * На сайте введённые вручную тексты чата отдаются в переводе WPML (String Translation).
 */
function telegram_sa_options(): array {
	$saved   = get_option( TELEGRAM_SA_OPTION, array() );
	$saved   = is_array( $saved ) ? $saved : array();
	$options = wp_parse_args( $saved, telegram_sa_defaults() );

	// Пустой заголовок окна и пустой текст кнопки не имеют смысла: возвращаем стандартные.
	foreach ( array( 'chat_title', 'chat_label' ) as $key ) {
		if ( '' === trim( (string) $options[ $key ] ) ) {
			$options[ $key ] = telegram_sa_defaults()[ $key ];
		}
	}

	if ( ! is_admin() ) {
		foreach ( Telegram_SA_I18n::WPML_KEYS as $key ) {
			if ( isset( $saved[ $key ] ) && '' !== $saved[ $key ] ) {
				$options[ $key ] = Telegram_SA_I18n::translate( (string) $saved[ $key ], $key );
			}
		}
	}

	return $options;
}

/**
 * Отправить сообщение в Telegram из темы или другого плагина.
 *
 * @param string $text Текст в HTML-разметке Telegram (b, i, u, a, code). Значения экранируйте через Telegram_SA_Api::esc().
 * @return bool true, если сообщение ушло хотя бы в один чат.
 */
function telegram_sa_send( string $text ): bool {
	return Telegram_SA_Api::send( $text );
}
add_action( 'telegram_sa_send', 'telegram_sa_send' );

// Фоновая отправка (CF7, заказы): WP-Cron или Action Scheduler.
add_action( 'telegram_sa_deliver', array( 'Telegram_SA_Api', 'deliver' ), 10, 3 );

/**
 * Показан ли онлайн-чат на текущей странице.
 * Любой элемент с атрибутом data-tgsa-chat-open открывает окно чата.
 */
function telegram_sa_chat_enabled(): bool {
	return Telegram_SA_Chat::visible();
}

add_action(
	'plugins_loaded',
	static function () {
		Telegram_SA_I18n::init();
		Telegram_SA_Settings::init();
		Telegram_SA_Cf7::init();
		Telegram_SA_Woo::init();
		Telegram_SA_Mail::init();
		Telegram_SA_Form::init();
		Telegram_SA_Chat::init();
	}
);

// При отключении плагина снимаем вебхук, чтобы Telegram не стучался в пустоту.
register_deactivation_hook(
	__FILE__,
	static function () {
		if ( '' !== trim( (string) telegram_sa_options()['token'] ) ) {
			Telegram_SA_Api::request( 'deleteWebhook' );
		}
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	static function ( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=telegram-sa' ) ) . '">' . esc_html__( 'Settings', 'telegram-sa' ) . '</a>' );
		return $links;
	}
);
