<?php
/**
 * Новые заказы WooCommerce → Telegram.
 *
 * @package Telegram_SA
 */

defined( 'ABSPATH' ) || exit;

final class Telegram_SA_Woo {

	const SENT_META = '_telegram_sa_sent';

	public static function init(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		// Классический чекаут и блочный (Store API).
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_order_id' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_order' ), 20, 1 );
	}

	public static function on_order_id( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			self::on_order( $order );
		}
	}

	/**
	 * @param WC_Order $order Заказ.
	 */
	public static function on_order( $order ): void {
		if ( empty( telegram_sa_options()['woo_enabled'] ) || ! $order instanceof WC_Order ) {
			return;
		}
		if ( $order->get_meta( self::SENT_META ) ) {
			return;
		}

		$text = Telegram_SA_I18n::manager(
			static function () use ( $order ): string {
				return self::build_message( $order );
			}
		);
		$text = (string) apply_filters( 'telegram_sa_order_message', $text, $order );

		if ( Telegram_SA_Api::send( $text ) ) {
			$order->update_meta_data( self::SENT_META, time() );
			$order->save_meta_data();
		}
	}

	private static function build_message( WC_Order $order ): string {
		$e     = array( 'Telegram_SA_Api', 'esc' );
		$price = static function ( $amount ) use ( $order ): string {
			return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' );
		};

		$lines   = array();
		/* translators: %s: order number */
		$lines[] = '🛒 <b>' . $e( sprintf( __( 'New order #%s', 'telegram-sa' ), $order->get_order_number() ) ) . '</b>';
		$lines[] = '';

		$name = trim( $order->get_formatted_billing_full_name() );
		if ( $name ) {
			$lines[] = '<b>' . $e( __( 'Customer', 'telegram-sa' ) ) . ':</b> ' . $e( $name );
		}
		if ( $order->get_billing_phone() ) {
			$lines[] = '<b>' . $e( __( 'Phone', 'telegram-sa' ) ) . ':</b> ' . $e( $order->get_billing_phone() );
		}
		if ( $order->get_billing_email() ) {
			$lines[] = '<b>' . $e( __( 'Email', 'telegram-sa' ) ) . ':</b> ' . $e( $order->get_billing_email() );
		}

		$shipping = $order->get_shipping_method();
		if ( $shipping ) {
			$lines[] = '<b>' . $e( __( 'Shipping', 'telegram-sa' ) ) . ':</b> ' . $e( $shipping );
		}
		$address = $order->get_formatted_shipping_address() ? $order->get_formatted_shipping_address() : $order->get_formatted_billing_address();
		if ( $address ) {
			$lines[] = '<b>' . $e( __( 'Address', 'telegram-sa' ) ) . ':</b> ' . $e( preg_replace( '/\s*<br\s*\/?>\s*/i', ', ', $address ) );
		}
		if ( $order->get_payment_method_title() ) {
			$lines[] = '<b>' . $e( __( 'Payment', 'telegram-sa' ) ) . ':</b> ' . $e( $order->get_payment_method_title() );
		}

		$lines[] = '';
		$lines[] = '<b>' . $e( __( 'Items', 'telegram-sa' ) ) . ':</b>';
		foreach ( $order->get_items() as $item ) {
			/** @var WC_Order_Item_Product $item */
			$line = '• ' . $e( $item->get_name() );
			$sku  = $item->get_product() ? $item->get_product()->get_sku() : '';
			if ( $sku ) {
				$line .= ' <i>(' . $e( $sku ) . ')</i>';
			}
			$line   .= ' × ' . (int) $item->get_quantity() . ' — ' . $e( $price( $order->get_line_total( $item, true ) ) );
			$lines[] = $line;
		}

		$lines[] = '';
		if ( (float) $order->get_shipping_total() > 0 ) {
			$lines[] = $e( __( 'Shipping', 'telegram-sa' ) ) . ': ' . $e( $price( (float) $order->get_shipping_total() + (float) $order->get_shipping_tax() ) );
		}
		if ( (float) $order->get_discount_total() > 0 ) {
			$lines[] = $e( __( 'Discount', 'telegram-sa' ) ) . ': −' . $e( $price( $order->get_discount_total() ) );
		}
		$lines[] = '<b>' . $e( __( 'Total', 'telegram-sa' ) ) . ': ' . $e( $price( $order->get_total() ) ) . '</b>';

		$note = trim( (string) $order->get_customer_note() );
		if ( $note ) {
			$lines[] = '';
			$lines[] = '<b>' . $e( __( 'Comment', 'telegram-sa' ) ) . ':</b>' . "\n" . $e( mb_substr( $note, 0, 1500 ) );
		}

		$lines[] = '';
		$lines[] = '🔗 <a href="' . htmlspecialchars( $order->get_edit_order_url(), ENT_QUOTES, 'UTF-8' ) . '">' . $e( __( 'Open in admin', 'telegram-sa' ) ) . '</a>';

		return implode( "\n", $lines );
	}
}
