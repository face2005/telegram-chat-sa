<?php
/**
 * Удаление настроек при удалении плагина.
 *
 * @package Telegram_SA
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'telegram_sa_options' );
delete_option( 'telegram_sa_last_error' );
delete_option( 'telegram_sa_webhook_secret' );
delete_option( 'telegram_sa_seen_chats' );
