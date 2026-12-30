<?php
/**
 * Удаление настроек при удалении плагина.
 *
 * @package Telegram_SA
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Удаляет данные плагина на текущем сайте.
 */
function telegram_sa_uninstall_site(): void {
	global $wpdb;

	foreach ( array( 'telegram_sa_options', 'telegram_sa_last_error', 'telegram_sa_last_hook', 'telegram_sa_webhook_secret', 'telegram_sa_seen_chats' ) as $option ) {
		delete_option( $option );
	}

	// Переписки, лимиты, кэш статуса, блокировки (tgsa_*) и уведомления настроек (telegram_sa_notice_*).
	$prefixes = array( 'tgsa_', '_transient_tgsa_', '_transient_timeout_tgsa_', '_transient_telegram_sa_notice_', '_transient_timeout_telegram_sa_notice_' );
	foreach ( $prefixes as $prefix ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	// Отложенные отправки, если плагин удалили, пока они ждали в очереди.
	wp_clear_scheduled_hook( 'telegram_sa_deliver' );
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
		switch_to_blog( (int) $site_id );
		telegram_sa_uninstall_site();
		restore_current_blog();
	}
} else {
	telegram_sa_uninstall_site();
}
