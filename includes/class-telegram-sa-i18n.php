<?php
/**
 * Переводы: загрузка .mo, язык запроса посетителя, язык сообщений менеджеру, строки для WPML.
 *
 * @package Telegram_SA
 */

defined( 'ABSPATH' ) || exit;

final class Telegram_SA_I18n {

	const DOMAIN       = 'telegram-sa';
	const WPML_CONTEXT = 'Telegram Chat SA';

	/** Тексты чата, которые админ вводит вручную и переводит через WPML → String Translation. */
	const WPML_KEYS = array( 'chat_title', 'chat_subtitle', 'chat_welcome', 'chat_label' );

	public static function init(): void {
		// Приоритет выше WPML, который выставляет язык админки/сайта на init.
		add_action( 'init', array( __CLASS__, 'load' ), 20 );
		// Polylang узнаёт о строках только из регистрации на каждой загрузке админки.
		add_action( 'admin_init', array( __CLASS__, 'register_current' ) );
		// Смена языка на лету (язык пользователя в админке, switch_to_locale).
		add_action( 'change_locale', array( __CLASS__, 'load' ) );
	}

	public static function load(): void {
		load_plugin_textdomain( self::DOMAIN, false, dirname( plugin_basename( TELEGRAM_SA_FILE ) ) . '/languages' );
	}

	/**
	 * Какой плагин мультиязычности активен: wpml, polylang, other (переводит страницу сам) или пустая строка.
	 */
	public static function multilingual(): string {
		if ( defined( 'ICL_SITEPRESS_VERSION' ) || has_filter( 'wpml_translate_single_string' ) ) {
			return 'wpml';
		}
		if ( function_exists( 'pll_register_string' ) ) {
			return 'polylang';
		}
		if ( class_exists( 'TRP_Translate_Press' ) || function_exists( 'weglot_get_current_language' ) ) {
			return 'other';
		}

		return '';
	}

	/**
	 * Передать введённые вручную тексты чата в WPML String Translation и Polylang.
	 */
	public static function register_strings( array $options ): void {
		foreach ( self::WPML_KEYS as $key ) {
			if ( isset( $options[ $key ] ) && '' !== $options[ $key ] ) {
				do_action( 'wpml_register_single_string', self::WPML_CONTEXT, $key, $options[ $key ] );
				if ( function_exists( 'pll_register_string' ) ) {
					pll_register_string( $key, $options[ $key ], self::WPML_CONTEXT );
				}
			}
		}
	}

	public static function register_current(): void {
		$saved = get_option( TELEGRAM_SA_OPTION, array() );
		if ( is_array( $saved ) && function_exists( 'pll_register_string' ) ) {
			self::register_strings( $saved );
		}
	}

	/**
	 * Перевод введённого вручную текста на язык текущей страницы (WPML или Polylang).
	 */
	public static function translate( string $value, string $key ): string {
		$value = (string) apply_filters( 'wpml_translate_single_string', $value, self::WPML_CONTEXT, $key );
		if ( function_exists( 'pll__' ) ) {
			$value = (string) pll__( $value );
		}

		return $value;
	}

	/**
	 * Язык страницы, с которой пришёл запрос (REST / admin-ajax не знают язык WPML сами).
	 */
	public static function adopt_request_locale( $raw ): void {
		$locale = is_string( $raw ) ? trim( $raw ) : '';
		if ( preg_match( '/^[a-z]{2,3}(_[A-Za-z]{2,4})?$/', $locale ) && determine_locale() !== $locale ) {
			switch_to_locale( $locale );
		}
	}

	/**
	 * Язык сообщений в Telegram: язык сайта по умолчанию, а не язык посетителя.
	 */
	public static function manager_locale(): string {
		$locale = '';

		// Мультиязычные плагины хранят язык по умолчанию у себя, а не в WPLANG.
		if ( function_exists( 'pll_default_language' ) ) {
			$locale = (string) pll_default_language( 'locale' );
		}
		if ( '' === $locale && has_filter( 'wpml_default_language' ) ) {
			$default = (string) apply_filters( 'wpml_default_language', null );
			$langs   = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
			if ( '' !== $default && is_array( $langs ) && ! empty( $langs[ $default ]['default_locale'] ) ) {
				$locale = (string) $langs[ $default ]['default_locale'];
			}
		}

		// Язык сайта из «Настройки → Общие»; пусто означает en_US (так решает и сам WordPress).
		if ( '' === $locale ) {
			$locale = (string) get_option( 'WPLANG' );
		}
		if ( '' === $locale && is_multisite() ) {
			$locale = (string) get_site_option( 'WPLANG' );
		}
		if ( '' === $locale && defined( 'WPLANG' ) ) {
			$locale = (string) WPLANG;
		}

		return (string) apply_filters( 'telegram_sa_manager_locale', '' !== $locale ? $locale : 'en_US' );
	}

	/**
	 * Выполнить сборку сообщения для менеджера на его языке.
	 *
	 * @param callable $callback Возвращает строку.
	 */
	public static function manager( callable $callback ): string {
		$switched = switch_to_locale( self::manager_locale() );
		try {
			return (string) $callback();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}
}
